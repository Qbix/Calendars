<?php
/**
 * Clears the waitlist holds that have run out, and offers the places that are free to the people in line.
 * A hold also runs out when somebody looks at the waitlist or books, but without this script nothing happens
 * while nobody does. Run it from cron every few minutes.
 *
 * Usage (from the app): php scripts/Calendars/waitlist.php
 */
date_default_timezone_set('UTC');
ini_set('max_execution_time', 0);

if (!defined('RUNNING_FROM_APP')) {
	die(PHP_EOL . 'this script should be called from application' . PHP_EOL);
}

$offers = Calendars_Waitlist::sweep();
$people = 0;
foreach ($offers as $offered) {
	$people += count($offered);
}
echo count($offers) . " events, " . $people . " people offered a place\n";
