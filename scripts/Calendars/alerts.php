<?php
/**
 * Lists the availabilities that were made before the plugin did it on its own in their provider's category
 * (Calendars/availabilities/{providerId}), and, where an availability has a place, in the Places/interest and
 * Places/nearby streams around it. Run it once after upgrading. It is safe to run again: what is related already
 * is left alone, so followers are not told twice.
 *
 * Usage (from the app): php scripts/Calendars/alerts.php
 */
date_default_timezone_set('UTC');
ini_set('max_execution_time', 0);

if (!defined('RUNNING_FROM_APP')) {
	die(PHP_EOL . 'this script should be called from application' . PHP_EOL);
}

$availabilities = Streams_Stream::select()->where(array(
	'type' => 'Calendars/availability',
	'closedTime' => null
))->ignoreCache()->fetchDbRows();

$listed = 0;
$placed = 0;
$skipped = 0;
foreach ($availabilities as $row) {
	$availability = Streams_Stream::fetch(null, $row->publisherId, $row->name);
	try {
		$result = Calendars_Alerts::relateAvailability($availability);
	} catch (Exception $e) {
		++$skipped;
		echo "skipped " . $row->name . ": " . $e->getMessage() . "\n";
		continue;
	}
	if ($result['provider']) {
		++$listed;
	} else {
		++$skipped;
	}
	if ($result['area']) {
		++$placed;
	}
}
echo count($availabilities) . " availabilities, " . $listed . " in a provider category, "
	. $placed . " with a place, " . $skipped . " skipped\n";
