<?php
/** Standalone page (no app layout): prints to one PDF, page 1 the invoice (layout of INV-000001), then the
 * "Seller Leads Detail" (its line items).
 * @var string $week @var string $end @var array $rows @var ?array $frozen @var float $rate @var ?string $error @var string $asOf
 * @var array $inv @var string $nextInvoice @var string $today */
$total = count($rows) * $rate;
$period = date('M j', strtotime($week)) . ' – ' . date('M j, Y', strtotime($end));
$invNo = $frozen ? (string)($frozen['invoice'] ?? '') : $nextInvoice;
$issued = $frozen ? (string)($frozen['issued_on'] ?: substr((string)$frozen['created_at'], 0, 10)) : $today;
$due = $frozen && $frozen['due_on'] ? (string)$frozen['due_on'] : \Leads\LeadReport::dueOn($issued);
$from = array_values(array_filter(array_map('trim', explode("\n", $inv['inv_from']))));
$to = array_values(array_filter(array_map('trim', explode("\n", $inv['inv_to']))));
$client = $to[0] ?? 'Home Detroit';
$clientEmail = '';
foreach ($to as $l) {
    if (filter_var($l, FILTER_VALIDATE_EMAIL)) {
        $clientEmail = $l;
    }
}
$source = (string)\Leads\Env::get('PODIO_LEAD_SOURCE', '4Return - County Leads APP');
$mailto = 'mailto:' . rawurlencode($clientEmail) . '?subject=' . rawurlencode("Invoice $invNo from " . ($from[0] ?? 'Vecanet LLC') . " – seller leads $period")
    . '&body=' . rawurlencode("Hi,\n\nAttached is invoice $invNo for the seller leads delivered to your Podio, $period: " . count($rows) . ' leads at $' . number_format($rate, 2)
        . ' per lead, $' . number_format($total, 2) . ' due ' . date('M j, Y', strtotime($due)) . ".\nThe line-item detail (Podio # per lead) is on the pages after the invoice.\n\nThank you!");
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= $invNo !== '' ? 'Invoice ' . e($invNo) . ' + ' : '' ?>Seller Leads Detail <?= e($week) ?></title>
<style>
  body{font:13px/1.45 -apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#111;background:#fff;margin:0}
  .page{max-width:800px;margin:0 auto;padding:36px 32px}
  h1{font-size:26px;margin:0 0 2px}
  .sub{color:#555;margin:0 0 18px}
  .kpis{display:flex;gap:48px;margin-bottom:14px}
  .kpis div span{display:block;font-size:10px;letter-spacing:.06em;text-transform:uppercase;color:#666}
  .kpis div b{font-size:17px}
  .box{background:#f2f3f5;border-radius:6px;padding:10px 12px;font-size:12px;margin-bottom:12px}
  .days{font-size:12px;margin:0 0 10px}
  table{width:100%;border-collapse:collapse;font-size:12.5px}
  th{text-align:left;font-size:11px;color:#444;border-bottom:1.5px solid #222;padding:6px 6px}
  td{border-bottom:1px solid #e3e3e3;padding:7px 6px;vertical-align:top}
  .r{text-align:right}.n{color:#555}
  tfoot td{border-bottom:0;font-weight:700;border-top:1.5px solid #222}
  .bar{background:#fff7e0;border:1px solid #f0d58a;border-radius:6px;padding:10px 12px;margin-bottom:16px;font-size:13px}
  .bar button,.bar a.btn{font:inherit;padding:6px 12px;border-radius:6px;border:1px solid #1d7a63;background:#1d7a63;color:#fff;cursor:pointer;text-decoration:none}
  .bar .sec{background:#fff;color:#1d7a63}
  .bar input[type=text]{font:inherit;padding:5px 8px;border:1px solid #bbb;border-radius:6px;width:130px;color:#111;background:#fff}
  .err{color:#b42318}
  tr.skip td{text-decoration:line-through;color:#999}
  @media print{tr.skip{display:none}}
  @media print{.noprint{display:none!important}.page{padding:0}@page{margin:14mm}}
  /* invoice page (INV-000001 layout) */
  .inv{max-width:800px;margin:0 auto;padding:36px 32px 24px;color:#222}
  .inv .top{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid #d6d8e6;padding-bottom:16px}
  .inv .from{display:flex;gap:18px;font-size:12.5px;line-height:1.6}
  .inv .logo{width:96px;height:96px;border:1px solid #e3e3e3;display:flex;align-items:center;justify-content:center}
  .inv .logo img{width:78px}
  .inv .meta{text-align:right;font-size:12.5px;line-height:1.6}
  .inv h1{font-size:24px;margin:26px 0 18px}
  .inv .parties{display:flex;font-size:12.5px;line-height:1.6;margin-bottom:22px}
  .inv .parties>div{width:50%}
  .inv .desc{font-size:12.5px;line-height:1.6;margin:0 0 34px}
  .inv table th{font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;border-bottom:1px solid #d6d8e6;padding:10px 6px;color:#222}
  .inv table td{border-bottom:1px solid #d6d8e6;padding:14px 6px}
  .inv table tr.sub td{font-weight:700}
  .inv table tr.tot td{border-bottom:0;font-weight:700;font-size:16px;padding-top:12px}
  .inv table td.blank{border-bottom:0}
  .inv .pay{background:#f3f4f6;border-radius:6px;margin-top:60px;padding:18px 22px;font-size:12.5px;display:flex;justify-content:space-between;align-items:flex-end;gap:20px}
  .inv .pay b{display:block;font-size:15px;margin-bottom:4px}
  .inv .draft{color:#b42318;font-size:11px;font-weight:700;letter-spacing:.08em}
  .break{border-top:2px dashed #ccc;margin:10px 0}
  @media print{.inv{padding:0;page-break-after:always;break-after:page}.break{display:none}}
</style>
</head>
<body>
<div class="page" style="padding-bottom:0">
<form method="post" action="/reports/leads/freeze" id="freeze">
  <?= csrf_field() ?><input type="hidden" name="week" value="<?= e($week) ?>">
  <div class="bar noprint">
    <a href="/reports">← Reports</a> ·
    <?php if ($error): ?><span class="err"><?= e($error) ?></span>
    <?php elseif ($frozen): ?>
      <b>Frozen</b> <?= e(when($frozen['created_at'], 'M j, Y g:i a')) ?>: invoice <?= e($invNo ?: '(no number)') ?> + detail.
      <button type="button" onclick="window.print()">Save as PDF</button>
      <?php if ($clientEmail !== ''): ?><a class="btn sec" href="<?= e($mailto) ?>" title="Opens your mail app; attach the PDF">Email <?= e($clientEmail) ?></a><?php endif; ?>
      <button class="sec" formaction="/reports/leads/unfreeze" onclick="return confirm('Unfreeze this week? It will be read from Podio again.')">Unfreeze</button>
    <?php else: ?>
      Live from Podio (<?= e($asOf) ?>). Untick leads that are not billable, then
      <label>invoice # <input type="text" name="invoice" value="<?= e($nextInvoice) ?>" data-sync="inv-no"></label>
      <label>issued <input type="date" name="issued" value="<?= e($today) ?>" data-sync="inv-date" style="font:inherit;padding:4px 6px;border:1px solid #bbb;border-radius:6px"></label>
      <button>Freeze for invoice</button>
      <button type="button" class="sec" onclick="window.print()">Save as PDF</button>
    <?php endif; ?>
  </div>
</form>
</div>

<?php if (!$error): ?>
<div class="inv">
  <div class="top">
    <div class="from">
      <div class="logo"><img src="/assets/vecanet-logo.png" alt="Vecanet"></div>
      <div><?php foreach ($from as $i => $l): ?><?= $i === 0 ? '<b>' . e($l) . '</b>' : e($l) ?><br><?php endforeach; ?></div>
    </div>
    <div class="meta">
      <?php if (!$frozen): ?><div class="draft noprint">DRAFT · FREEZE TO ISSUE</div><?php endif; ?>
      <b>Invoice <span data-inv-no><?= e($invNo) ?></span></b><br><br>
      <b>Issue date</b><br><span data-inv-date><?= e(date('M j, Y', strtotime($issued))) ?></span>
    </div>
  </div>
  <h1>Invoice</h1>
  <div class="parties">
    <div><b>Customer</b><br><?php foreach ($to as $l): ?><?= e($l) ?><br><?php endforeach; ?></div>
    <div><b>Payment</b><br>Due <span data-inv-due><?= e(date('M j, Y', strtotime($due))) ?></span></div>
  </div>
  <p class="desc">Seller leads delivered to <?= e($client) ?>'s Podio (Seller Leads, Lead Source “<?= e($source) ?>”), <?= e($period) ?>.
    <span data-leads><?= count($rows) ?></span> leads at $<?= number_format($rate, 2) ?> per lead. Billable lead = seller replied yes to 4Return and wasn't
    previously converted; each willing contact counts, including multiple owners on one property. Line-item detail attached (Podio # per lead). Thank you!</p>
  <table>
    <thead><tr><th>Products or services</th><th class="r">Quantity</th><th class="r">Price</th><th class="r">Amount</th></tr></thead>
    <tbody>
      <tr><td>Seller leads – Podio delivery (<?= e($period) ?>)</td><td class="r" data-leads><?= count($rows) ?></td><td class="r">$<?= number_format($rate, 2) ?></td><td class="r" data-total>$<?= number_format($total, 2) ?></td></tr>
      <tr class="sub"><td class="blank"></td><td colspan="2">Subtotal</td><td class="r" data-total>$<?= number_format($total, 2) ?></td></tr>
      <tr class="tot"><td class="blank"></td><td colspan="2">Total</td><td class="r" data-total>$<?= number_format($total, 2) ?></td></tr>
    </tbody>
  </table>
  <?php if (trim($inv['inv_pay']) !== ''): ?>
  <div class="pay"><div><b>How to pay</b><?= nl2br(e($inv['inv_pay'])) ?></div><div class="n" style="white-space:nowrap">Invoice <span data-inv-no><?= e($invNo) ?></span></div></div>
  <?php endif; ?>
</div>
<div class="break noprint"></div>
<?php endif; ?>

<div class="page">
  <h1>Seller Leads Detail</h1>
  <p class="sub">4Return → Home Detroit<?= $invNo !== '' ? ' · Attachment to invoice <span data-inv-no>' . e($invNo) . '</span>' : '' ?></p>
  <div class="kpis">
    <div><span>Period</span><b><?= e($period) ?></b></div>
    <div><span>Leads</span><b data-leads><?= count($rows) ?></b></div>
    <div><span>Rate</span><b>$<?= number_format($rate, 2) ?> per lead</b></div>
    <div><span>Total</span><b data-total>$<?= number_format($total, 2) ?></b></div>
  </div>
  <div class="box"><b>Source:</b> Home Detroit Podio, Seller Leads app: leads added by 4Return (Lead Source “<?= e((string)\Leads\Env::get('PODIO_LEAD_SOURCE', '4Return - County Leads APP')) ?>”).<br>
    <b>Billable lead:</b> the seller replied yes to 4Return and was not previously converted. Each willing contact counts, including multiple owners on one
    property (e.g. probate heirs, divorce). Status shown is the Podio Lead Status on <?= e($frozen ? date('M j, Y', strtotime($frozen['created_at'])) : date('M j, Y')) ?>.</div>
  <?php if ($rows): ?><p class="days"><b>Leads by date added:</b> <?= e(\Leads\LeadReport::byDay($rows)) ?></p><?php endif; ?>
  <table>
    <thead><tr><?php if (!$frozen): ?><th class="noprint"></th><?php endif; ?><th>#</th><th>Podio #</th><th>Added</th><th>Seller</th><th>Property</th><th>Podio status</th><th class="r">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $i => $r): ?>
    <tr>
      <?php if (!$frozen): ?><td class="noprint"><input type="checkbox" form="freeze" name="keep[]" value="<?= (int)$r['item_id'] ?>"<?= empty($r['billed']) ? ' checked' : '' ?>></td><?php endif; ?>
      <td class="n"><?= $i + 1 ?></td>
      <td><?= $r['link'] ? '<a href="' . e($r['link']) . '" style="color:inherit">' . (int)$r['podio'] . '</a>' : (int)$r['podio'] ?></td>
      <td class="n" style="white-space:nowrap"><?= e(date('M j', strtotime($r['added']))) ?></td>
      <td><?= e($r['seller']) ?></td>
      <td><?= e(preg_replace('/,\s*(MI|Michigan)\b\s*/i', ' ', preg_replace('/,\s*(USA|United States)$/i', '', (string)$r['address']))) ?></td>
      <td><?= e($r['status']) ?><?= !empty($r['billed']) && !$frozen ? '<div class="noprint err" style="font-size:11px">Already billed on ' . e($r['billed']) . '</div>' : '' ?></td>
      <td class="r">$<?= number_format($rate, 2) ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$rows && !$error): ?><tr><td colspan="8" class="n">No 4Return leads in Podio this week.</td></tr><?php endif; ?>
    </tbody>
    <tfoot><tr><?php if (!$frozen): ?><td class="noprint"></td><?php endif; ?><td colspan="6">Total · <span data-leads><?= count($rows) ?></span> leads</td><td class="r" data-total>$<?= number_format($total, 2) ?></td></tr></tfoot>
  </table>
</div>
<script>
// unticked leads: struck through here, left out of the PDF, totals and numbering follow
(function () {
  const rate = <?= json_encode($rate) ?>;
  const boxes = document.querySelectorAll('input[name="keep[]"]');
  const money = v => '
</html>
 + v.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  function update() {
    let n = 0;
    boxes.forEach(b => {
      const tr = b.closest('tr');
      tr.classList.toggle('skip', !b.checked);
      if (b.checked) { n++; tr.querySelector('.n').textContent = n; } else { tr.querySelector('.n').textContent = '–'; }
    });
    document.querySelectorAll('[data-leads]').forEach(el => el.textContent = n);
    document.querySelectorAll('[data-total]').forEach(el => el.textContent = money(n * rate));
  }
  boxes.forEach(b => b.addEventListener('change', update));
  update();
  // draft invoice follows the invoice # and issue date typed in the bar
  const dueDays = <?= (int)$inv['inv_due_days'] ?>;
  const fmt = d => d.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC'});
  document.querySelectorAll('[data-sync]').forEach(inp => inp.addEventListener('input', () => {
    if (inp.dataset.sync === 'inv-no') {
      document.querySelectorAll('[data-inv-no]').forEach(el => el.textContent = inp.value);
    } else if (inp.value) {
      const d = new Date(inp.value + 'T00:00:00Z');
      document.querySelectorAll('[data-inv-date]').forEach(el => el.textContent = fmt(d));
      d.setUTCDate(d.getUTCDate() + dueDays);
      document.querySelectorAll('[data-inv-due]').forEach(el => el.textContent = fmt(d));
    }
  }));
})();
</script>
</body>
</html>
