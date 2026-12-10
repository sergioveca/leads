<?php $u = \Leads\Auth::user(); $flash = \Leads\View::flash(); $here = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH); ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(($__title ? $__title . ' · ' : '') . 'Leads · 4Return') ?></title>
<link rel="stylesheet" href="/assets/app.css?v=<?= e(LEADS_VERSION) ?>">
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<?php if ($u): ?>
<header class="top">
  <a class="brand" href="/"><span class="logo">4R</span> Leads</a>
  <nav>
    <a href="/" class="<?= $here === '/' ? 'on' : '' ?>">Dashboard</a>
    <a href="/leads" class="<?= str_starts_with((string)$here, '/lead') ? 'on' : '' ?>">Leads</a>
    <a href="/lists" class="<?= str_starts_with((string)$here, '/lists') ? 'on' : '' ?>">Lists</a>
    <a href="/campaigns" class="<?= str_starts_with((string)$here, '/campaign') ? 'on' : '' ?>">Campaigns</a>
    <?php if ($u['role'] === 'admin'): $smsUnread = (static function () { try { return \Leads\Workspace::unread(); } catch (\Throwable) { return 0; } })(); ?><a href="/sms" class="<?= str_starts_with((string)$here, '/sms') ? 'on' : '' ?>">SMS<?= $smsUnread ? ' <span class="chip okc">' . $smsUnread . '</span>' : '' ?></a><?php endif; ?>
    <?php if ($u['role'] === 'admin'): ?><a href="/tracerfy" class="<?= str_starts_with((string)$here, '/tracerfy') ? 'on' : '' ?>">Skiptrace</a><?php endif; ?>
    <?php if ($u['role'] === 'admin'): ?><a href="/reports" class="<?= str_starts_with((string)$here, '/reports') ? 'on' : '' ?>">Reports</a><?php endif; ?>
    <?php if ($u['role'] === 'admin'): ?><a href="/admin" class="<?= str_starts_with((string)$here, '/admin') ? 'on' : '' ?>">Admin</a><?php endif; ?>
  </nav>
  <?php if ($u['role'] === 'admin' && !\Leads\Workspace::texts()): ?>
  <span class="small mute" style="margin-left:auto;margin-right:12px" title="This client has no texting in Leads yet (its own number, window and planner come next)">● Texting not set up</span>
  <?php elseif ($u['role'] === 'admin'): $autoOn = (static function () { try { return \Leads\Workspace::autoOn(); } catch (\Throwable) { return false; } })(); $wsName = \Leads\Workspace::get(\Leads\Workspace::current())['name']; ?>
  <form method="post" action="/sms/auto" class="autosw" style="margin-left:auto;margin-right:12px;display:flex;align-items:center;gap:6px"
        onsubmit="return confirm(<?= e(json_encode($autoOn ? "Pause auto mode for $wsName? Texting and the planner stop within a minute; queued texts wait." : "Start auto mode for $wsName? Texting (in the sending window) and the planner resume.")) ?>)"><?= csrf_field() ?>
    <input type="hidden" name="back" value="<?= e((string)($_SERVER['REQUEST_URI'] ?? '/')) ?>">
    <input type="hidden" name="do" value="<?= $autoOn ? 'pause' : 'play' ?>">
    <span class="small" title="<?= e('Auto mode = automatic texting + the SMS planner, for ' . $wsName) ?>"><?= $autoOn ? '<span style="color:#1a7f37">● Auto on</span>' : '<span style="color:#b42318">● Auto paused</span>' ?></span>
    <button title="<?= $autoOn ? 'Pause automatic texting and the planner' : 'Start automatic texting and the planner' ?>"
            style="min-width:44px;font-size:16px;line-height:1;padding:6px 10px;<?= $autoOn ? '' : 'background:#1a7f37;color:#fff;border-color:#1a7f37' ?>"><?= $autoOn ? '⏸' : '▶' ?></button>
  </form>
  <?php endif; ?>
  <?php $wsAll = \Leads\Workspace::all(); if (count($wsAll) > 1): $wsNow = \Leads\Workspace::current(); ?>
  <form method="post" action="/workspace" class="ws" style="<?= $u['role'] === 'admin' ? '' : 'margin-left:auto;' ?>margin-right:12px"><?= csrf_field() ?>
    <input type="hidden" name="back" value="<?= e((string)$here) ?>">
    <select name="ws" onchange="this.form.submit()" title="Workspace: leads, lists and campaigns of one client market" style="font-weight:600">
      <?php foreach ($wsAll as $w): ?><option value="<?= (int)$w['id'] ?>" <?= $w['id'] === $wsNow ? 'selected' : '' ?>><?= e($w['name']) ?></option><?php endforeach; ?>
    </select></form>
  <?php endif; ?>
  <form method="post" action="/logout" class="who"><?= csrf_field() ?><span><?= e($u['email']) ?><?= $u['client_name'] ? ' · ' . e($u['client_name']) : '' ?></span><button class="link">Sign out</button></form>
</header>
<?php endif; ?>
<main class="<?= $u ? '' : 'narrow' ?>">
<?php if ($flash): ?><div class="flash <?= e($flash['kind']) ?>"><?= e($flash['msg']) ?></div><?php endif; ?>
<?= $__content ?>
</main>
<footer class="foot">Leads v<?= e(LEADS_VERSION) ?> · Public records: <?= e(\Leads\Workspace::sources()) ?> · Contact data: DealMachine · Calls only 9 a.m.–9 p.m. ET, never to DNC or opted-out numbers.</footer>
</body>
</html>
