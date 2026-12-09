<?php
/** @var string $filter @var array $threads @var array $stats @var array $settings @var array $volume @var int $pool @var ?array $draft
 *  @var array $alerts @var bool $configured @var bool $inWindow @var ?array $job @var ?array $autoJob */
$on = $settings['sms_enabled'] === '1';
$auto = $settings['sms_auto'] === '1';
$days = array_map('intval', explode(',', $settings['sms_days']));
$stateLabel = ['active' => 'In sequence', 'replied' => 'Replied', 'stopped' => 'Stopped', 'failed' => 'Failed', 'done' => 'Sequence done'];
?>
<h1>SMS <span class="mute small">Home Detroit · Telnyx <?= e(\Leads\Telnyx::from() ?: 'number not set') ?></span></h1>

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
      <?php if ($auto): ?><span class="chip okc">Auto mode</span><?php endif; ?></h2>
    <dl class="kv">
      <dt>Texts sent</dt><dd><b><?= number_format($stats['sent_today']) ?></b> of <?= number_format((int)$settings['sms_daily_cap']) ?> a day
        · <?= number_format($stats['first_today']) ?> first texts · <?= number_format($stats['sent_today'] - $stats['first_today']) ?> follow-ups</dd>
      <dt>Delivered</dt><dd><?= number_format($stats['delivered_today']) ?> today<?= $stats['failed_today'] ? ' · <span class="status-error">' . number_format($stats['failed_today']) . ' failed</span>' : '' ?>
        <?php if ($stats['delivery_rate_2d'] !== null): ?> · <span class="<?= $stats['delivery_rate_2d'] < 85 ? 'status-error' : 'status-ok' ?>"><?= e((string)$stats['delivery_rate_2d']) ?>%</span> over 2 days (<?= number_format($stats['delivery_sample_2d']) ?> texts)<?php endif; ?></dd>
      <dt>Replies</dt><dd><b><?= number_format($stats['replies_today']) ?></b> today · <a href="/sms?f=unread"><?= number_format($stats['unread']) ?> unread</a>
        · <?= number_format($stats['optouts_today']) ?> STOP · <?= number_format($stats['podio_today']) ?> sent to Podio</dd>
      <dt>Queue</dt><dd><?= number_format($stats['due_now']) ?> due now · <?= number_format($stats['queued']) ?> numbers in sequence (<?= number_format($stats['queued_first']) ?> waiting for their first text)</dd>
      <dt>Webhooks</dt><dd><?= number_format($stats['webhooks_24h']) ?> in 24 h<?= $stats['unverified_24h'] ? ' · <span class="status-error">' . number_format($stats['unverified_24h']) . ' with a bad signature (forwarded, not applied)</span>' : '' ?>
        <?= $stats['forward_waiting'] ? ' · <span class="status-error">' . number_format($stats['forward_waiting']) . ' waiting to be forwarded</span>' : '' ?></dd>
      <dt>Sender</dt><dd class="small"><?php $age = \Leads\Sms::workerAge(); if ($age !== null && $age < 120): ?><span class="status-ok">running</span> · last beat <?= (int)$age ?> s ago<?php elseif ($on && $inWindow): ?><span class="status-error">starting</span> (the 10-minute task restarts it)<?php else: ?><span class="mute">idle (sending off or outside the window)</span><?php endif; ?></dd>
      <dt>Last send run</dt><dd class="small"><?= $job ? e(when($job['last_started_at'])) . ' · <span class="status-' . e($job['status']) . '">' . e((string)$job['message']) . '</span>' : '<span class="mute">not run yet</span>' ?></dd>
    </dl>
  </div>

  <div class="card">
    <h2 style="margin-top:0">Auto mode</h2>
    <dl class="kv">
      <dt>New contacts a day</dt><dd><b><?= number_format($volume['volume']) ?></b> to reach <?= (int)$settings['sms_target_leads'] ?> leads a day
        <span class="mute small">(1 lead per <?= number_format(1 / max(0.0001, $volume['rate']), 1) ?> new contacts: <?= (int)$volume['leads_21d'] ?> Podio leads from <?= number_format($volume['new_21d']) ?> first texts in 21 days, plus the Nov 25 prior<?= $volume['ramp_cap'] !== null ? '; ramp-up limit ' . (int)$volume['ramp_cap'] : '' ?>)</span></dd>
      <dt>Eligible pool</dt><dd><?= number_format($pool) ?> leads <span class="mute small">(Home Detroit, New, individual owner, score <?= (int)$settings['sms_min_score'] ?>+<?= (int)$settings['sms_min_stack'] > 0 ? ', ' . (int)$settings['sms_min_stack'] . '+ motivators' : '' ?>, never texted, not traced without a mobile)</span></dd>
      <dt>Last auto run</dt><dd class="small"><?= $autoJob ? e(when($autoJob['last_started_at'])) . ' · ' . e((string)$autoJob['message']) : '<span class="mute">' . ($auto ? 'not run yet' : 'auto mode is off') . '</span>' ?></dd>
    </dl>
    <?php if ($draft): $dc = \Leads\Campaigns::draftCounts((int)$draft['id'], \Leads\Auth::user(), 'https://leads.4-return.com'); ?>
    <div class="flash ok" style="margin:10px 0">
      <b>Today's batch: <?= e($draft['name']) ?></b> · <?= number_format($dc['leads']) ?> leads · <?= number_format($dc['ready_numbers']) ?> numbers ready<?= $dc['untraced'] ? ' · ' . number_format($dc['untraced']) . ' still to skip trace' : '' ?>
      · <a href="/campaign?id=<?= (int)$draft['id'] ?>">review</a>
      <?php if ($dc['untraced'] === 0 && $dc['ready_numbers'] > 0): ?>
      <form method="post" action="/sms/approve" style="display:inline;margin-left:8px" onsubmit="return confirm('Text these <?= (int)$dc['ready_numbers'] ?> numbers today?')">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$draft['id'] ?>"><button>Approve and send</button></form>
      <?php endif; ?>
    </div>
    <?php endif; ?>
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
    keeping the spacing). They go out in the sending window, follow-ups first, within the daily cap.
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
  <p class="filters">
    <?php foreach (['replies' => 'Replies', 'unread' => 'Unread', 'active' => 'In sequence', 'stopped' => 'Stopped / failed', 'all' => 'All'] as $k => $label): ?>
      <a class="chip <?= $filter === $k ? 'okc' : '' ?>" href="/sms?f=<?= $k ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </p>
  <table>
    <tr><th>Number</th><th>Property</th><th>Last message</th><th>State</th><th class="hide-sm">When</th></tr>
    <?php foreach ($threads as $t): ?>
    <tr<?= (int)$t['unread'] ? ' style="font-weight:600"' : '' ?>>
      <td class="nowrap"><a href="/sms/thread?phone=<?= e($t['phone']) ?>"><?= e(phone_fmt($t['phone'])) ?></a><?= $t['first_name'] ? '<div class="mute small">' . e($t['first_name']) . '</div>' : '' ?></td>
      <td class="small"><?php if ($t['parcel_id']): ?><a href="/lead?id=<?= urlencode((string)$t['parcel_id']) ?>"><?= e(explode(',', (string)($t['address'] ?: $t['prop_address'] ?: $t['parcel_id']))[0]) ?></a><?php else: ?><span class="mute">—</span><?php endif; ?></td>
      <td class="small"><?= $t['last_dir'] === 'inbound' ? '<b>Seller:</b> ' : '<span class="mute">Us:</span> ' ?><?= e(mb_strimwidth((string)$t['last_body'], 0, 110, '…')) ?></td>
      <td class="nowrap"><span class="chip"><?= e($stateLabel[$t['state']] ?? $t['state']) ?><?= $t['state'] === 'active' ? ' · ' . (int)$t['step'] . '/4' : '' ?></span>
        <?= $t['in_podio'] ? '<span class="chip okc">In Podio</span>' : '' ?></td>
      <td class="hide-sm small nowrap mute"><?= e(when($t['last_in_at'] ?? $t['last_out_at'] ?? $t['created_at'], 'M j g:i a')) ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$threads): ?><tr><td colspan="5" class="mute">Nothing here yet.</td></tr><?php endif; ?>
  </table>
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
        <p class="filters"><label>Max texts a day<input type="number" name="sms_daily_cap" min="0" max="2000" value="<?= e($settings['sms_daily_cap']) ?>"></label>
          <label>Max per run<input type="number" name="sms_max_per_run" min="1" max="300" value="<?= e($settings['sms_max_per_run']) ?>"></label></p>
        <p class="filters"><label>Pause between texts (seconds): from<input type="number" name="sms_gap_min" min="0" max="120" value="<?= e($settings['sms_gap_min']) ?>" style="width:70px"></label>
          <label>to<input type="number" name="sms_gap_max" min="0" max="300" value="<?= e($settings['sms_gap_max']) ?>" style="width:70px"></label>
          <span class="mute small">Random pause, like the SMS app (5–35 s ≈ 3 texts a minute). Sent by Leads' always-on sender; 0–0 = no pause.</span></p>
        <p><label><input type="checkbox" name="sms_pace" value="1" <?= $settings['sms_pace'] === '1' ? 'checked' : '' ?>> Spread the day's texts evenly over the window</label></p>
        <p class="mute small">T-Mobile allows the whole Vecanet 10DLC brand 2,000 texts a day (every client and number together).</p>
        <p class="filters"><label>Follow-ups after (days)<input type="text" name="sms_followup_days" value="<?= e($settings['sms_followup_days']) ?>" style="width:90px"></label>
          <span class="mute small">Up to 3. Any reply, STOP, failed delivery, DNC, Podio push or dead lead ends them.</span></p>
      </div>
      <div>
        <p><label><input type="checkbox" name="sms_auto" value="1" <?= $auto ? 'checked' : '' ?>> <b>Auto mode</b></label>
          <span class="mute small">Every sending day: pick new contacts from the pool, skip trace them, text them.</span></p>
        <p><label><input type="checkbox" name="sms_auto_approval" value="1" <?= $settings['sms_auto_approval'] === '1' ? 'checked' : '' ?>> Each day's batch waits for “Approve and send”</label></p>
        <p class="filters"><label>Leads a day (target)<input type="number" name="sms_target_leads" min="1" max="200" value="<?= e($settings['sms_target_leads']) ?>"></label>
          <label>Build the batch at (hour)<input type="number" name="sms_plan_hour" min="0" max="12" value="<?= e($settings['sms_plan_hour']) ?>"></label></p>
        <p class="filters"><label>New contacts a day: min<input type="number" name="sms_new_min" min="0" max="2000" value="<?= e($settings['sms_new_min']) ?>"></label>
          <label>max<input type="number" name="sms_new_max" min="0" max="2000" value="<?= e($settings['sms_new_max']) ?>"></label>
          <label>Ramp-up (week 1, week 2…)<input type="text" name="sms_ramp" value="<?= e($settings['sms_ramp']) ?>" style="width:90px"></label></p>
        <p class="filters"><label>Min. score<input type="number" name="sms_min_score" min="0" max="100" value="<?= e($settings['sms_min_score']) ?>"></label>
          <label>Min. motivators<input type="number" name="sms_min_stack" min="0" max="6" value="<?= e($settings['sms_min_stack']) ?>"></label>
          <label>Exploration %<input type="number" name="sms_explore_pct" min="0" max="100" value="<?= e($settings['sms_explore_pct']) ?>"></label></p>
      </div>
    </div>
    <h2>Messages</h2>
    <p class="mute small">{first_name} and {address} (street only) are filled in. Telnyx answers STOP / HELP on its own.</p>
    <?php foreach (['First text (day 0)', 'Follow-up 1', 'Follow-up 2', 'Follow-up 3'] as $i => $label): ?>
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
