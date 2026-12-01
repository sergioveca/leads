<?php
declare(strict_types=1);

namespace Leads;

/** Saved lists: named Leads-page filter combinations with live counts. */
final class Lists
{
    /** Normalized query string for a filter set (only non-default values), used for saving and links. */
    public static function query(array $f): string
    {
        $q = [];
        foreach (['all', 'any', 'none'] as $k) {
            if ($f[$k]) {
                $q[$k] = $f[$k];
            }
        }
        $defaults = LeadQuery::filters(['view' => $f['view']]);
        $defaults['texted'] = LeadQuery::defaultTexted($f['view'], $f['status']);
        foreach (['q', 'min', 'stack', 'ptype', 'county', 'muni', 'traced', 'texted', 'zip', 'status', 'view', 'client', 'sort'] as $k) {
            if ($f[$k] !== $defaults[$k] && $f[$k] !== '' && $f[$k] !== 0) {
                $q[$k] = $f[$k];
            }
        }
        if ($f['min'] !== $defaults['min']) {
            $q['min'] = $f['min'];
        }
        return http_build_query($q);
    }

    public static function filters(array $list): array
    {
        parse_str((string)$list['query'], $in);
        $in['ws'] = (int)($list['workspace_id'] ?? Workspace::DETROIT);
        return LeadQuery::filters($in);
    }

    /** The current workspace's lists. */
    public static function all(?int $ws = null): array
    {
        return Db::all('SELECT l.*, u.email AS created_by_email FROM saved_lists l LEFT JOIN users u ON u.id = l.created_by
                        WHERE l.workspace_id = ? ORDER BY l.sort_order, l.id', [$ws ?? Workspace::current()]);
    }

    /**
     * Recounts lists (admin view: delivered leads are excluded by the default pool view anyway).
     * Run hourly by the scheduler and on demand; the Lists page shows these cached numbers.
     * Returns the number of lists counted.
     */
    public static function recount(?int $id = null): int
    {
        $lists = $id ? Db::all('SELECT * FROM saved_lists WHERE id = ?', [$id]) : Db::all('SELECT * FROM saved_lists');
        foreach ($lists as $l) {
            [$count, $new] = self::count($l);
            Db::run('UPDATE saved_lists SET last_count = ?, last_new = ?, last_counted_at = UTC_TIMESTAMP() WHERE id = ?', [$count, $new, $l['id']]);
        }
        if ($id === null) {
            self::countMotivators();
            Suggestions::countAll();
        }
        return count($lists);
    }

    /** Working-pool leads (open, any score) per motivator, for the counts shown in the Leads page picker. */
    public static function countMotivators(): array
    {
        $mine = [];
        foreach (Workspace::all() as $wsId => $w) {
            [$where, $params] = LeadQuery::where(LeadQuery::filters(['min' => 0, 'ws' => $wsId]));
            $counts = [];
            foreach (array_keys(Motivators::forState($w['state'])) as $k) {
                [$sql, $args] = Motivators::sql($k);
                $counts[$k] = (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $where AND ($sql)", [...$params, ...$args]);
            }
            Db::setSetting(self::countsKey('motivator_counts', $wsId), (string)json_encode(['at' => gmdate('Y-m-d H:i:s'), 'counts' => $counts]));
            if ($wsId === Workspace::current()) {
                $mine = $counts;
            }
        }
        return $mine; // the current workspace's counts
    }

    /** Settings key for a per-workspace cached value (workspace 1 keeps the original key). */
    public static function countsKey(string $base, int $ws): string
    {
        return $ws === Workspace::DETROIT ? $base : $base . '_ws' . $ws;
    }

    /** @return array{at:?string, counts:array<string,int>} last computed motivator counts */
    public static function motivatorCounts(): array
    {
        $d = json_decode((string)Db::setting(self::countsKey('motivator_counts', Workspace::current()), ''), true);
        return ['at' => $d['at'] ?? null, 'counts' => $d['counts'] ?? []];
    }

    /** @return array{0:int,1:int} total leads, leads first seen since the last export */
    public static function count(array $list, ?array $user = null): array
    {
        [$where, $params] = LeadQuery::where(self::filters($list), $user);
        $since = $list['last_exported_at'] ?? $list['created_at'];
        $row = Db::one("SELECT COUNT(*) n, SUM(p.first_seen_at > ?) nw FROM properties p WHERE $where", [$since, ...$params]);
        return [(int)$row['n'], (int)$row['nw']];
    }

    /** Plain-English summary of a filter set, e.g. "Must: Absentee owner · Any of: Tax, Blight". */
    public static function describe(array $f): string
    {
        $parts = [];
        $names = static fn(array $keys): string => implode(', ', array_map([Motivators::class, 'label'], $keys));
        if ($f['all']) {
            $parts[] = 'Must have: ' . $names($f['all']);
        }
        if ($f['any']) {
            $parts[] = 'Any of: ' . $names($f['any']);
        }
        if ($f['none']) {
            $parts[] = 'Exclude: ' . $names($f['none']);
        }
        if ($f['stack'] > 0) {
            $parts[] = $f['stack'] . '+ signals stacked';
        }
        if ($f['ptype'] !== '') {
            $parts[] = $f['ptype'] === 'house' ? 'Houses only' : 'Vacant land only';
        }
        if ($f['county'] !== '') {
            $parts[] = ucfirst(strtolower($f['county'])) . ' County';
        }
        if ($f['muni'] !== '') {
            $parts[] = $f['muni'];
        }
        if ($f['zip'] !== '') {
            $parts[] = 'ZIP ' . $f['zip'];
        }
        if ($f['min'] > 0) {
            $parts[] = 'Score ' . $f['min'] . '+';
        }
        if ($f['traced'] === 'ready') {
            $parts[] = 'Traced, not texted yet';
        }
        if ($f['texted'] !== '' && $f['texted'] !== 'all') {
            $parts[] = match ($f['texted']) {
                'never' => 'Not in a campaign yet',
                'any' => 'Texted',
                default => 'Texted in campaign ' . (string)(Db::val('SELECT name FROM campaigns WHERE id = ?', [(int)$f['texted']]) ?? '#' . $f['texted']),
            };
        }
        return $parts ? implode(' · ', $parts) : 'All leads';
    }
}
