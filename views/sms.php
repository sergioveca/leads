<?php
/** @var string $filter @var array $threads @var array $stats @var array $settings @var ?array $plan @var int $pool @var ?array $draft
 *  @var array $alerts @var bool $configured @var bool $inWindow @var ?array $job @var ?array $autoJob @var string $q @var int $page @var array $counts @var int $tfMisses */
$on = $settings['sms_enabled'] === '1';
$auto = $settings['sms_auto'] === '1';
$days = array_map('intval', explode(',', $settings['sms_days']));
$stateLabel = ['active' => 'In sequence', 'replied' => 'Replied', 'stopped' => 'Stopped', 'failed' => 'Failed', 'done' => 'Sequence done'];
?>
<h1>SMS <span class="mute small">Home Detroit · Telnyx <?= e(implode(' · ', \Leads\Telnyx::numbers()) ?: 'number not set') ?></span></h1>

<?php if (!$configured): ?>
<div class="flash err">Telnyx is not configured: TELNYX_API_KEY and TELNYX_FROM_NUMBER must be in the server .env.</div>
<?php elseif (($keyProblem = \Leads\Telnyx::keyProblem()) !== null): ?>
<div class="flash err">Texts will fail: <?= e($keyProblem) ?></div>
<?php endif; ?>

<div class="grid2">
  <div class="card">
    <h2 style="margin-top:0">Today
      <span class="chip <?= $on ? 'okc' : 'dnc' ?>"><?= $on ? 'Sending ON' : 'Sending OFF' ?></span>
      <?php if ($on): ?><span class="chip"><?= $inWindow ? 'In sending window' : 'Outside sending window' ?></span><?php endif; ?>
      <?php if ($auto): ?><span class="chip okc">Planner</span><?php endif; ?></h2>
    <dl class="kv">
      <dt>Texts sent</dt><dd><b><?= number_format($stats['sent_today']) ?></b> of <?= number_format((int)$settings['sms_daily_cap']) ?> a day
        · <?= number_format($stats['first_today']) ?> first texts · <?= number_format($stats['sent_today'] - $stats['first_today']) ?> follow-ups</dd>
      <dt>Delivered</dt><dd><?= number_format($stats['delivered_today']) ?> today<?= $stats['failed_today'] ? ' · <span class="status-error">' . number_format($stats['failed_today']) . ' failed</span>' : '' ?>
        <?php if ($stats['delivery_rate_2d'] !== null): ?> · <span class="<?= $stats['delivery_rate_2d'] < 85 ? 'status-error' : 'status-ok' ?>"><?= e((string)$stats['delivery_rate_2d']) ?>%</span> over 2 days (<?= number_format($stats['delivery_sample_2d']) ?> texts)<?php endif; ?></dd>
      <dt>Replies</dt><dd><b><?= number_format($stats['replies_today']) ?></b> today · <a href="/sms?f=unread"><?= number_format($stats['unread']) ?> unread</a>
        · <?= number_format($stats['optouts_today']) ?> STOP · <?= number_format($stats['podio_today']) ?> in Podio<?= $stats['pushed_today'] !== $stats['podio_today'] ? ' <span class="mute small">(' . number_format($stats['pushed_today']) . ' pushed from Leads)</span>' : '' ?></dd>
      <dt>Queue</dt><dd><?= number_format($stats['due_now']) ?> due now · <?= number_format($stats['queued']) ?> numbers in sequence (<?= number_format($stats['queued_first']) ?> waiting for their first text)</dd>
      <dt>Webhooks</dt><dd><?= number_format($stats['webhooks_24h']) ?> in 24 h<?= $stats['unverified_24h'] ? ' · <span class="status-error">' . number_format($stats['unverified_24h']) . ' with a bad signature (forwarded, not applied)</span>' : '' ?>
        <?= $stats['forward_waiting'] ? ' · <span class="status-error">' . number_format($stats['forward_waiting']) . ' waiting to be forwarded</span>' : '' ?></dd>
      <dt>Sender</dt><dd class="small"><?php $age = \Leads\Sms::workerAge(); if ($age !== null && $age < 120): ?><span class="status-ok">running</span> · last beat <?= (int)$age ?> s ago<?php elseif ($on && $inWindow): ?><span class="status-error">starting</span> (the 10-minute task restarts it)<?php else: ?><span class="mute">idle (sending off or outside the window)</span><?php endif; ?></dd>
      <dt>Last send run</dt><dd class="small"><?= $job ? e(when($job['last_started_at'])) . ' · <span class="status-' . e($job['status']) . '">' . e((string)$job['message']) . '</span>' : '<span class="mute">not run yet</span>' ?></dd>
    </dl>
  </div>

  <div class="card">
    <h2 style="margin-top:0">Today's plan <?php if ($auto): ?><span class="chip okc">Planner ON</span><?php else: ?><span class="chip dnc">Planner OFF</span><?php endif; ?>
      <?php if ($plan): ?><span class="chip <?= $plan['pace'] === 'fast' ? 'dnc' : '' ?>"><?= $plan['pace'] === 'fast' ? 'Fast pause' : 'Normal pause' ?></span><?php endif; ?></h2>
    <?php if ($plan): $pd = json_decode((string)$plan['detail'], true) ?: []; $al = $pd['alloc'] ?? []; $yl = $pd['yields'] ?? []; ?>
    <dl class="kv">
      <dt>Goal</dt><dd><b><?= (int)$plan['goal'] ?></b> Podio leads · <b><?= number_format((float)$plan['expected'], 1) ?></b> expected from today's texts
        (<?= number_format((float)$plan['expected_sent'], 1) ?> from texts already sent) · <?= number_format($stats['podio_today']) ?> in Podio so far <span class="mute small">(read from Podio)</span></dd>
      <?php if ($plan['short_reason']): ?><dt>Short</dt><dd class="status-error"><?= e($plan['short_reason']) ?></dd><?php endif; ?>
      <?php if ($tfMisses > 0): ?><dt>Tracerfy</dt><dd><?= number_format($tfMisses) ?> DealMachine misses could be traced again · <a href="/tracerfy">approve on Tracerfy</a></dd><?php endif; ?>
      <?php $bud = \Leads\SmsPlanner::budget(); if ($bud !== null): $bl = max(0, (int)$bud['total'] - (int)$stats['sent_today']); ?>
      <dt>Text budget</dt><dd><b><?= number_format((int)$bud['total']) ?></b> texts today to reach ~<?= e((string)$bud['target']) ?> leads
        (goal + <?= (int)$settings['sms_goal_margin'] ?>%<?= !empty($pd['fresh']) ? ', new list being worked: up to ' . (int)$settings['sms_fresh_goal_pct'] . '% of the goal' : '' ?>)
        <?php if (isset($bud['pending'])): ?>· <?= (int)$bud['podio'] ?> in Podio + ~<?= e((string)$bud['pending']) ?> still expected today from texts sent<?php endif; ?>
        · <?= number_format($bl) ?> left<?= $bl === 0 ? ' · <span class="status-ok">goal reached, no more texts today</span>' : '' ?></dd>
      <?php endif; ?>
      <dt>Room left today</dt><dd><?= number_format((int)($pd['room'] ?? $plan['capacity'])) ?> texts fit at the <?= e($plan['pace']) ?> pause</dd>
      <dt>Credits</dt><dd><?= number_format((int)$plan['credits_spent']) ?> of <?= number_format((int)$plan['credits_budget']) ?> spent today
        <span class="mute small">(<?= e((string)($pd['credits_per_lead'] ?? '?')) ?> credits and <?= e((string)($pd['numbers_per_lead'] ?? '?')) ?> textable numbers per traced lead · <?= number_format((int)($pd['traceable'] ?? 0)) ?> leads left to trace)</span></dd>
    </dl>
    <table class="small">
      <tr><th>Texts</th><th>Sent today</th><th>Planned</th><th>Leads per 100 texts</th><th>Measured on</th></tr>
      <?php
      $labels = ['new' => 'First texts', 'fu1' => 'Follow-up 1 (day 3)', 'fu2' => 'Follow-up 2 (day 7)', 'fu3' => 'Follow-up 3 (day 14)', 'fu4' => 'County date text (day 21)'];
      foreach ($labels as $k => $lab):
          $planned = $k === 'new' ? (int)($al['due_new']['n'] ?? 0) + (int)($al['traced']['n'] ?? 0) + (int)($al['pending']['n'] ?? 0) + (int)($al['trace']['n'] ?? 0) : (int)($al["due_$k"]['n'] ?? 0); ?>
      <tr><td><?= $lab ?></td><td><?= number_format((int)($pd['sent'][$k] ?? 0)) ?></td><td><?= number_format($planned) ?></td>
        <td><?= number_format(100 * (float)($yl[$k]['yield'] ?? 0), 2) ?></td>
        <td class="mute"><?= number_format((int)($yl[$k]['texts'] ?? 0)) ?> texts, <?= number_format((float)($yl[$k]['leads'] ?? 0)) ?> leads</td></tr>
      <?php endforeach; ?>
    </table>
    <p class="mute small">First texts planned: <?= number_format((int)($al['due_new']['n'] ?? 0)) ?> queued · <?= number_format((int)($al['traced']['n'] ?? 0)) ?> from leads already traced
      · <?= number_format((int)($al['pending']['n'] ?? 0) + (int)($al['trace']['n'] ?? 0)) ?> from new traces. Updated <?= e(when($plan['updated_at'])) ?>.</p>
    <?php else: ?>
    <p class="mute"><?= $auto ? 'The planner builds the day at 7 a.m. on sending days.' : 'Turn the planner on in the settings below: it decides every sending day how to reach the lead goal.' ?></p>
    <?php endif; ?>
    <dl class="kv">
      <dt>Pool to trace</dt><dd><?= number_format($pool) ?> leads <span class="mute small">(Home Detroit, New, individual owner, score <?= (int)$settings['sms_min_score'] ?>+, never texted)</span></dd>
      <dt>Last planner run</dt><dd class="small"><?= $autoJob ? e(when($autoJob['last_started_at'])) . ' · ' . e((string)$autoJob['message']) : '<span class="mute">not run yet</span>' ?></dd>
      <?php if ($draft): ?><dt>Tracing</dt><dd class="small"><a href="/campaign?id=<?= (int)$draft['id'] ?>"><?= e($draft['name']) ?></a> · <?= number_format(count(\Leads\Campaigns::untraced((int)$draft['id']))) ?> leads still to trace (queued automatically when done)</dd><?php endif; ?>
    </dl>
    <?php if ($alerts): ?>
    <h2>Alerts</h2>
    <ul class="small" style="margin:0;padding-left:18px">
      <?php foreach (array_slice($alerts, 0, 6) as $a): ?><li><span class="mute"><?= e(when($a['at'], 'M j g:i a')) ?></span> <?= e($a['text']) ?></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
</div>

<?php if ($past): ?>
<div class="card">
  <h2 style="margin-top:0">Follow up past campaigns <span class="mute small">texted by the SMS app (CSV exports)</span></h2>
  <p class="mute small">Leads asks the SMS app about each number: anyone who replied, opted out, failed, is DNC, in Podio, or a dead or delivered lead
    is left out. The rest continue the sequence where the SMS app stopped (one text so far → the day 3 message, then day 7 and 14,
    keeping the spacing). The planner also does this on its own every morning; texts go out best expected yield first.
    <?php if (!$bridge): ?><br><span class="status-error">SMS_HISTORY_BRIDGE_TOKEN is not in the server .env: Leads can't see who replied, so nothing will be queued.</span><?php endif; ?></p>
  <form method="post" action="/sms/import">
    <?= csrf_field() ?>
    <table>
      <tr><th></th><th>Campaign</th><th>Sent</th><th>Numbers</th><th>Not checked yet</th><th>Checking</th><th>Queued</th><th>Left out</th></tr>
      <?php foreach ($past as $c): ?>
      <tr><td><?php if ((int)$c['available'] > 0): ?><input type="checkbox" name="ids[]" value="<?= (int)$c['id'] ?>" checked><?php endif; ?></td>
        <td><a href="/campaign?id=<?= (int)$c['id'] ?>"><?= e($c['name']) ?></a></td>
        <td class="nowrap"><?= e(when($c['sent_at'] ?: $c['created_at'], 'M j')) ?></td>
        <td><?= number_format((int)$c['numbers']) ?></td><td><?= number_format((int)$c['available']) ?></td>
        <td><?= number_format((int)$c['checking']) ?></td><td><?= number_format((int)$c['queued']) ?></td><td><?= number_format((int)$c['skipped']) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php if (array_sum(array_column($past, 'available')) > 0): ?><p><button>Follow up the ticked campaigns</button></p><?php endif; ?>
  </form>
  <?php if ($skips): ?><p class="mute small">Left out: <?= e(implode(' · ', array_map(static fn($s) => $s['result'] . ' ' . number_format((int)$s['n']), $skips))) ?></p><?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
  <h2 style="margin-top:0">Conversations</h2>
  <?php $qs = static function (array $over = []) use ($filter, $q, $page): string { $a = array_filter(array_merge(['f' => $filter, 'q' => $q, 'p' => $page], $over), static fn($v) => $v !== '' && $v !== 1); return '?' . http_build_query($a); }; ?>
  <form method="get" action="/sms" class="filters">
    <?php foreach (\Leads\Sms::THREAD_FILTERS as $k => [$label]): ?>
      <a class="chip <?= $filter === $k ? 'okc' : '' ?>" href="/sms<?= e($qs(['f' => $k, 'p' => 1])) ?>"><?= e($label) ?> <?= number_format((int)($counts[$k] ?? 0)) ?></a>
    <?php endforeach; ?>
    <input type="hidden" name="f" value="<?= e($filter) ?>">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Phone or street" style="width:170px">
    <button class="secondary">Search</button><?php if ($q !== ''): ?> <a class="small" href="/sms<?= e($qs(['q' => '', 'p' => 1])) ?>">clear</a><?php endif; ?>
  </form>
  <table>
    <tr><th>Number</th><th>Property</th><th>Last message</th><th>State</th><th class="hide-sm">When</th><th></th></tr>
    <?php foreach ($threads as $t): ?>
    <tr<?= (int)$t['unread'] ? ' style="font-weight:600"' : '' ?>>
      <td class="nowrap"><a href="/sms/thread?phone=<?= e($t['phone']) ?>"><?= e(phone_fmt($t['phone'])) ?></a><?= $t['first_name'] ? '<div class="mute small">' . e($t['first_name']) . '</div>' : '' ?></td>
      <td class="small"><?php if ($t['parcel_id']): ?><a href="/lead?id=<?= urlencode((string)$t['parcel_id']) ?>"><?= e(explode(',', (string)($t['address'] ?: $t['prop_address'] ?: $t['parcel_id']))[0]) ?></a><?php else: ?><span class="mute">—</span><?php endif; ?></td>
      <td class="small"><?= $t['last_dir'] === 'inbound' ? '<b>Seller:</b> ' : '<span class="mute">Us:</span> ' ?><?= e(mb_strimwidth((string)$t['last_body'], 0, 110, '…')) ?></td>
      <td class="nowrap"><span class="chip"><?= e($stateLabel[$t['state']] ?? $t['state']) ?><?= $t['state'] === 'active' ? ' · ' . (int)$t['step'] . '/4' : '' ?></span>
        <?= $t['in_podio'] ? '<span class="chip okc">In Podio</span>' : '' ?></td>
      <td class="hide-sm small nowrap mute"><?= e(when($t['last_in_at'] ?? $t['last_out_at'] ?? $t['created_at'], 'M j g:i a')) ?></td>
      <td><form method="post" action="/sms/delete" onsubmit="return confirm('Delete the whole conversation with <?= e(phone_fmt($t['phone'])) ?>? Every text is removed and this cannot be undone. Opt-outs are kept.')">
        <?= csrf_field() ?><input type="hidden" name="phone" value="<?= e($t['phone']) ?>"><input type="hidden" name="back" value="<?= e($qs()) ?>">
        <button class="secondary small" title="Delete conversation" aria-label="Delete conversation">🗑</button></form></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$threads): ?><tr><td colspan="6" class="mute">Nothing here<?= $q !== '' ? ' for “' . e($q) . '”' : ' yet' ?>.</td></tr><?php endif; ?>
  </table>
  <?php $total = (int)($counts[$filter] ?? 0); $pages = max(1, (int)ceil($total / 50)); if ($pages > 1): ?>
  <p class="filters small">
    <?php if ($page > 1): ?><a class="chip" href="/sms<?= e($qs(['p' => $page - 1])) ?>">← Previous</a><?php endif; ?>
    <span class="mute">Page <?= $page ?> of <?= $pages ?> · <?= number_format($total) ?> conversations</span>
    <?php if ($page < $pages): ?><a class="chip" href="/sms<?= e($qs(['p' => $page + 1])) ?>">Next →</a><?php endif; ?>
  </p>
  <?php endif; ?>
</div>

<div class="card">
  <h2 style="margin-top:0">Settings</h2>
  <form method="post" action="/sms/settings">
    <?= csrf_field() ?>
    <div class="grid2">
      <div>
        <p><label><input type="checkbox" name="sms_enabled" value="1" <?= $on ? 'checked' : '' ?>> <b>Sending ON</b></label>
          <span class="mute small">Master switch. Off = nothing is texted (queued texts wait).</span></p>
        <p>Days: <?php foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'] as $d => $label): ?>
          <label style="margin-right:6px"><input type="checkbox" name="sms_days[]" value="<?= $d ?>" <?= in_array($d, $days, true) ? 'checked' : '' ?>> <?= $label ?></label><?php endforeach; ?></p>
        <p class="filters"><label>From<input type="time" name="sms_start" value="<?= e($settings['sms_start']) ?>"></label>
          <label>to<input type="time" name="sms_end" value="<?= e($settings['sms_end']) ?>"></label>
          <span class="mute small">Detroit time, 9 a.m.–9 p.m. at most.</span></p>
        <p class="filters"><label>Max texts a day<input type="number" name="sms_daily_cap" min="0" max="2000" value="<?= e($settings['sms_daily_cap']) ?>"></label></p>
        <p class="filters"><label>Pause between texts (seconds): from<input type="number" name="sms_gap_min" min="0" max="120" value="<?= e($settings['sms_gap_min']) ?>" style="width:70px"></label>
          <label>to<input type="number" name="sms_gap_max" min="0" max="300" value="<?= e($settings['sms_gap_max']) ?>" style="width:70px"></label>
          <span class="mute small">Random pause, like the SMS app (5–35 s ≈ 3 texts a minute). Sent by Leads' always-on sender; 0–0 = no pause.</span></p>
        <p class="filters"><label>Fast pause when behind: from<input type="number" name="sms_fast_gap_min" min="0" max="120" value="<?= e($settings['sms_fast_gap_min']) ?>" style="width:70px"></label>
          <label>to<input type="number" name="sms_fast_gap_max" min="0" max="300" value="<?= e($settings['sms_fast_gap_max']) ?>" style="width:70px"></label>
          <span class="mute small">The planner uses it for the rest of the day only when the normal pause can't reach the goal.</span></p>
        <p class="filters"><label>Sending numbers<input type="text" name="sms_from_numbers" value="<?= e(implode(', ', \Leads\Telnyx::numbers())) ?>" style="width:360px"></label>
          <span class="mute small">All on the HomeDetroit_ACQ profile and 10DLC campaign. Each seller stays on one number; new sellers go to the number with the fewest texts today; each number has its own spam brake. Same total volume.</span></p>
        <p><label><input type="checkbox" name="sms_allow_fast" value="1" <?= $settings['sms_allow_fast'] === '1' ? 'checked' : '' ?>> Allow the fast pause</label>
          <span class="mute small">Off = no catch-up bursts when behind on the goal (bursts get texts blocked as spam).</span></p>
        <p>Hold follow-ups: <?php $held = \Leads\Sms::heldSteps(); foreach ([1, 2, 3, 4] as $st): ?>
          <label><input type="checkbox" name="sms_hold_steps[]" value="<?= $st ?>" <?= in_array($st, $held, true) ? 'checked' : '' ?>> <?= $st ?></label>
          <?php endforeach; ?><span class="mute small">Held follow-ups wait in the queue (e.g. while carriers block one of them).</span></p>
        <p><label><input type="checkbox" name="sms_skip_blocked" value="1" <?= $settings['sms_skip_blocked'] === '1' ? 'checked' : '' ?>> Never re-text blocked numbers</label>
          <span class="mute small">A number a carrier blocked as spam (40002) gets no more texts; retrying blocked numbers gets blocked again.</span></p>
        <p><label><input type="checkbox" name="sms_one_per_lead" value="1" <?= $settings['sms_one_per_lead'] === '1' ? 'checked' : '' ?>> One number per seller</label>
          <span class="mute small">First texts go to one number of a lead at a time; its other numbers wait <?= \Leads\Sms::ONE_PER_LEAD_DAYS ?> days (the same text to several numbers gets blocked).</span></p>
        <p><label><input type="checkbox" name="sms_first_enabled" value="1" <?= $settings['sms_first_enabled'] === '1' ? 'checked' : '' ?>> Send first texts</label>
          <span class="mute small">Off = follow-ups only; new sellers wait in the queue and no credits go to new traces.</span></p>
        <p><label><input type="checkbox" name="sms_tf_enabled" value="1" <?= $settings['sms_tf_enabled'] === '1' ? 'checked' : '' ?>> Text Tracerfy numbers</label>
          <span class="mute small">Off = only DealMachine numbers get texts (first texts and follow-ups); Tracerfy sellers wait in the queue.</span></p>
        <p class="filters"><label>Tracerfy first texts a day<input type="number" name="sms_tf_daily_max" min="0" max="2000" value="<?= e($settings['sms_tf_daily_max']) ?>" style="width:80px"></label>
          <span class="mute small">Numbers found by Tracerfy go out a few a day, mixed in.</span></p>
        <p class="filters"><label><input type="checkbox" name="sms_brake_on" value="1" <?= $settings['sms_brake_on'] === '1' ? 'checked' : '' ?>> Spam brake on</label>
          <label>at<input type="number" name="sms_brake_pct" min="1" max="100" value="<?= e($settings['sms_brake_pct']) ?>" style="width:60px">%</label>
          <label>of at least<input type="number" name="sms_brake_min" min="5" max="500" value="<?= e($settings['sms_brake_min']) ?>" style="width:70px"> texts in an hour, pause</label>
          <label><input type="number" name="sms_brake_minutes" min="15" max="480" value="<?= e($settings['sms_brake_minutes']) ?>" style="width:70px"> min</label>
          <span class="mute small">A second brake the same day stops texting until tomorrow. Alerts go to Core Alerts.</span></p>
        <p class="mute small">T-Mobile allows the whole Vecanet 10DLC brand 2,000 texts a day (every client and number together).</p>
        <p class="filters"><label>Follow-ups after (days)<input type="text" name="sms_followup_days" value="<?= e($settings['sms_followup_days']) ?>" style="width:90px"></label>
          <span class="mute small">Up to 3. Any reply, STOP, failed delivery, DNC, Podio push or dead lead ends them.</span></p>
      </div>
      <div>
        <p><label><input type="checkbox" name="sms_auto" value="1" <?= $auto ? 'checked' : '' ?>> <b>Planner</b></label>
          <span class="mute small">Every sending day from 7 a.m., on its own: follows up past campaigns, texts leads already traced, skip traces new ones
            only to close the gap, and speeds up when behind. No approval.</span></p>
        <p><label><input type="checkbox" name="sms_goal_pacing" value="1" <?= $settings['sms_goal_pacing'] === '1' ? 'checked' : '' ?>> <b>Goal pacing</b></label>
          <span class="mute small">Sends only the texts that reach the goal plus a margin, spread evenly over the day; stops when they are out.
            First texts and follow-ups go out together all day (fresh lists first among first texts).</span></p>
        <p class="filters"><label>Margin %<input type="number" name="sms_goal_margin" min="0" max="200" value="<?= e($settings['sms_goal_margin']) ?>" style="width:70px"></label>
          <label>New list days, % of goal<input type="number" name="sms_fresh_goal_pct" min="100" max="400" value="<?= e($settings['sms_fresh_goal_pct']) ?>" style="width:70px"></label>
          <label>Longest pause (s)<input type="number" name="sms_pace_max" min="10" max="900" value="<?= e($settings['sms_pace_max']) ?>" style="width:70px"></label>
          <label>First texts share %<input type="number" name="sms_new_share" min="0" max="100" value="<?= e($settings['sms_new_share']) ?>" style="width:70px"></label>
          <label>Follow-ups a day, max<input type="number" name="sms_fu_daily_max" min="0" max="2000" value="<?= e($settings['sms_fu_daily_max']) ?>" style="width:70px"></label>
          <span class="mute small">Behind on the goal: due follow-ups go out before credits are spent on new traces (fresh lists are still traced first).</span></p>
        <p class="filters"><label>Podio leads a day (goal)<input type="number" name="sms_target_leads" min="1" max="200" value="<?= e($settings['sms_target_leads']) ?>"></label>
          <label>Credits a day<input type="number" name="sms_credits_day" min="0" max="20000" value="<?= e($settings['sms_credits_day']) ?>"></label>
          <span class="mute small">Credits 0 = automatic: credits left this month ÷ sending days left.</span></p>
        <p class="filters"><label>Min. score<input type="number" name="sms_min_score" min="0" max="100" value="<?= e($settings['sms_min_score']) ?>"></label>
          <label>Min. motivators<input type="number" name="sms_min_stack" min="0" max="6" value="<?= e($settings['sms_min_stack']) ?>"></label>
          <label>Exploration %<input type="number" name="sms_explore_pct" min="0" max="100" value="<?= e($settings['sms_explore_pct']) ?>"></label></p>
      </div>
    </div>
    <h2>Messages</h2>
    <p class="mute small">{first_name} and {address} (street only) are filled in. Telnyx answers STOP / HELP on its own.</p>
    <?php foreach (['First text (day 0)', 'Follow-up 1', 'Follow-up 2', 'Follow-up 3', 'Final county-date text (day 21, only leads with a tax foreclosure date still ahead)'] as $i => $label): ?>
    <p><label><?= $label ?><br><textarea name="sms_tpl_<?= $i ?>" rows="2" maxlength="480" style="width:100%"><?= e($settings["sms_tpl_$i"]) ?></textarea></label></p>
    <?php endforeach; ?>
    <p><button>Save SMS settings</button></p>
  </form>
  <form method="post" action="/sms/test" class="filters" style="margin-top:8px">
    <?= csrf_field() ?>
    <label>Send the first text to a test number<input type="tel" name="phone" placeholder="313 555 0100"></label>
    <button class="secondary">Send test</button>
  </form>
</div>
