<?php
declare(strict_types=1);

namespace Leads;

/**
 * Campaigns: every "Export for SMS" is saved as a named batch (which numbers, for which properties, when),
 * so earlier batches stay visible and later exports skip numbers that were already texted. docs/campaigns.md
 */
final class Campaigns
{
    /** Default name: "<list or suggestion name> · Nov 30". */
    public static function defaultName(string $source): string
    {
        return mb_substr(($source !== '' ? $source : 'Leads search') . ' · ' . date('M j'), 0, 120);
    }

    /** How many numbers the filter would export: new ones and ones already texted in a campaign. */
    public static function preview(array $f, array $user, string $baseUrl): array
    {
        [$new] = Exports::smsRows($f, $user, $baseUrl, 20000, true);
        [$all] = Exports::smsRows($f, $user, $baseUrl);
        return [
            'new_numbers' => count($new),
            'new_properties' => count(array_unique(array_column($new, 'parcel_id'))),
            'texted_numbers' => count($all) - count($new),
        ];
    }

    /**
     * Saves the export as a campaign. Without $includeTexted, numbers already in any campaign are left out.
     *
     * @return array{id:int,numbers:int,properties:int}
     */
    public static function create(array $f, array $user, string $name, string $source, bool $includeTexted, string $baseUrl): array
    {
        [$rows] = Exports::smsRows($f, $user, $baseUrl, 20000, !$includeTexted);
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 120) : self::defaultName($source);
        $pairs = [];
        foreach ($rows as $r) {
            $pairs[$r['phone'] . '|' . $r['parcel_id']] = ['phone' => $r['phone'], 'parcel_id' => $r['parcel_id']];
            // one text per number covers the owner's other properties too: count them as texted
            foreach (self::otherParcels($r) as $pid) {
                $pairs[$r['phone'] . '|' . $pid] = ['phone' => $r['phone'], 'parcel_id' => $pid];
            }
        }
        $properties = count(array_unique(array_column($rows, 'parcel_id')));
        Db::run(
            'INSERT INTO campaigns (client_id, name, source, filters, properties, numbers, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [$user['client_id'] ?? null, $name, mb_substr($source, 0, 255), json_encode($f), $properties, count($rows), $user['id'] ?? null]
        );
        $id = (int)Db::pdo()->lastInsertId();
        foreach (array_chunk(array_values($pairs), 500) as $chunk) {
            Db::upsert('campaign_numbers', array_map(static fn($p) => ['campaign_id' => $id] + $p, $chunk), []);
        }
        return ['id' => $id, 'numbers' => count($rows), 'properties' => $properties];
    }

    /** Parcel ids of the owner's other leads that ride along on one row (Exports puts their addresses there). */
    private static function otherParcels(array $row): array
    {
        return $row['_other_parcels'] ?? [];
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT c.*, u.email AS created_by_email FROM campaigns c LEFT JOIN users u ON u.id = c.created_by WHERE c.id = ?', [$id]);
    }

    /** Newest first, with how many of each campaign's numbers were later sent to Podio. */
    public static function all(): array
    {
        return Db::all(
            'SELECT c.*, u.email AS created_by_email,
                    (SELECT COUNT(DISTINCT pp.phone) FROM podio_pushes pp WHERE pp.phone IN (SELECT cn.phone FROM campaign_numbers cn WHERE cn.campaign_id = c.id)) AS in_podio
             FROM campaigns c LEFT JOIN users u ON u.id = c.created_by ORDER BY c.created_at DESC, c.id DESC'
        );
    }

    /** Campaigns for the drop-down filter on the Leads page. */
    public static function options(): array
    {
        return Db::all('SELECT id, name, created_at FROM campaigns ORDER BY created_at DESC, id DESC LIMIT 200');
    }

    /** CSV rows for a campaign, rebuilt from its numbers (current lead data, opted-out numbers removed). */
    public static function rows(int $id, array $user, string $baseUrl): array
    {
        $f = LeadQuery::filters(['view' => 'all', 'status' => 'any', 'min' => 0]);
        [$rows] = Exports::smsRows($f, $user, $baseUrl, 20000, false, $id);
        return $rows;
    }

    /** The campaign's properties for its page: address, owner, score, status, numbers texted, Podio link. */
    public static function leads(int $id): array
    {
        return Db::all(
            "SELECT p.parcel_id, p.address, p.municipality, p.zip, p.owner1, p.score, p.status,
                    GROUP_CONCAT(DISTINCT cn.phone ORDER BY cn.phone SEPARATOR ',') AS phones,
                    (SELECT pp.seller_url FROM podio_pushes pp WHERE pp.parcel_id = p.parcel_id OR pp.phone IN (SELECT cn2.phone FROM campaign_numbers cn2 WHERE cn2.campaign_id = ? AND cn2.parcel_id = p.parcel_id) ORDER BY pp.id DESC LIMIT 1) AS podio_url
             FROM campaign_numbers cn JOIN properties p ON p.parcel_id = cn.parcel_id
             WHERE cn.campaign_id = ?
             GROUP BY p.parcel_id, p.address, p.municipality, p.zip, p.owner1, p.score, p.status
             ORDER BY p.score DESC, p.parcel_id",
            [$id, $id]
        );
    }

    /** @return array<string,array{id:int,name:string,created_at:string}> phone => latest campaign it was texted in */
    public static function forPhones(array $phones): array
    {
        $phones = array_values(array_unique(array_filter(array_map('strval', $phones))));
        if (!$phones) {
            return [];
        }
        $in = implode(',', array_fill(0, count($phones), '?'));
        $out = [];
        foreach (Db::all("SELECT cn.phone, c.id, c.name, c.created_at FROM campaign_numbers cn JOIN campaigns c ON c.id = cn.campaign_id WHERE cn.phone IN ($in) ORDER BY c.created_at, c.id", $phones) as $r) {
            $out[$r['phone']] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'created_at' => (string)$r['created_at']];
        }
        return $out;
    }

    public static function rename(int $id, string $name): void
    {
        $name = trim($name);
        if ($name !== '') {
            Db::run('UPDATE campaigns SET name = ? WHERE id = ?', [mb_substr($name, 0, 120), $id]);
        }
    }

    /** Skip trace runs for the Campaigns page, newest first. */
    public static function traceRuns(int $limit = 30): array
    {
        return Db::all('SELECT r.*, c.name AS client FROM skiptrace_runs r LEFT JOIN clients c ON c.id = r.client_id ORDER BY r.id DESC LIMIT ' . (int)$limit);
    }
}
