<?php

/**
 * What the logged in user may know about the waitlist of an event: whether it is full, their place in line,
 * how many are waiting, and whether a place is being held for them. Clears holds that have run out first,
 * so that the answer is current.
 * @param {array} $_REQUEST publisherId and eventId, as for POST
 * @return {array} See Calendars_Waitlist::status
 */
function Calendars_waitlist_response_waitlist($params)
{
	$user = Users::loggedInUser();
	$event = Calendars_Waitlist::eventFromRequest(array_merge($_REQUEST, $params), $user);
	if (Calendars_Waitlist::stream($event)) {
		Calendars_Waitlist::offer($event);
	}
	return Calendars_Waitlist::status($event, $user ? $user->id : null);
}
