<?php
declare(strict_types=1);

namespace Leads;

/**
 * Workspaces: one per client market (1 = Home Detroit, Michigan; 2 = Kortwin Properties, Texas).
 * Leads, saved lists and campaigns each belong to one workspace. The signed-in user picks the current one in the
 * header (session); scheduled jobs and anything without a session use workspace 1.
 */
final class Workspace
{
    public const DETROIT = 1;
    public const KORTWIN = 2;

    /** Texas county => DealMachine FIPS (properties.county holds the key). */
    public const TX_FIPS = [
        'BEXAR' => '48029', 'HARRIS' => '48201', 'TARRANT' => '48439', 'CAMERON' => '48061',
        'HIDALGO' => '48215', 'DALLAS' => '48113', 'DENTON' => '48121', 'MCLENNAN' => '48309',
    ];

    /** @return array<int, array{id:int,name:string,state:string,client_id:?int,counties:string[]}> */
    public static function all(): array
    {
        static $all = null;
        if ($all !== null) {
            return $all;
        }
        $all = [];
        try {
            $rows = Db::all('SELECT * FROM workspaces ORDER BY id');
        } catch (\Throwable) {
            $rows = []; // before migration 010
        }
        foreach ($rows as $r) {
            $all[(int)$r['id']] = [
                'id' => (int)$r['id'], 'name' => (string)$r['name'], 'state' => (string)$r['state'],
                'client_id' => $r['client_id'] !== null ? (int)$r['client_id'] : null,
                'counties' => array_values(array_filter(explode(',', (string)$r['counties']))),
            ];
        }
        if (!$all) {
            $all[self::DETROIT] = ['id' => 1, 'name' => 'Home Detroit (MI)', 'state' => 'MI', 'client_id' => null, 'counties' => ['WAYNE', 'MACOMB']];
        }
        return $all;
    }

    public static function get(int $id): array
    {
        return self::all()[$id] ?? self::all()[self::DETROIT] ?? reset(self::all());
    }

    public static function current(): int
    {
        $id = (int)($_SESSION['ws'] ?? self::DETROIT);
        return isset(self::all()[$id]) ? $id : self::DETROIT;
    }

    public static function set(int $id): bool
    {
        if (!isset(self::all()[$id])) {
            return false;
        }
        $_SESSION['ws'] = $id;
        return true;
    }

    /** The workspace a county's leads belong to (Texas counties: Kortwin). */
    public static function forCounty(string $county): int
    {
        foreach (self::all() as $w) {
            if (in_array(strtoupper($county), $w['counties'], true)) {
                return $w['id'];
            }
        }
        return isset(self::TX_FIPS[strtoupper($county)]) ? self::KORTWIN : self::DETROIT;
    }

    public static function state(?int $id = null): string
    {
        return self::get($id ?? self::current())['state'];
    }

    // ------------------------------------------------------------------ per-workspace environment

    /** Settings key of a workspace: Home Detroit keeps the plain keys it always had; others get "ws<id>.<key>". */
    public static function key(int $id, string $key): string
    {
        return $id === self::DETROIT ? $key : "ws$id.$key";
    }

    public static function setting(int $id, string $key, string $default = ''): string
    {
        return (string)(Db::setting(self::key($id, $key)) ?? $default);
    }

    public static function setSetting(int $id, string $key, string $value): void
    {
        Db::setSetting(self::key($id, $key), $value);
    }

    /** Texting runs in Leads for this workspace (Home Detroit; others once their number and settings exist: sms_ready). */
    public static function texts(?int $id = null): bool
    {
        $id ??= self::current();
        return $id === self::DETROIT || self::setting($id, 'sms_ready') === '1';
    }

    /** Auto mode (automatic texting + planner) of a workspace. */
    public static function autoOn(?int $id = null): bool
    {
        $id ??= self::current();
        return self::texts($id) && self::setting($id, 'sms_enabled') === '1' && self::setting($id, 'sms_auto') === '1';
    }

    /** Unread seller replies of a workspace. */
    public static function unread(?int $id = null): int
    {
        return (int)Db::val('SELECT COUNT(*) FROM sms_threads WHERE unread = 1 AND workspace_id = ?', [$id ?? self::current()]);
    }

    /** Public-record sources of a workspace, for the footer. */
    public static function sources(?int $id = null): string
    {
        $w = self::get($id ?? self::current());
        return match ($w['state']) {
            'MI' => 'Wayne and Macomb County Treasurers, City of Detroit',
            'TX' => 'Texas county tax offices',
            default => $w['counties'] ? implode(', ', array_map(static fn($c) => ucwords(strtolower($c)), $w['counties'])) . ' county records' : 'county public records',
        };
    }
}
