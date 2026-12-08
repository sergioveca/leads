<?php /** @var array $campaign @var array $leads @var array $counts */ $cid = (int)$campaign['id']; ?>
<h1><?= e($campaign['name']) ?> <span class="chip">Draft</span></h1>
<p class="mute" style="margin-top:-8px">Started <?= e(when($campaign['created_at'])) ?><?= $campaign['created_by_email'] ? ' · ' . e($campaign['created_by_email']) : '' ?>
  · <a href="/campaigns">All campaigns</a> · Add more leads from <a href="/lists">Lists</a> or the <a href="/leads">Leads</a> page (“Add to campaign”).</p>

<div class="card">
  <dl class="kv">
    <dt>Leads in this draft</dt><dd><b><?= number_format($counts['leads']) ?></b></dd>
    <dt>Ready to text</dt><dd><b><?= number_format($counts['ready_leads']) ?></b> lead<?= $counts['ready_leads'] === 1 ? '' : 's' ?> · <?= number_format($counts['ready_numbers']) ?> mobile number<?= $counts['ready_numbers'] === 1 ? '' : 's' ?></dd>
    <dt>Need skip trace</dt><dd><?= number_format($counts['untraced']) ?></dd>
    <dt>No mobile found</dt><dd><?= number_format($counts['no_mobile']) ?> <span class="mute small">traced, but no textable mobile (landlines only, DNC, or texted before)</span>
      <?php if ($counts['no_mobile'] > 0): ?>
      <form method="post" action="/campaign/remove-untextable" style="display:inline" onsubmit="return confirm('Remove the <?= (int)$counts['no_mobile'] ?> leads with no textable mobile from this draft? They go back to the pool (still good for calls or mail).')">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>"><button class="secondary small">Remove non-textable (<?= number_format($counts['no_mobile']) ?>)</button></form>
      <?php endif; ?></dd>
  </dl>

  <h2>1. Skip trace</h2>
  <?php if ($counts['untraced'] > 0): ?>
  <p><button id="tracebtn" data-id="<?= $cid ?>">Skip trace <?= number_format($counts['untraced']) ?> lead<?= $counts['untraced'] === 1 ? '' : 's' ?> (up to ~<?= number_format($counts['untraced'] * 2) ?> credits)</button>
    <span class="mute small">About 2 credits per match; misses are free.</span></p>
  <div id="tracelog" class="runlog" hidden></div>
  <?php else: ?>
  <p class="mute">Every lead here has been skip traced.</p>
  <?php endif; ?>

  <?php if ((int)($campaign['workspace_id'] ?? 1) === \Leads\Workspace::DETROIT): $smsOn = \Leads\Sms::setting('sms_enabled') === '1'; ?>
  <h2>2. Text it from Leads</h2>
  <form method="post" action="/campaign/sms-send" class="filters" onsubmit="return confirm('Text these <?= (int)$counts['ready_numbers'] ?> numbers from Leads (Telnyx, Home Detroit number)? First texts go out paced over the sending window, then up to 3 follow-ups each.')">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>">
    <button <?= $counts['ready_numbers'] === 0 ? 'disabled title="No textable mobile yet: skip trace first"' : '' ?>>Text with Leads (<?= number_format($counts['ready_numbers']) ?> numbers)</button>
    <span class="mute small">Day 0 text + follow-ups on the schedule of the <a href="/sms">SMS page</a><?= $smsOn ? '' : ' · <b>sending is OFF there: the texts wait until you turn it on</b>' ?>.</span>
  </form>
  <h2>or export the SMS CSV</h2>
  <?php else: ?>
  <h2>2. Export the SMS CSV</h2>
  <?php endif; ?>
  <form method="post" action="/campaign/send" class="filters" onsubmit="return confirm('Mark this campaign as sent and download its CSV? Its numbers will be left out of future campaigns.')">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>">
    <button <?= $counts['ready_numbers'] === 0 ? 'disabled title="No textable mobile yet: skip trace first"' : '' ?>>Export SMS CSV (<?= number_format($counts['ready_numbers']) ?> numbers)</button>
    <span class="mute small">Only textable mobiles: wireless, not DNC, not opted out, never texted, not in Podio. Text 9 a.m.–9 p.m. Eastern only.</span>
  </form>

  <form method="post" action="/campaign/rename" class="filters" style="margin-top:12px">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>">
    <label>Rename<input type="text" name="name" value="<?= e($campaign['name']) ?>" maxlength="120" style="min-width:280px"></label>
    <button class="secondary">Save name</button>
  </form>
  <form method="post" action="/campaign/delete" onsubmit="return confirm('Delete this draft? Its leads go back to the pool.')" style="margin-top:8px">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>"><button class="link small">Delete draft</button>
  </form>
</div>

<div class="card">
  <table>
    <tr><th>Score</th><th>Property</th><th class="hide-sm">Owner</th><th>Skip trace</th><th></th></tr>
    <?php foreach ($leads as $l): ?>
    <tr>
      <td><span class="score <?= score_class((int)$l['score']) ?>"><?= (int)$l['score'] ?></span></td>
      <td><a href="/lead?id=<?= urlencode($l['parcel_id']) ?>"><?= e($l['address'] ?: $l['parcel_id']) ?></a><div class="mute small"><?= e($l['municipality']) ?> <?= e($l['zip'] ?? '') ?></div></td>
      <td class="hide-sm"><?= e($l['owner1'] ?? '—') ?></td>
      <td><?php if ((int)$l['mobiles'] > 0): ?><span class="chip okc">Ready · <?= (int)$l['mobiles'] ?> mobile<?= (int)$l['mobiles'] === 1 ? '' : 's' ?></span>
        <?php elseif ($l['traced_at'] && strtotime($l['traced_at'] . ' UTC') > time() - 90 * 86400): ?><span class="chip"><?= $l['dm_matched'] ? 'No mobile' : 'No match' ?></span>
        <?php else: ?><span class="mute small">Not traced</span><?php endif; ?></td>
      <td><form method="post" action="/campaign/remove" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>"><input type="hidden" name="pid" value="<?= e($l['parcel_id']) ?>"><button class="link small">Remove</button></form></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$leads): ?><tr><td colspan="5" class="mute">No leads yet. Use “Add to campaign” on the Lists or Leads page.</td></tr><?php endif; ?>
  </table>
</div>

<?php if ($counts['untraced'] > 0): ?>
<script>
(() => {
  const btn = document.getElementById('tracebtn'), log = document.getElementById('tracelog');
  const token = document.querySelector('input[name=_csrf]').value, fmt = n => Number(n).toLocaleString();
  const body = extra => new URLSearchParams({_csrf: token, id: btn.dataset.id, ...extra});
  const say = (t, cls) => { const d = document.createElement('div'); if (cls) d.className = cls; d.textContent = t; log.appendChild(d); log.scrollTop = log.scrollHeight; };
  btn.addEventListener('click', async () => {
    let est;
    try { est = await (await fetch('/campaign/trace.json', {method: 'POST', body: body({dry: 1})})).json(); } catch { alert('Could not reach the server.'); return; }
    if (!est.remaining) { alert('Nothing to trace.'); location.reload(); return; }
    if (!confirm(`Skip trace ${fmt(est.remaining)} leads?\n\nAbout 2 credits per match (misses are free): up to ~${fmt(est.max_credits)} credits.\nCredits left this month: ${fmt(est.credits_left)}.`)) return;
    btn.disabled = true; log.hidden = false; log.textContent = '';
    for (let round = 1; round <= 100; round++) {
      say('Tracing…', 'mute');
      let r;
      try { r = await (await fetch('/campaign/trace.json', {method: 'POST', body: body({})})).json(); } catch { say('No answer from the server; stopped. Click again to continue.', 'err'); break; }
      if (r.error) { say('Stopped: ' + r.error, 'err'); break; }
      say('  ' + r.message.charAt(0).toUpperCase() + r.message.slice(1));
      if (!r.submitted || !r.remaining) { say('Done. Updating the counts…', 'ok'); setTimeout(() => location.reload(), 1500); break; }
    }
    btn.disabled = false;
  });
})();
</script>
<?php endif; ?>
