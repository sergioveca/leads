<?php
declare(strict_types=1);

namespace Leads;

/**
 * Tracerfy: second skip tracer, for DealMachine's misses (docs/tracerfy.md). Pay per hit, misses free.
 *
 * Nothing is ever sent without approval: an admin approves a job on /tracerfy (which leads, trace type, the most it
 * can cost); the cron then submits it as ONE batch (Tracerfy's terms forbid single-row calls), polls the queue and
 * imports the owners and phones. New numbers stay blocked (is_dnc = 1) until DealMachine's free DNC check clears
 * them, so nothing is texted before it is checked. Leads with a new textable mobile become "already traced" leads the
 * SMS planner texts for free.
 */
final class Tracerfy
{
    /** credits per hit: normal needs the owner's name and mailing address, advanced finds the owner itself */
    public const TYPES = ['advanced' => 2, 'normal' => 1];
    public const MAX_JOB = 2500;
    /** DNC scrub of new mobiles: 1 credit a phone, at most 5 mobiles a lead */
    public const SCRUB_MAX = 5;

    /** Tests: fn(string $method, string $path, array|null $fields): array{status:int, body:array} */
    public static $fake = null;

    public static function configured(): bool
    {
        return self::$fake !== null || trim((string)Env::get('TRACERFY_API_KEY', '')) !== '';
    }

    public static function price(): float
    {
        return (float)Costs::setting('cost_tf_credit');
    }

    /** Base URL; $v2 for the DNC endpoints (same host, /v2/api). */
    private static function base(bool $v2 = false): string
    {
        $base = rtrim((string)Env::get('TRACERFY_BASE_URL', 'https://tracerfy.com/v1/api'), '/');
        return $v2 ? str_replace('/v1/api', '/v2/api', $base) : $base;
    }

    /** $path starting "v2:" goes to /v2/api; $json sends the fields as a JSON body instead of a form. */
    private static function call(string $method, string $path, ?array $fields = null, bool $json = false): array
    {
        if (self::$fake !== null) {
            $r = (self::$fake)($method, $path, $fields);
            $status = (int)$r['status'];
            $data = $r['body'];
        } else {
            $v2 = str_starts_with($path, 'v2:');
            $headers = ['Accept: application/json', 'Authorization: Bearer ' . Env::get('TRACERFY_API_KEY', '')];
            if ($json) {
                $headers[] = 'Content-Type: application/json';
            }
            $r = Http::request($method, self::base($v2) . ($v2 ? substr($path, 3) : $path), $headers, $json ? (string)json_encode($fields) : $fields, 60);
            $status = $r['status'];
            $data = json_decode($r['body'], true);
        }
        if ($status >= 400 || !is_array($data)) {
            $msg = is_array($data) ? (string)($data['error'] ?? $data['detail'] ?? $data['message'] ?? json_encode($data)) : 'bad reply';
            throw new \RuntimeException("Tracerfy $method $path: HTTP $status: " . mb_substr($msg, 0, 300));
        }
        return $data;
    }

    /** Credits left on the Tracerfy account (null when it can't be read). */
    public static function balance(): ?int
    {
        try {
            $a = self::call('GET', '/analytics/');
            return isset($a['balance']) ? (int)$a['balance'] : null;
        } catch (\Throwable $e) {
            Log::error('tracerfy balance: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * DealMachine's misses worth a second trace: Home Detroit leads the SMS texts (pool, New, individual owner,
     * score/stack floors, never texted), traced by DealMachine without a textable mobile, never sent to Tracerfy,
     * with a street address and not in an approved job yet. Since v1.23.0 a lead is only offered once the free DealMachine
     * retry (DmRetry: cleaned address, owner-name search) has had its turn, while that retry is on.
     */
    public static function where(bool $afterRetry = true): array
    {
        $f = LeadQuery::filters(['ws' => Workspace::DETROIT, 'view' => 'pool', 'status' => 'new', 'min' => (int)Sms::setting('sms_min_score'),
            'all' => ['individual'], 'stack' => (int)Sms::setting('sms_min_stack'), 'texted' => 'never']);
        [$w, $p] = LeadQuery::where($f);
        $w .= " AND p.traced_at IS NOT NULL AND p.tf_traced_at IS NULL AND p.address <> '' AND p.address NOT LIKE '0 %'
                AND NOT EXISTS (SELECT 1 FROM contacts c JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number
                    WHERE c.parcel_id = p.parcel_id AND ph.phone_type = 'wireless' AND COALESCE(ph.is_dnc, 0) = 0 AND o.id IS NULL)";
        if ($afterRetry && DmRetry::enabled()) {
            $w .= ' AND p.dm_retry_at IS NOT NULL';
        }
        $queued = [];
        foreach (Db::all("SELECT sent FROM tracerfy_jobs WHERE status IN ('approved', 'submitted')") as $j) {
            foreach (json_decode((string)$j['sent'], true) ?: [] as $r) {
                $queued[] = (string)$r['pid'];
            }
        }
        if ($queued) {
            $w .= ' AND p.parcel_id NOT IN (' . implode(',', array_fill(0, count($queued), '?')) . ')';
            $p = array_merge($p, $queued);
        }
        return [$w, $p];
    }

    public static function candidates(): int
    {
        [$w, $p] = self::where();
        return (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $w", $p);
    }

    /** City for a property, as DealMachine's address lookup uses it. */
    private static function city(array $p): string
    {
        $m = (string)($p['municipality'] ?? '');
        if ($m !== '' && !str_ends_with($m, ' COUNTY')) {
            return ucwords(strtolower($m));
        }
        return ($p['county'] ?? 'WAYNE') === 'WAYNE' ? 'Detroit' : '';
    }

    /** "SMITH, JOHN A" / "JOHN A SMITH" → [first, last] */
    public static function splitName(string $owner): array
    {
        $o = trim(preg_replace('/\s+/', ' ', preg_replace('/\b(ET\s?AL|ETUX|ET\s?UX|JR|SR|II|III)\b\.?/i', '', $owner) ?? '') ?? '');
        $o = trim(explode('&', $o)[0]);
        if (str_contains($o, ',')) {
            [$last, $rest] = array_map('trim', explode(',', $o, 2));
            return [ucwords(strtolower(explode(' ', $rest)[0] ?? '')), ucwords(strtolower($last))];
        }
        $parts = explode(' ', $o);
        return [ucwords(strtolower($parts[0] ?? '')), ucwords(strtolower(count($parts) > 1 ? end($parts) : ''))];
    }

    /**
     * Approves a job: the best-scored $n candidates, a newly published list first (e.g. Macomb 2027, as the SMS does). Nothing is sent here; the cron sends it.
     *
     * @return array{id:int, leads:int, max_cost:float}
     */
    public static function approve(int $n, string $type, ?int $userId): array
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Unknown trace type');
        }
        $n = max(1, min(self::MAX_JOB, $n));
        [$w, $p] = self::where();
        $rows = Db::all("SELECT p.parcel_id, p.address, p.municipality, p.county, p.zip, p.owner1, p.mail_address, p.mail_city, p.mail_state, p.mail_zip
                         FROM properties p WHERE $w ORDER BY CASE WHEN " . Sms::FRESH_LIST_SQL . " THEN 0 ELSE 1 END, p.score DESC, p.parcel_id LIMIT $n", $p);
        if (!$rows) {
            throw new \RuntimeException('No DealMachine misses left to trace.');
        }
        $sent = [];
        foreach ($rows as $r) {
            [$first, $last] = self::splitName((string)$r['owner1']);
            // cleaned like the DealMachine retry (unit split off, ranges, leading zeros); the import matches on what was sent
            [$street, $unit] = DmRetry::cleanStreet((string)$r['address']);
            [$mailStreet, $mailUnit] = DmRetry::cleanStreet((string)($r['mail_address'] ?: $r['address']));
            $sent[] = [
                'pid' => (string)$r['parcel_id'], 'address' => $street !== '' ? trim($street . ' ' . ($unit ?? '')) : trim((string)$r['address']), 'city' => self::city($r), 'state' => 'MI',
                'zip' => substr((string)$r['zip'], 0, 5), 'first_name' => $first, 'last_name' => $last,
                'mail_address' => $mailStreet !== '' ? trim($mailStreet . ' ' . ($mailUnit ?? '')) : trim((string)($r['mail_address'] ?: $r['address'])), 'mail_city' => trim((string)($r['mail_city'] ?: self::city($r))),
                'mail_state' => trim((string)($r['mail_state'] ?: 'MI')), 'mailing_zip' => substr((string)($r['mail_zip'] ?: $r['zip']), 0, 5),
            ];
        }
        $max = round(count($sent) * (self::TYPES[$type] + self::SCRUB_MAX) * self::price(), 2);
        Db::run('INSERT INTO tracerfy_jobs (workspace_id, status, trace_type, leads, max_cost, sent, approved_by, approved_at) VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [Workspace::DETROIT, 'approved', $type, count($sent), $max, json_encode($sent), $userId]);
        return ['id' => (int)Db::pdo()->lastInsertId(), 'leads' => count($sent), 'max_cost' => $max];
    }

    public static function cancel(int $id): bool
    {
        return Db::run("UPDATE tracerfy_jobs SET status = 'cancelled', done_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'approved'", [$id])->rowCount() > 0;
    }

    public static function jobs(int $limit = 30): array
    {
        return Db::all('SELECT id, status, trace_type, leads, max_cost, matched, mobiles, credits, cost, message, approved_at, submitted_at, done_at
                        FROM tracerfy_jobs ORDER BY id DESC LIMIT ' . (int)$limit);
    }

    /** Cron step: sends approved jobs (one batch each) and imports finished ones. */
    public static function tick(): string
    {
        if (!self::configured() || !Db::val("SELECT 1 FROM tracerfy_jobs WHERE status IN ('approved', 'submitted', 'scrub', 'scrubbing') LIMIT 1")) {
            return 'idle';
        }
        $said = [];
        foreach (Db::all("SELECT * FROM tracerfy_jobs WHERE status = 'approved' ORDER BY id LIMIT 3") as $j) {
            $said[] = self::submit($j);
        }
        foreach (Db::all("SELECT * FROM tracerfy_jobs WHERE status = 'scrub' ORDER BY id LIMIT 3") as $j) {
            $said[] = "job {$j['id']}: " . self::scrub($j);
        }
        foreach (Db::all("SELECT * FROM tracerfy_jobs WHERE status = 'scrubbing' AND submitted_at < UTC_TIMESTAMP() - INTERVAL 20 SECOND ORDER BY id") as $j) {
            try {
                $said[] = self::scrubResult($j);
            } catch (\Throwable $e) {
                $said[] = "job {$j['id']}: DNC scrub result: " . $e->getMessage();
            }
        }
        $pending = Db::all("SELECT * FROM tracerfy_jobs WHERE status = 'submitted' AND submitted_at < UTC_TIMESTAMP() - INTERVAL 20 SECOND ORDER BY id");
        if ($pending) {
            $queues = [];
            try {
                foreach (self::call('GET', '/queues/') as $q) {
                    $queues[(int)($q['id'] ?? 0)] = $q;
                }
            } catch (\Throwable $e) {
                return implode(' · ', [...$said, 'queues: ' . $e->getMessage()]);
            }
            foreach ($pending as $j) {
                $q = $queues[(int)$j['queue_id']] ?? null;
                if ($q !== null && empty($q['pending'])) {
                    $said[] = self::import($j, $q);
                } elseif (strtotime((string)$j['submitted_at'] . ' UTC') < time() - 2 * 86400) {
                    Db::run("UPDATE tracerfy_jobs SET status = 'failed', message = 'Tracerfy did not finish the queue in 2 days', done_at = UTC_TIMESTAMP() WHERE id = ?", [$j['id']]);
                    $said[] = "job {$j['id']}: timed out";
                }
            }
        }
        return $said ? implode(' · ', $said) : 'waiting on Tracerfy';
    }

    private static function submit(array $j): string
    {
        $sent = json_decode((string)$j['sent'], true) ?: [];
        $rows = array_map(static fn($r) => array_diff_key($r, ['pid' => 1]), $sent);
        $fields = [
            'json_data' => json_encode($rows), 'trace_type' => (string)$j['trace_type'],
            'address_column' => 'address', 'city_column' => 'city', 'state_column' => 'state', 'zip_column' => 'zip',
            'first_name_column' => 'first_name', 'last_name_column' => 'last_name',
            'mail_address_column' => 'mail_address', 'mail_city_column' => 'mail_city', 'mail_state_column' => 'mail_state', 'mailing_zip_column' => 'mailing_zip',
        ];
        try {
            $r = self::call('POST', '/trace/', $fields);
        } catch (\Throwable $e) {
            // 429 (10 batches per 5 minutes): try again next run; anything else fails the job (nothing was charged)
            if (str_contains($e->getMessage(), 'HTTP 429')) {
                return "job {$j['id']}: rate limited, retrying";
            }
            Db::run("UPDATE tracerfy_jobs SET status = 'failed', message = ?, done_at = UTC_TIMESTAMP() WHERE id = ?", [mb_substr($e->getMessage(), 0, 500), $j['id']]);
            Sms::alert("Tracerfy job {$j['id']} failed: " . $e->getMessage(), null);
            return "job {$j['id']}: failed";
        }
        Db::run("UPDATE tracerfy_jobs SET status = 'submitted', queue_id = ?, submitted_at = UTC_TIMESTAMP(), message = ? WHERE id = ?",
            [(int)($r['queue_id'] ?? 0), 'Queue ' . (int)($r['queue_id'] ?? 0) . ': ' . (int)($r['rows_uploaded'] ?? 0) . ' rows uploaded', $j['id']]);
        return "job {$j['id']}: sent " . count($rows) . ' leads';
    }

    /** "11986 W OUTER DR" → "11986 W OUTER DR"; "11986 West Outer Drive" → same, for matching results to parcels */
    public static function norm(string $s): string
    {
        $s = strtoupper(preg_replace('/[^A-Za-z0-9 ]/', ' ', $s) ?? '');
        $map = ['WEST' => 'W', 'EAST' => 'E', 'NORTH' => 'N', 'SOUTH' => 'S', 'STREET' => 'ST', 'AVENUE' => 'AVE', 'AV' => 'AVE', 'DRIVE' => 'DR',
            'ROAD' => 'RD', 'BOULEVARD' => 'BLVD', 'COURT' => 'CT', 'PLACE' => 'PL', 'LANE' => 'LN', 'PARKWAY' => 'PKWY', 'TERRACE' => 'TER', 'CIRCLE' => 'CIR'];
        $words = array_map(static fn($w) => $map[$w] ?? $w, preg_split('/\s+/', trim($s)) ?: []);
        return implode(' ', $words);
    }

    /** House number + first street word that is not a direction: "11986 OUTER" */
    private static function shortKey(string $address): string
    {
        $w = explode(' ', self::norm($address));
        $num = $w[0] ?? '';
        foreach (array_slice($w, 1) as $x) {
            if (!in_array($x, ['N', 'S', 'E', 'W'], true)) {
                return $num . ' ' . $x;
            }
        }
        return $num;
    }

    private static function import(array $j, array $q): string
    {
        $sent = json_decode((string)$j['sent'], true) ?: [];
        $full = $short = [];
        foreach ($sent as $s) {
            $full[self::norm($s['address']) . '|' . self::norm($s['city'])] = $s['pid'];
            $short[self::shortKey($s['address'])][] = $s['pid'];
        }
        $records = [];
        for ($page = 1; $page <= 20; $page++) {
            $r = self::$fake !== null ? self::call('GET', '/queue/' . (int)$j['queue_id'] . '?page=' . $page)
                : self::pageOf((int)$j['queue_id'], $page);
            $records = array_merge($records, $r);
            if (count($r) < 10000) {
                break;
            }
        }
        $now = gmdate('Y-m-d H:i:s');
        $found = [];
        $newNumbers = [];
        foreach ($records as $rec) {
            $pid = $full[self::norm((string)($rec['address'] ?? '')) . '|' . self::norm((string)($rec['city'] ?? ''))] ?? null;
            if ($pid === null) {
                $c = $short[self::shortKey((string)($rec['address'] ?? ''))] ?? [];
                $pid = count($c) === 1 ? $c[0] : null;
            }
            if ($pid === null || isset($found[$pid])) {
                continue;
            }
            $phones = [];
            foreach (['mobile_1', 'mobile_2', 'mobile_3', 'mobile_4', 'mobile_5'] as $k) {
                $phones[] = [(string)($rec[$k] ?? ''), 'wireless'];
            }
            foreach (['landline_1', 'landline_2', 'landline_3'] as $k) {
                $phones[] = [(string)($rec[$k] ?? ''), 'landline'];
            }
            $pt = strtolower((string)($rec['primary_phone_type'] ?? ''));
            $phones[] = [(string)($rec['primary_phone'] ?? ''), $pt === 'mobile' ? 'wireless' : ($pt === 'landline' ? 'landline' : null)];
            $nums = [];
            foreach ($phones as [$raw, $type]) {
                $n = preg_replace('/\D/', '', $raw) ?? '';
                if (strlen($n) === 11 && $n[0] === '1') {
                    $n = substr($n, 1);
                }
                if (strlen($n) === 10 && !isset($nums[$n])) {
                    $nums[$n] = $type;
                }
            }
            $found[$pid] = true;
            $first = trim((string)($rec['first_name'] ?? ''));
            $last = trim((string)($rec['last_name'] ?? ''));
            Db::run(
                'INSERT INTO contacts (parcel_id, dm_person_id, full_name, first_name, last_name, contact_type, is_resident, res_address, res_city, res_state, res_zip, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, NULL, ?)
                 ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), first_name = VALUES(first_name), last_name = VALUES(last_name),
                   res_address = VALUES(res_address), res_city = VALUES(res_city), res_state = VALUES(res_state), id = LAST_INSERT_ID(id)',
                [$pid, 'tf', trim("$first $last") ?: null, $first ?: null, $last ?: null, 'tracerfy',
                    ($rec['mail_address'] ?? '') ?: null, ($rec['mail_city'] ?? '') ?: null, ($rec['mail_state'] ?? '') ?: null, $now]
            );
            $cid = (int)Db::pdo()->lastInsertId();
            foreach ($nums as $n => $type) {
                // blocked until the DNC check below clears it
                Db::run('INSERT INTO phones (contact_id, number, phone_type, carrier, is_dnc, dnc_checked_at) VALUES (?, ?, ?, NULL, 1, NULL)
                         ON DUPLICATE KEY UPDATE phone_type = COALESCE(phone_type, VALUES(phone_type))', [$cid, $n, $type]);
                $newNumbers[$n] = true;
            }
        }
        foreach ($sent as $s) {
            Db::run('UPDATE properties SET tf_traced_at = ?, tf_matched = ? WHERE parcel_id = ?', [$now, isset($found[$s['pid']]) ? 1 : 0, $s['pid']]);
        }
        $checked = self::dncCheck(array_keys($newNumbers));
        $credits = isset($q['credits_deducted']) ? (int)$q['credits_deducted'] : count($found) * (self::TYPES[$j['trace_type']] ?? 1);
        $msg = sprintf('%d of %d found, %d credits · DealMachine DNC check: %s', count($found), count($sent), $credits, $checked);
        Db::run("UPDATE tracerfy_jobs SET status = 'scrub', matched = ?, credits = ?, cost = ?, message = ? WHERE id = ?",
            [count($found), $credits, round($credits * self::price(), 2), $msg, $j['id']]);
        $j = Db::one('SELECT * FROM tracerfy_jobs WHERE id = ?', [$j['id']]);
        return "job {$j['id']}: $msg · " . self::scrub($j);
    }

    /** The job's new mobiles DealMachine couldn't check (still blocked, never checked), not opted out. */
    private static function unchecked(array $j): array
    {
        $pids = [];
        foreach (json_decode((string)$j['sent'], true) ?: [] as $s) {
            $pids[] = (string)$s['pid'];
        }
        if (!$pids) {
            return [];
        }
        return array_column(Db::all("SELECT DISTINCT ph.number FROM contacts c JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number
            WHERE c.parcel_id IN (" . implode(',', array_fill(0, count($pids), '?')) . ") AND c.dm_person_id = 'tf'
              AND ph.phone_type = 'wireless' AND ph.is_dnc = 1 AND ph.dnc_checked_at IS NULL AND o.id IS NULL", $pids), 'number');
    }

    /**
     * Tracerfy's DNC scrub (federal + state DNC, TCPA litigators; 1 credit a phone) for the mobiles DealMachine's free
     * check doesn't know; part of the approved job (its "at most" includes it). No mobiles left: the job is done.
     */
    private static function scrub(array $j): string
    {
        $phones = self::unchecked($j);
        if (!$phones) {
            return self::finish($j, 0);
        }
        try {
            $r = self::call('POST', '/dnc/scrub/', ['phones' => array_values($phones)], true);
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'HTTP 429')) {
                return 'DNC scrub rate limited, retrying';
            }
            Db::run("UPDATE tracerfy_jobs SET status = 'failed', message = CONCAT(COALESCE(message, ''), ?), done_at = UTC_TIMESTAMP() WHERE id = ?",
                [' · DNC scrub failed: ' . mb_substr($e->getMessage(), 0, 200), $j['id']]);
            Sms::alert("Tracerfy job {$j['id']}: DNC scrub failed, its new numbers stay blocked: " . $e->getMessage(), null);
            return 'DNC scrub failed';
        }
        Db::run("UPDATE tracerfy_jobs SET status = 'scrubbing', dnc_queue_id = ?, submitted_at = UTC_TIMESTAMP() WHERE id = ?", [(int)($r['dnc_queue_id'] ?? 0), $j['id']]);
        return 'DNC scrub sent: ' . count($phones) . ' mobiles';
    }

    /** A finished DNC scrub: clean mobiles become textable, flagged ones stay blocked. */
    private static function scrubResult(array $j): string
    {
        $q = self::call('GET', '/dnc/queue/' . (int)$j['dnc_queue_id']);
        if (!empty($q['pending'])) {
            return "job {$j['id']}: DNC scrub running";
        }
        $rows = self::csv((string)($q['download_url'] ?? ''));
        $now = gmdate('Y-m-d H:i:s');
        $clean = $flagged = 0;
        $yes = static fn($v) => in_array(strtoupper(trim((string)$v)), ['Y', 'YES', 'TRUE', '1'], true);
        foreach ($rows as $r) {
            $n = preg_replace('/\D/', '', (string)($r['phone'] ?? '')) ?? '';
            if (strlen($n) === 11 && $n[0] === '1') {
                $n = substr($n, 1);
            }
            if (strlen($n) !== 10) {
                continue;
            }
            $ok = $yes($r['is_clean'] ?? '') && !$yes($r['national_dnc'] ?? '') && !$yes($r['state_dnc'] ?? '') && !$yes($r['litigator'] ?? '');
            Db::run('UPDATE phones SET is_dnc = ?, dnc_checked_at = ? WHERE number = ? AND dnc_checked_at IS NULL', [$ok ? 0 : 1, $now, $n]);
            $ok ? $clean++ : $flagged++;
        }
        $credits = (int)($q['credits_deducted'] ?? ($clean + $flagged));
        Db::run('UPDATE tracerfy_jobs SET dnc_credits = ? WHERE id = ?', [$credits, $j['id']]);
        $j['message'] .= sprintf(' · Tracerfy DNC scrub: %d clean, %d flagged, %d credits', $clean, $flagged, $credits);
        return self::finish($j, $credits);
    }

    private static function finish(array $j, int $dncCredits): string
    {
        $pids = [];
        foreach (json_decode((string)$j['sent'], true) ?: [] as $s) {
            $pids[] = (string)$s['pid'];
        }
        $mobiles = !$pids ? 0 : (int)Db::val("SELECT COUNT(DISTINCT ph.number) FROM contacts c JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number
            WHERE c.parcel_id IN (" . implode(',', array_fill(0, count($pids), '?')) . ") AND c.dm_person_id = 'tf'
              AND ph.phone_type = 'wireless' AND ph.is_dnc = 0 AND o.id IS NULL", $pids);
        $credits = (int)$j['credits'] + $dncCredits;
        $cost = round($credits * self::price(), 2);
        $msg = (string)$j['message'];
        Db::run("UPDATE tracerfy_jobs SET status = 'done', mobiles = ?, cost = ?, message = ?, done_at = UTC_TIMESTAMP() WHERE id = ?",
            [$mobiles, $cost, mb_substr($msg, 0, 500), $j['id']]);
        Sms::alert(sprintf('Tracerfy job %d done: %d of %d DealMachine misses found, %d new textable mobiles (DNC checked), $%.2f. The planner texts them as already-traced leads.',
            $j['id'], (int)$j['matched'], (int)$j['leads'], $mobiles, $cost), null);
        return "job {$j['id']}: done, $mobiles textable mobiles, $" . $cost;
    }

    /** A Tracerfy result CSV (download link) as rows keyed by header. */
    private static function csv(string $url): array
    {
        if ($url === '') {
            throw new \RuntimeException('Tracerfy DNC scrub finished without a download link');
        }
        if (self::$fake !== null) {
            $body = (string)(self::$fake)('CSV', $url, null)['body'];
        } else {
            $r = Http::request('GET', $url, [], null, 90);
            if ($r['status'] >= 400) {
                throw new \RuntimeException("Tracerfy CSV download: HTTP {$r['status']}");
            }
            $body = $r['body'];
        }
        $lines = preg_split('/\r\n|\n|\r/', trim($body)) ?: [];
        $head = array_map(static fn($h) => strtolower(trim((string)$h)), str_getcsv((string)array_shift($lines)));
        $rows = [];
        foreach ($lines as $l) {
            if (trim($l) !== '') {
                $v = str_getcsv($l);
                $rows[] = array_combine($head, array_pad(array_slice($v, 0, count($head)), count($head), ''));
            }
        }
        return $rows;
    }

    /** GET /queue/{id} with the X-Page header (10,000 records a page). */
    private static function pageOf(int $queueId, int $page): array
    {
        $base = rtrim((string)Env::get('TRACERFY_BASE_URL', 'https://tracerfy.com/v1/api'), '/');
        $r = Http::request('GET', "$base/queue/$queueId", ['Accept: application/json', 'Authorization: Bearer ' . Env::get('TRACERFY_API_KEY', ''), 'X-Page: ' . $page], null, 90);
        $data = json_decode($r['body'], true);
        if ($r['status'] >= 400 || !is_array($data)) {
            throw new \RuntimeException("Tracerfy queue $queueId page $page: HTTP {$r['status']}");
        }
        return $data;
    }

    /**
     * DealMachine's free DNC + line-type check for the new numbers. Cleared numbers become textable; numbers
     * DealMachine doesn't know stay blocked. Returns e.g. "12 of 14".
     */
    private static function dncCheck(array $numbers): string
    {
        if (!$numbers) {
            return '0 of 0';
        }
        // numbers come from array keys, where PHP turns "3135551234" into an int: DealMachine wants strings (HTTP 400)
        $numbers = array_map('strval', array_values($numbers));
        $ok = 0;
        try {
            $dm = self::$fake === null ? new DealMachine(SkipTrace::keyFor(null)[0]) : null;
            $now = gmdate('Y-m-d H:i:s');
            foreach (array_chunk($numbers, 1000) as $chunk) {
                $res = $dm ? $dm->checkDnc($chunk) : (self::$fake)('DNC', '', $chunk)['body'];
                if ($dm) {
                    SkipTrace::recordDnc(count($chunk), $res);
                }
                foreach ($res['data'] ?? [] as $d) {
                    $num = preg_replace('/\D/', '', (string)($d['input']['number'] ?? '')) ?? '';
                    if (strlen($num) === 11) {
                        $num = substr($num, 1);
                    }
                    if (!empty($d['matched'])) {
                        Db::run('UPDATE phones SET is_dnc = ?, phone_type = COALESCE(?, phone_type), carrier = COALESCE(?, carrier), dnc_checked_at = ? WHERE number = ?',
                            [!empty($d['do_not_call']) ? 1 : 0, $d['phone_type'] ?? null, $d['carrier'] ?? null, $now, $num]);
                        $ok++;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('tracerfy dnc check: ' . $e->getMessage());
            return "$ok of " . count($numbers) . ' (' . mb_substr($e->getMessage(), 0, 120) . ')';
        }
        return "$ok of " . count($numbers) . ($ok < count($numbers) ? ' (the rest unknown to DealMachine)' : '');
    }
}
