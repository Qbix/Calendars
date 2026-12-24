<?php

/**
 * What the logged in user may see of the presence record of an online event: their own figures, and for the people who
 * run the event the lists and totals that the settings allow (see Calendars_Presence).
 * @param {array} $_REQUEST publisherId and eventId
 * @return {array} See Calendars_Presence::status
 */
function Calendars_presence_response_presence($params)
{
	$user = Users::loggedInUser();
	$event = Calendars_Waitlist::eventFromRequest(array_merge($_REQUEST, $params), $user);
	return Calendars_Presence::status($event, $user ? $user->id : null);
}
