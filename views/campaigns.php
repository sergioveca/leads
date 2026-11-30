<?php /** @var array $campaigns @var array $runs @var int $ready */ ?>
<h1>Campaigns</h1>
<p class="mute" style="margin-top:-8px">Build a campaign with <b>Add to campaign</b> on the Lists or Leads page (several lists can go into one
  draft), skip trace it and export the SMS CSV from its page. Sent campaigns show who was texted, for which properties, and when;
  new campaigns leave out leads and numbers already in one.</p>

<div class="card">
  <p style="margin-top:0"><b><?= number_format($ready) ?></b> lead<?= $ready === 1 ? '' : 's' ?> traced and not texted yet ·
    <a href="/leads?traced=ready&amp;min=0">open them</a> <?php if ($ready === 0): ?><span class="mute small">(skip trace more leads to build the next campaign)</span><?php endif; ?></p>
  <table>
    <tr><th>Campaign</th><th class="hide-sm">Created</th><th class="right">Properties</th><th class="right">Numbers</th><th class="right">In Podio</th><th></th></tr>
    <?php foreach ($campaigns as $c): ?>
    <tr>
<?php $draft = ($c['status'] ?? 'sent') === 'draft'; ?>
      <td><a href="/campaign?id=<?= (int)$c['id'] ?>"><b><?= e($c['name']) ?></b></a><?= $draft ? ' <span class="chip">Draft</span>' : '' ?><div class="mute small"><?= e($c['source']) ?></div></td>
      <td class="small nowrap hide-sm"><?= e(when($c['sent_at'] ?? $c['created_at'])) ?><div class="mute"><?= $draft ? 'not sent yet · ' : '' ?><?= e($c['created_by_email'] ?? '') ?></div></td>
      <td class="right"><?= number_format((int)$c['properties']) ?></td>
      <td class="right"><?= $draft ? '<span class="mute">—</span>' : number_format((int)$c['numbers']) ?></td>
      <td class="right"><?= (int)$c['in_podio'] > 0 ? '<span class="chip okc">' . (int)$c['in_podio'] . '</span>' : '<span class="mute">0</span>' ?></td>
      <td class="nowrap"><a class="btn <?= $draft ? '' : 'secondary' ?>" href="/campaign?id=<?= (int)$c['id'] ?>">Open</a><?php if (!$draft): ?> <a class="btn secondary" href="/campaign.csv?id=<?= (int)$c['id'] ?>">CSV</a><?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$campaigns): ?><tr><td colspan="6" class="mute">No campaigns yet. On the Lists page, click "Add to campaign" on a list.</td></tr><?php endif; ?>
  </table>
</div>

<div class="card">
  <h2 style="margin-top:0">Skip trace runs</h2>
  <table>
    <tr><th>When</th><th>How</th><th class="hide-sm">Client</th><th class="right">Sent</th><th class="right">Matched</th><th class="right">Credits</th><th class="hide-sm">Note</th></tr>
    <?php foreach ($runs as $r): ?>
    <tr>
      <td class="small nowrap"><?= e(when($r['created_at'])) ?></td>
      <td class="small"><?= e(['manual' => 'Selected on Leads', 'auto' => 'Automatic', 'address_backfill' => 'Address backfill (free)'][$r['trigger_type']] ?? $r['trigger_type']) ?></td>
      <td class="small hide-sm"><?= e($r['client'] ?? '4Return') ?></td>
      <td class="right"><?= number_format((int)$r['submitted']) ?></td>
      <td class="right"><?= number_format((int)$r['matched']) ?></td>
      <td class="right"><?= number_format((int)$r['credits_used']) ?></td>
      <td class="small mute hide-sm"><?= e(mb_strimwidth((string)$r['message'], 0, 80, '…')) ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$runs): ?><tr><td colspan="7" class="mute">No skip trace runs yet.</td></tr><?php endif; ?>
  </table>
</div>
