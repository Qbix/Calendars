<?php

/**
 * The presence of a person as a WebVTT file of timed metadata, to go with a recording. Of the logged in user, or for a person
 * who runs the event, of the person in $_REQUEST.userId
 * @param {array} $_REQUEST publisherId, eventId, optionally userId and startAt (the time the recording started, which
 *  defaults to the start of the event)
 * @return {string}
 */
function Calendars_presence_response_vtt($params)
{
	$request = array_merge($_REQUEST, $params);
	$user = Users::loggedInUser(true);
	$event = Calendars_Waitlist::eventFromRequest($request, $user);
	$userId = Q::ifset($request, 'userId', $user->id);
	if ($userId !== $user->id) {
		Calendars_Presence::requireHost($event, $user->id);
	}
	$startAt = isset($request['startAt']) ? (int)$request['startAt'] : (int)$event->getAttribute('startTime');
	return Calendars_Presence::vtt(Calendars_Presence::record(Calendars_Presence::stream($event, $userId, false)), $startAt);
}
