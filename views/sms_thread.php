<?php
/** @var string $phone @var ?array $thread @var array $messages @var array $props @var bool $optedOut @var ?array $pushed */
$stateLabel = ['active' => 'In sequence', 'replied' => 'Replied', 'stopped' => 'Stopped', 'failed' => 'Failed', 'done' => 'Sequence done'];
$main = $props[0] ?? null;
?>
<h1><?= e(phone_fmt($phone)) ?> <span class="mute small"><a href="/sms">SMS</a></span></h1>

<div class="grid2">
  <div class="card">
    <h2 style="margin-top:0">Conversation</h2>
    <table>
      <?php foreach ($messages as $m): $in = $m['direction'] === 'inbound'; ?>
      <tr>
        <td class="nowrap mute small"><?= e(when($m['created_at'], 'M j g:i a')) ?></td>
        <td><b><?= $in ? 'Seller' : 'Us' ?>:</b> <?= nl2br(e($m['body'])) ?>
          <?php if (!$in): ?><div class="small <?= in_array($m['status'], ['failed', 'error'], true) ? 'status-error' : 'mute' ?>"><?= $m['step'] !== null ? 'Sequence text ' . ((int)$m['step'] + 1) . ' · ' : '' ?><?= e($m['status']) ?><?= $m['error'] ? ' · ' . e($m['error']) : '' ?></div><?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$messages): ?><tr><td class="mute">No texts from Leads with this number yet (older texts are in the SMS app).</td></tr><?php endif; ?>
    </table>
    <?php if ($optedOut): ?>
    <p class="flash err">This number opted out: no more texts.</p>
    <?php else: ?>
    <form method="post" action="/sms/reply" style="margin-top:12px">
      <?= csrf_field() ?><input type="hidden" name="phone" value="<?= e($phone) ?>">
      <textarea name="text" rows="2" maxlength="480" style="width:100%" placeholder="Reply as Home Detroit…"></textarea>
      <p><button>Send text</button> <span class="mute small">Replies you type here: any time if they texted in the last 24 hours, otherwise 9 a.m.–9 p.m. Detroit time.
        Automatic texts: <?= e(\Leads\Sms::windowLabel()) ?>. Sending a reply ends the automatic follow-ups.</span></p>
    </form>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2 style="margin-top:0">Seller</h2>
    <dl class="kv">
      <dt>State</dt><dd><?= $thread ? e($stateLabel[$thread['state']] ?? $thread['state']) . ($thread['stop_reason'] ? ' <span class="mute small">(' . e(str_replace('_', ' ', $thread['stop_reason'])) . ')</span>' : '') : '<span class="mute">not texted from Leads</span>' ?></dd>
      <?php if ($thread && $thread['state'] === 'active'): ?>
      <dt>Next text</dt><dd><?= (int)$thread['step'] + 1 ?> of 4 · <?= e(when($thread['next_at'])) ?></dd>
      <?php endif; ?>
      <?php foreach ($props as $p): ?>
      <dt>Property</dt><dd><a href="/lead?id=<?= urlencode((string)$p['parcel_id']) ?>"><?= e($p['address'] ?: $p['parcel_id']) ?></a>
        <span class="mute small"><?= e(trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? '')) ?: (string)$p['full_name']) ?> · score <?= (int)$p['score'] ?></span></dd>
      <?php endforeach; ?>
      <dt>Podio</dt><dd><?= $pushed ? '<a class="chip okc" href="' . e((string)($pushed['seller_url'] ?? $pushed['url'] ?? '#')) . '" target="_blank" rel="noopener">In Podio</a>'
        : '<a class="btn" href="/podio/new?phone=' . e($phone) . ($main ? '&amp;pid=' . urlencode((string)$main['parcel_id']) : '') . '">New Podio Seller</a>' ?></dd>
    </dl>
    <?php if ($thread && $thread['state'] === 'active'): ?>
    <form method="post" action="/sms/stop" class="filters" style="margin-top:10px">
      <?= csrf_field() ?><input type="hidden" name="phone" value="<?= e($phone) ?>">
      <button class="secondary">Stop follow-ups</button>
      <label class="small"><input type="checkbox" name="optout" value="1"> and add to the opt-out list</label>
    </form>
    <?php endif; ?>
    <?php if ($thread || $messages): ?>
    <h2>Delete conversation</h2>
    <form method="post" action="/sms/delete" onsubmit="return confirm('Delete the whole conversation with <?= e(phone_fmt($phone)) ?>? This cannot be undone.')">
      <?= csrf_field() ?><input type="hidden" name="phone" value="<?= e($phone) ?>">
      <p class="mute small">Removes every text in and out, the conversation, its webhooks and the “Text from” notes on the lead.
        The opt-out list is never touched.</p>
      <p><label class="small"><input type="checkbox" name="podio" value="1"> Also remove the Podio push record (billing count; the items stay in Podio)</label><br>
        <label class="small"><input type="checkbox" name="again" value="1"> Also allow texting this number again (removes it from campaigns)</label></p>
      <p><button class="secondary">Delete conversation</button></p>
    </form>
    <?php endif; ?>
  </div>
</div>
