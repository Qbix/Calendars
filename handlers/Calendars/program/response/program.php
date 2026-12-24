<?php

/**
 * Where the logged in user stands in the rounds of an event: whether there is a program, its timeline, the tables the person
 * sits at and with whom, and for the people who run the event the tables and how many sit at each.
 * @param {array} $_REQUEST publisherId and eventId
 * @return {array} See Calendars_Program::status
 */
function Calendars_program_response_program($params)
{
	$user = Users::loggedInUser();
	$event = Calendars_Waitlist::eventFromRequest(array_merge($_REQUEST, $params), $user);
	return Calendars_Program::status($event, $user ? $user->id : null);
}
