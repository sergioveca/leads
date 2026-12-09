<?php
/** Standalone page (no app layout): prints to PDF like INV-000001's "Seller Leads Detail".
 * @var string $week @var string $end @var array $rows @var ?array $frozen @var float $rate @var ?string $error @var string $asOf */
$total = count($rows) * $rate;
$period = date('M j', strtotime($week)) . ' – ' . date('M j, Y', strtotime($end));
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Seller Leads Detail <?= e($week) ?><?= $frozen && $frozen['invoice'] ? ' ' . e($frozen['invoice']) : '' ?></title>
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
</style>
</head>
<body>
<div class="page">
<form method="post" action="/reports/leads/freeze">
  <?= csrf_field() ?><input type="hidden" name="week" value="<?= e($week) ?>">
  <div class="bar noprint">
    <a href="/reports">← Reports</a> ·
    <?php if ($error): ?><span class="err"><?= e($error) ?></span>
    <?php elseif ($frozen): ?>
      <b>Frozen</b> <?= e(when($frozen['created_at'], 'M j, Y g:i a')) ?>: this is the invoice attachment.
      <button type="button" onclick="window.print()">Save as PDF</button>
      <button class="sec" formaction="/reports/leads/unfreeze" onclick="return confirm('Unfreeze this week? It will be read from Podio again.')">Unfreeze</button>
    <?php else: ?>
      Live from Podio (<?= e($asOf) ?>). Untick leads that are not billable, then
      <label>invoice # <input type="text" name="invoice" placeholder="INV-000002"></label>
      <button>Freeze for invoice</button>
      <button type="button" class="sec" onclick="window.print()">Save as PDF</button>
    <?php endif; ?>
  </div>

  <h1>Seller Leads Detail</h1>
  <p class="sub">4Return → Home Detroit<?= $frozen && $frozen['invoice'] ? ' · Attachment to invoice ' . e($frozen['invoice']) : '' ?></p>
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
      <?php if (!$frozen): ?><td class="noprint"><input type="checkbox" name="keep[]" value="<?= (int)$r['item_id'] ?>"<?= empty($r['billed']) ? ' checked' : '' ?>></td><?php endif; ?>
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
</form>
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
})();
</script>
</body>
</html>
