<?php

/**
 * The signed receipt of the logged in user at an event, or for a person who runs the event, of the person in $_REQUEST.userId
 * @param {array} $_REQUEST publisherId, eventId and optionally userId
 * @return {array} receipt and signature
 */
function Calendars_presence_response_receipt($params)
{
	$request = array_merge($_REQUEST, $params);
	$user = Users::loggedInUser(true);
	$event = Calendars_Waitlist::eventFromRequest($request, $user);
	$userId = Q::ifset($request, 'userId', $user->id);
	if ($userId !== $user->id) {
		Calendars_Presence::requireHost($event, $user->id);
	}
	return Calendars_Presence::receipt($event, $userId);
}
