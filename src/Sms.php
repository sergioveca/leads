<?php
declare(strict_types=1);

namespace Leads;

/**
 * SMS for Home Detroit inside Leads (docs/sms.md).
 *
 * - One thread per phone number: the day 0 text, then up to 3 follow-ups (day 3, 7, 14 by default). Any reply,
 *   an opt-out, a failed delivery, a Podio push, DNC, or a dead lead stops the follow-ups.
 * - The cron sends what is due (dispatch), paced over the sending window (weekdays 9-5 Detroit time by default,
 *   every setting is on the SMS page) and capped per day.
 * - Telnyx webhooks land on /telnyx/webhook; every event is also forwarded unchanged to the current SMS app
 *   (TELNYX_FORWARD_URL), which keeps posting the Slack cards. Failed forwards are retried by the cron.
 * - Auto mode picks each sending day's new contacts from the lead pool, skip traces them, and (after approval,
 *   if required) texts them, aiming for sms_target_leads leads a day.
 */
final class Sms
{
    public const TZ = 'America/Detroit';

    public const TEMPLATES = [
        "Hey it's Ron with Home Detroit, would you consider an offer on {address} if price and terms made sense?",
        'Hi, Ron with Home Detroit again. regarding {address}, would you even consider selling it?',
        '{first_name}, checking back on {address}, are you open to receiving an offer on it?',
        'Last note from Ron at Home Detroit about {address}. If you ever would consider an offer, just reply here.',
    ];

    public const DEFAULTS = [
        'sms_enabled' => '0',            // master switch: nothing is sent while off
        'sms_days' => '1,2,3,4,5',       // ISO weekdays (1 = Monday)
        'sms_start' => '09:00',          // Detroit time
        'sms_end' => '17:00',
        'sms_daily_cap' => '900',        // every text of the day (T-Mobile allows the whole 10DLC brand 2,000 a day)
        'sms_max_per_run' => '60',       // per cron run (every 10 minutes)
        'sms_pace' => '1',               // 1 = spread the day's due texts over the window; 0 = send them as fast as allowed
        'sms_gap_min' => '5',            // random pause between two texts, in seconds (the SMS app's rhythm: 5-35 s, median 20 s);
        'sms_gap_max' => '35',           // 0 and 0 = no pause (0.3 s). bin/sms.php sends every minute with these gaps
        'sms_followup_days' => '3,7,14', // days after the first text
        'sms_auto' => '0',               // auto mode: pick, trace and queue new contacts every sending day
        'sms_auto_approval' => '1',      // 1 = each day's batch waits for "Approve and send"
        'sms_target_leads' => '15',      // leads a day auto mode aims for
        'sms_new_min' => '50',           // new contacts a day, lower bound
        'sms_new_max' => '255',          // upper bound
        'sms_ramp' => '100,180',         // upper bound in the 1st and 2nd week of auto mode (5 sending days each)
        'sms_min_score' => '50',         // lead score a lead needs to be picked (scores stack the signals)
        'sms_min_stack' => '0',          // motivators a lead needs on top (0 = score only)
        'sms_explore_pct' => '20',       // share of the batch picked at random among eligible leads (learning)
        'sms_plan_hour' => '7',          // Detroit hour when the day's batch is built
    ];

    public const STOP_WORDS = ['STOP', 'STOPALL', 'STOP ALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT', 'REMOVE', 'OPTOUT', 'OPT OUT', 'REVOKE'];
    public const START_WORDS = ['START', 'UNSTOP', 'YES START'];

    /** Telnyx error codes that mean this number can't get texts (stop the thread). */
    private const DEAD_CODES = ['40001', '40002', '40003', '40008', '40012', '40013', '40300', '40301', '40310', '40311'];

    public static function setting(string $key): string
    {
        return (string)Db::setting($key, self::TEMPLATES_KEYS()[$key] ?? self::DEFAULTS[$key] ?? '');
    }

    /** sms_tpl_0..3 default to TEMPLATES. */
    private static function TEMPLATES_KEYS(): array
    {
        $out = [];
        foreach (self::TEMPLATES as $i => $t) {
            $out["sms_tpl_$i"] = $t;
        }
        return $out;
    }

    public static function settings(): array
    {
        $all = [];
        foreach (array_keys(self::DEFAULTS + self::TEMPLATES_KEYS()) as $k) {
            $all[$k] = self::setting($k);
        }
        return $all;
    }

    /** Saves the SMS page form (unknown keys ignored, values cleaned). */
    public static function saveSettings(array $in): void
    {
        $int = static fn(string $k, int $min, int $max) => Db::setSetting($k, (string)max($min, min($max, (int)($in[$k] ?? self::DEFAULTS[$k]))));
        Db::setSetting('sms_enabled', !empty($in['sms_enabled']) ? '1' : '0');
        Db::setSetting('sms_auto', !empty($in['sms_auto']) ? '1' : '0');
        Db::setSetting('sms_auto_approval', !empty($in['sms_auto_approval']) ? '1' : '0');
        Db::setSetting('sms_pace', !empty($in['sms_pace']) ? '1' : '0');
        $days = array_values(array_unique(array_filter(array_map('intval', (array)($in['sms_days'] ?? [])), static fn($d) => $d >= 1 && $d <= 7)));
        sort($days);
        Db::setSetting('sms_days', implode(',', $days));
        foreach (['sms_start', 'sms_end'] as $k) {
            $v = (string)($in[$k] ?? '');
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $v, $m)) {
                Db::setSetting($k, sprintf('%02d:%02d', $m[1], $m[2]));
            }
        }
        // texts only between 9 a.m. and 9 p.m. (docs/compliance.md), whatever is typed
        if (self::setting('sms_start') < '09:00') {
            Db::setSetting('sms_start', '09:00');
        }
        if (self::setting('sms_end') > '21:00') {
            Db::setSetting('sms_end', '21:00');
        }
        $int('sms_daily_cap', 0, 2000);
        $int('sms_gap_min', 0, 120);
        $int('sms_gap_max', 0, 300);
        if ((int)self::setting('sms_gap_max') < (int)self::setting('sms_gap_min')) {
            Db::setSetting('sms_gap_max', self::setting('sms_gap_min'));
        }
        $int('sms_max_per_run', 1, 300);
        $int('sms_target_leads', 1, 200);
        $int('sms_new_min', 0, 2000);
        $int('sms_new_max', 0, 2000);
        $int('sms_min_stack', 0, 6);
        $int('sms_min_score', 0, 100);
        $int('sms_explore_pct', 0, 100);
        $int('sms_plan_hour', 0, 12);
        $fu = array_values(array_filter(array_map('intval', preg_split('/[^\d]+/', (string)($in['sms_followup_days'] ?? '')) ?: []), static fn($d) => $d > 0 && $d <= 90));
        sort($fu);
        Db::setSetting('sms_followup_days', implode(',', array_slice(array_unique($fu), 0, 3)));
        $ramp = array_values(array_filter(array_map('intval', preg_split('/[^\d]+/', (string)($in['sms_ramp'] ?? '')) ?: []), static fn($d) => $d > 0));
        Db::setSetting('sms_ramp', implode(',', array_slice($ramp, 0, 4)));
        foreach (array_keys(self::TEMPLATES) as $i) {
            $t = trim(str_replace(["\r\n", "\r"], "\n", (string)($in["sms_tpl_$i"] ?? '')));
            Db::setSetting("sms_tpl_$i", $t !== '' ? mb_substr($t, 0, 480) : self::TEMPLATES[$i]);
        }
    }

    // ------------------------------------------------------------------ time window

    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
    }

    /** "Mon–Fri 9 a.m.–5 p.m. Detroit time" from the sending settings. */
    public static function windowLabel(): string
    {
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $d = self::days();
        sort($d);
        $days = $d === [1, 2, 3, 4, 5] ? 'Mon–Fri' : ($d === [1, 2, 3, 4, 5, 6, 7] ? 'every day' : implode(', ', array_map(static fn($x) => $names[$x] ?? '?', $d)));
        $t = static function (string $hhmm): string {
            [$h, $m] = array_map('intval', explode(':', $hhmm) + [1 => 0]);
            return ($h % 12 ?: 12) . ($m ? sprintf(':%02d', $m) : '') . ($h < 12 ? ' a.m.' : ' p.m.');
        };
        return $days . ' ' . $t(self::setting('sms_start')) . '–' . $t(self::setting('sms_end')) . ' Detroit time';
    }

    private static function days(): array
    {
        return array_map('intval', array_filter(explode(',', self::setting('sms_days'))));
    }

    private static function at(\DateTimeImmutable $day, string $hhmm): \DateTimeImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm) + [1 => 0]);
        return $day->setTime($h, $m);
    }

    public static function inWindow(?\DateTimeImmutable $t = null): bool
    {
        $t = ($t ?? self::now())->setTimezone(new \DateTimeZone(self::TZ));
        return in_array((int)$t->format('N'), self::days(), true)
            && $t >= self::at($t, self::setting('sms_start')) && $t < self::at($t, self::setting('sms_end'));
    }

    /** The first moment at or after $t inside the sending window (Detroit time). */
    public static function nextSlot(\DateTimeImmutable $t): \DateTimeImmutable
    {
        $t = $t->setTimezone(new \DateTimeZone(self::TZ));
        if (!self::days()) {
            return $t->modify('+10 years');
        }
        for ($i = 0; $i < 15; $i++) {
            $day = $t->modify("+$i day");
            if (!in_array((int)$day->format('N'), self::days(), true)) {
                continue;
            }
            $start = self::at($day, self::setting('sms_start'));
            $end = self::at($day, self::setting('sms_end'));
            if ($i === 0) {
                if ($t < $start) {
                    return $start;
                }
                if ($t < $end) {
                    return $t;
                }
                continue;
            }
            return $start;
        }
        return $t;
    }

    private static function utc(\DateTimeImmutable $t): string
    {
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** UTC start of today in Detroit, for "today" counts. */
    private static function todayUtc(): string
    {
        return self::utc(self::now()->setTime(0, 0));
    }

    // ------------------------------------------------------------------ messages

    /** The text for sequence step 0-3 ({first_name}, {address}: the street only). */
    public static function render(int $step, array $thread): string
    {
        $first = trim((string)($thread['first_name'] ?? ''));
        $street = trim(explode(',', (string)($thread['address'] ?? ''))[0]);
        $text = strtr(self::setting("sms_tpl_$step"), [
            '{first_name}' => $first !== '' ? $first : 'Hi',
            '{address}' => $street !== '' ? $street : 'your property',
        ]);
        return trim((string)preg_replace('/[ \t]+/', ' ', $text));
    }

    /**
     * Texts a draft campaign from Leads: records its numbers like a CSV export (Campaigns::send) and queues
     * one thread per number. Numbers that already have a thread (texted before from Leads) are skipped.
     *
     * @return array{numbers:int, properties:int, queued:int}
     */
    public static function startCampaign(int $cid, array $user, string $baseUrl): array
    {
        $r = Campaigns::send($cid, $user, $baseUrl, 'leads');
        $queued = self::enqueue($r['rows'], $cid, (int)(Db::val('SELECT workspace_id FROM campaigns WHERE id = ?', [$cid]) ?? Workspace::DETROIT));
        return ['numbers' => $r['numbers'], 'properties' => $r['properties'], 'queued' => $queued];
    }

    /** @param array $rows Exports::smsRows rows (phone, first_name, address, parcel_id) */
    public static function enqueue(array $rows, ?int $cid, int $ws): int
    {
        $next = self::utc(self::nextSlot(self::now()));
        $n = 0;
        foreach ($rows as $r) {
            $n += Db::run(
                "INSERT IGNORE INTO sms_threads (phone, workspace_id, campaign_id, parcel_id, first_name, address, step, state, next_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, 'active', ?, UTC_TIMESTAMP())",
                [Telnyx::phone10((string)$r['phone']), $ws, $cid, $r['parcel_id'] ?? null, mb_substr((string)($r['first_name'] ?? ''), 0, 80), mb_substr((string)($r['address'] ?? ''), 0, 190), $next]
            )->rowCount();
        }
        return $n;
    }

    /** Why this thread must not get another text, or null. */
    private static function blocker(array $t): ?string
    {
        $phone = $t['phone'];
        if (Db::val("SELECT 1 FROM opt_outs WHERE value = ? AND kind = 'phone'", [$phone])) {
            return 'opt_out';
        }
        if (Db::val('SELECT 1 FROM phones WHERE number = ? AND is_dnc = 1 LIMIT 1', [$phone])) {
            return 'dnc';
        }
        if (Db::val('SELECT 1 FROM podio_pushes WHERE phone = ? LIMIT 1', [$phone])) {
            return 'podio';
        }
        if ($t['parcel_id']) {
            $p = Db::one('SELECT status, exclusive_client_id FROM properties WHERE parcel_id = ?', [$t['parcel_id']]);
            if ($p && in_array($p['status'], ['dead', 'closed'], true)) {
                return 'lead_' . $p['status'];
            }
            if ($p && $p['exclusive_client_id'] !== null) {
                return 'delivered';
            }
        }
        if (Db::val("SELECT 1 FROM sms_messages WHERE phone = ? AND direction = 'inbound' LIMIT 1", [$phone])) {
            return 'reply';
        }
        return null;
    }

    public static function stop(string $phone, string $reason, string $state = 'stopped'): void
    {
        Db::run("UPDATE sms_threads SET state = ?, stop_reason = ?, next_at = NULL WHERE phone = ? AND state IN ('active', 'done')",
            [$state, $reason, Telnyx::phone10($phone)]);
    }

    /** Messages sent today (Detroit day), for the daily cap. */
    public static function sentToday(): int
    {
        return (int)Db::val("SELECT COUNT(*) FROM sms_messages WHERE direction = 'outbound' AND created_at >= ? AND status <> 'error'", [self::todayUtc()]);
    }

    /**
     * Cron step: sends what is due, paced so the day's queue spreads over the window.
     * Follow-ups go first, then new contacts. Stops at the daily cap, on a rate limit, or at $deadline.
     */
    public static function dispatch(float $deadline): string
    {
        // bin/sms.php (every minute) and the cron's sms_send step must never send the same thread twice
        if ((int)Db::val("SELECT GET_LOCK('leads_sms_dispatch', 0)") !== 1) {
            return 'another send run is going';
        }
        try {
            return self::dispatchLocked($deadline);
        } finally {
            Db::val("SELECT RELEASE_LOCK('leads_sms_dispatch')");
        }
    }

    // ------------------------------------------------------------------ always-on sender (like the SMS app's loop)
    // Leads is PHP on IIS: nothing runs between requests. The sender is a chain of web requests to /sms/worker:
    // each one sends for ~45 s (with the pauses above), then calls the next one. The 10-minute cron restarts
    // the chain if it stops (Jobs: sms_worker). One sender at a time (lock leads_sms_worker).

    /** Secret for /sms/worker, derived from server secrets (no extra .env line). */
    public static function workerToken(): string
    {
        return hash_hmac('sha256', 'leads-sms-worker', (string)Env::get('TELNYX_API_KEY', '') . '|' . (string)Env::get('DB_PASSWORD', ''));
    }

    /** Should the sender keep going: sending on and inside the window. */
    public static function workerShouldRun(): bool
    {
        return self::setting('sms_enabled') === '1' && self::inWindow() && (Telnyx::configured() || Telnyx::$fake !== null);
    }

    /** Seconds since the sender's last heartbeat (null = never ran). */
    public static function workerAge(): ?int
    {
        $beat = Db::setting('sms_worker_beat');
        return $beat ? max(0, time() - (int)strtotime($beat . ' UTC')) : null;
    }

    /** One link of the chain: sends until $deadline, then starts the next link if sending should go on. */
    public static function workerTick(float $deadline, bool $chain = true): string
    {
        if ((int)Db::val("SELECT GET_LOCK('leads_sms_worker', 0)") !== 1) {
            return 'another sender is running';
        }
        $start = self::sentToday();
        try {
            while (microtime(true) < $deadline - 1) {
                Db::setSetting('sms_worker_beat', gmdate('Y-m-d H:i:s'));
                if (!self::workerShouldRun()) {
                    break;
                }
                $before = self::sentToday();
                self::dispatch($deadline);
                if (self::sentToday() === $before) {
                    // nothing went out (nothing due, cap, or waiting out a pause): look again shortly
                    sleep((int)max(1, min(10, $deadline - microtime(true) - 1)));
                }
            }
        } finally {
            Db::val("SELECT RELEASE_LOCK('leads_sms_worker')");
        }
        $sent = self::sentToday() - $start;
        $go = self::workerShouldRun();
        if ($go && $chain) {
            self::kickWorker();
        }
        return "sent $sent" . ($go ? ($chain ? ', next run started' : '') : ', stopped (sending off or outside the window)');
    }

    /** Starts a sender run (fire and forget): a request to /sms/worker that we don't wait for. */
    public static function kickWorker(): void
    {
        if (Telnyx::$fake !== null) {
            return;
        }
        $url = rtrim((string)Env::get('APP_URL', 'https://leads.4-return.com'), '/') . '/sms/worker';
        try {
            Http::request('POST', $url, ['X-Leads-Worker: ' . self::workerToken(), 'Content-Length: 0'], '', 1);
        } catch (\Throwable) {
            // timed out on purpose: the run goes on without us
        }
    }

    /** Cron watchdog: restarts the sender if it should be running and has been quiet for 2+ minutes. */
    public static function workerWatchdog(): string
    {
        if (!self::workerShouldRun()) {
            return 'not needed (sending off or outside the window)';
        }
        $age = self::workerAge();
        if ($age !== null && $age < 120) {
            return "running (last beat {$age}s ago)";
        }
        self::kickWorker();
        return 'restarted the sender' . ($age !== null ? " (quiet for {$age}s)" : '');
    }

    private static function dispatchLocked(float $deadline): string
    {
        if (self::setting('sms_enabled') !== '1') {
            return 'off (SMS page switch)';
        }
        if (!Telnyx::configured() && Telnyx::$fake === null) {
            return 'Telnyx not configured';
        }
        $now = self::now();
        if (!self::inWindow($now)) {
            return 'outside sending window';
        }
        $capLeft = (int)self::setting('sms_daily_cap') - self::sentToday();
        if ($capLeft <= 0) {
            return 'daily cap reached';
        }
        $due = (int)Db::val("SELECT COUNT(*) FROM sms_threads WHERE state = 'active' AND next_at <= UTC_TIMESTAMP()");
        if ($due === 0) {
            return 'nothing due';
        }
        $minutesLeft = max(1, (int)ceil((self::at($now, self::setting('sms_end'))->getTimestamp() - $now->getTimestamp()) / 60));
        $runsLeft = max(1, (int)ceil($minutesLeft / 10) - 1);
        $gapMin = (int)self::setting('sms_gap_min');
        $gapMax = max($gapMin, (int)self::setting('sms_gap_max'));
        // with pauses between texts the pause itself spreads them out: each run sends what fits before its deadline
        $quota = min((int)self::setting('sms_max_per_run'), $capLeft,
            self::setting('sms_pace') === '1' && $gapMax === 0 ? max(1, (int)ceil($due / $runsLeft)) : $due);
        $threads = Db::all("SELECT * FROM sms_threads WHERE state = 'active' AND next_at <= UTC_TIMESTAMP() ORDER BY step DESC, next_at, phone LIMIT " . (int)$quota);
        $sent = $follow = $stopped = $failed = 0;
        $note = '';
        foreach ($threads as $t) {
            if (microtime(true) > $deadline) {
                break;
            }
            $why = self::blocker($t);
            if ($why !== null) {
                self::stop($t['phone'], $why, $why === 'reply' ? 'replied' : 'stopped');
                $stopped++;
                continue;
            }
            $step = (int)$t['step'];
            if ($step > 3) {
                self::stop($t['phone'], 'sequence_done', 'done');
                continue;
            }
            if ($gapMax > 0 && Telnyx::$fake === null) {
                $wait = (float)(Db::setting('sms_next_send_at') ?: 0) - microtime(true);
                if ($wait > 0) {
                    if (microtime(true) + $wait > $deadline) {
                        break; // the pause runs past this run: the next run sends it
                    }
                    usleep((int)($wait * 1e6));
                }
                // a reply, STOP or Podio push may have come in during the pause
                if (($why = self::blocker($t)) !== null) {
                    self::stop($t['phone'], $why, $why === 'reply' ? 'replied' : 'stopped');
                    $stopped++;
                    continue;
                }
            }
            $text = self::render($step, $t);
            try {
                $res = Telnyx::send($t['phone'], $text);
            } catch (TelnyxError $e) {
                if ($e->status === 429 || $e->status >= 500 || $e->status === 0 || $e->telnyxCode === 'config') {
                    $note = ' · paused this run: ' . $e->getMessage();
                    break;
                }
                Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, from_number, error, campaign_id, created_at) VALUES (?, 'outbound', ?, ?, 'error', ?, ?, ?, UTC_TIMESTAMP())",
                    [$t['phone'], $text, $step, Telnyx::from(), mb_substr($e->telnyxCode . ' ' . $e->getMessage(), 0, 255), $t['campaign_id']]);
                if ($e->telnyxCode === '40300') {
                    self::optOut($t['phone'], 'Telnyx: recipient opted out (40300)');
                }
                self::stop($t['phone'], 'send_error_' . ($e->telnyxCode ?: $e->status), 'failed');
                $failed++;
                continue;
            }
            Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, telnyx_id, from_number, campaign_id, created_at) VALUES (?, 'outbound', ?, ?, 'sent', ?, ?, ?, UTC_TIMESTAMP())",
                [$t['phone'], $text, $step, $res['id'], Telnyx::from(), $t['campaign_id']]);
            // imported threads (texted by the SMS app first) count from anchor_at, so their remaining follow-ups keep the spacing
            $anchor = ($t['anchor_at'] ?? null) ?: $t['first_sent_at'];
            $first = $anchor ? new \DateTimeImmutable($anchor, new \DateTimeZone('UTC')) : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $offsets = array_map('intval', array_filter(explode(',', self::setting('sms_followup_days'))));
            $nextStep = $step + 1;
            $next = isset($offsets[$nextStep - 1]) && $nextStep <= 3
                ? self::utc(self::nextSlot(self::at($first->setTimezone(new \DateTimeZone(self::TZ))->modify('+' . $offsets[$nextStep - 1] . ' days'), self::setting('sms_start'))))
                : null;
            Db::run("UPDATE sms_threads SET step = ?, state = ?, next_at = ?, first_sent_at = COALESCE(first_sent_at, UTC_TIMESTAMP()), last_out_at = UTC_TIMESTAMP()
                     WHERE phone = ?", [$nextStep, $next === null ? 'done' : 'active', $next, $t['phone']]);
            $sent++;
            $follow += $step > 0 ? 1 : 0;
            if (Telnyx::$fake === null) {
                if ($gapMax > 0) {
                    // the SMS app's rhythm: the next text may only go out after a random pause; stored, so it holds
                    // across runs (the next run waits out the rest of the pause before its first text)
                    Db::setSetting('sms_next_send_at', (string)(microtime(true) + random_int($gapMin, $gapMax)));
                } else {
                    usleep(300000); // ~3 a second: under Telnyx's 10/s and AT&T's 240/min
                }
            }
        }
        return "sent $sent (" . ($sent - $follow) . " first texts, $follow follow-ups)" . ($stopped ? ", $stopped stopped" : '') . ($failed ? ", $failed failed" : '') . ", $due were due" . $note;
    }

    /** A text typed on the thread page. Also ends the automatic follow-ups for this number. */
    public static function reply(string $phone, string $text, array $user): void
    {
        $phone = Telnyx::phone10($phone);
        $text = trim($text);
        if ($text === '' || strlen($phone) !== 10) {
            throw new \InvalidArgumentException('Type a message.');
        }
        if (Db::val("SELECT 1 FROM opt_outs WHERE value = ? AND kind = 'phone'", [$phone])) {
            throw new \InvalidArgumentException('This number opted out: no more texts.');
        }
        $h = (int)self::now()->format('G');
        if ($h < 9 || $h >= 21) {
            throw new \InvalidArgumentException('Texts only go out between 9 a.m. and 9 p.m. Detroit time.');
        }
        $res = Telnyx::send($phone, $text);
        Db::run("INSERT INTO sms_messages (phone, direction, body, status, telnyx_id, from_number, user_id, created_at) VALUES (?, 'outbound', ?, 'sent', ?, ?, ?, UTC_TIMESTAMP())",
            [$phone, $text, $res['id'], Telnyx::from(), $user['id'] ?? null]);
        Db::run("INSERT INTO sms_threads (phone, workspace_id, step, state, stop_reason, last_out_at, created_at) VALUES (?, 1, 0, 'replied', 'manual', UTC_TIMESTAMP(), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE last_out_at = UTC_TIMESTAMP(), unread = 0, next_at = IF(state = 'active', NULL, next_at),
                   stop_reason = IF(state = 'active', 'manual', stop_reason), state = IF(state = 'active', 'replied', state)", [$phone]);
        Auth::audit('sms_reply', $phone);
    }

    public static function optOut(string $phone, string $note): void
    {
        Db::run("INSERT IGNORE INTO opt_outs (value, kind, note, created_at) VALUES (?, 'phone', ?, UTC_TIMESTAMP())", [Telnyx::phone10($phone), mb_substr($note, 0, 255)]);
    }

    // ------------------------------------------------------------------ webhooks

    /**
     * Stores a Telnyx webhook and, when its signature checks out, applies it. Returns the stored row id
     * (for forward()). Unsigned or badly signed events are still stored and forwarded, never applied.
     */
    public static function receive(string $raw, string $signature, string $timestamp): int
    {
        $verified = Telnyx::verify($raw, $signature, $timestamp, (string)Env::get('TELNYX_PUBLIC_KEY', ''));
        $event = json_decode($raw, true);
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $eventId = isset($data['id']) ? mb_substr((string)$data['id'], 0, 64) : null;
        $dup = $eventId !== null && $verified && Db::val('SELECT 1 FROM sms_webhooks WHERE event_id = ? AND verified = 1 LIMIT 1', [$eventId]);
        Db::run('INSERT INTO sms_webhooks (event_id, event_type, verified, body, headers, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())', [
            $eventId, isset($data['event_type']) ? mb_substr((string)$data['event_type'], 0, 60) : null, $verified ? 1 : 0, $raw,
            json_encode(['telnyx-signature-ed25519' => $signature, 'telnyx-timestamp' => $timestamp]),
        ]);
        $id = (int)Db::pdo()->lastInsertId();
        if ($verified && !$dup) {
            try {
                self::apply($data);
            } catch (\Throwable $e) {
                Log::error('telnyx webhook ' . $eventId . ': ' . $e->getMessage());
            }
        }
        return $id;
    }

    /** Applies one verified event: inbound text, or a status update of a text sent from Leads. */
    public static function apply(array $data): void
    {
        $type = (string)($data['event_type'] ?? '');
        $p = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        if ($type === 'message.received') {
            $phone = Telnyx::phone10((string)($p['from']['phone_number'] ?? ''));
            $text = trim((string)($p['text'] ?? ''));
            if (strlen($phone) !== 10) {
                return;
            }
            $ins = Db::run("INSERT IGNORE INTO sms_messages (phone, direction, body, status, telnyx_id, from_number, created_at) VALUES (?, 'inbound', ?, 'received', ?, ?, UTC_TIMESTAMP())",
                [$phone, $text, isset($p['id']) ? (string)$p['id'] : null, (string)($p['to'][0]['phone_number'] ?? '')])->rowCount();
            if ($ins === 0) {
                return; // same message again
            }
            $t = Db::one('SELECT * FROM sms_threads WHERE phone = ?', [$phone]);
            if (!$t) {
                // a reply to an older text (sms.4-return.com campaigns): start a thread so it shows in the inbox
                $cn = Db::one('SELECT campaign_id, parcel_id FROM campaign_numbers WHERE phone = ? ORDER BY campaign_id DESC LIMIT 1', [$phone]);
                Db::run("INSERT IGNORE INTO sms_threads (phone, workspace_id, campaign_id, parcel_id, step, state, stop_reason, created_at) VALUES (?, 1, ?, ?, 0, 'replied', 'reply', UTC_TIMESTAMP())",
                    [$phone, $cn['campaign_id'] ?? null, $cn['parcel_id'] ?? null]);
                $t = Db::one('SELECT * FROM sms_threads WHERE phone = ?', [$phone]);
            }
            Db::run("UPDATE sms_threads SET last_in_at = UTC_TIMESTAMP(), unread = 1,
                       stop_reason = IF(state IN ('active', 'done'), 'reply', stop_reason), next_at = IF(state = 'active', NULL, next_at),
                       state = IF(state IN ('active', 'done'), 'replied', state) WHERE phone = ?", [$phone]);
            $word = strtoupper(trim((string)preg_replace('/[^A-Za-z ]/', '', $text)));
            if (in_array($word, self::STOP_WORDS, true)) {
                self::optOut($phone, 'Replied ' . $word . ' to a text');
                Db::run("UPDATE sms_threads SET state = 'stopped', stop_reason = 'opt_out' WHERE phone = ?", [$phone]);
            } elseif (in_array($word, self::START_WORDS, true)) {
                Db::run("DELETE FROM opt_outs WHERE value = ? AND kind = 'phone' AND note LIKE 'Replied %'", [$phone]);
            }
            if (!empty($t['parcel_id'])) {
                Db::run("INSERT INTO lead_events (parcel_id, kind, body, created_at) VALUES (?, 'note', ?, UTC_TIMESTAMP())",
                    [$t['parcel_id'], mb_substr('Text from ' . sprintf('(%s) %s-%s', substr($phone, 0, 3), substr($phone, 3, 3), substr($phone, 6)) . ': ' . $text, 0, 5000)]);
            }
            return;
        }
        if (in_array($type, ['message.sent', 'message.finalized'], true) && !empty($p['id'])) {
            $msg = Db::one("SELECT id, phone, status FROM sms_messages WHERE telnyx_id = ? AND direction = 'outbound'", [(string)$p['id']]);
            if (!$msg) {
                return; // sent by the other SMS app
            }
            $st = (string)($p['to'][0]['status'] ?? '');
            $err = $p['errors'][0] ?? null;
            if ($st === 'delivered') {
                Db::run("UPDATE sms_messages SET status = 'delivered', delivered_at = UTC_TIMESTAMP() WHERE id = ?", [$msg['id']]);
            } elseif (in_array($st, ['delivery_failed', 'sending_failed'], true)) {
                $code = (string)($err['code'] ?? '');
                Db::run("UPDATE sms_messages SET status = 'failed', error = ? WHERE id = ?", [mb_substr(trim($code . ' ' . ($err['title'] ?? $st)), 0, 255), $msg['id']]);
                if ($code === '40300') {
                    self::optOut($msg['phone'], 'Telnyx: recipient opted out (40300)');
                }
                self::stop($msg['phone'], 'delivery_failed' . ($code !== '' ? "_$code" : ''), 'failed');
            } elseif ($st !== '' && $msg['status'] === 'sent') {
                Db::run('UPDATE sms_messages SET status = ? WHERE id = ?', [mb_substr($st, 0, 24), $msg['id']]);
            }
        }
    }

    /** Forwards a stored webhook, unchanged, to the current SMS app (TELNYX_FORWARD_URL). */
    public static function forward(int $id, int $timeout = 8): ?int
    {
        $url = trim((string)Env::get('TELNYX_FORWARD_URL', ''));
        $w = Db::one('SELECT * FROM sms_webhooks WHERE id = ?', [$id]);
        if ($url === '' || !$w || $w['forwarded_at'] !== null) {
            return null;
        }
        $h = json_decode((string)$w['headers'], true) ?: [];
        $headers = ['Content-Type: application/json', 'X-Forwarded-By: leads.4-return.com'];
        foreach (['telnyx-signature-ed25519', 'telnyx-timestamp'] as $k) {
            if (!empty($h[$k])) {
                $headers[] = "$k: " . $h[$k];
            }
        }
        try {
            $status = Http::request('POST', $url, $headers, (string)$w['body'], $timeout)['status'];
        } catch (\Throwable $e) {
            $status = 0;
            Log::error("telnyx forward $id: " . $e->getMessage());
        }
        Db::run('UPDATE sms_webhooks SET forward_status = ?, forward_tries = forward_tries + 1, forwarded_at = IF(? BETWEEN 200 AND 299, UTC_TIMESTAMP(), NULL) WHERE id = ?',
            [$status, $status, $id]);
        return $status;
    }

    /** Cron: retries forwards that failed (or never ran) in the last 24 hours, up to 10 tries each. */
    public static function retryForwards(float $deadline): string
    {
        if (trim((string)Env::get('TELNYX_FORWARD_URL', '')) === '') {
            return 'no forward URL';
        }
        $rows = Db::all("SELECT id FROM sms_webhooks WHERE forwarded_at IS NULL AND forward_tries < 10 AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY
                         AND (forward_tries > 0 OR created_at < UTC_TIMESTAMP() - INTERVAL 2 MINUTE) ORDER BY id LIMIT 200");
        $ok = 0;
        foreach ($rows as $r) {
            if (microtime(true) > $deadline) {
                break;
            }
            $s = self::forward((int)$r['id'], 10);
            $ok += ($s !== null && $s >= 200 && $s < 300) ? 1 : 0;
        }
        return "forwarded $ok of " . count($rows) . ' waiting';
    }

    // ------------------------------------------------------------------ follow-ups for numbers the SMS app texted

    /** Tests replace the bridge call: fn(string $phone10): ?array (the SMS app's messages; null = not reachable). */
    public static $bridgeFake = null;

    private const BRIDGE_INBOUND = ['inbound', 'in', 'incoming', 'received'];
    private const BRIDGE_FAILED = ['failed', 'delivery_failed', 'sending_failed', 'undelivered', 'error', 'rejected'];

    /** Home Detroit's sent CSV campaigns (texted by the SMS app) and where their numbers stand. */
    public static function pastCampaigns(): array
    {
        return Db::all(
            "SELECT c.id, c.name, c.sent_at, c.created_at, COUNT(DISTINCT cn.phone) AS numbers,
                    COUNT(DISTINCT CASE WHEN i.phone IS NULL AND t.phone IS NULL THEN cn.phone END) AS available,
                    COUNT(DISTINCT CASE WHEN i.state = 'pending' THEN i.phone END) AS checking,
                    COUNT(DISTINCT CASE WHEN i.state = 'queued' THEN i.phone END) AS queued,
                    COUNT(DISTINCT CASE WHEN i.state = 'skipped' THEN i.phone END) AS skipped
             FROM campaigns c JOIN campaign_numbers cn ON cn.campaign_id = c.id
             LEFT JOIN sms_imports i ON i.phone = cn.phone
             LEFT JOIN sms_threads t ON t.phone = cn.phone
             WHERE c.workspace_id = 1 AND c.status = 'sent' AND c.sms_mode = 'csv'
             GROUP BY c.id, c.name, c.sent_at, c.created_at ORDER BY c.created_at DESC"
        );
    }

    /** Why imported numbers were left out, most common first. */
    public static function importSkips(): array
    {
        return Db::all("SELECT result, COUNT(*) AS n FROM sms_imports WHERE state = 'skipped' GROUP BY result ORDER BY n DESC");
    }

    /**
     * Puts the numbers of these campaigns in the check queue. The cron then asks the SMS app (read-only bridge) about
     * each one and queues only those who never replied, for the next text of the sequence.
     */
    public static function importCampaigns(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return 0;
        }
        $in = implode(',', $ids);
        return Db::run(
            "INSERT IGNORE INTO sms_imports (phone, campaign_id, parcel_id, state, created_at)
             SELECT cn.phone, MIN(cn.campaign_id), MIN(cn.parcel_id), 'pending', UTC_TIMESTAMP()
             FROM campaign_numbers cn JOIN campaigns c ON c.id = cn.campaign_id
             WHERE c.id IN ($in) AND c.workspace_id = 1 AND c.status = 'sent' AND c.sms_mode = 'csv'
               AND NOT EXISTS (SELECT 1 FROM sms_threads t WHERE t.phone = cn.phone)
             GROUP BY cn.phone"
        )->rowCount();
    }

    /** The SMS app's messages with this number (read-only bridge), [] if it has none, null if it can't be asked. */
    public static function bridgeMessages(string $phone10): ?array
    {
        if (self::$bridgeFake !== null) {
            return (self::$bridgeFake)($phone10);
        }
        $token = (string)Env::get('SMS_HISTORY_BRIDGE_TOKEN', '');
        if ($token === '') {
            return null;
        }
        try {
            $r = Http::request('GET', rtrim((string)Env::get('SMS_APP_URL', 'https://sms.4-return.com'), '/') . '/api/bridge/conversations/'
                . rawurlencode('+1' . $phone10) . '/messages', ['Accept: application/json', 'x-4return-bridge-token: ' . $token], null, 15);
        } catch (\Throwable $e) {
            Log::error('SMS bridge (follow-up import): ' . $e->getMessage());
            return null;
        }
        if ($r['status'] === 404) {
            return [];
        }
        $data = json_decode((string)$r['body'], true);
        return $r['status'] === 200 && is_array($data['messages'] ?? null) ? $data['messages'] : null;
    }

    /**
     * Cron: checks queued numbers against the SMS app. Replied, failed, opted out, DNC, in Podio, dead/delivered lead,
     * or already 4 texts: skipped. Otherwise a Leads thread continues the sequence where the SMS app left off
     * (1 text so far -> the day 3 message next), due at the next sending slot; the rest keep their spacing.
     */
    public static function processImports(float $deadline): string
    {
        $rows = Db::all("SELECT * FROM sms_imports WHERE state = 'pending' AND tries < 5 ORDER BY created_at, phone LIMIT 400");
        if (!$rows) {
            return 'nothing to check';
        }
        $offsets = array_map('intval', array_filter(explode(',', self::setting('sms_followup_days'))));
        $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $due = self::utc(self::nextSlot(self::now()));
        $queued = $skipped = 0;
        $note = '';
        foreach ($rows as $r) {
            if (microtime(true) > $deadline) {
                break;
            }
            $phone = $r['phone'];
            $why = Db::val('SELECT 1 FROM sms_threads WHERE phone = ?', [$phone]) ? 'already in a Leads sequence'
                : self::blocker(['phone' => $phone, 'parcel_id' => $r['parcel_id']]);
            $out = [];
            if ($why === null) {
                $msgs = self::bridgeMessages($phone);
                if ($msgs === null) {
                    Db::run("UPDATE sms_imports SET tries = tries + 1, checked_at = UTC_TIMESTAMP(), result = 'SMS app not reachable' WHERE phone = ?", [$phone]);
                    $note = ' · SMS app not reachable, will retry';
                    break;
                }
                $in = array_filter($msgs, static fn($m) => in_array(strtolower((string)($m['direction'] ?? '')), self::BRIDGE_INBOUND, true));
                $out = array_values(array_filter($msgs, static fn($m) => !in_array(strtolower((string)($m['direction'] ?? '')), self::BRIDGE_INBOUND, true)));
                usort($out, static fn($a, $b) => strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? '')));
                if ($in) {
                    $why = 'replied in the SMS app';
                } elseif (!$out) {
                    $why = 'no texts in the SMS app';
                } elseif (in_array(strtolower((string)($out[count($out) - 1]['status'] ?? '')), self::BRIDGE_FAILED, true)) {
                    $why = 'last text not delivered';
                } elseif (count($out) > 3) {
                    $why = 'already got 4 texts';
                }
            } elseif (in_array($why, ['opt_out', 'dnc', 'podio', 'reply', 'delivered', 'lead_dead', 'lead_closed'], true)) {
                $why = match ($why) {
                    'opt_out' => 'opted out', 'dnc' => 'DNC', 'podio' => 'in Podio', 'reply' => 'replied',
                    'delivered' => 'lead delivered to the client', default => str_replace('lead_', 'lead ', $why),
                };
            }
            if ($why !== null) {
                Db::run("UPDATE sms_imports SET state = 'skipped', result = ?, tries = tries + 1, checked_at = UTC_TIMESTAMP() WHERE phone = ?", [$why, $phone]);
                $skipped++;
                continue;
            }
            $step = count($out); // texts already sent: 1 -> the day 3 message is next
            $first = self::bridgeUtc($out[0]['created_at'] ?? null) ?? $nowUtc->format('Y-m-d H:i:s');
            $last = self::bridgeUtc($out[count($out) - 1]['created_at'] ?? null) ?? $first;
            $anchor = $nowUtc->modify('-' . ($offsets[$step - 1] ?? 0) . ' days')->format('Y-m-d H:i:s');
            $info = Db::one(
                'SELECT p.address, (SELECT c.first_name FROM contacts c JOIN phones ph ON ph.contact_id = c.id
                                    WHERE ph.number = ? AND c.parcel_id = p.parcel_id ORDER BY c.id LIMIT 1) AS first_name
                 FROM properties p WHERE p.parcel_id = ?',
                [$phone, $r['parcel_id']]
            ) ?? ['address' => null, 'first_name' => null];
            Db::run(
                "INSERT IGNORE INTO sms_threads (phone, workspace_id, campaign_id, parcel_id, first_name, address, step, state, next_at, first_sent_at, anchor_at, imported, last_out_at, created_at)
                 VALUES (?, 1, ?, ?, ?, ?, ?, 'active', ?, ?, ?, 1, ?, UTC_TIMESTAMP())",
                [$phone, $r['campaign_id'], $r['parcel_id'], mb_substr((string)($info['first_name'] ?? ''), 0, 80), mb_substr((string)($info['address'] ?? ''), 0, 190),
                    $step, $due, $first, $anchor, $last]
            );
            Db::run("UPDATE sms_imports SET state = 'queued', result = ?, tries = tries + 1, checked_at = UTC_TIMESTAMP() WHERE phone = ?",
                ['text ' . ($step + 1) . ' of 4 next', $phone]);
            $queued++;
        }
        return "checked " . ($queued + $skipped) . ": $queued queued for follow-up, $skipped skipped" . $note;
    }

    /** A bridge timestamp (ISO 8601 or "Y-m-d H:i:s", UTC) as UTC "Y-m-d H:i:s". */
    private static function bridgeUtc(mixed $v): ?string
    {
        if (!is_string($v) || trim($v) === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($v, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------------ inbox

    public static function threads(string $filter = 'replies', int $limit = 100): array
    {
        $where = match ($filter) {
            'unread' => 'WHERE t.unread = 1',
            'active' => "WHERE t.state = 'active'",
            'stopped' => "WHERE t.state IN ('stopped', 'failed')",
            'all' => '',
            default => 'WHERE t.last_in_at IS NOT NULL',
        };
        $order = in_array($filter, ['replies', 'unread'], true) ? 't.last_in_at DESC' : 'COALESCE(t.last_in_at, t.last_out_at, t.created_at) DESC';
        return Db::all(
            "SELECT t.*, p.address AS prop_address, p.status AS lead_status,
                    (SELECT m.body FROM sms_messages m WHERE m.phone = t.phone ORDER BY m.id DESC LIMIT 1) AS last_body,
                    (SELECT m.direction FROM sms_messages m WHERE m.phone = t.phone ORDER BY m.id DESC LIMIT 1) AS last_dir,
                    (SELECT 1 FROM podio_pushes pp WHERE pp.phone = t.phone LIMIT 1) AS in_podio
             FROM sms_threads t LEFT JOIN properties p ON p.parcel_id = t.parcel_id $where ORDER BY $order LIMIT " . (int)$limit
        );
    }

    /** @return array<int,array{direction:string, body:string, created_at:string, status:string}> oldest first */
    public static function messages(string $phone10): array
    {
        return Db::all('SELECT id, direction, body, created_at, status, step, error FROM sms_messages WHERE phone = ? ORDER BY id', [Telnyx::phone10($phone10)]);
    }

    // ------------------------------------------------------------------ auto mode

    /** System user for the drafts auto mode builds. */
    private static function autoUser(): array
    {
        return ['id' => null, 'role' => 'admin', 'client_id' => null, 'email' => 'auto mode'];
    }

    /**
     * New contacts for today: target leads / measured reply-to-lead rate (prior: 1 lead per 17 new contacts,
     * campaign of Nov 25, 2026), within [sms_new_min, sms_new_max] and the ramp of the first weeks.
     *
     * @return array{volume:int, rate:float, new_21d:int, leads_21d:int, sending_days:int, ramp_cap:?int}
     */
    public static function volume(): array
    {
        $new = (int)Db::val("SELECT COUNT(*) FROM sms_messages WHERE direction = 'outbound' AND step = 0 AND status <> 'error' AND created_at > UTC_TIMESTAMP() - INTERVAL 21 DAY");
        $leads = (int)Db::val("SELECT COUNT(DISTINCT pp.phone) FROM podio_pushes pp JOIN sms_threads t ON t.phone = pp.phone
                               WHERE t.imported = 0 AND t.first_sent_at > UTC_TIMESTAMP() - INTERVAL 21 DAY");
        $rate = ($leads + 1) / ($new + 17);
        $need = (int)ceil((int)self::setting('sms_target_leads') / $rate);
        $days = (int)Db::val("SELECT COUNT(DISTINCT DATE(CONVERT_TZ(created_at, '+00:00', '-05:00'))) FROM sms_messages WHERE direction = 'outbound' AND step = 0 AND status <> 'error'");
        $ramp = array_map('intval', array_filter(explode(',', self::setting('sms_ramp'))));
        $rampCap = $ramp[intdiv($days, 5)] ?? null;
        $max = (int)self::setting('sms_new_max');
        if ($rampCap !== null) {
            $max = min($max, $rampCap);
        }
        $v = max((int)self::setting('sms_new_min'), min($max, $need));
        return ['volume' => $v, 'rate' => $rate, 'new_21d' => $new, 'leads_21d' => $leads, 'sending_days' => $days, 'ramp_cap' => $rampCap];
    }

    /** Leads auto mode may pick: Home Detroit pool, status New, individual owner, score floor (+ motivators), never in a campaign. */
    private static function eligibleWhere(): array
    {
        $f = LeadQuery::filters(['ws' => Workspace::DETROIT, 'view' => 'pool', 'status' => 'new', 'min' => (int)self::setting('sms_min_score'),
            'all' => ['individual'], 'stack' => (int)self::setting('sms_min_stack'), 'texted' => 'never']);
        [$w, $p] = LeadQuery::where($f);
        // traced leads must have a textable mobile; untraced Detroit leads need the parcel owner first (like auto trace)
        $w .= " AND (p.traced_at IS NULL OR EXISTS (SELECT 1 FROM contacts c JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number
                    WHERE c.parcel_id = p.parcel_id AND ph.phone_type = 'wireless' AND COALESCE(ph.is_dnc, 0) = 0 AND o.id IS NULL
                      AND NOT EXISTS (SELECT 1 FROM campaign_numbers cn WHERE cn.phone = ph.number)
                      AND NOT EXISTS (SELECT 1 FROM podio_pushes pp WHERE pp.phone = ph.number)
                      AND NOT EXISTS (SELECT 1 FROM sms_threads st WHERE st.phone = ph.number)))
                AND (p.municipality <> 'DETROIT' OR p.parcel_synced_at IS NOT NULL)";
        return [$w, $p];
    }

    public static function poolSize(): int
    {
        [$w, $p] = self::eligibleWhere();
        return (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $w", $p);
    }

    /** Picks $n leads: the best scores, plus sms_explore_pct % at random among the rest (to learn what works). */
    public static function pick(int $n): array
    {
        if ($n <= 0) {
            return [];
        }
        [$w, $p] = self::eligibleWhere();
        $explore = (int)floor($n * (int)self::setting('sms_explore_pct') / 100);
        $top = array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE $w ORDER BY p.score DESC, p.parcel_id LIMIT " . ($n - $explore), $p), 'parcel_id');
        if ($explore > 0) {
            $not = $top ? ' AND p.parcel_id NOT IN (' . implode(',', array_fill(0, count($top), '?')) . ')' : '';
            $top = array_merge($top, array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE $w$not ORDER BY RAND() LIMIT $explore", [...$p, ...$top]), 'parcel_id'));
        }
        return $top;
    }

    /** Today's auto draft (built this morning), if any. */
    public static function autoDraft(): ?array
    {
        return Db::one("SELECT * FROM campaigns WHERE auto = 1 AND status = 'draft' ORDER BY id DESC LIMIT 1");
    }

    /**
     * Cron step for auto mode, on sending days: builds the day's draft after sms_plan_hour, skip traces it,
     * drops leads without a textable mobile, then queues it (or waits for approval and says so in Slack).
     */
    public static function autoRun(float $deadline): string
    {
        if (self::setting('sms_auto') !== '1') {
            return 'auto mode off';
        }
        $now = self::now();
        $today = $now->format('Y-m-d');
        $draft = self::autoDraft();
        if ($draft && substr(self::utcToLocal($draft['created_at']), 0, 10) !== $today) {
            // yesterday's batch was never approved: its leads go back to the pool
            Campaigns::deleteDraft((int)$draft['id']);
            self::alert("Yesterday's auto batch “{$draft['name']}” was not approved; its leads went back to the pool.", 'stale_batch');
            $draft = null;
        }
        if (!$draft) {
            if (Db::setting('sms_auto_built') === $today || !in_array((int)$now->format('N'), self::days(), true) || (int)$now->format('G') < (int)self::setting('sms_plan_hour')
                || $now >= self::at($now, self::setting('sms_end'))) {
                return 'no batch to build now';
            }
            $vol = self::volume();
            $ready = (int)Db::val("SELECT COUNT(*) FROM sms_threads WHERE state = 'active' AND step = 0");
            $n = max(0, $vol['volume'] - $ready); // first texts still queued count toward today
            Db::setSetting('sms_auto_built', $today);
            if ($n === 0) {
                return "batch skipped: $ready first texts already queued";
            }
            $ids = self::pick($n);
            if (!$ids) {
                self::alert('Auto mode: no eligible leads left in the Home Detroit pool. Add data or loosen the auto-mode filters.', 'pool_empty');
                return 'no eligible leads';
            }
            $cid = Campaigns::createDraft('Auto · ' . $now->format('D M j'), 'Auto mode', self::autoUser());
            Db::run('UPDATE campaigns SET auto = 1, workspace_id = ? WHERE id = ?', [Workspace::DETROIT, $cid]);
            Campaigns::add($cid, $ids, self::autoUser());
            $draft = Campaigns::find($cid);
            Db::setSetting('sms_auto_notified', '');
            Db::setSetting('sms_auto_target', (string)$n);
            Db::setSetting('sms_auto_topups', '0');
            Log::info("sms auto: draft $cid with " . count($ids) . " leads (target {$vol['volume']})");
        }
        $cid = (int)$draft['id'];
        // skip trace what is not traced yet
        $traced = 0;
        if (Env::get('DEALMACHINE_API_KEY', '') !== '') {
            while (microtime(true) < $deadline - 20) {
                $ids = Campaigns::untraced($cid, 250);
                if (!$ids) {
                    break;
                }
                $left = SkipTrace::monthlyCap(null) - SkipTrace::creditsUsedThisMonth();
                if ($left < count($ids) * 2) {
                    self::alert("Auto mode: DealMachine credits are low ($left left this month); untraced leads were dropped from today's batch.", 'credits_low');
                    foreach ($ids as $pid) {
                        Campaigns::remove($cid, $pid);
                    }
                    break;
                }
                $r = SkipTrace::trace($ids, null, null, 'auto');
                $traced += (int)$r['submitted'];
                if ((int)$r['submitted'] === 0) {
                    // DealMachine took none of them (already looked up, no address...): leave them out
                    foreach ($ids as $pid) {
                        Campaigns::remove($cid, $pid);
                    }
                }
            }
            if (Campaigns::untraced($cid, 1)) {
                return "batch $cid: traced $traced, more to trace next run";
            }
        } else {
            foreach (Campaigns::untraced($cid) as $pid) {
                Campaigns::remove($cid, $pid);
            }
        }
        $removed = Campaigns::removeUntextable($cid);
        $counts = Campaigns::draftCounts($cid, self::autoUser(), 'https://leads.4-return.com');
        $numbers = (int)$counts['ready_numbers'];
        // skip trace leaves roughly half the leads with a textable mobile: top the batch up (up to 4 times) toward the target
        $target = (int)Db::setting('sms_auto_target', '0');
        $tops = (int)Db::setting('sms_auto_topups', '0');
        if ($numbers < $target && $tops < 4 && Env::get('DEALMACHINE_API_KEY', '') !== '') {
            $more = self::pick((int)ceil(($target - $numbers) * 2));
            if ($more) {
                Db::setSetting('sms_auto_topups', (string)($tops + 1));
                $added = Campaigns::add($cid, $more, self::autoUser())['added'];
                return "batch $cid: $numbers of $target numbers so far, added $added leads to trace (top-up " . ($tops + 1) . ')';
            }
        }
        if ($numbers === 0) {
            Campaigns::deleteDraft($cid);
            return "batch $cid: no textable numbers after tracing ($removed removed)";
        }
        if (self::setting('sms_auto_approval') === '1') {
            if (Db::setting('sms_auto_notified') !== (string)$cid) {
                Db::setSetting('sms_auto_notified', (string)$cid);
                self::alert("Today's auto batch is ready: $numbers numbers. Approve it on https://leads.4-return.com/sms to start texting.", null);
            }
            return "batch $cid ready: $numbers numbers, waiting for approval";
        }
        $r = self::startCampaign($cid, self::autoUser(), 'https://leads.4-return.com');
        Auth::audit('sms_auto_start', "campaign $cid: {$r['queued']} queued", null);
        return "batch $cid queued: {$r['queued']} numbers" . ($traced ? ", traced $traced" : '');
    }

    private static function utcToLocal(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d H:i:s');
    }

    // ------------------------------------------------------------------ health and alerts

    /** @return array<string,int|float|null> today's numbers for the SMS page */
    public static function stats(): array
    {
        $t = self::todayUtc();
        $one = static fn(string $sql, array $p = []) => (int)Db::val($sql, $p);
        $out = [
            'sent_today' => $one("SELECT COUNT(*) FROM sms_messages WHERE direction = 'outbound' AND status <> 'error' AND created_at >= ?", [$t]),
            'first_today' => $one("SELECT COUNT(*) FROM sms_messages WHERE direction = 'outbound' AND step = 0 AND status <> 'error' AND created_at >= ?", [$t]),
            'delivered_today' => $one("SELECT COUNT(*) FROM sms_messages WHERE direction = 'outbound' AND status = 'delivered' AND created_at >= ?", [$t]),
            'failed_today' => $one("SELECT COUNT(*) FROM sms_messages WHERE direction = 'outbound' AND status IN ('failed', 'error') AND created_at >= ?", [$t]),
            'replies_today' => $one("SELECT COUNT(DISTINCT phone) FROM sms_messages WHERE direction = 'inbound' AND created_at >= ?", [$t]),
            'optouts_today' => $one("SELECT COUNT(*) FROM opt_outs WHERE kind = 'phone' AND note LIKE 'Replied %' AND created_at >= ?", [$t]),
            'podio_today' => $one('SELECT COUNT(*) FROM podio_pushes WHERE created_at >= ?', [$t]),
            'due_now' => $one("SELECT COUNT(*) FROM sms_threads WHERE state = 'active' AND next_at <= UTC_TIMESTAMP()"),
            'queued' => $one("SELECT COUNT(*) FROM sms_threads WHERE state = 'active'"),
            'queued_first' => $one("SELECT COUNT(*) FROM sms_threads WHERE state = 'active' AND step = 0"),
            'unread' => $one('SELECT COUNT(*) FROM sms_threads WHERE unread = 1'),
            'forward_waiting' => $one('SELECT COUNT(*) FROM sms_webhooks WHERE forwarded_at IS NULL AND forward_tries > 0 AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY'),
            'unverified_24h' => $one('SELECT COUNT(*) FROM sms_webhooks WHERE verified = 0 AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY'),
            'webhooks_24h' => $one('SELECT COUNT(*) FROM sms_webhooks WHERE created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY'),
        ];
        $final = Db::one("SELECT SUM(status = 'delivered') AS ok, SUM(status IN ('failed', 'error')) AS bad FROM sms_messages
                          WHERE direction = 'outbound' AND created_at > UTC_TIMESTAMP() - INTERVAL 2 DAY AND created_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE");
        $done = (int)$final['ok'] + (int)$final['bad'];
        $out['delivery_rate_2d'] = $done > 0 ? round((int)$final['ok'] / $done * 100, 1) : null;
        $out['delivery_sample_2d'] = $done;
        return $out;
    }

    /**
     * Hourly checks while texting; each alert goes to Slack at most once a day. Delivery under 50% (over 50+
     * texts) also turns sending off.
     */
    public static function checks(): string
    {
        if (self::setting('sms_enabled') !== '1') {
            return 'sending off';
        }
        $s = self::stats();
        $said = [];
        if ($s['delivery_rate_2d'] !== null && $s['delivery_sample_2d'] >= 50) {
            if ($s['delivery_rate_2d'] < 50) {
                Db::setSetting('sms_enabled', '0');
                $said[] = self::alert("SMS turned OFF: only {$s['delivery_rate_2d']}% of the last {$s['delivery_sample_2d']} texts were delivered. Check Telnyx (10DLC, carrier blocks) before turning it back on.", 'delivery_off');
            } elseif ($s['delivery_rate_2d'] < 85) {
                $said[] = self::alert("SMS delivery is low: {$s['delivery_rate_2d']}% of the last {$s['delivery_sample_2d']} texts delivered (target 85%+).", 'delivery_low');
            }
        }
        if ($s['first_today'] >= 50 && $s['optouts_today'] / max(1, $s['first_today']) > 0.03) {
            $said[] = self::alert("Opt-outs are high today: {$s['optouts_today']} STOP replies for {$s['first_today']} first texts.", 'optouts_high');
        }
        $h = (int)self::now()->format('G');
        if ($h >= 12 && $s['sent_today'] >= 50 && $s['replies_today'] === 0) {
            $said[] = self::alert("No replies yet today after {$s['sent_today']} texts. Check that the Telnyx webhook points to Leads and that texts are delivered.", 'no_replies');
        }
        $stuck = (int)Db::val('SELECT COUNT(*) FROM sms_webhooks WHERE forwarded_at IS NULL AND forward_tries >= 3 AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        if ($stuck > 0) {
            $said[] = self::alert("$stuck Telnyx events could not be forwarded to the SMS app in the last hour (Slack cards may be missing). Leads keeps retrying.", 'forward_failed');
        }
        if (self::setting('sms_auto') === '1') {
            $vol = self::volume()['volume'];
            $pool = self::poolSize();
            if ($pool < $vol * 5) {
                $said[] = self::alert("Auto mode: only $pool eligible leads left in the pool (about " . intdiv($pool, max(1, $vol)) . ' days).', 'pool_low');
            }
        }
        $said = array_filter($said);
        return $said ? 'alerts: ' . implode(' | ', $said) : 'all good';
    }

    /**
     * Posts an operational alert to Slack (SLACK_ALERT_WEBHOOK_URL) and keeps the last 20 for the SMS page.
     * With a $key, the same alert is sent at most once a day. Returns the key/text when sent, null when skipped.
     */
    public static function alert(string $text, ?string $key): ?string
    {
        $today = self::now()->format('Y-m-d');
        if ($key !== null) {
            if (Db::setting("sms_alert_$key") === $today) {
                return null;
            }
            Db::setSetting("sms_alert_$key", $today);
        }
        $log = json_decode((string)Db::setting('sms_alerts', '[]'), true) ?: [];
        array_unshift($log, ['at' => gmdate('Y-m-d H:i:s'), 'text' => $text]);
        Db::setSetting('sms_alerts', (string)json_encode(array_slice($log, 0, 20)));
        Log::info('sms alert: ' . $text);
        $url = trim((string)Env::get('SLACK_ALERT_WEBHOOK_URL', ''));
        if ($url !== '') {
            try {
                Http::request('POST', $url, ['Content-Type: application/json'], (string)json_encode(['text' => ':rotating_light: Leads SMS: ' . $text]), 10);
            } catch (\Throwable $e) {
                Log::error('slack alert: ' . $e->getMessage());
            }
        }
        return $key ?? 'note';
    }

    public static function alerts(): array
    {
        return json_decode((string)Db::setting('sms_alerts', '[]'), true) ?: [];
    }
}
