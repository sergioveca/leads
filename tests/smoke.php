<?php
declare(strict_types=1);

/*
 * End-to-end smoke test against a scratch database (CI: .github/workflows/ci.yml).
 * Applies migrations, imports the shipped Treasurer CSVs, scores, and exercises the lead pipeline.
 * Never point this at the production database: it changes lead status and deliveries.
 */

require dirname(__DIR__) . '/bootstrap.php';

use Leads\Campaigns;
use Leads\Db;
use Leads\LeadQuery;
use Leads\Pipeline;
use Leads\Podio;
use Leads\PodioSeller;
use Leads\Scoring;
use Leads\Sources\TarrantTaxRoll;
use Leads\Sources\Treasurer;
use Leads\Workspace;

if (!str_contains((string)\Leads\Env::get('DB_DATABASE'), 'test')) {
    fwrite(STDERR, "Refusing to run: DB_DATABASE must contain 'test'\n");
    exit(2);
}

$fails = 0;
function check(bool $ok, string $what): void
{
    global $fails;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . PHP_EOL;
    $fails += $ok ? 0 : 1;
}

$migs = array_column(Db::all('SELECT name FROM migrations ORDER BY name'), 'name');
check(in_array('003_lead_status_delivery.sql', $migs, true), 'migrations applied: ' . implode(', ', $migs));
check((int)Db::val('SELECT COUNT(*) FROM users') === 1, 'admin user seeded');

$t = microtime(true);
$n = 0;
do {
    $got = Treasurer::import(20000);
    $n += $got;
} while ($got > 0);
$csvRows = 0;
foreach (glob(LEADS_ROOT . '/data/treasurer/*_forfeited_*.csv') as $f) {
    $csvRows += count(file($f)) - 1;
}
check($n === $csvRows, sprintf('treasurer import %d rows of %d (%.1fs)', $n, $csvRows, microtime(true) - $t));
check(Treasurer::import() === 0, 'second import is a no-op');

while (Scoring::rescore(5000) > 0) {
}
check((int)Db::val('SELECT COUNT(*) FROM properties WHERE needs_score = 1') === 0, 'all properties scored');
check((int)Db::val("SELECT COUNT(*) FROM properties WHERE status = 'new'") === (int)Db::val('SELECT COUNT(*) FROM properties'), 'every lead starts as New');

$admin = Db::one('SELECT * FROM users LIMIT 1');
$hd = (int)Db::val("SELECT id FROM clients WHERE name = 'Home Detroit'");
[$a, $b] = array_column(Db::all('SELECT parcel_id FROM properties ORDER BY score DESC, parcel_id LIMIT 2'), 'parcel_id');

// status + note
check(Pipeline::update($a, 'contacted', 'Spoke to owner, wants 40k', $admin) === 'Status Contacted.', 'status change with note');
check(Pipeline::update($a, 'contacted', 'Follow up Friday', $admin) === 'Note added.', 'note only');
check(Pipeline::update($a, 'contacted', '  ', $admin) === 'Nothing to save.', 'empty save is a no-op');
$ev = Pipeline::events($a);
check(count($ev) === 2 && $ev[1]['kind'] === 'status' && $ev[1]['body'] === 'Spoke to owner, wants 40k' && $ev[0]['kind'] === 'note', 'timeline has status + note');
try {
    Pipeline::update($a, 'bogus', '', $admin);
    check(false, 'unknown status rejected');
} catch (\InvalidArgumentException) {
    check(true, 'unknown status rejected');
}

// pool / delivered views
$count = static function (array $in, ?array $user) {
    [$w, $p] = LeadQuery::where(LeadQuery::filters($in), $user);
    return (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $w", $p);
};
$poolBefore = $count(['min' => 0], $admin);
[$ok, $skip] = Pipeline::deliver([$a, $b], $hd, 'podio', 'batch 1', $admin);
check($ok === 2 && $skip === 0, 'deliver 2 leads to Home Detroit');
check($count(['min' => 0], $admin) === $poolBefore - 2, 'delivered leads leave the working pool');
check($count(['view' => 'delivered', 'status' => 'any'], $admin) === 2, 'delivered view lists them (no score floor)');
check($count(['view' => 'delivered', 'status' => 'any', 'client' => $hd], $admin) === 2, 'delivered view filters by client');
check(Pipeline::workable([$a, $b], $admin) === [], '4Return admin cannot trace/push Home Detroit leads');
check(Pipeline::canEdit(Db::one('SELECT * FROM properties WHERE parcel_id = ?', [$a]), $admin), 'admin can still record outcomes');
$other = (int)Db::val("SELECT id FROM clients WHERE name = '4Return'");
[$ok, $skip] = Pipeline::deliver([$a], $other, 'email', '', $admin);
check($ok === 0 && $skip === 1, 'cannot deliver a lead already exclusive to another client');

// client users
$hdUser = ['id' => null, 'role' => 'client', 'client_id' => $hd];
$fourUser = ['id' => null, 'role' => 'client', 'client_id' => $other];
check(Pipeline::workable([$a], $hdUser) === [$a], 'Home Detroit user can work its own exclusive lead');
check($count(['view' => 'all', 'status' => 'any', 'min' => 0], $fourUser) === $poolBefore - 2, "other clients never see Home Detroit's leads");

// bulk status + release
check(Pipeline::bulkStatus([$a, $b], 'dead', $admin) === 2, 'bulk status');
check($count(['view' => 'delivered'], $admin) === 0, 'open filter hides dead leads');
Pipeline::release($b, 'client passed', $admin);
check(Db::val('SELECT exclusive_client_id FROM properties WHERE parcel_id = ?', [$b]) === null, 'release returns lead to pool');
check(Pipeline::events($b)[0]['kind'] === 'released', 'release is on the timeline');

// ---------------------------------------------------------------- motivators and lists
use Leads\Lists;
use Leads\Motivators;

$now = gmdate('Y-m-d H:i:s');
$today = gmdate('Y-m-d');
$ago = static fn(string $rel): string => gmdate('Y-m-d', strtotime($rel));
// synthetic Detroit parcels covering every signal type, plus edge cases
$fixtures = [
    'T-FIRE.' => [['fire', 'building_fire', $ago('-2 months')]],
    'T-RENT-BAD.' => [['rental', 'registered', $ago('-1 year')], ['blight', 'open', $ago('-1 month')]],
    'T-RENT-OK.' => [['rental', 'registered', $ago('-1 year')], ['rental_cert', 'active', $ago('+1 year')]],
    'T-SHERIFF-NEW.' => [['sheriff_sale', 'sale:1', $ago('-30 days')]],
    'T-SHERIFF-OLD.' => [['sheriff_sale', 'sale:2', $ago('-400 days')]],
    'T-INHERIT.' => [['inherited', 'sale:3', $ago('-1 year')], ['vacant', 'registered', $ago('-2 months')], ['demolition', 'pipeline', null]],
    'T-ESTATE.' => [['blight', 'open', $ago('-3 months')]],
    'T-311.' => [['vacant_report', '311', $ago('-3 months')], ['neglect', '311', $ago('-1 month')], ['presale_fail', 'fail', $ago('-5 months')]],
    'T-PENDING.' => [['tax_forfeiture', '2025', '2025-03-31'], ['tax_forfeiture', (string)((int)date('Y') + 1), ((int)date('Y') + 1) . '-03-31']],
];
$owners = [
    'T-ESTATE.' => ['SMITH, JOHN ESTATE OF', null, 0, 0, '1990-05-01'],
    'T-INHERIT.' => ['DOE HEIRS', null, 1, 1, null],
    'T-FIRE.' => ['ACME HOLDINGS LLC', null, 1, 0, '2015-01-01'],
    'T-RENT-BAD.' => ['JONES, MARY', 'REAL ESTATE SOLUTIONS INC', 1, 0, '2001-01-01'],
];
foreach ($fixtures as $pid => $sigs) {
    [$o1, $o2, $abs, $oos, $sale] = $owners[$pid] ?? ['PERSON, A', null, 0, 0, null];
    Db::run(
        "INSERT INTO properties (parcel_id, municipality, address, owner1, owner2, is_absentee, is_out_of_state, is_entity, sale_date, property_class, first_seen_at, updated_at, needs_score)
         VALUES (?, 'DETROIT', ?, ?, ?, ?, ?, ?, ?, 'RESIDENTIAL', ?, ?, 1)",
        [$pid, "1 TEST $pid", $o1, $o2, $abs, $oos, \Leads\Sources\DetroitParcels::isEntity($o1) ? 1 : 0, $sale, $now, $now]
    );
    foreach ($sigs as [$type, $ref, $date]) {
        Db::run(
            "INSERT INTO signals (parcel_id, type, source, source_ref, item_count, event_date, active, first_seen_at, last_seen_at) VALUES (?, ?, 'test', ?, 1, ?, 1, ?, ?)",
            [$pid, $type, $ref, $date, $now, $now]
        );
    }
}
while (Scoring::rescore(5000) > 0) {
}
$ids = array_keys($fixtures);
$in = implode(',', array_fill(0, count($ids), '?'));
$props = [];
foreach (Db::all("SELECT * FROM properties WHERE parcel_id IN ($in)", $ids) as $r) {
    $props[$r['parcel_id']] = $r;
}
$sigRows = [];
foreach (Db::all("SELECT parcel_id, type, source_ref, event_date, amount FROM signals WHERE active = 1 AND parcel_id IN ($in)", $ids) as $s) {
    $sigRows[$s['parcel_id']][] = $s;
}
$php = [];
foreach ($props as $pid => $r) {
    $php[$pid] = Motivators::evaluate($r, $sigRows[$pid] ?? []);
}
$mismatch = [];
foreach (array_keys(Motivators::all()) as $k) {
    [$sql, $args] = Motivators::sql($k);
    $viaSql = array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE p.parcel_id IN ($in) AND ($sql) ORDER BY p.parcel_id", [...$ids, ...$args]), 'parcel_id');
    $viaPhp = array_keys(array_filter($php, static fn($m) => in_array($k, $m, true)));
    sort($viaPhp);
    if ($viaSql !== $viaPhp) {
        $mismatch[] = "$k sql=[" . implode(',', $viaSql) . '] php=[' . implode(',', $viaPhp) . ']';
    }
}
check(!$mismatch, 'SQL and PHP agree on every motivator' . ($mismatch ? ': ' . implode('; ', $mismatch) : ''));
$expect = [
    'T-FIRE.' => ['fire', 'entity'], 'T-RENT-BAD.' => ['rental_noncompliant', 'landlord', 'absentee', 'long_owned', 'blight'],
    'T-SHERIFF-NEW.' => ['sheriff_sale'], 'T-INHERIT.' => ['inherited', 'vacant', 'demolition', 'estate_owner', 'out_of_state'],
    'T-ESTATE.' => ['estate_owner', 'long_owned'], 'T-311.' => ['vacant_report', 'neglect', 'presale_fail'], 'T-PENDING.' => ['tax', 'tax_pending', 'tax_multi'],
];
foreach ($expect as $pid => $want) {
    $missing = array_diff($want, $php[$pid]);
    check(!$missing, "$pid has " . implode(', ', $want) . ($missing ? ' (missing ' . implode(', ', $missing) . ')' : ''));
}
check(!in_array('sheriff_sale', $php['T-SHERIFF-OLD.'], true), 'sheriff sale older than the redemption period is not "in redemption"');
check(!in_array('rental_noncompliant', $php['T-RENT-OK.'], true) && in_array('landlord', $php['T-RENT-OK.'], true), 'rental with a certificate is a landlord, not non-compliant');
check(!in_array('estate_owner', $php['T-RENT-BAD.'], true), '"REAL ESTATE SOLUTIONS INC" is not an estate');
use Leads\Sources\DetroitParcels as DP;
check(DP::exclusion('DOE, JANE', 'TAXABLE', 'RESIDENTIAL-VACANT', '')[0] && DP::exclusion('DOE, JANE', 'TAXABLE', 'COMMERCIAL-IMPROVED', '')[0]
    && DP::exclusion('DOE, JANE', 'TAXABLE', 'RESIDENTIAL-IMPROVED', 'FIVE FAMILY')[0] && DP::exclusion('DOE, JANE', 'TAXABLE', 'RESIDENTIAL-IMPROVED', 'GARAGE - RESIDENTIAL STAND-ALONE')[0]
    && !DP::exclusion('DOE, JANE', 'TAXABLE', 'RESIDENTIAL-IMPROVED', 'SINGLE FAMILY')[0] && !DP::exclusion('DOE, JANE', 'TAXABLE', 'RESIDENTIAL-IMPROVED', 'FOUR FAMILY')[0]
    && !DP::exclusion('DOE, JANE', 'TAXABLE', 'RESIDENTIAL-IMPROVED', '')[0], 'only 1-4 unit houses: vacant land, condos, commercial, 5+ units and garages are excluded');
check(str_contains((string)$props['T-SHERIFF-NEW.']['score_reasons'], 'sheriff sale') && (int)$props['T-SHERIFF-NEW.']['score'] >= 40, 'sheriff sale in redemption scores +40');
check(str_contains((string)$props['T-INHERIT.']['score_reasons'], 'distress signals stacked'), 'stacked bonus for 3+ situations');
check((int)$props['T-311.']['score'] >= 30 && str_contains((string)$props['T-311.']['score_reasons'], 'pre-sale inspection')
    && !str_contains((string)$props['T-311.']['score_reasons'], 'stacked'), '311 + pre-sale signals score; tall grass does not count toward the stack');

$cnt = static function (array $in) use ($ids): array {
    $f = LeadQuery::filters($in + ['min' => 0, 'status' => 'any', 'view' => 'all']);
    [$w, $p] = LeadQuery::where($f);
    $inq = implode(',', array_fill(0, count($ids), '?'));
    return array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE $w AND p.parcel_id IN ($inq) ORDER BY p.parcel_id", [...$p, ...$ids]), 'parcel_id');
};
check($cnt(['all' => ['landlord'], 'any' => ['blight', 'fire']]) === ['T-RENT-BAD.'], 'must + any of');
check($cnt(['any' => ['inherited', 'estate_owner'], 'none' => ['vacant']]) === ['T-ESTATE.'], 'any of + exclude');
check($cnt(['m' => ['fire' => 'all']]) === ['T-FIRE.'], 'picker m[key]=all');
check($cnt(['stack' => 3]) === ['T-INHERIT.'], 'stack 3+');
check($cnt(['signal' => 'blight', 'absentee' => '1']) === ['T-RENT-BAD.'], 'old signal/absentee links still work');

$presets = Db::all('SELECT * FROM saved_lists WHERE workspace_id = 1 ORDER BY sort_order');
check(count($presets) === 10 && count(Lists::all()) === 10, '10 starter lists (Home Detroit workspace)');
$bad = [];
foreach ($presets as $l) {
    try {
        Lists::count($l);
    } catch (\Throwable $e) {
        $bad[] = $l['name'] . ': ' . $e->getMessage();
    }
}
check(!$bad, 'every starter list runs' . ($bad ? ': ' . implode('; ', $bad) : ''));
check(Lists::recount() === (int)Db::val('SELECT COUNT(*) FROM saved_lists') && (int)Db::val('SELECT COUNT(*) FROM saved_lists WHERE last_count IS NULL') === 0, 'recount fills counts (both workspaces)');
$f = LeadQuery::filters(['all' => ['landlord'], 'any' => ['blight', 'fire'], 'none' => ['entity'], 'stack' => 2, 'min' => 0]);
check(LeadQuery::filters((static function (string $q) { parse_str($q, $o); return $o; })(Lists::query($f))) == $f, 'saved query round-trips');
echo 'list sizes: ' . implode(', ', array_map(static fn($l) => $l['name'] . '=' . Db::val('SELECT last_count FROM saved_lists WHERE id = ?', [$l['id']]), $presets)) . PHP_EOL;

// ---------------------------------------------------------------- select all, auto min score, motivator counts
check(LeadQuery::filters([])['min'] === 50 && LeadQuery::filters(['m' => ['fire' => 'all']])['min'] === 0
    && LeadQuery::filters(['stack' => 3])['min'] === 0 && LeadQuery::filters(['m' => ['fire' => 'all'], 'min' => '40'])['min'] === 40,
    'min score: 50 by default, 0 with motivators, explicit value wins');
$q = http_build_query(['all' => ['landlord'], 'any' => ['blight', 'fire'], 'view' => 'all', 'status' => 'any']);
check(LeadQuery::bulkIds(['scope' => 'all', 'query' => $q], $admin, 100) === ['T-RENT-BAD.'], 'select all matching resolves the filter (auto min 0)');
check(LeadQuery::bulkIds(['scope' => 'selected', 'ids' => ['a', 'b', 'a']], $admin, 1) === ['a'], 'ticked ids are de-duplicated and limited');
check(LeadQuery::bulkIds(['scope' => 'all', 'query' => $q], $admin, 100, 'p.traced_at IS NULL') === ['T-RENT-BAD.'], 'extra condition (untraced) applies');
$mcounts = Lists::countMotivators();
check(($mcounts['fire'] ?? 0) >= 1 && ($mcounts['high_equity'] ?? -1) === 0 && Lists::motivatorCounts()['at'] !== null, 'motivator counts computed and stored');

// ---------------------------------------------------------------- suggested searches
$sugBad = [];
foreach (\Leads\Suggestions::all() as $key => $s) {
    parse_str(\Leads\Suggestions::url($key), $in);
    $f = LeadQuery::filters($in);
    foreach (['all', 'any', 'none'] as $k) {
        if (array_diff($s['query'][$k] ?? [], $f[$k])) {
            $sugBad[] = "$key: unknown motivator in $k";
        }
    }
    if (!isset(\Leads\Suggestions::GROUPS[$s['group']])) {
        $sugBad[] = "$key: unknown group";
    }
}
check(!$sugBad, 'every suggested search uses valid motivators and groups' . ($sugBad ? ': ' . implode('; ', $sugBad) : ''));
$sc = \Leads\Suggestions::countAll();
check(count($sc) === count(\Leads\Suggestions::all()) && ($sc['fire'] ?? 0) === 0 && ($sc['stacked3'] ?? 0) >= 1, 'suggested searches all run and count (fire excludes the company-owned fixture)');
check(LeadQuery::filters(['stack' => 1])['stack'] === 1, 'stack 1+ is allowed');
echo 'suggestion counts: ' . json_encode($sc) . PHP_EOL;

// ---------------------------------------------------------------- SMS export
$addContact = static function (string $pid, string $first, string $last, array $phones) use ($now): void {
    Db::run("INSERT INTO contacts (parcel_id, dm_person_id, full_name, first_name, last_name, contact_type, created_at) VALUES (?, ?, ?, ?, ?, 'owner', ?)",
        [$pid, 'dm-' . $pid, strtoupper("$first $last"), strtoupper($first), strtoupper($last), $now]);
    $cid = (int)Db::pdo()->lastInsertId();
    foreach ($phones as [$num, $type, $dnc]) {
        Db::run('INSERT INTO phones (contact_id, number, phone_type, is_dnc, confidence) VALUES (?, ?, ?, ?, 90)', [$cid, $num, $type, $dnc]);
    }
};
$addContact('T-RENT-BAD.', 'Mary', 'Jones', [['3135550001', 'wireless', 0], ['3135550002', 'wireless', 1], ['3135550003', 'landline', 0], ['3135550004', 'wireless', 0]]);
$addContact('T-ESTATE.', 'Mary', 'Jones', [['3135550001', 'wireless', 0]]); // same person, second property
Db::run("INSERT INTO opt_outs (value, kind, created_at) VALUES ('3135550004', 'phone', UTC_TIMESTAMP())");
Pipeline::update('T-RENT-BAD.', 'contacted', 'Replied YES to text, wants 60k, call after 5pm', $admin);
$fx = LeadQuery::filters(['view' => 'all', 'status' => 'any', 'min' => 0, 'q' => 'TEST T-']);
[$smsRows] = \Leads\Exports::smsRows($fx, $admin, 'https://leads.test');
check(array_column($smsRows, 'phone') === ['3135550001'], 'SMS export: only mobile, not DNC, not opted out, each number once');
check(array_slice(\Leads\Exports::SMS_COLUMNS, 0, 4) === ['first_name', 'last_name', 'phone', 'address'], 'SMS columns start with first_name, last_name, phone, address');
check(($smsRows[0]['first_name'] ?? '') === 'Mary' && ($smsRows[0]['last_name'] ?? '') === 'Jones' && stripos((string)($smsRows[0]['other_properties'] ?? ''), 'TEST') !== false, 'SMS row: proper-case name, other property listed');
Db::run("UPDATE properties SET dm_matched = 1, dm_estimated_value = 85000, dm_equity_pct = 72, dm_loan_balance = 0, dm_beds = 3, dm_baths = 1.5, dm_sqft = 1100, dm_owner_occupied = 0 WHERE parcel_id IN ('T-RENT-BAD.', 'T-ESTATE.')");
[$smsRows] = \Leads\Exports::smsRows($fx, $admin, 'https://leads.test');
$r0 = $smsRows[0] ?? [];
check(($r0['est_value'] ?? '') === '85000' && ($r0['equity_pct'] ?? '') === '72' && ($r0['beds'] ?? '') === '3.0' && ($r0['owner_occupied'] ?? '') === 'no'
    && ($r0['absentee'] ?? '') === 'yes' && str_contains((string)($r0['motivators'] ?? ''), 'Equity 50%+') && str_starts_with((string)($r0['lead_url'] ?? ''), 'https://leads.test/lead?id='),
    'SMS row carries DealMachine property data, motivators and the lead link: ' . json_encode(array_intersect_key($r0, array_flip(['est_value', 'equity_pct', 'beds', 'owner_occupied', 'absentee']))));
check(count(array_diff(\Leads\Exports::SMS_COLUMNS, array_keys($r0))) === 0, 'every SMS column is filled from the row');
check(\Leads\Exports::fullAddress(['address' => '7296 FENTON ST', 'municipality' => 'DEARBORN HEIGHTS', 'zip' => '48127-1626']) === '7296 Fenton St, Dearborn Heights, MI 48127'
    && \Leads\Exports::fullAddress(['address' => '100 W SEVEN MILE', 'municipality' => 'WAYNE COUNTY', 'zip' => null]) === '100 W Seven Mile, MI', 'SMS address is the full address');
check(preg_match('/^.+, MI( \d{5})?$/', (string)($r0['address'] ?? '')) === 1, 'SMS row address: ' . ($r0['address'] ?? ''));
// DealMachine's street (with St/Ave/Rd) wins over the county's
Db::run("UPDATE properties SET dm_address = '618 Gladstone St', dm_city = 'Detroit', dm_zip = '48202' WHERE parcel_id IN ('T-RENT-BAD.', 'T-ESTATE.')");
[$smsRows] = \Leads\Exports::smsRows($fx, $admin, 'https://leads.test');
check(($smsRows[0]['address'] ?? '') === '618 Gladstone St, Detroit, MI 48202', 'SMS address uses DealMachine street: ' . ($smsRows[0]['address'] ?? ''));
check(\Leads\Exports::fullAddress(['address' => '618 GLADSTONE', 'municipality' => 'DETROIT', 'zip' => '48202', 'dm_address' => '', 'dm_city' => null]) === '618 Gladstone, Detroit, MI 48202', 'empty DealMachine address falls back to the county');
check(isset(\Leads\Jobs::pending()['dm_address_backfill']) === false, 'no address backfill without a DealMachine key');

// ---------------------------------------------------------------- New Podio Seller (no network: fake Podio app)
$fakeApp = ['app_id' => 1, 'space_id' => 9, 'name' => 'Seller Leads', 'fields' => [
    ['id' => 1, 'external_id' => 'seller-contact', 'type' => 'app', 'label' => 'Seller Contact', 'required' => false, 'options' => [], 'multiple' => false, 'apps' => [2]],
    ['id' => 2, 'external_id' => 'lead-manager', 'type' => 'contact', 'label' => 'Lead Manager', 'required' => false, 'options' => [], 'multiple' => false, 'apps' => []],
    ['id' => 3, 'external_id' => 'lead-source', 'type' => 'category', 'label' => ' Lead Source', 'required' => false, 'options' => [['id' => 11, 'text' => 'Other'], ['id' => 12, 'text' => '4Return - County Leads APP']], 'multiple' => false, 'apps' => []],
    ['id' => 4, 'external_id' => 'value', 'type' => 'money', 'label' => 'Property Value (TotalView)', 'required' => false, 'options' => [], 'multiple' => false, 'apps' => []],
    ['id' => 5, 'external_id' => 'beds', 'type' => 'number', 'label' => 'Bedroom count', 'required' => false, 'options' => [], 'multiple' => false, 'apps' => []],
    ['id' => 6, 'external_id' => 'occ', 'type' => 'category', 'label' => 'Is the property currently owner occupied, tenant occupied or vacant?', 'required' => false, 'options' => [['id' => 21, 'text' => 'Tenant'], ['id' => 22, 'text' => 'Vacant']], 'multiple' => false, 'apps' => []],
    ['id' => 7, 'external_id' => 'phone', 'type' => 'phone', 'label' => 'Phone Number', 'required' => false, 'options' => [], 'multiple' => false, 'apps' => []],
    ['id' => 8, 'external_id' => 'came-in', 'type' => 'date', 'label' => 'Date Lead Came In', 'required' => false, 'options' => [], 'multiple' => false, 'apps' => []],
    ['id' => 9, 'external_id' => 'calc', 'type' => 'calculation', 'label' => 'Avg Value (TotalView & Zillow)', 'required' => false, 'options' => [], 'multiple' => false, 'apps' => []],
    ['id' => 10, 'external_id' => 'motivation', 'type' => 'text', 'label' => 'Motivation', 'required' => false, 'options' => [], 'multiple' => false, 'apps' => []],
]];
$lookups = [];
[$pf, $pw] = Podio::fields($fakeApp, [
    'Seller Contact' => 555, 'Lead Manager' => 'Tom ACQ', 'Lead Source' => '4return - county leads app', 'Property Value (TotalView)' => '85000',
    'Bedroom count' => '3', 'Is the property currently owner occupied, tenant occupied or vacant?' => ['Tenant Occupied', 'Tenant'],
    'Phone Number' => '(313) 555-0001', 'Date Lead Came In' => '2026-11-25 10:30', 'Avg Value (TotalView & Zillow)' => '1', 'Motivation' => 'Tax foreclosure',
    'Not A Field' => 'x', 'Years Owned' => '',
], static function (string $kind, array $f, string $name) use (&$lookups) {
    $lookups[] = "$kind:$name";
    return $kind === 'contact' && $name === 'Tom ACQ' ? 777 : null;
});
check(($pf['seller-contact'] ?? null) === [555] && ($pf['lead-manager'] ?? null) === [777] && ($pf['lead-source'] ?? null) === [12], 'Podio: app reference, contact lookup, category by label text (case/spacing ignored)');
check(($pf['value'] ?? null) === ['value' => '85000', 'currency' => 'USD'] && ($pf['beds'] ?? null) === '3' && ($pf['occ'] ?? null) === [21], 'Podio: money, number, category candidate list');
check(($pf['phone'] ?? null) === [['type' => 'mobile', 'value' => '3135550001']] && ($pf['came-in'] ?? null) === ['start' => '2026-11-25 10:30:00'] && ($pf['motivation'] ?? '') === 'Tax foreclosure', 'Podio: phone as mobile (10 digits, no +1), date, text');
check(!isset($pf['calc']) && count($pw) === 2 && str_contains(implode('|', $pw), 'Not A Field') && str_contains(implode('|', $pw), 'Avg Value'), 'Podio: calculated and unknown fields reported, empty skipped: ' . json_encode($pw));

$thread = [
    ['direction' => 'outbound', 'body' => 'Hi Mary, would you sell 618 Gladstone?', 'created_at' => '2026-11-25 14:00:00'],
    ['direction' => 'inbound', 'body' => 'Yes I would!', 'created_at' => '2026-11-25 15:30:00'],
];
$ecid = (int)Db::val("SELECT c.id FROM contacts c JOIN phones ph ON ph.contact_id = c.id WHERE c.parcel_id = 'T-ESTATE.' AND ph.number = '3135550001' LIMIT 1");
Db::run("INSERT INTO emails (contact_id, address, confidence) VALUES (?, 'mary.jones@example.com', 90), (?, 'mj@example.net', 40), (?, 'stop@example.org', 95)", [$ecid, $ecid, $ecid]);
Db::run("INSERT INTO opt_outs (value, kind, created_at) VALUES ('stop@example.org', 'email', UTC_TIMESTAMP())");
$dr = PodioSeller::draft('3135550001', 'T-ESTATE.', '', $thread);
$dd = $dr['draft'];
check(count($dr['choices']) === 2 && $dd['parcel_id'] === 'T-ESTATE.' && $dd['name'] === 'Mary Jones' && $dd['address'] === '618 Gladstone St, Detroit, MI 48202', 'Podio draft: owner with 2 properties, picked one, name and full address: ' . json_encode([$dd['name'], $dd['address']]));
check($dd['reply'] === '"Yes I would!"' &&$dd['lead_came_in'] === date('Y-m-d H:i', strtotime('2026-11-25 15:30:00 UTC')), 'Podio draft: reply comment and date lead came in (Miami time)');
check($dd['value'] === '85000' && $dd['paid_off'] === 'Yes' && $dd['beds'] === '3' && !str_contains($dd['notes'], 'leads.4-return.com') && !str_contains($dd['notes'], 'DealMachine') && str_contains($dd['notes'], 'Est. value $85,000') && $dd['county'] === 'Wayne', 'Podio draft: value, paid off, beds, county; notes without Leads link or DealMachine label');
$ds = PodioSeller::draft('3135550001', 'T-ESTATE.', '', $thread, "\"Well it's 70,000.00 so if I'm not getting that u can stop :octagonal_sign:\"")['draft'];
check($ds['reply'] === "\"Well it's 70,000.00 so if I'm not getting that u can stop :octagonal_sign:\"", 'Podio comment uses the reply from the Slack card when given: ' . $ds['reply']);
check($dd['email'] === 'mary.jones@example.com, mj@example.net', 'Podio draft: traced emails of the seller, best first, opted-out left out: ' . $dd['email']);
$emApp = ['name' => 'Contacts', 'fields' => [['field_id' => 1, 'external_id' => 'e-mail-address', 'type' => 'email', 'label' => 'E-mail Address', 'required' => false, 'multiple' => true, 'options' => [], 'apps' => []]]];
[$ef] = \Leads\Podio::fields($emApp, PodioSeller::contactValues($dd));
check(($ef['e-mail-address'] ?? null) === [['type' => 'other', 'value' => 'mary.jones@example.com'], ['type' => 'other', 'value' => 'mj@example.net']], 'Podio: every email lands in the Contact email field (found by type): ' . json_encode($ef));
Db::run("DELETE FROM opt_outs WHERE value = 'stop@example.org'");
check(PodioSeller::sellerValues($dd, 555)['Seller Contact'] === 555 && PodioSeller::sellerValues($dd, 555)['Property Paid off?'][0] === 'Yes' && PodioSeller::contactValues($dd)['Contact Type'] === 'Seller', 'Podio values for both apps');
$multi = ['id' => 11, 'external_id' => 'list-type', 'type' => 'category', 'label' => 'List Type', 'required' => false, 'multiple' => true, 'apps' => [],
    'options' => [['id' => 31, 'text' => 'Probate'], ['id' => 32, 'text' => 'Tax Default'], ['id' => 33, 'text' => 'Code Violations']]];
$lt = Podio::fields(['name' => 'x', 'fields' => [$multi]], ['List Type' => ['_all' => ['Tax Default', 'Code Violations', 'Sheriff Sales']]])[0];
$lt1 = Podio::fields(['name' => 'x', 'fields' => [['multiple' => false] + $multi]], ['List Type' => ['_all' => ['Tax Default', 'Code Violations']]])[0];
check(($lt['list-type'] ?? null) === [32, 33] && ($lt1['list-type'] ?? null) === [32], 'Podio List Type: every matching option (multi-select) or the first (single)');
check(PodioSeller::yearsBracket(3) === 'Less Than 5' && PodioSeller::yearsBracket(14) === '10 To 15' && PodioSeller::yearsBracket(25) === '20+', 'Years Owned brackets');
check($dd['list_type'] !== '' && !array_diff(array_map('trim', explode(',', $dd['list_type'])), array_merge(array_values(PodioSeller::LIST_TYPES), ['Negative Equity'])), 'draft List Type uses Home Detroit options: ' . $dd['list_type']);
check(PodioSeller::sameStreet('15517 Lauder St, Detroit, MI 48227', '15517 LAUDER') && !PodioSeller::sameStreet('15517 Lauder St', '15519 LAUDER'), 'Slack address matches the county address');
try {
    PodioSeller::create($dd, $admin);
    check(false, 'create without Podio credentials refuses');
} catch (\RuntimeException $e) {
    check(str_contains($e->getMessage(), 'PODIO_CLIENT_ID'), 'create without Podio credentials refuses');
}
// ---------------------------------------------------------------- Campaigns (every SMS export is a saved batch)
$texted = static fn(array $in): int => (int)Db::val('SELECT COUNT(*) FROM properties p WHERE ' . LeadQuery::where(LeadQuery::filters($in + ['view' => 'all', 'status' => 'any', 'min' => 0, 'q' => 'TEST T-']))[0],
    LeadQuery::where(LeadQuery::filters($in + ['view' => 'all', 'status' => 'any', 'min' => 0, 'q' => 'TEST T-']))[1]);
$neverBefore = $texted(['texted' => 'never']);
check($texted(['traced' => 'ready']) === 2 && $neverBefore >= 2 && $texted(['texted' => 'any']) === 0, 'before any campaign: both Mary Jones properties are traced and not texted');
$pv = Campaigns::preview($fx, $admin, 'https://leads.test');
check($pv['new_numbers'] === 1 && $pv['texted_numbers'] === 0, 'campaign preview: 1 new number, none texted: ' . json_encode($pv));
$camp = Campaigns::create($fx, $admin, '', 'Hot leads: individuals, houses (score 70+)', false, 'https://leads.test');
check($camp['numbers'] === 1 && $camp['properties'] === 1 && str_starts_with((string)Campaigns::find($camp['id'])['name'], 'Hot leads: individuals, houses (score 70+) · '), 'campaign created with a default name: ' . json_encode($camp));
check((int)Db::val('SELECT COUNT(*) FROM campaign_numbers WHERE campaign_id = ?', [$camp['id']]) === 2, "one text covers the owner's other property too (both parcels recorded)");
check(\Leads\Exports::smsRows($fx, $admin, 'https://leads.test', 20000, true)[0] === [] && count(\Leads\Exports::smsRows($fx, $admin, 'https://leads.test')[0]) === 1, 'a texted number is left out of the next campaign unless "include texted" is ticked');
$again = Campaigns::create($fx, $admin, 'Follow-up', 'x', false, 'https://leads.test');
check($again['numbers'] === 0, 'second campaign without follow-up has no numbers');
Db::run('DELETE FROM campaigns WHERE id = ?', [$again['id']]);
check($texted(['texted' => 'any']) === 2 && $texted(['texted' => (string)$camp['id']]) === 2 && $texted(['texted' => 'never']) === $neverBefore - 2 && $texted(['traced' => 'ready']) === 0, 'Texted filters: any / this campaign / never; traced-not-texted is now empty');
check(count(Campaigns::rows($camp['id'], $admin, 'https://leads.test')) === 1 && count(Campaigns::leads($camp['id'])) === 2, 'campaign CSV re-download and its lead list');
check((Campaigns::forPhones(['3135550001', '3135559999'])['3135550001']['id'] ?? 0) === $camp['id'] && count(Campaigns::forPhones(['3135550001', '3135559999'])) === 1, 'lead page shows which campaign a number was texted in');
check(str_contains(PodioSeller::draft('3135550001', null, '', [])['draft']['notes'], 'SMS campaign: Hot leads: individuals, houses (score 70+)'), 'Podio notes name the SMS campaign');
check(\Leads\Lists::describe(LeadQuery::filters(['texted' => 'never', 'traced' => 'ready'])) === 'Score 50+ · Traced, not texted yet · Not in a campaign yet' && LeadQuery::filters(['texted' => 'x1', 'view' => 'all'])['texted'] === '', 'texted filter is described and validated');
// pulling new leads hides leads already in a campaign by default; pipeline/delivered/all views don't
check(LeadQuery::filters([])['texted'] === 'never' && LeadQuery::filters(['texted' => ''])['texted'] === 'never' && LeadQuery::filters(['status' => 'contacted'])['texted'] === ''
    && LeadQuery::filters(['view' => 'delivered'])['texted'] === '' && LeadQuery::filters(['texted' => 'all'])['texted'] === 'all', 'campaign filter defaults: hide in the open working pool only');
check(\Leads\Lists::query(LeadQuery::filters([])) === '' && \Leads\Lists::query(LeadQuery::filters(['texted' => 'all'])) === 'texted=all'
    && \Leads\Lists::query(LeadQuery::filters(['texted' => 'never', 'status' => 'contacted'])) === 'texted=never&status=contacted', 'campaign filter round-trips through saved-list queries');
check($texted(['texted' => 'all']) === $texted([]), '"Show them too" applies no campaign filter');
// a property whose owner's number was texted (about another property) counts as in a campaign
$cnRows = Db::all('SELECT campaign_id, phone, parcel_id FROM campaign_numbers WHERE campaign_id = ? ORDER BY parcel_id', [$camp['id']]);
Db::run('DELETE FROM campaign_numbers WHERE campaign_id = ? AND parcel_id = ?', [$camp['id'], $cnRows[1]['parcel_id']]);
check($texted(['texted' => 'never']) === $neverBefore - 2, "owner's texted number hides their other property too (" . $texted(['texted' => 'never']) . ' vs ' . ($neverBefore - 2) . ')');
Db::run('INSERT INTO campaign_numbers (campaign_id, phone, parcel_id) VALUES (?, ?, ?)', [$cnRows[1]['campaign_id'], $cnRows[1]['phone'], $cnRows[1]['parcel_id']]);
// back-fill from the old export log (migration 008)
Db::run("INSERT INTO sms_export_log (phone, parcel_id, list_name, exported_at) VALUES ('3135557777', 'T-ESTATE.', 'Old list', '2026-11-25 20:00:00')");
$mig = array_slice(array_values(array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", (string)preg_replace('/^\s*--.*$/m', '', (string)file_get_contents(LEADS_ROOT . '/migrations/008_campaigns.sql'))))))), -2);
foreach ($mig as $stmt) {
    Db::pdo()->exec($stmt);
}
$old = Db::one("SELECT * FROM campaigns WHERE name = 'SMS exports before Campaigns'");
check($old && (int)$old['numbers'] === 1 && $old['created_at'] === '2026-11-25 20:00:00' && (int)Db::val('SELECT COUNT(*) FROM campaign_numbers WHERE campaign_id = ?', [$old['id']]) === 1, 'earlier SMS exports become the first campaign');
Db::run('DELETE FROM campaign_numbers WHERE campaign_id = ?', [$old['id']]);
Db::run('DELETE FROM campaigns WHERE id = ?', [$old['id']]);
Db::run('DELETE FROM sms_export_log');
file_put_contents(LEADS_ROOT . '/storage/cache/smoke_campaign.txt', (string)$camp['id']);
// the HTTP checks run the cron, whose live Detroit parcel sync would exclude these made-up parcels ("not in the parcel file")
Db::run("UPDATE properties SET parcel_synced_at = UTC_TIMESTAMP() WHERE parcel_id LIKE 'T-%'");
Db::run("INSERT INTO podio_pushes (parcel_id, phone, seller_url, created_at) VALUES ('T-ESTATE.', '3135550001', 'https://podio.com/x', UTC_TIMESTAMP())");
[$smsRows] = \Leads\Exports::smsRows($fx, $admin, 'https://leads.test');
check($smsRows === [] && PodioSeller::draft('3135550001')['pushed'] !== null, 'a number sent to Podio leaves future SMS exports and shows as already sent');
Db::run("DELETE FROM podio_pushes");

// ---------------------------------------------------------------- Draft campaigns (fill from lists, trace, send once)
$freshQ = LeadQuery::where(LeadQuery::filters(['view' => 'all', 'status' => 'any', 'min' => 0, 'q' => 'TEST T-', 'texted' => 'never']));
$fresh = (string)Db::val("SELECT p.parcel_id FROM properties p WHERE {$freshQ[0]} AND p.parcel_id NOT IN (SELECT parcel_id FROM contacts) ORDER BY p.parcel_id LIMIT 1", $freshQ[1]);
check($fresh !== '', 'a test lead not in any campaign for the draft tests');
$neverD = $texted(['texted' => 'never']);
$dId = Campaigns::createDraft('', 'Stacked distress (3+)', $admin);
$dc = Campaigns::find($dId);
check($dc['status'] === 'draft' && str_starts_with((string)$dc['name'], 'Stacked distress (3+) · ') && in_array($dId, array_map('intval', array_column(Campaigns::drafts(), 'id')), true), 'new draft with a default name, listed as a draft');
$a1 = Campaigns::add($dId, [$fresh, 'T-ESTATE.'], $admin);
$a2 = Campaigns::add($dId, [$fresh], $admin);
check($a1 === ['added' => 1, 'here' => 0, 'elsewhere' => 1] && $a2 === ['added' => 0, 'here' => 1, 'elsewhere' => 0], 'add to draft: leads already texted are left out, repeats counted: ' . json_encode([$a1, $a2]));
check($texted(['texted' => 'never']) === $neverD - 1 && $texted(['texted' => (string)$dId]) === 1, 'a lead in a draft is hidden from new pulls and shows under its campaign');
$c0 = Campaigns::draftCounts($dId, $admin, 'https://leads.test');
check($c0['leads'] === 1 && $c0['ready_numbers'] === 0 && $c0['ready_leads'] === 0, 'draft counts before tracing: ' . json_encode($c0));
check(Campaigns::send($dId, $admin, 'https://leads.test')['numbers'] === 0 && Campaigns::find($dId)['status'] === 'draft', 'a draft with nothing to text stays a draft');
check(Campaigns::removeUntextable($dId) === 0 && Campaigns::draftCounts($dId, $admin, 'https://leads.test')['leads'] === 1, '"Remove non-textable" keeps leads not traced yet');
// "traced": a new owner mobile for the fresh lead
$addContact($fresh, 'Pat', 'Doe', [['3135550077', 'wireless', 0], ['3135550078', 'landline', 0]]);
Db::run('UPDATE properties SET traced_at = UTC_TIMESTAMP(), dm_matched = 1 WHERE parcel_id = ?', [$fresh]);
$c1 = Campaigns::draftCounts($dId, $admin, 'https://leads.test');
check($c1['ready_leads'] === 1 && $c1['ready_numbers'] === 1 && $c1['untraced'] === 0 && $c1['no_mobile'] === 0 && Campaigns::untraced($dId) === [], 'draft counts after tracing: ' . json_encode($c1));
check(str_contains(\Leads\SkipTrace::plainMessage(['submitted' => 1, 'matched' => 1, 'credits' => 2, 'message' => ''], 3, [$fresh]), 'sent 1 of 3 leads to DealMachine: 1 matched, 1 textable mobile, 2 credits. 2 were traced in the last 90 days (skipped, free).'), 'skip trace result in plain words');
$sent = Campaigns::send($dId, $admin, 'https://leads.test');
check($sent['numbers'] === 1 && $sent['properties'] === 1 && Campaigns::find($dId)['sms_mode'] === 'csv' && Campaigns::find($dId)['status'] === 'sent' && Campaigns::find($dId)['sent_at'] !== null
    && count(Campaigns::rows($dId, $admin, 'https://leads.test')) === 1, 'sending a draft records its numbers, marks it sent, CSV has the row: ' . json_encode($sent));
check(Campaigns::deleteDraft($dId) === false && Campaigns::add($dId, [], $admin)['added'] === 0, 'a sent campaign cannot be deleted as a draft');
$d2 = Campaigns::createDraft('Throwaway', 'x', $admin);
Campaigns::add($d2, ['T-RENT-BAD.', $fresh], $admin);
check((int)Db::val('SELECT COUNT(*) FROM campaign_leads WHERE campaign_id = ?', [$d2]) === 0, 'leads in a sent campaign are not added to another draft');
// the fresh lead is traced and its only mobile was texted: not textable any more
Db::run("INSERT INTO campaign_leads (campaign_id, parcel_id, added_at) VALUES (?, ?, UTC_TIMESTAMP())", [$d2, $fresh]);
$rmU = Campaigns::removeUntextable($d2);
check($rmU === 1 && (int)Db::val('SELECT COUNT(*) FROM campaign_leads WHERE campaign_id = ?', [$d2]) === 0 && Campaigns::removeUntextable($dId) === 0,
    '"Remove non-textable" drops traced leads without a textable mobile, never touches a sent campaign: ' . $rmU);
Db::run("INSERT INTO campaign_leads (campaign_id, parcel_id, added_at) VALUES (?, 'T-RENT-BAD.', UTC_TIMESTAMP())", [$d2]);
Campaigns::remove($d2, 'T-RENT-BAD.');
check((int)Db::val('SELECT COUNT(*) FROM campaign_leads WHERE campaign_id = ?', [$d2]) === 0 && Campaigns::deleteDraft($d2) && !Campaigns::find($d2), 'remove a lead from a draft; delete a draft');
file_put_contents(LEADS_ROOT . '/storage/cache/smoke_draft_lead.txt', $fresh);

// ---------------------------------------------------------------- Macomb county list
// real Macomb BSA ids (from the Dec 2025 notice); tests/sources_live.php syncs their owners from the county layer
$mfile = LEADS_ROOT . '/data/treasurer/macomb_forfeited_2099.csv';
file_put_contents($mfile, "parcel_id,address,municipality,interested_parties,list_year,amount_owed\n"
    . "01-13-21-202-024,26673 LAWRENCE,CENTER LINE,26673 LAWRENCE AVE CENTER LINE LLC,2099,22832.28\n"
    . "01-13-21-202-025,26641 LAWRENCE,CENTER LINE,FRANKLIN EUPHEMIA; THE HUNTINGTON NATIONAL BANK,2099,\"10,736.83\"\n"
    . "01-13-21-202-026,LAWRENCE,CENTER LINE,SOMEONE,2099,2619.06\n");
try {
    check(Treasurer::import() === 3, 'Macomb CSV imports (3 rows)');
} finally {
    @unlink($mfile);
}
$mp = Db::one("SELECT * FROM properties WHERE parcel_id = '01-13-21-202-025'");
check($mp && $mp['county'] === 'MACOMB' && $mp['apn'] === '13-21-202-025' && $mp['municipality'] === 'CENTER LINE', 'Macomb property: county, DealMachine APN without community prefix, city');
check((float)Db::val("SELECT amount FROM signals WHERE parcel_id = '01-13-21-202-025' AND type = 'tax_forfeiture'") === 10736.83, 'amount owed stored ("10,736.83")');
check((int)Db::val("SELECT COUNT(*) FROM properties WHERE county = 'WAYNE'") === (int)Db::val("SELECT COUNT(*) FROM properties WHERE county <> 'MACOMB'"), 'existing properties default to Wayne');
while (Scoring::rescore(5000) > 0) {
}
$ms = Db::all("SELECT parcel_id, type, source_ref, event_date, amount FROM signals WHERE parcel_id = '01-13-21-202-025' AND active = 1");
check(in_array('tax_big', Motivators::evaluate($mp, $ms), true) && in_array('tax_pending', Motivators::evaluate($mp, $ms), true), 'owes $5k+ and pending (2099 list)');
$owedMax = number_format((float)Db::val("SELECT MAX(amount) FROM signals WHERE parcel_id = '01-13-21-202-025' AND type = 'tax_forfeiture' AND active = 1"));
check(str_contains((string)Db::val("SELECT score_reasons FROM properties WHERE parcel_id = '01-13-21-202-025'"), 'Owes $' . $owedMax . ' in back taxes'), 'score explains the amount owed (the largest list amount, $' . $owedMax . '; the real yearly lists in data/ add later years)');
$mq = static fn(array $in) => array_column(Db::all('SELECT p.parcel_id FROM properties p WHERE ' . LeadQuery::where(LeadQuery::filters($in + ['view' => 'all', 'status' => 'any']))[0] . ' ORDER BY p.parcel_id', LeadQuery::where(LeadQuery::filters($in + ['view' => 'all', 'status' => 'any']))[1]), 'parcel_id');
// the real 2026 Macomb list is also loaded, so check the fixtures by inclusion
$fxIds = ['01-13-21-202-024', '01-13-21-202-025', '01-13-21-202-026'];
$macomb = $mq(['county' => 'macomb', 'min' => 0]);
check(!array_diff($fxIds, $macomb) && (int)Db::val("SELECT COUNT(*) FROM properties WHERE county = 'MACOMB'") === count($macomb) + (int)Db::val("SELECT COUNT(*) FROM properties WHERE county = 'MACOMB' AND is_excluded = 1"), 'county filter (' . count($macomb) . ' Macomb leads)');
$bigs = array_intersect($fxIds, $mq(['county' => 'MACOMB', 'm' => ['tax_big' => 'all']]));
check(array_values($bigs) === ['01-13-21-202-024', '01-13-21-202-025'], '"owes $5k+" motivator');
[$sqlBig, $argsBig] = Motivators::sql('tax_big');
check((int)Db::val("SELECT COUNT(*) FROM properties p WHERE p.county = 'WAYNE' AND ($sqlBig)", $argsBig) === 0, 'Wayne lists have no amounts, so never "owes $5k+"');
check(\Leads\Sources\MacombParcels::propertyClass('V-R1') === 'RESIDENTIAL (zoning V-R1)' && str_starts_with((string)\Leads\Sources\MacombParcels::propertyClass('M-1'), 'COMMERCIAL')
    && \Leads\Sources\MacombParcels::community('SAINT CLAIR SHORES') === 'ST CLAIR SHORES', 'Macomb zoning and community names normalized');

// ---------------------------------------------------------------- Workspaces: Kortwin Properties (TX), Tarrant tax roll
$wsAll = Workspace::all();
check(count($wsAll) === 2 && $wsAll[2]['state'] === 'TX' && in_array('TARRANT', $wsAll[2]['counties'], true) && Workspace::current() === 1
    && Workspace::forCounty('tarrant') === 2 && Workspace::forCounty('WAYNE') === 1, 'workspaces: Home Detroit (MI) and Kortwin Properties (TX)');
check((int)Db::val("SELECT COUNT(*) FROM clients WHERE name = 'Kortwin Properties'") === 1, 'Kortwin is a client');
$txLists = Lists::all(2);
$txBad = [];
foreach ($txLists as $l) {
    try {
        Lists::count($l);
        if (Lists::filters($l)['ws'] !== 2) {
            $txBad[] = $l['name'] . ': wrong workspace';
        }
    } catch (\Throwable $e) {
        $txBad[] = $l['name'] . ': ' . $e->getMessage();
    }
}
check(count($txLists) === 10 && !$txBad, '10 Kortwin starter lists, all run in the TX workspace' . ($txBad ? ': ' . implode('; ', $txBad) : ''));
check(isset(Motivators::forState('TX')['tx_tax_suit']) && !isset(Motivators::forState('TX')['blight']) && isset(Motivators::forState('TX')['absentee'])
    && !isset(Motivators::forState('MI')['tx_tax_suit']) && isset(Motivators::forState('MI')['blight']), 'picker shows each state its own motivators');
$txSug = [];
foreach (\Leads\Suggestions::all('TX') as $key => $s) {
    foreach (['all', 'any', 'none'] as $k) {
        if (array_diff($s['query'][$k] ?? [], array_keys(Motivators::forState('TX')))) {
            $txSug[] = $key;
        }
    }
}
check(!$txSug && count(\Leads\Suggestions::all('TX')) >= 10, 'Texas suggested searches use Texas motivators' . ($txSug ? ': ' . implode(', ', $txSug) : ''));

$tfile = LEADS_ROOT . '/storage/cache/tarrant_test.csv';
$tcols = 'account,tad_account,sptb,address,owner1,owner2,mail_address,mail_city,mail_state,mail_zip,exemptions,year_built,sqft,deed_date,land_value,impr_value,delinquent_due,delinquent_years,first_year,lawsuit_number,lawsuit_filed,judgment_date,bankruptcy_filed,homestead,over65,roll_date';
file_put_contents($tfile, $tcols . "\n"
    . "T0000000001,T0000001,A,313 N HARDING ST,GARCIA MARIA,,313 N HARDING ST,FORT WORTH,TX,76102,1-3,1950,1200,1990-06-01,15848,45042,6404.89,4,2022,D50187-25,2025-12-09,2026-06-01,,1,1,2026-11-25\n"
    . "T0000000002,T0000002,M1,1206 E PEACH ST,SMITH JOHN,,PO BOX 161961,PHOENIX,AZ,85001,,,,2001-07-11,11512,0,872.01,1,2025,,,,,0,0,2026-11-25\n"
    . "T0000000003,T0000003,A,99 OAK ST,OAK ST LAND TRUST,,PO BOX 1,ARLINGTON,TX,76001,,,,2016-07-11,40000,50000,1500.00,2,2024,,,,,0,0,2026-11-25\n");
try {
    check(TarrantTaxRoll::import(10000, $tfile) === 3 && TarrantTaxRoll::import(10000, $tfile) === 0, 'Tarrant CSV imports (3 rows), then skips the same file');
} finally {
    @unlink($tfile);
}
$t1 = Db::one("SELECT * FROM properties WHERE parcel_id = 'TX-TAR-T0000000001'");
$t2 = Db::one("SELECT * FROM properties WHERE parcel_id = 'TX-TAR-T0000000002'");
check($t1 && (int)$t1['workspace_id'] === 2 && $t1['county'] === 'TARRANT' && $t1['apn'] === 'T0000001' && $t1['municipality'] === 'FORT WORTH' && $t1['zip'] === '76102'
    && (int)$t1['is_absentee'] === 0, 'Tarrant property: Kortwin workspace, TAD account as APN, owner-occupied gets the city/zip');
check($t2 && (int)$t2['is_absentee'] === 1 && (int)$t2['is_out_of_state'] === 1 && $t2['municipality'] === 'TARRANT COUNTY' && str_contains((string)$t2['property_class'], 'VACANT')
    && (int)Db::val("SELECT is_entity FROM properties WHERE parcel_id = 'TX-TAR-T0000000003'") === 1, 'absentee, out-of-state, vacant mobile home lot, trust owner');
while (Scoring::rescore(5000) > 0) {
}
$t1 = Db::one("SELECT * FROM properties WHERE parcel_id = 'TX-TAR-T0000000001'");
$t1m = Motivators::evaluate($t1, Db::all("SELECT parcel_id, type, source_ref, event_date, amount, item_count FROM signals WHERE parcel_id = 'TX-TAR-T0000000001' AND active = 1"));
check(!array_diff(['tx_tax_delinquent', 'tx_tax_years3', 'tx_tax_big', 'tx_tax_suit', 'tx_tax_judgment', 'senior', 'individual'], $t1m), 'Tarrant motivators: delinquent 3+ years, $5k+, suit, judgment, 65+: ' . implode(',', $t1m));
check((int)$t1['score'] >= 70 && str_contains((string)$t1['score_reasons'], 'Tax lawsuit filed 2025-12-09') && str_contains((string)$t1['score_reasons'], 'Tax judgment'), 'Tarrant scoring: ' . $t1['score'] . ' ' . $t1['score_reasons']);
$txIds = ['TX-TAR-T0000000001', 'TX-TAR-T0000000002', 'TX-TAR-T0000000003'];
$wq = static function (array $in) use ($txIds): array {
    [$w, $p] = LeadQuery::where(LeadQuery::filters($in + ['view' => 'all', 'status' => 'any', 'min' => 0]));
    return array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE $w AND p.parcel_id IN ('" . implode("','", $txIds) . "') ORDER BY p.parcel_id", $p), 'parcel_id');
};
check($wq([]) === [] && $wq(['ws' => 2]) === $txIds && $wq(['ws' => 2, 'm' => ['tx_tax_suit' => 'all']]) === ['TX-TAR-T0000000001']
    && $wq(['ws' => 2, 'county' => 'TARRANT', 'm' => ['absentee' => 'all', 'entity' => 'none']]) === ['TX-TAR-T0000000002'], 'Texas leads only show in the Kortwin workspace; TX motivators and county filter work');
check(str_ends_with(\Leads\Exports::fullAddress($t1), 'Fort Worth, TX 76102') && str_ends_with(\Leads\Exports::fullAddress(['address' => '1 MAIN ST', 'municipality' => 'DETROIT', 'zip' => '48201']), ', MI 48201'), 'addresses carry the workspace state');
$_SESSION['ws'] = 2;
$kd = Campaigns::createDraft('Kortwin test', 'x', $admin);
check((int)Db::val('SELECT workspace_id FROM campaigns WHERE id = ?', [$kd]) === 2 && Campaigns::add($kd, $txIds, $admin)['added'] === 3
    && Campaigns::draftCounts($kd, $admin, 'https://leads.test')['leads'] === 3 && in_array($kd, array_map('intval', array_column(Campaigns::all(), 'id')), true), 'a Kortwin campaign draft holds Texas leads');
$_SESSION['ws'] = 1;
check(!in_array($kd, array_map('intval', array_column(Campaigns::all(), 'id')), true) && !in_array($kd, array_map('intval', array_column(Campaigns::drafts(), 'id')), true), 'Home Detroit does not see Kortwin campaigns');
Campaigns::deleteDraft($kd);
// Dallas tax roll: same importer, property city/zip given by the appraisal district (absentee owner too)
$dfile = LEADS_ROOT . '/storage/cache/dallas_test.csv';
file_put_contents($dfile, $tcols . ",city,zip\n"
    . "D0000000000000001,D0000000000000001,A20,11412 ELAM CIR,FRIENDS PROPERTIES LLC,,13111 N CENTRAL EXPY STE 150,DALLAS,TX,75243,,1953,1100,2018-05-23,20000,60000,12361.49,4,2022,TX-26-00498,2026-01-01,,,0,0,2026-11-30,BALCH SPRINGS,75180\n");
try {
    check(\Leads\Sources\DallasTaxRoll::import(12000, $dfile) === 1, 'Dallas CSV imports');
} finally {
    @unlink($dfile);
}
$d1 = Db::one("SELECT * FROM properties WHERE parcel_id = 'TX-DAL-D0000000000000001'");
check($d1 && (int)$d1['workspace_id'] === 2 && $d1['county'] === 'DALLAS' && $d1['municipality'] === 'BALCH SPRINGS' && $d1['zip'] === '75180'
    && (int)$d1['is_absentee'] === 1 && (int)$d1['is_entity'] === 1 && str_contains((string)$d1['property_class'], 'MOBILE HOME')
    && (int)Db::val("SELECT COUNT(*) FROM signals WHERE parcel_id = 'TX-DAL-D0000000000000001' AND source = 'Dallas County Tax Office' AND type IN ('tax_delinquent', 'tax_suit') AND active = 1") === 2
    && Db::setting('dallas_roll_date') === '2026-11-30', 'Dallas property: Kortwin, property city/zip from DCAD, absentee LLC, delinquent + suit signals');
$dq = static function (array $in): array {
    [$w, $p] = LeadQuery::where(LeadQuery::filters($in + ['view' => 'all', 'status' => 'any', 'min' => 0]));
    return array_column(Db::all("SELECT p.parcel_id FROM properties p WHERE $w AND p.parcel_id LIKE 'TX-%'", $p), 'parcel_id');
};
check($dq(['ws' => 2, 'county' => 'DALLAS']) === ['TX-DAL-D0000000000000001'] && !in_array('TX-DAL-D0000000000000001', $dq(['ws' => 1]), true), 'Dallas leads show in Kortwin with the county filter');
// all-digit APNs (Tarrant) turn into ints as array keys; DealMachine needs strings
$apnMap = ['12345678' => 'TX-TAR-1', '00042' => 'x'];
$apnBody = json_encode(\Leads\DealMachine::apnPayload(array_keys($apnMap), 'owners', '48439'));
check(str_contains($apnBody, '"apn":"12345678"') && str_contains($apnBody, '"apn":"00042"'), 'DealMachine APNs are sent as strings: ' . $apnBody);
// off-market filter: DealMachine's market status / MLS price marks a lead listed for sale
check(\Leads\DealMachine::isListed(['market_status' => 'Off Market']) === false && \Leads\DealMachine::isListed(['market_status' => 'Active']) === true
    && \Leads\DealMachine::isListed(['market_status' => null, 'mls_current_listing_price' => 150000]) === true && \Leads\DealMachine::isListed(['estimated_value' => 1]) === null
    && str_contains($apnBody, '"fields":["market_status"'), 'listed for sale: Active or a listing price; Off Market is fine; market fields asked on every lookup');
// a new roll without account 2: its signals close
$tfile2 = LEADS_ROOT . '/storage/cache/tarrant_test2.csv';
file_put_contents($tfile2, $tcols . "\nT0000000001,T0000001,A,313 N HARDING ST,GARCIA MARIA,,313 N HARDING ST,FORT WORTH,TX,76102,1-3,1950,1200,1990-06-01,15848,45042,6404.89,4,2022,D50187-25,2025-12-09,2026-06-01,,1,1,2026-12-02\n");
sleep(1);
try {
    TarrantTaxRoll::import(10000, $tfile2);
} finally {
    @unlink($tfile2);
}
check((int)Db::val("SELECT COUNT(*) FROM signals WHERE parcel_id = 'TX-TAR-T0000000002' AND active = 1") === 0
    && (int)Db::val("SELECT COUNT(*) FROM signals WHERE parcel_id = 'TX-TAR-T0000000001' AND active = 1") === 4
    && (int)Db::val("SELECT COUNT(*) FROM signals WHERE parcel_id = 'TX-DAL-D0000000000000001' AND active = 1") === 2, 'a newer roll closes accounts that are no longer delinquent (that county only)');
Db::run("DELETE FROM signals WHERE parcel_id LIKE 'TX-TAR-T%' OR parcel_id LIKE 'TX-DAL-D%'");
Db::run("DELETE FROM properties WHERE parcel_id LIKE 'TX-TAR-T%' OR parcel_id LIKE 'TX-DAL-D%'");
Db::run("DELETE FROM settings WHERE `key` IN ('tarrant_file', 'tarrant_import_started', 'tarrant_roll_date', 'dallas_file', 'dallas_import_started', 'dallas_roll_date')");

// per-workspace environment: Home Detroit keeps its plain setting keys, other workspaces get their own
\Leads\Workspace::setSetting(2, 'sms_enabled', '1');
check(\Leads\Workspace::key(1, 'sms_auto') === 'sms_auto' && \Leads\Workspace::key(2, 'sms_auto') === 'ws2.sms_auto'
    && \Leads\Db::setting('ws2.sms_enabled') === '1' && \Leads\Workspace::texts(1) && !\Leads\Workspace::texts(2) && !\Leads\Workspace::autoOn(2),
    'workspaces: own settings; Kortwin has no texting (no auto mode) until set up');
\Leads\Db::setSetting('ws2.sms_enabled', '0');

// ---------------------------------------------------------------- Claude access (API keys, JSON API tools, MCP)
$key = \Leads\Api::createToken('CI', (int)$admin['id'], false);
check(str_starts_with($key, 'lk_') && (int)Db::val('SELECT COUNT(*) FROM api_tokens WHERE token_hash = ?', [hash('sha256', $key)]) === 1
    && (int)Db::val('SELECT COUNT(*) FROM api_tokens WHERE token_hash = ?', [$key]) === 0, 'access key: only its hash is stored');
check(\Leads\Api::authenticate('Bearer nope') === null && \Leads\Api::authenticate(null) === null, 'access key: unknown or missing key refused');
$tok = \Leads\Api::authenticate("Bearer $key");
check($tok !== null && (int)$tok['user_id'] === (int)$admin['id'], 'access key: acts as its admin');
check(\Leads\Api::authenticate(null, $key) !== null, 'access key: X-Api-Key header works too');
$dash = \Leads\Api::call('dashboard', ['workspace' => 1]);
check($dash['tracked'] > 0 && count($dash['top_leads']) === 10, 'api dashboard');
$found = \Leads\Api::call('search_leads', ['min_score' => 0, 'status' => 'any', 'view' => 'all', 'limit' => 5]);
check($found['total'] > 5 && count($found['leads']) === 5 && isset($found['leads'][0]['motivators']), 'api search_leads pages and lists motivators');
$low = (string)Db::val('SELECT parcel_id FROM properties WHERE workspace_id = 1 ORDER BY score, parcel_id LIMIT 1');
check(\Leads\Api::call('get_lead', ['parcel_id' => $low])['lead']['parcel_id'] === $low, 'api get_lead');
$upd = \Leads\Api::call('update_lead', ['parcel_id' => $low, 'note' => 'Checked by Claude']);
check($upd['message'] === 'Note added.' && Pipeline::events($low)[0]['body'] === 'Checked by Claude'
    && (int)Db::val("SELECT COUNT(*) FROM audit_log WHERE action = 'api_update_lead'") === 1, 'api update_lead adds a note and is audited');
try {
    \Leads\Api::call('update_lead', ['parcel_id' => $low, 'status' => 'bogus']);
    check(false, 'api rejects an unknown status');
} catch (\InvalidArgumentException) {
    check(true, 'api rejects an unknown status');
}
check(isset(\Leads\Api::call('saved_lists', [])['lists'][0]['name']) && isset(\Leads\Api::call('jobs', [])['jobs']) && array_key_exists('pace', \Leads\Api::call('sms_status', [])) && isset(\Leads\Api::call('sms_failures', [])['failed_by_error']) && isset(\Leads\Api::call('sms_by_source', [])['sources']),
    'api saved_lists, jobs, sms_status');
try {
    \Leads\Api::call('tracerfy_approve', ['leads' => 1, 'max_cost' => 100]);
    check(false, 'a key without "can spend" cannot approve traces');
} catch (\InvalidArgumentException $e) {
    check(str_contains($e->getMessage(), 'cannot spend'), 'a key without "can spend" cannot approve traces');
}
\Leads\Api::authenticate('Bearer ' . \Leads\Api::createToken('CI spend', (int)$admin['id'], true));
\Leads\Tracerfy::$fake = static fn() => ['status' => 200, 'body' => ['balance' => 100]];
$q = \Leads\Api::call('tracerfy_quote', ['leads' => 10, 'type' => 'normal']);
check($q['leads'] <= 10 && abs($q['max_cost'] - $q['leads'] * 6 * \Leads\Tracerfy::price()) < 0.01, 'api tracerfy_quote: at most (1 + 5 scrubs) credits a lead');
\Leads\Tracerfy::$fake = null;
// MCP: initialize, tools/list, tools/call, notifications, errors
$init = \Leads\Api::mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'ci', 'version' => '1']]]);
check($init['result']['protocolVersion'] === '2025-06-18' && isset($init['result']['capabilities']['tools']), 'mcp initialize');
check(\Leads\Api::mcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) === null, 'mcp notifications get no reply');
$tl = \Leads\Api::mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
check(count($tl['result']['tools']) === count(\Leads\Api::tools()) && in_array('search_leads', array_column($tl['result']['tools'], 'name'), true), 'mcp tools/list');
$tc = \Leads\Api::mcp(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'get_lead', 'arguments' => ['parcel_id' => $low]]]);
check($tc['result']['isError'] === false && $tc['result']['structuredContent']['lead']['parcel_id'] === $low && json_decode($tc['result']['content'][0]['text'], true) !== null, 'mcp tools/call');
$bad = \Leads\Api::mcp(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'get_lead', 'arguments' => ['parcel_id' => 'nope']]]);
check($bad['result']['isError'] === true && str_contains($bad['result']['content'][0]['text'], 'not found'), 'mcp tool errors come back as isError');
check(\Leads\Api::mcp(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'nope'])['error']['code'] === -32601, 'mcp unknown method');
\Leads\Api::revokeToken((int)$tok['id']);
check(\Leads\Api::authenticate("Bearer $key") === null, 'a revoked key stops working');
unset($_SESSION['uid']);
\Leads\Api::actAs(null);

echo PHP_EOL . ($fails ? "$fails check(s) FAILED" : 'All checks passed') . PHP_EOL;
file_put_contents(LEADS_ROOT . '/storage/cache/smoke_parcel.txt', $a);
exit($fails ? 1 : 0);
