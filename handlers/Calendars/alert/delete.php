<?php

/**
 * Remove an alert.
 * @class HTTP Calendars alert
 * @method DELETE
 * @param {array} $_REQUEST
 * @param {string} $_REQUEST.streamName The alert's stream name, as the list gives it
 * @return {array} The slot "alerts"
 */
function Calendars_alert_delete($params)
{
	$user = Users::loggedInUser(true);
	$r = array_merge($_REQUEST, $params);
	Q_Valid::requireFields(array('streamName'), $r, true);
	Calendars_Alerts::removeAlert($user->id, $r['streamName']);
	Q_Response::setSlot('alerts', Calendars_Alerts::alertsSlot($user->id));
}
