<?php
declare(strict_types=1);

namespace Leads;

/**
 * DealMachine retry for its own misses, before anything goes to Tracerfy (docs/dealmachine.md, v1.23.0).
 *
 * The leads on /tracerfy (DealMachine traced them, no textable mobile) first get two cheap second tries on DealMachine:
 *  1. Property never found (dm_matched = 0): the county address is cleaned (unit split off, house-number ranges,
 *     leading zeros, punctuation, ZIP from the mailing address when the owner lives there) and sent again as structured
 *     fields with anchor "people" + require_phone: misses cost nothing, and only owners that come back WITH a phone
 *     are charged (1 people credit each, no property credit).
 *  2. Still no textable mobile: a person search by the county owner name in the owner's mailing ZIP. DealMachine
 *     charges 1 people credit per person returned (repeats in the billing cycle are free), so at most PER_NAME people
 *     are asked for, and a person is only kept when DealMachine's address for them is the owner's mailing address or
 *     the property itself (same house number and street), so we never text a namesake.
 * Credits are DealMachine plan credits (no cash), counted in skiptrace_runs (trigger dm_retry) and capped per day.
 * Every lead is retried once (properties.dm_retry_at); Tracerfy only offers leads the retry has finished.
 */
final class DmRetry
{
    /** People asked for per name search (each returned person costs 1 credit unless already seen this cycle). */
    public const PER_NAME = 5;
    /** Name searches per run: one call each, DealMachine allows 60 calls a minute for the whole account. */
    public const NAMES_PER_RUN = 20;

    public static function enabled(): bool
    {
        return Db::setting('dm_retry_on', '1') === '1' && SkipTrace::configured();
    }

    public static function dailyCap(): int
    {
        return max(0, (int)Db::setting('dm_retry_daily_credits', '300'));
    }

    public static function creditsToday(): int
    {
        return (int)Db::val("SELECT COALESCE(SUM(credits_used), 0) FROM skiptrace_runs WHERE trigger_type = 'dm_retry' AND created_at >= ?", [Sms::todayUtc()]);
    }

    /** Leads waiting for the retry: Tracerfy's candidates that were not retried yet. */
    public static function where(): array
    {
        [$w, $p] = Tracerfy::where(false);
        return ["$w AND p.dm_retry_at IS NULL", $p];
    }

    public static function waiting(): int
    {
        [$w, $p] = self::where();
        return (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $w", $p);
    }

    /** Totals for /tracerfy and the API: retried, found a textable mobile, credits (all time and today). */
    public static function stats(): array
    {
        $r = Db::one('SELECT COUNT(*) AS retried, COALESCE(SUM(dm_retry_found), 0) AS found FROM properties WHERE dm_retry_at IS NOT NULL') ?? [];
        return [
            'waiting' => self::waiting(), 'retried' => (int)($r['retried'] ?? 0), 'found_mobile' => (int)($r['found'] ?? 0),
            'credits' => (int)Db::val("SELECT COALESCE(SUM(credits_used), 0) FROM skiptrace_runs WHERE trigger_type = 'dm_retry'"),
            'credits_today' => self::creditsToday(), 'daily_cap' => self::dailyCap(), 'enabled' => self::enabled(),
        ];
    }

    // ------------------------------------------------------------------ address cleaning (internal, free)

    /**
     * County street → [street, unit] the way DealMachine and USPS spell it: "1234-36 W. SEVEN MILE RD APT 2" →
     * ["1234 W SEVEN MILE RD", "APT 2"]. Returns ['', null] for an address with no house number ("0 ...", vacant lots).
     */
    public static function cleanStreet(string $address): array
    {
        $s = strtoupper(trim($address));
        $s = str_replace(['.', ',', ';', '"', "'"], ' ', $s);
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
        $unit = null;
        if (preg_match('/\s+(?:(APT|UNIT|STE|SUITE|LOT|FL|BLDG|RM)\s*([A-Z0-9-]+)|#\s*([A-Z0-9-]+))$/', $s, $m)) {
            $unit = ($m[1] ?? '') !== '' ? ($m[1] === 'SUITE' ? 'STE' : $m[1]) . ' ' . $m[2] : 'UNIT ' . $m[3];
            $s = trim(substr($s, 0, -strlen($m[0])));
        }
        // house number: "01234" → "1234", ranges "1234-36" / "1234-1236" → first number, "1234A" kept
        if (!preg_match('/^(\d+)(?:\s*-\s*\d+)?([A-Z]?)\s+(.+)$/', $s, $m)) {
            return ['', null];
        }
        $num = ltrim($m[1], '0');
        if ($num === '') {
            return ['', null];
        }
        return [$num . $m[2] . ' ' . $m[3], $unit];
    }

    /** Structured address for DealMachine: street, unit, city, state, zip (ZIP from the mailing address when the owner lives there). */
    public static function cleanAddress(array $p): ?array
    {
        [$street, $unit] = self::cleanStreet((string)($p['address'] ?? ''));
        if ($street === '') {
            return null;
        }
        $zip = substr(preg_replace('/\D/', '', (string)($p['zip'] ?? '')) ?? '', 0, 5);
        if (strlen($zip) !== 5 && !empty($p['mail_zip'])) {
            [$mail] = self::cleanStreet((string)($p['mail_address'] ?? ''));
            if ($mail !== '' && self::sameStreet($mail, $street)) {
                $zip = substr(preg_replace('/\D/', '', (string)$p['mail_zip']) ?? '', 0, 5);
            }
        }
        $m = (string)($p['municipality'] ?? '');
        $city = $m !== '' && !str_ends_with($m, ' COUNTY') ? ucwords(strtolower($m)) : ((($p['county'] ?? 'WAYNE') === 'WAYNE') ? 'Detroit' : '');
        $out = ['street' => $street, 'city' => $city, 'state' => Workspace::state((int)($p['workspace_id'] ?? Workspace::DETROIT))];
        if ($unit !== null) {
            $out['unit'] = $unit;
        }
        if (strlen($zip) === 5) {
            $out['zip'] = $zip;
        }
        return $out;
    }

    /** Same house number and first street word (directions and suffixes spelled any way): "1234 W 7 MILE" ~ "1234 WEST 7 MILE RD". */
    public static function sameStreet(string $a, string $b): bool
    {
        $ka = self::streetKey($a);
        return $ka !== '' && $ka === self::streetKey($b);
    }

    private static function streetKey(string $s): string
    {
        $w = explode(' ', Tracerfy::norm((string)(self::cleanStreet($s)[0] ?: $s)));
        $num = $w[0] ?? '';
        if ($num === '' || !ctype_digit($num[0])) {
            return '';
        }
        foreach (array_slice($w, 1) as $x) {
            if (!in_array($x, ['N', 'S', 'E', 'W', 'NE', 'NW', 'SE', 'SW'], true)) {
                return $num . ' ' . $x;
            }
        }
        return $num;
    }

    // ------------------------------------------------------------------ the retry

    /** One run: up to $limit leads through both tries. Returns a plain summary for the job log. */
    public static function run(int $limit = 100, ?float $deadline = null): string
    {
        if (!self::enabled()) {
            return 'off';
        }
        // paused until a date (Detroit), e.g. the next credit cycle when this one is running out
        $from = (string)Db::setting('dm_retry_from', '');
        if ($from !== '' && Sms::now()->format('Y-m-d') < $from) {
            return "paused until $from";
        }
        $room = min(self::dailyCap() - self::creditsToday(), SkipTrace::creditsLeft());
        if ($room <= 0) {
            return 'daily credit cap reached (' . self::dailyCap() . ', ' . SkipTrace::creditsLeft() . ' left this cycle)';
        }
        [$w, $params] = self::where();
        $rows = Db::all("SELECT p.parcel_id, p.workspace_id, p.county, p.address, p.municipality, p.zip, p.owner1, p.mail_address, p.mail_city, p.mail_state, p.mail_zip, p.dm_matched
                         FROM properties p WHERE $w ORDER BY CASE WHEN " . Sms::FRESH_LIST_SQL . ' THEN 0 ELSE 1 END, p.score DESC, p.parcel_id LIMIT ' . max(1, min(250, $limit)), $params);
        if (!$rows) {
            return 'nothing waiting';
        }
        [$key, $client] = SkipTrace::keyFor(null);
        $dm = new DealMachine($key);
        $credits = 0;
        $byAddress = 0;
        $byName = 0;
        $done = [];

        // 1. property never found: cleaned address, people anchor, only owners with a phone are charged
        $items = [];
        foreach ($rows as $r) {
            if ((int)$r['dm_matched'] === 0 && ($a = self::cleanAddress($r)) !== null) {
                $items[] = ['pid' => (string)$r['parcel_id'], 'addr' => $a];
            }
        }
        if ($items) {
            $res = $dm->enrichByAddressPeople(array_column($items, 'addr'));
            $credits += (int)($res['credits']['used'] ?? 0);
            foreach ($res['data'] ?? [] as $i => $d) {
                if (!isset($items[$i]) || empty($d['matched']) || empty($d['contacts'])) {
                    continue;
                }
                $pid = $items[$i]['pid'];
                SkipTrace::storeRetry($pid, $d, $client);
                $byAddress++;
            }
        }

        // 2. still no textable mobile: person search by the county owner name in the mailing ZIP
        $names = 0;
        $stopped = '';
        foreach ($rows as $r) {
            $pid = (string)$r['parcel_id'];
            if (self::hasMobile($pid)) {
                $done[$pid] = true;
                continue;
            }
            if ($names >= self::NAMES_PER_RUN || $credits + self::PER_NAME > $room || ($deadline !== null && microtime(true) > $deadline)) {
                break; // the rest waits for the next run (not marked)
            }
            [$first, $last] = Tracerfy::splitName((string)$r['owner1']);
            $zip = substr(preg_replace('/\D/', '', (string)($r['mail_zip'] ?: $r['zip'])) ?? '', 0, 5);
            if ($last === '' || $first === '' || strlen($zip) !== 5) {
                $done[$pid] = true; // nothing to search with
                continue;
            }
            $names++;
            try {
                $res = $dm->enrichByName($first, $last, $zip, self::PER_NAME);
            } catch (DealMachineException $e) {
                if ($e->getCode() === 400) {
                    $done[$pid] = true; // DealMachine can't search this one (e.g. "Location not found: zip"): next lead
                    continue;
                }
                $stopped = $e->getMessage();
                break; // rate limit, outage or no credits: the rest waits, what was spent is still recorded below
            }
            $credits += (int)($res['credits']['used'] ?? 0);
            foreach ($res['data'] ?? [] as $person) {
                $home = (string)($person['residence']['address'] ?? '');
                $mail = (string)($r['mail_address'] ?: $r['address']);
                if ($home !== '' && (self::sameStreet($home, $mail) || self::sameStreet($home, (string)$r['address']))) {
                    SkipTrace::storeContact($pid, $person + ['contact_type' => 'owner_by_name'], gmdate('Y-m-d H:i:s'));
                    $byName++;
                    break;
                }
            }
            $done[$pid] = true;
            if (DealMachine::$fake === null) {
                usleep(300000); // stay well under DealMachine's 60 calls a minute
            }
        }
        // leads with a mobile after step 1 that step 2 never reached are done too
        foreach ($rows as $r) {
            if (!isset($done[$r['parcel_id']]) && self::hasMobile((string)$r['parcel_id'])) {
                $done[$r['parcel_id']] = true;
            }
        }
        $found = 0;
        foreach (array_keys($done) as $pid) {
            $has = self::hasMobile((string)$pid);
            $found += $has ? 1 : 0;
            Db::run('UPDATE properties SET dm_retry_at = UTC_TIMESTAMP(), dm_retry_found = ? WHERE parcel_id = ?', [$has ? 1 : 0, (string)$pid]);
        }
        $msg = sprintf('DealMachine retry: %d leads, %d owners by cleaned address, %d by owner name, %d with a textable mobile now, %d credits',
            count($done), $byAddress, $byName, $found, $credits) . ($stopped !== '' ? " (stopped: $stopped)" : '');
        Db::run(
            'INSERT INTO skiptrace_runs (client_id, workspace_id, user_id, trigger_type, submitted, matched, credits_used, message, created_at)
             VALUES (?, ?, NULL, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [$client, Workspace::DETROIT, 'dm_retry', count($done), $found, $credits, mb_substr($msg, 0, 250)]
        );
        return $msg;
    }

    /** A textable mobile on the lead: wireless, not DNC, not opted out (same test as Tracerfy's candidates). */
    public static function hasMobile(string $pid): bool
    {
        return (bool)Db::val("SELECT 1 FROM contacts c JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number
                              WHERE c.parcel_id = ? AND ph.phone_type = 'wireless' AND COALESCE(ph.is_dnc, 0) = 0 AND o.id IS NULL LIMIT 1", [$pid]);
    }
}
