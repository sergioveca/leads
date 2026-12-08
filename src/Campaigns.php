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
        $pairs = self::pairs($rows); // one text per number covers the owner's other properties too
        $properties = count(array_unique(array_column($rows, 'parcel_id')));
        Db::run(
            "INSERT INTO campaigns (workspace_id, client_id, name, status, source, filters, properties, numbers, created_by, created_at, sent_at) VALUES (?, ?, ?, 'sent', ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            [(int)($f['ws'] ?? Workspace::current()), $user['client_id'] ?? null, $name, mb_substr($source, 0, 255), json_encode($f), $properties, count($rows), $user['id'] ?? null]
        );
        $id = (int)Db::pdo()->lastInsertId();
        self::recordNumbers($id, $pairs);
        return ['id' => $id, 'numbers' => count($rows), 'properties' => $properties];
    }

    /** (phone, parcel) pairs of SMS rows, including the owner's other parcels covered by the same text. */
    private static function pairs(array $rows): array
    {
        $pairs = [];
        foreach ($rows as $r) {
            $pairs[$r['phone'] . '|' . $r['parcel_id']] = ['phone' => $r['phone'], 'parcel_id' => $r['parcel_id']];
            foreach (self::otherParcels($r) as $pid) {
                $pairs[$r['phone'] . '|' . $pid] = ['phone' => $r['phone'], 'parcel_id' => $pid];
            }
        }
        return $pairs;
    }

    private static function recordNumbers(int $id, array $pairs): void
    {
        foreach (array_chunk(array_values($pairs), 500) as $chunk) {
            Db::upsert('campaign_numbers', array_map(static fn($p) => ['campaign_id' => $id] + $p, $chunk), []);
        }
    }

    // ------------------------------------------------------------------ drafts: fill from lists, trace, send once

    /** @return array<int,array{id:int,name:string,leads:int}> open drafts, newest first */
    public static function drafts(): array
    {
        return Db::all("SELECT c.id, c.name, (SELECT COUNT(*) FROM campaign_leads cl WHERE cl.campaign_id = c.id) AS leads
                        FROM campaigns c WHERE c.status = 'draft' AND c.workspace_id = ? ORDER BY c.created_at DESC, c.id DESC", [Workspace::current()]);
    }

    public static function createDraft(string $name, string $source, array $user): int
    {
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 120) : self::defaultName($source);
        Db::run(
            "INSERT INTO campaigns (workspace_id, client_id, name, status, source, created_by, created_at) VALUES (?, ?, ?, 'draft', ?, ?, UTC_TIMESTAMP())",
            [Workspace::current(), $user['client_id'] ?? null, $name, mb_substr($source, 0, 255), $user['id'] ?? null]
        );
        return (int)Db::pdo()->lastInsertId();
    }

    /**
     * Adds leads to a draft. Leads already in this or another campaign (added or texted) are left out.
     *
     * @return array{added:int, here:int, elsewhere:int}
     */
    public static function add(int $id, array $pids, array $user): array
    {
        $pids = array_values(array_unique(array_map('strval', $pids)));
        if (!$pids) {
            return ['added' => 0, 'here' => 0, 'elsewhere' => 0];
        }
        $in = implode(',', array_fill(0, count($pids), '?'));
        $here = array_column(Db::all("SELECT parcel_id FROM campaign_leads WHERE campaign_id = ? AND parcel_id IN ($in)", [$id, ...$pids]), 'parcel_id');
        $elsewhere = array_column(Db::all(
            "SELECT parcel_id FROM campaign_leads WHERE campaign_id <> ? AND parcel_id IN ($in)
             UNION SELECT parcel_id FROM campaign_numbers WHERE parcel_id IN ($in)",
            [$id, ...$pids, ...$pids]
        ), 'parcel_id');
        $new = array_values(array_diff($pids, $here, $elsewhere));
        $now = gmdate('Y-m-d H:i:s');
        foreach (array_chunk($new, 500) as $chunk) {
            Db::upsert('campaign_leads', array_map(static fn($pid) => ['campaign_id' => $id, 'parcel_id' => $pid, 'added_by' => $user['id'] ?? null, 'added_at' => $now], $chunk), []);
        }
        Db::run('UPDATE campaigns SET properties = (SELECT COUNT(*) FROM campaign_leads WHERE campaign_id = ?) WHERE id = ?', [$id, $id]);
        return ['added' => count($new), 'here' => count(array_intersect($pids, $here)), 'elsewhere' => count(array_diff(array_intersect($pids, $elsewhere), $here))];
    }

    public static function remove(int $id, string $pid): void
    {
        Db::run("DELETE cl FROM campaign_leads cl JOIN campaigns c ON c.id = cl.campaign_id WHERE c.status = 'draft' AND cl.campaign_id = ? AND cl.parcel_id = ?", [$id, $pid]);
        Db::run('UPDATE campaigns SET properties = (SELECT COUNT(*) FROM campaign_leads WHERE campaign_id = ?) WHERE id = ?', [$id, $id]);
    }

    /**
     * Removes the draft's leads that were skip traced (last 90 days) but have no textable mobile:
     * no match, landlines only, DNC, opted out, already texted or in Podio. Untraced leads stay.
     *
     * @return int leads removed
     */
    public static function removeUntextable(int $id): int
    {
        if ((string)Db::val('SELECT status FROM campaigns WHERE id = ?', [$id]) !== 'draft') {
            return 0;
        }
        $untraced = array_flip(self::untraced($id));
        $pids = array_values(array_filter(array_map(
            static fn($l) => ((int)$l['mobiles'] === 0 && !isset($untraced[$l['parcel_id']])) ? (string)$l['parcel_id'] : null,
            self::draftLeads($id)
        )));
        foreach (array_chunk($pids, 1000) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            Db::run("DELETE FROM campaign_leads WHERE campaign_id = ? AND parcel_id IN ($in)", array_merge([$id], $chunk));
        }
        Db::run('UPDATE campaigns SET properties = (SELECT COUNT(*) FROM campaign_leads WHERE campaign_id = ?) WHERE id = ?', [$id, $id]);
        return count($pids);
    }

    /** Deletes a draft (never a sent campaign); its leads go back to the pool. */
    public static function deleteDraft(int $id): bool
    {
        if ((string)Db::val('SELECT status FROM campaigns WHERE id = ?', [$id]) !== 'draft') {
            return false;
        }
        Db::run('DELETE FROM campaign_leads WHERE campaign_id = ?', [$id]);
        Db::run('DELETE FROM campaigns WHERE id = ?', [$id]);
        return true;
    }

    /** Lead filters that select exactly one draft's leads (any view/status, any score). */
    public static function draftFilters(int $id): array
    {
        $ws = (int)(Db::val('SELECT workspace_id FROM campaigns WHERE id = ?', [$id]) ?? Workspace::current());
        return LeadQuery::filters(['view' => 'all', 'status' => 'any', 'min' => 0, 'draft' => $id, 'ws' => $ws]);
    }

    /** Draft leads still to skip trace (never traced, or more than 90 days ago). */
    public static function untraced(int $id, int $limit = 20000): array
    {
        return array_column(Db::all(
            'SELECT p.parcel_id FROM campaign_leads cl JOIN properties p ON p.parcel_id = cl.parcel_id
             WHERE cl.campaign_id = ? AND (p.traced_at IS NULL OR p.traced_at < UTC_TIMESTAMP() - INTERVAL 90 DAY)
             ORDER BY p.score DESC LIMIT ' . (int)$limit,
            [$id]
        ), 'parcel_id');
    }

    /**
     * Where a draft's leads stand: ready to text (new textable mobiles), still to trace, traced without a mobile.
     *
     * @return array{leads:int, ready_leads:int, ready_numbers:int, untraced:int, no_mobile:int}
     */
    public static function draftCounts(int $id, array $user, string $baseUrl, ?array $leads = null): array
    {
        [$rows] = Exports::smsRows(self::draftFilters($id), $user, $baseUrl, 20000, true);
        $all = $leads ?? self::draftLeads($id);
        $untraced = count(self::untraced($id));
        $ready = count(array_filter($all, static fn($l) => (int)$l['mobiles'] > 0));
        return ['leads' => count($all), 'ready_leads' => $ready, 'ready_numbers' => count($rows), 'untraced' => $untraced,
            'no_mobile' => max(0, count($all) - $ready - $untraced)];
    }

    /**
     * Sends a draft: its new textable mobiles become the campaign's numbers and it is marked sent.
     * Nothing changes when there is no number to text.
     *
     * $mode: 'csv' (exported for the SMS app) or 'leads' (texted by Leads itself, see Sms::startCampaign).
     *
     * @return array{numbers:int, properties:int, rows:array}
     */
    public static function send(int $id, array $user, string $baseUrl, string $mode = 'csv'): array
    {
        [$rows] = Exports::smsRows(self::draftFilters($id), $user, $baseUrl, 20000, true);
        if (!$rows) {
            return ['numbers' => 0, 'properties' => 0, 'rows' => []];
        }
        self::recordNumbers($id, self::pairs($rows));
        $properties = (int)Db::val('SELECT COUNT(*) FROM campaign_leads WHERE campaign_id = ?', [$id]);
        Db::run("UPDATE campaigns SET status = 'sent', sms_mode = ?, sent_at = UTC_TIMESTAMP(), numbers = ?, properties = ? WHERE id = ?",
            [$mode === 'leads' ? 'leads' : 'csv', count($rows), $properties, $id]);
        return ['numbers' => count($rows), 'properties' => $properties, 'rows' => $rows];
    }

    /** Where a Leads-texted campaign stands: threads by state and sequence step, replies, Podio. */
    public static function smsProgress(int $id): array
    {
        $r = Db::one(
            "SELECT COUNT(*) AS numbers, SUM(state = 'active') AS active, SUM(state = 'replied') AS replied, SUM(state = 'stopped') AS stopped,
                    SUM(state = 'failed') AS failed, SUM(state = 'done') AS done, SUM(step >= 1) AS texted,
                    SUM(step >= 2) AS fu1, SUM(step >= 3) AS fu2, SUM(step >= 4) AS fu3,
                    SUM(EXISTS (SELECT 1 FROM podio_pushes pp WHERE pp.phone = t.phone)) AS podio
             FROM sms_threads t WHERE t.campaign_id = ?",
            [$id]
        ) ?? [];
        return array_map('intval', $r);
    }

    /** A draft's leads with where each stands (for its page). */
    public static function draftLeads(int $id): array
    {
        return Db::all(
            "SELECT p.parcel_id, p.address, p.municipality, p.zip, p.owner1, p.score, p.status, p.traced_at, p.dm_matched,
                    (SELECT COUNT(DISTINCT ph.number) FROM contacts c JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number
                     WHERE c.parcel_id = p.parcel_id AND ph.phone_type = 'wireless' AND COALESCE(ph.is_dnc, 0) = 0 AND o.id IS NULL
                       AND NOT EXISTS (SELECT 1 FROM campaign_numbers cn WHERE cn.phone = ph.number)
                       AND NOT EXISTS (SELECT 1 FROM podio_pushes pp WHERE pp.phone = ph.number)) AS mobiles
             FROM campaign_leads cl JOIN properties p ON p.parcel_id = cl.parcel_id
             WHERE cl.campaign_id = ?
             ORDER BY p.score DESC, p.parcel_id",
            [$id]
        );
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
            "SELECT c.*, u.email AS created_by_email,
                    (SELECT COUNT(DISTINCT pp.phone) FROM podio_pushes pp WHERE pp.phone IN (SELECT cn.phone FROM campaign_numbers cn WHERE cn.campaign_id = c.id)) AS in_podio
             FROM campaigns c LEFT JOIN users u ON u.id = c.created_by WHERE c.workspace_id = ? ORDER BY c.status = 'draft' DESC, c.created_at DESC, c.id DESC",
            [Workspace::current()]
        );
    }

    /** Campaigns for the drop-down filter on the Leads page. */
    public static function options(): array
    {
        return Db::all('SELECT id, name, created_at FROM campaigns WHERE workspace_id = ? ORDER BY created_at DESC, id DESC LIMIT 200', [Workspace::current()]);
    }

    /** CSV rows for a campaign, rebuilt from its numbers (current lead data, opted-out numbers removed). */
    public static function rows(int $id, array $user, string $baseUrl): array
    {
        $ws = (int)(Db::val('SELECT workspace_id FROM campaigns WHERE id = ?', [$id]) ?? Workspace::current());
        $f = LeadQuery::filters(['view' => 'all', 'status' => 'any', 'min' => 0, 'ws' => $ws]);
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
