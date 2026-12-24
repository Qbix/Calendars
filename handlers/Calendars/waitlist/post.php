<?php

/**
 * Join the waitlist of a full event.
 * @class HTTP Calendars waitlist
 * @method POST
 * @param {array} $_REQUEST
 * @param {string} $_REQUEST.publisherId The event's publisher
 * @param {string} $_REQUEST.eventId The last part of the event's stream name
 * @param {integer} [$_REQUEST.seats=1] The places they need, themselves and the related participants they bring
 * @return {array} The slot "waitlist": the status, as the GET handler gives it
 */
function Calendars_waitlist_post($params)
{
	$user = Users::loggedInUser(true);
	$event = Calendars_Waitlist::eventFromRequest(array_merge($_REQUEST, $params), $user);
	Q_Response::setSlot('waitlist', Calendars_Waitlist::join($event, $user->id, Q::ifset($_REQUEST, 'seats', 1)));
}
