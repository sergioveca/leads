<?php
declare(strict_types=1);

namespace Leads;

/**
 * The SMS planner (docs/sms.md): every sending day it decides how to reach the goal of sms_target_leads Podio
 * leads, and re-decides on every cron run (10 min) with what was actually sent.
 *
 * - Yields: expected Podio leads per text, per kind (new = first text, fu1-fu3 = follow-ups), measured over 30 days
 *   from Leads' own texts and the SMS app's history (past-campaign imports), on top of priors.
 * - Capacity: texts that fit in what is left of the window at the pause between texts, within the daily cap.
 * - Free first: due follow-ups, past CSV campaigns (imported automatically), and leads already skip traced but never
 *   texted are always sent up to capacity, best yield first. Credits are spent on new traces only to close the gap,
 *   within the day's budget: (monthly cap - used) / sending days left in the month.
 * - Still short: the fast pause (sms_fast_gap_min/max) for the rest of the day; then a Slack alert with the reason.
 */
final class SmsPlanner
{
    public const KINDS = ['new', 'fu1', 'fu2', 'fu3', 'fu4'];

    /** [leads, texts] priors: first texts 1 lead per 17 (Nov 25, 2026 campaign); follow-ups assumed lower until measured. */
    public const PRIORS = ['new' => [1, 17], 'fu1' => [1, 40], 'fu2' => [1, 60], 'fu3' => [1, 80], 'fu4' => [1, 80]];

    /** Average credits per traced lead and textable numbers per traced lead, before history (DealMachine: ~2 per match). */
    /** Share of SMS-app replies that became Podio leads (Dec 1, 2026 campaign: 20 of 45). */
    public const REPLY_LEAD = 0.45;

    private const PRIOR_CREDITS_PER_LEAD = 1.2;
    private const PRIOR_NUMBERS_PER_LEAD = 0.6;

    public static function kind(int $step): string
    {
        return $step <= 0 ? 'new' : 'fu' . min(4, $step);
    }

    // ------------------------------------------------------------------ what each kind of text yields

    /**
     * @return array<string, array{yield:float, leads:float, texts:int, leads_old:int, texts_old:int, leads_leads:int, texts_leads:int}>
     */
    public static function yields(): array
    {
        $out = [];
        foreach (self::KINDS as $k) {
            $out[$k] = ['leads_leads' => 0, 'texts_leads' => 0, 'leads_old' => 0, 'texts_old' => 0];
        }
        // Leads' own texts, 30 days back, at least 2 days old (time for replies and the Podio push)
        foreach (Db::all("SELECT step, COUNT(*) AS n FROM sms_messages WHERE direction = 'outbound' AND step IS NOT NULL AND status <> 'error'
                          AND created_at BETWEEN UTC_TIMESTAMP() - INTERVAL 30 DAY AND UTC_TIMESTAMP() - INTERVAL 2 DAY GROUP BY step") as $r) {
            $out[self::kind((int)$r['step'])]['texts_leads'] += (int)$r['n'];
        }
        // each Podio push goes to the last sequence text before the seller's first reply
        $pushed = Db::all("SELECT DISTINCT pp.phone FROM podio_pushes pp JOIN sms_threads t ON t.phone = pp.phone");
        foreach ($pushed as $p) {
            $firstIn = Db::val("SELECT MIN(created_at) FROM sms_messages WHERE phone = ? AND direction = 'inbound'", [$p['phone']]);
            if (!$firstIn) {
                continue;
            }
            $last = Db::one("SELECT step, created_at FROM sms_messages WHERE phone = ? AND direction = 'outbound' AND step IS NOT NULL AND status <> 'error'
                             AND created_at <= ? ORDER BY created_at DESC, id DESC LIMIT 1", [$p['phone'], $firstIn]);
            if ($last && strtotime($last['created_at'] . ' UTC') >= time() - 30 * 86400 && strtotime($last['created_at'] . ' UTC') <= time() - 2 * 86400) {
                $out[self::kind((int)$last['step'])]['leads_leads']++;
            }
        }
        // the SMS app's history for past-campaign numbers (checked by Sms::processImports)
        // Most past-campaign Podio leads were created outside Leads' Podio button (no podio_pushes row), so a reply in the
        // SMS app counts as REPLY_LEAD of a lead (Dec 1, 2026: 45 replies -> 20 Podio leads); a Leads push counts as 1.
        $old = Db::all('SELECT i.texts, i.reply_step, (SELECT 1 FROM podio_pushes pp WHERE pp.phone = i.phone LIMIT 1) AS pushed
                        FROM sms_imports i WHERE i.texts IS NOT NULL AND i.texts > 0');
        foreach ($old as $r) {
            for ($s = 0; $s < min(4, (int)$r['texts']); $s++) {
                $out[self::kind($s)]['texts_old']++;
            }
            if ($r['reply_step'] !== null) {
                $out[self::kind((int)$r['reply_step'])]['leads_old'] += $r['pushed'] ? 1 : self::REPLY_LEAD;
            }
        }
        foreach ($out as $k => &$o) {
            [$pl, $pt] = self::PRIORS[$k];
            $o['leads_old'] = round($o['leads_old'], 1);
            $o['leads'] = $o['leads_leads'] + $o['leads_old'];
            $o['texts'] = $o['texts_leads'] + $o['texts_old'];
            $o['yield'] = ($o['leads'] + $pl) / ($o['texts'] + $pt);
        }
        unset($o);
        return $out;
    }

    /** Yield per kind, as the planner last stored it (dispatch order uses this). */
    public static function storedYields(): array
    {
        $y = json_decode((string)Db::setting('sms_yields', ''), true);
        $out = [];
        foreach (self::KINDS as $k) {
            $out[$k] = is_array($y) && isset($y[$k]) ? (float)$y[$k] : self::PRIORS[$k][0] / self::PRIORS[$k][1];
        }
        return $out;
    }

    // ------------------------------------------------------------------ capacity and pace

    /** Pause range for a pace: normal = sms_gap_min/max, fast = sms_fast_gap_min/max. */
    public static function gaps(string $pace): array
    {
        $min = (int)Sms::setting($pace === 'fast' ? 'sms_fast_gap_min' : 'sms_gap_min');
        $max = max($min, (int)Sms::setting($pace === 'fast' ? 'sms_fast_gap_max' : 'sms_gap_max'));
        return [$min, $max];
    }

    /** Goal pacing: today's text budget {day, total (texts for the whole day), target, need}, or null when off / not planned. */
    public static function budget(): ?array
    {
        if (Sms::setting('sms_goal_pacing') !== '1' || Sms::setting('sms_auto') !== '1') {
            return null;
        }
        $b = json_decode((string)Db::setting('sms_budget'), true);
        return is_array($b) && ($b['day'] ?? '') === Sms::now()->format('Y-m-d') ? $b : null;
    }

    /** Leads to aim for today: the goal plus the margin, more while a newly published list is being worked. */
    public static function target(int $goal, bool $fresh): float
    {
        $m = 1 + max(0, (int)Sms::setting('sms_goal_margin')) / 100;
        if ($fresh) {
            $m = max($m, max(100, (int)Sms::setting('sms_fresh_goal_pct')) / 100);
        }
        return $goal * $m;
    }

    /** Texts a plan books (traces included). */
    public static function planned(array $plan): int
    {
        return (int)array_sum(array_map(static fn($a) => (int)$a['n'], $plan['alloc']));
    }

    /** Texts that reach $need leads with a plan's mix (its average yield), at most what the plan books. */
    public static function textsFor(float $need, array $plan): int
    {
        $n = self::planned($plan);
        if ($need <= 0 || $n === 0) {
            return 0;
        }
        $avg = $plan['expected'] / $n;
        return $avg > 0 ? min($n, (int)ceil($need / $avg)) : $n;
    }

    /** Pause range spreading $left texts evenly over $secsLeft, within [$min, $max] seconds (±30 % so it isn't robotic). */
    public static function evenGaps(int $left, int $secsLeft, int $min, int $max): array
    {
        $even = $secsLeft / max(1, $left);
        $lo = (int)max($min, min($max, floor($even * 0.7)));
        $hi = (int)max($lo, min($max, ceil($even * 1.3)));
        return [$lo, $hi];
    }

    /** Prior weight of the reply-to-push delay (pushes counted as measured on top of it). */
    private const LAG_PRIOR = 10;

    /** Hours from a text to its Podio push (the seller replies, then we push), for pushes of the last 60 days, sorted. */
    public static function pushLags(): array
    {
        $lags = [];
        foreach (Db::all('SELECT pp.phone, MIN(pp.created_at) AS pushed FROM podio_pushes pp JOIN sms_threads t ON t.phone = pp.phone
                          WHERE pp.created_at >= UTC_TIMESTAMP() - INTERVAL 60 DAY GROUP BY pp.phone') as $r) {
            $firstIn = Db::val("SELECT MIN(created_at) FROM sms_messages WHERE phone = ? AND direction = 'inbound'", [$r['phone']]);
            if (!$firstIn) {
                continue;
            }
            $sent = Db::val("SELECT MAX(created_at) FROM sms_messages WHERE phone = ? AND direction = 'outbound' AND step IS NOT NULL AND status <> 'error'
                             AND created_at <= ?", [$r['phone'], $firstIn]);
            if ($sent) {
                $lags[] = max(0.0, (strtotime($r['pushed'] . ' UTC') - strtotime($sent . ' UTC')) / 3600);
            }
        }
        sort($lags);
        return $lags;
    }

    /** Share of a text's Podio leads already in $hours after it: measured delays on top of a prior (half in ~3 h). */
    public static function arrived(float $hours, array $lags): float
    {
        if ($hours <= 0) {
            return 0.0;
        }
        $in = 0;
        foreach ($lags as $l) {
            if ($l <= $hours) {
                $in++;
            }
        }
        return ($in + self::LAG_PRIOR * (1 - exp(-$hours / 4.0))) / (count($lags) + self::LAG_PRIOR);
    }

    /**
     * Podio leads still expected today (by midnight Detroit) from texts already sent in the last 3 days: per text, its
     * kind's yield × the share of its leads that arrive between now and midnight. Leads already in are counted as
     * Podio pushes, so a slow day sends more and a good day stops early.
     */
    public static function pendingToday(array $y, array $lags, ?\DateTimeImmutable $now = null): float
    {
        $now ??= Sms::now();
        $toMidnight = ($now->setTime(0, 0)->modify('+1 day')->getTimestamp() - $now->getTimestamp()) / 3600;
        $pending = 0.0;
        foreach (Db::all("SELECT step, FLOOR(TIMESTAMPDIFF(MINUTE, created_at, UTC_TIMESTAMP()) / 15) AS b, COUNT(*) AS n FROM sms_messages
                          WHERE direction = 'outbound' AND step IS NOT NULL AND status <> 'error' AND created_at >= UTC_TIMESTAMP() - INTERVAL 3 DAY
                          GROUP BY step, b") as $r) {
            $age = max(0.0, ((int)$r['b'] * 15 + 7.5) / 60);
            $yk = $y[self::kind((int)$r['step'])] ?? 0.0;
            $pending += (int)$r['n'] * $yk * max(0.0, self::arrived($age + $toMidnight, $lags) - self::arrived($age, $lags));
        }
        return $pending;
    }

    /** Share of the leads from texts still to send today that arrive by midnight (texts mid-way through the rest of the window), at least half. */
    public static function sameDayShare(array $lags, ?\DateTimeImmutable $now = null): float
    {
        $now ??= Sms::now();
        $start = max($now->getTimestamp(), Sms::at($now, Sms::setting('sms_start'))->getTimestamp());
        $end = max($start, Sms::at($now, Sms::setting('sms_end'))->getTimestamp());
        $midnight = $now->setTime(0, 0)->modify('+1 day')->getTimestamp();
        return max(0.5, self::arrived(($midnight - ($start + $end) / 2) / 3600, $lags));
    }

    /**
     * Seller Leads in Home Detroit's Podio today (ours: our Podio login or our Lead Source, as on the weekly invoice
     * report). Podio is read at most every 5 minutes; pushes from Leads since that read are added on top. Falls back to
     * Leads' own pushes when Podio can't be read.
     */
    public static function podioToday(): int
    {
        $day = Sms::now()->format('Y-m-d');
        $c = json_decode((string)Db::setting('podio_today_cache'), true);
        if (!is_array($c) || ($c['day'] ?? '') !== $day || time() - (int)($c['at'] ?? 0) > 300) {
            if (!Podio::configured()) {
                return self::pushedToday();
            }
            try {
                $c = ['day' => $day, 'n' => count(LeadReport::fromRange($day, $day)), 'at' => time()];
            } catch (\Throwable $e) {
                $c = ['day' => $day, 'n' => null, 'at' => time()]; // retry in 5 minutes
            }
            Db::setSetting('podio_today_cache', (string)json_encode($c));
        }
        if (!isset($c['n'])) {
            return self::pushedToday();
        }
        return (int)$c['n'] + (int)Db::val('SELECT COUNT(*) FROM podio_pushes WHERE created_at >= ?', [gmdate('Y-m-d H:i:s', (int)$c['at'])]);
    }

    /** Podio leads pushed from Leads today (the review page). */
    public static function pushedToday(): int
    {
        return (int)Db::val('SELECT COUNT(*) FROM podio_pushes WHERE created_at >= ?', [Sms::todayUtc()]);
    }

    /** Today's pace (the planner switches to fast when the goal needs it). */
    public static function pace(): string
    {
        return Db::setting('sms_pace_day') === Sms::now()->format('Y-m-d') ? 'fast' : 'normal';
    }

    /** Texts that still fit today at this pace: seconds left in the window / average pause, within the daily cap. */
    public static function capacity(string $pace, ?\DateTimeImmutable $now = null): int
    {
        $now ??= Sms::now();
        if (!in_array((int)$now->format('N'), Sms::days(), true)) {
            return 0;
        }
        $start = Sms::at($now, Sms::setting('sms_start'));
        $end = Sms::at($now, Sms::setting('sms_end'));
        $secs = max(0, $end->getTimestamp() - max($now->getTimestamp(), $start->getTimestamp()));
        [$min, $max] = self::gaps($pace);
        $avg = ($min + $max) / 2 + 1.0; // + ~1 s per send (Telnyx call, checks)
        return max(0, min((int)floor($secs / $avg), (int)Sms::setting('sms_daily_cap') - Sms::sentToday()));
    }

    // ------------------------------------------------------------------ credits

    /** Credits the planner may spend today: the fixed sms_credits_day, or what is left this month spread over the sending days left. */
    public static function creditsBudget(?\DateTimeImmutable $now = null): int
    {
        $now ??= Sms::now();
        $fixed = (int)Sms::setting('sms_credits_day');
        // a one-day boost ("YYYY-MM-DD:credits", e.g. to trace a new foreclosure list fast) replaces the budget that day only
        $boost = explode(':', (string)Db::setting('sms_credits_boost', ''));
        if (count($boost) === 2 && $boost[0] === $now->format('Y-m-d') && (int)$boost[1] > 0) {
            $fixed = (int)$boost[1];
        }
        $spentToday = self::creditsSpentToday();
        if ($fixed > 0) {
            $left = SkipTrace::monthlyCap(null) - SkipTrace::creditsUsedThisMonth();
            return max(0, min($fixed, $left + $spentToday));
        }
        // sending days left until the credits reset: DealMachine's billing cycle end (synced), else the month end
        $cycleEnd = SkipTrace::cycleEnd();
        $until = $cycleEnd
            ? (new \DateTimeImmutable($cycleEnd, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(Sms::TZ))->setTime(0, 0)->modify('-1 day')
            : $now->modify('last day of this month')->setTime(0, 0);
        $daysLeft = 0;
        for ($d = $now->setTime(0, 0); $d <= $until && $daysLeft < 62; $d = $d->modify('+1 day')) {
            $daysLeft += in_array((int)$d->format('N'), Sms::days(), true) ? 1 : 0;
        }
        $leftThisMonth = SkipTrace::monthlyCap(null) - SkipTrace::creditsUsedThisMonth() + $spentToday; // as of this morning
        return max(0, (int)floor($leftThisMonth / max(1, $daysLeft)));
    }

    public static function creditsSpentToday(): int
    {
        return (int)Db::val("SELECT COALESCE(SUM(credits_used), 0) FROM skiptrace_runs WHERE trigger_type = 'auto' AND created_at >= ?", [Sms::todayUtc()]);
    }

    /**
     * Skip-trace rates over 60 days (with priors): credits per traced lead, textable numbers per traced lead.
     *
     * @return array{cpl:float, npl:float}
     */
    public static function traceRates(): array
    {
        $r = Db::one('SELECT COALESCE(SUM(credits_used), 0) AS c, COALESCE(SUM(submitted), 0) AS s FROM skiptrace_runs WHERE created_at > UTC_TIMESTAMP() - INTERVAL 60 DAY');
        $creditsPerLead = ((float)$r['c'] + self::PRIOR_CREDITS_PER_LEAD * 20) / ((float)$r['s'] + 20);
        $t = Db::one("SELECT COUNT(DISTINCT p.parcel_id) AS leads, COUNT(DISTINCT ph.number) AS numbers FROM properties p
                      LEFT JOIN contacts c ON c.parcel_id = p.parcel_id LEFT JOIN phones ph ON ph.contact_id = c.id AND ph.phone_type = 'wireless' AND COALESCE(ph.is_dnc, 0) = 0
                      WHERE p.workspace_id = 1 AND p.traced_at > UTC_TIMESTAMP() - INTERVAL 60 DAY");
        $numbersPerLead = ((float)$t['numbers'] + self::PRIOR_NUMBERS_PER_LEAD * 20) / ((float)$t['leads'] + 20);
        return ['cpl' => max(0.1, $creditsPerLead), 'npl' => max(0.05, $numbersPerLead)];
    }

    // ------------------------------------------------------------------ supply

    /** Lead filters for leads already traced, with a textable number, never texted: free to text (any score). */
    private static function tracedWhere(): array
    {
        $f = LeadQuery::filters(['ws' => Workspace::DETROIT, 'view' => 'pool', 'status' => 'new', 'min' => 0,
            'all' => ['individual'], 'traced' => 'ready', 'texted' => 'never']);
        return LeadQuery::where($f);
    }

    /** @return array<int, array{parcel_id:string, numbers:int}> traced, never-texted leads, best score first */
    public static function tracedLeads(int $limit = 5000): array
    {
        [$w, $p] = self::tracedWhere();
        return Db::all(
            "SELECT p.parcel_id, (SELECT COUNT(DISTINCT ph.number) FROM contacts c JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number
                                  WHERE c.parcel_id = p.parcel_id AND ph.phone_type = 'wireless' AND COALESCE(ph.is_dnc, 0) = 0 AND o.id IS NULL
                                    AND NOT EXISTS (SELECT 1 FROM campaign_numbers cn WHERE cn.phone = ph.number)
                                    AND NOT EXISTS (SELECT 1 FROM sms_threads st WHERE st.phone = ph.number)"
                                    . (Sms::setting('sms_tf_enabled') === '0' ? ' AND NOT ' . Sms::tracerfySql('ph.number') : '') . ") AS numbers
             FROM properties p WHERE $w HAVING numbers > 0 ORDER BY p.score DESC, p.parcel_id LIMIT " . (int)$limit,
            $p
        );
    }

    /** Untraced leads auto mode may trace (the existing pool rules: score floor, individual owner...). */
    public static function traceableCount(): int
    {
        [$w, $p] = Sms::eligibleWhere();
        return (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $w AND p.traced_at IS NULL", $p);
    }

    /** Active threads due before today's window ends, per kind. */
    public static function dueByKind(?\DateTimeImmutable $now = null): array
    {
        $now ??= Sms::now();
        $end = Sms::utc(Sms::at($now, Sms::setting('sms_end')));
        $out = array_fill_keys(self::KINDS, 0);
        $tf = Sms::setting('sms_tf_enabled') === '0' ? ' AND NOT ' . Sms::tracerfySql('sms_threads.phone') : '';
        $tf .= Sms::setting('sms_skip_blocked') === '1' ? ' AND NOT ' . Sms::blockedSql('sms_threads.phone') : '';
        $tf .= Sms::heldStepsSql('sms_threads.step');
        foreach (Db::all("SELECT step, COUNT(*) AS n FROM sms_threads WHERE state = 'active' AND next_at <= ?$tf GROUP BY step", [$end]) as $r) {
            $out[self::kind((int)$r['step'])] += (int)$r['n'];
        }
        return $out;
    }

    /** Due follow-ups limited to $max for the rest of today, best yield first (first texts untouched). */
    public static function capFollowups(array $due, array $y, int $max): array
    {
        $fu = array_filter(array_keys($due), static fn($k) => $k !== 'new');
        usort($fu, static fn($a, $b) => ($y[$b] ?? 0) <=> ($y[$a] ?? 0));
        foreach ($fu as $k) {
            $due[$k] = min((int)$due[$k], $max);
            $max -= $due[$k];
        }
        return $due;
    }

    /** Texts sent today per kind. */
    public static function sentByKind(): array
    {
        $out = array_fill_keys(self::KINDS, 0);
        foreach (Db::all("SELECT step, COUNT(*) AS n FROM sms_messages WHERE direction = 'outbound' AND step IS NOT NULL AND status <> 'error' AND created_at >= ? GROUP BY step",
            [Sms::todayUtc()]) as $r) {
            $out[self::kind((int)$r['step'])] += (int)$r['n'];
        }
        return $out;
    }

    // ------------------------------------------------------------------ the decision

    /**
     * Works out today's plan at a pace (pure arithmetic on the supply).
     *
     * @param array<string,float> $y yields per kind
     * @param array<string,int> $due queued threads due today per kind
     * @return array{expected:float, alloc:array, trace_numbers:int, traced_numbers:int, capacity:int}
     */
    public static function solve(float $goalLeft, int $capacity, array $y, array $due, int $tracedNumbers, int $pendingNumbers, int $traceNumbersMax,
                                 bool $freshList = true, int $freshTraceMax = -1): array
    {
        // $freshList: a newly published list is being worked, so its new contacts come before follow-ups (as on Macomb's
        // 2027 day): already traced first, then traces of that list ($freshTraceMax numbers). Otherwise due follow-ups
        // are booked first. Credits (v1.21.2) are spent only for the gap that free texts leave, and follow-ups are
        // never swapped out for new traces: behind on the goal = more follow-ups, not more credits.
        $freshTraceMax = $freshTraceMax < 0 ? $traceNumbersMax : min($freshTraceMax, $traceNumbersMax);
        // free groups, best yield first; "traced" = leads already traced, never texted; "pending" = today's trace batch in progress
        $groups = [];
        foreach ($due as $k => $n) {
            $groups[] = ['key' => "due_$k", 'yield' => $y[$k], 'supply' => $n];
        }
        // first texts (new contacts) always come first: follow-ups may be tired numbers, so they never crowd out new owners
        $first = [['key' => 'pending', 'yield' => $y['new'], 'supply' => $pendingNumbers], ['key' => 'traced', 'yield' => $y['new'], 'supply' => $tracedNumbers]];
        usort($groups, static fn($a, $b) => $b['yield'] <=> $a['yield']);
        $left = $capacity;
        $alloc = [];
        $expected = 0.0;
        $trace = 0;
        $order = $freshList ? [...$first, ['key' => 'trace'], ...$groups] : [...$groups, ...$first];
        foreach ($order as $g) {
            if ($g['key'] === 'trace') {
                // the fresh list's traces: only what the gap needs
                $gapTexts = $expected < $goalLeft ? (int)ceil(($goalLeft - $expected) / max(0.0001, $y['new'])) : 0;
                $trace = max(0, min($left, $freshTraceMax, $gapTexts));
                $left -= $trace;
                $expected += $trace * $y['new'];
                continue;
            }
            $n = max(0, min($g['supply'], $left));
            $alloc[$g['key']] = ['n' => $n, 'yield' => $g['yield'], 'supply' => $g['supply']];
            $left -= $n;
            $expected += $n * $g['yield'];
        }
        // still short: new traces in spare room, then in place of texts that yield less (never follow-ups)
        $low = array_values(array_filter(array_keys($alloc), static fn($k) => $alloc[$k]['yield'] < $y['new'] && $alloc[$k]['n'] > 0
            && !str_starts_with($k, 'due_')));
        usort($low, static fn($a, $b) => $alloc[$a]['yield'] <=> $alloc[$b]['yield']);
        while ($expected < $goalLeft && $trace < $traceNumbersMax) {
            if ($left > 0) {
                $take = (int)min($left, $traceNumbersMax - $trace, max(1, (int)ceil(($goalLeft - $expected) / max(0.0001, $y['new']))));
                $left -= $take;
                $trace += $take;
                $expected += $take * $y['new'];
                continue;
            }
            $k = $low[0] ?? null;
            if ($k === null) {
                break; // capacity full of texts that yield as much: tracing more can't help today
            }
            $gain = $y['new'] - $alloc[$k]['yield'];
            $take = (int)min($alloc[$k]['n'], $traceNumbersMax - $trace, max(1, (int)ceil(($goalLeft - $expected) / $gain)));
            $alloc[$k]['n'] -= $take;
            $trace += $take;
            $expected += $take * $gain;
            if ($alloc[$k]['n'] === 0) {
                array_shift($low);
            }
        }
        $alloc['trace'] = ['n' => $trace, 'yield' => $y['new'], 'supply' => $traceNumbersMax];
        return ['expected' => $expected, 'alloc' => $alloc, 'trace_numbers' => $trace, 'capacity' => $capacity];
    }

    /** Today's trace batch in progress ("Auto · date" draft), if any. */
    public static function draft(): ?array
    {
        return Db::one("SELECT * FROM campaigns WHERE auto = 1 AND status = 'draft' ORDER BY id DESC LIMIT 1");
    }

    /**
     * Cron step (sms_plan): plan, queue traced leads, trace what the gap needs, set the pace, tell Slack.
     */
    public static function run(float $deadline): string
    {
        $now = Sms::now();
        $today = $now->format('Y-m-d');
        $sendingDay = in_array((int)$now->format('N'), Sms::days(), true);
        if (Sms::setting('sms_auto') !== '1') {
            // paused: no planning, but a sending day still gets its 9 p.m. report
            return $sendingDay && (int)$now->format('G') >= self::EOD_HOUR ? self::evening($today) : 'planner off';
        }
        $end = Sms::at($now, Sms::setting('sms_end'));
        // past CSV campaigns: their numbers are checked against the SMS app once a day, any hour (free follow-ups, ready by morning)
        $bridge = (string)Env::get('SMS_HISTORY_BRIDGE_TOKEN', '') !== '' || Sms::$bridgeFake !== null;
        if ($bridge && Db::setting('sms_import_day') !== $today) {
            Db::setSetting('sms_import_day', $today);
            Sms::importCampaigns(array_column(Sms::pastCampaigns(), 'id'));
        }
        // planning starts 2 hours before the window (7 a.m. for a 9 a.m. start): time to skip trace before the first text
        if (!$sendingDay || $now < Sms::at($now, Sms::setting('sms_start'))->modify('-2 hours')) {
            return 'not a planning time (sending days, from 2 hours before the window)';
        }
        if ($now >= $end) {
            return self::evening($today);
        }
        // a draft from an earlier day goes back to the pool
        $draft = self::draft();
        if ($draft && substr(Sms::utcToLocal($draft['created_at']), 0, 10) !== $today) {
            Campaigns::deleteDraft((int)$draft['id']);
            $draft = null;
        }
        $yields = self::yields();
        $y = array_map(static fn($r) => $r['yield'], $yields);
        Db::setSetting('sms_yields', (string)json_encode(array_map(static fn($v) => round($v, 5), $y)));
        $goal = (int)Sms::setting('sms_target_leads');
        $sent = self::sentByKind();
        $expectedSent = 0.0;
        foreach ($sent as $k => $n) {
            $expectedSent += $n * $y[$k];
        }
        $goalLeft = max(0.0, $goal - $expectedSent);
        $due = self::dueByKind($now);
        $traced = self::tracedLeads();
        $tracedNumbers = array_sum(array_map(static fn($r) => (int)$r['numbers'], $traced));
        $rates = self::traceRates();
        $budget = self::creditsBudget($now);
        $spent = self::creditsSpentToday();
        $hasDm = SkipTrace::configured();
        $pendingLeads = $draft ? count(Campaigns::untraced((int)$draft['id'])) : 0;
        $pendingNumbers = (int)round($pendingLeads * $rates['npl']);
        $traceable = $hasDm ? max(0, self::traceableCount() - $pendingLeads) : 0;
        // leads still affordable today (the batch in progress already counted), as textable numbers
        $affordable = max(0, (int)floor(($budget - $spent) / $rates['cpl']) - $pendingLeads);
        $traceMax = $hasDm ? (int)floor(min($affordable, $traceable) * $rates['npl']) : 0;

        // follow-ups: at most sms_fu_daily_max a day (best yield first); behind on the goal, they fill the gap before credits
        $due = self::capFollowups($due, $y, max(0, (int)Sms::setting('sms_fu_daily_max') - array_sum(array_diff_key($sent, ['new' => 0]))));
        $freshTraceMax = $hasDm ? (int)floor(min($affordable, Sms::freshTraceable()) * $rates['npl']) : 0;
        if (Sms::setting('sms_first_enabled') === '0') {
            // follow-ups only: no first texts planned, no credits spent on new traces
            $tracedNumbers = $pendingNumbers = $traceMax = $freshTraceMax = 0;
            $due['new'] = 0; // queued first texts wait too
        }
        $pace = 'normal';
        $fresh = Sms::freshListActive();
        // goal pacing (v1.20.8): leads actually in Podio today + leads still expected today from texts already sent; the
        // gap is what today's texts must bring by midnight (more texts when only part of their leads land today)
        $target = self::target($goal, $fresh);
        $pacing = Sms::setting('sms_goal_pacing') === '1';
        $need = $podio = $pending = $share = null;
        if ($pacing) {
            $lags = self::pushLags();
            $podio = self::podioToday();
            $pending = self::pendingToday($y, $lags, $now);
            $need = max(0.0, $target - $podio - $pending);
            $share = self::sameDayShare($lags, $now);
            $goalLeft = $need / $share;
        }
        $plan = self::solve($goalLeft, self::capacity('normal', $now), $y, $due, $tracedNumbers, $pendingNumbers, $traceMax, $fresh, $freshTraceMax);
        if ($plan['expected'] < $goalLeft - 0.01 && Sms::setting('sms_allow_fast') === '1') {
            $fast = self::solve($goalLeft, self::capacity('fast', $now), $y, $due, $tracedNumbers, $pendingNumbers, $traceMax, $fresh, $freshTraceMax);
            if ($fast['expected'] > $plan['expected'] + 0.01) {
                [$plan, $pace] = [$fast, 'fast'];
            }
        }
        if ($pace === 'fast') {
            Db::setSetting('sms_pace_day', $today);
        }
        $pace = self::pace();
        $room = $plan['capacity'];

        // goal pacing: book only the texts that close today's gap in Podio leads (fewer texts, credits and STOPs on a
        // good day; more on a slow one, up to the room in the window)
        if ($pacing) {
            for ($i = 0; $i < 2; $i++) {
                $texts = self::textsFor($need / $share, $plan);
                if ($texts >= self::planned($plan)) {
                    break;
                }
                $plan = self::solve($need / $share, $texts, $y, $due, $tracedNumbers, $pendingNumbers, $traceMax, $fresh, $freshTraceMax);
            }
            Db::setSetting('sms_budget', (string)json_encode(['day' => $today, 'total' => Sms::sentToday() + self::planned($plan),
                'target' => round($target, 1), 'need' => round($need, 1), 'podio' => $podio, 'pending' => round($pending, 1), 'share' => round($share, 2)]));
        }

        // act: queue the traced leads the plan uses, start tracing what the gap needs
        $did = [];
        $useTraced = (int)($plan['alloc']['traced']['n'] ?? 0);
        if ($useTraced > 0) {
            $ids = [];
            $nums = 0;
            foreach ($traced as $r) {
                if ($nums >= $useTraced) {
                    break;
                }
                $ids[] = (string)$r['parcel_id'];
                $nums += (int)$r['numbers'];
            }
            $q = self::queueLeads($ids, 'Auto · ' . $now->format('D M j') . ' · already traced');
            $did[] = "queued $q numbers from already-traced leads";
        }
        $traceNumbers = (int)$plan['trace_numbers'];
        if ($traceNumbers > 0 && !$draft) {
            $leads = (int)ceil($traceNumbers / $rates['npl']);
            $ids = Sms::pick($leads);
            if ($ids) {
                $cid = Campaigns::createDraft('Auto · ' . $now->format('D M j'), 'SMS planner', Sms::autoUser());
                Db::run('UPDATE campaigns SET auto = 1, workspace_id = ? WHERE id = ?', [Workspace::DETROIT, $cid]);
                Campaigns::add($cid, $ids, Sms::autoUser());
                $draft = Campaigns::find($cid);
                $did[] = 'picked ' . count($ids) . " leads to trace (~$traceNumbers numbers)";
            }
        }
        if ($draft) {
            $did[] = self::traceDraft((int)$draft['id'], $deadline, $budget);
        }

        // what the plan expects, and why it is short
        $expected = $expectedSent + $plan['expected'];
        $short = null;
        if ($expected < $goal - 0.05) {
            $why = [];
            if (!$hasDm) {
                $why[] = 'no DealMachine key for new traces';
            } elseif ($traceable <= 0) {
                $why[] = 'no untraced leads left in the pool (add data or lower the minimum score)';
            } elseif ($budget - $spent <= 0 || $traceMax <= $plan['trace_numbers']) {
                $more = (int)ceil(($goal - $expected) / max(0.0001, $y['new']) / $rates['npl'] * $rates['cpl']);
                $why[] = "today's credits budget (" . number_format($budget) . "); about " . number_format($more) . ' more credits would close it';
            }
            if ($plan['capacity'] <= array_sum(array_map(static fn($a) => $a['n'], $plan['alloc']))) {
                $why[] = 'texts that fit in the window (' . number_format($plan['capacity']) . ' at the ' . $pace . ' pause)';
            }
            $short = 'short by ' . number_format($goal - $expected, 1) . ' leads: ' . ($why ? implode('; ', $why) : 'not enough to text');
        }
        $detail = ['yields' => $yields, 'sent' => $sent, 'due' => $due, 'alloc' => $plan['alloc'], 'traced_numbers' => $tracedNumbers,
            'credits_per_lead' => round($rates['cpl'], 2), 'numbers_per_lead' => round($rates['npl'], 2), 'traceable' => $traceable, 'did' => $did,
            'room' => $room, 'fresh' => $fresh, 'target' => round($target, 1), 'need' => $need === null ? null : round($need, 1),
            'podio' => $podio, 'pending' => $pending === null ? null : round($pending, 1)];
        Db::run(
            'INSERT INTO sms_plans (day, goal, expected, expected_sent, capacity, pace, credits_budget, credits_spent, short_reason, detail, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE goal = VALUES(goal), expected = VALUES(expected), expected_sent = VALUES(expected_sent), capacity = VALUES(capacity), pace = VALUES(pace),
               credits_budget = VALUES(credits_budget), credits_spent = VALUES(credits_spent), short_reason = VALUES(short_reason), detail = VALUES(detail), updated_at = UTC_TIMESTAMP()',
            [$today, $goal, round($expected, 2), round($expectedSent, 2), $plan['capacity'], $pace, $budget, self::creditsSpentToday(), $short, json_encode($detail)]
        );
        $line = self::line($today);
        if (Db::setting('sms_plan_said') !== $today) {
            Db::setSetting('sms_plan_said', $today);
            Sms::alert("Today's plan: $line" . self::overnightLine(), null);
        } elseif ($short !== null && (int)$now->format('G') >= 9) {
            $tf = Tracerfy::configured() ? Tracerfy::candidates() : 0;
            Sms::alert("Behind on today's goal: $short." . ($tf > 0 ? " Tracerfy could trace $tf DealMachine misses: approve on https://leads.4-return.com/tracerfy" : ''), 'plan_short');
        }
        if ($did) {
            Sms::workerWatchdog();
        }
        return $line . ($did ? ' · ' . implode(' · ', $did) : '');
    }

    /** Puts leads in a campaign and queues their numbers at once (no approval). */
    private static function queueLeads(array $ids, string $name): int
    {
        if (!$ids) {
            return 0;
        }
        $cid = Campaigns::createDraft($name, 'SMS planner', Sms::autoUser());
        Db::run('UPDATE campaigns SET auto = 1, workspace_id = ? WHERE id = ?', [Workspace::DETROIT, $cid]);
        Campaigns::add($cid, $ids, Sms::autoUser());
        $r = Sms::startCampaign($cid, Sms::autoUser(), 'https://leads.4-return.com');
        if ($r['numbers'] === 0) {
            Campaigns::deleteDraft($cid);
        }
        Auth::audit('sms_plan_queue', "campaign $cid: {$r['queued']} queued (already traced)", null);
        return $r['queued'];
    }

    /** Skip traces today's batch within the credits budget, then queues it. */
    private static function traceDraft(int $cid, float $deadline, int $budget): string
    {
        $traced = 0;
        while (microtime(true) < $deadline - 20) {
            $ids = Campaigns::untraced($cid, 100);
            if (!$ids) {
                break;
            }
            $left = min($budget - self::creditsSpentToday(), SkipTrace::monthlyCap(null) - SkipTrace::creditsUsedThisMonth());
            if ($left < 2) {
                foreach (Campaigns::untraced($cid) as $pid) {
                    Campaigns::remove($cid, $pid); // over today's budget: back to the pool
                }
                break;
            }
            $ids = array_slice($ids, 0, max(1, intdiv($left, 2)));
            $r = SkipTrace::trace($ids, null, null, 'auto');
            $traced += (int)$r['submitted'];
            if ((int)$r['submitted'] === 0) {
                foreach ($ids as $pid) {
                    Campaigns::remove($cid, $pid); // DealMachine took none (no address, looked up before...)
                }
            }
        }
        if (Campaigns::untraced($cid, 1)) {
            return "tracing batch $cid: $traced traced, more next run";
        }
        Campaigns::removeUntextable($cid);
        $r = Sms::startCampaign($cid, Sms::autoUser(), 'https://leads.4-return.com');
        if ($r['numbers'] === 0) {
            Campaigns::deleteDraft($cid);
            return "batch $cid: no textable numbers after tracing";
        }
        Auth::audit('sms_auto_start', "campaign $cid: {$r['queued']} queued", null);
        return "batch $cid traced and queued: {$r['queued']} numbers";
    }

    /** One line for Slack and the page. */
    public static function line(string $day): string
    {
        $p = Db::one('SELECT * FROM sms_plans WHERE day = ?', [$day]);
        if (!$p) {
            return 'no plan yet';
        }
        $d = json_decode((string)$p['detail'], true) ?: [];
        $alloc = $d['alloc'] ?? [];
        $fu = 0;
        $first = 0;
        foreach ($alloc as $k => $a) {
            if (str_starts_with($k, 'due_fu')) {
                $fu += (int)$a['n'];
            } else {
                $first += (int)$a['n'];
            }
        }
        $sentTotal = array_sum($d['sent'] ?? []);
        return 'goal ' . (int)$p['goal'] . ' leads · expected ' . number_format((float)$p['expected'], 1)
            . ' · ' . number_format($sentTotal) . ' sent, ' . number_format($fu + $first) . ' more planned (' . number_format($fu) . ' follow-ups, ' . number_format($first) . ' first texts'
            . ((int)($alloc['trace']['n'] ?? 0) > 0 ? ', ' . number_format((int)$alloc['trace']['n']) . ' from new traces' : '') . ')'
            . (isset($d['need']) ? ' · pacing to ' . $d['target'] . ' leads in Podio'
                . (isset($d['pending']) ? ' (' . (int)$d['podio'] . ' in, ~' . $d['pending'] . ' more expected from texts sent)' : '')
                . ((float)$d['need'] <= 0 ? ' · reached: no more texts today' : '') : '')
            . ' · pace ' . $p['pace'] . ' · credits ' . number_format((int)$p['credits_spent']) . ' of ' . number_format((int)$p['credits_budget'])
            . ($p['short_reason'] ? ' · ' . $p['short_reason'] : '');
    }

    /** Hour (Detroit) of the end-of-day report: the end of the manual reply window, so late replies and pushes count. */
    public const EOD_HOUR = 21;

    /** The day's end-of-day report text (also used by tests and the admin preview). */
    public static function eodText(string $today): string
    {
        $s = Sms::stats();
        $t = Sms::todayUtc();
        $goal = (int)Sms::setting('sms_target_leads');
        $fu = $s['sent_today'] - $s['first_today'];
        $lines = ['*End of day · Home Detroit · ' . Sms::now()->format('D M j') . '*',
            ($s['podio_today'] >= $goal ? ':white_check_mark: ' : ':x: ') . '*' . $s['podio_today'] . ' Podio leads* (goal ' . $goal . ')',
            'Texts: ' . number_format($s['sent_today']) . ' sent (' . number_format($s['first_today']) . ' first texts, ' . number_format($fu) . ' follow-ups) · '
                . number_format($s['delivered_today']) . ' delivered · ' . number_format($s['failed_today']) . ' failed',
            'Replies: ' . $s['replies_today'] . ' sellers · ' . $s['optouts_today'] . ' STOP'];
        $by = Db::all(
            "SELECT COALESCE(c.name, 'Older SMS app campaigns') AS name, COUNT(DISTINCT m.phone) AS replies,
                    COUNT(DISTINCT pp.phone) AS podio
             FROM sms_messages m LEFT JOIN sms_threads th ON th.phone = m.phone LEFT JOIN campaigns c ON c.id = th.campaign_id
             LEFT JOIN podio_pushes pp ON pp.phone = m.phone AND pp.created_at >= ?
             WHERE m.direction = 'inbound' AND m.created_at >= ? GROUP BY name ORDER BY podio DESC, replies DESC LIMIT 6", [$t, $t]);
        if ($by) {
            $lines[] = 'By list: ' . implode(' · ', array_map(static fn($r) => $r['name'] . ' ' . (int)$r['replies'] . ' replies / ' . (int)$r['podio'] . ' Podio', $by));
        }
        $lines[] = 'DealMachine credits today: ' . number_format(self::creditsSpentToday())
            . (SkipTrace::dmRemaining() !== null ? ' (' . number_format((int)SkipTrace::dmRemaining()) . ' left this cycle)' : '');
        $y = array_map(static fn($v) => number_format(100 * (float)$v, 1), self::storedYields());
        $lines[] = 'Leads per 100 texts (30 days): first ' . $y['new'] . ' · follow-ups ' . $y['fu1'] . ' / ' . $y['fu2'] . ' / ' . $y['fu3'];
        $lines[] = '_Replies after 9 pm show up in tomorrow\'s 7 am plan._';
        return implode("\n", $lines);
    }

    /** 9 p.m. Detroit on sending days: the end-of-day report in Slack (4Return Core Alerts), once. */
    private static function evening(string $today): string
    {
        if ((int)Sms::now()->format('G') < self::EOD_HOUR) {
            return 'day done (report at 9 pm)';
        }
        if (Db::setting('sms_evening_said') === $today) {
            return 'day done';
        }
        Db::setSetting('sms_evening_said', $today);
        Db::setSetting('sms_eod_at', gmdate('Y-m-d H:i:s'));
        Sms::alert(self::eodText($today), null, ':bar_chart: ');
        return 'end-of-day report sent';
    }

    /** For the 7 a.m. plan: replies and Podio pushes since last night's report. */
    public static function overnightLine(): string
    {
        $since = (string)Db::setting('sms_eod_at', '');
        if ($since === '') {
            return '';
        }
        $r = (int)Db::val("SELECT COUNT(DISTINCT phone) FROM sms_messages WHERE direction = 'inbound' AND created_at >= ?", [$since]);
        $p = (int)Db::val('SELECT COUNT(*) FROM podio_pushes WHERE created_at >= ?', [$since]);
        return " · since last night's report: $r replies, $p to Podio";
    }
}
