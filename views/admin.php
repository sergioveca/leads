<h1>Admin</h1>
<div class="grid2">
  <div class="card">
    <h2 style="margin-top:0">Skip trace settings</h2>
    <form method="post" action="/admin/settings">
      <?= csrf_field() ?>
      <dl class="kv">
        <dt>Auto skip trace</dt><dd><label><input type="checkbox" name="auto_trace" value="1" <?= $settings['auto_trace'] === '1' ? 'checked' : '' ?>> Trace new leads automatically</label><div class="mute small">Off = only leads you select on the Leads page are traced.</div></dd>
        <dt>Minimum score</dt><dd><input type="number" name="trace_min_score" value="<?= e($settings['trace_min_score']) ?>" min="0" max="100"></dd>
        <dt>Monthly credit cap</dt><dd><input type="number" name="monthly_credit_cap" value="<?= e($settings['monthly_credit_cap']) ?>" min="0"> <span class="mute small">4Return key; ~2 credits per matched lead; counted per DealMachine billing cycle</span>
          <?php if (($dmRem = \Leads\Db::setting('dm_credits_remaining')) !== null): ?>
          <br><span class="small">DealMachine <?= e((string)\Leads\Db::setting('dm_plan')) ?>: <b><?= number_format((int)$dmRem) ?></b> of <?= number_format((int)\Leads\Db::setting('dm_credits_included')) ?> credits left this cycle
            (<?= e(substr((string)\Leads\Db::setting('dm_cycle_start'), 0, 10)) ?> → <?= e(substr((string)\Leads\Db::setting('dm_cycle_end'), 0, 10)) ?>), checked <?= e(when((string)\Leads\Db::setting('dm_usage_synced_at'), 'M j g:i a')) ?>.</span>
          <?php endif; ?></dd>
        <dt>Slack bot token</dt><dd><input type="password" name="slack_bot_token" value="" autocomplete="off" placeholder="<?= \Leads\Slack::token() !== '' ? 'Saved (leave empty to keep)' : 'xoxb-…' ?>" style="width:320px">
          <label class="small"><input type="checkbox" name="slack_bot_token_clear" value="1"> remove</label>
          <div class="mute small">Bot token of the "Ron AI" Slack app (Bot User OAuth Token, xoxb-…). With it, seller reply cards are posted as Ron AI and "In Podio" goes into the card's thread; system alerts stay on 4Return Core Alerts (webhook). Stored encrypted.</div></dd>
        <dt>Slack channel</dt><dd><input type="text" name="slack_channel" value="<?= e((string)\Leads\Db::setting('slack_channel', '')) ?>" placeholder="#hd-acq-replies or channel id" style="width:220px">
          <span class="small"><?= \Leads\Slack::canThread() ? '<span class="chip okc">Threads on</span>' : '<span class="chip">Webhook only (no threads)</span>' ?></span></dd>
      </dl>
      <p><button>Save settings</button></p>
    </form>
  </div>
  <div class="card">
    <h2 style="margin-top:0">Scheduled jobs</h2>
    <table>
      <tr><th>Job</th><th>Status</th><th>Last success</th></tr>
      <?php foreach ($jobs as $j): ?>
      <tr><td><?= e($j['job']) ?><div class="mute small"><?= e($j['message']) ?></div></td><td class="status-<?= e($j['status']) ?>"><?= e($j['status']) ?></td><td class="small nowrap"><?= e(when($j['last_success_at'])) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php $pending = \Leads\Jobs::pending(); ?>
    <p class="small <?= $pending ? '' : 'mute' ?>" id="pending-now"><?= $pending ? '<b>Waiting:</b> ' . e(implode(' · ', array_map(static fn($k, $v) => "$k ($v)", array_keys($pending), $pending))) : 'All caught up.' ?></p>
    <p><button type="button" id="runall" data-csrf="<?= e(\Leads\Auth::csrf()) ?>">Run all jobs until done</button>
      <button type="button" id="runstop" class="secondary" hidden>Stop</button></p>
    <div id="runlog" class="runlog" hidden></div>
    <script>
    (() => {
      const btn = document.getElementById('runall'), stop = document.getElementById('runstop'), out = document.getElementById('runlog');
      let stopped = false;
      const line = (t, cls) => { const d = document.createElement('div'); if (cls) d.className = cls; d.textContent = t; out.appendChild(d); out.scrollTop = out.scrollHeight; };
      stop.onclick = () => { stopped = true; line('Stopping after this round…'); };
      btn.onclick = async () => {
        btn.disabled = true; stop.hidden = false; out.hidden = false; out.textContent = ''; stopped = false;
        let errors = 0;
        for (let round = 1; round <= 60 && !stopped; round++) {
          line(`Round ${round}: running (up to ~50 s)…`, 'mute');
          let r;
          try {
            const res = await fetch('/admin/run.json', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: '_csrf=' + encodeURIComponent(btn.dataset.csrf)});
            r = await res.json();
          } catch (e) {
            if (++errors >= 3) { line('Stopped: the server did not answer 3 times. Try again in a few minutes.', 'err'); break; }
            line('No answer from the server (it may still be working); retrying in 20 s…', 'err');
            await new Promise(ok => setTimeout(ok, 20000));
            continue;
          }
          (r.log || []).forEach(l => line('  ' + l, /ERROR/.test(l) ? 'err' : ''));
          if (r.done) { line(`All caught up at ${r.time}. Reloading…`, 'ok'); setTimeout(() => location.reload(), 1500); return; }
          line('  Still waiting: ' + Object.entries(r.pending).map(([k, v]) => `${k} (${v})`).join(' · '), 'mute');
          errors = (r.log || []).some(l => /ERROR/.test(l)) ? errors + 1 : 0;
          if (errors >= 3) { line('Stopped: the same job failed 3 rounds in a row. See the job list for the error.', 'err'); break; }
          if ((r.log || []).some(l => /in progress; skipped/.test(l))) { line('  The scheduled task is running right now; waiting 30 s…', 'mute'); await new Promise(ok => setTimeout(ok, 30000)); }
        }
        btn.disabled = false; stop.hidden = true;
        line('Finished. Reload the page to see the job list.', 'mute');
      };
    })();
    </script>
  </div>
</div>

<div class="card">
  <h2 style="margin-top:0">Users</h2>
  <table>
    <tr><th>Email</th><th>Role</th><th>Client</th><th>Last login</th></tr>
    <?php foreach ($users as $x): ?><tr><td><?= e($x['email']) ?></td><td><?= e($x['role']) ?></td><td><?= e($x['client_name'] ?? '—') ?></td><td class="small"><?= e(when($x['last_login_at'])) ?></td></tr><?php endforeach; ?>
  </table>
  <h2>Add user / reset password</h2>
  <form method="post" action="/admin/user" class="filters">
    <?= csrf_field() ?>
    <label>Email<input type="email" name="email" required></label>
    <label>Name<input type="text" name="name"></label>
    <label>Password<input type="password" name="password" required autocomplete="new-password"></label>
    <label>Role<select name="role"><option value="client">Client</option><option value="admin">Admin</option></select></label>
    <label>Client<select name="client_id"><?php foreach ($clients as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></label>
    <button>Save user</button>
  </form>
</div>

<div class="card" id="claude">
  <h2 style="margin-top:0">Claude access</h2>
  <p class="small">Lets Claude work in Leads without signing in: read leads, lists, SMS pace, jobs and Tracerfy, change lead status and notes, and (only with a key that can spend) approve Tracerfy traces up to the daily cap.
    Texting sellers, deleting, Podio and these admin settings are not offered. Every change goes to the activity log. <a href="https://github.com/sergioveca/leads/blob/main/docs/claude.md">How to connect</a></p>
  <?php if (!empty($newApiKey)): ?>
  <div class="flash ok"><b>New access key (shown once, copy it now):</b><br><code style="user-select:all;word-break:break-all"><?= e($newApiKey) ?></code>
    <div class="small">MCP server: <code><?= e($baseUrl) ?>/mcp</code> · JSON API: <code><?= e($baseUrl) ?>/api/v1/&lt;tool&gt;</code> · header <code>Authorization: Bearer &lt;key&gt;</code></div></div>
  <?php endif; ?>
  <table>
    <tr><th>Name</th><th>Key</th><th>Can spend</th><th>Made</th><th>Last used</th><th></th></tr>
    <?php foreach ($apiKeys ?? [] as $k): ?>
    <tr<?= $k['revoked_at'] ? ' class="mute"' : '' ?>><td><?= e($k['name']) ?></td><td><code><?= e($k['prefix']) ?>…</code></td><td><?= $k['can_spend'] ? '<span class="chip">Yes, up to the cap</span>' : 'No' ?></td>
      <td class="small"><?= e(when($k['created_at'], 'M j, Y')) ?> <span class="mute"><?= e($k['email'] ?? '') ?></span></td><td class="small"><?= e($k['last_used_at'] ? when($k['last_used_at'], 'M j g:i a') : '—') ?></td>
      <td><?php if ($k['revoked_at']): ?><span class="small">Revoked <?= e(when($k['revoked_at'], 'M j')) ?></span><?php else: ?>
        <form method="post" action="/admin/api-key/revoke"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="link small">Revoke</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
  </table>
  <form method="post" action="/admin/api-key" class="filters" style="margin-top:10px"><?= csrf_field() ?>
    <label>Name<input type="text" name="name" placeholder="Claude project" required></label>
    <label style="flex-direction:row;gap:4px;align-items:center"><input type="checkbox" name="can_spend" value="1"> Can approve Tracerfy traces</label>
    <button class="secondary">Make access key</button></form>
  <form method="post" action="/admin/api-cap" class="filters" style="margin-top:6px"><?= csrf_field() ?>
    <label>Claude daily spending cap ($)<input type="number" name="cap" step="0.01" min="0" value="<?= e((string)\Leads\Db::setting('api_spend_daily_cap', '25')) ?>" style="width:100px"></label>
    <span class="small mute">Today: $<?= number_format(\Leads\Api::spentToday(), 2) ?> approved by Claude (at most-cost of its Tracerfy jobs)</span>
    <button class="secondary">Save cap</button></form>
</div>

<div class="card">
  <h2 style="margin-top:0">Clients &amp; DealMachine keys</h2>
  <p class="small">Home Detroit Podio: <?= \Leads\Podio::configured() ? 'connected' : 'not connected (PODIO_* in .env)' ?> · <a href="/podio/check">check fields</a></p>
  <p class="mute small">A client with its own DealMachine API key is traced on its own credits. Without one, 4Return's key (from <code>.env</code>) is used. Keys are stored encrypted and never shown again.</p>
  <table>
    <tr><th>Client</th><th>Own key</th><th>Monthly cap</th><th>Update</th></tr>
    <?php foreach ($clients as $c): ?>
    <tr><td><?= e($c['name']) ?></td><td><?= $c['has_key'] ? '<span class="chip okc">Set</span>' : '<span class="chip">Uses 4Return</span>' ?></td><td><?= $c['monthly_credit_cap'] !== null ? number_format((int)$c['monthly_credit_cap']) : 'Default' ?></td>
      <td><form method="post" action="/admin/client" class="filters"><?= csrf_field() ?><input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>">
        <input type="password" name="dm_key" placeholder="New DealMachine key" autocomplete="off">
        <input type="number" name="cap" placeholder="Cap" value="<?= e($c['monthly_credit_cap'] ?? '') ?>" style="width:100px">
        <label style="flex-direction:row;gap:4px"><input type="checkbox" name="clear_key" value="1"> Remove key</label>
        <button class="secondary">Save</button></form></td></tr>
    <?php endforeach; ?>
  </table>
  <form method="post" action="/admin/client" class="filters" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="client_id" value="0"><label>New client name<input type="text" name="name" required></label><button class="secondary">Add client</button></form>
</div>

<div class="grid2">
  <div class="card">
    <h2 style="margin-top:0">Do-not-contact list</h2>
    <form method="post" action="/optout" class="filters"><?= csrf_field() ?><input type="hidden" name="back" value="/admin"><label>Phone or email<input type="text" name="value" required></label><label>Note<input type="text" name="note"></label><button class="secondary">Add</button></form>
    <table style="margin-top:8px"><?php foreach ($optouts as $o): ?><tr><td><?= e($o['kind'] === 'phone' ? phone_fmt($o['value']) : $o['value']) ?></td><td class="small mute"><?= e($o['note'] ?? '') ?></td><td class="small"><?= e(when($o['created_at'], 'M j, Y')) ?></td>
      <td><form method="post" action="/admin/optout-remove"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="link small">Remove</button></form></td></tr><?php endforeach; ?></table>
  </div>
  <div class="card">
    <h2 style="margin-top:0">Activity log</h2>
    <table><?php foreach ($audit as $a): ?><tr><td class="small nowrap"><?= e(when($a['created_at'])) ?></td><td class="small"><?= e($a['email'] ?? 'system') ?></td><td class="small"><?= e($a['action']) ?> <span class="mute"><?= e(mb_strimwidth((string)$a['details'], 0, 80, '…')) ?></span></td></tr><?php endforeach; ?></table>
  </div>
</div>
