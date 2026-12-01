<?php
declare(strict_types=1);

namespace Leads\Sources;

use Leads\Db;
use Leads\Log;
use Leads\Workspace;

/**
 * Tarrant County (TX) tax roll, Kortwin workspace. tools/fetch_tarrant_taxroll.py (weekly GitHub workflow
 * "Tarrant tax roll") turns the county's export into data/tx/tarrant_tax_delinquent.csv: one row per residential
 * account with unpaid prior-year taxes. This imports it (resumable, like the Treasurer lists):
 * - properties: county TARRANT, workspace Kortwin, parcel_id "TX-TAR-<tax account>", apn = TAD account (DealMachine)
 * - signals: tax_delinquent (amount, years), tax_suit (lawsuit filed), tax_judgment, over65 (exemption)
 * When a whole new roll has been imported, signals from older rolls that are no longer delinquent are closed.
 */
class TarrantTaxRoll
{
    public const JOB = 'tarrant_taxroll';
    public const SOURCE = 'Tarrant County Tax Office';
    public const PREFIX = 'TX-TAR-';
    public const COUNTY = 'TARRANT';
    /** settings keys: <KEY>_file, <KEY>_import_started, <KEY>_roll_date */
    public const KEY = 'tarrant';

    public static function file(): string
    {
        return LEADS_ROOT . '/data/tx/' . static::KEY . '_tax_delinquent.csv';
    }

    /** Imports up to $maxRows rows of the current CSV, stopping at $deadline (microtime) if given. Returns rows imported. */
    public static function import(int $maxRows = 10000, ?string $file = null, float $deadline = 0): int
    {
        $file ??= static::file();
        if (!is_file($file)) {
            return 0;
        }
        $sig = filesize($file) . ':' . md5_file($file);
        $state = (string)Db::setting(static::KEY . '_file', '');
        if ($state === 'done:' . $sig) {
            return 0;
        }
        $offset = str_starts_with($state, $sig . ':row:') ? (int)substr($state, strlen($sig . ':row:')) : 0;
        if ($offset === 0) {
            Db::setSetting(static::KEY . '_import_started', gmdate('Y-m-d H:i:s'));
        }
        $fh = fopen($file, 'rb');
        if (!$fh) {
            return 0;
        }
        $head = fgetcsv($fh, 0, ',', '"', '\\') ?: [];
        $i = 0;
        $total = 0;
        $props = $signals = [];
        $now = gmdate('Y-m-d H:i:s');
        $ws = Workspace::forCounty(static::COUNTY);
        $rollDate = '';
        while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
            if ($i++ < $offset || count($row) !== count($head)) {
                continue;
            }
            $r = array_combine($head, $row);
            $rollDate = (string)$r['roll_date'];
            [$p, $s] = self::rows($r, $ws, $now);
            $props[] = $p;
            array_push($signals, ...$s);
            if (count($props) >= 500) {
                self::flush($props, $signals);
                $total += count($props);
                $props = $signals = [];
                Db::setSetting(static::KEY . '_file', $sig . ':row:' . $i);
                if ($total >= $maxRows || ($deadline > 0 && microtime(true) >= $deadline)) {
                    fclose($fh);
                    return $total;
                }
            }
        }
        fclose($fh);
        self::flush($props, $signals);
        $total += count($props);
        // a full roll is in: close signals that were not on it (taxes paid, suit dismissed…)
        $started = (string)Db::setting(static::KEY . '_import_started', $now);
        $closed = Db::run(
            "UPDATE signals SET active = 0 WHERE source = ? AND active = 1 AND last_seen_at < ?",
            [static::SOURCE, $started]
        )->rowCount();
        if ($closed > 0) {
            Db::run("UPDATE properties p SET needs_score = 1 WHERE p.county = ? AND p.parcel_id IN
                     (SELECT s.parcel_id FROM signals s WHERE s.source = ? AND s.active = 0 AND s.last_seen_at < ?)", [static::COUNTY, static::SOURCE, $started]);
        }
        Db::setSetting(static::KEY . '_file', 'done:' . $sig);
        Db::setSetting(static::KEY . '_roll_date', $rollDate);
        Log::info(static::COUNTY . " tax roll $rollDate imported; $closed signals closed");
        return $total;
    }

    /** @return array{0:array,1:array} property row and its signal rows */
    public static function rows(array $r, int $ws, string $now): array
    {
        $pid = static::PREFIX . trim((string)$r['account']);
        $addr = trim((string)$r['address']);
        $mail = trim((string)$r['mail_address']);
        $mailState = strtoupper(trim((string)$r['mail_state']));
        $homestead = (int)$r['homestead'] === 1;
        // no homestead exemption and the bill goes elsewhere = absentee; same street = the owner's city/zip is the property's
        $sameAddr = $addr !== '' && !DetroitParcels::absentee($addr, $mail);
        $absentee = !$homestead && $addr !== '' && $mail !== '' && !$sameAddr;
        $sptb = (string)$r['sptb'];
        $type = (str_starts_with($sptb, 'M') || $sptb === 'A20') ? 'MOBILE HOME' : (str_starts_with($sptb, 'B') ? 'MULTIFAMILY' : 'SINGLE FAMILY');
        $improved = (int)$r['impr_value'] > 0;
        $owner1 = trim((string)$r['owner1']);
        $city = strtoupper(trim((string)($r['city'] ?? '')));
        $zip = substr(trim((string)($r['zip'] ?? '')), 0, 5);
        $p = [
            'parcel_id' => $pid,
            'county' => static::COUNTY,
            'workspace_id' => $ws,
            'apn' => trim((string)$r['tad_account']) ?: null,
            // property city/zip: given (Dallas, from the appraisal district) or the owner's when they live there
            'municipality' => $city !== '' ? mb_substr($city, 0, 80)
                : ($sameAddr && trim((string)$r['mail_city']) !== '' ? mb_substr(strtoupper(trim((string)$r['mail_city'])), 0, 80) : static::COUNTY . ' COUNTY'),
            'address' => mb_substr($addr, 0, 190),
            'zip' => $zip !== '' ? $zip : ($sameAddr ? (substr(trim((string)$r['mail_zip']), 0, 5) ?: null) : null),
            'owner1' => mb_substr($owner1, 0, 190) ?: null,
            'owner2' => mb_substr(trim((string)$r['owner2']), 0, 190) ?: null,
            'mail_address' => mb_substr($mail, 0, 190) ?: null,
            'mail_city' => mb_substr(trim((string)$r['mail_city']), 0, 80) ?: null,
            'mail_state' => mb_substr($mailState, 0, 20) ?: null,
            'mail_zip' => mb_substr(trim((string)$r['mail_zip']), 0, 12) ?: null,
            'property_class' => "RESIDENTIAL" . ($improved ? '-IMPROVED' : ' VACANT') . " $type ($sptb)",
            'assessed_value' => (int)$r['land_value'] + (int)$r['impr_value'],
            'year_built' => (int)$r['year_built'] > 1800 ? (int)$r['year_built'] : null,
            'building_sqft' => (int)$r['sqft'] > 0 ? (int)$r['sqft'] : null,
            'sale_date' => $r['deed_date'] !== '' ? $r['deed_date'] : null,
            'is_absentee' => $absentee ? 1 : 0,
            'is_out_of_state' => $mailState !== '' && $mailState !== 'TX' ? 1 : 0,
            'is_entity' => DetroitParcels::isEntity($owner1) ? 1 : 0,
            'parcel_synced_at' => $now,
            'first_seen_at' => $now,
            'updated_at' => $now,
            'needs_score' => 1,
        ];
        $sig = static fn(string $type, string $ref, ?float $amount, ?int $count, ?string $date, string $details): array => [
            'parcel_id' => $pid, 'type' => $type, 'source' => static::SOURCE, 'source_ref' => $ref, 'amount' => $amount,
            'item_count' => $count, 'event_date' => $date ?: null, 'details' => mb_substr($details, 0, 2000), 'active' => 1,
            'first_seen_at' => $now, 'last_seen_at' => $now,
        ];
        $years = max(1, (int)$r['delinquent_years']);
        $first = (int)$r['first_year'];
        $s = [$sig('tax_delinquent', 'roll', round((float)$r['delinquent_due'], 2), $years,
            $first > 0 ? sprintf('%d-02-01', $first + 1) : null,
            $first > 0 ? 'Unpaid since tax year ' . $first . ' · roll ' . $r['roll_date'] : 'Roll ' . $r['roll_date'])];
        if ($r['lawsuit_filed'] !== '') {
            $s[] = $sig('tax_suit', 'suit', null, null, $r['lawsuit_filed'], 'Cause ' . trim((string)$r['lawsuit_number']));
        }
        if ($r['judgment_date'] !== '') {
            $s[] = $sig('tax_judgment', 'judgment', null, null, $r['judgment_date'], 'Judgment for the delinquent taxes');
        }
        if ((int)$r['over65'] === 1) {
            $s[] = $sig('over65', 'roll', null, null, null, 'Over-65 exemption');
        }
        return [$p, $s];
    }

    private static function flush(array $props, array $signals): void
    {
        if (!$props) {
            return;
        }
        Db::upsert('properties', $props, ['workspace_id', 'apn', 'municipality', 'address', 'zip', 'owner1', 'owner2', 'mail_address', 'mail_city',
            'mail_state', 'mail_zip', 'property_class', 'assessed_value', 'year_built', 'building_sqft', 'sale_date', 'is_absentee',
            'is_out_of_state', 'is_entity', 'parcel_synced_at', 'needs_score', 'updated_at']);
        foreach (array_chunk($signals, 500) as $chunk) {
            Db::upsert('signals', $chunk, ['amount', 'item_count', 'event_date', 'details', 'active', 'last_seen_at']);
        }
    }
}
