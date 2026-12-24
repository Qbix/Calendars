<?php

/**
 * The alerts of the logged in user, and the distances they can choose from.
 * @return {array} array(alerts, meters)
 */
function Calendars_alert_response_alerts($params)
{
	$user = Users::loggedInUser(true);
	return Calendars_Alerts::alertsSlot($user->id);
}
