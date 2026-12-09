<?php
declare(strict_types=1);

namespace Leads;

/**
 * A one-off 7:30 a.m. system check, posted to Slack (4Return Core Alerts) by Leads itself on the day set in
 * health_check_day: it runs on the server, ticked by GitHub, so nothing depends on a PC. /admin/health.json shows it
 * any time. If jobs stop, the GitHub watchdog fails and GitHub emails the owner.
 */
final class Health
{
    public const HOUR = 7;
    public const MINUTE = 30;

    /**
     * Cron step: posts the check once, at 7:30 Detroit on the day in setting health_check_day (set by a migration or
     * by hand when a one-off check is wanted), then clears it. No daily post.
     */
    public static function morningTick(): string
    {
        $now = Sms::now();
        $today = $now->format('Y-m-d');
        $day = (string)Db::setting('health_check_day', '');
        if ($day === '' || $day > $today) {
            return 'no check scheduled';
        }
        if ($day === $today && (int)$now->format('G') * 60 + (int)$now->format('i') < self::HOUR * 60 + self::MINUTE) {
            return 'check at 7:30';
        }
        Db::setSetting('health_check_day', '');
        [$ok, $text] = self::report();
        Sms::alert($text, null, $ok ? ':white_check_mark: ' : ':warning: ');
        return $ok ? 'all OK' : 'problems reported';
    }

    /** @return array{0:bool,1:string} all OK, and the Slack text */
    public static function report(): array
    {
        $now = Sms::now();
        $today = $now->format('Y-m-d');
        $sendingDay = in_array((int)$now->format('N'), Sms::days(), true);
        $rows = [];
        $add = static function (bool $ok, string $what, string $detail) use (&$rows): void {
            $rows[] = [$ok, $what, $detail];
        };

        // GitHub's tick loop
        $tick = (int)Db::setting('cron_tick_at', '0');
        $age = $tick ? time() - $tick : null;
        $add($age !== null && $age < 1200, 'Jobs (GitHub loop)', $age === null ? 'never ticked' : 'last tick ' . max(0, intdiv($age, 60)) . ' min ago');

        // automatic texting
        $auto = Sms::setting('sms_enabled') === '1' && Sms::setting('sms_auto') === '1';
        $add($auto, 'Auto mode', $auto ? 'on' : 'PAUSED (top bar ▶ to start)');

        // today's plan (made from 7 a.m. on sending days)
        if ($sendingDay) {
            $plan = Db::one('SELECT 1 FROM sms_plans WHERE day = ?', [$today]);
            $add((bool)$plan || !$auto, "Today's plan", $plan ? SmsPlanner::line($today) : ($auto ? 'no plan yet' : 'none (paused)'));
        } else {
            $add(true, "Today's plan", 'no texting today (' . $now->format('l') . ')');
        }

        // last sending day's 9 p.m. report
        $d = $now->modify('-1 day');
        for ($i = 0; $i < 7 && !in_array((int)$d->format('N'), Sms::days(), true); $i++) {
            $d = $d->modify('-1 day');
        }
        $last = $d->format('Y-m-d');
        $said = Db::setting('sms_evening_said');
        $hadPlan = (bool)Db::one('SELECT 1 FROM sms_plans WHERE day = ?', [$last]);
        $add($said === $last || !$hadPlan, 'End-of-day report', $said === $last ? 'sent for ' . $d->format('D M j') : ($hadPlan ? 'NOT sent for ' . $d->format('D M j') : 'no texting on ' . $d->format('D M j')));

        // Telnyx events (replies, delivery receipts) still arriving
        $hooks = (int)Db::val('SELECT COUNT(*) FROM sms_webhooks WHERE created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY');
        $sentDay = (int)Db::val("SELECT COUNT(*) FROM sms_messages WHERE direction = 'outbound' AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY");
        $add($hooks > 0 || $sentDay === 0, 'Telnyx webhooks', number_format($hooks) . ' in 24 h');

        // DealMachine key and credits, live
        if (SkipTrace::configured()) {
            try {
                $u = SkipTrace::syncUsage();
                $add(true, 'DealMachine', number_format((int)($u['credits']['remaining'] ?? 0)) . ' credits left, cycle ends ' . substr((string)($u['billing_cycle']['end'] ?? ''), 0, 10));
            } catch (\Throwable $e) {
                $add(false, 'DealMachine', 'key or API problem: ' . mb_substr($e->getMessage(), 0, 120));
            }
        }

        // Podio sign-in (the New Podio Seller button)
        if (Podio::configured()) {
            try {
                Podio::call('GET', '/user/status');
                $add(true, 'Podio', 'signed in');
            } catch (\Throwable $e) {
                $add(false, 'Podio', 'sign-in problem: ' . mb_substr($e->getMessage(), 0, 120));
            }
        }

        // Ron AI bot (reply cards + In Podio threads)
        if (Slack::token() !== '') {
            $a = Slack::api('auth.test', []);
            $add(!empty($a['ok']), 'Slack Ron AI', !empty($a['ok']) ? 'token OK' . (Slack::canThread() ? ', threads on' : ', no channel set') : 'token problem: ' . ($a['error'] ?? '?'));
        } else {
            $add(false, 'Slack Ron AI', 'no bot token: reply cards fall back to the alerts webhook');
        }

        // SMS send failures in a row (circuit breaker) still active
        $paused = (int)(Db::setting('sms_fail_pause_until') ?: 0);
        if ($paused > time()) {
            $add(false, 'Telnyx sending', 'paused after failures until ' . Sms::now()->setTimestamp($paused)->format('g:i a'));
        }

        $ok = !in_array(false, array_column($rows, 0), true);
        $lines = ['*Leads system check · ' . $now->format('D M j, g:i a') . '* · v' . LEADS_VERSION . ($ok ? ' · all OK' : ' · *needs attention*')];
        foreach ($rows as [$good, $what, $detail]) {
            $lines[] = ($good ? '• ' : ':x: ') . "*$what:* $detail";
        }
        $lines[] = '_Backups: Plesk, daily 3:30 a.m. to Google Drive. If jobs stop, the GitHub watchdog emails you._';
        return [$ok, implode("\n", $lines)];
    }
}
