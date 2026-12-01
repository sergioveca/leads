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
}
