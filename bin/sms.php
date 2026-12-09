<?php
declare(strict_types=1);

/*
 * Optional since v1.15.1 (the always-on sender, /sms/worker, does this). SMS sender, every minute (Plesk: Scheduled Tasks > "Run a PHP script" leads.4-return.com\bin\sms.php,
 * cron-style schedule "* * * * *"). Sends the due texts with the SMS page's random pause between texts
 * (5-35 s by default, the SMS app's rhythm), so about 3 a minute. Same rules as the cron's sms_send step:
 * sending switch, window, daily cap; a lock keeps the two from overlapping.
 * Optional argument: time budget in seconds (default 55).
 */

require dirname(__DIR__) . '/bootstrap.php';

$budget = isset($argv[1]) ? max(10, (int)$argv[1]) : 55;
echo \Leads\Sms::dispatch(microtime(true) + $budget), PHP_EOL;
