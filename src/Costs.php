<?php
declare(strict_types=1);

namespace Leads;

/**
 * What running Leads costs, per client and in total, against what it earns (docs/reports.md).
 *
 * - Texts: what Telnyx charged for each text in and out (sms_messages.cost, from its webhooks). Texts Telnyx has not
 *   priced yet are estimated at the average priced text of the period (shown as an estimate).
 * - Skip tracing: DealMachine credits used (skiptrace_runs) x the price per credit typed on the Reports tab.
 * - Fixed costs: the list on the Reports tab (monthly, weekly or one-off; per client or shared), counted for the days
 *   of the period that they cover. A monthly cost counts amount x 12 / 365 per day.
 * - Revenue: Home Detroit, $ per lead pushed to Podio from Leads; Kortwin, $ per campaign sent.
 */
final class Costs
{
    public const TZ = 'America/Detroit';

    public const DEFAULTS = [
        'cost_dm_credit' => '0',          // USD per DealMachine credit (plan price / credits in the plan)
        'cost_tf_credit' => '0.02',       // USD per Tracerfy credit (pay as you go; a hit is 1 credit normal, 2 advanced)
        'rate_hd_lead' => '12',           // Home Detroit: USD per Podio lead
        'rate_kortwin_campaign' => '200', // Kortwin: USD per campaign (~800 records)
    ];

    public const CLIENTS = [1 => 'Home Detroit', 2 => 'Kortwin'];

    public static function setting(string $k): string
    {
        return (string)Db::setting($k, self::DEFAULTS[$k] ?? '');
    }

    /**
     * Named periods (Detroit dates): [from, to] inclusive.
     *
     * @return array<string, array{0:string,1:string,2:string}> key => [from, to, label]
     */
    public static function periods(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
        $mon = $now->modify('monday this week');
        $first = $now->modify('first day of this month');
        return [
            'this_week' => [$mon->format('Y-m-d'), $now->format('Y-m-d'), 'This week'],
            'last_week' => [$mon->modify('-7 days')->format('Y-m-d'), $mon->modify('-1 day')->format('Y-m-d'), 'Last week'],
            'this_month' => [$first->format('Y-m-d'), $now->format('Y-m-d'), 'This month'],
            'last_month' => [$first->modify('-1 month')->format('Y-m-d'), $first->modify('-1 day')->format('Y-m-d'), 'Last month'],
            'all' => ['2026-11-01', $now->format('Y-m-d'), 'Since Nov 2026'],
        ];
    }

    /** UTC bounds of Detroit dates [from 00:00, day after to 00:00). */
    public static function utcRange(string $from, string $to): array
    {
        $tz = new \DateTimeZone(self::TZ);
        $utc = new \DateTimeZone('UTC');
        return [
            (new \DateTimeImmutable($from . ' 00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s'),
            (new \DateTimeImmutable($to . ' 00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    /** Days of [from, to] that a fixed cost covers, and what it costs for them. */
    public static function fixedFor(array $c, string $from, string $to): float
    {
        $start = max($from, (string)$c['starts_on']);
        $end = min($to, (string)($c['ends_on'] ?: $to));
        if ($start > $end) {
            return 0.0;
        }
        $amount = (float)$c['amount'];
        if ($c['period'] === 'once') {
            return $amount; // starts_on is inside the period
        }
        $days = (int)(new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days + 1;
        return $c['period'] === 'week' ? $amount * $days / 7 : $amount * 12 / 365 * $days;
    }

    /**
     * The period's numbers per client (1, 2), shared costs (0) and total.
     *
     * @return array{clients: array<int,array>, shared: array, total: array, priced: int, unpriced: int, avg_text: ?float}
     */
    public static function summary(string $from, string $to): array
    {
        [$a, $b] = self::utcRange($from, $to);
        $blank = static fn(string $name) => ['name' => $name, 'revenue' => 0.0, 'leads' => 0, 'campaigns' => 0, 'texts_out' => 0, 'texts_in' => 0,
            'sms' => 0.0, 'sms_estimated' => 0.0, 'credits' => 0, 'dm' => 0.0, 'tf' => 0.0, 'fixed' => 0.0, 'fixed_items' => []];
        $clients = [];
        foreach (self::CLIENTS as $ws => $name) {
            $clients[$ws] = $blank($name);
        }
        $shared = $blank('Shared');

        // texts: Telnyx's price per text; the rest at the period's average priced text
        $rows = Db::all("SELECT COALESCE(t.workspace_id, 1) AS ws, m.direction, COUNT(*) AS n, COALESCE(SUM(m.cost), 0) AS cost, SUM(m.cost IS NOT NULL) AS priced
                         FROM sms_messages m LEFT JOIN sms_threads t ON t.phone = m.phone
                         WHERE m.created_at >= ? AND m.created_at < ? AND m.status <> 'error' GROUP BY ws, m.direction", [$a, $b]);
        $pricedN = array_sum(array_map(static fn($r) => (int)$r['priced'], $rows));
        $pricedCost = array_sum(array_map(static fn($r) => (float)$r['cost'], $rows));
        $avg = $pricedN > 0 ? $pricedCost / $pricedN : null;
        $unpriced = 0;
        foreach ($rows as $r) {
            $ws = isset($clients[(int)$r['ws']]) ? (int)$r['ws'] : 1;
            $clients[$ws][$r['direction'] === 'inbound' ? 'texts_in' : 'texts_out'] += (int)$r['n'];
            $clients[$ws]['sms'] += (float)$r['cost'];
            $miss = (int)$r['n'] - (int)$r['priced'];
            $unpriced += $miss;
            if ($avg !== null) {
                $clients[$ws]['sms_estimated'] += $miss * $avg;
            }
        }

        // skip tracing
        $price = (float)self::setting('cost_dm_credit');
        foreach (Db::all('SELECT COALESCE(workspace_id, 1) AS ws, SUM(credits_used) AS c FROM skiptrace_runs WHERE created_at >= ? AND created_at < ? GROUP BY ws', [$a, $b]) as $r) {
            $ws = isset($clients[(int)$r['ws']]) ? (int)$r['ws'] : 1;
            $clients[$ws]['credits'] += (int)$r['c'];
            $clients[$ws]['dm'] += (int)$r['c'] * $price;
        }
        // Tracerfy (second skip tracer): the cost of each finished job
        foreach (Db::all('SELECT workspace_id AS ws, SUM(cost) AS c FROM tracerfy_jobs WHERE status = \'done\' AND done_at >= ? AND done_at < ? GROUP BY ws', [$a, $b]) as $r) {
            $ws = isset($clients[(int)$r['ws']]) ? (int)$r['ws'] : 1;
            $clients[$ws]['tf'] += (float)$r['c'];
        }

        // fixed costs
        foreach (Db::all('SELECT * FROM costs WHERE starts_on <= ? AND (ends_on IS NULL OR ends_on >= ?) ORDER BY name', [$to, $from]) as $c) {
            if ($c['period'] === 'once' && ($c['starts_on'] < $from || $c['starts_on'] > $to)) {
                continue;
            }
            $v = self::fixedFor($c, $from, $to);
            $ws = $c['workspace_id'] !== null && isset($clients[(int)$c['workspace_id']]) ? (int)$c['workspace_id'] : 0;
            if ($ws === 0) {
                $shared['fixed'] += $v;
                $shared['fixed_items'][] = ['name' => $c['name'], 'amount' => $v];
            } else {
                $clients[$ws]['fixed'] += $v;
                $clients[$ws]['fixed_items'][] = ['name' => $c['name'], 'amount' => $v];
            }
        }

        // revenue
        $clients[1]['leads'] = (int)Db::val('SELECT COUNT(*) FROM podio_pushes WHERE created_at >= ? AND created_at < ?', [$a, $b]);
        $clients[1]['revenue'] = $clients[1]['leads'] * (float)self::setting('rate_hd_lead');
        $clients[2]['campaigns'] = (int)Db::val("SELECT COUNT(*) FROM campaigns WHERE workspace_id = 2 AND status = 'sent' AND sent_at >= ? AND sent_at < ?", [$a, $b]);
        $clients[2]['revenue'] = $clients[2]['campaigns'] * (float)self::setting('rate_kortwin_campaign');

        $sum = static function (array $c): array {
            $c['cost'] = $c['sms'] + $c['sms_estimated'] + $c['dm'] + $c['tf'] + $c['fixed'];
            $c['profit'] = $c['revenue'] - $c['cost'];
            $c['per_lead'] = $c['leads'] > 0 ? $c['cost'] / $c['leads'] : null;
            return $c;
        };
        foreach ($clients as $ws => $c) {
            $clients[$ws] = $sum($c);
        }
        $shared = $sum($shared);
        $total = $blank('Total');
        foreach (array_merge(array_values($clients), [$shared]) as $c) {
            foreach (['revenue', 'leads', 'campaigns', 'texts_out', 'texts_in', 'sms', 'sms_estimated', 'credits', 'dm', 'tf', 'fixed'] as $k) {
                $total[$k] += $c[$k];
            }
        }
        return ['clients' => $clients, 'shared' => $shared, 'total' => $sum($total), 'priced' => $pricedN, 'unpriced' => $unpriced, 'avg_text' => $avg];
    }

    /** Fixed costs, newest first. */
    public static function all(): array
    {
        return Db::all('SELECT * FROM costs ORDER BY ends_on IS NOT NULL, name');
    }

    public static function add(array $in): ?string
    {
        $name = trim((string)($in['name'] ?? ''));
        $amount = (float)str_replace([',', '$'], '', (string)($in['amount'] ?? ''));
        $period = in_array($in['period'] ?? '', ['month', 'week', 'once'], true) ? (string)$in['period'] : 'month';
        $ws = isset(self::CLIENTS[(int)($in['workspace_id'] ?? 0)]) ? (int)$in['workspace_id'] : null;
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['starts_on'] ?? '')) ? (string)$in['starts_on'] : null;
        $end = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['ends_on'] ?? '')) ? (string)$in['ends_on'] : null;
        if ($name === '' || $amount <= 0 || $start === null) {
            return 'A cost needs a name, an amount over 0 and a start date.';
        }
        Db::run('INSERT INTO costs (name, amount, period, workspace_id, starts_on, ends_on, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [mb_substr($name, 0, 120), round($amount, 2), $period, $ws, $start, $end, mb_substr(trim((string)($in['note'] ?? '')), 0, 255) ?: null]);
        return null;
    }

    /** Ends a cost (it stops counting after that day) or deletes it. */
    public static function end(int $id, ?string $on): void
    {
        if ($on === null) {
            Db::run('DELETE FROM costs WHERE id = ?', [$id]);
        } else {
            Db::run('UPDATE costs SET ends_on = ? WHERE id = ?', [$on, $id]);
        }
    }

    public static function savePrices(array $in): void
    {
        foreach (array_keys(self::DEFAULTS) as $k) {
            if (isset($in[$k]) && is_numeric(str_replace(['$', ','], '', (string)$in[$k]))) {
                Db::setSetting($k, (string)max(0, (float)str_replace(['$', ','], '', (string)$in[$k])));
            }
        }
    }

    /**
     * Cron: fills sms_messages.cost from Telnyx webhooks stored before Leads read the cost (or that arrived before
     * the text was saved). Works through sms_webhooks in id order, remembering where it stopped.
     */
    public static function backfillTextCosts(int $limit = 3000): string
    {
        $from = (int)Db::setting('cost_backfill_id', '0');
        $rows = Db::all("SELECT id, body FROM sms_webhooks WHERE id > ? AND verified = 1 AND event_type IN ('message.finalized', 'message.sent', 'message.received') ORDER BY id LIMIT " . (int)$limit, [$from]);
        $n = 0;
        $last = $from;
        foreach ($rows as $r) {
            $last = (int)$r['id'];
            $d = json_decode((string)$r['body'], true);
            $p = $d['data']['payload'] ?? null;
            if (!is_array($p) || empty($p['id']) || ($cost = Sms::cost($p)) === null) {
                continue;
            }
            $n += Db::run('UPDATE sms_messages SET cost = ? WHERE telnyx_id = ? AND cost IS NULL', [$cost, (string)$p['id']])->rowCount();
        }
        Db::setSetting('cost_backfill_id', (string)$last);
        return "priced $n texts from " . count($rows) . ' webhooks';
    }
}
