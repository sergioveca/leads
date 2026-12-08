<?php /** @var array $campaign @var array $leads */ $cid = (int)$campaign['id']; ?>
<h1><?= e($campaign['name']) ?> <span class="mute small">SMS campaign</span></h1>
<p class="mute" style="margin-top:-8px"><?= e(when($campaign['created_at'])) ?><?= $campaign['created_by_email'] ? ' · ' . e($campaign['created_by_email']) : '' ?>
  · <?= e($campaign['source']) ?> · <a href="/campaigns">All campaigns</a></p>

<div class="card">
  <dl class="kv">
    <dt>Properties</dt><dd><?= number_format((int)$campaign['properties']) ?></dd>
    <dt>Numbers texted</dt><dd><?= number_format((int)$campaign['numbers']) ?></dd>
    <?php if (($campaign['sms_mode'] ?? 'csv') === 'leads'): $pg = \Leads\Campaigns::smsProgress($cid); ?>
    <dt>Texted from Leads</dt><dd><?= number_format($pg['texted'] ?? 0) ?> first texts · follow-ups <?= (int)($pg['fu1'] ?? 0) ?> / <?= (int)($pg['fu2'] ?? 0) ?> / <?= (int)($pg['fu3'] ?? 0) ?>
      · <?= number_format($pg['active'] ?? 0) ?> in sequence</dd>
    <dt>Outcomes</dt><dd><a href="/sms?f=replies"><?= number_format($pg['replied'] ?? 0) ?> replied</a> · <?= number_format($pg['podio'] ?? 0) ?> in Podio
      · <?= number_format($pg['stopped'] ?? 0) ?> stopped (opt-out, DNC…) · <?= number_format($pg['failed'] ?? 0) ?> failed</dd>
    <?php endif; ?>
  </dl>
  <p class="actions">
    <a class="btn" id="dl" href="/campaign.csv?id=<?= $cid ?>">Download CSV</a>
    <a class="btn secondary" href="/leads?texted=<?= $cid ?>&amp;min=0&amp;status=any&amp;view=all">Open these leads on the Leads page</a>
    <a class="btn secondary" href="/campaigns/new?texted=<?= $cid ?>&amp;min=0&amp;status=any&amp;view=all" title="Text these numbers again: a new campaign with the box &quot;Include numbers already texted&quot; ticked">Follow-up SMS</a>
  </p>
  <form method="post" action="/campaign/rename" class="filters">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>">
    <label>Rename<input type="text" name="name" value="<?= e($campaign['name']) ?>" maxlength="120" style="min-width:280px"></label>
    <button class="secondary">Save name</button>
  </form>
</div>

<div class="card">
  <table>
    <tr><th>Score</th><th>Property</th><th class="hide-sm">Owner</th><th>Numbers texted</th><th>Status</th></tr>
    <?php foreach ($leads as $l): ?>
    <tr>
      <td><span class="score <?= score_class((int)$l['score']) ?>"><?= (int)$l['score'] ?></span></td>
      <td><a href="/lead?id=<?= urlencode($l['parcel_id']) ?>"><?= e($l['address'] ?: $l['parcel_id']) ?></a><div class="mute small"><?= e($l['municipality']) ?> <?= e($l['zip'] ?? '') ?></div></td>
      <td class="hide-sm"><?= e($l['owner1'] ?? '—') ?></td>
      <td class="small"><?= e(implode(', ', array_map('phone_fmt', explode(',', (string)$l['phones'])))) ?></td>
      <td><?php if ($l['podio_url']): ?><a class="chip okc" href="<?= e($l['podio_url']) ?>" target="_blank" rel="noopener">In Podio</a><?php endif; ?>
        <span class="chip st-<?= e($l['status']) ?>"><?= e(\Leads\Pipeline::label($l['status'])) ?></span></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$leads): ?><tr><td colspan="5" class="mute">No properties in this campaign.</td></tr><?php endif; ?>
  </table>
</div>
<?php if (!empty($_GET['download'])): ?>
<script>setTimeout(() => { location.href = document.getElementById('dl').href; }, 300);</script>
<?php endif; ?>
