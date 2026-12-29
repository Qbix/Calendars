<?php

/**
 * Change an existing event. Only for its host and admins.
 *
 * @param {array} $params
 * @param {string} $params.publisherId Required.
 * @param {string} $params.streamName Required.
 * @param {string} [$params.localStartDateTime] "Y-m-d H:i" in the event's time zone
 * @param {string} [$params.duration] "hours:minutes"
 * @param {string} [$params.placeId]
 * @param {array|string} [$params.areaSelected]
 * @param {string} [$params.teleconference] A link, or empty to remove it
 * @param {string} [$params.eventUrl]
 * @param {string} [$params.ticketsUrl]
 * @param {integer} [$params.peopleMin]
 * @param {integer} [$params.peopleMax]
 * @param {array} [$params.lockedFields] Sections to lock. Locks cannot be removed.
 */
function Calendars_edit_post($params)
{
	$r = array_merge($_REQUEST, $params);
	Q_Valid::requireFields(array('publisherId', 'streamName'), $r, true);
	$user = Users::loggedInUser(true);
	$event = Calendars_Edit::adminFetch($user->id, $r['publisherId'], $r['streamName']);
	$done = Calendars_Edit::edit($event, $r, $user->id);
	Q_Response::setSlot('changes', $done);
}
