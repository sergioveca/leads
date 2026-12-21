<?php
/** @var array $periods @var string $period @var string $from @var string $to @var array $sum @var array $costs @var array $weeks @var array $prices @var array $invoices @var array $inv */
$usd = static fn(float $v, int $dec = 2): string => ($v < 0 ? '−$' : '$') . number_format(abs($v), $dec);
$cols = array_merge(array_values($sum['clients']), [$sum['shared'], $sum['total']]);
?>
<h1>Reports</h1>

<div class="card">
  <h2 style="margin-top:0">Weekly lead reports <span class="mute small">Home Detroit · invoice + line-item detail in one PDF</span></h2>
  <p class="mute small">Every Seller Lead 4Return added to Home Detroit's Podio (our Podio login or Lead Source “4Return - County Leads APP”), created Monday–Sunday (Detroit time),
    at <?= e($usd((float)$prices['rate_hd_lead'])) ?> each. Open a week, untick anything not billable, check the invoice number (the next one is filled in)
    and issue date, and click <b>Freeze for invoice</b>: a frozen week never changes. Then <b>Save as PDF</b> (page 1 is the invoice, then the detail) and
    <b>Email</b> it to Home Detroit.</p>
  <table>
    <tr><th>Week</th><th>Status</th><th class="right">Leads</th><th class="right">Total</th><th></th></tr>
    <?php foreach ($weeks as $w): $f = $w['frozen']; ?>
    <tr>
      <td class="nowrap"><?= e(date('M j', strtotime($w['week']))) ?> – <?= e(date('M j, Y', strtotime($w['end']))) ?></td>
      <td><?= $f ? '<span class="chip okc">Frozen' . ($f['invoice'] ? ' · ' . e($f['invoice']) : '') . '</span>' : ($w['current'] ? '<span class="chip">This week (still open)</span>' : '<span class="mute small">not frozen</span>') ?></td>
      <td class="right"><?= $f ? number_format((int)$f['leads']) : '<span class="mute">—</span>' ?></td>
      <td class="right"><?= $f ? e($usd((float)$f['total'])) : '<span class="mute">—</span>' ?></td>
      <td><a class="btn <?= $f ? 'secondary' : '' ?>" href="/reports/leads?week=<?= e($w['week']) ?>"><?= $f ? 'Open PDF' : 'Open' ?></a></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <h2>Billed invoices</h2>
  <p class="mute small">Leads already billed are marked in the weekly report and left unticked, so nothing is billed twice. Freezing a week records its
    leads here; an invoice made before Leads had this tab can be recorded from Podio below.</p>
  <?php if ($invoices): ?>
  <table class="small">
    <tr><th>Invoice</th><th class="right">Leads</th><th>Leads added</th><th>Recorded</th></tr>
    <?php foreach ($invoices as $iv): ?>
    <tr><td><?= e($iv['invoice'] ?: '(no number)') ?></td><td class="right"><?= number_format((int)$iv['leads']) ?></td>
      <td><?= e(date('M j', strtotime($iv['first_at']))) ?> – <?= e(date('M j, Y', strtotime($iv['last_at']))) ?></td><td class="mute"><?= e(when($iv['recorded_at'], 'M j, Y')) ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
  <form method="post" action="/reports/invoice/record" class="filters" style="margin-top:8px" onsubmit="return confirm('Read these dates from Podio and record every 4Return lead in them as billed on this invoice?')">
    <?= csrf_field() ?>
    <label>Invoice #<input type="text" name="invoice" placeholder="INV-000001" required style="width:120px"></label>
    <label>Leads added from<input type="date" name="from" required></label><label>to<input type="date" name="to" required></label>
    <button class="secondary">Record past invoice from Podio</button>
  </form>
  <details style="margin-top:10px">
    <summary><b>Invoice details</b> <span class="mute small">who it's from, bill to, due date, how to pay</span></summary>
    <form method="post" action="/reports/invoice/settings" class="filters" style="align-items:flex-start;margin-top:8px">
      <?= csrf_field() ?>
      <label>From (first line in bold)<textarea name="inv_from" rows="5" style="width:220px"><?= e($inv['inv_from']) ?></textarea></label>
      <label>Bill to (name, then email)<textarea name="inv_to" rows="5" style="width:220px"><?= e($inv['inv_to']) ?></textarea></label>
      <label>How to pay<textarea name="inv_pay" rows="5" style="width:300px"><?= e($inv['inv_pay']) ?></textarea></label>
      <label>Due (days after issue)<input type="number" name="inv_due_days" min="0" max="90" value="<?= e($inv['inv_due_days']) ?>" style="width:70px"></label>
      <button class="secondary">Save invoice details</button>
    </form>
  </details>
</div>

<div class="card">
  <h2 style="margin-top:0">Costs and profit</h2>
  <form method="get" action="/reports" class="filters">
    <?php foreach ($periods as $k => [$pf, $pt, $label]): ?>
      <a class="chip <?= $period === $k ? 'okc' : '' ?>" href="/reports?period=<?= e($k) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
    <label>From<input type="date" name="from" value="<?= e($from) ?>"></label><label>to<input type="date" name="to" value="<?= e($to) ?>"></label>
    <button class="secondary">Show</button>
  </form>
  <p class="mute small"><?= e(date('M j, Y', strtotime($from))) ?> – <?= e(date('M j, Y', strtotime($to))) ?> (Detroit time).</p>
  <table>
    <tr><th></th><?php foreach ($cols as $c): ?><th class="right"><?= e($c['name']) ?></th><?php endforeach; ?></tr>
    <tr><td><b>Revenue</b> <span class="mute small">(Home Detroit: Podio leads from Leads × rate; Kortwin: campaigns sent × rate)</span></td>
      <?php foreach ($cols as $c): ?><td class="right"><b><?= e($usd($c['revenue'])) ?></b></td><?php endforeach; ?></tr>
    <tr><td class="small">Leads to Podio · campaigns</td><?php foreach ($cols as $c): ?><td class="right small"><?= number_format($c['leads']) ?> · <?= number_format($c['campaigns']) ?></td><?php endforeach; ?></tr>
    <tr><td>Texts (Telnyx)</td><?php foreach ($cols as $c): ?><td class="right"><?= e($usd($c['sms'] + $c['sms_estimated'])) ?><?= $c['sms_estimated'] > 0 ? '<div class="mute small">incl. ' . e($usd($c['sms_estimated'])) . ' est.</div>' : '' ?></td><?php endforeach; ?></tr>
    <tr><td class="small">Texts out · in</td><?php foreach ($cols as $c): ?><td class="right small"><?= number_format($c['texts_out']) ?> · <?= number_format($c['texts_in']) ?></td><?php endforeach; ?></tr>
    <tr><td>Skip tracing (DealMachine)</td><?php foreach ($cols as $c): ?><td class="right"><?= e($usd($c['dm'])) ?><div class="mute small"><?= number_format($c['credits']) ?> credits</div></td><?php endforeach; ?></tr>
    <tr><td>Skip tracing (<a href="/tracerfy">Tracerfy</a>)</td><?php foreach ($cols as $c): ?><td class="right"><?= e($usd($c['tf'])) ?></td><?php endforeach; ?></tr>
    <tr><td>Fixed costs</td><?php foreach ($cols as $c): ?><td class="right"><?= e($usd($c['fixed'])) ?></td><?php endforeach; ?></tr>
    <tr><td><b>Costs</b></td><?php foreach ($cols as $c): ?><td class="right"><b><?= e($usd($c['cost'])) ?></b></td><?php endforeach; ?></tr>
    <tr><td><b>Profit</b> <span class="mute small">(shared costs only in the total)</span></td><?php foreach ($cols as $c): ?><td class="right"><b class="<?= $c['profit'] < 0 ? 'status-error' : 'status-ok' ?>"><?= e($usd($c['profit'])) ?></b></td><?php endforeach; ?></tr>
    <tr><td class="small">Cost per Podio lead</td><?php foreach ($cols as $c): ?><td class="right small"><?= $c['per_lead'] !== null ? e($usd($c['per_lead'])) : '—' ?></td><?php endforeach; ?></tr>
  </table>
  <p class="mute small">Texts: what Telnyx charged per text, from its delivery reports (<?= number_format($sum['priced']) ?> priced<?= $sum['unpriced'] ? ', ' . number_format($sum['unpriced']) . ' not priced yet' . ($sum['avg_text'] !== null ? ' and estimated at ' . e($usd($sum['avg_text'], 4)) . ' each' : ' (no price yet)') : '' ?>).
    Texts the old SMS app sends are not in Leads: add them as a fixed cost if you want them here.
    <?php if ((float)$prices['cost_dm_credit'] <= 0): ?><span class="status-error">Set the price per DealMachine credit below, or skip tracing shows $0.</span><?php endif; ?></p>
  <?php $items = array_merge(...array_map(static fn($c) => array_map(static fn($i) => $i + ['who' => $c['name']], $c['fixed_items']), array_merge(array_values($sum['clients']), [$sum['shared']]))); if ($items): ?>
  <p class="small"><b>Fixed costs in this period:</b> <?= e(implode(' · ', array_map(static fn($i) => $i['name'] . ' (' . $i['who'] . ') ' . $usd($i['amount']), $items))) ?></p>
  <?php endif; ?>
</div>

<div class="grid2">
  <div class="card">
    <h2 style="margin-top:0">Fixed and one-off costs</h2>
    <table class="small">
      <tr><th>Cost</th><th class="right">Amount</th><th>For</th><th>From – to</th><th></th></tr>
      <?php foreach ($costs as $c): ?>
      <tr<?= $c['ends_on'] && $c['ends_on'] < date('Y-m-d') ? ' class="mute"' : '' ?>>
        <td><?= e($c['name']) ?><?= $c['note'] ? '<div class="mute">' . e($c['note']) . '</div>' : '' ?></td>
        <td class="right nowrap"><?= e($usd((float)$c['amount'])) ?> / <?= e($c['period'] === 'once' ? 'once' : $c['period']) ?></td>
        <td><?= e($c['workspace_id'] !== null ? (\Leads\Costs::CLIENTS[(int)$c['workspace_id']] ?? '?') : 'Shared') ?></td>
        <td class="nowrap"><?= e($c['starts_on']) ?><?= $c['period'] !== 'once' ? ' – ' . e($c['ends_on'] ?: 'now') : '' ?></td>
        <td class="nowrap">
          <?php if (!$c['ends_on'] && $c['period'] !== 'once'): ?>
          <form method="post" action="/reports/costs/end" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="on" value="<?= e(date('Y-m-d')) ?>"><button class="secondary small" title="Stops counting after today">End today</button></form>
          <?php endif; ?>
          <form method="post" action="/reports/costs/end" style="display:inline" onsubmit="return confirm('Delete this cost from every period?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="secondary small">Delete</button></form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$costs): ?><tr><td colspan="5" class="mute">None yet: hosting, Telnyx number and 10DLC fees, DealMachine plan, Podio, Slack, Claude…</td></tr><?php endif; ?>
    </table>
    <form method="post" action="/reports/costs/add" class="filters" style="margin-top:10px">
      <?= csrf_field() ?>
      <label>Cost<input type="text" name="name" placeholder="Telnyx 10DLC campaign" required></label>
      <label>Amount $<input type="number" name="amount" step="0.01" min="0.01" style="width:90px" required></label>
      <label>Per<select name="period"><option value="month">month</option><option value="week">week</option><option value="once">one-off</option></select></label>
      <label>For<select name="workspace_id"><option value="">Shared</option><?php foreach (\Leads\Costs::CLIENTS as $id => $n): ?><option value="<?= $id ?>"><?= e($n) ?></option><?php endforeach; ?></select></label>
      <label>From<input type="date" name="starts_on" value="<?= e(date('Y-m-01')) ?>" required></label>
      <label>Note<input type="text" name="note"></label>
      <button>Add cost</button>
    </form>
  </div>
  <div class="card">
    <h2 style="margin-top:0">Prices</h2>
    <form method="post" action="/reports/prices">
      <?= csrf_field() ?>
      <p class="filters"><label>DealMachine, $ per credit<input type="number" name="cost_dm_credit" step="0.0001" min="0" value="<?= e($prices['cost_dm_credit']) ?>" style="width:100px"></label>
        <span class="mute small">Plan price ÷ credits in the plan.</span>
        <label>Tracerfy, $ per credit<input type="number" name="cost_tf_credit" step="0.0001" min="0" value="<?= e($prices['cost_tf_credit']) ?>" style="width:100px"></label></p>
      <p class="filters"><label>Home Detroit, $ per lead<input type="number" name="rate_hd_lead" step="0.01" min="0" value="<?= e($prices['rate_hd_lead']) ?>" style="width:100px"></label>
        <label>Kortwin, $ per campaign<input type="number" name="rate_kortwin_campaign" step="0.01" min="0" value="<?= e($prices['rate_kortwin_campaign']) ?>" style="width:100px"></label></p>
      <p><button>Save prices</button></p>
    </form>
  </div>
</div>
