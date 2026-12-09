<?php
/** @var bool $configured @var int $candidates @var array $jobs @var ?int $balance @var float $price */
$usd = static fn(float $v): string => '$' . number_format($v, 2);
$labels = ['approved' => 'Approved, sending', 'submitted' => 'At Tracerfy', 'scrub' => 'DNC scrub next', 'scrubbing' => 'DNC scrub running', 'done' => 'Done', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];
?>
<h1>Tracerfy <span class="mute small">second skip tracer, for DealMachine's misses</span></h1>
<p class="mute" style="margin-top:-8px">Leads DealMachine traced without a textable mobile can be traced again here. Nothing is sent to Tracerfy
  until you approve it. You pay per owner found (misses are free). New numbers are DNC-checked before they can be texted: DealMachine first (free), then Tracerfy's DNC scrub (federal + state DNC, TCPA litigators, $0.02 a mobile) for the mobiles DealMachine doesn't know;
  leads with a new mobile then go to the SMS planner as already-traced leads. <a href="/sms">SMS</a> · <a href="/reports">Reports</a></p>

<?php if (!$configured): ?>
<div class="card"><p class="status-error" style="margin:0">TRACERFY_API_KEY is not set in the server .env. Create the Tracerfy account and API key,
  add it to the .env (never in chat or Git), then come back here.</p></div>
<?php endif; ?>

<div class="card">
  <h2 style="margin-top:0">Approve a trace</h2>
  <dl class="kv">
    <dt>DealMachine misses</dt><dd><b><?= number_format($candidates) ?></b> leads the SMS would text (pool, New, individual owner, score floor, never texted)
      with no textable mobile after DealMachine, not sent to Tracerfy yet</dd>
    <dt>Price</dt><dd><?= e($usd($price)) ?> per credit · advanced = 2 credits (<?= e($usd(2 * $price)) ?>) per owner found, normal = 1 credit
      (<?= e($usd($price)) ?>) · misses free · <a href="/reports">change the price</a></dd>
    <?php if ($balance !== null): ?><dt>Balance</dt><dd><?= number_format($balance) ?> Tracerfy credits</dd><?php endif; ?>
  </dl>
  <?php if ($candidates > 0): $n = min($candidates, 500); ?>
  <form method="post" action="/tracerfy/approve" class="filters" id="tf-approve">
    <?= csrf_field() ?>
    <label>Leads (best scores first)<input type="number" name="n" min="1" max="<?= min($candidates, \Leads\Tracerfy::MAX_JOB) ?>" value="<?= $n ?>" style="width:100px"></label>
    <label>Trace<select name="type">
      <option value="advanced" selected>Advanced: Tracerfy finds the owner (2 credits)</option>
      <option value="normal">Normal: uses the county owner name (1 credit)</option>
    </select></label>
    <button>Approve</button>
    <span class="mute small" id="tf-max"></span>
  </form>
  <script>
  (() => {
    const f = document.getElementById('tf-approve'), out = document.getElementById('tf-max'), price = <?= json_encode($price) ?>;
    const show = () => { const n = +f.n.value || 0, c = (f.type.value === 'advanced' ? 2 : 1) + <?= \Leads\Tracerfy::SCRUB_MAX ?>;
      out.textContent = 'At most $' + (n * c * price).toFixed(2) + ' (every owner found and 5 mobiles each DNC-scrubbed); usually far less.'; };
    f.addEventListener('input', show); show();
    f.addEventListener('submit', e => { if (!confirm('Send ' + f.n.value + ' leads to Tracerfy? ' + out.textContent)) e.preventDefault(); });
  })();
  </script>
  <?php else: ?>
  <p class="mute">Nothing to trace right now.</p>
  <?php endif; ?>
</div>

<div class="card">
  <h2 style="margin-top:0">Jobs</h2>
  <?php if (!$jobs): ?><p class="mute">No Tracerfy jobs yet.</p><?php else: ?>
  <table class="small">
    <tr><th>#</th><th>Approved</th><th>Status</th><th>Trace</th><th class="right">Leads</th><th class="right">Found</th><th class="right">Textable mobiles</th>
      <th class="right">Cost</th><th>Details</th><th></th></tr>
    <?php foreach ($jobs as $j): ?>
    <tr><td><?= (int)$j['id'] ?></td><td><?= e(when($j['approved_at'], 'M j, g:ia')) ?></td><td><?= e($labels[$j['status']] ?? $j['status']) ?></td>
      <td><?= e($j['trace_type']) ?></td><td class="right"><?= number_format((int)$j['leads']) ?></td>
      <td class="right"><?= $j['matched'] !== null ? number_format((int)$j['matched']) : '–' ?></td>
      <td class="right"><?= $j['mobiles'] !== null ? number_format((int)$j['mobiles']) : '–' ?></td>
      <td class="right"><?= $j['cost'] !== null ? e($usd((float)$j['cost'])) : '<span class="mute">≤ ' . e($usd((float)$j['max_cost'])) . '</span>' ?></td>
      <td class="mute"><?= e((string)$j['message']) ?></td>
      <td><?php if ($j['status'] === 'approved'): ?><form method="post" action="/tracerfy/cancel"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$j['id'] ?>"><button class="secondary">Cancel</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
 + (n * c * price).toFixed(2) + ' (every owner found, 5 mobiles each DNC-scrubbed); usually far less.'; };
    f.addEventListener('input', show); show();
    f.addEventListener('submit', e => { if (!confirm('Send ' + f.n.value + ' leads to Tracerfy? ' + out.textContent)) e.preventDefault(); });
  })();
  </script>
  <?php else: ?>
  <p class="mute">Nothing to trace right now.</p>
  <?php endif; ?>
</div>

<div class="card">
  <h2 style="margin-top:0">Jobs</h2>
  <?php if (!$jobs): ?><p class="mute">No Tracerfy jobs yet.</p><?php else: ?>
  <table class="small">
    <tr><th>#</th><th>Approved</th><th>Status</th><th>Trace</th><th class="right">Leads</th><th class="right">Found</th><th class="right">Textable mobiles</th>
      <th class="right">Cost</th><th>Details</th><th></th></tr>
    <?php foreach ($jobs as $j): ?>
    <tr><td><?= (int)$j['id'] ?></td><td><?= e(when($j['approved_at'], 'M j, g:ia')) ?></td><td><?= e($labels[$j['status']] ?? $j['status']) ?></td>
      <td><?= e($j['trace_type']) ?></td><td class="right"><?= number_format((int)$j['leads']) ?></td>
      <td class="right"><?= $j['matched'] !== null ? number_format((int)$j['matched']) : '–' ?></td>
      <td class="right"><?= $j['mobiles'] !== null ? number_format((int)$j['mobiles']) : '–' ?></td>
      <td class="right"><?= $j['cost'] !== null ? e($usd((float)$j['cost'])) : '<span class="mute">≤ ' . e($usd((float)$j['max_cost'])) . '</span>' ?></td>
      <td class="mute"><?= e((string)$j['message']) ?></td>
      <td><?php if ($j['status'] === 'approved'): ?><form method="post" action="/tracerfy/cancel"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$j['id'] ?>"><button class="secondary">Cancel</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
