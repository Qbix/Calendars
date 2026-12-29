<?php
/**
 * Acts on the events that need a minimum of people: confirms the ones that have it, fails the ones whose time to
 * decide has passed without it (which closes them and refunds everyone in full), and closes any failed event that
 * an earlier run did not finish with. A booking confirms an event the moment it reaches its minimum, and a page that
 * is opened decides an event whose time has come, but without this script nothing happens to an event that nobody
 * books or looks at. Run it from cron every few minutes.
 *
 * Usage (from the app): php scripts/Calendars/deals.php
 */
date_default_timezone_set('UTC');
ini_set('max_execution_time', 0);

if (!defined('RUNNING_FROM_APP')) {
	die(PHP_EOL . 'this script should be called from application' . PHP_EOL);
}

$result = Calendars_Deal::sweep();
echo $result['checked'] . " events checked: " . $result['confirmed'] . " confirmed, " . $result['failed'] . " failed and refunded, "
	. $result['proposed'] . " still waiting";
if ($result['late']) {
	echo ", " . $result['late'] . " started under their minimum without a decision (see the log)";
}
if ($result['closed']) {
	echo ", " . $result['closed'] . " failed events closed that an earlier run left open";
}
if ($result['errors']) {
	echo ", " . $result['errors'] . " could not be decided this time (see the log)";
}
echo "\n";
