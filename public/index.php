<?php
declare(strict_types=1);

use Leads\Auth;
use Leads\Campaigns;
use Leads\DealMachine;
use Leads\Db;
use Leads\Env;
use Leads\Jobs;
use Leads\LeadQuery;
use Leads\Lists;
use Leads\Motivators;
use Leads\Pipeline;
use Leads\SkipTrace;
use Leads\Sms;
use Leads\Workspace;
use Leads\View;

// PHP built-in dev server: let it serve real files (css, images) directly.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) {
    return false;
}

$root = dirname(__DIR__);
require $root . '/src/helpers.php';

// Not configured yet: show a friendly setup page instead of a DB error.
if (!is_file($root . '/.env')) {
    define('LEADS_ROOT', $root);
    http_response_code(503);
    require $root . '/views/setup.php';
    exit;
}

require $root . '/bootstrap.php';

$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// ---------------------------------------------------------------- machine endpoints (token)
if ($path === '/health') {
    $token = (string)Env::get('HEALTH_TOKEN', '');
    if ($token === '' || !hash_equals($token, (string)($_GET['token'] ?? ''))) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/json');
    $jobs = Db::all('SELECT job, status, last_started_at, last_success_at, rows_last_run, message, cursor_value FROM job_state ORDER BY job');
    echo json_encode([
        'app' => 'leads', 'version' => LEADS_VERSION, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI,
        'extensions' => array_values(array_intersect(['pdo_mysql', 'curl', 'sodium', 'mbstring', 'openssl', 'json'], get_loaded_extensions())),
        'limits' => ['memory_limit' => ini_get('memory_limit'), 'max_execution_time' => ini_get('max_execution_time')],
        'db' => Db::val('SELECT VERSION()'),
        'migrations' => array_column(Db::all('SELECT name FROM migrations ORDER BY name'), 'name'),
        'counts' => [
            'properties' => (int)Db::val('SELECT COUNT(*) FROM properties'),
            'leads_50' => (int)Db::val('SELECT COUNT(*) FROM properties WHERE is_excluded = 0 AND score >= 50'),
            'synced' => (int)Db::val('SELECT COUNT(*) FROM properties WHERE parcel_synced_at IS NOT NULL'),
            'traced' => (int)Db::val('SELECT COUNT(*) FROM properties WHERE dm_matched = 1'),
            'phones' => (int)Db::val('SELECT COUNT(*) FROM phones'),
            'users' => (int)Db::val('SELECT COUNT(*) FROM users'),
            'credits_month' => SkipTrace::creditsUsedThisMonth(),
        ],
        'jobs' => $jobs,
        'storage_writable' => is_writable($root . '/storage'),
        'dealmachine_key' => SkipTrace::configured(),
        'time' => date('c'),
    ], JSON_PRETTY_PRINT);
    exit;
}

if ($path === '/cron') {
    $token = (string)Env::get('CRON_TOKEN', '');
    if ($token === '' || !hash_equals($token, (string)($_GET['token'] ?? ''))) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: text/plain');
    ignore_user_abort(true);
    $budget = max(20, min(50, (int)ini_get('max_execution_time') - 10 ?: 50));
    foreach ((new Jobs($budget))->run() as $line) {
        echo $line, "\n";
    }
    exit;
}

// Telnyx webhooks (Home Detroit messaging profile): stored, applied when the ed25519 signature checks out, and
// forwarded unchanged to the current SMS app (TELNYX_FORWARD_URL), except seller replies Leads owns (Sms::ownsReply).
if ($path === '/telnyx/webhook') {
    if ($method !== 'POST') {
        http_response_code(405);
        exit;
    }
    $raw = (string)file_get_contents('php://input');
    if ($raw === '' || strlen($raw) > 512 * 1024) {
        http_response_code(400);
        exit;
    }
    try {
        $hookId = \Leads\Sms::receive($raw, (string)($_SERVER['HTTP_TELNYX_SIGNATURE_ED25519'] ?? ''), (string)($_SERVER['HTTP_TELNYX_TIMESTAMP'] ?? ''));
    } catch (\Throwable $e) {
        // never lose an event for the SMS app: forward straight away if it could not be stored
        \Leads\Log::error('telnyx webhook store: ' . $e->getMessage());
        $fw = trim((string)Env::get('TELNYX_FORWARD_URL', ''));
        if ($fw !== '') {
            try {
                \Leads\Http::request('POST', $fw, ['Content-Type: application/json', 'telnyx-signature-ed25519: ' . ($_SERVER['HTTP_TELNYX_SIGNATURE_ED25519'] ?? ''),
                    'telnyx-timestamp: ' . ($_SERVER['HTTP_TELNYX_TIMESTAMP'] ?? '')], $raw, 8);
            } catch (\Throwable) {
            }
        }
        http_response_code(200);
        exit;
    }
    http_response_code(200);
    header('Content-Type: application/json');
    echo '{"ok":true}';
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    \Leads\Sms::forward($hookId);
    exit;
}

// Outside scheduler (GitHub Actions "Jobs tick", every 5 min): one ~50 s round of the scheduled jobs, so nothing
// depends on the Plesk Scheduled Task or a PC. No secret: it only runs what the schedule runs anyway, at most once
// every 4 minutes, and the jobs lock stops overlaps.
// Public, read-only: how long ago the jobs last ticked (for the GitHub watchdog). Nothing private in it.
if ($path === '/cron/status') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $last = (int)Db::setting('cron_tick_at', '0');
    $age = $last ? time() - $last : null;
    echo json_encode(['ok' => $age !== null && $age < 1200, 'tick_age_s' => $age, 'version' => LEADS_VERSION]);
    exit;
}

if ($path === '/cron/tick') {
    header('Content-Type: application/json');
    if ($method !== 'POST') {
        http_response_code(405);
        exit;
    }
    $last = (int)Db::setting('cron_tick_at', '0');
    if (time() - $last < 240) {
        http_response_code(429);
        echo json_encode(['skipped' => 'ran ' . (time() - $last) . ' s ago']);
        exit;
    }
    Db::setSetting('cron_tick_at', (string)time());
    ignore_user_abort(true);
    @set_time_limit(70);
    $budget = max(20, min(50, ((int)ini_get('max_execution_time') ?: 60) - 10));
    try {
        $log = (new Jobs($budget))->run();
        echo json_encode(['ok' => true, 'version' => LEADS_VERSION, 'steps' => count($log), 'pending' => Jobs::pending()]);
    } catch (\Throwable $e) {
        \Leads\Log::error('cron tick: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false]);
    }
    exit;
}

// Always-on SMS sender: a chain of requests, each sending ~45 s then starting the next (Sms::workerTick).
if ($path === '/sms/worker') {
    if ($method !== 'POST' || !hash_equals(\Leads\Sms::workerToken(), (string)($_SERVER['HTTP_X_LEADS_WORKER'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    ignore_user_abort(true); // the caller hangs up after 1 s on purpose
    @set_time_limit(70);
    try {
        echo \Leads\Sms::workerTick(microtime(true) + 45);
    } catch (\Throwable $e) {
        \Leads\Log::error('sms worker: ' . $e->getMessage());
    }
    exit;
}

// Claude access (docs/claude.md): JSON API POST /api/v1/<tool> and MCP server POST /mcp, both with an access key
// made on /admin (Authorization: Bearer lk_…). No session, no CSRF: the key is the credential.
if ($path === '/mcp' || $path === '/api/v1' || str_starts_with($path, '/api/v1/')) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $json = static fn($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (\Leads\Api::authenticate($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null, $_SERVER['HTTP_X_API_KEY'] ?? null) === null) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer realm="leads"');
        echo $json(['error' => 'Missing or invalid access key. Make one on /admin › Claude access.']);
        exit;
    }
    @set_time_limit(55);
    $raw = (string)file_get_contents('php://input');
    if (strlen($raw) > 256 * 1024) {
        http_response_code(413);
        exit;
    }
    if ($path === '/mcp') {
        if ($method !== 'POST') {
            http_response_code(405); // no server-sent stream: every answer comes back on the POST
            header('Allow: POST');
            exit;
        }
        $in = json_decode($raw, true);
        if (!is_array($in)) {
            http_response_code(400);
            echo $json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
            exit;
        }
        $batch = array_is_list($in) && $in !== [];
        $out = array_values(array_filter(array_map(static fn($m) => is_array($m) ? \Leads\Api::mcp($m) : null, $batch ? $in : [$in])));
        if (!$out) {
            http_response_code(202); // only notifications
            exit;
        }
        echo $json($batch ? $out : $out[0]);
        exit;
    }
    $tool = trim(substr($path, strlen('/api/v1')), '/');
    if ($tool === '' || $tool === 'tools') {
        $list = [];
        foreach (\Leads\Api::tools() as $name => [$kind, $desc, $schema]) {
            $list[] = ['name' => $name, 'kind' => $kind, 'description' => $desc, 'input' => $schema];
        }
        echo $json(['version' => LEADS_VERSION, 'tools' => $list]);
        exit;
    }
    if ($method !== 'POST') {
        echo $json(['ok' => false, 'error' => 'Use POST with a JSON body of arguments.']);
        exit;
    }
    $args = $raw === '' ? [] : json_decode($raw, true);
    try {
        if (!is_array($args)) {
            throw new \InvalidArgumentException('The body must be a JSON object of arguments.');
        }
        echo $json(['ok' => true, 'result' => \Leads\Api::call($tool, $args)]);
    } catch (\InvalidArgumentException $e) {
        // 200 on purpose: IIS swaps the body of 4xx/5xx answers for its own error page
        echo $json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (\Throwable $e) {
        \Leads\Log::error("api $tool: " . $e->getMessage());
        echo $json(['ok' => false, 'error' => 'Failed: ' . mb_substr($e->getMessage(), 0, 300)]);
    }
    exit;
}

// ---------------------------------------------------------------- web app
Auth::start();

if ($path === '/login') {
    if ($method === 'POST') {
        Auth::checkCsrf();
        $err = Auth::attempt((string)($_POST['email'] ?? ''), (string)($_POST['password'] ?? ''));
        if ($err === null) {
            View::redirect('/');
        }
        View::render('login', ['error' => $err, 'email' => $_POST['email'] ?? ''], 'Sign in');
        exit;
    }
    View::render('login', ['error' => null, 'email' => ''], 'Sign in');
    exit;
}

if ($path === '/logout' && $method === 'POST') {
    Auth::checkCsrf();
    Auth::logout();
    View::redirect('/login');
}

$user = Auth::require();
$clientId = $user['client_id'] ? (int)$user['client_id'] : null;
$isAdmin = $user['role'] === 'admin';
$baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'leads.4-return.com');

if ($method === 'POST') {
    Auth::checkCsrf();
}

$ws = Workspace::current();

switch (true) {
    case $path === '/workspace' && $method === 'POST':
        Workspace::set((int)($_POST['ws'] ?? 0));
        $back = (string)($_POST['back'] ?? '/');
        // a campaign or lead page belongs to the other workspace: go to its list page
        $back = match (true) {
            str_starts_with($back, '/campaign') => '/campaigns',
            str_starts_with($back, '/lead'), str_starts_with($back, '/podio') => '/leads',
            str_starts_with($back, '/') && !str_starts_with($back, '//') => $back,
            default => '/',
        };
        View::redirect($back);

    case $path === '/':
        $stats = [
            'leads' => (int)Db::val('SELECT COUNT(*) FROM properties WHERE workspace_id = ? AND is_excluded = 0 AND score >= 50', [$ws]),
            'hot' => (int)Db::val('SELECT COUNT(*) FROM properties WHERE workspace_id = ? AND is_excluded = 0 AND score >= 70', [$ws]),
            'tracked' => (int)Db::val('SELECT COUNT(*) FROM properties WHERE workspace_id = ?', [$ws]),
            'traced' => (int)Db::val('SELECT COUNT(*) FROM properties WHERE workspace_id = ? AND dm_matched = 1', [$ws]),
            'callable' => (int)Db::val('SELECT COUNT(DISTINCT c.parcel_id) FROM contacts c JOIN properties p ON p.parcel_id = c.parcel_id AND p.workspace_id = ? JOIN phones ph ON ph.contact_id = c.id LEFT JOIN opt_outs o ON o.value = ph.number WHERE COALESCE(ph.is_dnc,0) = 0 AND o.id IS NULL', [$ws]),
            'tax' => (int)Db::val("SELECT COUNT(DISTINCT s.parcel_id) FROM signals s JOIN properties p ON p.parcel_id = s.parcel_id AND p.workspace_id = ? WHERE s.type IN ('tax_forfeiture', 'tax_delinquent') AND s.active = 1", [$ws]),
            'blight' => (int)Db::val("SELECT COUNT(DISTINCT s.parcel_id) FROM signals s JOIN properties p ON p.parcel_id = s.parcel_id AND p.workspace_id = ? WHERE s.type IN ('blight', 'tax_suit') AND s.active = 1", [$ws]),
            'credits' => SkipTrace::creditsUsedThisMonth(),
            'cap' => SkipTrace::monthlyCap(null),
        ];
        $jobs = Db::all('SELECT * FROM job_state ORDER BY job');
        $top = Db::all('SELECT parcel_id, address, municipality, owner1, score, score_reasons, dm_matched FROM properties WHERE workspace_id = ? AND is_excluded = 0 AND exclusive_client_id IS NULL AND status NOT IN (\'dead\', \'closed\') ORDER BY score DESC LIMIT 10', [$ws]);
        $runs = Db::all('SELECT r.*, c.name AS client FROM skiptrace_runs r LEFT JOIN clients c ON c.id = r.client_id ORDER BY r.id DESC LIMIT 8');
        // pipeline: status counts for leads being worked (anything moved past "new") and deliveries per client
        $pipeline = Db::all("SELECT status, COUNT(*) n FROM properties WHERE workspace_id = ? AND (status <> 'new' OR exclusive_client_id IS NOT NULL) GROUP BY status", [$ws]);
        $deliveries = Db::all(
            "SELECT c.id, c.name, COUNT(*) n, SUM(p.delivered_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY) n30,
                    SUM(p.status = 'closed') closed, SUM(p.status = 'dead') dead
             FROM properties p JOIN clients c ON c.id = p.exclusive_client_id GROUP BY c.id, c.name ORDER BY n DESC"
        );
        View::render('dashboard', compact('stats', 'jobs', 'top', 'runs', 'pipeline', 'deliveries') + ['newList' => Db::setting('treasurer_latest_published')], 'Dashboard');
        break;

    case $path === '/leads':
        $f = LeadQuery::filters($_GET);
        [$where, $params] = LeadQuery::where($f, $user);
        $total = (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $where", $params);
        $page = max(1, (int)($_GET['page'] ?? 1));
        $per = (int)($_GET['per'] ?? 50);
        $per = in_array($per, [50, 100, 250], true) ? $per : 50;
        $rows = Db::all(
            "SELECT p.*, xc.name AS exclusive_client, (SELECT GROUP_CONCAT(DISTINCT s.type) FROM signals s WHERE s.parcel_id = p.parcel_id AND s.active = 1) AS sig_types,
                    (SELECT COUNT(*) FROM contacts c JOIN phones ph ON ph.contact_id = c.id WHERE c.parcel_id = p.parcel_id AND COALESCE(ph.is_dnc,0) = 0) AS ok_phones,
                    (SELECT MAX(cm.created_at) FROM campaign_numbers cn JOIN campaigns cm ON cm.id = cn.campaign_id WHERE cn.parcel_id = p.parcel_id) AS texted_at
             FROM properties p LEFT JOIN clients xc ON xc.id = p.exclusive_client_id WHERE $where ORDER BY " . LeadQuery::order($f['sort']) . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per),
            $params
        );
        // motivator chips per row (one signals query for the page)
        $sigs = [];
        if ($rows) {
            $ids = array_column($rows, 'parcel_id');
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach (Db::all("SELECT parcel_id, type, source_ref, event_date, amount FROM signals WHERE active = 1 AND parcel_id IN ($in)", $ids) as $s) {
                $sigs[$s['parcel_id']][] = $s;
            }
        }
        foreach ($rows as &$r) {
            $r['motivators'] = Motivators::evaluate($r, $sigs[$r['parcel_id']] ?? []);
        }
        unset($r);
        $munis = array_column(Db::all('SELECT municipality, COUNT(*) n FROM properties WHERE workspace_id = ? AND is_excluded = 0 GROUP BY municipality ORDER BY n DESC LIMIT 80', [$f['ws']]), 'municipality');
        $clients = $isAdmin ? Db::all('SELECT id, name FROM clients WHERE id <> ? ORDER BY name', [$clientId ?? 0]) : [];
        $list = !empty($_GET['list']) ? Db::one('SELECT * FROM saved_lists WHERE id = ? AND workspace_id = ?', [(int)$_GET['list'], $f['ws']]) : null;
        $campaignOptions = Campaigns::options();
        View::render('leads', compact('f', 'rows', 'total', 'page', 'per', 'munis', 'clients', 'isAdmin', 'list', 'campaignOptions'), 'Leads');
        break;

    case $path === '/lists':
        $lists = Lists::all();
        View::render('lists', compact('lists', 'isAdmin'), 'Lists');
        break;

    case $path === '/lists/save' && $method === 'POST':
        $f = LeadQuery::filters($_POST);
        $name = trim((string)($_POST['name'] ?? ''));
        $id = (int)($_POST['list_id'] ?? 0);
        if ($id && !empty($_POST['update'])) {
            Db::run('UPDATE saved_lists SET query = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [Lists::query($f), $id]);
            Auth::audit('list_updated', "list $id: " . Lists::query($f));
        } elseif ($name !== '') {
            Db::run(
                'INSERT INTO saved_lists (workspace_id, name, description, query, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [$f['ws'], mb_substr($name, 0, 120), mb_substr(Lists::describe($f), 0, 500), Lists::query($f), $user['id']]
            );
            $id = (int)Db::pdo()->lastInsertId();
            Auth::audit('list_saved', "$name: " . Lists::query($f));
        } else {
            View::flash('Give the list a name.', 'err');
            View::redirect('/leads?' . Lists::query($f));
        }
        Lists::recount($id);
        View::flash('List saved.');
        View::redirect('/leads?' . Lists::query($f) . '&list=' . $id);

    case $path === '/lists/delete' && $method === 'POST':
        Auth::require(true);
        Db::run('DELETE FROM saved_lists WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
        Auth::audit('list_deleted', (string)(int)($_POST['id'] ?? 0));
        View::flash('List deleted.');
        View::redirect('/lists');

    case $path === '/lists/recount' && $method === 'POST':
        Lists::recount();
        View::flash('Counts refreshed.');
        View::redirect('/lists');

    case $path === '/lead':
        $id = (string)($_GET['id'] ?? '');
        $p = Db::one('SELECT p.*, xc.name AS exclusive_client FROM properties p LEFT JOIN clients xc ON xc.id = p.exclusive_client_id WHERE p.parcel_id = ?', [$id]);
        if (!$p || (!$isAdmin && !Pipeline::canWork($p, $user))) {
            http_response_code(404);
            View::render('message', ['message' => 'Lead not found.'], 'Not found');
            break;
        }
        $signals = Db::all('SELECT * FROM signals WHERE parcel_id = ? ORDER BY active DESC, type', [$id]);
        $contacts = Db::all('SELECT * FROM contacts WHERE parcel_id = ? ORDER BY contact_type = \'owner\' DESC, id', [$id]);
        foreach ($contacts as &$c) {
            $c['phones'] = Db::all('SELECT ph.*, (o.id IS NOT NULL) AS opted_out FROM phones ph LEFT JOIN opt_outs o ON o.value = ph.number WHERE ph.contact_id = ? ORDER BY (ph.phone_type = \'wireless\') DESC, ph.confidence DESC', [$c['id']]);
            $c['emails'] = Db::all('SELECT em.*, (o.id IS NOT NULL) AS opted_out FROM emails em LEFT JOIN opt_outs o ON o.value = em.address WHERE em.contact_id = ? ORDER BY em.confidence DESC', [$c['id']]);
        }
        unset($c);
        $texted = Campaigns::forPhones(array_merge([], ...array_map(static fn($c) => array_column($c['phones'], 'number'), $contacts)));
        Auth::audit('view_lead', $id);
        $events = Pipeline::events($id);
        $motivators = Motivators::evaluate($p, array_filter($signals, static fn($s) => (int)$s['active'] === 1));
        $canWork = Pipeline::canWork($p, $user);
        $canEdit = Pipeline::canEdit($p, $user);
        $clients = $isAdmin ? Db::all('SELECT id, name FROM clients WHERE id <> ? ORDER BY name', [$clientId ?? 0]) : [];
        View::render('lead', compact('p', 'signals', 'contacts', 'events', 'canWork', 'canEdit', 'clients', 'isAdmin', 'motivators', 'texted'), $p['address'] ?: $id);
        break;

    case $path === '/lead/update' && $method === 'POST':
        $id = (string)($_POST['id'] ?? '');
        $p = Db::one('SELECT parcel_id, exclusive_client_id FROM properties WHERE parcel_id = ?', [$id]);
        if (!$p || !Pipeline::canEdit($p, $user)) {
            View::flash('You cannot change this lead.', 'err');
        } else {
            try {
                View::flash(Pipeline::update($id, isset($_POST['status']) ? (string)$_POST['status'] : null, (string)($_POST['note'] ?? ''), $user));
            } catch (\InvalidArgumentException $e) {
                View::flash($e->getMessage(), 'err');
            }
        }
        View::redirect('/lead?id=' . urlencode($id));

    case $path === '/leads/status' && $method === 'POST':
        $ids = LeadQuery::bulkIds($_POST, $user, 5000);
        if (!$isAdmin) {
            $ids = Pipeline::workable($ids, $user);
        }
        $n = Pipeline::bulkStatus($ids, (string)($_POST['bulk_status'] ?? ''), $user);
        View::flash($n . ' lead(s) set to ' . Pipeline::label((string)($_POST['bulk_status'] ?? '')) . '.');
        View::redirect((string)($_POST['back'] ?? '/leads'));

    case $path === '/deliver' && $method === 'POST':
        Auth::require(true);
        $ids = LeadQuery::bulkIds($_POST, $user, 5000);
        try {
            [$ok, $skipped] = Pipeline::deliver($ids, (int)($_POST['client_id'] ?? 0), (string)($_POST['channel'] ?? ''), (string)($_POST['note'] ?? ''), $user);
            $name = (string)Db::val('SELECT name FROM clients WHERE id = ?', [(int)($_POST['client_id'] ?? 0)]);
            View::flash("$ok lead(s) delivered to $name (now exclusive)" . ($skipped ? "; $skipped skipped: already exclusive to another client" : '') . '.', $ok ? 'ok' : 'err');
        } catch (\InvalidArgumentException $e) {
            View::flash($e->getMessage(), 'err');
        }
        View::redirect((string)($_POST['back'] ?? '/leads'));

    case $path === '/lead/release' && $method === 'POST':
        Auth::require(true);
        $id = (string)($_POST['id'] ?? '');
        Pipeline::release($id, (string)($_POST['note'] ?? ''), $user);
        View::flash('Exclusivity released; the lead is back in the 4Return pool.');
        View::redirect('/lead?id=' . urlencode($id));

    case $path === '/trace' && $method === 'POST':
        $ids = LeadQuery::bulkIds($_POST, $user, 250, 'p.traced_at IS NULL OR p.traced_at < UTC_TIMESTAMP() - INTERVAL 90 DAY');
        $ids = Pipeline::workable($ids, $user); // never trace a lead delivered exclusively to another client
        if (!$ids) {
            View::flash('Nothing to trace: the selected leads were traced in the last 90 days or are exclusive to a client.', 'err');
            View::redirect((string)($_POST['back'] ?? '/leads'));
        }
        try {
            $r = SkipTrace::trace($ids, $clientId, (int)$user['id'], 'manual', !empty($_POST['force']));
            Auth::audit('skiptrace', $r['message'] . ' :: ' . implode(',', array_slice($ids, 0, 20)));
            View::flash('Skip trace: ' . SkipTrace::plainMessage($r, count($ids), $ids));
        } catch (\Throwable $e) {
            View::flash('Skip trace failed: ' . $e->getMessage(), 'err');
        }
        View::redirect((string)($_POST['back'] ?? '/leads'));

    case $path === '/trace.json' && $method === 'POST':
        // "Skip trace all matching": the Leads page calls this repeatedly; each call traces the next 250
        // untraced matching leads. dry=1 only returns the estimate shown in the confirmation.
        header('Content-Type: application/json');
        $untraced = 'p.traced_at IS NULL OR p.traced_at < UTC_TIMESTAMP() - INTERVAL 90 DAY';
        $scope = ['scope' => 'all', 'query' => (string)($_POST['query'] ?? '')];
        [, $creditClient] = (static function () use ($clientId) {
            try {
                return SkipTrace::keyFor($clientId);
            } catch (\Throwable) {
                return [null, null];
            }
        })();
        $left = max(0, SkipTrace::monthlyCap($creditClient) - SkipTrace::creditsUsedThisMonth($creditClient));
        $remaining = count(Pipeline::workable(LeadQuery::bulkIds($scope, $user, 20000, $untraced), $user));
        if (!empty($_POST['dry'])) {
            echo json_encode(['remaining' => $remaining, 'credits_left' => $left, 'max_credits' => $remaining * 2]);
            exit;
        }
        $ids = Pipeline::workable(LeadQuery::bulkIds($scope, $user, 250, $untraced), $user);
        try {
            $r = $ids ? SkipTrace::trace($ids, $clientId, (int)$user['id'], 'manual') : ['submitted' => 0, 'matched' => 0, 'credits' => 0, 'message' => 'Nothing left to trace'];
            Auth::audit('skiptrace', 'trace all: ' . $r['message']);
            echo json_encode($r + ['remaining' => max(0, $remaining - $r['submitted']), 'credits_left' => max(0, $left - $r['credits'])]);
        } catch (\Throwable $e) {
            http_response_code(502);
            echo json_encode(['error' => $e->getMessage(), 'remaining' => $remaining]);
        }
        exit;

    case $path === '/push' && $method === 'POST':
        $ids = Pipeline::workable(LeadQuery::bulkIds($_POST, $user, 1000, 'p.dm_property_id IS NOT NULL'), $user);
        try {
            $msg = SkipTrace::pushToDealMachine($ids, $clientId);
            Auth::audit('push_dealmachine', $msg);
            View::flash($msg);
        } catch (\Throwable $e) {
            View::flash('DealMachine push failed: ' . $e->getMessage(), 'err');
        }
        View::redirect((string)($_POST['back'] ?? '/leads'));

    case $path === '/optout' && $method === 'POST':
        $val = strtolower(trim((string)($_POST['value'] ?? '')));
        $kind = str_contains($val, '@') ? 'email' : 'phone';
        if ($kind === 'phone') {
            $val = substr(preg_replace('/\D/', '', $val) ?? '', -10);
        }
        if ($val !== '') {
            Db::run('INSERT IGNORE INTO opt_outs (value, kind, note, created_by, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())', [$val, $kind, mb_substr((string)($_POST['note'] ?? ''), 0, 255), $user['id']]);
            Auth::audit('opt_out', "$kind $val");
            View::flash('Marked do-not-contact for everyone: ' . ($kind === 'phone' ? phone_fmt($val) : $val));
        }
        View::redirect((string)($_POST['back'] ?? '/leads'));

    case $path === '/export-sms.csv':
        // old link: every SMS export is now a campaign
        View::redirect('/campaigns/new?' . (string)($_SERVER['QUERY_STRING'] ?? ''));

    case $path === '/campaigns':
        $campaigns = Campaigns::all();
        $runs = Campaigns::traceRuns();
        [$rw, $rp] = LeadQuery::where(LeadQuery::filters(['traced' => 'ready', 'min' => 0]), $user);
        $ready = (int)Db::val("SELECT COUNT(*) FROM properties p WHERE $rw", $rp); // traced, not texted yet (working pool)
        View::render('campaigns', compact('campaigns', 'runs', 'ready'), 'Campaigns');
        break;

    case $path === '/campaigns/add' && $method === 'POST':
        // "Add to campaign" from the Leads page (selected / all matching) or a saved list: first a picker
        // (which draft, or a new one), then the leads go into that draft
        $ids = Pipeline::workable(LeadQuery::bulkIds($_POST, $user, 5000), $user);
        $list = !empty($_POST['list']) ? Db::one('SELECT id, name FROM saved_lists WHERE id = ?', [(int)$_POST['list']]) : null;
        $source = $list['name'] ?? (\Leads\Suggestions::all()[(string)($_POST['s'] ?? '')]['name'] ?? 'Leads search');
        $target = (string)($_POST['campaign'] ?? '');
        if ($target === '') {
            $drafts = Campaigns::drafts();
            View::render('campaign_add', ['count' => count($ids), 'drafts' => $drafts, 'source' => $source, 'post' => $_POST], 'Add to campaign');
            break;
        }
        if (!$ids) {
            View::flash('No leads to add: none selected, or they are exclusive to a client.', 'err');
            View::redirect((string)($_POST['back'] ?? '/leads'));
        }
        $cid = $target === 'new' ? Campaigns::createDraft((string)($_POST['name'] ?? ''), $source, $user) : (int)$target;
        $campaign = Campaigns::find($cid);
        if (!$campaign || $campaign['status'] !== 'draft') {
            View::flash('That campaign was already sent; pick a draft or start a new one.', 'err');
            View::redirect((string)($_POST['back'] ?? '/leads'));
        }
        $r = Campaigns::add($cid, $ids, $user);
        Auth::audit('campaign_add', "campaign $cid: +{$r['added']} leads from $source");
        View::flash("Added {$r['added']} lead" . ($r['added'] === 1 ? '' : 's') . " to “{$campaign['name']}”."
            . ($r['here'] ? " {$r['here']} were already in it." : '')
            . ($r['elsewhere'] ? " {$r['elsewhere']} are in another campaign and were left out." : ''));
        View::redirect('/campaign?id=' . $cid);

    case $path === '/campaign/trace.json' && $method === 'POST':
        // skip trace a draft's untraced leads, 250 per call (the draft page calls it until none are left)
        header('Content-Type: application/json');
        $cid = (int)($_POST['id'] ?? 0);
        [, $creditClient] = (static function () use ($clientId) {
            try {
                return SkipTrace::keyFor($clientId);
            } catch (\Throwable) {
                return [null, null];
            }
        })();
        $left = max(0, SkipTrace::monthlyCap($creditClient) - SkipTrace::creditsUsedThisMonth($creditClient));
        $remaining = count(Pipeline::workable(Campaigns::untraced($cid), $user));
        if (!empty($_POST['dry'])) {
            echo json_encode(['remaining' => $remaining, 'credits_left' => $left, 'max_credits' => $remaining * 2]);
            exit;
        }
        $ids = Pipeline::workable(Campaigns::untraced($cid, 250), $user);
        try {
            $r = $ids ? SkipTrace::trace($ids, $clientId, (int)$user['id'], 'manual') : ['submitted' => 0, 'matched' => 0, 'credits' => 0, 'message' => 'Nothing left to trace'];
            $r['message'] = SkipTrace::plainMessage($r, count($ids), $ids);
            Auth::audit('skiptrace', "campaign $cid: " . $r['message']);
            echo json_encode($r + ['remaining' => max(0, $remaining - $r['submitted']), 'credits_left' => max(0, $left - $r['credits'])]);
        } catch (\Throwable $e) {
            http_response_code(502);
            echo json_encode(['error' => $e->getMessage(), 'remaining' => $remaining]);
        }
        exit;

    case $path === '/campaign/remove' && $method === 'POST':
        Campaigns::remove((int)($_POST['id'] ?? 0), (string)($_POST['pid'] ?? ''));
        View::flash('Lead removed from the draft; it is back in the pool.');
        View::redirect('/campaign?id=' . (int)($_POST['id'] ?? 0));

    case $path === '/campaign/remove-untextable' && $method === 'POST':
        $n = Campaigns::removeUntextable((int)($_POST['id'] ?? 0));
        View::flash($n > 0 ? "Removed $n lead" . ($n === 1 ? '' : 's') . ' with no textable mobile; they are back in the pool (still good for calls or mail).' : 'No lead to remove: every traced lead here has a textable mobile.');
        View::redirect('/campaign?id=' . (int)($_POST['id'] ?? 0));

    case $path === '/campaign/delete' && $method === 'POST':
        $ok = Campaigns::deleteDraft((int)($_POST['id'] ?? 0));
        View::flash($ok ? 'Draft deleted; its leads are back in the pool.' : 'Only drafts can be deleted.', $ok ? 'ok' : 'err');
        View::redirect('/campaigns');

    case $path === '/campaign/send' && $method === 'POST':
        $cid = (int)($_POST['id'] ?? 0);
        $campaign = Campaigns::find($cid);
        if (!$campaign || $campaign['status'] !== 'draft') {
            View::redirect('/campaign?id=' . $cid);
        }
        $r = Campaigns::send($cid, $user, $baseUrl);
        if ($r['numbers'] === 0) {
            View::flash('Nothing to text yet: no lead in this draft has a new textable mobile. Skip trace them first.', 'err');
            View::redirect('/campaign?id=' . $cid);
        }
        Auth::audit('campaign_sent', "campaign $cid: {$r['numbers']} numbers, {$r['properties']} leads");
        View::flash("Campaign ready: {$r['numbers']} numbers. The CSV is downloading; upload it to sms.4-return.com.");
        View::redirect('/campaign?id=' . $cid . '&download=1');

    case $path === '/campaign/sms-send' && $method === 'POST':
        Auth::require(true);
        $cid = (int)($_POST['id'] ?? 0);
        $campaign = Campaigns::find($cid);
        if (!$campaign || $campaign['status'] !== 'draft' || (int)$campaign['workspace_id'] !== Workspace::DETROIT) {
            View::redirect('/campaign?id=' . $cid);
        }
        $r = \Leads\Sms::startCampaign($cid, $user, $baseUrl);
        if ($r['numbers'] === 0) {
            View::flash('Nothing to text yet: no lead in this draft has a new textable mobile. Skip trace them first.', 'err');
            View::redirect('/campaign?id=' . $cid);
        }
        Auth::audit('campaign_sms_start', "campaign $cid: {$r['queued']} numbers queued, {$r['properties']} leads");
        View::flash("Queued {$r['queued']} numbers. First texts go out during the sending window"
            . (\Leads\Sms::setting('sms_enabled') === '1' ? '.' : ' once sending is turned on (SMS page).'));
        View::redirect('/campaign?id=' . $cid);

    // ---------------------------------------------------------------- Reports: weekly lead report (PDF) and costs
    case $path === '/reports':
        Auth::require(true);
        $periods = \Leads\Costs::periods();
        $period = array_key_exists($_GET['period'] ?? '', $periods) ? (string)$_GET['period'] : 'this_month';
        [$from, $to] = $periods[$period];
        $okDate = static fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
        if ($okDate($_GET['from'] ?? null) && $okDate($_GET['to'] ?? null) && $_GET['from'] <= $_GET['to']) {
            [$from, $to, $period] = [(string)$_GET['from'], (string)$_GET['to'], 'custom'];
        }
        View::render('reports', [
            'periods' => $periods, 'period' => $period, 'from' => $from, 'to' => $to, 'sum' => \Leads\Costs::summary($from, $to),
            'costs' => \Leads\Costs::all(), 'weeks' => \Leads\LeadReport::weeks(), 'invoices' => \Leads\LeadReport::invoices(),
            'inv' => array_combine(array_keys(\Leads\LeadReport::INVOICE_DEFAULTS), array_map([\Leads\LeadReport::class, 'invoiceSetting'], array_keys(\Leads\LeadReport::INVOICE_DEFAULTS))),
            'prices' => array_combine(array_keys(\Leads\Costs::DEFAULTS), array_map([\Leads\Costs::class, 'setting'], array_keys(\Leads\Costs::DEFAULTS))),
        ], 'Reports');
        break;

    case $path === '/reports/prices' && $method === 'POST':
        Auth::require(true);
        \Leads\Costs::savePrices($_POST);
        Auth::audit('report_prices', json_encode(array_intersect_key($_POST, \Leads\Costs::DEFAULTS)));
        View::flash('Prices saved.');
        View::redirect('/reports');

    case $path === '/reports/costs/add' && $method === 'POST':
        Auth::require(true);
        $err = \Leads\Costs::add($_POST);
        if ($err === null) {
            Auth::audit('cost_add', mb_substr((string)($_POST['name'] ?? '') . ' ' . ($_POST['amount'] ?? ''), 0, 200));
        }
        View::flash($err ?? 'Cost added.', $err ? 'err' : 'ok');
        View::redirect('/reports');

    case $path === '/reports/costs/end' && $method === 'POST':
        Auth::require(true);
        $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['on'] ?? '')) ? (string)$_POST['on'] : null;
        \Leads\Costs::end((int)($_POST['id'] ?? 0), $on);
        Auth::audit('cost_' . ($on ? 'end' : 'delete'), 'cost ' . (int)($_POST['id'] ?? 0));
        View::flash($on ? 'That cost stops counting after today.' : 'Cost deleted.');
        View::redirect('/reports');

    case $path === '/reports/leads':
        Auth::require(true);
        $week = \Leads\LeadReport::monday(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['week'] ?? '')) ? (string)$_GET['week'] : 'now');
        $frozen = \Leads\LeadReport::frozen($week);
        $rows = $frozen['rows'] ?? [];
        $error = null;
        if (!$frozen) {
            try {
                $rows = \Leads\LeadReport::fromPodio($week);
            } catch (\Throwable $e) {
                $error = 'Podio could not be read: ' . $e->getMessage();
            }
        }
        $vars = ['week' => $week, 'end' => date('Y-m-d', strtotime($week . ' +6 days')), 'rows' => $rows, 'frozen' => $frozen, 'error' => $error,
            'rate' => $frozen ? (float)$frozen['rate'] : (float)\Leads\Costs::setting('rate_hd_lead'), 'asOf' => date('M j, Y'),
            'inv' => array_combine(array_keys(\Leads\LeadReport::INVOICE_DEFAULTS), array_map([\Leads\LeadReport::class, 'invoiceSetting'], array_keys(\Leads\LeadReport::INVOICE_DEFAULTS))),
            'nextInvoice' => \Leads\LeadReport::nextInvoice(), 'today' => (new \DateTimeImmutable('now', new \DateTimeZone(\Leads\Costs::TZ)))->format('Y-m-d')];
        extract($vars);
        require LEADS_ROOT . '/views/lead_report.php';
        break;

    case $path === '/reports/leads/freeze' && $method === 'POST':
        Auth::require(true);
        $week = \Leads\LeadReport::monday((string)($_POST['week'] ?? 'now'));
        try {
            $keep = array_flip(array_map('intval', (array)($_POST['keep'] ?? [])));
            $rows = array_values(array_filter(\Leads\LeadReport::fromPodio($week), static fn($r) => isset($keep[(int)$r['item_id']])));
            $inv = trim((string)($_POST['invoice'] ?? '')) ?: \Leads\LeadReport::nextInvoice();
            $f = \Leads\LeadReport::freeze($week, $rows, $inv, isset($user['id']) ? (int)$user['id'] : null, (string)($_POST['issued'] ?? ''));
            Auth::audit('lead_report_freeze', "week $week: {$f['leads']} leads, \${$f['total']}" . ($f['invoice'] ? " ({$f['invoice']})" : ''));
        } catch (\Throwable $e) {
            View::flash('Podio could not be read: ' . $e->getMessage(), 'err');
        }
        View::redirect('/reports/leads?week=' . $week);

    case $path === '/reports/invoice/settings' && $method === 'POST':
        Auth::require(true);
        \Leads\LeadReport::saveInvoiceSettings($_POST);
        Auth::audit('invoice_settings', 'invoice details saved');
        View::flash('Invoice details saved.');
        View::redirect('/reports');

    case $path === '/reports/invoice/record' && $method === 'POST':
        Auth::require(true);
        $from = (string)($_POST['from'] ?? '');
        $to = (string)($_POST['to'] ?? '');
        $inv = trim((string)($_POST['invoice'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to || $inv === '') {
            View::flash('An invoice number and a valid date range are needed.', 'err');
            View::redirect('/reports');
        }
        try {
            $rows = \Leads\LeadReport::recordInvoice($from, $to, $inv);
            Auth::audit('invoice_record', "$inv: " . count($rows) . " leads, $from to $to");
            View::flash("$inv recorded: " . count($rows) . " leads added $from – $to (Podio #" . implode(', #', array_map(static fn($r) => $r['podio'], $rows)) . ').');
        } catch (\Throwable $e) {
            View::flash('Podio could not be read: ' . $e->getMessage(), 'err');
        }
        View::redirect('/reports');

    case $path === '/reports/leads/unfreeze' && $method === 'POST':
        Auth::require(true);
        $week = \Leads\LeadReport::monday((string)($_POST['week'] ?? 'now'));
        \Leads\LeadReport::unfreeze($week);
        Auth::audit('lead_report_unfreeze', "week $week");
        View::redirect('/reports/leads?week=' . $week);

    // ---------------------------------------------------------------- SMS (Home Detroit, Telnyx)
    case $path === '/sms':
        Auth::require(true);
        if (!Workspace::texts()) {
            View::render('message', ['message' => Workspace::get(Workspace::current())['name'] . ' has no texting in Leads yet: its own number, sending window, templates and planner come next. Switch to Home Detroit in the header to see its SMS.'], 'SMS');
            break;
        }
        $filter = in_array($_GET['f'] ?? '', ['replies', 'unread', 'active', 'stopped', 'all'], true) ? (string)$_GET['f'] : 'replies';
        $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
        $page = max(1, (int)($_GET['p'] ?? 1));
        View::render('sms', [
            'filter' => $filter, 'q' => $q, 'page' => $page, 'counts' => \Leads\Sms::threadCounts($q),
            'threads' => \Leads\Sms::threads($filter, 50, ($page - 1) * 50, $q), 'stats' => \Leads\Sms::stats(), 'settings' => \Leads\Sms::settings(),
            'plan' => Db::one('SELECT * FROM sms_plans WHERE day = ?', [\Leads\Sms::now()->format('Y-m-d')]), 'pool' => \Leads\Sms::poolSize(),
            'draft' => \Leads\SmsPlanner::draft(), 'alerts' => \Leads\Sms::alerts(),
            'configured' => \Leads\Telnyx::configured(), 'inWindow' => \Leads\Sms::inWindow(),
            'job' => Db::one("SELECT * FROM job_state WHERE job = 'sms_send'"), 'autoJob' => Db::one("SELECT * FROM job_state WHERE job = 'sms_plan'"),
            'past' => \Leads\Sms::pastCampaigns(), 'skips' => \Leads\Sms::importSkips(),
            'bridge' => (string)\Leads\Env::get('SMS_HISTORY_BRIDGE_TOKEN', '') !== '',
            'tfMisses' => \Leads\Tracerfy::candidates(),
        ], 'SMS');
        break;

    // ---------------------------------------------------------------- Tracerfy: second skip tracer, approved by an admin
    case $path === '/tracerfy':
        Auth::require(true);
        View::render('tracerfy', [
            'configured' => \Leads\Tracerfy::configured(), 'candidates' => \Leads\Tracerfy::candidates(), 'jobs' => \Leads\Tracerfy::jobs(),
            'balance' => \Leads\Tracerfy::configured() ? \Leads\Tracerfy::balance() : null, 'price' => \Leads\Tracerfy::price(),
            'retry' => \Leads\DmRetry::stats(),
        ], 'Skiptrace');
        break;

    case $path === '/tracerfy/approve' && $method === 'POST':
        Auth::require(true);
        try {
            $type = (string)($_POST['type'] ?? 'advanced');
            $j = \Leads\Tracerfy::approve((int)($_POST['n'] ?? 0), $type, (int)$user['id']);
            Auth::audit('tracerfy_approve', "job {$j['id']}: {$j['leads']} leads, $type, up to $" . number_format($j['max_cost'], 2));
            View::flash("Approved: {$j['leads']} DealMachine misses go to Tracerfy ($type), at most $" . number_format($j['max_cost'], 2)
                . '. The next cron run (within 10 minutes) sends them.');
        } catch (\Throwable $e) {
            View::flash($e->getMessage(), 'err');
        }
        View::redirect('/tracerfy');

    case $path === '/tracerfy/cancel' && $method === 'POST':
        Auth::require(true);
        View::flash(\Leads\Tracerfy::cancel((int)($_POST['id'] ?? 0)) ? 'Cancelled: nothing was sent to Tracerfy.' : 'Only a job not sent yet can be cancelled.', 'ok');
        View::redirect('/tracerfy');

    case $path === '/sms/import' && $method === 'POST':
        Auth::require(true);
        $n = \Leads\Sms::importCampaigns((array)($_POST['ids'] ?? []));
        Auth::audit('sms_import', "$n numbers from campaigns " . implode(',', array_map('intval', (array)($_POST['ids'] ?? []))));
        View::flash($n ? "Checking $n numbers against the SMS app. Those who never replied get their next follow-up in the sending window"
            . (\Leads\Sms::setting('sms_enabled') === '1' ? '.' : ' once sending is turned on.') : 'Nothing new to check in those campaigns.');
        View::redirect('/sms');

    case $path === '/sms/settings' && $method === 'POST':
        Auth::require(true);
        $was = \Leads\Sms::setting('sms_enabled');
        \Leads\Sms::saveSettings($_POST);
        Auth::audit('sms_settings', 'sending ' . (\Leads\Sms::setting('sms_enabled') === '1' ? 'on' : 'off') . ', auto ' . (\Leads\Sms::setting('sms_auto') === '1' ? 'on' : 'off'));
        \Leads\Sms::workerWatchdog(); // turning sending on starts the sender right away
        View::flash('SMS settings saved.' . ($was !== \Leads\Sms::setting('sms_enabled') ? ' Sending is now ' . (\Leads\Sms::setting('sms_enabled') === '1' ? 'ON.' : 'OFF.') : ''));
        View::redirect('/sms');

    case $path === '/sms/thread':
        Auth::require(true);
        $phone = \Leads\Telnyx::phone10((string)($_GET['phone'] ?? ''));
        $thread = Db::one('SELECT * FROM sms_threads WHERE phone = ?', [$phone]);
        Db::run('UPDATE sms_threads SET unread = 0 WHERE phone = ?', [$phone]);
        $props = \Leads\PodioSeller::properties($phone);
        $optedOut = (bool)Db::val("SELECT 1 FROM opt_outs WHERE value = ? AND kind = 'phone'", [$phone]);
        $pushed = Db::one('SELECT * FROM podio_pushes WHERE phone = ? ORDER BY id DESC LIMIT 1', [$phone]);
        View::render('sms_thread', ['phone' => $phone, 'thread' => $thread, 'messages' => \Leads\Sms::messages($phone), 'props' => $props,
            'optedOut' => $optedOut, 'pushed' => $pushed], 'Texts with ' . phone_fmt($phone));
        break;

    case $path === '/sms/reply' && $method === 'POST':
        Auth::require(true);
        $phone = \Leads\Telnyx::phone10((string)($_POST['phone'] ?? ''));
        try {
            \Leads\Sms::reply($phone, (string)($_POST['text'] ?? ''), $user);
            View::flash('Text sent.');
        } catch (\Throwable $e) {
            View::flash('Not sent: ' . $e->getMessage(), 'err');
        }
        View::redirect('/sms/thread?phone=' . $phone);

    case $path === '/sms/delete' && $method === 'POST':
        Auth::require(true);
        $phone = \Leads\Telnyx::phone10((string)($_POST['phone'] ?? ''));
        $r = \Leads\Sms::deleteConversation($phone, !empty($_POST['podio']), !empty($_POST['again']));
        if (!$r) {
            View::flash('Not a valid number.', 'err');
            View::redirect('/sms');
        }
        Auth::audit('sms_delete', $phone . ': ' . json_encode($r));
        View::flash('Conversation with ' . phone_fmt($phone) . ' deleted (' . $r['texts'] . ' texts'
            . (isset($r['podio']) ? ', Podio record removed' : '') . (isset($r['campaigns']) ? ', can be texted again' : '') . '). The opt-out list is unchanged.');
        View::redirect('/sms' . (!empty($_POST['back']) && str_starts_with((string)$_POST['back'], '?') ? (string)$_POST['back'] : ''));

    case $path === '/sms/stop' && $method === 'POST':
        Auth::require(true);
        $phone = \Leads\Telnyx::phone10((string)($_POST['phone'] ?? ''));
        \Leads\Sms::stop($phone, 'manual');
        if (!empty($_POST['optout'])) {
            \Leads\Sms::optOut($phone, 'Opted out by ' . $user['email']);
        }
        Auth::audit('sms_stop', $phone . (!empty($_POST['optout']) ? ' + opt-out' : ''));
        View::flash('Follow-ups stopped' . (!empty($_POST['optout']) ? ' and the number is on the opt-out list.' : '.'));
        View::redirect('/sms/thread?phone=' . $phone);

    case $path === '/sms/auto' && $method === 'POST':
        // top-bar play / pause: automatic texting (master switch) and the planner together
        Auth::require(true);
        $play = ($_POST['do'] ?? '') === 'play';
        $wsId = Workspace::current();
        $back = (string)($_POST['back'] ?? '/');
        $back = str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : '/';
        if (!Workspace::texts($wsId)) {
            View::flash(Workspace::get($wsId)['name'] . ' has no texting in Leads yet.', 'error');
            View::redirect($back);
        }
        Workspace::setSetting($wsId, 'sms_enabled', $play ? '1' : '0');
        Workspace::setSetting($wsId, 'sms_auto', $play ? '1' : '0');
        Auth::audit('sms_auto_' . ($play ? 'play' : 'pause'), 'top bar · ' . Workspace::get($wsId)['name']);
        if ($play) {
            try {
                \Leads\Sms::workerWatchdog(); // start sending right away when inside the window
            } catch (\Throwable) {
            }
        }
        $wsName = Workspace::get($wsId)['name'];
        View::flash($play ? "Auto mode ON for $wsName: texting (" . \Leads\Sms::windowLabel() . ') and the planner are running.'
            : "Auto mode PAUSED for $wsName: no automatic texts and no planner traces until you press play. Queued texts wait; replies still come in.");
        View::redirect($back);

    case $path === '/sms/test' && $method === 'POST':
        Auth::require(true);
        $phone = \Leads\Telnyx::phone10((string)($_POST['phone'] ?? ''));
        try {
            if (strlen($phone) !== 10) {
                throw new \InvalidArgumentException('Enter a 10-digit number.');
            }
            $text = \Leads\Sms::render(0, ['first_name' => 'Test', 'address' => '123 Test St, Detroit, MI 48201']);
            $res = \Leads\Telnyx::send($phone, $text);
            Db::run("INSERT INTO sms_messages (phone, direction, body, status, telnyx_id, from_number, user_id, created_at) VALUES (?, 'outbound', ?, 'sent', ?, ?, ?, UTC_TIMESTAMP())",
                [$phone, $text, $res['id'], \Leads\Telnyx::from(), $user['id']]); // the main number
            Auth::audit('sms_test', $phone);
            View::flash('Test text sent to ' . phone_fmt($phone) . '. Its delivery status shows on the thread once Telnyx reports it.');
        } catch (\Throwable $e) {
            View::flash('Test failed: ' . $e->getMessage(), 'err');
        }
        View::redirect('/sms/thread?phone=' . $phone);

    case $path === '/campaigns/new':
        $f = LeadQuery::filters($_GET);
        $list = !empty($_GET['list']) ? Db::one('SELECT id, name FROM saved_lists WHERE id = ?', [(int)$_GET['list']]) : null;
        $sug = (string)($_GET['s'] ?? '');
        $source = $list['name'] ?? (\Leads\Suggestions::all()[$sug]['name'] ?? 'Leads search');
        $preview = Campaigns::preview($f, $user, $baseUrl);
        View::render('campaign_new', compact('f', 'list', 'sug', 'source', 'preview'), 'New SMS campaign');
        break;

    case $path === '/campaigns/create' && $method === 'POST':
        $f = LeadQuery::filters($_POST);
        $list = !empty($_POST['list']) ? Db::one('SELECT id, name FROM saved_lists WHERE id = ?', [(int)$_POST['list']]) : null;
        $source = $list['name'] ?? (\Leads\Suggestions::all()[(string)($_POST['s'] ?? '')]['name'] ?? 'Leads search');
        $c = Campaigns::create($f, $user, (string)($_POST['name'] ?? ''), $source, !empty($_POST['include_texted']), $baseUrl);
        if ($c['numbers'] === 0) {
            Db::run('DELETE FROM campaigns WHERE id = ?', [$c['id']]);
            View::flash('No numbers to text with these filters: every textable number was already texted (tick "Include numbers already texted" for a follow-up) or there are no traced leads.', 'err');
            View::redirect('/campaigns/new?' . Lists::query($f) . ($list ? '&list=' . (int)$list['id'] : ''));
        }
        if ($list) {
            Db::run('UPDATE saved_lists SET last_exported_at = UTC_TIMESTAMP(), last_new = 0 WHERE id = ?', [$list['id']]);
        }
        Auth::audit('campaign_created', "campaign {$c['id']}: {$c['numbers']} numbers, {$c['properties']} leads " . json_encode($f));
        View::flash("Campaign created: {$c['numbers']} numbers for {$c['properties']} properties. The CSV is downloading.");
        View::redirect('/campaign?id=' . $c['id'] . '&download=1');

    case $path === '/campaign':
        $campaign = Campaigns::find((int)($_GET['id'] ?? 0));
        if (!$campaign) {
            http_response_code(404);
            View::render('message', ['message' => 'Campaign not found.'], 'Not found');
            break;
        }
        if ($campaign['status'] === 'draft') {
            $leads = Campaigns::draftLeads((int)$campaign['id']);
            $counts = Campaigns::draftCounts((int)$campaign['id'], $user, $baseUrl, $leads);
            View::render('campaign_draft', compact('campaign', 'leads', 'counts'), $campaign['name']);
            break;
        }
        $leads = Campaigns::leads((int)$campaign['id']);
        View::render('campaign', compact('campaign', 'leads'), $campaign['name']);
        break;

    case $path === '/campaign/rename' && $method === 'POST':
        Campaigns::rename((int)($_POST['id'] ?? 0), (string)($_POST['name'] ?? ''));
        View::flash('Campaign renamed.');
        View::redirect('/campaign?id=' . (int)($_POST['id'] ?? 0));

    case $path === '/campaign.csv':
        $campaign = Campaigns::find((int)($_GET['id'] ?? 0));
        if (!$campaign) {
            http_response_code(404);
            exit;
        }
        $rows = Campaigns::rows((int)$campaign['id'], $user, $baseUrl);
        Auth::audit('export_sms', count($rows) . " numbers, campaign {$campaign['id']}");
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($campaign['name'])), '-');
        \Leads\Exports::send('sms-' . $slug . '-' . date('Ymd-His', (int)strtotime($campaign['created_at'] . ' UTC')) . '.csv', \Leads\Exports::SMS_COLUMNS, $rows);

    case $path === '/export.csv':
        $f = LeadQuery::filters($_GET);
        [$where, $params] = LeadQuery::where($f, $user);
        $rows = Db::all("SELECT p.*, xc.name AS exclusive_client FROM properties p LEFT JOIN clients xc ON xc.id = p.exclusive_client_id WHERE $where ORDER BY " . LeadQuery::order($f['sort']) . ' LIMIT 5000', $params);
        $list = !empty($_GET['list']) ? Db::one('SELECT id, name FROM saved_lists WHERE id = ?', [(int)$_GET['list']]) : null;
        if ($list) {
            Db::run('UPDATE saved_lists SET last_exported_at = UTC_TIMESTAMP(), last_new = 0 WHERE id = ?', [$list['id']]);
        }
        Auth::audit('export_csv', count($rows) . ' rows ' . ($list ? "list {$list['id']} {$list['name']} " : '') . json_encode($f));
        header('Content-Type: text/csv; charset=utf-8');
        $slug = $list ? preg_replace('/[^a-z0-9]+/', '-', strtolower($list['name'])) . '-' : '';
        header('Content-Disposition: attachment; filename="leads-' . $slug . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'wb');
        fputcsv($out, ['parcel_id', 'score', 'address', 'city', 'zip', 'owner', 'owner_mailing_address', 'owner_mailing_city', 'owner_mailing_state', 'owner_mailing_zip',
            'absentee', 'est_value', 'equity_pct', 'loan_balance', 'motivators', 'score_reasons', 'contact_1', 'phone_1', 'phone_1_type', 'phone_2', 'phone_2_type', 'phone_3', 'phone_3_type', 'email_1', 'email_2',
            'status', 'exclusive_client', 'delivered_at', 'delivery_channel'], ',', '"', '\\');
        foreach ($rows as $p) {
            $sig = Db::all('SELECT type, source_ref, event_date, amount FROM signals WHERE parcel_id = ? AND active = 1', [$p['parcel_id']]);
            $sigTxt = implode(' | ', array_map([Motivators::class, 'label'], Motivators::evaluate($p, $sig)));
            $contact = Db::one("SELECT * FROM contacts WHERE parcel_id = ? ORDER BY contact_type = 'owner' DESC, id LIMIT 1", [$p['parcel_id']]);
            $phones = $emails = [];
            if ($contact) {
                $phones = Db::all('SELECT ph.number, ph.phone_type FROM phones ph LEFT JOIN opt_outs o ON o.value = ph.number WHERE ph.contact_id = ? AND COALESCE(ph.is_dnc,0) = 0 AND o.id IS NULL ORDER BY (ph.phone_type = \'wireless\') DESC, ph.confidence DESC LIMIT 3', [$contact['id']]);
                $emails = Db::all('SELECT em.address FROM emails em LEFT JOIN opt_outs o ON o.value = em.address WHERE em.contact_id = ? AND o.id IS NULL ORDER BY em.confidence DESC LIMIT 2', [$contact['id']]);
            }
            $row = [$p['parcel_id'], $p['score'], $p['address'], $p['municipality'], $p['zip'], $p['owner1'], $p['mail_address'], $p['mail_city'], $p['mail_state'], $p['mail_zip'],
                ($p['is_absentee'] || $p['dm_owner_occupied'] === 0) ? 'yes' : 'no', $p['dm_estimated_value'], $p['dm_equity_pct'], $p['dm_loan_balance'], $sigTxt, $p['score_reasons'],
                $contact['full_name'] ?? ''];
            for ($i = 0; $i < 3; $i++) {
                $row[] = isset($phones[$i]) ? phone_fmt($phones[$i]['number']) : '';
                $row[] = $phones[$i]['phone_type'] ?? '';
            }
            $row[] = $emails[0]['address'] ?? '';
            $row[] = $emails[1]['address'] ?? '';
            array_push($row, Pipeline::label($p['status']), $p['exclusive_client'] ?? '', $p['delivered_at'] ? when($p['delivered_at'], 'Y-m-d H:i T') : '', $p['delivery_channel'] ?? '');
            fputcsv($out, $row, ',', '"', '\\');
        }
        fclose($out);
        exit;

    case $path === '/admin':
        Auth::require(true);
        $users = Db::all('SELECT u.*, c.name AS client_name FROM users u LEFT JOIN clients c ON c.id = u.client_id ORDER BY u.id');
        $clients = Db::all('SELECT c.*, (c.dm_api_key_enc IS NOT NULL) AS has_key FROM clients c ORDER BY c.id');
        $settings = ['trace_min_score' => Db::setting('trace_min_score', '50'), 'monthly_credit_cap' => Db::setting('monthly_credit_cap', '15000'), 'auto_trace' => Db::setting('auto_trace', '1')];
        $jobs = Db::all('SELECT * FROM job_state ORDER BY job');
        $audit = Db::all('SELECT a.*, u.email FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 30');
        $optouts = Db::all('SELECT * FROM opt_outs ORDER BY id DESC LIMIT 50');
        $apiKeys = \Leads\Api::tokens();
        $newApiKey = $_SESSION['new_api_key'] ?? null;
        unset($_SESSION['new_api_key']);
        View::render('admin', compact('users', 'clients', 'settings', 'jobs', 'audit', 'optouts', 'apiKeys', 'newApiKey', 'baseUrl'), 'Admin');
        break;

    case $path === '/admin/user' && $method === 'POST':
        Auth::require(true);
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') {
            View::flash('Enter a valid email and a password.', 'err');
            View::redirect('/admin');
        }
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'client';
        $cid = (int)($_POST['client_id'] ?? 0) ?: null;
        Db::run(
            'INSERT INTO users (email, name, password_hash, role, client_id, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE name = VALUES(name), password_hash = VALUES(password_hash), role = VALUES(role), client_id = VALUES(client_id), failed_logins = 0, locked_until = NULL',
            [$email, trim((string)($_POST['name'] ?? '')) ?: $email, password_hash($pass, PASSWORD_DEFAULT), $role, $cid]
        );
        Auth::audit('user_saved', "$email ($role)");
        View::flash("User saved: $email");
        View::redirect('/admin');

    case $path === '/admin/client' && $method === 'POST':
        Auth::require(true);
        $cid = (int)($_POST['client_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        if ($cid === 0 && $name !== '') {
            Db::run('INSERT IGNORE INTO clients (name, created_at) VALUES (?, UTC_TIMESTAMP())', [$name]);
            $cid = (int)Db::val('SELECT id FROM clients WHERE name = ?', [$name]);
        }
        if ($cid) {
            $key = trim((string)($_POST['dm_key'] ?? ''));
            if ($key !== '') {
                Db::run('UPDATE clients SET dm_api_key_enc = ? WHERE id = ?', [\Leads\Crypto::encrypt($key), $cid]);
            }
            if (!empty($_POST['clear_key'])) {
                Db::run('UPDATE clients SET dm_api_key_enc = NULL WHERE id = ?', [$cid]);
            }
            $cap = trim((string)($_POST['cap'] ?? ''));
            Db::run('UPDATE clients SET monthly_credit_cap = ? WHERE id = ?', [$cap === '' ? null : max(0, (int)$cap), $cid]);
            Auth::audit('client_saved', "client $cid");
            View::flash('Client saved.');
        }
        View::redirect('/admin');

    case $path === '/admin/settings' && $method === 'POST':
        Auth::require(true);
        Db::setSetting('trace_min_score', (string)max(0, min(100, (int)($_POST['trace_min_score'] ?? 50))));
        Db::setSetting('monthly_credit_cap', (string)max(0, (int)($_POST['monthly_credit_cap'] ?? 15000)));
        Db::setSetting('auto_trace', !empty($_POST['auto_trace']) ? '1' : '0');
        Db::setSetting('slack_channel', trim((string)($_POST['slack_channel'] ?? '')));
        $slackMsg = '';
        $tok = trim((string)($_POST['slack_bot_token'] ?? ''));
        if (!empty($_POST['slack_bot_token_clear'])) {
            Db::setSetting('slack_bot_token_enc', '');
        } elseif ($tok !== '') {
            Db::setSetting('slack_bot_token_enc', \Leads\Crypto::encrypt($tok));
            $auth = \Leads\Slack::api('auth.test', []);
            $slackMsg = !empty($auth['ok']) ? ' Slack token works (bot ' . ($auth['user'] ?? '?') . ' in ' . ($auth['team'] ?? '?') . ').' : ' Slack token rejected: ' . ($auth['error'] ?? '?') . '.';
        }
        Auth::audit('settings_saved', json_encode($_POST['trace_min_score'] ?? null));
        View::flash('Settings saved.' . $slackMsg);
        View::redirect('/admin');

    // Claude access keys (docs/claude.md): the key is shown once, only its hash is kept
    case $path === '/admin/api-key' && $method === 'POST':
        Auth::require(true);
        $key = \Leads\Api::createToken((string)($_POST['name'] ?? ''), (int)$user['id'], !empty($_POST['can_spend']));
        Auth::audit('api_key_created', mb_substr(trim((string)($_POST['name'] ?? '')), 0, 80) . (!empty($_POST['can_spend']) ? ' (can spend)' : ''));
        $_SESSION['new_api_key'] = $key;
        View::redirect('/admin#claude');

    case $path === '/admin/api-key/revoke' && $method === 'POST':
        Auth::require(true);
        \Leads\Api::revokeToken((int)($_POST['id'] ?? 0));
        Auth::audit('api_key_revoked', (string)(int)($_POST['id'] ?? 0));
        View::flash('Access key revoked: it stops working at once.');
        View::redirect('/admin#claude');

    case $path === '/admin/api-cap' && $method === 'POST':
        Auth::require(true);
        Db::setSetting('api_spend_daily_cap', (string)round(max(0, min(1000, (float)($_POST['cap'] ?? 25))), 2));
        Auth::audit('api_cap_saved', (string)Db::setting('api_spend_daily_cap'));
        View::flash('Claude daily spending cap saved.');
        View::redirect('/admin#claude');

    case $path === '/admin/reply-card.json' && $method === 'POST':
        // re-posts the Slack reply card (property + owner) for a number's latest reply
        Auth::require(true);
        header('Content-Type: application/json');
        $phone = \Leads\Telnyx::phone10((string)($_POST['phone'] ?? ''));
        $in = Db::one("SELECT body FROM sms_messages WHERE phone = ? AND direction = 'inbound' ORDER BY id DESC LIMIT 1", [$phone]);
        if (!$in) {
            echo json_encode(['error' => 'no reply from that number']);
            exit;
        }
        $card = empty($_POST['note_only']) ? Sms::replyCard($phone, (string)$in['body'], (array)Db::one('SELECT * FROM sms_threads WHERE phone = ?', [$phone])) : null;
        // replace=1: also delete other cards for this number (e.g. the SMS app's older format), keeping Leads' card
        $removed = null;
        if ($card !== null && !empty($_POST['replace'])) {
            $removed = \Leads\Slack::removeOtherCards($phone, (string)Db::val('SELECT slack_ts FROM sms_threads WHERE phone = ?', [$phone]));
        }
        // already in Podio: the "In Podio" note goes into the (new) card's thread
        $push = Db::one('SELECT seller_url FROM podio_pushes WHERE phone = ? ORDER BY id DESC LIMIT 1', [$phone]);
        $note = false;
        if ($push) {
            $props = \Leads\PodioSeller::properties($phone);
            $note = \Leads\PodioSeller::slackNote($phone, (string)$push['seller_url'], trim((string)($props[0]['full_name'] ?? '')));
        }
        echo json_encode(['posted' => $card !== null, 'has_property' => str_contains((string)json_encode($card), 'Property:*'), 'in_podio' => (bool)$push, 'note_posted' => $note, 'removed' => $removed]);
        exit;

    case $path === '/admin/health.json':
        // the 7:30 system check, now (POST also posts it to Slack)
        Auth::require(true);
        header('Content-Type: application/json');
        [$ok, $text] = \Leads\Health::report();
        if ($method === 'POST') {
            Sms::alert($text, null, $ok ? ':white_check_mark: ' : ':warning: ');
        }
        echo json_encode(['ok' => $ok, 'text' => $text, 'posted' => $method === 'POST'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;

    case $path === '/admin/projection.json':
        // read-only numbers for a Home Detroit supply/yield projection
        Auth::require(true);
        header('Content-Type: application/json');
        $q = static fn(string $sql, array $p = []) => Db::all($sql, $p);
        [$ew, $ep] = Sms::eligibleWhere();
        $out = [
            'yields' => \Leads\SmsPlanner::yields(),
            'trace_rates' => \Leads\SmsPlanner::traceRates(),
            'traceable_now' => \Leads\SmsPlanner::traceableCount(),
            'min_score' => Sms::setting('sms_min_score'),
            'traceable_by_score' => $q("SELECT CASE WHEN p.score >= 60 THEN '60+' WHEN p.score >= 40 THEN '40-59' WHEN p.score >= 25 THEN '25-39' ELSE '<25' END AS band, COUNT(*) AS n
                                        FROM properties p WHERE $ew AND p.traced_at IS NULL GROUP BY band", $ep),
            'traceable_by_county' => $q("SELECT p.county, COUNT(*) AS n FROM properties p WHERE $ew AND p.traced_at IS NULL GROUP BY p.county", $ep),
            'traced_ready' => count(\Leads\SmsPlanner::tracedLeads(20000)),
            'untraced_any_score' => (function () {
                [$w, $p] = \Leads\LeadQuery::where(\Leads\LeadQuery::filters(['ws' => \Leads\Workspace::DETROIT, 'view' => 'pool', 'status' => 'new', 'min' => 0, 'all' => ['individual'], 'texted' => 'never']));
                return Db::all("SELECT CASE WHEN p.score >= 50 THEN '50+' WHEN p.score >= 35 THEN '35-49' WHEN p.score >= 20 THEN '20-34' ELSE '<20' END AS band, p.county, COUNT(*) AS n
                                FROM properties p WHERE $w AND p.traced_at IS NULL GROUP BY band, p.county", $p);
            })(),
            'ws1_properties' => $q("SELECT is_excluded, (traced_at IS NOT NULL) AS traced, COUNT(*) AS n FROM properties WHERE workspace_id = 1 GROUP BY is_excluded, traced"),
            'exclude_reasons' => $q("SELECT exclude_reason, COUNT(*) AS n FROM properties WHERE workspace_id = 1 AND is_excluded = 1 GROUP BY exclude_reason ORDER BY n DESC LIMIT 12"),
            'threads' => $q("SELECT state, step, COUNT(*) AS n FROM sms_threads GROUP BY state, step"),
            'texts_by_day' => $q("SELECT DATE(CONVERT_TZ(created_at,'+00:00','-05:00')) AS d, SUM(direction='outbound') AS sent, SUM(direction='inbound') AS replies FROM sms_messages WHERE created_at > UTC_TIMESTAMP() - INTERVAL 21 DAY GROUP BY d ORDER BY d"),
            'podio_by_day' => $q("SELECT DATE(CONVERT_TZ(created_at,'+00:00','-05:00')) AS d, COUNT(DISTINCT phone) AS n FROM podio_pushes WHERE created_at > UTC_TIMESTAMP() - INTERVAL 30 DAY GROUP BY d ORDER BY d"),
            'podio_total' => Db::val('SELECT COUNT(DISTINCT phone) FROM podio_pushes'),
            'credits_by_type' => $q("SELECT trigger_type, SUM(submitted) AS leads, SUM(credits_used) AS credits FROM skiptrace_runs WHERE created_at > UTC_TIMESTAMP() - INTERVAL 30 DAY GROUP BY trigger_type"),
            'dm' => ['remaining' => Db::setting('dm_credits_remaining'), 'used' => Db::setting('dm_credits_used'), 'cycle_end' => Db::setting('dm_cycle_end')],
            'plans' => $q('SELECT * FROM sms_plans ORDER BY day DESC LIMIT 5'),
            'settings' => array_combine($k = ['sms_target_leads', 'sms_daily_cap', 'sms_explore_pct', 'sms_credits_day', 'sms_min_stack'], array_map(static fn($x) => Sms::setting($x), $k)),
        ];
        echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;

    case $path === '/admin/dm-usage.json':
        // DealMachine's own view of the account: plan credits, used, remaining, billing cycle (read-only)
        Auth::require(true);
        header('Content-Type: application/json');
        try {
            echo json_encode(SkipTrace::syncUsage() + ['leads_used_this_cycle' => SkipTrace::creditsUsedThisMonth(), 'leads_cap' => SkipTrace::monthlyCap(null)], JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit;

    case $path === '/admin/sms-import.json' && $method === 'POST':
        // checks past-campaign numbers against the SMS app for ~45 s (the cron does ~25 per run); call until pending = 0
        Auth::require(true);
        ignore_user_abort(true);
        $res = Sms::processImports(microtime(true) + 45);
        header('Content-Type: application/json');
        echo json_encode(['result' => $res, 'pending' => (int)Db::val("SELECT COUNT(*) FROM sms_imports WHERE state = 'pending' AND tries < 5"),
            'queued' => (int)Db::val("SELECT COUNT(*) FROM sms_imports WHERE state = 'queued'")]);
        exit;

    case $path === '/admin/run.json' && $method === 'POST':
        // one ~50 s round of jobs; the Admin page calls this repeatedly until `pending` is empty
        Auth::require(true);
        ignore_user_abort(true);
        $budget = max(20, min(50, ((int)ini_get('max_execution_time') ?: 60) - 10));
        $log = (new Jobs($budget))->run();
        $pending = Jobs::pending();
        Auth::audit('run_jobs', implode(' · ', $log));
        header('Content-Type: application/json');
        echo json_encode(['log' => $log, 'pending' => $pending, 'done' => !$pending, 'time' => when(gmdate('Y-m-d H:i:s'), 'g:i:s a T')]);
        exit;

    case $path === '/admin/run' && $method === 'POST':
        Auth::require(true);
        $budget = max(20, min(50, ((int)ini_get('max_execution_time') ?: 60) - 10));
        $log = (new Jobs($budget))->run();
        View::flash('Ran jobs: ' . implode(' · ', $log) ?: 'nothing to do');
        View::redirect('/admin');

    // ---------------------------------------------------------------- New Podio Seller (Slack button / lead page)
    case $path === '/podio/new':
        Auth::require(true);
        $phone = \Leads\PodioSeller::phone10((string)($_GET['phone'] ?? ''));
        $messages = strlen($phone) === 10 ? \Leads\PodioSeller::messages($phone) : [];
        $r = \Leads\PodioSeller::draft($phone, isset($_GET['pid']) && $_GET['pid'] !== '' ? (string)$_GET['pid'] : null, (string)($_GET['address'] ?? ''), $messages, (string)($_GET['reply'] ?? ''));
        View::render('podio', $r + ['error' => null, 'done' => null, 'configured' => \Leads\Podio::configured()], 'New Podio Seller');
        break;

    case $path === '/podio/create' && $method === 'POST':
        Auth::require(true);
        $d = ['phone' => (string)($_POST['phone'] ?? ''), 'parcel_id' => (string)($_POST['parcel_id'] ?? '')];
        foreach (array_keys(\Leads\PodioSeller::FORM) as $k) {
            $d[$k] = trim((string)($_POST[$k] ?? ''));
        }
        $phone = \Leads\PodioSeller::phone10($d['phone']);
        $done = $error = null;
        try {
            $done = \Leads\PodioSeller::create($d, $user);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            \Leads\Log::error('podio create: ' . $error);
        }
        $pushed = Db::one('SELECT * FROM podio_pushes WHERE phone = ? ORDER BY id DESC LIMIT 1', [$phone]);
        View::render('podio', ['draft' => $d, 'choices' => \Leads\PodioSeller::properties($phone), 'pushed' => $done ? null : $pushed, 'messages' => [],
            'error' => $error, 'done' => $done, 'configured' => \Leads\Podio::configured()], 'New Podio Seller');
        break;

    case $path === '/podio/check':
        Auth::require(true);
        $check = ['configured' => \Leads\Podio::configured(), 'apps' => [], 'error' => null];
        if ($check['configured']) {
            try {
                if (!empty($_GET['refresh'])) {
                    Db::run("DELETE FROM settings WHERE `key` LIKE 'podio_app_%'");
                }
                $sample = \Leads\PodioSeller::draft('0000000000');
                $check['apps'] = [
                    ['app' => \Leads\Podio::app(\Leads\PodioSeller::contactsApp()), 'want' => array_keys(\Leads\PodioSeller::contactValues($sample['draft']))],
                    ['app' => \Leads\Podio::app(\Leads\PodioSeller::sellerApp()), 'want' => array_keys(\Leads\PodioSeller::sellerValues($sample['draft'], 0))],
                ];
            } catch (\Throwable $e) {
                $check['error'] = $e->getMessage();
            }
        }
        View::render('podio_check', $check, 'Podio connection');
        break;

    case $path === '/admin/optout-remove' && $method === 'POST':
        Auth::require(true);
        Db::run('DELETE FROM opt_outs WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
        View::redirect('/admin');

    default:
        http_response_code(404);
        View::render('message', ['message' => 'Page not found.'], 'Not found');
}
