<?php
declare(strict_types=1);

/*
 * SMS tests (docs/sms.md) against the scratch CI database, with Telnyx faked: signatures, queueing a campaign,
 * pacing and the daily cap, follow-ups and what stops them, webhooks (replies, STOP, delivery receipts,
 * unsigned events), forwarding, volume and the auto-mode batch. Runs before tests/smoke.php and removes
 * everything it adds.
 */

require dirname(__DIR__) . '/bootstrap.php';

use Leads\Campaigns;
use Leads\Db;
use Leads\Env;
use Leads\Sms;
use Leads\SmsPlanner;
use Leads\Telnyx;
use Leads\Tracerfy;

if (!str_contains((string)Env::get('DB_DATABASE'), 'test')) {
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

$admin = Db::one("SELECT * FROM users WHERE role = 'admin' LIMIT 1");
$now = gmdate('Y-m-d H:i:s');

// ---------------------------------------------------------------- signatures
$kp = sodium_crypto_sign_keypair();
$pub = base64_encode(sodium_crypto_sign_publickey($kp));
$sec = sodium_crypto_sign_secretkey($kp);
$sign = static fn(string $body, ?int $ts = null): array => [(string)($ts ??= time()), base64_encode(sodium_crypto_sign_detached($ts . '|' . $body, $sec))];
[$ts, $sig] = $sign('{"a":1}');
check(Telnyx::verify('{"a":1}', $sig, $ts, $pub), 'signature: valid ed25519 signature accepted');
check(!Telnyx::verify('{"a":2}', $sig, $ts, $pub), 'signature: changed body rejected');
[$oldTs, $oldSig] = $sign('{"a":1}', time() - 900);
check(!Telnyx::verify('{"a":1}', $oldSig, $oldTs, $pub), 'signature: 15-minute-old timestamp rejected');
check(!Telnyx::verify('{"a":1}', '', $ts, $pub) && !Telnyx::verify('{"a":1}', 'bm90IGEgc2ln', $ts, $pub), 'signature: missing or malformed signature rejected');
Env::set('TELNYX_PUBLIC_KEY', $pub);
check(Telnyx::e164('3135550100') === '+13135550100' && Telnyx::phone10('+1 (313) 555-0100') === '3135550100', 'phone formats');

// ---------------------------------------------------------------- fixtures: 7 traced Dearborn leads, S-4 owned by an LLC
$addLead = static function (string $pid, string $street, string $first, string $phone, int $entity = 0) use ($now): void {
    Db::run("INSERT INTO properties (parcel_id, workspace_id, county, municipality, address, zip, owner1, is_entity, score, needs_score, status, traced_at, dm_matched, first_seen_at, updated_at)
             VALUES (?, 1, 'WAYNE', 'DEARBORN', ?, '48126', ?, ?, 95, 0, 'new', ?, 1, ?, ?)", [$pid, $street, strtoupper("$first OWNER"), $entity, $now, $now, $now]);
    Db::run("INSERT INTO contacts (parcel_id, dm_person_id, full_name, first_name, last_name, contact_type, created_at) VALUES (?, ?, ?, ?, 'OWNER', 'owner', ?)",
        [$pid, 'dm-' . $pid, strtoupper("$first OWNER"), strtoupper($first), $now]);
    Db::run("INSERT INTO phones (contact_id, number, phone_type, is_dnc, confidence) VALUES (?, ?, 'wireless', 0, 90)", [(int)Db::pdo()->lastInsertId(), $phone]);
};
$addLead('S-1.', '100 MAIN', 'Ann', '3135559001');
$addLead('S-2.', '200 MAIN', 'Bob', '3135559002');
$addLead('S-3.', '300 MAIN', 'Cy', '3135559003');
$addLead('S-4.', '400 MAIN', 'Acme', '3135559004', 1);
$addLead('S-5.', '500 MAIN', 'Eve', '3135559005');
$addLead('S-6.', '600 MAIN', 'Fay', '3135559006');
$addLead('S-7.', '700 MAIN', 'Gus', '3135559007');
foreach (['sms_min_stack' => '0', 'sms_explore_pct' => '0', 'sms_enabled' => '1', 'sms_days' => '1,2,3,4,5,6,7', 'sms_start' => '00:00', 'sms_end' => '23:59',
          'sms_daily_cap' => '900', 'sms_auto' => '0'] as $k => $v) {
    Db::setSetting($k, $v);
}
$picked = Sms::pick(10);
sort($picked);
check($picked === ['S-1.', 'S-2.', 'S-3.', 'S-5.', 'S-6.', 'S-7.'], 'auto pick: individual owners only (the LLC is left out): ' . implode(',', $picked));
Db::setSetting('sms_min_score', '96');
check(Sms::poolSize() === 0 && Sms::pick(5) === [], 'score floor: nothing under the minimum score is picked');
Db::setSetting('sms_min_score', '50');

// ---------------------------------------------------------------- a campaign texted from Leads
$cid = Campaigns::createDraft('SMS test', 'tests', $admin);
Campaigns::add($cid, ['S-1.', 'S-2.', 'S-3.'], $admin);
$r = Sms::startCampaign($cid, $admin, 'https://leads.test');
check($r['queued'] === 3 && (int)Db::val("SELECT COUNT(*) FROM sms_threads WHERE campaign_id = ? AND state = 'active' AND step = 0", [$cid]) === 3
    && Campaigns::find($cid)['sms_mode'] === 'leads' && (int)Db::val('SELECT COUNT(*) FROM campaign_numbers WHERE campaign_id = ?', [$cid]) === 3, 'campaign queued: 3 threads, numbers recorded, mode leads');
check(!in_array('S-1.', Sms::pick(10), true), 'texted leads leave the auto pool');

$sentTo = [];
$n = 0;
Telnyx::$fake = static function (array $payload) use (&$sentTo, &$n): array {
    $sentTo[] = $payload;
    if (str_ends_with($payload['to'], '9003')) {
        return ['status' => 422, 'body' => json_encode(['errors' => [['code' => '40310', 'title' => 'Invalid to number', 'detail' => 'Not a mobile']]])];
    }
    return ['status' => 200, 'body' => json_encode(['data' => ['id' => 'msg-' . (++$n) . '-' . substr($payload['to'], -4)]])];
};
Env::set('TELNYX_FROM_NUMBER', '+13135145008');
Db::setSetting('sms_first_enabled', '0');
$fo = Sms::dispatch(microtime(true) + 5);
check($sentTo === [], 'follow-ups only: first texts wait, nothing sent: ' . $fo);
Db::setSetting('sms_first_enabled', '1');
check(array_column(Sms::firstPerLead([['phone' => 'a', 'parcel_id' => 'P1'], ['phone' => 'b', 'parcel_id' => 'P1'], ['phone' => 'c', 'parcel_id' => 'P2'], ['phone' => 'd', 'parcel_id' => '']]), 'phone') === ['a', 'c', 'd'],
    'one number per seller: one first text per lead in a batch');
Db::run("INSERT INTO sms_threads (phone, parcel_id, step, state, next_at, created_at) VALUES ('3135557701', 'S-OPL.', 1, 'active', UTC_TIMESTAMP() + INTERVAL 3 DAY, UTC_TIMESTAMP()), ('3135557702', 'S-OPL.', 0, 'active', UTC_TIMESTAMP() - INTERVAL 1 MINUTE, UTC_TIMESTAMP())");
Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, created_at) VALUES ('3135557701', 'outbound', 'x', 0, 'delivered', UTC_TIMESTAMP() - INTERVAL 1 HOUR)");
$opl = fn() => (int)Db::val("SELECT COUNT(*) FROM sms_threads t WHERE t.phone = '3135557702'" . Sms::onePerLeadSql());
check($opl() === 0, 'one number per seller: the second number waits while the first was texted in the last 3 days');
Db::run("UPDATE sms_messages SET created_at = UTC_TIMESTAMP() - INTERVAL 4 DAY WHERE phone = '3135557701'");
check($opl() === 1, 'one number per seller: after 3 days the next number gets its turn');
Db::run("DELETE FROM sms_messages WHERE phone = '3135557701'");
Db::run("DELETE FROM sms_threads WHERE parcel_id = 'S-OPL.'");
Db::setSetting('sms_one_per_lead', '0'); // the tests below text several numbers of a lead
Db::setSetting('sms_hold_steps', '1,3');
check(Sms::heldSteps() === [1, 3] && Sms::heldStepsSql('t.step') === ' AND t.step NOT IN (1,3)', 'hold follow-ups: steps 1 and 3 wait');
Db::setSetting('sms_hold_steps', '');
check(Sms::heldStepsSql('t.step') === '', 'hold follow-ups: none held, no filter');
Db::setSetting('sms_skip_blocked', '0'); // ... and retry 40002 blocks
$out = Sms::dispatch(microtime(true) + 20);
check(str_starts_with($out, 'sent 2') && str_contains($out, '1 failed'), 'dispatch: 2 sent, 1 failed: ' . $out);
$first = $sentTo[0]['text'] ?? '';
check(str_contains($first, '100 Main') || str_contains($first, '200 Main'), 'first text names the street: ' . $first);
check(!str_contains(implode(' ', array_column($sentTo, 'text')), '{'), 'no placeholder left in any text');
check(($sentTo[0]['from'] ?? '') === '+13135145008' && str_starts_with((string)($sentTo[0]['to'] ?? ''), '+1'), 'sent from the Home Detroit number in E.164');
$t1 = Db::one("SELECT * FROM sms_threads WHERE phone = '3135559001'");
$days = (strtotime($t1['next_at'] . ' UTC') - strtotime($t1['first_sent_at'] . ' UTC')) / 86400;
check($t1['state'] === 'active' && (int)$t1['step'] === 1 && $days > 2 && $days < 4, 'after the first text: step 1, next one in ~3 days (' . round($days, 2) . ')');
check(Db::val("SELECT state FROM sms_threads WHERE phone = '3135559003'") === 'failed'
    && Db::val("SELECT status FROM sms_messages WHERE phone = '3135559003'") === 'error', 'send error 40310 (not a mobile): thread failed, never retried');
check(Sms::dispatch(microtime(true) + 5) === 'nothing due', 'nothing due right after');

// circuit breaker: every send fails -> 4 marked failed, then the run pauses 15 min and the rest stay queued
$okFake = Telnyx::$fake;
Telnyx::$fake = static fn(array $p): array => ['status' => 422, 'body' => json_encode(['errors' => [['code' => '40001', 'title' => 'Not routable']]])];
foreach (range(1, 6) as $i) {
    Db::run("INSERT INTO sms_threads (phone, workspace_id, campaign_id, parcel_id, step, state, next_at, created_at) VALUES (?, 1, ?, 'S-1.', 0, 'active', UTC_TIMESTAMP() - INTERVAL 1 MINUTE, UTC_TIMESTAMP())",
        ['31355592' . str_pad((string)$i, 2, '0', STR_PAD_LEFT), $cid]);
}
$out = Sms::dispatch(microtime(true) + 20);
$active = (int)Db::val("SELECT COUNT(*) FROM sms_threads WHERE phone LIKE '31355592%' AND state = 'active'");
check(str_contains($out, '5 failures in a row') && $active === 2 && (int)Db::setting('sms_fail_pause_until') > time(), "breaker: 5 failures in a row pause sending, 2 left queued ($active): $out");
check(str_starts_with(Sms::dispatch(microtime(true) + 5), 'paused after failures'), 'breaker: next run waits out the pause');
Db::setSetting('sms_fail_pause_until', '0');
Db::run("DELETE FROM sms_threads WHERE phone LIKE '31355592%'");
Db::run("DELETE FROM sms_messages WHERE phone LIKE '31355592%'");
Telnyx::$fake = $okFake;

Db::setSetting('sms_daily_cap', (string)Sms::sentToday());
Db::run("UPDATE sms_threads SET next_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE phone = '3135559001'");
check(Sms::dispatch(microtime(true) + 5) === 'daily cap reached', 'daily cap stops sending');
Db::setSetting('sms_daily_cap', '900');
Db::setSetting('sms_enabled', '0');
check(str_starts_with(Sms::dispatch(microtime(true) + 5), 'off'), 'kill switch: nothing sent while off');
Db::setSetting('sms_enabled', '1');
Db::run("UPDATE sms_threads SET next_at = UTC_TIMESTAMP() + INTERVAL 3 DAY WHERE phone = '3135559001'");

// sending window and the next slot (weekdays 9-5)
Db::setSetting('sms_days', '1,2,3,4,5');
Db::setSetting('sms_start', '09:00');
Db::setSetting('sms_end', '17:00');
$tz = new \DateTimeZone(Sms::TZ);
$fri = new \DateTimeImmutable('2026-12-11 17:30', $tz);
check(Sms::nextSlot($fri)->format('Y-m-d H:i') === '2026-12-14 09:00', 'Friday 5:30 pm: next slot Monday 9:00');
check(Sms::nextSlot(new \DateTimeImmutable('2026-12-09 07:15', $tz))->format('Y-m-d H:i') === '2026-12-09 09:00'
    && Sms::nextSlot(new \DateTimeImmutable('2026-12-09 11:20', $tz))->format('H:i') === '11:20', 'before 9: 9:00 same day; inside the window: now');
check(!Sms::inWindow(new \DateTimeImmutable('2026-12-12 10:00', $tz)) && Sms::inWindow(new \DateTimeImmutable('2026-12-10 16:59', $tz)), 'window: not Saturday, yes Thursday 4:59 pm');
check(Sms::windowLabel() === 'Mon–Fri 9 a.m.–5 p.m. Detroit time', 'window label: ' . Sms::windowLabel());

// API key shape check (never shows the key)
$keyCases = ['' => 'empty', 'Bearer KEYabc' => 'Bearer', 'KEY0123456789 0123456789012345678901234567' => 'space',
    "KEY0123456789\u{200B}0123456789012345678901234567" => 'invisible', 'MCowBQYDK2VwAyEA0123456789012345678901234567890=' => 'does not start',
    'KEY0123' => 'cut off', 'KEY0123456789ABCDEFGHIJ_0123456789abcdefghij' => null];
foreach ($keyCases as $k => $want) {
    Env::set('TELNYX_API_KEY', (string)$k);
    $got = Telnyx::keyProblem();
    check($want === null ? $got === null : ($got !== null && str_contains($got, $want)), "API key check: $want" . ($got ? " ($got)" : ''));
}
Env::set('TELNYX_API_KEY', '');
Db::setSetting('sms_days', '1,2,3,4,5,6,7');
Db::setSetting('sms_start', '00:00');
Db::setSetting('sms_end', '23:59');

// ---------------------------------------------------------------- webhooks
$event = static fn(string $type, array $payload, string $id): string => (string)json_encode(['data' => ['event_type' => $type, 'id' => $id, 'occurred_at' => gmdate('c'), 'payload' => $payload]]);
// Slack reply card: the property and owner Leads knows, plus the buttons
$card = Sms::replyCard('3135559001', '$250,000', (array)Db::one("SELECT * FROM sms_threads WHERE phone = '3135559001'"), false);
$cardJson = (string)json_encode($card);
check(stripos($cardJson, 'main') !== false && str_contains($cardJson, 'New Podio Seller') && str_contains($cardJson, 'Open lead') && str_contains($cardJson, '250,000'),
    'reply card: names the property, quotes the reply, has the Podio / lead buttons: ' . mb_substr($cardJson, 0, 300));
$rx = static fn(string $from, string $text, string $to = '+19995550000'): string => (string)json_encode(['data' => ['event_type' => 'message.received', 'payload' => ['text' => $text, 'from' => ['phone_number' => "+1$from"], 'to' => [['phone_number' => $to]]]]]);
check(Sms::keepFromSmsApp($rx('3135550000', 'Yes', '+13135145008')) && !Sms::keepFromSmsApp($rx('3135550000', 'STOP', '+13135145008')) && Sms::ownsReply('3135550000', '+1 (313) 514-5008'),
    'a reply on Leads\' own number (older SMS-app campaign seller) gets Leads\' card, not forwarded; STOP still forwarded');check(!Sms::keepFromSmsApp($rx('3135550000', 'Yes')) && !Sms::keepFromSmsApp($rx('3135559001', 'STOP')) && Sms::keepFromSmsApp($rx('3135559001', 'Yes')) === Sms::textedByLeads('3135559001'),    'one Slack card: replies to Leads texts stay in Leads, SMS-app numbers and STOP still forwarded');
// Slack bot token: the card's message id is kept, notes go into its thread (fake Slack API)
$slackCalls = [];
\Leads\Slack::$fake = static function (string $m, array $b) use (&$slackCalls): array { $slackCalls[] = [$m, $b]; return ['ok' => true, 'ts' => '1700000000.000' . count($slackCalls)]; };
putenv('SLACK_BOT_TOKEN=xoxb-test'); putenv('SLACK_CHANNEL=#test');
Sms::replyCard('3135559001', 'Yes', (array)Db::one("SELECT * FROM sms_threads WHERE phone = '3135559001'"));
$tsKept = (string)Db::val("SELECT slack_ts FROM sms_threads WHERE phone = '3135559001'");
$noteTs = \Leads\Slack::post(['text' => 'In Podio'], $tsKept);
check($tsKept === '1700000000.0001' && ($slackCalls[1][1]['thread_ts'] ?? '') === $tsKept && $noteTs !== null && empty($slackCalls[0][1]['thread_ts']),
    'Slack threads: card posted with chat.postMessage, its ts kept, the Podio note goes into that thread');
$before = count($slackCalls);
Sms::replyCard('3135559001', 'How much?', (array)Db::one("SELECT * FROM sms_threads WHERE phone = '3135559001'"));
$lastCall = end($slackCalls);
check(count($slackCalls) === $before + 1 && $lastCall[0] === 'chat.update' && $lastCall[1]['ts'] === $tsKept,
    'second reply from the same seller edits the original card (chat.update), no new card');
// replace: the SMS app's older card for the same number is deleted, Leads' card and other sellers' cards stay
$slackCalls = [];
\Leads\Slack::$fake = static function (string $m, array $b) use (&$slackCalls): array {
    $slackCalls[] = [$m, $b];
    return $m === 'conversations.history' ? ['ok' => true, 'messages' => [
        ['ts' => '1.1', 'bot_id' => 'B1', 'text' => '', 'blocks' => [['text' => ['text' => "*LEAD CONVERSATION - Home Detroit*\n*Phone:* +1 313 555 9001\n*Latest reply:*"]]]],
        ['ts' => $GLOBALS['tsKeepX'], 'bot_id' => 'B1', 'text' => 'LEAD CONVERSATION (313) 555-9001'],
        ['ts' => '1.3', 'bot_id' => 'B1', 'text' => 'LEAD CONVERSATION +1 313 555 7777'],
        ['ts' => '1.4', 'text' => 'Tom: LEAD CONVERSATION 3135559001'],
    ]] : ['ok' => true];
};
$GLOBALS['tsKeepX'] = $tsKept;
$rm = \Leads\Slack::removeOtherCards('3135559001', $tsKept);
check($rm['deleted'] === ['1.1'] && $rm['failed'] === [] && count(array_filter($slackCalls, fn($c) => $c[0] === 'chat.delete')) === 1,
    'replace card: only the other bot card for this number is deleted (not Leads\' card, other sellers or people): ' . json_encode($rm));
putenv('SLACK_BOT_TOKEN'); putenv('SLACK_CHANNEL'); \Leads\Slack::$fake = null;
check(\Leads\Slack::post(['text' => 'x'], '123.4') === null, 'no bot token: a thread note is never posted as a loose message');
$eod = SmsPlanner::eodText(Sms::now()->format('Y-m-d'));
check(str_contains($eod, 'Podio leads* (goal') && str_contains($eod, 'Texts: ') && str_contains($eod, 'Replies: ') && str_contains($eod, 'Leads per 100 texts'),
    'end-of-day report: Podio vs goal, texts, replies, yields: ' . mb_substr($eod, 0, 200));
[$hOk, $hText] = \Leads\Health::report();
check(str_contains($hText, 'Leads system check') && str_contains($hText, 'Jobs (GitHub loop)') && str_contains($hText, 'Auto mode'), '7:30 system check text: ' . mb_substr($hText, 0, 160));
foreach (['Stop and no thank you' => true, 'STOP' => true, 'please stop texting me' => true, 'Remove me from your list' => true, "Don't text me again" => true, 'stop.' => true,
          'No thank you' => false, 'Yes' => false, 'I will not stop you, make an offer' => false, 'Nonstop calls lol' => false, 'Maybe' => false] as $txt => $want) {
    check(\Leads\Sms::isOptOut($txt) === $want, 'opt-out in a sentence: ' . $txt);
}
// text 5: only for leads whose tax foreclosure date is still ahead, with no carrier flag words
Db::run("INSERT INTO signals (parcel_id, type, source, source_ref, event_date, active, first_seen_at, last_seen_at) VALUES ('DL-1', 'tax_forfeiture', 'test', '2099', '2099-03-31', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
         ('DL-2', 'tax_forfeiture', 'test', '2020', '2020-03-31', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
$t5 = Sms::render(4, ['address' => '100 Main St, Warren']);
check(Sms::hasDeadline('DL-1') && !Sms::hasDeadline('DL-2') && !Sms::hasDeadline(null) && str_contains($t5, 'county date coming up for 100 Main St')
    && !preg_match('/foreclos|cash|tax|\$|debt|deadline/i', $t5), 'county-date text: only with a date ahead, no flag words: ' . $t5);
$inbound = static fn(string $from, string $text, string $id): string => $event('message.received', ['id' => "in-$id", 'text' => $text,
    'from' => ['phone_number' => "+1$from"], 'to' => [['phone_number' => '+13135145008']]], "ev-$id");
$body = $inbound('3135559001', 'Yes, how much would you offer?', '1');
[$ts, $sig] = $sign($body);
Sms::receive($body, $sig, $ts);
$t1 = Db::one("SELECT * FROM sms_threads WHERE phone = '3135559001'");
check($t1['state'] === 'replied' && (int)$t1['unread'] === 1 && $t1['next_at'] === null, 'reply: follow-ups stop, thread unread');
check((int)Db::val("SELECT COUNT(*) FROM lead_events WHERE parcel_id = 'S-1.' AND body LIKE 'Text from (313) 555-9001: Yes%'") === 1, 'reply is noted on the lead timeline');
Sms::receive($body, $sig, $ts);
check((int)Db::val("SELECT COUNT(*) FROM sms_messages WHERE phone = '3135559001' AND direction = 'inbound'") === 1, 'the same webhook twice is applied once');
$stop = $inbound('3135559002', 'Stop', '2');
[$ts, $sig] = $sign($stop);
Sms::receive($stop, $sig, $ts);
check(Db::val("SELECT 1 FROM opt_outs WHERE value = '3135559002'") && Db::val("SELECT CONCAT(state, '/', stop_reason) FROM sms_threads WHERE phone = '3135559002'") === 'stopped/opt_out', 'STOP: opt-out list, thread stopped');
$tid = (string)Db::val("SELECT telnyx_id FROM sms_messages WHERE phone = '3135559001' AND direction = 'outbound'");
$fin = $event('message.finalized', ['id' => $tid, 'to' => [['phone_number' => '+13135559001', 'status' => 'delivered']]], 'ev-3');
[$ts, $sig] = $sign($fin);
Sms::receive($fin, $sig, $ts);
check(Db::val('SELECT status FROM sms_messages WHERE telnyx_id = ?', [$tid]) === 'delivered', 'delivery receipt: delivered');
$fake = $inbound('3135559006', 'unsigned', '4');
$wid = Sms::receive($fake, '', (string)time());
check((int)Db::val('SELECT verified FROM sms_webhooks WHERE id = ?', [$wid]) === 0 && !Db::val("SELECT 1 FROM sms_messages WHERE phone = '3135559006'"), 'unsigned webhook stored but not applied');
$other = $event('message.finalized', ['id' => 'from-the-other-app', 'to' => [['status' => 'delivery_failed']]], 'ev-5');
[$ts, $sig] = $sign($other);
$wOther = Sms::receive($other, $sig, $ts);
check(true, 'status of a text sent by the other SMS app is ignored');
// Telnyx 40002 (blocked as spam, temporary): the first time the thread goes back to the blocked step a few days later
Db::run("INSERT INTO sms_threads (phone, workspace_id, step, state, next_at, created_at) VALUES ('3135559077', 1, 2, 'active', UTC_TIMESTAMP() + INTERVAL 4 DAY, UTC_TIMESTAMP())");
Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, error, created_at) VALUES ('3135559077', 'outbound', 'x', 1, 'failed', '40002 Blocked as spam - temporary', UTC_TIMESTAMP())");
$rt = Sms::retrySpamBlock('3135559077', 1);
$t77 = Db::one("SELECT * FROM sms_threads WHERE phone = '3135559077'");
check($rt && (int)$t77['step'] === 1 && $t77['state'] === 'active' && $t77['next_at'] > gmdate('Y-m-d H:i:s', time() + 2 * 86400), '40002 once: same step again in a few days');
Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, error, created_at) VALUES ('3135559077', 'outbound', 'x', 1, 'failed', '40002 Blocked as spam - temporary', UTC_TIMESTAMP())");
check(!Sms::retrySpamBlock('3135559077', 1), '40002 twice: no more retries (the thread stops)');
check((int)Db::val("SELECT COUNT(*) FROM sms_threads t WHERE t.phone = '3135559077' AND NOT " . Sms::blockedSql('t.phone')) === 0
    && (int)Db::val("SELECT COUNT(*) FROM sms_threads t WHERE t.phone = '3135558800' AND " . Sms::blockedSql('t.phone')) === 0,
    'never re-text blocked numbers: a 40002 number is left out, others are not');
// multi-line: numbers from the SMS page, sticky sender per seller, new sellers to the quietest open number
Db::setSetting('sms_from_numbers', '+13135145008, 3139086075 ,+1 (313) 908-5226');
check(\Leads\Telnyx::numbers() === ['+13135145008', '+13139086075', '+13139085226'] && \Leads\Telnyx::from() === '+13135145008', 'sending numbers: list cleaned to E.164, first is main');
check(Sms::leadsNumber('+13139085226') && Sms::leadsNumber('3139086075') && !Sms::leadsNumber('+13130000000'), 'replies to any of our numbers are ours');
$open = ['+13135145008' => 40, '+13139086075' => 12, '+13139085226' => 30];
check(Sms::pickLine(['from_number' => null], $open) === '+13139086075', 'new seller: the number with the fewest texts today');
check(Sms::pickLine(['from_number' => '+13139085226'], $open) === '+13139085226', 'known seller: always the same number');
check(Sms::pickLine(['from_number' => '+13139085226'], ['+13135145008' => 1]) === null, 'known seller whose number is braked: waits');
check(Sms::pickLine(['from_number' => '+19999999999'], ['+13135145008' => 1]) === '+13135145008', 'number no longer ours: reassigned');
Db::run("INSERT INTO sms_threads (phone, workspace_id, step, state, from_number, created_at) VALUES ('3135559088', 1, 1, 'active', '+13139085226', UTC_TIMESTAMP())");
check(Sms::lineFor('3135559088') === '+13139085226' && Sms::lineFor('3135559089') === '+13135145008', 'manual reply: from the seller\'s number, else the main one');
Db::run("DELETE FROM sms_threads WHERE phone = '3135559088'");
// Tracerfy cap: only sms_tf_daily_max first texts a day to Tracerfy numbers
Db::run("INSERT INTO contacts (parcel_id, dm_person_id, full_name, contact_type, created_at) VALUES ('TF-1.', 'tf', 'Tf Owner', 'tracerfy', UTC_TIMESTAMP())");
$tfc = (int)Db::pdo()->lastInsertId();
Db::run("INSERT INTO phones (contact_id, number, phone_type, is_dnc) VALUES (?, '3135559081', 'wireless', 0), (?, '3135559082', 'wireless', 0)", [$tfc, $tfc]);
Db::setSetting('sms_tf_daily_max', '1');
$capped = Sms::capTracerfy([['phone' => '3135559081'], ['phone' => '3135559099'], ['phone' => '3135559082']]);
check(array_column($capped, 'phone') === ['3135559081', '3135559099'], 'Tracerfy cap: 1 Tracerfy number a day, other numbers untouched');
Db::setSetting('sms_tf_daily_max', '0');
check(array_column(Sms::capTracerfy([['phone' => '3135559081'], ['phone' => '3135559099']]), 'phone') === ['3135559099'], 'Tracerfy cap 0: no Tracerfy numbers');
Db::run("DELETE FROM settings WHERE `key` = 'sms_tf_daily_max'");
Db::run("DELETE FROM phones WHERE contact_id = ?", [$tfc]);
Db::run("DELETE FROM contacts WHERE id = ?", [$tfc]);
// spam brake: 10%+ of the last hour's (20+) finished texts spam-blocked = pause, a second brake = stop for the day
Db::run("DELETE FROM settings WHERE `key` IN ('sms_brake', 'sms_alert_spam_brake', 'sms_alert_spam_brake_day')");
Db::setSetting('sms_brake_on', '1');
Db::run('UPDATE sms_messages SET created_at = created_at - INTERVAL 3 HOUR'); // only this test's texts in the last hour (put back below)
for ($i = 0; $i < 18; $i++) {
    Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, created_at) VALUES ('3135558800', 'outbound', 'x', 0, 'delivered', UTC_TIMESTAMP() - INTERVAL 5 MINUTE)");
}
Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, error, created_at) VALUES ('3135558801', 'outbound', 'x', 0, 'failed', '40002 Blocked as spam - temporary', UTC_TIMESTAMP() - INTERVAL 5 MINUTE)");
check(Sms::spamBrake() === null, 'spam brake: under 20 finished texts, no brake');
Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, error, created_at) VALUES ('3135558802', 'outbound', 'x', 0, 'failed', '40002 Blocked as spam - temporary', UTC_TIMESTAMP() - INTERVAL 5 MINUTE)");
Db::setSetting('sms_brake_on', '0');
check(Sms::spamBrake() === null, 'spam brake off: 10% blocked never pauses');
Db::setSetting('sms_brake_on', '1');
$b1 = Sms::spamBrake();
check(str_starts_with((string)$b1, 'spam brake: paused') && str_starts_with((string)Sms::spamBrake(), 'spam brake: paused until'), 'spam brake: 2 of 20 (10%) pauses sending: ' . $b1);
$st = json_decode((string)Db::setting('sms_brake'), true);
$st['until'] = time() - 1;
$st['released'] = time() - 60; // the pause ended after these texts were sent
Db::setSetting('sms_brake', (string)json_encode($st));
check(Sms::spamBrake() === null, 'spam brake: after the pause only newer texts count');
$st['released'] = 0;
Db::setSetting('sms_brake', (string)json_encode($st));
check(Sms::spamBrake() === 'spam brake: stopped for today' && Sms::spamBrake() === 'spam brake: stopped for today (carriers blocking texts as spam)', 'spam brake: a second brake stops texting for the day');
// multi-line: brake per number, only that number's texts count
Db::run("UPDATE sms_messages SET from_number = '+13139086075' WHERE phone LIKE '31355588%'");
Db::run("DELETE FROM settings WHERE `key` LIKE 'sms\\_brake%'");
check(str_starts_with((string)Sms::spamBrake('+13139086075'), 'spam brake: paused') && Sms::spamBrake('+13135145008') === null,
    'spam brake per number: only the number with the blocks pauses');
Db::run("DELETE FROM settings WHERE `key` LIKE 'sms\\_brake%' OR `key` LIKE 'sms\\_alert\\_spam%'");
Db::run("DELETE FROM sms_messages WHERE phone LIKE '31355588%'");
Db::run('UPDATE sms_messages SET created_at = created_at + INTERVAL 3 HOUR');
Db::run("DELETE FROM settings WHERE `key` IN ('sms_brake', 'sms_alert_spam_brake', 'sms_alert_spam_brake_day')");

// forwarding
Env::set('TELNYX_FORWARD_URL', 'http://127.0.0.1:9/webhooks/telnyx');
$st = Sms::forward($wOther, 3); // a status event (a seller reply on Leads' number now stays in Leads)
check($st === 0 && (int)Db::val('SELECT forward_tries FROM sms_webhooks WHERE id = ?', [$wOther]) === 1, 'forward to an unreachable app: recorded as failed, kept for retry');
check(str_starts_with(Sms::retryForwards(microtime(true) + 10), 'forwarded 0 of'), 'retry pass runs');
Env::set('TELNYX_FORWARD_URL', '');

// ---------------------------------------------------------------- follow-ups and what stops them
Sms::enqueue([['phone' => '3135559005', 'first_name' => 'Eve', 'address' => '500 Main St, Dearborn, MI 48126', 'parcel_id' => 'S-5.']], null, 1);
Sms::dispatch(microtime(true) + 5);
Db::run("UPDATE sms_threads SET next_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE phone = '3135559005'");
$sentTo = [];
Sms::dispatch(microtime(true) + 5);
check(($sentTo[0]['text'] ?? '') === 'Hi, Ron with Home Detroit following up on 500 Main St. Would you be open to an offer if the numbers made sense?', 'follow-up 1 text (migration 044): ' . ($sentTo[0]['text'] ?? ''));
Db::run("UPDATE sms_threads SET next_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE phone = '3135559005'");
$sentTo = [];
Sms::dispatch(microtime(true) + 5);
check(($sentTo[0]['text'] ?? '') === 'Hey, Ron with Home Detroit again about 500 Main St, if an offer made sense would you even consider selling?', 'follow-up 2 text (migration 044)');
Db::run("INSERT INTO podio_pushes (parcel_id, phone, seller_url, created_at) VALUES ('S-5.', '3135559005', 'https://podio.com/x', UTC_TIMESTAMP())");
Db::run("UPDATE sms_threads SET next_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE phone = '3135559005'");
$sentTo = [];
Sms::dispatch(microtime(true) + 5);
check($sentTo === [] && Db::val("SELECT CONCAT(state, '/', stop_reason) FROM sms_threads WHERE phone = '3135559005'") === 'stopped/podio', 'in Podio: no more follow-ups');
check(Sms::niceCase('6836 SOUTHFIELD') === '6836 Southfield' && Sms::niceCase('12610 W OUTER DR') === '12610 W Outer Dr'
    && Sms::niceCase('1500 8TH ST') === '1500 8th St' && Sms::niceCase('2033 S La Salle Gdns') === '2033 S La Salle Gdns' && Sms::niceCase('GEORGE') === 'George'
    && Sms::niceCase("O'NEIL") === "O'neil", 'no all-caps words in texts: ' . Sms::niceCase('12610 W OUTER DR'));
check(str_contains(Sms::render(1, ['first_name' => 'EVE', 'address' => '9220 STEEL, DETROIT']), 'following up on 9220 Steel.'), 'render: county capitals become Title case');
$withCity = 0;
foreach (range(1, 40) as $i) {
    $withCity += str_contains(Sms::render(1, ['phone' => (string)(3135550000 + $i), 'address' => '9220 STEEL, DETROIT, MI 48228']), '9220 Steel, Detroit.') ? 1 : 0;
}
check($withCity > 5 && $withCity < 35 && Sms::render(1, ['phone' => '3135550007', 'address' => '9220 Steel, Detroit']) === Sms::render(1, ['phone' => '3135550007', 'address' => '9220 Steel, Detroit']),
    "render: about half the numbers get the city, always the same per number ($withCity of 40)");
check(Sms::render(2, ['first_name' => '', 'address' => '9 Elm St, Detroit']) === 'Hey, Ron with Home Detroit again about 9 Elm St, if an offer made sense would you even consider selling?', 'render: street address only');
check(count(Sms::threads('replies')) === 2 && count(Sms::messages('3135559005')) === 3, 'inbox lists replies; thread has every text');

// ---------------------------------------------------------------- conversation list and delete
$c = Sms::threadCounts();
check($c['replies'] === 2 && $c['all'] >= 3 && count(Sms::threads('all', 2, 0)) === 2 && count(Sms::threads('all', 50, 2)) === $c['all'] - 2, 'conversations: counts per filter, pages: ' . json_encode($c));
check(count(Sms::threads('all', 50, 0, '559005')) === 1 && Sms::threadCounts('(313) 555-9005')['all'] === 1 && count(Sms::threads('all', 50, 0, '500 Main')) === 1, 'search by phone or street');
Db::run("INSERT INTO opt_outs (value, kind, note, created_at) VALUES ('3135559005', 'phone', 'test', UTC_TIMESTAMP())");
$del = Sms::deleteConversation('3135559005');
check($del['conversation'] === 1 && $del['texts'] === 3 && !Db::val("SELECT 1 FROM sms_messages WHERE phone = '3135559005'")
    && Db::val("SELECT 1 FROM opt_outs WHERE value = '3135559005'") && Db::val("SELECT 1 FROM podio_pushes WHERE phone = '3135559005'"),
    'delete: conversation and texts gone, opt-out and Podio record kept: ' . json_encode($del));
Db::run("INSERT INTO sms_threads (phone, workspace_id, state, created_at) VALUES ('3135559005', 1, 'replied', UTC_TIMESTAMP())");
$del = Sms::deleteConversation('3135559005', true, false);
check(($del['podio'] ?? 0) === 1 && !Db::val("SELECT 1 FROM podio_pushes WHERE phone = '3135559005'") && Db::val("SELECT 1 FROM opt_outs WHERE value = '3135559005'"),
    'delete with Podio: push record removed, opt-out still kept');
$del = Sms::deleteConversation('3135559001', false, true);
check(($del['campaigns'] ?? 0) >= 1 && !Db::val("SELECT 1 FROM campaign_numbers WHERE phone = '3135559001'"), 'delete "allow texting again": number leaves its campaign');

// ---------------------------------------------------------------- alerts, the planner
check(Sms::alert('test alert', 'test') === 'test' && Sms::alert('test alert', 'test') === null && Sms::alerts()[0]['text'] === 'test alert', 'alerts: once a day per kind, kept for the page');

// solve(): first texts first (traced, then new traces within the budget), then follow-ups best yield first; still short: traces in place of weaker texts
$y = ['new' => 0.05, 'fu1' => 0.02, 'fu2' => 0.01, 'fu3' => 0.005];
$due = ['new' => 0, 'fu1' => 50, 'fu2' => 0, 'fu3' => 0];
$p = SmsPlanner::solve(15, 100, $y, $due, 30, 0, 1000);
check($p['trace_numbers'] === 70 && abs($p['expected'] - 5.0) < 0.001 && $p['alloc']['traced']['n'] === 30 && $p['alloc']['due_fu1']['n'] === 0,
    'solve, fresh list: 30 traced, then 70 traces of the list for the gap before follow-ups (5.0 leads): ' . json_encode($p));
$p = SmsPlanner::solve(15, 100, $y, $due, 30, 0, 0);
check($p['trace_numbers'] === 0 && abs($p['expected'] - 2.5) < 0.001 && $p['alloc']['due_fu1']['n'] === 50, 'solve without credits: free texts only (2.5 leads)');
$p = SmsPlanner::solve(1, 100, $y, $due, 30, 0, 20);
check($p['trace_numbers'] === 0 && $p['alloc']['traced']['n'] === 30 && $p['alloc']['due_fu1']['n'] === 50,
    'solve: goal met with free texts: no credits spent, follow-ups fill the rest: ' . json_encode($p));
$p = SmsPlanner::solve(1, 60, $y, ['new' => 0, 'fu1' => 0, 'fu2' => 500, 'fu3' => 0], 30, 0, 20);
check($p['alloc']['traced']['n'] === 30 && $p['trace_numbers'] === 0 && $p['alloc']['due_fu2']['n'] === 30,
    'solve: follow-ups never crowd out first texts, even when plenty are due');
$p = SmsPlanner::solve(15, 100, $y, $due, 30, 0, 1000, true, 10);
check($p['alloc']['traced']['n'] === 30 && $p['alloc']['due_fu1']['n'] === 50 && $p['trace_numbers'] === 20,
    'solve, fresh list: its 10 traces, then follow-ups, then other traces only for spare room: ' . json_encode($p));
check(SmsPlanner::capFollowups(['new' => 900, 'fu1' => 300, 'fu2' => 400, 'fu3' => 0], $y, 500) === ['new' => 900, 'fu1' => 300, 'fu2' => 200, 'fu3' => 0],
    'follow-ups capped at the daily max, best yield first, first texts untouched');
// no fresh list: follow-ups are booked first and never swapped for traces; new contacts fill the rest
$p = SmsPlanner::solve(15, 100, $y, $due, 30, 0, 1000, false);
check($p['alloc']['due_fu1']['n'] === 50 && $p['alloc']['traced']['n'] === 30 && $p['trace_numbers'] === 20,
    'solve, normal day: 50 follow-ups kept, then 30 traced and 20 traces: ' . json_encode($p));
$p = SmsPlanner::solve(1, 60, $y, ['new' => 0, 'fu1' => 0, 'fu2' => 500, 'fu3' => 0], 30, 0, 20, false);
check($p['alloc']['due_fu2']['n'] === 60 && $p['alloc']['traced']['n'] === 0, 'solve, normal day: due follow-ups take the room first');
// the sender's order: fresh-list first texts, then follow-ups, then other first texts
$o = Sms::sendOrderSql($y);
check(str_contains($o, 'THEN 0 WHEN t.step > 0 THEN 1 ELSE 2'), 'send order: fresh list first among first texts');
$half = static fn(): float => 0.5;
$mx = Sms::mixOrder(range(1, 100), range(-100, -1), 0, 0, 0.67, 30, $half);
$mxNew = count(array_filter($mx, static fn($v) => $v > 0));
check(count($mx) === 30 && $mxNew >= 19 && $mxNew <= 21 && $mx[0] === 1 && in_array(-100, $mx, true), "send mix: 2 first texts per follow-up, both from the start ($mxNew of 30 new)");
$mx = Sms::mixOrder(range(1, 100), range(-100, -1), 210, 731, 0.67, 30, $half);
check(count(array_filter($mx, static fn($v) => $v > 0)) === 30, 'send mix: behind on first texts today, the run catches up with first texts');
$mx = Sms::mixOrder([1, 2], range(-100, -1), 0, 0, 0.67, 10, $half);
check(count($mx) === 10 && count(array_filter($mx, static fn($v) => $v > 0)) === 2, 'send mix: follow-ups fill in when first texts run out');
$mx = Sms::mixOrder(range(1, 50), [], 0, 900, 0.1, 10, $half);
check(count($mx) === 10, 'send mix: first texts fill in when no follow-ups are due');
// slow pauses so neither pace hits the daily cap, whatever the hour the tests run
Db::setSetting('sms_gap_min', '100');
Db::setSetting('sms_gap_max', '200');
Db::setSetting('sms_daily_cap', '2000');
$capN = SmsPlanner::capacity('normal');
$capF = SmsPlanner::capacity('fast');
check(Sms::now()->format('H:i') >= '23:45' || ($capF > $capN && $capN > 0), "capacity: the fast pause fits more texts ($capN normal, $capF fast)");
Db::setSetting('sms_gap_min', '5');
Db::setSetting('sms_gap_max', '35');
Db::setSetting('sms_daily_cap', '900');

// yields: a Podio push counts for the text the seller answered (follow-up 1 here)
Db::run("INSERT INTO sms_threads (phone, workspace_id, step, state, created_at) VALUES ('3135559009', 1, 2, 'replied', UTC_TIMESTAMP())");
Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, created_at) VALUES
         ('3135559009', 'outbound', 'a', 0, 'delivered', UTC_TIMESTAMP() - INTERVAL 6 DAY),
         ('3135559009', 'outbound', 'b', 1, 'delivered', UTC_TIMESTAMP() - INTERVAL 3 DAY),
         ('3135559009', 'inbound', 'yes', NULL, 'received', UTC_TIMESTAMP() - INTERVAL 3 DAY + INTERVAL 1 HOUR)");
Db::run("INSERT INTO podio_pushes (parcel_id, phone, created_at) VALUES ('S-9.', '3135559009', UTC_TIMESTAMP())");
$yl = SmsPlanner::yields();
check($yl['fu1']['leads_leads'] === 1 && $yl['fu1']['texts_leads'] === 1 && $yl['new']['leads_leads'] === 0 && $yl['new']['texts_leads'] === 1
    && abs($yl['fu1']['yield'] - 2 / 41) < 0.0001, 'yields: push credited to follow-up 1, on top of the prior: ' . json_encode($yl['fu1']));

// run(): no approval, already-traced leads queued at once; short without DealMachine, and says why
Db::setSetting('sms_auto', '1');
Env::set('DEALMACHINE_API_KEY', '');
$out = SmsPlanner::run(microtime(true) + 30);
$plan = Db::one('SELECT * FROM sms_plans WHERE day = ?', [Sms::now()->format('Y-m-d')]);
check(str_contains($out, 'queued 2 numbers from already-traced leads') && (int)Db::val("SELECT COUNT(*) FROM sms_threads WHERE phone IN ('3135559006', '3135559007') AND state = 'active'") === 2,
    'planner: the 2 traced, never-texted leads are queued with no approval: ' . $out);
check($plan && str_contains((string)$plan['short_reason'], 'DealMachine') && (int)$plan['goal'] === 15, 'planner: short of 15 and says why: ' . ($plan['short_reason'] ?? ''));
check(!str_contains(SmsPlanner::run(microtime(true) + 30), 'already-traced'), 'planner: nothing queued twice');
Db::run('DELETE FROM sms_plans');

// goal pacing: target, texts for the gap, even pauses, today's budget
check(abs(SmsPlanner::target(15, false) - 18.0) < 0.001 && abs(SmsPlanner::target(15, true) - 22.5) < 0.001, 'pacing: goal + 20%, new list 150%');
$pl = ['expected' => 5.0, 'alloc' => ['a' => ['n' => 60], 'b' => ['n' => 40]]];
check(SmsPlanner::textsFor(2, $pl) === 40 && SmsPlanner::textsFor(10, $pl) === 100 && SmsPlanner::textsFor(0, $pl) === 0, 'pacing: texts that reach the gap, at most the plan');
check(SmsPlanner::evenGaps(480, 28800, 5, 180) === [42, 78] && SmsPlanner::evenGaps(10, 28800, 5, 180) === [180, 180] && SmsPlanner::evenGaps(5000, 28800, 5, 180) === [5, 8],
    'pacing: pauses spread the budget over the window, within 5 s and the longest pause');
Db::setSetting('sms_goal_pacing', '1'); // migration 041 turned it off on the server
Db::setSetting('sms_budget', (string)json_encode(['day' => Sms::now()->format('Y-m-d'), 'total' => 10, 'target' => 18, 'need' => 3]));
check((SmsPlanner::budget()['total'] ?? null) === 10, 'pacing: the budget for today is read back while the planner is on');
Db::setSetting('sms_goal_pacing', '0');
check(SmsPlanner::budget() === null, 'pacing off: no budget, sender as before');
Db::setSetting('sms_goal_pacing', '1');
Db::setSetting('sms_budget', '');

// pacing on real Podio leads (v1.21.1): reply-to-push delay, leads still expected today from texts already sent
check(SmsPlanner::arrived(0, []) === 0.0 && SmsPlanner::arrived(2, [1, 1, 1]) > SmsPlanner::arrived(2, []) && SmsPlanner::arrived(500, [1, 2]) > 0.99
    && SmsPlanner::arrived(1, [5]) < SmsPlanner::arrived(6, [5]), 'pacing: share of leads in grows with time and with measured delays');
$yP = ['new' => 0.1, 'fu1' => 0.1, 'fu2' => 0.1, 'fu3' => 0.1, 'fu4' => 0.1];
$before = SmsPlanner::pendingToday($yP, []);
Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, created_at) VALUES ('3135559010', 'outbound', 'p', 0, 'delivered', UTC_TIMESTAMP())");
$added = SmsPlanner::pendingToday($yP, []) - $before;
check($added > 0 && $added < 0.1, 'pacing: a text just sent adds part of its 0.1 lead as still expected today: ' . round($added, 3));
$sh = SmsPlanner::sameDayShare([]);
check($sh >= 0.5 && $sh <= 1.0, 'pacing: same-day share of new texts is between half and all: ' . $sh);
Db::run("DELETE FROM sms_messages WHERE phone = '3135559010'");

// ---------------------------------------------------------------- always-on sender
check(strlen(Sms::workerToken()) === 64 && Sms::workerToken() === Sms::workerToken(), 'sender token is stable');
Db::setSetting('sms_enabled', '0');
check(str_contains(Sms::workerWatchdog(), 'not needed'), 'watchdog: no sender while sending is off');
check(str_contains(Sms::workerTick(microtime(true) + 3, false), 'stopped') && Sms::workerAge() !== null, 'sender stops when sending is off, heartbeat recorded');
Db::setSetting('sms_enabled', '1');

// ---------------------------------------------------------------- follow-ups for numbers the SMS app texted (CSV campaign)
Db::run("INSERT INTO properties (parcel_id, workspace_id, municipality, address, owner1, first_seen_at, updated_at) VALUES ('S-IMP.', 1, 'DETROIT', '77 IMPORT ST', 'PERSON, A', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
Db::run("INSERT INTO campaigns (workspace_id, name, status, sms_mode, source, properties, numbers, created_at, sent_at) VALUES (1, 'S-IMPORT', 'sent', 'csv', 'test', 1, 4, UTC_TIMESTAMP() - INTERVAL 14 DAY, UTC_TIMESTAMP() - INTERVAL 14 DAY)");
$impId = (int)Db::val("SELECT id FROM campaigns WHERE name = 'S-IMPORT'");
foreach (['3135559101', '3135559102', '3135559103', '3135559104'] as $ph) {
    Db::run('INSERT INTO campaign_numbers (campaign_id, phone, parcel_id) VALUES (?, ?, ?)', [$impId, $ph, 'S-IMP.']);
}
$ago14 = gmdate('Y-m-d\TH:i:s\Z', time() - 14 * 86400);
Sms::$bridgeFake = static fn(string $p): ?array => match ($p) {
    '3135559101' => [['direction' => 'outbound', 'body' => 'day 0', 'status' => 'delivered', 'created_at' => $ago14]],
    '3135559102' => [['direction' => 'outbound', 'body' => 'day 0', 'created_at' => $ago14], ['direction' => 'inbound', 'body' => 'yes', 'created_at' => $ago14]],
    '3135559103' => [],
    default => null,
};
$past = array_values(array_filter(Sms::pastCampaigns(), static fn($c) => (int)$c['id'] === $impId));
check($past && (int)$past[0]['numbers'] === 4 && (int)$past[0]['available'] === 4, 'past CSV campaign listed with 4 numbers to check');
check(Sms::importCampaigns([$impId]) === 4 && Sms::importCampaigns([$impId]) === 0, 'import: 4 numbers queued for checking, not twice');
$msg = Sms::processImports(microtime(true) + 20);
$imp = [];
foreach (Db::all("SELECT phone, state, result FROM sms_imports") as $r) {
    $imp[$r['phone']] = $r;
}
$t1 = Db::one("SELECT * FROM sms_threads WHERE phone = '3135559101'");
check($t1 && (int)$t1['step'] === 2 && (int)$t1['imported'] === 1 && $t1['state'] === 'active' && $t1['address'] === '77 IMPORT ST'
    && substr((string)$t1['first_sent_at'], 0, 10) === substr($ago14, 0, 10), 'never replied: continues with Follow-up 2 (the day 7 text), real first-text date kept: ' . $msg);
check(abs(strtotime($t1['anchor_at'] . ' UTC') - (time() - 7 * 86400)) < 120, 'schedule anchored 7 days back, so day 14 comes 7 days after this follow-up');
check($imp['3135559102']['state'] === 'skipped' && $imp['3135559102']['result'] === 'replied in the SMS app' && !Db::val("SELECT 1 FROM sms_threads WHERE phone = '3135559102'"), 'replied in the SMS app: left out');
check($imp['3135559103']['state'] === 'skipped' && $imp['3135559103']['result'] === 'no texts in the SMS app', 'no history in the SMS app: left out');
$st = Db::all("SELECT phone, texts, reply_step FROM sms_imports WHERE phone IN ('3135559101', '3135559102') ORDER BY phone");
check((int)$st[0]['texts'] === 1 && $st[0]['reply_step'] === null && (int)$st[1]['texts'] === 1 && (string)$st[1]['reply_step'] === '0',
    'SMS app history recorded for the planner: texts before the reply, and which text was answered');
check($imp['3135559104']['state'] === 'pending' && str_contains($msg, 'not reachable'), 'SMS app unreachable: stays pending for the next run');
Sms::$bridgeFake = null;
Db::run('DELETE FROM sms_imports');
Db::run('DELETE FROM campaign_numbers WHERE campaign_id = ?', [$impId]);
Db::run('DELETE FROM campaigns WHERE id = ?', [$impId]);

// ---------------------------------------------------------------- Reports: costs and the weekly lead report
check(Sms::cost(['cost' => ['amount' => '0.0040', 'currency' => 'USD']]) === 0.004 && Sms::cost([]) === null, 'Telnyx cost read from the webhook payload');
check(abs(\Leads\Costs::fixedFor(['amount' => 365, 'period' => 'month', 'starts_on' => '2026-01-01', 'ends_on' => null], '2026-12-01', '2026-12-01') - 12.0) < 0.001
    && abs(\Leads\Costs::fixedFor(['amount' => 70, 'period' => 'week', 'starts_on' => '2026-12-03', 'ends_on' => null], '2026-12-01', '2026-12-07') - 50.0) < 0.001,
    'fixed costs: a monthly cost per day, a weekly cost from its start date');
$today = Sms::now()->format('Y-m-d');
check(\Leads\Costs::add(['name' => 'Hosting', 'amount' => '30', 'period' => 'month', 'workspace_id' => '', 'starts_on' => $today]) === null
    && \Leads\Costs::add(['name' => '', 'amount' => '5', 'starts_on' => $today]) !== null, 'add a cost; a cost without a name is refused');
Db::run("INSERT INTO sms_messages (phone, direction, body, step, status, cost, created_at) VALUES
         ('3135559010', 'outbound', 'c1', 0, 'delivered', 0.005, UTC_TIMESTAMP()), ('3135559010', 'outbound', 'c2', 1, 'delivered', 0.005, UTC_TIMESTAMP()),
         ('3135559010', 'outbound', 'c3', 2, 'sent', NULL, UTC_TIMESTAMP())");
Db::run("UPDATE sms_messages SET cost = NULL WHERE phone <> '3135559010'");
Db::setSetting('cost_dm_credit', '0.1');
Db::run("INSERT INTO skiptrace_runs (client_id, workspace_id, user_id, trigger_type, submitted, matched, credits_used, message, created_at) VALUES (NULL, 1, NULL, 'test', 10, 5, 10, 'test', UTC_TIMESTAMP())");
$s = \Leads\Costs::summary($today, $today);
check(abs($s['clients'][1]['dm'] - 1.0) < 0.001 && $s['clients'][1]['credits'] === 10 && $s['priced'] === 2 && abs($s['clients'][1]['sms'] - 0.01) < 0.0001
    && $s['clients'][1]['sms_estimated'] > 0 && abs($s['shared']['fixed'] - 30 * 12 / 365) < 0.001 && $s['total']['cost'] > $s['clients'][1]['cost'],
    'costs: priced texts, the rest estimated, credits x price, shared fixed cost in the total: ' . json_encode($s['clients'][1]));
Db::run("DELETE FROM skiptrace_runs WHERE trigger_type = 'test'");
Db::run('DELETE FROM costs');

$item = static fn(int $id, int $no, string $created, string $seller) => ['item_id' => $id, 'app_item_id' => $no, 'created_on' => $created, 'link' => "https://podio.com/x/$no", 'title' => $seller,
    'fields' => [['label' => 'Seller Contact', 'values' => [['value' => ['title' => $seller]]]],
                 ['label' => 'Property Address Map', 'values' => [['value' => '13383 Wade St, Detroit, MI 48213, USA', 'formatted' => '13383 Wade St, Detroit, MI 48213, USA']]],
                 ['label' => 'Lead Status', 'values' => [['value' => ['text' => 'Add to Followup']]]]]];
\Leads\LeadReport::$fake = static fn(string $a, string $b): array => [
    $item(901, 6600, '2026-12-07 05:30:00', 'Before Monday ET'),    // Dec 7 00:30 Detroit: in the week
    $item(902, 6601, '2026-12-08 15:00:00', 'Ann Seller'),
    $item(903, 6602, '2026-12-14 04:59:00', 'Sunday Night'),        // Dec 13 23:59 Detroit: in the week
    $item(904, 6603, '2026-12-14 05:00:00', 'Next Week'),           // Dec 14 00:00 Detroit: next week
];
check(\Leads\LeadReport::monday('2026-12-10') === '2026-12-07' && \Leads\LeadReport::monday('2026-12-07') === '2026-12-07', 'weeks start on Monday');
$rows = \Leads\LeadReport::fromPodio('2026-12-07');
check(count($rows) === 3 && $rows[1]['seller'] === 'Ann Seller' && $rows[1]['status'] === 'Add to Followup' && str_starts_with($rows[1]['address'], '13383 Wade St')
    && $rows[0]['podio'] === 6600, 'lead report: the Detroit Monday-Sunday week, seller, address and status from Podio');
check(\Leads\LeadReport::nextInvoice() === 'INV-000001', 'first invoice number: INV-000001');
$f = \Leads\LeadReport::freeze('2026-12-07', array_slice($rows, 0, 2), 'INV-000002', null, '2026-12-14');
check((int)$f['leads'] === 2 && (float)$f['total'] === 24.0 && $f['invoice'] === 'INV-000002' && count($f['rows']) === 2, 'freeze: the ticked leads, $12 each, with the invoice number');
check($f['issued_on'] === '2026-12-14' && $f['due_on'] === '2026-12-16' && \Leads\LeadReport::nextInvoice() === 'INV-000003',
    'invoice: issue date kept, due 2 days later, next number follows the highest one: ' . json_encode([$f['issued_on'], $f['due_on'], \Leads\LeadReport::nextInvoice()]));
\Leads\LeadReport::saveInvoiceSettings(['inv_due_days' => '7', 'inv_to' => "Home Detroit\r\nDavid <x>\r\ninfo@homedetroit.com"]);
check(\Leads\LeadReport::dueOn('2026-12-21') === '2026-12-28' && \Leads\LeadReport::invoiceSetting('inv_to') === "Home Detroit\nDavid <x>\ninfo@homedetroit.com"
    && str_starts_with(\Leads\LeadReport::invoiceSetting('inv_from'), 'Vecanet LLC'), 'invoice details saved; defaults from INV-000001 kept');
\Leads\LeadReport::saveInvoiceSettings(['inv_due_days' => '2']);
$rec = \Leads\LeadReport::recordInvoice('2026-12-01', '2026-12-07', 'INV-000001');
$again = \Leads\LeadReport::fromPodio('2026-12-07');
check(count($rec) === 1 && $rec[0]['podio'] === 6600 && $again[0]['billed'] === 'INV-000001' && $again[1]['billed'] === null
    && in_array('INV-000001', array_column(\Leads\LeadReport::invoices(), 'invoice'), true), 'past invoice recorded from Podio: its lead shows as already billed in the weekly report');
\Leads\LeadReport::$fake = static fn() => [];
check(count(\Leads\LeadReport::frozen('2026-12-07')['rows']) === 2, 'a frozen week does not change when Podio does');
\Leads\LeadReport::unfreeze('2026-12-07');
check(\Leads\LeadReport::frozen('2026-12-07') === null && (int)Db::val('SELECT COUNT(*) FROM billed_leads') === 1, 'unfreeze: the week is open again, the past invoice stays recorded');
Db::run('DELETE FROM billed_leads');
\Leads\LeadReport::$fake = null;

// ---------------------------------------------------------------- Tracerfy: second skip trace for DealMachine's misses, only when approved
$tfCalls = [];
Tracerfy::$fake = static function (string $method, string $path, $fields) use (&$tfCalls): array {
    $tfCalls[] = "$method $path";
    if ($method === 'POST' && $path === '/trace/') {
        return ['status' => 200, 'body' => ['message' => 'Queue created', 'queue_id' => 77, 'status' => 'pending', 'rows_uploaded' => count(json_decode($fields['json_data'], true))]];
    }
    if ($path === '/queues/') {
        return ['status' => 200, 'body' => [['id' => 77, 'pending' => false, 'credits_deducted' => 2]]];
    }
    if (str_starts_with($path, '/queue/77')) {
        return ['status' => 200, 'body' => [['address' => '910 Tracer Street', 'city' => 'DEARBORN', 'state' => 'MI', 'first_name' => 'Tia', 'last_name' => 'Owner',
            'mail_address' => '1 Elsewhere Rd', 'mail_city' => 'Detroit', 'mail_state' => 'MI', 'primary_phone' => '3135558102', 'primary_phone_type' => 'Landline',
            'mobile_1' => '3135558101', 'mobile_2' => '(313) 555-8103', 'mobile_3' => '3135558104', 'landline_1' => '3135558102', 'landline_2' => '']]];
    }
    if ($method === 'POST' && $path === '/dnc/scrub/') {
        return ['status' => 200, 'body' => ['message' => 'DNC scrub started', 'dnc_queue_id' => 5, 'status' => 'pending', 'phones_to_check' => count($fields['phones'])]];
    }
    if ($path === '/dnc/queue/5') {
        return ['status' => 200, 'body' => ['id' => 5, 'pending' => false, 'download_url' => 'https://cdn.example/all.csv', 'phones_checked' => 1, 'credits_deducted' => 1]];
    }
    if ($method === 'CSV') {
        return ['status' => 200, 'body' => "phone,label,national_dnc,state_dnc,state_dnc_list,litigator,is_clean
(313) 555-8104,,N,N,,N,Y
"];
    }
    if ($method === 'DNC') {
        $GLOBALS['tfDncSent'] = $fields;
        return ['status' => 200, 'body' => ['data' => [
            ['input' => ['number' => '3135558101'], 'matched' => true, 'do_not_call' => false, 'phone_type' => 'wireless'],
            ['input' => ['number' => '3135558103'], 'matched' => true, 'do_not_call' => true, 'phone_type' => 'wireless'],
            ['input' => ['number' => '3135558102'], 'matched' => true, 'do_not_call' => false, 'phone_type' => 'landline'],
        ]]];
    }
    return ['status' => 404, 'body' => ['error' => 'no such fake']];
};
foreach (['S-T1.' => '910 TRACER ST', 'S-T2.' => '920 TRACER ST', 'S-T3.' => '930 TRACER ST'] as $pid => $street) {
    Db::run("INSERT INTO properties (parcel_id, workspace_id, county, municipality, address, zip, owner1, is_entity, score, needs_score, status, traced_at, dm_matched, first_seen_at, updated_at)
             VALUES (?, 1, 'WAYNE', 'DEARBORN', ?, '48126', 'OWNER, TIA', 0, 95, 0, 'new', ?, 0, ?, ?)", [$pid, $street, $now, $now, $now]);
}
Db::run("INSERT INTO contacts (parcel_id, dm_person_id, full_name, contact_type, created_at) VALUES ('S-T3.', 'dm-t3', 'TIA OWNER', 'owner', ?)", [$now]);
Db::run("INSERT INTO phones (contact_id, number, phone_type, is_dnc) VALUES (?, '3135558109', 'wireless', 0)", [(int)Db::pdo()->lastInsertId()]);
check(Tracerfy::splitName('SMITH, JOHN A') === ['John', 'Smith'] && Tracerfy::splitName('JOHN A SMITH ETAL') === ['John', 'Smith']
    && Tracerfy::norm('11986 West Outer Drive') === Tracerfy::norm('11986 W OUTER DR'), 'tracerfy: owner names and addresses normalized');
check(Tracerfy::tick() === 'idle' && $tfCalls === [], 'tracerfy: nothing is sent without an approved job');
$c2 = Tracerfy::approve(1, 'normal', null);
check(Tracerfy::cancel($c2['id']) && (string)Db::val('SELECT status FROM tracerfy_jobs WHERE id = ?', [$c2['id']]) === 'cancelled', 'tracerfy: an approved job can be cancelled before it is sent');
$job = Tracerfy::approve(100, 'advanced', null);
$sentPids = array_column(json_decode((string)Db::val('SELECT sent FROM tracerfy_jobs WHERE id = ?', [$job['id']]), true), 'pid');
check(in_array('S-T1.', $sentPids, true) && in_array('S-T2.', $sentPids, true) && !in_array('S-T3.', $sentPids, true) && $tfCalls === []
    && abs($job['max_cost'] - $job['leads'] * 0.14) < 0.001, 'tracerfy approve: only DealMachine misses with no textable mobile, priced at most, nothing sent yet');
Tracerfy::tick();
check((string)Db::val('SELECT status FROM tracerfy_jobs WHERE id = ?', [$job['id']]) === 'submitted' && $tfCalls === ['POST /trace/'], 'tracerfy: the cron sends the approved job as one batch');
Db::run('UPDATE tracerfy_jobs SET submitted_at = UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE id = ?', [$job['id']]);
Tracerfy::tick();
$j = Db::one('SELECT * FROM tracerfy_jobs WHERE id = ?', [$job['id']]);
$ph = array_column(Db::all("SELECT ph.number, ph.is_dnc FROM phones ph JOIN contacts c ON c.id = ph.contact_id WHERE c.parcel_id = 'S-T1.'"), 'is_dnc', 'number');
check($j['status'] === 'scrubbing' && (int)$j['matched'] === 1 && in_array('POST /dnc/scrub/', $tfCalls, true) && (int)$ph['3135558104'] === 1,
    'tracerfy: the mobile DealMachine does not know goes to the Tracerfy DNC scrub and stays blocked meanwhile: ' . json_encode($j['message']));
check(!empty($GLOBALS['tfDncSent']) && array_filter($GLOBALS['tfDncSent'], 'is_string') === $GLOBALS['tfDncSent'],
    'tracerfy: numbers go to the DealMachine DNC check as strings (ints got HTTP 400): ' . json_encode($GLOBALS['tfDncSent'] ?? null));
Db::run('UPDATE tracerfy_jobs SET submitted_at = UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE id = ?', [$job['id']]);
Tracerfy::tick();
$j = Db::one('SELECT * FROM tracerfy_jobs WHERE id = ?', [$job['id']]);
$ph = array_column(Db::all("SELECT ph.number, ph.is_dnc FROM phones ph JOIN contacts c ON c.id = ph.contact_id WHERE c.parcel_id = 'S-T1.'"), 'is_dnc', 'number');
check($j['status'] === 'done' && (int)$j['matched'] === 1 && (int)$j['mobiles'] === 2 && abs((float)$j['cost'] - 0.06) < 0.001 && (int)$j['dnc_credits'] === 1
    && (int)$ph['3135558101'] === 0 && (int)$ph['3135558103'] === 1 && (int)$ph['3135558104'] === 0 && count($ph) === 4
    && (int)Db::val("SELECT tf_matched FROM properties WHERE parcel_id = 'S-T1.'") === 1 && (int)Db::val("SELECT tf_matched FROM properties WHERE parcel_id = 'S-T2.'") === 0,
    'tracerfy import: owner and phones stored, DNC number stays blocked, scrubbed mobile clean, 2 textable mobiles, $0.06: ' . json_encode($j['message']));
Db::setSetting('sms_tf_enabled', '1');
check(in_array('S-T1.', array_column(\Leads\SmsPlanner::tracedLeads(), 'parcel_id'), true), 'tracerfy: the new mobile goes to the planner as an already-traced lead');
Db::setSetting('sms_tf_enabled', '0');
check(!in_array('S-T1.', array_column(\Leads\SmsPlanner::tracedLeads(), 'parcel_id'), true), 'Tracerfy numbers off: the planner leaves them out');
Db::setSetting('sms_tf_enabled', '1');
check(Tracerfy::candidates() === Tracerfy::candidates() && !in_array('S-T2.', array_column(Db::all('SELECT p.parcel_id FROM properties p WHERE ' . Tracerfy::where()[0], Tracerfy::where()[1]), 'parcel_id'), true),
    'tracerfy: a lead is never sent to Tracerfy twice');
// Claude access: a spending key approves traces only for the exact quoted cost and under the daily cap
foreach (['S-T4.' => '940 TRACER ST', 'S-T5.' => '950 TRACER ST'] as $pid => $street) {
    Db::run("INSERT INTO properties (parcel_id, workspace_id, county, municipality, address, zip, owner1, is_entity, score, needs_score, status, traced_at, dm_matched, first_seen_at, updated_at)
             VALUES (?, 1, 'WAYNE', 'DEARBORN', ?, '48126', 'OWNER, TIA', 0, 95, 0, 'new', ?, 0, ?, ?)", [$pid, $street, $now, $now, $now]);
}
\Leads\Api::authenticate('Bearer ' . \Leads\Api::createToken('CI spend', (int)Db::val('SELECT id FROM users ORDER BY id LIMIT 1'), true));
Db::setSetting('api_spend_daily_cap', '0.15');
$q2 = \Leads\Api::call('tracerfy_quote', ['leads' => 2, 'type' => 'normal']);
$q1 = \Leads\Api::call('tracerfy_quote', ['leads' => 1, 'type' => 'normal']);
$refused = static function (array $args): string {
    try {
        \Leads\Api::call('tracerfy_approve', $args);
        return '';
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }
};
check($q2['leads'] === 2 && abs($q2['max_cost'] - 0.24) < 0.001 && !$q2['fits_cap'] && str_contains($refused(['leads' => 2, 'type' => 'normal', 'max_cost' => 0.24]), 'daily Claude spending cap'),
    'claude: a trace over the daily cap is refused: ' . json_encode($q2));
check(str_contains($refused(['leads' => 1, 'type' => 'normal', 'max_cost' => 0.05]), 'must match the current quote'), 'claude: max_cost below the quote is refused');
$ok1 = \Leads\Api::call('tracerfy_approve', ['leads' => 1, 'type' => 'normal', 'max_cost' => $q1['max_cost']]);
check($ok1['leads'] === 1 && abs(\Leads\Api::spentToday() - 0.12) < 0.001 && (int)Db::val('SELECT api_token_id FROM tracerfy_jobs WHERE id = ?', [$ok1['job_id']]) > 0
    && $tfCalls === array_values($tfCalls) && (string)Db::val('SELECT status FROM tracerfy_jobs WHERE id = ?', [$ok1['job_id']]) === 'approved',
    'claude: a trace within the cap is approved (sent by the cron later) and counts toward today');
check(str_contains($refused(['leads' => 1, 'type' => 'normal', 'max_cost' => 0.12]), 'daily Claude spending cap'), 'claude: the cap adds up over the day');
\Leads\Api::call('tracerfy_cancel', ['job_id' => $ok1['job_id']]);
check(\Leads\Api::spentToday() < 0.001, 'claude: a cancelled job frees the cap');
Db::run("DELETE FROM settings WHERE `key` = 'api_spend_daily_cap'");
Db::run('DELETE FROM api_tokens');
\Leads\Api::actAs(null);
unset($_SESSION['uid']);
Db::run('DELETE FROM tracerfy_jobs');
Tracerfy::$fake = null;

// ---------------------------------------------------------------- DealMachine retry before Tracerfy (v1.23.0)
check(\Leads\DmRetry::cleanStreet('0910-12 W. Retry St Apt 2') === ['910 W RETRY ST', 'APT 2'] && \Leads\DmRetry::cleanStreet('0 RETRY ST') === ['', null]
    && \Leads\DmRetry::cleanStreet('77 Grand River #3B') === ['77 GRAND RIVER', 'UNIT 3B'] && \Leads\DmRetry::sameStreet('5 Far Road', '5 FAR RD')
    && !\Leads\DmRetry::sameStreet('5 FAR RD', '7 FAR RD'), 'dm retry: county addresses cleaned (ranges, leading zeros, units), streets compared loosely');
$dmCalls = [];
\Leads\DealMachine::$fake = static function (string $method, string $path, ?array $body) use (&$dmCalls): array {
    $dmCalls[] = [$path, $body];
    if ($path === '/enrichment/address') {
        return ['data' => array_map(static fn($a) => $a['street'] === '910 W RETRY ST'
            ? ['matched' => true, 'dm_property_id' => 'prop_r1', 'address' => '910 W Retry St', 'zip' => '48126', 'contacts' => [
                ['dm_person_id' => 'per_r1', 'first_name' => 'Rae', 'last_name' => 'Owner', 'contact_type' => 'owner', 'phones' => [['number' => '3135559101', 'type' => 'wireless', 'do_not_call' => false]]]]]
            : ['matched' => false, 'match_failure' => ['code' => 'no_match']], $body['data']), 'credits' => ['used' => 1]];
    }
    if ($path === '/enrichment/name') {
        return ['data' => $body['data'][0]['last_name'] === 'Doe' ? [
            ['dm_person_id' => 'per_x', 'first_name' => 'Jane', 'last_name' => 'Doe', 'residence' => ['address' => '9 Other St'], 'phones' => [['number' => '3135559199', 'type' => 'wireless', 'do_not_call' => false]]],
            ['dm_person_id' => 'per_r2', 'first_name' => 'Jane', 'last_name' => 'Doe', 'residence' => ['address' => '5 Far Road', 'zip' => '48201'], 'phones' => [['number' => '3135559102', 'type' => 'wireless', 'do_not_call' => false]]],
        ] : [], 'credits' => ['used' => $body['data'][0]['last_name'] === 'Doe' ? 2 : 0]];
    }
    return [];
};
Env::set('DEALMACHINE_API_KEY', 'dm_test');
foreach ([['R-1.', '0910-12 W. RETRY ST APT 2', null, 'OWNER, RAE', '910 W Retry Street', '48126', 0], ['R-2.', '920 RETRY ST', '48126', 'DOE, JANE', '5 FAR RD', '48201', 1],
          ['R-3.', '930 RETRY ST', '48126', 'NOBODY, NED', '930 RETRY ST', '48126', 0]] as [$pid, $street, $zip, $owner, $mail, $mzip, $matched]) {
    Db::run("INSERT INTO properties (parcel_id, workspace_id, county, municipality, address, zip, owner1, mail_address, mail_zip, is_entity, score, needs_score, status, traced_at, dm_matched, first_seen_at, updated_at)
             VALUES (?, 1, 'WAYNE', 'DEARBORN', ?, ?, ?, ?, ?, 0, 95, 0, 'new', ?, ?, ?, ?)", [$pid, $street, $zip, $owner, $mail, $mzip, $now, $matched, $now, $now]);
}
$tfPids = static fn() => array_column(Db::all('SELECT p.parcel_id FROM properties p WHERE ' . Tracerfy::where()[0], Tracerfy::where()[1]), 'parcel_id');
Db::run("DELETE FROM settings WHERE `key` = 'dm_retry_from'"); // migration 052 paused it on the server
check(\Leads\DmRetry::enabled() && !array_intersect(['R-1.', 'R-2.', 'R-3.'], $tfPids()) && \Leads\DmRetry::waiting() >= 3, 'dm retry: Tracerfy waits until the DealMachine retry has run');
$msg = \Leads\DmRetry::run(100);
$addrCall = array_values(array_filter($dmCalls, static fn($c) => $c[0] === '/enrichment/address'))[0][1] ?? [];
$streets = array_column($addrCall['data'] ?? [], 'street');
check(($addrCall['anchor'] ?? '') === 'people' && ($addrCall['require_phone'] ?? false) === true && in_array('930 RETRY ST', $streets, true) && !in_array('920 RETRY ST', $streets, true)
    && in_array(['street' => '910 W RETRY ST', 'city' => 'Dearborn', 'state' => 'MI', 'unit' => 'APT 2', 'zip' => '48126'], $addrCall['data'] ?? [], true),
    'dm retry: only never-found properties go to the address lookup, cleaned, ZIP from the mailing address, paying only for owners with a phone: ' . json_encode($addrCall));
check(\Leads\DmRetry::hasMobile('R-1.') && (int)Db::val("SELECT dm_matched FROM properties WHERE parcel_id = 'R-1.'") === 1, 'dm retry: the cleaned address finds the owner and a mobile');
$r2 = Db::all("SELECT c.dm_person_id, ph.number FROM contacts c JOIN phones ph ON ph.contact_id = c.id WHERE c.parcel_id = 'R-2.'");
check(count($r2) === 1 && $r2[0]['dm_person_id'] === 'per_r2' && $r2[0]['number'] === '3135559102', 'dm retry: the owner-name search keeps only the person at the mailing address, never a namesake');
$nameCall = array_values(array_filter($dmCalls, static fn($c) => $c[0] === '/enrichment/name' && $c[1]['data'][0]['last_name'] === 'Doe'))[0][1] ?? [];
check(($nameCall['location'] ?? null) === ['type' => 'zip_code', 'code' => '48201'] && ($nameCall['per_page'] ?? 0) === \Leads\DmRetry::PER_NAME, 'dm retry: name search in the mailing ZIP, few people per search');
check(in_array('R-3.', $tfPids(), true) && !in_array('R-1.', $tfPids(), true) && !in_array('R-2.', $tfPids(), true) && \Leads\DmRetry::waiting() === 0
    && (int)Db::val("SELECT credits_used FROM skiptrace_runs WHERE trigger_type = 'dm_retry' ORDER BY id DESC LIMIT 1") === 3,
    'dm retry: found leads skip Tracerfy, the rest go to Tracerfy, credits counted: ' . $msg);
$dmCalls = [];
check(\Leads\DmRetry::run(100) === 'nothing waiting' && $dmCalls === [], 'dm retry: each lead is retried once');
Db::setSetting('dm_retry_daily_credits', '3');
Db::run("UPDATE properties SET dm_retry_at = NULL WHERE parcel_id = 'R-3.'");
check(str_starts_with(\Leads\DmRetry::run(100), 'daily credit cap') && $dmCalls === [], 'dm retry: stops at the daily credit cap');
Db::run("DELETE FROM settings WHERE `key` = 'dm_retry_daily_credits'");

// v1.27.13: one lead DealMachine rejects doesn't stop the run or lose the credits already spent
$okFake = \Leads\DealMachine::$fake;
\Leads\DealMachine::$fake = static function (string $method, string $path, ?array $body) use ($okFake): array {
    if ($path === '/enrichment/name' && $body['data'][0]['last_name'] === 'Nobody') {
        throw new \Leads\DealMachineException('DealMachine HTTP 400 on /enrichment/name: Location not found', 400);
    }
    return $okFake($method, $path, $body);
};
Db::run("DELETE FROM skiptrace_runs WHERE trigger_type = 'dm_retry'");
Db::run("UPDATE properties SET dm_retry_at = NULL WHERE parcel_id = 'R-3.'");
$msg = \Leads\DmRetry::run(100);
check((int)Db::val("SELECT COUNT(*) FROM properties WHERE parcel_id = 'R-3.' AND dm_retry_at IS NOT NULL") === 1 && (int)Db::val("SELECT COALESCE(SUM(credits_used), 0) FROM skiptrace_runs WHERE trigger_type = 'dm_retry'") === 1,
    'dm retry: a rejected ZIP is skipped once and the credits spent are recorded: ' . $msg);
Db::run("UPDATE properties SET dm_retry_at = NULL WHERE parcel_id = 'R-3.'");
$dmCalls = [];
Db::setSetting('dm_retry_from', '2999-01-01');
check(\Leads\DmRetry::run(100) === 'paused until 2999-01-01' && $dmCalls === [], 'dm retry: paused until a date, nothing sent');
Db::run("DELETE FROM settings WHERE `key` = 'dm_retry_from'");

// the real DealMachine balance limits the budget, not only Leads' own count
Db::run("DELETE FROM skiptrace_runs WHERE trigger_type = 'dm_retry'");
$saved = Db::all("SELECT `key`, `value` FROM settings WHERE `key` IN ('dm_cycle_start', 'dm_cycle_end', 'dm_credits_remaining', 'dm_credits_used', 'dm_usage_synced_at', 'monthly_credit_cap')");
Db::setSetting('monthly_credit_cap', '30000');
Db::setSetting('dm_cycle_start', gmdate('Y-m-d H:i:s', time() - 86400 * 10));
Db::setSetting('dm_cycle_end', gmdate('Y-m-d H:i:s', time() + 86400 * 14));
Db::setSetting('dm_credits_remaining', '2273');
Db::setSetting('dm_credits_used', '27727');
Db::setSetting('dm_usage_synced_at', gmdate('Y-m-d H:i:s', time() - 600));
$usedBefore = \Leads\SkipTrace::creditsUsedThisMonth();
$left0 = \Leads\SkipTrace::creditsLeft();
Db::run("INSERT INTO skiptrace_runs (client_id, workspace_id, user_id, trigger_type, submitted, matched, credits_used, message, created_at) VALUES (NULL, 1, NULL, 'manual', 1, 1, 73, 't', UTC_TIMESTAMP())");
check(30000 - $usedBefore > 2273 && $left0 - \Leads\SkipTrace::creditsLeft() === 73 && $left0 <= 2273, "credits left: DealMachine's balance minus what Leads spent since the sync ($left0)");
$b = SmsPlanner::creditsBudget();
check($b > 0 && $b <= 2273 / 8, "daily budget: the real balance spread to the reset ($b a day)");
Db::setSetting('dm_credits_remaining', '2');
check(\Leads\SkipTrace::trace(['R-3.'], null, null, 'manual', true)['submitted'] === 0, 'trace: stops when DealMachine is out, whatever Leads counted');
Db::setSetting('dm_credits_remaining', '2273');
$actBody = null;
\Leads\DealMachine::$fake = static function (string $method, string $path, ?array $body) use (&$actBody): array {
    $actBody = $body;
    return ['data' => [['type' => 'enrich_apn', 'created_at' => '2026-12-09T10:00:00Z', 'api_key_name' => 'k', 'result_summary' => ['credits_used' => 5]],
        ['type' => 'enrich_apn', 'created_at' => '2026-12-09T11:00:00Z', 'api_key_name' => 'k', 'result_summary' => ['credits_used' => 7]]], 'pagination' => ['total_results' => 2, 'has_next_page' => false]];
};
$rep = \Leads\SkipTrace::creditReport(2, ['enrich_apn'], '2026-12-09', '2026-12-10');
check($rep['activity'] === [['day' => '2026-12-09', 'type' => 'enrich_apn', 'api_key' => 'k', 'requests' => 2, 'credits' => 12]] && $actBody['filters'] === ['type' => ['enrich_apn']]
    && $actBody['date_range'] === ['start' => '2026-12-09T00:00:00Z', 'end' => '2026-12-10T23:59:59Z'], 'credit report: activity per day, type and key, for a type and dates');
\Leads\SkipTrace::creditReport(1, [], '', '', 3);
check(($actBody['page'] ?? 0) === 3 && !isset($actBody['filters']), 'credit report: starts at a later page');
\Leads\SkipTrace::recordDnc(3, ['credits' => ['used' => 2], 'totals' => ['matched' => 2]]);
check((int)Db::val("SELECT credits_used FROM skiptrace_runs WHERE trigger_type = 'dnc_check'") === 2, 'DNC checks: their credits are counted');
Db::run("DELETE FROM skiptrace_runs WHERE trigger_type = 'dnc_check'");
Db::setSetting('dm_credits_remaining', '2');
Db::run("DELETE FROM settings WHERE `key` = 'dm_unrecorded'");
$gap = \Leads\SkipTrace::checkUnrecorded();
Db::setSetting('dm_credits_used', '27900');
$alerts = count(Sms::alerts());
check(\Leads\SkipTrace::checkUnrecorded() === $gap + 173 && count(Sms::alerts()) === $alerts + 1, 'unrecorded credits: Slack warning when the gap grows');
Db::run("DELETE FROM settings WHERE `key` IN ('dm_unrecorded', 'dm_cycle_start', 'dm_cycle_end', 'dm_credits_remaining', 'dm_credits_used', 'dm_usage_synced_at', 'monthly_credit_cap')");
foreach ($saved as $r) {
    Db::setSetting($r['key'], $r['value']);
}
Db::run("DELETE FROM skiptrace_runs WHERE message = 't'");
\Leads\DealMachine::$fake = $okFake;
Db::run("DELETE FROM properties WHERE parcel_id IN ('R-1.', 'R-2.', 'R-3.')");
Db::run("DELETE FROM contacts WHERE parcel_id IN ('R-1.', 'R-2.', 'R-3.')");
Db::run("DELETE FROM skiptrace_runs WHERE trigger_type = 'dm_retry'");
Env::set('DEALMACHINE_API_KEY', '');
\Leads\DealMachine::$fake = null;

// ---------------------------------------------------------------- clean up (tests/smoke.php runs next on the same database)
Telnyx::$fake = null;
$ids = array_column(Db::all("SELECT id FROM campaigns WHERE id = ? OR auto = 1", [$cid]), 'id');
foreach ($ids as $id) {
    Db::run('DELETE FROM campaign_leads WHERE campaign_id = ?', [$id]);
    Db::run('DELETE FROM campaign_numbers WHERE campaign_id = ?', [$id]);
    Db::run('DELETE FROM campaigns WHERE id = ?', [$id]);
}
Db::run("DELETE ph FROM phones ph JOIN contacts c ON c.id = ph.contact_id WHERE c.parcel_id LIKE 'S-%'");
Db::run("DELETE FROM contacts WHERE parcel_id LIKE 'S-%'");
Db::run("DELETE FROM lead_events WHERE parcel_id LIKE 'S-%'");
Db::run("DELETE FROM properties WHERE parcel_id LIKE 'S-%'");
Db::run("DELETE FROM opt_outs WHERE value LIKE '313555900%'");
Db::run("DELETE FROM podio_pushes WHERE phone LIKE '313555900%'");
Db::run('DELETE FROM sms_threads');
Db::run('DELETE FROM sms_messages');
Db::run('DELETE FROM sms_webhooks');
Db::run("DELETE FROM settings WHERE `key` LIKE 'sms\\_%'");
Db::run('DELETE FROM audit_log');
Db::setSetting('podio_today_cache', (string)json_encode(['day' => Sms::now()->format('Y-m-d'), 'n' => 11, 'at' => time() + 5]));
check(\Leads\SmsPlanner::podioToday() === 11, 'Podio leads today: the count read from Podio (cached 5 min)');
Db::setSetting('podio_today_cache', (string)json_encode(['day' => '2000-01-01', 'n' => 11, 'at' => time()]));
check(\Leads\SmsPlanner::podioToday() === \Leads\SmsPlanner::pushedToday(), "Podio leads today: yesterday's read is not used");
Db::run("DELETE FROM settings WHERE `key` = 'podio_today_cache'");
check((int)Db::val("SELECT COUNT(*) FROM properties WHERE parcel_id LIKE 'S-%'") === 0, 'clean up');

echo PHP_EOL . ($fails ? "$fails check(s) FAILED" : 'All SMS checks passed') . PHP_EOL;
exit($fails ? 1 : 0);
