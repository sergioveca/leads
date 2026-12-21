<?php
declare(strict_types=1);

namespace Leads;

/**
 * Weekly "Seller Leads Detail" for Home Detroit's invoices (docs/reports.md): every Seller Lead in their Podio whose
 * Lead Source is ours (PODIO_LEAD_SOURCE, "4Return - County Leads APP"), created Monday–Sunday (Detroit time), at
 * $ rate_hd_lead each. Read live from Podio (so leads typed in by hand count too) until it is frozen for an invoice;
 * a frozen week never changes. The page prints to PDF: page 1 is the invoice (Vecanet LLC → Home Detroit, layout of
 * INV-000001, v1.26), then the line-item detail.
 */
final class LeadReport
{
    /** Invoice page settings (Reports tab › Invoice details), defaults from INV-000001. */
    public const INVOICE_DEFAULTS = [
        'inv_from' => "Vecanet LLC\n1638 Plunkett St\nHollywood, FL 33020\n(786) 767-6771\nceo@vecanet.com",
        'inv_to' => "Home Detroit\ninfo@homedetroit.com",
        'inv_due_days' => '2',
        'inv_pay' => 'Pay by ACH bank transfer or check payable to Vecanet LLC. Questions: ceo@vecanet.com',
    ];

    /** Test hook: replaces the Podio read (returns raw Podio items). */
    public static ?\Closure $fake = null;

    /** Monday of the week containing $date (Detroit). */
    public static function monday(string $date): string
    {
        $d = new \DateTimeImmutable($date, new \DateTimeZone(Costs::TZ));
        return $d->modify('monday this week')->format('Y-m-d');
    }

    /** The last $n weeks, newest first, with their frozen report if any. */
    public static function weeks(int $n = 10): array
    {
        $mon = self::monday('now');
        $frozen = [];
        foreach (Db::all('SELECT week_start, invoice, leads, total, created_at FROM lead_reports WHERE workspace_id = 1') as $r) {
            $frozen[$r['week_start']] = $r;
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $w = (new \DateTimeImmutable($mon))->modify("-$i week")->format('Y-m-d');
            $out[] = ['week' => $w, 'end' => (new \DateTimeImmutable($w))->modify('+6 days')->format('Y-m-d'), 'frozen' => $frozen[$w] ?? null, 'current' => $i === 0];
        }
        return $out;
    }

    /** Text of a Podio field value (category, app reference, location, text, number, date). */
    private static function value(array $item, string $label): string
    {
        foreach ($item['fields'] ?? [] as $f) {
            if (Podio::norm((string)($f['label'] ?? '')) !== Podio::norm($label)) {
                continue;
            }
            $out = [];
            foreach ($f['values'] ?? [] as $v) {
                $x = $v['value'] ?? null;
                $out[] = is_array($x) ? (string)($x['text'] ?? $x['title'] ?? $x['formatted'] ?? $x['value'] ?? '') : (string)($v['formatted'] ?? $x ?? '');
            }
            return trim(implode(', ', array_filter($out, static fn($s) => $s !== '')));
        }
        return '';
    }

    /**
     * The week's leads from Podio, oldest first. Leads already billed on an earlier invoice carry 'billed' (its number).
     *
     * @return array<int, array{podio:int, item_id:int, added:string, seller:string, address:string, status:string, link:string, phone:string, billed:?string}>
     */
    public static function fromPodio(string $week): array
    {
        $rows = self::fromRange($week, (new \DateTimeImmutable($week))->modify('+6 days')->format('Y-m-d'));
        $billed = [];
        if ($rows) {
            $ids = array_map(static fn($r) => (int)$r['item_id'], $rows);
            foreach (Db::all('SELECT item_id, invoice, week_start FROM billed_leads WHERE item_id IN (' . implode(',', $ids) . ')') as $b) {
                if ((string)$b['week_start'] !== $week) {
                    $billed[(int)$b['item_id']] = (string)($b['invoice'] ?: 'an earlier invoice');
                }
            }
        }
        foreach ($rows as &$r) {
            $r['billed'] = $billed[(int)$r['item_id']] ?? null;
        }
        unset($r);
        return $rows;
    }

    /**
     * Records the leads of a past invoice as billed (read from Podio: the same rules as the weekly report), so weekly
     * reports never bill them again. Returns the leads recorded.
     */
    public static function recordInvoice(string $from, string $to, string $invoice): array
    {
        $rows = self::fromRange($from, $to);
        foreach ($rows as $r) {
            Db::run('INSERT INTO billed_leads (item_id, podio_no, invoice, week_start, added_at, seller, address, created_at) VALUES (?, ?, ?, NULL, ?, ?, ?, UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE invoice = VALUES(invoice), week_start = NULL',
                [(int)$r['item_id'], (int)$r['podio'], mb_substr(trim($invoice), 0, 40), $r['added'], mb_substr($r['seller'], 0, 190), mb_substr($r['address'], 0, 190)]);
        }
        return $rows;
    }

    /** Invoices recorded as billed, newest first: invoice, leads, first and last lead date. */
    public static function invoices(): array
    {
        return Db::all('SELECT invoice, COUNT(*) AS leads, MIN(added_at) AS first_at, MAX(added_at) AS last_at, MAX(created_at) AS recorded_at
                        FROM billed_leads GROUP BY invoice ORDER BY MAX(added_at) DESC');
    }

    /**
     * Seller Leads added by 4Return in Podio, created between two Detroit dates (inclusive), oldest first.
     */
    public static function fromRange(string $from, string $to): array
    {
        [$a, $b] = Costs::utcRange($from, $to);
        if (self::$fake !== null) {
            $items = (self::$fake)($a, $b);
        } else {
            if (!Podio::configured()) {
                throw new \RuntimeException('PODIO_* is not set in the server .env.');
            }
            $app = Podio::app(PodioSeller::sellerApp());
            $src = Podio::field($app, 'Lead Source');
            $want = Podio::norm((string)Env::get('PODIO_LEAD_SOURCE', '4Return - County Leads APP'));
            $opt = null;
            foreach ($src['options'] ?? [] as $o) {
                if (Podio::norm($o['text']) === $want) {
                    $opt = (int)$o['id'];
                }
            }
            // every Seller Lead created by our Podio login (Leads pushes and leads typed in by hand), plus any other
            // item with our Lead Source; merged by item id
            $me = (int)(Podio::call('GET', '/user/status')['user']['user_id'] ?? 0);
            $created = ['created_on' => ['from' => substr($a, 0, 10), 'to' => substr($b, 0, 10)]];
            $queries = [];
            if ($me > 0) {
                $queries[] = $created + ['created_by' => [['type' => 'user', 'id' => $me]]];
            }
            if ($src && $opt !== null) {
                $queries[] = $created + [(string)$src['id'] => [$opt]];
            }
            if (!$queries) {
                throw new \RuntimeException('Podio: could not tell which Podio user Leads signs in as, and the Seller Leads app has no Lead Source option "'
                    . Env::get('PODIO_LEAD_SOURCE', '4Return - County Leads APP') . '".');
            }
            $items = [];
            foreach ($queries as $filters) {
                for ($offset = 0; $offset < 3000; $offset += 200) {
                    $r = Podio::call('POST', '/item/app/' . $app['app_id'] . '/filter/', [
                        'filters' => $filters, 'sort_by' => 'created_on', 'sort_desc' => false, 'limit' => 200, 'offset' => $offset,
                    ]);
                    foreach ($r['items'] ?? [] as $it) {
                        $items[(int)$it['item_id']] = $it;
                    }
                    if (count($r['items'] ?? []) < 200) {
                        break;
                    }
                }
            }
            $items = array_values($items);
        }
        $phones = [];
        foreach (Db::all('SELECT seller_item_id, phone FROM podio_pushes WHERE seller_item_id IS NOT NULL') as $p) {
            $phones[(int)$p['seller_item_id']] = (string)$p['phone'];
        }
        $tz = new \DateTimeZone(Costs::TZ);
        $rows = [];
        foreach ($items as $it) {
            $created = (string)($it['created_on'] ?? '');
            if ($created < $a || $created >= $b) {
                continue; // Podio's date filter is by whole days: keep the exact Detroit week
            }
            $rows[] = [
                'podio' => (int)($it['app_item_id'] ?? 0),
                'item_id' => (int)($it['item_id'] ?? 0),
                'added' => (new \DateTimeImmutable($created, new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d H:i'),
                'seller' => self::value($it, 'Seller Contact') ?: (string)($it['title'] ?? ''),
                'address' => self::value($it, 'Property Address Map'),
                'status' => self::value($it, 'Lead Status'),
                'link' => (string)($it['link'] ?? ''),
                'phone' => $phones[(int)($it['item_id'] ?? 0)] ?? '',
            ];
        }
        usort($rows, static fn($x, $y) => [$x['added'], $x['podio']] <=> [$y['added'], $y['podio']]);
        return $rows;
    }

    public static function invoiceSetting(string $k): string
    {
        return (string)Db::setting($k, self::INVOICE_DEFAULTS[$k] ?? '');
    }

    public static function saveInvoiceSettings(array $in): void
    {
        foreach (array_keys(self::INVOICE_DEFAULTS) as $k) {
            if (!isset($in[$k])) {
                continue;
            }
            $v = trim(str_replace("\r", '', (string)$in[$k]));
            if ($k === 'inv_due_days') {
                $v = (string)max(0, min(90, (int)$v));
            }
            Db::setSetting($k, mb_substr($v, 0, 1000));
        }
    }

    /** The next invoice number after the highest INV-nnnnnn frozen or recorded so far ("INV-000003"). */
    public static function nextInvoice(): string
    {
        $max = 0;
        foreach (Db::all('SELECT invoice FROM lead_reports WHERE invoice IS NOT NULL UNION SELECT invoice FROM billed_leads WHERE invoice IS NOT NULL') as $r) {
            if (preg_match('/(\d+)\s*$/', (string)$r['invoice'], $m)) {
                $max = max($max, (int)$m[1]);
            }
        }
        return 'INV-' . str_pad((string)($max + 1), 6, '0', STR_PAD_LEFT);
    }

    /** Due date: issue date + inv_due_days (INV-000001: issued Dec 8, due Dec 10). */
    public static function dueOn(string $issued): string
    {
        return (new \DateTimeImmutable($issued))->modify('+' . (int)self::invoiceSetting('inv_due_days') . ' days')->format('Y-m-d');
    }

    public static function frozen(string $week): ?array
    {
        $r = Db::one('SELECT * FROM lead_reports WHERE workspace_id = 1 AND week_start = ?', [$week]);
        if ($r) {
            $r['rows'] = json_decode((string)$r['rows'], true) ?: [];
        }
        return $r;
    }

    /** Freezes the ticked leads of a week for an invoice. Replaces an earlier freeze of the same week. */
    public static function freeze(string $week, array $rows, string $invoice, ?int $userId, ?string $issued = null): array
    {
        $rate = (float)Costs::setting('rate_hd_lead');
        $issued = $issued && preg_match('/^\d{4}-\d{2}-\d{2}$/', $issued) ? $issued : (new \DateTimeImmutable('now', new \DateTimeZone(Costs::TZ)))->format('Y-m-d');
        Db::run('INSERT INTO lead_reports (workspace_id, week_start, invoice, issued_on, due_on, rate, leads, total, `rows`, created_by, created_at) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE invoice = VALUES(invoice), issued_on = VALUES(issued_on), due_on = VALUES(due_on), rate = VALUES(rate), leads = VALUES(leads),
                   total = VALUES(total), `rows` = VALUES(`rows`), created_by = VALUES(created_by), created_at = UTC_TIMESTAMP()',
            [$week, mb_substr(trim($invoice), 0, 40) ?: null, $issued, self::dueOn($issued), $rate, count($rows), count($rows) * $rate, json_encode(array_values($rows)), $userId]);
        // these leads are billed: later weekly reports show them as billed and leave them unticked
        Db::run('DELETE FROM billed_leads WHERE week_start = ?', [$week]);
        foreach ($rows as $r) {
            Db::run('INSERT INTO billed_leads (item_id, podio_no, invoice, week_start, added_at, seller, address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE invoice = VALUES(invoice), week_start = VALUES(week_start)',
                [(int)$r['item_id'], (int)$r['podio'], mb_substr(trim($invoice), 0, 40) ?: null, $week, $r['added'], mb_substr((string)$r['seller'], 0, 190), mb_substr((string)$r['address'], 0, 190)]);
        }
        return self::frozen($week);
    }

    public static function unfreeze(string $week): void
    {
        Db::run('DELETE FROM lead_reports WHERE workspace_id = 1 AND week_start = ?', [$week]);
        Db::run('DELETE FROM billed_leads WHERE week_start = ?', [$week]);
    }

    /** "Nov 25: 10 · Dec 1: 21" */
    public static function byDay(array $rows): string
    {
        $n = [];
        foreach ($rows as $r) {
            $d = (new \DateTimeImmutable(substr($r['added'], 0, 10)))->format('M j');
            $n[$d] = ($n[$d] ?? 0) + 1;
        }
        return implode(' · ', array_map(static fn($d, $c) => "$d: $c", array_keys($n), $n));
    }
}
