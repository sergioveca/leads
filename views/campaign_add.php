<?php /** @var int $count @var array $drafts @var string $source @var array $post */ ?>
<h1>Add to campaign</h1>
<p class="mute" style="margin-top:-8px"><b><?= number_format($count) ?></b> lead<?= $count === 1 ? '' : 's' ?> from <b><?= e($source) ?></b>.
  Leads already in a campaign are left out. You can add more lists to the same draft before sending it.</p>

<div class="card">
  <?php if ($count === 0): ?>
  <div class="flash err">No leads to add: none selected, or they are exclusive to a client.</div>
  <?php endif; ?>
  <form method="post" action="/campaigns/add" class="filters" style="align-items:flex-end">
    <?= csrf_field() ?>
    <?php foreach (['scope', 'query', 'list', 's', 'back'] as $k): if (isset($post[$k]) && $post[$k] !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= e((string)$post[$k]) ?>"><?php endif; endforeach; ?>
    <?php foreach ((array)($post['ids'] ?? []) as $pid): ?><input type="hidden" name="ids[]" value="<?= e((string)$pid) ?>"><?php endforeach; ?>
    <label style="min-width:260px">Campaign<select name="campaign" id="camp" onchange="document.getElementById('newname').hidden = this.value !== 'new'">
      <?php foreach ($drafts as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['name']) ?> (draft, <?= number_format((int)$d['leads']) ?> leads)</option><?php endforeach; ?>
      <option value="new" <?= $drafts ? '' : 'selected' ?>>New campaign…</option>
    </select></label>
    <label id="newname" style="flex:1" <?= $drafts ? 'hidden' : '' ?>>Name<input type="text" name="name" value="<?= e(\Leads\Campaigns::defaultName($source)) ?>" maxlength="120" style="width:100%"></label>
    <button <?= $count === 0 ? 'disabled' : '' ?>>Add <?= number_format($count) ?> lead<?= $count === 1 ? '' : 's' ?></button>
    <a class="btn secondary" href="<?= e((string)($post['back'] ?? '/leads')) ?>">Cancel</a>
  </form>
</div>
