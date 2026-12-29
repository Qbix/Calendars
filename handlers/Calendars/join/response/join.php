<?php

/**
 * Where the logged in user stands with the online part of an event: whether the event has one, how they attend,
 * whether they can join now, and if not why not, and when they can.
 * @param {array} $_REQUEST publisherId and eventId
 * @return {array} See Calendars_Online::status
 */
function Calendars_join_response_join($params)
{
	$user = Users::loggedInUser();
	$event = Calendars_Waitlist::eventFromRequest(array_merge($_REQUEST, $params), $user);
	$status = Calendars_Online::status($event, $user ? $user->id : null);
	$status['now'] = time();
	$status['reasonText'] = $status['reason'] ? Calendars_Online::reasonText($status['reason']) : null;
	return $status;
}
