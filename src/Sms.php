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
 *   (TELNYX_FORWARD_URL), except seller replies Leads owns (ownsReply: Leads texted them, or they came in on Leads'
 *   own number), whose Slack card Leads posts itself. Failed forwards are retried by the cron.
 * - The planner (SmsPlanner) decides every sending day how to reach sms_target_leads Podio leads: free follow-ups and
 *   already-traced leads first, new skip traces within the credits budget, and a faster pause when needed.
 */
final class Sms
{
    public const TZ = 'America/Detroit';

    public const TEMPLATES = [
        "Hey it's Ron with Home Detroit, would you consider an offer on {address} if price and terms made sense?",
        "{first_name}, Ron with Home Detroit again. I'd still like to buy {address} if you'd ever consider it. Is it still yours?", // v1.22.2: the old wording got 40002 spam blocks
        '{first_name}, checking back on {address}, are you open to receiving an offer on it?',
        'Last note from Ron at Home Detroit about {address}. If you ever would consider an offer, just reply here.',
        // text 5, only for leads with a foreclosure date still ahead (no flag words: no foreclosure / cash / taxes / $)
        "Hi, Ron with Home Detroit one more time. I know there's a county date coming up for {address}. If selling before then would make things easier, I can work around your timeline and take care of what's due at closing. Want to talk?",
    ];

    /** A tax foreclosure date (any county list) still ahead for this parcel: it gets the final county-date text. */
    public static function hasDeadline(?string $parcelId): bool
    {
        return $parcelId !== null && $parcelId !== '' && (bool)Db::val(
            "SELECT 1 FROM signals WHERE parcel_id = ? AND type = 'tax_forfeiture' AND active = 1 AND event_date > CURDATE() + INTERVAL 2 DAY LIMIT 1", [$parcelId]);
    }

    public const DEFAULTS = [
        'sms_enabled' => '0',            // master switch: nothing is sent while off
        'sms_days' => '1,2,3,4,5',       // ISO weekdays (1 = Monday)
        'sms_start' => '09:00',          // Detroit time
        'sms_end' => '17:00',
        'sms_daily_cap' => '2000',       // every text of the day (T-Mobile allows the whole 10DLC brand 2,000 a day)
        'sms_gap_min' => '5',            // random pause between two texts, in seconds (the SMS app's rhythm: 5-35 s, median 20 s);
        'sms_gap_max' => '35',           // 0 and 0 = no pause (0.3 s)
        'sms_fast_gap_min' => '3',       // the pause on days the planner needs more texts to reach the goal
        'sms_fast_gap_max' => '20',
        'sms_followup_days' => '3,7,14', // days after the first text
        'sms_deadline_day' => '21',      // the final county-date text (leads with a foreclosure date ahead), days after the first text
        'sms_auto' => '0',               // the planner (SmsPlanner): decides, traces and queues every sending day, no approval
        'sms_target_leads' => '15',      // Podio leads a day the planner aims for (at least)
        'sms_credits_day' => '0',        // DealMachine credits the planner may spend a day; 0 = monthly cap left / sending days left
        'sms_min_score' => '50',         // lead score a lead needs to be traced for texting (already-traced leads: any score)
        'sms_min_stack' => '0',          // motivators a lead needs on top (0 = score only)
        'sms_explore_pct' => '20',       // share of new traces picked at random among eligible leads (learning)
        'sms_goal_pacing' => '1',        // goal pacing: a daily text budget from the goal, spread evenly over the window
        'sms_goal_margin' => '20',       // % over the goal the budget aims for (replies keep coming after the texts)
        'sms_fresh_goal_pct' => '150',   // a newly published list is being worked: aim for up to this % of the goal
        'sms_hold_steps' => '',          // steps on hold, comma separated (1 = follow-up 1): they wait in the queue
        'sms_skip_blocked' => '1',       // 1 = never text again a number a carrier spam-blocked (no 40002 retries)
        'sms_one_per_lead' => '1',       // 1 = first texts go to one number per lead at a time (others wait 3 days)
        'sms_first_enabled' => '1',      // 0 = follow-ups only: no first texts (they wait in the queue), no new traces
        'sms_new_share' => '67',         // share of today's texts that are first texts (rest follow-ups), mixed all day
        'sms_fu_daily_max' => '500',     // follow-ups a day at most (behind on the goal: follow-ups before new traces)
        'sms_pace_max' => '180',         // longest pause between two texts when pacing, in seconds
        // spam safeguards (v1.24.0, after the Dec 16-18 carrier spam blocks)
        'sms_allow_fast' => '1',         // 0 = the planner never switches to the fast pause (no catch-up bursts)
        'sms_tf_enabled' => '1',         // 0 = no texts at all (first or follow-up) to numbers found by Tracerfy
        'sms_tf_daily_max' => '75',      // first texts a day to numbers found by Tracerfy (they get blocked more in bulk); 0 = none
        'sms_brake_on' => '1',           // 0 = spam brake off: lines never pause on spam blocks
        'sms_brake_pct' => '10',         // spam brake: pause when this % of the last hour's finished texts were spam-blocked (40002)
        'sms_brake_min' => '20',         // ... out of at least this many finished texts in that hour
        'sms_brake_minutes' => '120',    // first brake of the day pauses this long; a second one stops texting until tomorrow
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
        Db::setSetting('sms_goal_pacing', !empty($in['sms_goal_pacing']) ? '1' : '0');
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
        $int('sms_fast_gap_min', 0, 120);
        $int('sms_fast_gap_max', 0, 300);
        if ((int)self::setting('sms_fast_gap_max') < (int)self::setting('sms_fast_gap_min')) {
            Db::setSetting('sms_fast_gap_max', self::setting('sms_fast_gap_min'));
        }
        $int('sms_target_leads', 1, 200);
        $int('sms_credits_day', 0, 20000);
        $int('sms_min_stack', 0, 6);
        $int('sms_min_score', 0, 100);
        $int('sms_explore_pct', 0, 100);
        $int('sms_goal_margin', 0, 200);
        $int('sms_fresh_goal_pct', 100, 400);
        $int('sms_pace_max', 10, 900);
        $int('sms_fu_daily_max', 0, 2000);
        $int('sms_new_share', 0, 100);
        $int('sms_deadline_day', 15, 120);
        if (isset($in['sms_from_numbers'])) {
            $nums = [];
            foreach (preg_split('/[\s,;]+/', (string)$in['sms_from_numbers']) ?: [] as $n) {
                $d = Telnyx::phone10($n);
                if (strlen($d) === 10) {
                    $nums[Telnyx::e164($d)] = true;
                }
            }
            if ($nums) {
                Db::setSetting('sms_from_numbers', implode(',', array_keys($nums)));
            }
        }
        Db::setSetting('sms_allow_fast', !empty($in['sms_allow_fast']) ? '1' : '0');
        Db::setSetting('sms_tf_enabled', !empty($in['sms_tf_enabled']) ? '1' : '0');
        Db::setSetting('sms_hold_steps', implode(',', array_filter(array_map('intval', (array)($in['sms_hold_steps'] ?? [])), static fn($v) => $v > 0)));
        Db::setSetting('sms_skip_blocked', !empty($in['sms_skip_blocked']) ? '1' : '0');
        Db::setSetting('sms_one_per_lead', !empty($in['sms_one_per_lead']) ? '1' : '0');
        Db::setSetting('sms_first_enabled', !empty($in['sms_first_enabled']) ? '1' : '0');
        Db::setSetting('sms_brake_on', !empty($in['sms_brake_on']) ? '1' : '0');
        $int('sms_tf_daily_max', 0, 2000);
        $int('sms_brake_pct', 1, 100);
        $int('sms_brake_min', 5, 500);
        $int('sms_brake_minutes', 15, 480);
        $fu = array_values(array_filter(array_map('intval', preg_split('/[^\d]+/', (string)($in['sms_followup_days'] ?? '')) ?: []), static fn($d) => $d > 0 && $d <= 90));
        sort($fu);
        Db::setSetting('sms_followup_days', implode(',', array_slice(array_unique($fu), 0, 3)));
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

    public static function days(): array
    {
        return array_map('intval', array_filter(explode(',', self::setting('sms_days'))));
    }

    public static function at(\DateTimeImmutable $day, string $hhmm): \DateTimeImmutable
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

    public static function utc(\DateTimeImmutable $t): string
    {
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** UTC start of today in Detroit, for "today" counts. */
    public static function todayUtc(): string
    {
        return self::utc(self::now()->setTime(0, 0));
    }

    // ------------------------------------------------------------------ messages

    /** The text for sequence step 0-3 ({first_name}, {address}: the street only). */
    /**
     * Words in capitals read as shouting to carrier spam filters (v1.27.10): county data is often ALL CAPS
     * ("6836 SOUTHFIELD", "GEORGE"), the SMS app's DealMachine lists were not ("2033 S La Salle Gdns"). Each all-caps
     * word becomes Title case; compass points (N, SW) stay capitals and ordinals become 8th; mixed case is kept.
     */
    public static function niceCase(string $s): string
    {
        return (string)preg_replace_callback('/[A-Za-z0-9\'-]+/', static function (array $m): string {
            $w = $m[0];
            if ($w !== strtoupper($w) || !preg_match('/[A-Z]/', $w)) {
                return $w; // already mixed or lower case
            }
            if (in_array($w, ['N', 'S', 'E', 'W', 'NE', 'NW', 'SE', 'SW'], true)) {
                return $w;
            }
            if (preg_match('/^\d+(ST|ND|RD|TH)$/', $w)) {
                return strtolower($w);
            }
            return ucfirst(strtolower($w));
        }, $s);
    }

    public static function render(int $step, array $thread): string
    {
        $first = self::niceCase(trim((string)($thread['first_name'] ?? '')));
        $parts = array_map('trim', explode(',', (string)($thread['address'] ?? '')));
        $street = self::niceCase($parts[0]);
        // Sergio, Dec 22: about half the sellers see the city too ("9220 Steel, Detroit"), fixed per number
        if ($street !== '' && ($parts[1] ?? '') !== '' && !preg_match('/\d/', $parts[1]) && crc32((string)($thread['phone'] ?? '')) % 2 === 1) {
            $street .= ', ' . self::niceCase($parts[1]);
        }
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
            $p = Db::one('SELECT status, exclusive_client_id, dm_listed FROM properties WHERE parcel_id = ?', [$t['parcel_id']]);
            if ($p && in_array($p['status'], ['dead', 'closed'], true)) {
                return 'lead_' . $p['status'];
            }
            if ($p && (int)$p['dm_listed'] === 1) {
                return 'listed'; // listed for sale (DealMachine): Home Detroit buys off-market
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
    /** [first texts, follow-ups] sent today. */
    public static function sentTodaySplit(): array
    {
        $r = Db::one("SELECT COALESCE(SUM(step = 0), 0) AS n, COALESCE(SUM(step > 0), 0) AS f FROM sms_messages
                      WHERE direction = 'outbound' AND created_at >= ? AND status <> 'error' AND step IS NOT NULL", [self::todayUtc()]);
        return [(int)($r['n'] ?? 0), (int)($r['f'] ?? 0)];
    }

    /**
     * Order of one send run: first texts and follow-ups mixed so today's share of first texts tends to $share, with a
     * little jitter so the pattern isn't fixed. When one list runs out the other fills the rest.
     */
    public static function mixOrder(array $new, array $fu, int $newSent, int $fuSent, float $share, int $limit, ?callable $rand = null): array
    {
        $rand ??= static fn(): float => mt_rand() / mt_getrandmax();
        $out = [];
        $i = $j = 0;
        $nn = count($new);
        $nf = count($fu);
        while (count($out) < $limit && ($i < $nn || $j < $nf)) {
            $aim = $share + ($rand() - 0.5) * 0.2;
            if ($j >= $nf || ($i < $nn && $newSent < $aim * ($newSent + $fuSent + 1))) {
                $out[] = $new[$i++];
                $newSent++;
            } else {
                $out[] = $fu[$j++];
                $fuSent++;
            }
        }
        return $out;
    }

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
        // multi-line (v1.25.0): numbers whose spam brake is off; each seller stays on one number (sms_threads.from_number)
        $lines = [];
        $braked = [];
        foreach (Telnyx::numbers() as $n) {
            if (($why = self::spamBrake($n)) === null) {
                $lines[$n] = self::sentTodayFrom($n);
            } else {
                $braked[] = substr($n, -4) . ': ' . $why;
            }
        }
        if (!$lines && Telnyx::$fake === null) {
            return $braked ? implode(' · ', $braked) : 'no sending number (SMS page)';
        }
        if (!$lines) {
            $lines[Telnyx::from() ?: '+10000000000'] = 0; // tests without numbers
        }
        $due = (int)Db::val("SELECT COUNT(*) FROM sms_threads WHERE state = 'active' AND next_at <= UTC_TIMESTAMP()");
        if ($due === 0) {
            return 'nothing due';
        }
        // the planner's pace for today (normal, or fast when the goal needs more texts)
        [$gapMin, $gapMax] = SmsPlanner::gaps(SmsPlanner::pace());
        // goal pacing: only today's text budget goes out (goal + margin), spread evenly over the rest of the window
        $budget = SmsPlanner::budget();
        if ($budget !== null) {
            $left = (int)$budget['total'] - self::sentToday();
            if ($left <= 0) {
                return "goal pacing: today's text budget is used (" . (int)$budget['total'] . ' texts for ~' . $budget['target'] . ' leads)';
            }
            $capLeft = min($capLeft, $left);
            $secsLeft = max(60, self::at($now, self::setting('sms_end'))->getTimestamp() - $now->getTimestamp());
            [$gapMin, $gapMax] = SmsPlanner::evenGaps($left, $secsLeft, $gapMin, (int)self::setting('sms_pace_max'));
        }
        // the pause spreads the texts out: each run sends what fits before its deadline, best expected yield first
        $quota = min(500, $capLeft, $due);
        $y = SmsPlanner::storedYields();
        // send mix (v1.21.3, Sergio's rule): first texts and follow-ups go out together all day, sms_new_share % first texts.
        // First texts: fresh published list first, then best score. Follow-ups: most overdue first, then best yield.
        $base = "SELECT t.* FROM sms_threads t LEFT JOIN properties p ON p.parcel_id = t.parcel_id
                 WHERE t.state = 'active' AND t.next_at <= UTC_TIMESTAMP()";
        if (self::setting('sms_tf_enabled') === '0') {
            $base .= ' AND NOT ' . self::tracerfySql('t.phone'); // Tracerfy numbers off: they wait in the queue
        }
        if (self::setting('sms_skip_blocked') === '1') {
            $base .= ' AND NOT ' . self::blockedSql('t.phone'); // a number carriers blocked is never texted again
        }
        $base .= self::heldStepsSql('t.step'); // steps put on hold on /sms (e.g. follow-up 1 while carriers block it)
        $one = self::setting('sms_one_per_lead') === '1' ? self::onePerLeadSql() : '';
        $newQ = Db::all("$base AND t.step = 0$one ORDER BY " . self::tierSql() . ", p.score DESC, t.next_at, t.phone LIMIT " . (int)$quota);
        $newQ = self::setting('sms_first_enabled') === '0' ? [] : self::capTracerfy($one !== '' ? self::firstPerLead($newQ) : $newQ); // follow-ups only
        $fuQ = Db::all("$base AND t.step > 0$one ORDER BY t.next_at, " . self::sendOrderSql($y) . ", t.phone LIMIT " . (int)$quota);
        if ($one !== '') {
            $fuQ = self::firstPerLead($fuQ); // follow-ups too (v1.27.9): one text per household every few days
        }
        [$newSent, $fuSent] = self::sentTodaySplit();
        $threads = self::mixOrder($newQ, $fuQ, $newSent, $fuSent, max(0, min(100, (int)self::setting('sms_new_share'))) / 100, $quota);
        if ($one !== '') {
            $threads = self::firstPerLead($threads); // a lead never gets a first text and a follow-up in the same run
        }
        $sent = $follow = $stopped = $failed = $failStreak = 0;
        $note = '';
        $pausedUntil = (int)(Db::setting('sms_fail_pause_until') ?: 0);
        if ($pausedUntil > time()) {
            return 'paused after failures in a row until ' . self::now()->setTimestamp($pausedUntil)->format('g:i a') . ' (Telnyx problem?)';
        }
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
            if ($step > 4 || ($step === 4 && !self::hasDeadline($t['parcel_id'] ?? null))) {
                self::stop($t['phone'], 'sequence_done', 'done'); // text 5 only while the county date is still ahead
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
            $from = self::pickLine($t, $lines);
            if ($from === null) {
                continue; // this seller's number is braked: they wait for it
            }
            $text = self::render($step, $t);
            try {
                $res = Telnyx::send($t['phone'], $text, $from);
            } catch (TelnyxError $e) {
                // account-level problems (rate limit, outage, bad key, no balance) are not the number's fault: keep it queued
                if ($e->status === 429 || $e->status >= 500 || $e->status === 0 || $e->status === 401 || $e->status === 402 || $e->telnyxCode === 'config') {
                    $note = ' · paused this run: ' . $e->getMessage();
                    if (in_array($e->status, [401, 402], true)) {
                        self::alert('SMS paused: Telnyx refused the account (' . $e->status . ' ' . mb_substr($e->getMessage(), 0, 120) . '). Texts stay queued; check the Telnyx key and balance.', 'telnyx_account');
                    }
                    break;
                }
                // circuit breaker: 5 failures in a row looks like an account or carrier problem, not 5 bad numbers
                if (++$failStreak >= 5) {
                    $note = ' · paused this run after 5 failures in a row: ' . $e->getMessage();
                    self::alert('SMS paused a run: 5 texts in a row failed (last: ' . mb_substr($e->telnyxCode . ' ' . $e->getMessage(), 0, 120) . '). Check Telnyx; the rest stay queued.', 'fail_streak');
                    Db::setSetting('sms_fail_pause_until', (string)(time() + 900)); // 15 min, then it tries again
                    break;
                }
                Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, from_number, error, campaign_id, created_at) VALUES (?, 'outbound', ?, ?, 'error', ?, ?, ?, UTC_TIMESTAMP())",
                    [$t['phone'], $text, $step, $from, mb_substr($e->telnyxCode . ' ' . $e->getMessage(), 0, 255), $t['campaign_id']]);
                if ($e->telnyxCode === '40300') {
                    self::optOut($t['phone'], 'Telnyx: recipient opted out (40300)');
                }
                self::stop($t['phone'], 'send_error_' . ($e->telnyxCode ?: $e->status), 'failed');
                $failed++;
                continue;
            }
            Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, telnyx_id, from_number, campaign_id, created_at) VALUES (?, 'outbound', ?, ?, 'sent', ?, ?, ?, UTC_TIMESTAMP())",
                [$t['phone'], $text, $step, $res['id'], $from, $t['campaign_id']]);
            Db::run('UPDATE sms_threads SET from_number = ? WHERE phone = ? AND from_number IS NULL', [$from, $t['phone']]);
            $lines[$from]++;
            // imported threads (texted by the SMS app first) count from anchor_at, so their remaining follow-ups keep the spacing
            $anchor = ($t['anchor_at'] ?? null) ?: $t['first_sent_at'];
            $first = $anchor ? new \DateTimeImmutable($anchor, new \DateTimeZone('UTC')) : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $offsets = array_map('intval', array_filter(explode(',', self::setting('sms_followup_days'))));
            $nextStep = $step + 1;
            if ($nextStep === 4 && self::hasDeadline($t['parcel_id'] ?? null)) {
                $offsets[3] = max((int)self::setting('sms_deadline_day'), ($offsets[2] ?? 14) + 1); // text 5: the county date
            }
            $next = isset($offsets[$nextStep - 1]) && $nextStep <= 4
                ? self::utc(self::nextSlot(self::at($first->setTimezone(new \DateTimeZone(self::TZ))->modify('+' . $offsets[$nextStep - 1] . ' days'), self::setting('sms_start'))))
                : null;
            Db::run("UPDATE sms_threads SET step = ?, state = ?, next_at = ?, first_sent_at = COALESCE(first_sent_at, UTC_TIMESTAMP()), last_out_at = UTC_TIMESTAMP()
                     WHERE phone = ?", [$nextStep, $next === null ? 'done' : 'active', $next, $t['phone']]);
            $sent++;
            $failStreak = 0;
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
        // Quiet hours (9 p.m.-9 a.m.) are for texts we start. Answering a seller who texted us in the last 24 hours is
        // part of their conversation, so it may go out any time; anything else waits for 9 a.m.-9 p.m.
        $h = (int)self::now()->format('G');
        $talking = Db::val("SELECT 1 FROM sms_messages WHERE phone = ? AND direction = 'inbound' AND created_at > UTC_TIMESTAMP() - INTERVAL 24 HOUR LIMIT 1", [$phone]);
        if (($h < 9 || $h >= 21) && !$talking) {
            throw new \InvalidArgumentException('Outside 9 a.m.-9 p.m. Detroit time you can only answer someone who texted in the last 24 hours.');
        }
        $from = self::lineFor($phone);
        $res = Telnyx::send($phone, $text, $from);
        Db::run("INSERT INTO sms_messages (phone, direction, body, status, telnyx_id, from_number, user_id, created_at) VALUES (?, 'outbound', ?, 'sent', ?, ?, ?, UTC_TIMESTAMP())",
            [$phone, $text, $res['id'], $from, $user['id'] ?? null]);
        Db::run("INSERT INTO sms_threads (phone, workspace_id, step, state, stop_reason, last_out_at, created_at) VALUES (?, 1, 0, 'replied', 'manual', UTC_TIMESTAMP(), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE last_out_at = UTC_TIMESTAMP(), unread = 0, next_at = IF(state = 'active', NULL, next_at),
                   stop_reason = IF(state = 'active', 'manual', stop_reason), state = IF(state = 'active', 'replied', state)", [$phone]);
        Auth::audit('sms_reply', $phone);
    }

    /**
     * Opt-out in a sentence ("Stop and no thank you", "please stop texting me", "remove me from your list"): Telnyx
     * and the exact STOP words don't catch these, so Leads adds the number to its own opt-out list.
     */
    public const OPT_OUT_SQL = '^[^a-z]*(stop|unsubscribe)([^a-z]|$)|please stop|stop (texting|messaging|contacting|sending|calling)|unsubscribe|remove (me|my number|this number)|take me off|(do ?not|don.?t|dont) (text|contact|message)|opt ?out|lose (this|my) number';

    public static function isOptOut(string $text): bool
    {
        return (bool)preg_match('/' . self::OPT_OUT_SQL . '/i', strtolower(trim($text)));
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
            $ins = Db::run("INSERT IGNORE INTO sms_messages (phone, direction, body, status, telnyx_id, from_number, cost, created_at) VALUES (?, 'inbound', ?, 'received', ?, ?, ?, UTC_TIMESTAMP())",
                [$phone, $text, isset($p['id']) ? (string)$p['id'] : null, (string)($p['to'][0]['phone_number'] ?? ''), self::cost($p)])->rowCount();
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
            if (in_array($word, self::STOP_WORDS, true) || self::isOptOut($text)) {
                self::optOut($phone, 'Replied ' . mb_substr(in_array($word, self::STOP_WORDS, true) ? $word : trim($text), 0, 60) . ' to a text');
                Db::run("UPDATE sms_threads SET state = 'stopped', stop_reason = 'opt_out' WHERE phone = ?", [$phone]);
            } elseif (in_array($word, self::START_WORDS, true)) {
                Db::run("DELETE FROM opt_outs WHERE value = ? AND kind = 'phone' AND note LIKE 'Replied %'", [$phone]);
            }
            if (!empty($t['parcel_id'])) {
                Db::run("INSERT INTO lead_events (parcel_id, kind, body, created_at) VALUES (?, 'note', ?, UTC_TIMESTAMP())",
                    [$t['parcel_id'], mb_substr('Text from ' . sprintf('(%s) %s-%s', substr($phone, 0, 3), substr($phone, 3, 3), substr($phone, 6)) . ': ' . $text, 0, 5000)]);
            }
            if (!in_array($word, self::STOP_WORDS, true) && self::ownsReply($phone, (string)($p['to'][0]['phone_number'] ?? ''))) {
                // one Slack card per reply, always Leads' format: numbers Leads texted, and since v1.21.7 every reply that
                // arrives on Leads' own sending number (sellers from older SMS-app campaigns too)
                self::replyCard($phone, $text, $t ?: []);
            }
            return;
        }
        if (in_array($type, ['message.sent', 'message.finalized'], true) && !empty($p['id'])) {
            $msg = Db::one("SELECT id, phone, status, step FROM sms_messages WHERE telnyx_id = ? AND direction = 'outbound'", [(string)$p['id']]);
            if (!$msg) {
                return; // sent by the other SMS app
            }
            $st = (string)($p['to'][0]['status'] ?? '');
            $err = $p['errors'][0] ?? null;
            if (($cost = self::cost($p)) !== null) {
                Db::run('UPDATE sms_messages SET cost = ? WHERE id = ?', [$cost, $msg['id']]); // what Telnyx charged (Reports tab)
            }
            if ($st === 'delivered') {
                Db::run("UPDATE sms_messages SET status = 'delivered', delivered_at = UTC_TIMESTAMP() WHERE id = ?", [$msg['id']]);
            } elseif (in_array($st, ['delivery_failed', 'sending_failed'], true)) {
                $code = (string)($err['code'] ?? '');
                Db::run("UPDATE sms_messages SET status = 'failed', error = ? WHERE id = ?", [mb_substr(trim($code . ' ' . ($err['title'] ?? $st)), 0, 255), $msg['id']]);
                if ($code === '40300') {
                    self::optOut($msg['phone'], 'Telnyx: recipient opted out (40300)');
                }
                if ($code === '40002' && $msg['step'] !== null && self::setting('sms_skip_blocked') !== '1' && self::retrySpamBlock($msg['phone'], (int)$msg['step'])) {
                    return; // "blocked as spam - temporary": same text again in a few days, once
                }
                self::stop($msg['phone'], 'delivery_failed' . ($code !== '' ? "_$code" : ''), 'failed');
            } elseif ($st !== '' && $msg['status'] === 'sent') {
                Db::run('UPDATE sms_messages SET status = ? WHERE id = ?', [mb_substr($st, 0, 24), $msg['id']]);
            }
        }
    }

    /** What Telnyx charged for a message (payload.cost.amount in USD: rate + carrier fee), or null when not given yet. */
    public static function cost(array $p): ?float
    {
        $amount = $p['cost']['amount'] ?? null;
        return is_numeric($amount) ? round((float)$amount, 5) : null;
    }

    /** Forwards a stored webhook, unchanged, to the current SMS app (TELNYX_FORWARD_URL). */
    public static function forward(int $id, int $timeout = 8): ?int
    {
        $url = trim((string)Env::get('TELNYX_FORWARD_URL', ''));
        $w = Db::one('SELECT * FROM sms_webhooks WHERE id = ?', [$id]);
        if ($url === '' || !$w || $w['forwarded_at'] !== null) {
            return null;
        }
        if (self::keepFromSmsApp((string)$w['body'])) {
            // a reply to a text Leads sent: Leads posts the Slack card; forwarding would make the SMS app post a second one
            Db::run('UPDATE sms_webhooks SET forward_status = 204, forwarded_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
            return 204;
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

    /** True when Leads itself has texted this number (then Leads owns the conversation and its Slack card). */
    public static function textedByLeads(string $phone10): bool
    {
        return (bool)Db::val("SELECT 1 FROM sms_messages WHERE phone = ? AND direction = 'outbound' LIMIT 1", [$phone10]);
    }

    /** True when the number is one of Leads' own sending numbers (TELNYX_FROM_NUMBER, comma separated). */
    public static function leadsNumber(string $number): bool
    {
        $n = Telnyx::phone10($number);
        if (strlen($n) !== 10) {
            return false;
        }
        foreach (array_merge(Telnyx::numbers(), explode(',', (string)Env::get('TELNYX_FROM_NUMBER', ''))) as $mine) {
            if (Telnyx::phone10(trim($mine)) === $n) {
                return true;
            }
        }
        return false;
    }

    /**
     * Leads posts the Slack card for this reply: Leads texted the seller, or the reply came in on Leads' own number
     * (Home Detroit's line: sellers from older SMS-app campaigns get the same card, not the SMS app's older one).
     */
    public static function ownsReply(string $phone10, string $to): bool
    {
        return self::textedByLeads($phone10) || self::leadsNumber($to);
    }

    /** An inbound text (not STOP/START) Leads owns (ownsReply): not forwarded, so the SMS app posts no second card. */
    public static function keepFromSmsApp(string $raw): bool
    {
        $d = json_decode($raw, true)['data'] ?? [];
        if (($d['event_type'] ?? '') !== 'message.received') {
            return false;
        }
        $phone = Telnyx::phone10((string)($d['payload']['from']['phone_number'] ?? ''));
        $word = strtoupper(trim((string)preg_replace('/[^A-Za-z ]/', '', (string)($d['payload']['text'] ?? ''))));
        return strlen($phone) === 10 && !in_array($word, array_merge(self::STOP_WORDS, self::START_WORDS), true)
            && self::ownsReply($phone, (string)($d['payload']['to'][0]['phone_number'] ?? ''));
    }

    /** Texts sent today from one of our numbers (Detroit day). */
    public static function sentTodayFrom(string $from): int
    {
        return (int)Db::val("SELECT COUNT(*) FROM sms_messages WHERE direction = 'outbound' AND from_number = ? AND created_at >= ? AND status <> 'error'",
            [$from, self::todayUtc()]);
    }

    /**
     * The number a seller is texted from: the one they already got texts from (sticky, so replies stay in one
     * conversation), or for a new seller the open line with the fewest texts today. Null when their number is braked.
     *
     * @param array<string,int> $lines open numbers => texts sent today
     */
    public static function pickLine(array $t, array $lines): ?string
    {
        $mine = (string)($t['from_number'] ?? '');
        if ($mine !== '' && in_array($mine, Telnyx::numbers(), true)) {
            return isset($lines[$mine]) ? $mine : null;
        }
        if (!$lines) {
            return null;
        }
        asort($lines);
        return (string)array_key_first($lines);
    }

    /** The number to answer a seller from: their thread's number, else the last one that texted them or they wrote to. */
    public static function lineFor(string $phone10): string
    {
        $mine = Telnyx::numbers();
        foreach ([(string)Db::val('SELECT from_number FROM sms_threads WHERE phone = ?', [$phone10]),
                  (string)Db::val("SELECT from_number FROM sms_messages WHERE phone = ? AND from_number IS NOT NULL AND from_number <> '' ORDER BY id DESC LIMIT 1", [$phone10])] as $n) {
            if ($n !== '' && in_array(Telnyx::e164($n), $mine, true)) {
                return Telnyx::e164($n);
            }
        }
        return Telnyx::from();
    }

    /** SQL: the number (column $col) was found by Tracerfy (a Tracerfy contact has it). */
    public static function tracerfySql(string $col): string
    {
        return "EXISTS (SELECT 1 FROM phones tph JOIN contacts tc ON tc.id = tph.contact_id WHERE tph.number = $col AND tc.contact_type = 'tracerfy')";
    }

    /** First texts to Tracerfy numbers sent today (Detroit day). */
    public static function tracerfySentToday(): int
    {
        return (int)Db::val("SELECT COUNT(*) FROM sms_messages m WHERE m.direction = 'outbound' AND m.step = 0 AND m.status <> 'error' AND m.created_at >= ? AND "
            . self::tracerfySql('m.phone'), [self::todayUtc()]);
    }

    /**
     * Drops Tracerfy numbers from a run's first texts once today's sms_tf_daily_max is reached, so they go out a few a
     * day mixed with DealMachine numbers instead of in bulk (Dec 18: 60% delivered in bulk vs 87% in small batches).
     */
    public static function capTracerfy(array $threads): array
    {
        if (!$threads) {
            return $threads;
        }
        $phones = array_column($threads, 'phone');
        $tf = array_flip(array_column(Db::all('SELECT DISTINCT tph.number FROM phones tph JOIN contacts tc ON tc.id = tph.contact_id
            WHERE tc.contact_type = \'tracerfy\' AND tph.number IN (' . implode(',', array_fill(0, count($phones), '?')) . ')', $phones), 'number'));
        $left = max(0, (int)self::setting('sms_tf_daily_max') - self::tracerfySentToday());
        $out = [];
        foreach ($threads as $t) {
            if (isset($tf[$t['phone']])) {
                if ($left <= 0) {
                    continue;
                }
                $left--;
            }
            $out[] = $t;
        }
        return $out;
    }

    /**
     * Spam brake: when sms_brake_pct % or more of the last hour's finished texts (at least sms_brake_min) came back
     * 40002 "Blocked as spam", sending pauses sms_brake_minutes; a second brake the same day stops it until tomorrow.
     * Returns why sending is paused, or null.
     */
    /**
     * One number per seller (v1.27.0): the old SMS app texted one number per lead and delivered 96%+; Leads texted every
     * number of a lead within minutes (the same text to 2-3 numbers), which carriers block. A text waits while another
     * number of the same lead got a text in the last ONE_PER_LEAD_DAYS days; then the next number gets its turn. Since
     * v1.27.9 follow-ups too: on Dec 10 one lead's 6 numbers got the same follow-up within 5 hours, and the Dec 22
     * follow-up blocks were those households' next numbers.
     */
    /** Steps on hold (setting sms_hold_steps, e.g. "1"): their threads wait in the queue, nothing else changes. */
    public static function heldSteps(): array
    {
        return array_values(array_unique(array_map('intval', array_filter(array_map('trim', explode(',', (string)self::setting('sms_hold_steps'))), 'is_numeric'))));
    }

    public static function heldStepsSql(string $col): string
    {
        $h = self::heldSteps();
        return $h ? " AND $col NOT IN (" . implode(',', $h) . ')' : '';
    }

    public const ONE_PER_LEAD_DAYS = 3;

    /**
     * Numbers a carrier spam-blocked (40002) at least once (v1.27.1). The SMS app's retries of undelivered numbers got
     * 74% and a carrier_spam_risk pause (campaign 55); its fresh lists got 95-100%. So a blocked number is not re-texted.
     */
    public static function blockedSql(string $col): string
    {
        return "EXISTS (SELECT 1 FROM sms_messages bm WHERE bm.phone = $col AND bm.direction = 'outbound' AND bm.status = 'failed' AND bm.error LIKE '40002%')";
    }

    public static function onePerLeadSql(): string
    {
        return " AND (t.parcel_id IS NULL OR t.parcel_id = '' OR NOT EXISTS (SELECT 1 FROM sms_threads o JOIN sms_messages om ON om.phone = o.phone
                    WHERE o.parcel_id = t.parcel_id AND o.phone <> t.phone AND om.direction = 'outbound'
                      AND om.created_at > UTC_TIMESTAMP() - INTERVAL " . self::ONE_PER_LEAD_DAYS . " DAY))";
    }

    /** Keeps the first thread of each lead in a batch (the batch is already in send order). */
    public static function firstPerLead(array $threads): array
    {
        $seen = [];
        $out = [];
        foreach ($threads as $t) {
            $k = (string)($t['parcel_id'] ?? '');
            if ($k !== '' && isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $t;
        }
        return $out;
    }

    public static function spamBrake(?string $from = null): ?string
    {
        if (self::setting('sms_brake_on') === '0') {
            return null; // turned off on /sms
        }
        $today = self::now()->format('Y-m-d');
        $key = $from === null ? 'sms_brake' : 'sms_brake_' . Telnyx::phone10($from); // per number since v1.25.0
        $state = json_decode((string)Db::setting($key, '{}'), true) ?: [];
        if (($state['day'] ?? '') !== $today) {
            $state = ['day' => $today, 'count' => 0, 'until' => 0];
        }
        if ((int)$state['count'] >= 2) {
            return 'spam brake: stopped for today (carriers blocking texts as spam)';
        }
        if ((int)$state['until'] > time()) {
            return 'spam brake: paused until ' . self::now()->setTimestamp((int)$state['until'])->format('g:i a');
        }
        $r = Db::one("SELECT SUM(status IN ('delivered', 'failed')) AS done, SUM(status = 'failed' AND error LIKE '40002%') AS spam
                      FROM sms_messages WHERE direction = 'outbound' AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR
                        AND created_at > ?" . ($from === null ? '' : ' AND from_number = ?'),
            array_merge([gmdate('Y-m-d H:i:s', max((int)($state['released'] ?? 0), 0))], $from === null ? [] : [$from]));
        $done = (int)($r['done'] ?? 0);
        $spam = (int)($r['spam'] ?? 0);
        if ($done < (int)self::setting('sms_brake_min') || $spam * 100 < (int)self::setting('sms_brake_pct') * $done) {
            return null;
        }
        $state['count'] = (int)$state['count'] + 1;
        $mins = (int)self::setting('sms_brake_minutes');
        $state['until'] = time() + $mins * 60;
        $state['released'] = $state['until']; // after the pause, count only texts sent after it
        Db::setSetting($key, (string)json_encode($state));
        $line = $from === null ? '' : ' on ' . $from;
        $pct = round($spam / $done * 100);
        if ($state['count'] >= 2) {
            self::alert("SMS spam brake$line: $spam of the last hour's $done texts ($pct%) were blocked as spam again. This number stops until tomorrow; its sellers wait.", 'spam_brake_day' . ($from === null ? '' : '_' . Telnyx::phone10($from)));
            return 'spam brake: stopped for today';
        }
        self::alert("SMS spam brake$line: $spam of the last hour's $done texts ($pct%) were blocked as spam. This number pauses $mins minutes, then resumes on its own.", 'spam_brake' . ($from === null ? '' : '_' . Telnyx::phone10($from)));
        return "spam brake: paused $mins minutes";
    }

    /**
     * Telnyx 40002 ("Blocked as spam - temporary") is a carrier filter, not a bad number: the first time it happens to a
     * number, its thread goes back to the blocked step and is due again SPAM_RETRY_DAYS later (next sending slot).
     * A second 40002 stops the thread as before. Returns false when the thread was not re-queued.
     */
    public const SPAM_RETRY_DAYS = 3;

    public static function retrySpamBlock(string $phone, int $step): bool
    {
        $phone = Telnyx::phone10($phone);
        $blocks = (int)Db::val("SELECT COUNT(*) FROM sms_messages WHERE phone = ? AND direction = 'outbound' AND status = 'failed' AND error LIKE '40002%'", [$phone]);
        if ($blocks > 1) {
            return false;
        }
        $next = self::utc(self::nextSlot(self::now()->modify('+' . self::SPAM_RETRY_DAYS . ' days')));
        return Db::run("UPDATE sms_threads SET step = ?, state = 'active', stop_reason = NULL, next_at = ? WHERE phone = ? AND state IN ('active', 'done')",
            [$step, $next, $phone])->rowCount() > 0;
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

    public const BRIDGE_INBOUND = ['inbound', 'in', 'incoming', 'received'];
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
        return self::bridgeFetch($phone10)['messages'];
    }

    /**
     * Asks the SMS app for one number's messages. IIS on its host answers any path with a "+" (even %2B) with its own
     * 404 (request filtering), so the number goes without it: 1XXXXXXXXXX first, then XXXXXXXXXX. A 404 on both = no
     * conversation ([]); anything else that isn't a message list (auth, server error, timeout) = can't tell (null).
     * Returns ['messages' => array|null, 'tried' => [format => status]].
     */
    public static function bridgeFetch(string $phone10): array
    {
        $token = (string)Env::get('SMS_HISTORY_BRIDGE_TOKEN', '');
        if ($token === '') {
            return ['messages' => null, 'tried' => ['token' => 'not set']];
        }
        $base = rtrim((string)Env::get('SMS_APP_URL', 'https://sms.4-return.com'), '/') . '/api/bridge/conversations/';
        $tried = [];
        foreach (['1' . $phone10, $phone10] as $id) {
            try {
                $r = Http::request('GET', $base . $id . '/messages', ['Accept: application/json', 'x-4return-bridge-token: ' . $token], null, 15);
            } catch (\Throwable $e) {
                Log::error('SMS bridge: ' . $e->getMessage());
                $tried[$id] = 'error';
                return ['messages' => null, 'tried' => $tried];
            }
            $tried[$id] = (string)$r['status'];
            $data = json_decode((string)$r['body'], true);
            if ($r['status'] === 200 && is_array($data['messages'] ?? null)) {
                return ['messages' => $data['messages'], 'tried' => $tried];
            }
            if ($r['status'] !== 404) {
                return ['messages' => null, 'tried' => $tried];
            }
        }
        return ['messages' => [], 'tried' => $tried];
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
            if (in_array($why, ['podio', 'reply', 'delivered'], true)) {
                // left out anyway, but its history tells the planner which text got the reply (follow-up yields)
                $msgs = self::bridgeMessages($phone);
                if ($msgs !== null) {
                    self::importStats($phone, $msgs);
                }
            }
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
                self::importStats($phone, $msgs);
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
            // texts already sent; past campaigns all got the same first text, so they continue at Follow-up 2 (the day 7 text) at least
            $step = max(2, count($out));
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

    /**
     * Records what the SMS app's history says about a number: texts it got before its first reply (all of them if it
     * never replied) and which text (0-3) the reply answered. SmsPlanner::yields() turns this into lead rates per text.
     */
    private static function importStats(string $phone, array $msgs): void
    {
        usort($msgs, static fn($a, $b) => strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? '')));
        $texts = 0;
        $replyStep = null;
        foreach ($msgs as $m) {
            if (in_array(strtolower((string)($m['direction'] ?? '')), self::BRIDGE_INBOUND, true)) {
                $replyStep = $texts > 0 ? min(3, $texts - 1) : null;
                break;
            }
            $texts++;
        }
        Db::run('UPDATE sms_imports SET texts = ?, reply_step = ? WHERE phone = ?', [min(255, $texts), $replyStep, $phone]);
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

    /** Conversation list filters: label and WHERE clause. */
    public const THREAD_FILTERS = [
        'replies' => ['Replies', 't.last_in_at IS NOT NULL'],
        'unread' => ['Unread', 't.unread = 1'],
        'active' => ['In sequence', "t.state = 'active'"],
        'stopped' => ['Stopped / failed', "t.state IN ('stopped', 'failed')"],
        'all' => ['All', '1 = 1'],
    ];

    /** Search on the conversation list: digits match the phone number, anything else the street. */
    private static function threadSearch(string $q): array
    {
        $q = trim($q);
        if ($q === '') {
            return ['', []];
        }
        $digits = preg_replace('/\D/', '', $q);
        if ($digits !== '' && strlen($digits) >= 3 && !preg_match('/[a-z]/i', $q)) {
            return [' AND t.phone LIKE ?', ['%' . substr($digits, -10) . '%']];
        }
        return [' AND (t.address LIKE ? OR p.address LIKE ?)', ['%' . $q . '%', '%' . $q . '%']];
    }

    /** One page of conversations, most recent activity first. */
    public static function threads(string $filter = 'replies', int $limit = 50, int $offset = 0, string $q = ''): array
    {
        $where = (self::THREAD_FILTERS[$filter] ?? self::THREAD_FILTERS['replies'])[1];
        [$sw, $sp] = self::threadSearch($q);
        $order = in_array($filter, ['replies', 'unread'], true) ? 't.last_in_at DESC' : 'COALESCE(t.last_in_at, t.last_out_at, t.created_at) DESC';
        return Db::all(
            "SELECT t.*, p.address AS prop_address, p.status AS lead_status,
                    (SELECT m.body FROM sms_messages m WHERE m.phone = t.phone ORDER BY m.id DESC LIMIT 1) AS last_body,
                    (SELECT m.direction FROM sms_messages m WHERE m.phone = t.phone ORDER BY m.id DESC LIMIT 1) AS last_dir,
                    (SELECT 1 FROM podio_pushes pp WHERE pp.phone = t.phone LIMIT 1) AS in_podio
             FROM sms_threads t LEFT JOIN properties p ON p.parcel_id = t.parcel_id WHERE $where$sw ORDER BY $order, t.phone
             LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $sp
        );
    }

    /** How many conversations each filter has (with the search applied). */
    public static function threadCounts(string $q = ''): array
    {
        [$sw, $sp] = self::threadSearch($q);
        $cols = [];
        foreach (self::THREAD_FILTERS as $k => [, $w]) {
            $cols[] = "SUM($w) AS `$k`";
        }
        $r = Db::one('SELECT ' . implode(', ', $cols) . " FROM sms_threads t LEFT JOIN properties p ON p.parcel_id = t.parcel_id WHERE 1 = 1$sw", $sp) ?? [];
        return array_map(static fn($v) => (int)$v, $r);
    }

    /**
     * Deletes everything Leads has about a number's conversation: the thread, every text in and out, its webhooks,
     * the "Text from" notes on the lead, and the past-campaign check. The opt-out list is never touched (a STOP
     * stays a STOP). $podio also removes the Podio push record (the Podio items themselves stay in Podio);
     * $allowAgain also removes the number from campaigns, so it can be picked and texted again.
     *
     * @return array<string,int> rows removed per table
     */
    public static function deleteConversation(string $phone, bool $podio = false, bool $allowAgain = false): array
    {
        $phone = Telnyx::phone10($phone);
        if (strlen($phone) !== 10) {
            return [];
        }
        $fmt = sprintf('(%s) %s-%s', substr($phone, 0, 3), substr($phone, 3, 3), substr($phone, 6));
        $out = [
            'texts' => Db::run('DELETE FROM sms_messages WHERE phone = ?', [$phone])->rowCount(),
            'conversation' => Db::run('DELETE FROM sms_threads WHERE phone = ?', [$phone])->rowCount(),
            'webhooks' => Db::run('DELETE FROM sms_webhooks WHERE body LIKE ?', ['%+1' . $phone . '%'])->rowCount(),
            'notes' => Db::run("DELETE FROM lead_events WHERE kind = 'note' AND body LIKE ?", ['Text from ' . $fmt . ':%'])->rowCount(),
            'checks' => Db::run('DELETE FROM sms_imports WHERE phone = ?', [$phone])->rowCount(),
        ];
        if ($podio) {
            $out['podio'] = Db::run('DELETE FROM podio_pushes WHERE phone = ?', [$phone])->rowCount();
        }
        if ($allowAgain) {
            $out['campaigns'] = Db::run('DELETE FROM campaign_numbers WHERE phone = ?', [$phone])->rowCount()
                + Db::run('DELETE FROM sms_export_log WHERE phone = ?', [$phone])->rowCount();
        }
        return $out;
    }

    public static function messages(string $phone10): array
    {
        return Db::all('SELECT id, direction, body, created_at, status, step, error FROM sms_messages WHERE phone = ? ORDER BY id', [Telnyx::phone10($phone10)]);
    }

    // ------------------------------------------------------------------ auto mode

    /** System user for the drafts auto mode builds. */
    public static function autoUser(): array
    {
        return ['id' => null, 'role' => 'admin', 'client_id' => null, 'email' => 'auto mode'];
    }

    /** Leads auto mode may pick: Home Detroit pool, status New, individual owner, score floor (+ motivators), never in a campaign. */
    public static function eligibleWhere(): array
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

    /**
     * Leads on a tax foreclosure list that is still pending and arrived in the last 21 days (e.g. Macomb's December
     * notice): a race with other buyers, so the planner traces and texts them before anything else.
     */
    public const FRESH_LIST_SQL = "EXISTS (SELECT 1 FROM signals fs WHERE fs.parcel_id = p.parcel_id AND fs.type = 'tax_forfeiture' AND fs.active = 1
                                    AND fs.event_date >= CURDATE() AND fs.first_seen_at >= UTC_TIMESTAMP() - INTERVAL 21 DAY)";

    /** Send tier of a thread (t = sms_threads, p = properties): 0 fresh-list first text, 1 follow-up, 2 other first text. */
    public static function tierSql(): string
    {
        return "CASE WHEN t.step = 0 AND p.parcel_id IS NOT NULL AND " . self::FRESH_LIST_SQL . " THEN 0 WHEN t.step > 0 THEN 1 ELSE 2 END";
    }

    /** ORDER BY for the sender: tier, then expected yield of the step. */
    public static function sendOrderSql(array $y): string
    {
        return sprintf('%s, CASE t.step WHEN 0 THEN %F WHEN 1 THEN %F WHEN 2 THEN %F ELSE %F END DESC', self::tierSql(), $y['new'], $y['fu1'], $y['fu2'], $y['fu3']);
    }

    /** A newly published list is being worked: fresh-list leads still to trace, or fresh first texts queued. */
    public static function freshListActive(): bool
    {
        [$w, $p] = self::eligibleWhere();
        if (Db::val("SELECT 1 FROM properties p WHERE $w AND " . self::FRESH_LIST_SQL . " LIMIT 1", $p)) {
            return true;
        }
        return (bool)Db::val("SELECT 1 FROM sms_threads t JOIN properties p ON p.parcel_id = t.parcel_id
                              WHERE t.state = 'active' AND t.step = 0 AND " . self::FRESH_LIST_SQL . " LIMIT 1");
    }

    /** Untraced leads on a fresh published list that auto mode may trace (they get credits first). */
    public static function freshTraceable(): int
    {
        [$w, $p] = self::eligibleWhere();
        return (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $w AND p.traced_at IS NULL AND " . self::FRESH_LIST_SQL, $p);
    }

    /** Picks $n leads: fresh foreclosure lists first, then the best scores plus sms_explore_pct % at random (to learn what works). */
    public static function pick(int $n): array
    {
        if ($n <= 0) {
            return [];
        }
        [$w, $p] = self::eligibleWhere();
        $fresh = array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE $w AND " . self::FRESH_LIST_SQL . " ORDER BY p.score DESC, p.parcel_id LIMIT " . $n, $p), 'parcel_id');
        if (count($fresh) >= $n) {
            return $fresh;
        }
        if ($fresh) {
            $w .= ' AND p.parcel_id NOT IN (' . implode(',', array_fill(0, count($fresh), '?')) . ')';
            $p = [...$p, ...$fresh];
            $n -= count($fresh);
        }
        $explore = (int)floor($n * (int)self::setting('sms_explore_pct') / 100);
        $top = array_merge($fresh, array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE $w ORDER BY p.score DESC, p.parcel_id LIMIT " . ($n - $explore), $p), 'parcel_id'));
        if ($explore > 0) {
            $not = $top ? ' AND p.parcel_id NOT IN (' . implode(',', array_fill(0, count($top), '?')) . ')' : '';
            $top = array_merge($top, array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE $w$not ORDER BY RAND() LIMIT $explore", [...$p, ...$top]), 'parcel_id'));
        }
        return $top;
    }

    public static function utcToLocal(string $utc): string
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
            'podio_today' => SmsPlanner::podioToday(),
            'pushed_today' => $one('SELECT COUNT(*) FROM podio_pushes WHERE created_at >= ?', [$t]),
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
            $pool = self::poolSize();
            if ($pool < 1500) {
                $said[] = self::alert("Planner: only $pool eligible leads left to trace in the Home Detroit pool. Add data or lower the minimum score.", 'pool_low');
            }
        }
        $said = array_filter($said);
        return $said ? 'alerts: ' . implode(' | ', $said) : 'all good';
    }

    /**
     * Posts an operational alert to Slack (SLACK_ALERT_WEBHOOK_URL) and keeps the last 20 for the SMS page.
     * With a $key, the same alert is sent at most once a day. Returns the key/text when sent, null when skipped.
     */
    public static function alert(string $text, ?string $key, string $icon = ':rotating_light: Leads SMS: '): ?string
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
                Http::request('POST', $url, ['Content-Type: application/json'], (string)json_encode(['text' => $icon . $text]), 10);
            } catch (\Throwable $e) {
                Log::error('slack alert: ' . $e->getMessage());
            }
        }
        return $key ?? 'note';
    }

    /**
     * Slack card for a seller's reply with what Leads knows: owner, property, county, value/equity, distress signals,
     * which text they answered, and buttons (New Podio Seller, lead, conversation). The SMS app's own card only knows
     * numbers uploaded to it by CSV, so replies to texts sent from Leads came in with no property or owner.
     *
     * @return array|null the Slack payload (null when there is nothing to post to)
     */
    public static function replyCard(string $phone, string $text, array $t, bool $post = true): ?array
    {
        $url = trim((string)Env::get('SLACK_ALERT_WEBHOOK_URL', ''));
        $props = PodioSeller::properties($phone);
        $p = null;
        if (!empty($t['parcel_id'])) {
            $p = Db::one('SELECT * FROM properties WHERE parcel_id = ?', [$t['parcel_id']]);
            foreach ($props as $x) {
                if ($x['parcel_id'] === $t['parcel_id']) {
                    $p = $x; // with the contact's name
                }
            }
        }
        $p ??= $props[0] ?? null;
        $base = rtrim((string)Env::get('APP_URL', 'https://leads.4-return.com'), '/');
        $fmt = sprintf('(%s) %s-%s', substr($phone, 0, 3), substr($phone, 3, 3), substr($phone, 6));
        $last = Db::one("SELECT step, created_at FROM sms_messages WHERE phone = ? AND direction = 'outbound' ORDER BY id DESC LIMIT 1", [$phone]);
        $which = $last && $last['step'] !== null ? ['First text', 'Follow-up 1', 'Follow-up 2', 'Follow-up 3', 'County date text'][min(4, (int)$last['step'])] ?? 'Text' : 'Earlier campaign (SMS app)';
        $campaign = !empty($t['campaign_id']) ? (string)Db::val('SELECT name FROM campaigns WHERE id = ?', [$t['campaign_id']]) : '';
        $tc = static fn(?string $s): string => ucwords(strtolower(trim((string)$s)));
        $lines = ['*LEAD CONVERSATION - Home Detroit*', ''];
        if ($p) {
            $owner = trim((string)($p['full_name'] ?? '')) ?: $tc($p['owner1'] ?? '');
            $owner2 = $tc($p['owner2'] ?? '');
            $lines[] = '*Lead:* ' . ($owner !== '' ? $owner : 'unknown') . ($owner2 !== '' && stripos($owner, $owner2) === false ? ' & ' . $owner2 : '');
        }
        $lines[] = '*Phone:* <tel:+1' . $phone . '|+1 ' . substr($phone, 0, 3) . ' ' . substr($phone, 3, 3) . ' ' . substr($phone, 6) . '>';
        if ($p) {
            $state = strtoupper((string)($p['state'] ?? '')) ?: 'MI';
            $lines[] = '*Property:* ' . $tc($p['address']) . ', ' . $tc($p['municipality']) . ', ' . $state . (!empty($p['zip']) ? ' ' . $p['zip'] : '')
                . ' (' . $tc($p['county'] ?? 'Wayne') . ' County)';
            $mail = trim((string)($p['mail_address'] ?? ''));
            if ($mail !== '' && !PodioSeller::sameStreet($mail, (string)$p['address'])) {
                $lines[] = '*Owner mails to:* ' . $tc($mail) . ', ' . $tc($p['mail_city'] ?? '') . ' ' . strtoupper((string)($p['mail_state'] ?? ''));
            }
            $sig = [];
            foreach (Db::all('SELECT * FROM signals WHERE parcel_id = ? AND active = 1 ORDER BY event_date DESC LIMIT 4', [$p['parcel_id']]) as $s) {
                $sig[] = Motivators::signalLabel($s) . ($s['type'] === 'tax_forfeiture' && $s['amount'] !== null ? ', owes ' . money($s['amount']) : '');
            }
            if ($sig) {
                $lines[] = '*Why:* ' . implode(' · ', $sig);
            }
            $val = [];
            if (!empty($p['dm_estimated_value'])) {
                $val[] = money($p['dm_estimated_value']);
            }
            if (($p['dm_equity_pct'] ?? null) !== null) {
                $val[] = round((float)$p['dm_equity_pct']) . '% equity';
            }
            if (!empty($p['dm_beds'])) {
                $val[] = (int)$p['dm_beds'] . ' bd / ' . (float)($p['dm_baths'] ?? 0) . ' ba';
            }
            $val[] = 'score ' . (int)$p['score'];
            $lines[] = '*Value:* ' . implode(' · ', $val);
        } else {
            $lines[] = '_No property in Leads for this number (older SMS app campaign)._';
        }
        $lines[] = '';
        // every reply of this seller, oldest first: a later reply edits the same card instead of posting a new one
        $ins = array_reverse(Db::all("SELECT body, created_at FROM sms_messages WHERE phone = ? AND direction = 'inbound' ORDER BY id DESC LIMIT 12", [$phone]));
        if (count($ins) > 1) {
            $lines[] = '*Replies (' . count($ins) . '):*';
            foreach ($ins as $m) {
                $lines[] = '• "' . mb_strimwidth(trim((string)$m['body']), 0, 400, '…') . '" _' . date('g:i a', (int)strtotime(self::utcToLocal((string)$m['created_at']))) . '_';
            }
        } else {
            $lines[] = '*Latest reply:*';
            $lines[] = '"' . mb_strimwidth($text, 0, 2500, '…') . '"';
        }
        $lines[] = '_Answered: ' . $which . ($campaign !== '' ? ' · ' . $campaign : '') . '_';
        $blocks = [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $lines)]]];
        $buttons = [['type' => 'button', 'style' => 'primary', 'text' => ['type' => 'plain_text', 'text' => 'New Podio Seller'],
            'url' => $base . '/podio/new?phone=' . $phone . ($p ? '&pid=' . rawurlencode((string)$p['parcel_id']) : '')]];
        if ($p) {
            $buttons[] = ['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'Open lead'], 'url' => $base . '/lead?id=' . rawurlencode((string)$p['parcel_id'])];
        }
        $buttons[] = ['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'Conversation'], 'url' => $base . '/sms/thread?phone=' . $phone];
        $blocks[] = ['type' => 'actions', 'elements' => $buttons];
        $payload = ['text' => 'Reply from ' . $fmt . ($p ? ' · ' . $p['address'] : '') . ': ' . mb_strimwidth($text, 0, 200, '…'), 'blocks' => $blocks];
        if ($post && ($url !== '' || Slack::canThread())) {
            // the seller already has a card from Leads: edit it (all replies listed), no second card
            $old = (string)($t['slack_ts'] ?? Db::val('SELECT slack_ts FROM sms_threads WHERE phone = ?', [$phone]) ?? '');
            if ($old !== '' && Slack::update($old, $payload)) {
                return $payload;
            }
            $ts = Slack::post($payload);
            if ($ts) {
                // the card's message id: "In Podio" and other notes about this seller go into its thread
                Db::run('UPDATE sms_threads SET slack_ts = ? WHERE phone = ?', [$ts, $phone]);
            }
        }
        return $payload;
    }

    public static function alerts(): array
    {
        return json_decode((string)Db::setting('sms_alerts', '[]'), true) ?: [];
    }
}
