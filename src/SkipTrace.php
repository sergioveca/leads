<?php
declare(strict_types=1);

namespace Leads;

/**
 * Skip tracing through DealMachine: parcel number (APN) first, then address fallback for misses.
 * Misses and repeat lookups cost 0 credits on DealMachine's side; we still never re-trace a parcel
 * traced in the last 90 days unless forced.
 */
final class SkipTrace
{
    /** Unrecorded DealMachine credits between two hourly syncs that trigger the Slack warning. */
    public const UNRECORDED_ALERT = 100;

    /** True when a DealMachine key is set: 4Return's on Admin, or DEALMACHINE_API_KEY in .env. */
    public static function configured(): bool
    {
        try {
            return self::keyFor(null)[0] !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    /** Returns [apiKey, clientIdUsed] for a client: its own key if set, else 4Return's default key. */
    public static function keyFor(?int $clientId): array
    {
        if ($clientId) {
            $enc = Db::val('SELECT dm_api_key_enc FROM clients WHERE id = ?', [$clientId]);
            $own = Crypto::decrypt($enc ? (string)$enc : null);
            if ($own) {
                return [$own, $clientId];
            }
        }
        $fourReturn = (int)Db::val("SELECT id FROM clients WHERE name = '4Return'");
        // 4Return's key from Admin (Clients & DealMachine keys) first: rotating it there needs no .env edit
        $own = $fourReturn ? Crypto::decrypt(((string)Db::val('SELECT dm_api_key_enc FROM clients WHERE id = ?', [$fourReturn])) ?: null) : null;
        if ($own) {
            return [$own, $fourReturn];
        }
        $default = (string)Env::get('DEALMACHINE_API_KEY', '');
        if ($default === '') {
            throw new \RuntimeException('No DealMachine API key configured (Admin, 4Return key, or DEALMACHINE_API_KEY in .env).');
        }
        return [$default, $fourReturn ?: null];
    }

    /**
     * Credits used in the current DealMachine billing cycle (synced from GET /usage, e.g. Dec 5 -> Jan 5), or the
     * calendar month before the first sync. The cap counts against the same cycle DealMachine bills.
     */
    public static function creditsUsedThisMonth(?int $clientId = null): int
    {
        $start = self::cycleStart();
        $sql = 'SELECT COALESCE(SUM(credits_used),0) FROM skiptrace_runs WHERE created_at >= ' . ($start ? '?' : "DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01')");
        $params = $start ? [$start] : [];
        if ($clientId !== null) {
            $sql .= ' AND client_id = ?';
            $params[] = $clientId;
        }
        return (int)Db::val($sql, $params);
    }

    /**
     * Trace result in plain words, e.g. "sent 12 of 38 leads to DealMachine: 3 matched, 5 textable mobiles, 6 credits.
     * 26 were traced in the last 90 days (skipped, free)."
     */
    public static function plainMessage(array $r, int $selected, array $ids): string
    {
        if (isset($r['message']) && (int)$r['submitted'] === 0 && str_starts_with((string)$r['message'], 'Monthly credit cap')) {
            return (string)$r['message'];
        }
        $mobiles = 0;
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $mobiles = (int)Db::val(
                "SELECT COUNT(DISTINCT ph.number) FROM contacts c JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number
                 WHERE c.parcel_id IN ($in) AND ph.phone_type = 'wireless' AND COALESCE(ph.is_dnc, 0) = 0 AND o.id IS NULL",
                array_values($ids)
            );
        }
        $skipped = max(0, $selected - (int)$r['submitted']);
        return sprintf('sent %d of %d lead%s to DealMachine: %d matched, %d textable mobile%s, %d credit%s.',
                (int)$r['submitted'], $selected, $selected === 1 ? '' : 's', (int)$r['matched'], $mobiles, $mobiles === 1 ? '' : 's', (int)$r['credits'], (int)$r['credits'] === 1 ? '' : 's')
            . ($skipped ? " $skipped " . ($skipped === 1 ? 'was' : 'were') . ' traced in the last 90 days (skipped, free).' : '');
    }

    /** Start of the current DealMachine billing cycle (UTC 'Y-m-d H:i:s'), if synced and still current. */
    public static function cycleStart(): ?string
    {
        $start = (string)Db::setting('dm_cycle_start', '');
        $end = (string)Db::setting('dm_cycle_end', '');
        return $start !== '' && $end !== '' && strtotime($end . ' UTC') > time() ? $start : null;
    }

    /** End of the current billing cycle (UTC), if synced and still current. */
    public static function cycleEnd(): ?string
    {
        return self::cycleStart() ? (string)Db::setting('dm_cycle_end') : null;
    }

    /**
     * Reads DealMachine's own account view (plan credits, used, remaining, billing cycle) into settings, so the cap,
     * the daily budget and "credits left" follow the real billing cycle. Hourly from the jobs, and on /admin/dm-usage.json.
     */
    public static function syncUsage(): array
    {
        [$key] = self::keyFor(null);
        $u = (new DealMachine($key))->usage();
        $utc = static fn(?string $iso): string => $iso ? gmdate('Y-m-d H:i:s', (int)strtotime($iso)) : '';
        $start = $utc($u['billing_cycle']['start'] ?? null);
        $end = $utc($u['billing_cycle']['end'] ?? null);
        if ($start !== '' && $end !== '') {
            Db::setSetting('dm_cycle_start', $start);
            Db::setSetting('dm_cycle_end', $end);
        }
        Db::setSetting('dm_credits_included', (string)(int)($u['credits']['included'] ?? 0));
        Db::setSetting('dm_credits_remaining', (string)(int)($u['credits']['remaining'] ?? 0));
        Db::setSetting('dm_credits_used', (string)(int)($u['credits']['used'] ?? 0));
        Db::setSetting('dm_plan', (string)($u['plan']['name'] ?? ''));
        Db::setSetting('dm_usage_synced_at', gmdate('Y-m-d H:i:s'));
        return $u;
    }

    /**
     * Credits that can really still be spent this cycle: the lower of Leads' own count (cap - recorded) and DealMachine's
     * live balance at the last sync minus what Leads recorded since. Leads' count alone misses anything it didn't record
     * (Dec 22, 2026: 15,855 counted, 27,727 billed), so the balance is what paces and stops the tracing.
     */
    public static function creditsLeft(?int $creditClient = null): int
    {
        $left = self::monthlyCap($creditClient) - self::creditsUsedThisMonth($creditClient);
        $dm = self::dmRemaining();
        $synced = (string)Db::setting('dm_usage_synced_at', '');
        // a client with its own key has its own balance; after the cycle ends the old balance no longer applies
        $shared = $creditClient === null || $creditClient === (int)Db::val("SELECT id FROM clients WHERE name = '4Return'");
        if ($shared && $dm !== null && $synced !== '' && self::cycleStart() !== null) {
            $left = min($left, $dm - (int)Db::val('SELECT COALESCE(SUM(credits_used), 0) FROM skiptrace_runs WHERE created_at > ?', [$synced]));
        }
        return max(0, $left);
    }

    /**
     * After a sync: credits DealMachine billed this cycle that Leads never recorded. Warns in Slack (once a day) when
     * that gap grows, so a leak shows up the same hour.
     */
    public static function checkUnrecorded(): int
    {
        $gap = max(0, (int)Db::setting('dm_credits_used', '0') - self::creditsUsedThisMonth());
        $cycle = (string)self::cycleStart();
        $last = explode('|', (string)Db::setting('dm_unrecorded', ''));
        if (count($last) === 2 && $last[0] === $cycle && $gap - (int)$last[1] >= self::UNRECORDED_ALERT) {
            Sms::alert('DealMachine billed ' . number_format($gap - (int)$last[1]) . ' credits since the last check that Leads did not record. '
                . number_format((int)self::dmRemaining()) . ' credits left this cycle.', 'dm_unrecorded', ':rotating_light: Leads: ');
        }
        Db::setSetting('dm_unrecorded', $cycle . '|' . $gap);
        return $gap;
    }

    /**
     * Where the cycle's credits went: what Leads recorded, per day and trigger, next to DealMachine's own activity log
     * (per day, type and API key; newest first, by type and date when given). Read-only and free.
     */
    public static function creditReport(int $pages = 10, array $types = [], string $from = '', string $to = '', int $firstPage = 1): array
    {
        $start = self::cycleStart() ?? gmdate('Y-m-01 00:00:00');
        $out = ['cycle_start' => $start, 'cycle_end' => self::cycleEnd(), 'dealmachine_used' => (int)Db::setting('dm_credits_used', '0'),
            'dealmachine_left' => self::dmRemaining(), 'synced_at' => Db::setting('dm_usage_synced_at'), 'leads_recorded' => self::creditsUsedThisMonth(),
            'spendable_left' => self::creditsLeft(), 'budget_today' => SmsPlanner::creditsBudget(),
            'recorded' => Db::all('SELECT DATE(created_at) AS day, trigger_type, COUNT(*) AS runs, SUM(submitted) AS submitted, SUM(matched) AS matched, SUM(credits_used) AS credits
                                   FROM skiptrace_runs WHERE created_at >= ? GROUP BY day, trigger_type ORDER BY day, trigger_type', [$start])];
        $dm = new DealMachine(self::keyFor(null)[0]);
        $by = [];
        $read = 0;
        $total = 0;
        for ($page = $firstPage; $page < $firstPage + $pages; $page++) {
            $r = $dm->activity($from !== '' ? $from . 'T00:00:00Z' : gmdate('Y-m-d\TH:i:s\Z', (int)strtotime($start . ' UTC')), $to !== '' ? $to . 'T23:59:59Z' : null, $types, $page);
            foreach ($r['data'] ?? [] as $a) {
                $k = substr((string)($a['created_at'] ?? ''), 0, 10) . '|' . ($a['type'] ?? '') . '|' . ($a['api_key_name'] ?? $a['api_key_id'] ?? '');
                $by[$k] ??= ['requests' => 0, 'credits' => 0];
                $by[$k]['requests']++;
                $by[$k]['credits'] += (int)($a['result_summary']['credits_used'] ?? 0);
                $read++;
            }
            $total = (int)($r['pagination']['total_results'] ?? $read);
            if (empty($r['pagination']['has_next_page'])) {
                break;
            }
        }
        ksort($by);
        $rows = [];
        foreach ($by as $k => $v) {
            [$day, $type, $key] = explode('|', $k, 3);
            $rows[] = ['day' => $day, 'type' => $type, 'api_key' => $key] + $v;
        }
        return $out + ['activity_requests_read' => $read, 'activity_requests_total' => $total, 'activity' => $rows];
    }

    /** Credits DealMachine itself says are left (last sync), or null before the first sync. */
    public static function dmRemaining(): ?int
    {
        $v = Db::setting('dm_credits_remaining');
        return $v === null || $v === '' ? null : (int)$v;
    }

    public static function monthlyCap(?int $clientId): int
    {
        if ($clientId) {
            $c = Db::val('SELECT monthly_credit_cap FROM clients WHERE id = ?', [$clientId]);
            if ($c !== null) {
                return (int)$c;
            }
        }
        return (int)(Db::setting('monthly_credit_cap') ?? Env::int('DEALMACHINE_MONTHLY_CREDIT_CAP', 15000));
    }

    /**
     * @param string[] $parcelIds
     * @return array{submitted:int, matched:int, credits:int, message:string}
     */
    public static function trace(array $parcelIds, ?int $clientId, ?int $userId, string $trigger, bool $force = false): array
    {
        [$key, $creditClient] = self::keyFor($clientId);
        $parcelIds = array_values(array_unique(array_filter($parcelIds)));
        if (!$force && $parcelIds) {
            $in = implode(',', array_fill(0, count($parcelIds), '?'));
            $recent = array_column(Db::all("SELECT parcel_id FROM properties WHERE parcel_id IN ($in) AND traced_at > UTC_TIMESTAMP() - INTERVAL 90 DAY", $parcelIds), 'parcel_id');
            $parcelIds = array_values(array_diff($parcelIds, $recent));
        }
        if (!$parcelIds) {
            return ['submitted' => 0, 'matched' => 0, 'credits' => 0, 'message' => 'Nothing to trace (already traced recently)'];
        }
        // ~2 credits per matched parcel (1 property + 1 owner); keep a margin
        $left = self::creditsLeft($creditClient);
        $room = intdiv($left, 3);
        if ($room <= 0) {
            return ['submitted' => 0, 'matched' => 0, 'credits' => 0, 'message' => "Monthly credit cap reached ($left DealMachine credits left)"];
        }
        $parcelIds = array_slice($parcelIds, 0, min($room, 250));

        $dm = new DealMachine($key);
        $props = [];
        $in = implode(',', array_fill(0, count($parcelIds), '?'));
        foreach (Db::all("SELECT parcel_id, county, workspace_id, apn, address, municipality, zip FROM properties WHERE parcel_id IN ($in)", $parcelIds) as $p) {
            $props[$p['parcel_id']] = $p;
        }
        if (!$props) {
            return ['submitted' => 0, 'matched' => 0, 'credits' => 0, 'message' => 'Nothing to trace (unknown parcels)'];
        }

        $matched = 0;
        $credits = 0;
        try {
            // APN lookup, one call per county (DealMachine needs the county FIPS); apn column overrides parcel_id
            $misses = [];
            $byCounty = [];
            foreach ($props as $pid => $p) {
                $fips = DealMachine::FIPS[$p['county'] ?? 'WAYNE'] ?? null;
                if ($fips === null) {
                    $misses[] = $pid; // unknown county: address lookup only
                    continue;
                }
                $byCounty[$fips][(string)($p['apn'] ?: $pid)] = $pid;
            }
            foreach ($byCounty as $fips => $apnToPid) {
                $apns = array_keys($apnToPid);
                $byApn = $dm->enrichByApn($apns, 'owners', (string)$fips);
                $credits += (int)($byApn['credits']['used'] ?? 0);
                $seen = [];
                foreach ($byApn['data'] ?? [] as $i => $res) {
                    $apn = (string)($res['input']['apn'] ?? $apns[$i] ?? '');
                    $pid = $apnToPid[$apn] ?? ($apnToPid[$apns[$i] ?? ''] ?? null);
                    if ($pid === null) {
                        continue;
                    }
                    $seen[$pid] = true;
                    if (!empty($res['matched'])) {
                        self::store($pid, $res, $creditClient);
                        $matched++;
                    } else {
                        $misses[] = $pid;
                    }
                }
                // parcels missing from the reply still get the address lookup
                foreach ($apnToPid as $pid) {
                    if (!isset($seen[$pid])) {
                        $misses[] = $pid;
                    }
                }
            }

            // address fallback
            $addrMap = [];
            foreach ($misses as $pid) {
                $p = $props[$pid];
                if (trim((string)$p['address']) === '' || str_starts_with(trim((string)$p['address']), '0 ')) {
                    continue;
                }
                $city = $p['municipality'] && !str_ends_with((string)$p['municipality'], ' COUNTY') ? $p['municipality'] : '';
                $full = trim($p['address']) . ($city ? ', ' . ucwords(strtolower($city)) : '') . ', ' . Workspace::state((int)($p['workspace_id'] ?? Workspace::DETROIT)) . ($p['zip'] ? ' ' . $p['zip'] : '');
                $addrMap[$full] = $pid;
            }
            $stillMissing = array_flip($misses);
            if ($addrMap) {
                $byAddr = $dm->enrichByAddress(array_keys($addrMap));
                $credits += (int)($byAddr['credits']['used'] ?? 0);
                $keys = array_keys($addrMap);
                foreach ($byAddr['data'] ?? [] as $i => $res) {
                    $full = (string)($res['input']['full_address'] ?? $keys[$i] ?? '');
                    $pid = $addrMap[$full] ?? ($addrMap[$keys[$i]] ?? null);
                    if ($pid !== null && !empty($res['matched'])) {
                        self::store($pid, $res, $creditClient);
                        unset($stillMissing[$pid]);
                        $matched++;
                    }
                }
            }
        } catch (\Throwable $e) {
            // a later call failed: credits the earlier ones spent are still counted
            if ($credits > 0) {
                Db::run(
                    'INSERT INTO skiptrace_runs (client_id, workspace_id, user_id, trigger_type, submitted, matched, credits_used, message, created_at)
                     VALUES (?, (SELECT workspace_id FROM properties WHERE parcel_id = ?), ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                    [$creditClient, (string)array_key_first($props), $userId, $trigger, $matched, $matched, $credits,
                        mb_substr("stopped by an error, $matched matched, $credits credits: " . $e->getMessage(), 0, 250)]
                );
            }
            throw $e;
        }
        $now = gmdate('Y-m-d H:i:s');
        // anything submitted that came back neither matched nor as a miss (absent from the response) also counts
        // as tried, so "trace all" never resubmits the same parcel in a loop
        $matchedIds = array_column(Db::all(
            'SELECT parcel_id FROM properties WHERE parcel_id IN (' . implode(',', array_fill(0, count($props), '?')) . ') AND dm_matched = 1 AND traced_at >= ?',
            [...array_keys($props), gmdate('Y-m-d H:i:s', time() - 3600)]
        ), 'parcel_id');
        foreach (array_diff(array_keys($props), $matchedIds, array_keys($stillMissing)) as $pid) {
            $stillMissing[$pid] = true;
        }
        foreach (array_keys($stillMissing) as $pid) {
            Db::run('UPDATE properties SET traced_at = ?, traced_by_client_id = ?, dm_matched = 0 WHERE parcel_id = ?', [$now, $creditClient, $pid]);
        }
        $msg = sprintf('%d submitted, %d matched, %d credits', count($props), $matched, $credits);
        Db::run(
            'INSERT INTO skiptrace_runs (client_id, workspace_id, user_id, trigger_type, submitted, matched, credits_used, message, created_at)
             VALUES (?, (SELECT workspace_id FROM properties WHERE parcel_id = ?), ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [$creditClient, (string)array_key_first($props), $userId, $trigger, count($props), $matched, $credits, $msg]
        );
        return ['submitted' => count($props), 'matched' => $matched, 'credits' => $credits, 'message' => $msg];
    }

    /** [street, city, zip] from a DealMachine property result ('' street = DealMachine had none). */
    private static function dmAddress(array $r): array
    {
        $street = trim((string)($r['address'] ?? ''));
        if ($street === '' && !empty($r['full_address'])) {
            $street = trim(explode(',', (string)$r['full_address'])[0]);
        }
        $zip = substr(trim((string)($r['zip'] ?? '')), 0, 5);
        return [mb_substr($street, 0, 190), mb_substr(trim((string)($r['city'] ?? '')), 0, 80) ?: null, $zip !== '' ? $zip : null];
    }

    /** Listed for sale per DealMachine: the lead is excluded (never texted, out of lists) — Home Detroit buys off-market. */
    public static function saveMarket(string $pid, array $r): void
    {
        $listed = DealMachine::isListed($r);
        if ($listed === null) {
            return;
        }
        $type = trim((string)($r['property_type'] ?? ''));
        Db::run("UPDATE properties SET dm_listed = ?, dm_property_type = COALESCE(?, dm_property_type),
                   is_excluded = IF(? = 1, 1, is_excluded), exclude_reason = IF(? = 1, 'Listed for sale (DealMachine)', exclude_reason)
                 WHERE parcel_id = ?", [(int)$listed, $type !== '' ? mb_substr($type, 0, 80) : null, (int)$listed, (int)$listed, $pid]);
    }

    /**
     * Traced leads with no market status yet (traced before v1.19.4): looked up again by APN with no contacts (repeat
     * lookups are free), leads about to get their first text first. Returns how many were checked.
     */
    public static function refreshMarket(int $limit = 250): int
    {
        // only leads that will still be texted (an active thread): the re-check costs ~0.55 credits a lead, so traced
        // leads with no number to text are never re-checked (new traces get the market status in the same lookup)
        $rows = Db::all("SELECT p.parcel_id, MIN(p.county) AS county, MIN(p.apn) AS apn FROM properties p JOIN sms_threads t ON t.parcel_id = p.parcel_id AND t.state = 'active'
                         WHERE p.dm_matched = 1 AND p.dm_listed IS NULL
                         GROUP BY p.parcel_id ORDER BY MIN(t.step) ASC, MAX(p.score) DESC LIMIT " . max(1, min(250, $limit)));
        if (!$rows) {
            return 0;
        }
        [$key, $creditClient] = self::keyFor(null);
        $dm = new DealMachine($key);
        $credits = 0;
        $byCounty = [];
        foreach ($rows as $p) {
            $fips = DealMachine::FIPS[$p['county'] ?? 'WAYNE'] ?? null;
            if ($fips === null) {
                Db::run('UPDATE properties SET dm_listed = 0 WHERE parcel_id = ?', [$p['parcel_id']]); // no APN lookup possible
                continue;
            }
            $byCounty[$fips][(string)($p['apn'] ?: $p['parcel_id'])] = $p['parcel_id'];
        }
        foreach ($byCounty as $fips => $apnToPid) {
            $apns = array_keys($apnToPid);
            $res = $dm->enrichByApn($apns, 'none', (string)$fips);
            $credits += (int)($res['credits']['used'] ?? 0);
            foreach ($res['data'] ?? [] as $i => $r) {
                $pid = $apnToPid[(string)($r['input']['apn'] ?? $apns[$i] ?? '')] ?? null;
                if ($pid !== null && !empty($r['matched'])) {
                    self::saveMarket($pid, $r);
                }
            }
            // not found by APN (matched by address the first time): not listed as far as we know, so not retried
            Db::run('UPDATE properties SET dm_listed = 0 WHERE dm_listed IS NULL AND parcel_id IN (' . implode(',', array_fill(0, count($apnToPid), '?')) . ')', array_values($apnToPid));
        }
        if ($credits > 0) {
            // DealMachine charges a little for these re-checks: counted, so the cycle total matches DealMachine's
            Db::run(
                'INSERT INTO skiptrace_runs (client_id, workspace_id, user_id, trigger_type, submitted, matched, credits_used, message, created_at)
                 VALUES (?, (SELECT workspace_id FROM properties WHERE parcel_id = ?), NULL, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                [$creditClient, (string)$rows[0]['parcel_id'], 'market_check', count($rows), count($rows), $credits, sprintf('market status re-check: %d leads, %d credits', count($rows), $credits)]
            );
        }
        return count($rows);
    }

    /**
     * Leads traced before DealMachine's address was stored: look the property up again with no contacts
     * (repeat lookups are free on DealMachine) and keep only the address. Returns how many were handled.
     */
    public static function backfillAddresses(int $limit = 250): int
    {
        $props = [];
        foreach (Db::all('SELECT parcel_id, county, workspace_id, apn, address, municipality, zip FROM properties WHERE dm_matched = 1 AND dm_address IS NULL LIMIT ' . max(1, min(250, $limit))) as $p) {
            $props[$p['parcel_id']] = $p;
        }
        if (!$props) {
            return 0;
        }
        [$key, $creditClient] = self::keyFor(null);
        $dm = new DealMachine($key);
        $credits = 0;
        $done = [];
        $save = static function (string $pid, array $res) use (&$done): void {
            Db::run('UPDATE properties SET dm_address = ?, dm_city = ?, dm_zip = ? WHERE parcel_id = ?', [...self::dmAddress($res), $pid]);
            $done[$pid] = true;
        };
        $byCounty = [];
        foreach ($props as $pid => $p) {
            $fips = DealMachine::FIPS[$p['county'] ?? 'WAYNE'] ?? null;
            if ($fips !== null) {
                $byCounty[$fips][(string)($p['apn'] ?: $pid)] = $pid;
            }
        }
        foreach ($byCounty as $fips => $apnToPid) {
            $apns = array_keys($apnToPid);
            $res = $dm->enrichByApn($apns, 'none', (string)$fips);
            $credits += (int)($res['credits']['used'] ?? 0);
            foreach ($res['data'] ?? [] as $i => $r) {
                $pid = $apnToPid[(string)($r['input']['apn'] ?? $apns[$i] ?? '')] ?? ($apnToPid[$apns[$i] ?? ''] ?? null);
                if ($pid !== null && !empty($r['matched'])) {
                    $save($pid, $r);
                }
            }
        }
        // matched by address the first time: same address lookup again
        $addrMap = [];
        foreach (array_diff_key($props, $done) as $pid => $p) {
            if (trim((string)$p['address']) === '') {
                continue;
            }
            $city = $p['municipality'] && !str_ends_with((string)$p['municipality'], ' COUNTY') ? $p['municipality'] : '';
            $addrMap[trim($p['address']) . ($city ? ', ' . ucwords(strtolower($city)) : '') . ', ' . Workspace::state((int)($p['workspace_id'] ?? Workspace::DETROIT)) . ($p['zip'] ? ' ' . $p['zip'] : '')] = $pid;
        }
        if ($addrMap) {
            $keys = array_keys($addrMap);
            $res = $dm->enrichByAddress($keys, 'none');
            $credits += (int)($res['credits']['used'] ?? 0);
            foreach ($res['data'] ?? [] as $i => $r) {
                $pid = $addrMap[(string)($r['input']['full_address'] ?? $keys[$i] ?? '')] ?? ($addrMap[$keys[$i] ?? ''] ?? null);
                if ($pid !== null && !empty($r['matched'])) {
                    $save($pid, $r);
                }
            }
        }
        // not found again: '' so they are not retried (the export falls back to the county address)
        foreach (array_keys(array_diff_key($props, $done)) as $pid) {
            Db::run("UPDATE properties SET dm_address = '' WHERE parcel_id = ?", [$pid]);
        }
        Db::run(
            'INSERT INTO skiptrace_runs (client_id, workspace_id, user_id, trigger_type, submitted, matched, credits_used, message, created_at)
             VALUES (?, (SELECT workspace_id FROM properties WHERE parcel_id = ?), NULL, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [$creditClient, (string)array_key_first($props), 'address_backfill', count($props), count($done), $credits, sprintf('address backfill: %d looked up, %d found, %d credits', count($props), count($done), $credits)]
        );
        return count($props);
    }

    private static function store(string $pid, array $r, ?int $clientId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $int = static fn($v) => ($v === null || $v === '' || !is_numeric($v) || abs((float)$v) > 2147483647) ? null : (int)round((float)$v);
        // DealMachine can send absurd numbers (e.g. equity of -50,000% on a near-zero value with a loan): keep them inside the column ranges
        $dec = static fn($v, float $max) => ($v === null || $v === '' || !is_numeric($v)) ? null : round(max(-$max, min($max, (float)$v)), 2);
        $year = $int($r['year_built'] ?? null);
        Db::run(
            'UPDATE properties SET dm_property_id = ?, dm_address = ?, dm_city = ?, dm_zip = ?, dm_estimated_value = ?, dm_equity_amount = ?, dm_equity_pct = ?, dm_loan_balance = ?, dm_owner_occupied = ?,
             dm_beds = ?, dm_baths = ?, dm_sqft = ?, dm_year_built = ?, dm_annual_tax = ?, dm_matched = 1, traced_at = ?, traced_by_client_id = ?, needs_score = 1,
             address = IF(address = \'\', ?, address), zip = COALESCE(zip, ?)
             WHERE parcel_id = ?',
            [
                $r['dm_property_id'] ?? null, ...self::dmAddress($r), $int($r['estimated_value'] ?? null), $int($r['estimated_equity_amount'] ?? null),
                $dec($r['estimated_equity_percentage'] ?? null, 9999.99),
                $int($r['total_estimated_loan_balance'] ?? null),
                isset($r['owner_occupied']) ? ((bool)$r['owner_occupied'] ? 1 : 0) : null,
                $dec($r['num_bedrooms'] ?? null, 999.9), $dec($r['num_bathrooms'] ?? null, 999.9), $int($r['living_area_sqft'] ?? null),
                ($year !== null && $year > 0 && $year < 3000) ? $year : null,
                $int($r['annual_property_tax_amount'] ?? null), $now, $clientId,
                mb_substr((string)($r['address'] ?? ''), 0, 190), $r['zip'] ?? null, $pid,
            ]
        );
        self::saveMarket($pid, $r);
        foreach ($r['contacts'] ?? [] as $c) {
            self::storeContact($pid, $c, $now);
        }
    }

    /** A property DealMachine found on the retry (DmRetry: people anchor, so only owners and address come back). */
    public static function storeRetry(string $pid, array $r, ?int $clientId): void
    {
        self::store($pid, $r, $clientId);
    }

    /** One DealMachine person with phones and emails on a lead (from a property's contacts or a name search). */
    public static function storeContact(string $pid, array $c, string $now): void
    {
        $dec = static fn($v, float $max) => ($v === null || $v === '' || !is_numeric($v)) ? null : round(max(-$max, min($max, (float)$v)), 2);
        $res = $c['residence'] ?? [];
        Db::run(
            'INSERT INTO contacts (parcel_id, dm_person_id, full_name, first_name, last_name, contact_type, is_resident, res_address, res_city, res_state, res_zip, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), first_name = VALUES(first_name), last_name = VALUES(last_name), contact_type = VALUES(contact_type),
             is_resident = VALUES(is_resident), res_address = VALUES(res_address), res_city = VALUES(res_city), res_state = VALUES(res_state), res_zip = VALUES(res_zip),
             id = LAST_INSERT_ID(id)',
            [
                $pid, $c['dm_person_id'] ?? null, self::name($c), $c['first_name'] ?? null, $c['last_name'] ?? null, $c['contact_type'] ?? null,
                isset($c['is_resident']) ? ((bool)$c['is_resident'] ? 1 : 0) : null,
                $res['address'] ?? null, $res['city'] ?? null, $res['state'] ?? null, $res['zip'] ?? null, $now,
            ]
        );
        $cid = (int)Db::pdo()->lastInsertId();
        foreach ($c['phones'] ?? [] as $ph) {
            $num = preg_replace('/\D/', '', (string)($ph['number'] ?? '')) ?? '';
            if (strlen($num) === 11 && $num[0] === '1') {
                $num = substr($num, 1);
            }
            if (strlen($num) !== 10) {
                continue;
            }
            Db::run(
                'INSERT INTO phones (contact_id, number, phone_type, carrier, is_dnc, confidence, usage_2m, usage_12m, dnc_checked_at) VALUES (?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE phone_type = VALUES(phone_type), carrier = VALUES(carrier), is_dnc = VALUES(is_dnc), confidence = VALUES(confidence),
                 usage_2m = VALUES(usage_2m), usage_12m = VALUES(usage_12m), dnc_checked_at = VALUES(dnc_checked_at)',
                [
                    $cid, $num, $ph['type'] ?? null, $ph['carrier'] ?? null,
                    array_key_exists('do_not_call', $ph) ? ((bool)$ph['do_not_call'] ? 1 : 0) : null,
                    $dec($ph['match_confidence'] ?? null, 999.999), $ph['usage_2_months'] ?? null, $ph['usage_12_months'] ?? null, $now,
                ]
            );
        }
        foreach ($c['emails'] ?? [] as $em) {
            $addr = strtolower(trim((string)($em['address'] ?? '')));
            if ($addr === '' || !str_contains($addr, '@')) {
                continue;
            }
            Db::run(
                'INSERT INTO emails (contact_id, address, confidence, verification) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE confidence = VALUES(confidence), verification = VALUES(verification)',
                [$cid, $addr, $em['match_confidence'] ?? null, $em['verification_status'] ?? null]
            );
        }
    }

    private static function name(array $c): ?string
    {
        $n = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));
        return $n !== '' ? $n : ($c['full_name'] ?? null);
    }

    /** DNC checks are not free: DealMachine bills each number it knows (Dec 2026: 1,853 credits nobody counted). */
    public static function recordDnc(int $numbers, array $res): void
    {
        $credits = (int)($res['credits']['used'] ?? 0);
        if ($credits > 0) {
            [, $client] = self::keyFor(null);
            Db::run("INSERT INTO skiptrace_runs (client_id, workspace_id, user_id, trigger_type, submitted, matched, credits_used, message, created_at)
                     VALUES (?, ?, NULL, 'dnc_check', ?, ?, ?, ?, UTC_TIMESTAMP())",
                [$client, Workspace::DETROIT, $numbers, (int)($res['totals']['matched'] ?? 0), $credits, "DNC check: $numbers numbers, $credits credits"]);
        }
    }

    /** Re-check DNC status for phones not checked in 30 days (up to 1,000 per call). */
    public static function recheckDnc(int $limit = 1000): int
    {
        $rows = Db::all('SELECT DISTINCT number FROM phones WHERE dnc_checked_at IS NULL OR dnc_checked_at < UTC_TIMESTAMP() - INTERVAL 30 DAY LIMIT ' . (int)$limit);
        if (!$rows) {
            return 0;
        }
        [$key] = self::keyFor(null);
        $res = (new DealMachine($key))->checkDnc(array_column($rows, 'number'));
        self::recordDnc(count($rows), $res);
        $now = gmdate('Y-m-d H:i:s');
        foreach ($res['data'] ?? [] as $d) {
            $num = preg_replace('/\D/', '', (string)($d['input']['number'] ?? '')) ?? '';
            if (strlen($num) === 11) {
                $num = substr($num, 1);
            }
            if (!empty($d['matched'])) {
                Db::run('UPDATE phones SET is_dnc = ?, phone_type = COALESCE(?, phone_type), dnc_checked_at = ? WHERE number = ?', [!empty($d['do_not_call']) ? 1 : 0, $d['phone_type'] ?? null, $now, $num]);
            } else {
                Db::run('UPDATE phones SET dnc_checked_at = ? WHERE number = ?', [$now, $num]);
            }
        }
        return count($rows);
    }

    /** Adds traced properties to DealMachine as prospects (client's own key if they have one). */
    public static function pushToDealMachine(array $parcelIds, ?int $clientId): string
    {
        if (!$parcelIds) {
            return 'Nothing selected';
        }
        [$key] = self::keyFor($clientId);
        $in = implode(',', array_fill(0, count($parcelIds), '?'));
        $rows = Db::all("SELECT parcel_id, dm_property_id FROM properties WHERE parcel_id IN ($in) AND dm_property_id IS NOT NULL", $parcelIds);
        if (!$rows) {
            return 'None of the selected leads are traced yet (trace them first)';
        }
        $res = (new DealMachine($key))->addProspects(array_column($rows, 'dm_property_id'));
        Db::run("UPDATE properties SET pushed_to_dm_at = UTC_TIMESTAMP() WHERE parcel_id IN ($in)", $parcelIds);
        $d = $res['data'] ?? [];
        return sprintf('Sent to DealMachine: %d new, %d already there, %d reactivated', (int)($d['created'] ?? 0), (int)($d['existing'] ?? 0), (int)($d['reactivated'] ?? 0));
    }
}
