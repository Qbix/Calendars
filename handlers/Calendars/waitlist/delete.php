<?php

/**
 * Leave the waitlist of an event. A place held for the person goes to the next in line.
 * @class HTTP Calendars waitlist
 * @method DELETE
 * @param {array} $_REQUEST publisherId and eventId, as for POST
 * @return {array} The slot "waitlist"
 */
function Calendars_waitlist_delete($params)
{
	$user = Users::loggedInUser(true);
	$event = Calendars_Waitlist::eventFromRequest(array_merge($_REQUEST, $params), $user);
	if (Calendars_Waitlist::leave($event, $user->id)) {
		Calendars_Waitlist::offer($event);
	}
	Q_Response::setSlot('waitlist', Calendars_Waitlist::status($event, $user->id));
}
