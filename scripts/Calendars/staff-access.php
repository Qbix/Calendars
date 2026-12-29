<?php
/**
 * Gives the labels in Calendars/events/staffAccess (staff, organizers and matchmakers by default) their access
 * on events that were created before the plugin did this on its own. New events get it when they are created,
 * through Calendars_Event::grantStaffAccess(). It is safe to run any number of times: an event whose rows are
 * already there, at the level or above, is left alone, and nothing is lowered.
 *
 * Usage (from the app): php scripts/Calendars/staff-access.php
 */
date_default_timezone_set('UTC');
ini_set('max_execution_time', 0);

if (!defined('RUNNING_FROM_APP')) {
	die(PHP_EOL . 'this script should be called from application' . PHP_EOL);
}

$events = Streams_Stream::select()->where(array(
	'type' => 'Calendars/event',
	'closedTime' => null
))->fetchDbRows();

$touched = 0;
$rows = 0;
foreach ($events as $event) {
	$changed = Calendars_Event::grantStaffAccess($event);
	if ($changed) {
		++$touched;
		$rows += $changed;
	}
}
echo count($events) . " events, " . $touched . " changed, " . $rows . " access rows added or raised\n";
