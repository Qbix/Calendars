<?php

/**
 * Add an alert: be told when a service is offered within a distance of a place.
 * @class HTTP Calendars alert
 * @method POST
 * @param {array} $_REQUEST
 * @param {double} [$_REQUEST.latitude] Where. Defaults to the user's saved location (Places/user/location)
 * @param {double} [$_REQUEST.longitude]
 * @param {integer} $_REQUEST.meters One of the distances in the Places/nearby/meters config
 * @param {string} [$_REQUEST.interest] The service to watch for, such as "Dog walking". Anything when empty
 * @param {string} [$_REQUEST.label] What to call the place in the list of alerts
 * @return {array} The slot "alerts": array(alerts, meters), as the GET handler gives it
 */
function Calendars_alert_post($params)
{
	$user = Users::loggedInUser(true);
	$r = array_merge($_REQUEST, $params);
	if (!isset($r['latitude']) or !isset($r['longitude'])) {
		$saved = Streams_Stream::fetch($user->id, $user->id, 'Places/user/location');
		if ($saved and $saved->getAttribute('latitude') !== null) {
			$r['latitude'] = $saved->getAttribute('latitude');
			$r['longitude'] = $saved->getAttribute('longitude');
		}
	}
	Calendars_Alerts::addAlert($user->id, $r);
	Q_Response::setSlot('alerts', Calendars_Alerts::alertsSlot($user->id));
}
