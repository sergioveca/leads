<?php
/** @var array $f @var ?array $list @var string $sug @var string $source @var array $preview */
use Leads\Lists;

$qs = Lists::query($f);
parse_str($qs, $arr);
?>
<h1>New SMS campaign</h1>
<p class="mute" style="margin-top:-8px">From: <b><?= e($source) ?></b> · <?= e(Lists::describe($f)) ?> · <a href="/leads?<?= e($qs . ($list ? '&list=' . (int)$list['id'] : '') . ($sug !== '' ? '&s=' . urlencode($sug) : '')) ?>">back to these leads</a></p>

<div class="card">
  <dl class="kv">
    <dt>New numbers to text</dt><dd><b><?= number_format($preview['new_numbers']) ?></b> <span class="mute">for <?= number_format($preview['new_properties']) ?> propert<?= $preview['new_properties'] === 1 ? 'y' : 'ies' ?></span></dd>
    <dt>Already texted</dt><dd><?= number_format($preview['texted_numbers']) ?> <span class="mute small">left out unless you tick the box below (follow-up)</span>
      <?php if ($f['texted'] === 'never'): ?><div class="mute small">Leads already in a campaign are hidden by these filters. For a follow-up, open the earlier campaign and use "Open these leads on the Leads page".</div><?php endif; ?></dd>
  </dl>
  <p class="mute small">Only textable mobiles: wireless, not DNC, not opted out, not already sent to Podio. Text 9 a.m.–9 p.m. Eastern only.</p>
  <?php if ($preview['new_numbers'] === 0 && $preview['texted_numbers'] === 0): ?>
  <div class="flash err">No textable numbers here. Skip trace these leads first (Leads page → select → Skip trace), or pick other filters.</div>
  <?php endif; ?>
  <form method="post" action="/campaigns/create" class="filters">
    <?= csrf_field() ?>
    <?php foreach ($arr as $k => $v): foreach ((array)$v as $one): ?><input type="hidden" name="<?= e(is_array($v) ? $k . '[]' : $k) ?>" value="<?= e($one) ?>"><?php endforeach; endforeach; ?>
    <?php if ($list): ?><input type="hidden" name="list" value="<?= (int)$list['id'] ?>"><?php endif; ?>
    <?php if ($sug !== ''): ?><input type="hidden" name="s" value="<?= e($sug) ?>"><?php endif; ?>
    <label style="flex:1">Campaign name<input type="text" name="name" value="<?= e(\Leads\Campaigns::defaultName($source)) ?>" maxlength="120" style="width:100%"></label>
    <label style="flex-direction:row;gap:6px;align-items:center"><input type="checkbox" name="include_texted" value="1" <?= ctype_digit($f['texted']) ? 'checked' : '' ?>> Include numbers already texted (follow-up)</label>
    <button>Create campaign &amp; download CSV</button>
  </form>
</div>
