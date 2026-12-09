<?php
declare(strict_types=1);

namespace Leads\Sources;

use Leads\Db;

/**
 * City of Detroit open-data signals beyond blight, one config entry per source (all linked by parcel_id).
 * Each source runs a full paged pass daily (resumable, see Jobs::pagedPass); rows not seen in a finished
 * pass are deactivated, so signals that age out of a window or get resolved disappear on their own.
 *
 * "creates" = whether a parcel with only this signal becomes a property row (a lead). Modifiers such as
 * "registered rental" are stored for every parcel but only matter when the parcel has real distress.
 */
final class DetroitSignals
{
    public const PAGE_SIZE = 1000;

    /** @return array<string, array> job key => config */
    public static function sources(): array
    {
        $today = date('Y-m-d');
        $y3 = date('Y-m-d', strtotime('-3 years'));
        $y2 = date('Y-m-d', strtotime('-2 years'));
        return [
            'detroit_fire' => [
                'service' => 'Fire_Incidents', 'type' => 'fire', 'source' => 'Detroit Fire Dept incidents', 'ref' => 'building_fire', 'creates' => true,
                'where' => "incident_type_description = 'Building fire' AND parcel_id IS NOT NULL AND called_at >= DATE '$y3'",
                'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'called_at']],
            ],
            'detroit_vacant' => [
                'service' => 'bseed_vacant_property_registrations', 'type' => 'vacant', 'source' => 'Detroit vacant property registrations', 'ref' => 'registered', 'creates' => true,
                'where' => 'parcel_id IS NOT NULL',
                'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'issued_date']],
            ],
            'detroit_demo_pipeline' => [
                'service' => 'city_demolition_pipeline', 'type' => 'demolition', 'source' => 'Detroit demolition pipeline', 'ref' => 'pipeline', 'creates' => true,
                'where' => 'parcel_id IS NOT NULL',
                'stats' => ['n' => ['count', 'ObjectId']],
            ],
            'detroit_demo_contracted' => [
                'service' => 'city_contracted_demolitions', 'type' => 'demolition', 'source' => 'Detroit contracted demolitions', 'ref' => 'contracted', 'creates' => true,
                'where' => 'parcel_id IS NOT NULL',
                'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'planned_demolition_date']],
            ],
            'detroit_rental' => [
                'service' => 'bseed_rental_registrations', 'type' => 'rental', 'source' => 'Detroit rental registrations', 'ref' => 'registered', 'creates' => false,
                'where' => 'parcel_id IS NOT NULL',
                'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'issued_date']],
            ],
            'detroit_rental_cert' => [
                'service' => 'bseed_active_residential_compliance_certificates', 'type' => 'rental_cert', 'source' => 'Detroit certificates of compliance', 'ref' => 'active', 'creates' => false,
                'where' => 'parcel_id IS NOT NULL',
                'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'expired_date']],
            ],
            // Sheriff's deeds after a mortgage foreclosure sale ("10-FORECLOSURE" from the sheriff; the same code is
            // also used for Treasurer/City sales, which are excluded). Michigan gives the owner a redemption period.
            // (Query shapes matter on this 545k-row layer: date range first, order by ObjectId, no IS NOT NULL;
            // other shapes take 20+ s and come back as HTTP 400 "Invalid query parameters".)
            'detroit_sheriff_sales' => [
                'service' => 'assessor_property_sales_view', 'type' => 'sheriff_sale', 'source' => 'Detroit assessor sales (sheriff deeds)', 'creates' => true,
                'where' => "sale_date >= '$y2' AND sale_date <= '$today' AND grantor LIKE '%SHERIFF%'",
                'rows' => 'parcel_id,sale_id,sale_date,amt_sale_price,grantor,grantee,term_of_sale',
            ],
            // Transfers out of an estate or by death certificate: recently inherited homes.
            'detroit_inherited' => [
                'service' => 'assessor_property_sales_view', 'type' => 'inherited', 'source' => 'Detroit assessor sales (estate transfers)', 'creates' => true,
                'where' => "sale_date >= '$y3' AND sale_date <= '$today' AND (grantor LIKE '%ESTATE%' OR term_of_sale IN ('07-DEATH CERTIFICATE', '08-ESTATE'))",
                'rows' => 'parcel_id,sale_id,sale_date,amt_sale_price,grantor,grantee,term_of_sale',
                // "BANYAN REAL ESTATE LLC" is not an estate
                'keep' => static fn(array $a): bool => in_array($a['term_of_sale'] ?? '', ['07-DEATH CERTIFICATE', '08-ESTATE'], true)
                    || preg_match('/' . \Leads\Motivators::ESTATE_RE . '/', strtoupper(trim((string)($a['grantor'] ?? '')))) === 1,
            ],
            // Failed pre-sale inspection (BSEED): the owner already tried to sell and the house needs repairs first.
            'detroit_presale_fail' => [
                'service' => 'bseed_presale_inspections', 'type' => 'presale_fail', 'source' => 'Detroit pre-sale inspections (failed)', 'ref' => 'fail', 'creates' => true,
                'where' => "inspection_result = 'FAIL' AND inspection_date >= DATE '$y2' AND parcel_id IS NOT NULL",
                'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'inspection_date']],
            ],
            // Improve Detroit (311) reports of an open or vacant house: "reboard house", "running water in a vacant property".
            // 311 rows carry an address id, not a parcel id: mapped through the city's base-units address table.
            'detroit_311_vacant' => [
                'service' => 'improve_detroit', 'type' => 'vacant_report', 'source' => 'Improve Detroit 311 (open / vacant house)', 'ref' => '311', 'creates' => true,
                'where' => "request_type IN ('Reboard House Request', 'Investigate Running Water Vacant Property') AND created_at >= DATE '$y3' AND address_id > 0",
                'group' => 'address_id', 'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'created_at']],
            ],
            // 311 tall grass / weeds complaints: neglect. A modifier only (adds to existing leads, creates none: ~10k parcels, many lots).
            'detroit_311_grass' => [
                'service' => 'improve_detroit', 'type' => 'neglect', 'source' => 'Improve Detroit 311 (tall grass)', 'ref' => '311', 'creates' => false,
                'where' => "request_type = 'Tall Grass and Weeds' AND created_at >= DATE '$y2' AND address_id > 0",
                'group' => 'address_id', 'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'created_at']],
            ],
            // City board-ups (property stabilization program): the city secured an open, vacant house. Same motivator as the 311
            // open / vacant reports; contracted ones are boarded now, completed ones count for 3 years.
            'detroit_boardup_done' => [
                'service' => 'city_completed_property_stabilizations', 'type' => 'vacant_report', 'source' => 'Detroit city board-ups (completed)', 'ref' => 'board_up_done', 'creates' => true,
                'where' => "board_up_work_completed_date >= DATE '$y3' AND parcel_id IS NOT NULL",
                'stats' => ['n' => ['count', 'ObjectId'], 'last' => ['max', 'board_up_work_completed_date']],
            ],
            'detroit_boardup_contracted' => [
                'service' => 'city_contracted_property_stabilizations', 'type' => 'vacant_report', 'source' => 'Detroit city board-ups (contracted)', 'ref' => 'board_up_contracted', 'creates' => true,
                'where' => 'parcel_id IS NOT NULL',
                'stats' => ['n' => ['count', 'ObjectId']],
            ],
            // Taxable parcels whose owner of record is an estate / heirs (the "Owner is an estate" motivator), even with no other signal.
            'detroit_estate_owner' => [
                'service' => 'parcel_file_current', 'type' => 'estate_record', 'source' => 'Detroit parcel file (estate owner)', 'creates' => true,
                'where' => "tax_status = 'TAXABLE' AND (taxpayer_1 LIKE '%ESTATE%' OR taxpayer_1 LIKE '%HEIRS%' OR taxpayer_1 LIKE '%DECEASED%' OR taxpayer_1 LIKE '%DECD%'"
                    . " OR taxpayer_2 LIKE '%ESTATE%' OR taxpayer_2 LIKE '%HEIRS%' OR taxpayer_2 LIKE '%DECEASED%' OR taxpayer_2 LIKE '%DECD%')",
                'rows' => 'parcel_id,taxpayer_1,taxpayer_2',
                'keep' => static fn(array $a): bool => preg_match('/' . \Leads\Motivators::ESTATE_RE . '/', strtoupper(trim((string)($a['taxpayer_1'] ?? '')))) === 1
                    || preg_match('/' . \Leads\Motivators::ESTATE_RE . '/', strtoupper(trim((string)($a['taxpayer_2'] ?? '')))) === 1,
                'row' => static fn(array $a): array => ['owner', null, null, null, trim(trim((string)($a['taxpayer_1'] ?? '')) . ' ' . trim((string)($a['taxpayer_2'] ?? '')))],
            ],
        ];
    }

    /** Base-units address table: address id -> parcel id. */
    private const ADDRESSES = ArcGis::BASE . '/Base_Units_Addresses/FeatureServer/6/query';

    /** @param array<int> $addrIds @return array<int,string> address id => parcel id */
    private static function parcelsForAddresses(array $addrIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($addrIds)), 500) as $chunk) {
            $data = ArcGis::query(self::ADDRESSES, ['where' => 'addr_id IN (' . implode(',', array_map('intval', $chunk)) . ')',
                'outFields' => 'addr_id,parcel_id', 'resultRecordCount' => 2000]);
            foreach ($data['features'] ?? [] as $f) {
                $pid = trim((string)($f['attributes']['parcel_id'] ?? ''));
                if ($pid !== '') {
                    $out[(int)$f['attributes']['addr_id']] = $pid;
                }
            }
        }
        return $out;
    }

    /** Imports one page of a source. Returns [rowsImported, finishedFullPass]. */
    public static function page(string $key, int $offset): array
    {
        $c = self::sources()[$key] ?? throw new \InvalidArgumentException("Unknown source $key");
        $url = ArcGis::BASE . '/' . $c['service'] . '/FeatureServer/0/query';
        $params = ['where' => $c['where'], 'resultOffset' => $offset, 'resultRecordCount' => self::PAGE_SIZE];
        if (isset($c['stats'])) {
            $stats = [];
            foreach ($c['stats'] as $out => [$fn, $field]) {
                $stats[] = ['statisticType' => $fn, 'onStatisticField' => $field, 'outStatisticFieldName' => $out];
            }
            $group = $c['group'] ?? 'parcel_id';
            $params += ['outStatistics' => json_encode($stats), 'groupByFieldsForStatistics' => $group, 'orderByFields' => $group];
        } else {
            $params += ['outFields' => $c['rows'], 'orderByFields' => $c['order'] ?? 'ObjectId'];
        }
        $data = ArcGis::query($url, $params);
        $features = $data['features'] ?? [];
        $fetched = count($features);
        $now = gmdate('Y-m-d H:i:s');
        $signals = [];
        if (($c['group'] ?? '') === 'address_id') {
            // several addresses can share a parcel: add their counts up, keep the latest date
            $map = self::parcelsForAddresses(array_map(static fn($f) => (int)($f['attributes']['address_id'] ?? 0), $features));
            $byParcel = [];
            foreach ($features as $f) {
                $a = $f['attributes'] ?? [];
                $pid = $map[(int)($a['address_id'] ?? 0)] ?? '';
                if ($pid === '') {
                    continue;
                }
                $prev = $byParcel[$pid] ?? ['parcel_id' => $pid, 'n' => 0, 'last' => null];
                $prev['n'] += (int)($a['n'] ?? 1);
                $prev['last'] = max($prev['last'] ?? 0, $a['last'] ?? 0) ?: null;
                $byParcel[$pid] = $prev;
            }
            $features = array_map(static fn($a) => ['attributes' => $a], array_values($byParcel));
        }
        foreach ($features as $f) {
            $a = $f['attributes'] ?? [];
            $pid = trim((string)($a['parcel_id'] ?? ''));
            if ($pid === '' || (isset($c['keep']) && !$c['keep']($a))) {
                continue;
            }
            if (isset($c['row'])) {
                [$ref, $amount, $count, $date, $details] = $c['row']($a);
                $signals[] = [
                    'parcel_id' => $pid, 'type' => $c['type'], 'source' => $c['source'], 'source_ref' => $ref,
                    'amount' => $amount, 'item_count' => $count, 'event_date' => $date, 'details' => $details !== null ? mb_substr($details, 0, 2000) : null,
                    'active' => 1, 'first_seen_at' => $now, 'last_seen_at' => $now,
                ];
                continue;
            }
            $signals[] = isset($c['stats']) ? [
                'parcel_id' => $pid, 'type' => $c['type'], 'source' => $c['source'], 'source_ref' => $c['ref'],
                'amount' => null, 'item_count' => (int)($a['n'] ?? 1), 'event_date' => self::date($a['last'] ?? null), 'details' => null,
                'active' => 1, 'first_seen_at' => $now, 'last_seen_at' => $now,
            ] : [
                'parcel_id' => $pid, 'type' => $c['type'], 'source' => $c['source'], 'source_ref' => 'sale:' . (int)($a['sale_id'] ?? 0),
                'amount' => isset($a['amt_sale_price']) ? round((float)$a['amt_sale_price'], 2) : null, 'item_count' => null,
                'event_date' => self::date($a['sale_date'] ?? null),
                'details' => mb_substr(trim((string)($a['grantor'] ?? '')) . ' → ' . trim((string)($a['grantee'] ?? '')), 0, 2000),
                'active' => 1, 'first_seen_at' => $now, 'last_seen_at' => $now,
            ];
        }
        foreach (array_chunk($signals, 500) as $chunk) {
            Db::upsert('signals', $chunk, ['amount', 'item_count', 'event_date', 'details', 'active', 'last_seen_at']);
            $ids = array_values(array_unique(array_column($chunk, 'parcel_id')));
            if ($c['creates']) {
                Db::upsert('properties', array_map(
                    static fn($pid) => ['parcel_id' => $pid, 'municipality' => 'DETROIT', 'first_seen_at' => $now, 'updated_at' => $now, 'needs_score' => 1],
                    $ids
                ), ['needs_score', 'updated_at']);
            } else {
                $in = implode(',', array_fill(0, count($ids), '?'));
                Db::run("UPDATE properties SET needs_score = 1 WHERE parcel_id IN ($in)", $ids);
            }
        }
        $more = !empty($data['exceededTransferLimit']) || $fetched === self::PAGE_SIZE;
        return [count($signals), !$more];
    }

    /** After a full pass: rows of this source not seen since the pass started are deactivated. */
    public static function finishPass(string $key, string $passStartedUtc): int
    {
        $c = self::sources()[$key];
        $stale = 'type = ? AND source = ? AND active = 1 AND last_seen_at < ?';
        $args = [$c['type'], $c['source'], $passStartedUtc];
        Db::run("UPDATE properties p JOIN signals s ON s.parcel_id = p.parcel_id SET p.needs_score = 1 WHERE s.$stale", $args);
        return Db::run("UPDATE signals SET active = 0 WHERE $stale", $args)->rowCount();
    }

    private static function date(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return gmdate('Y-m-d', (int)($v / 1000));
        }
        $t = strtotime((string)$v);
        return $t ? date('Y-m-d', $t) : null;
    }
}
