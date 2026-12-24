<?php

/**
 * Join an event online. For a person who booked, this marks them as arrived, the way a check-in does, and says where to
 * go: a link to a meeting held somewhere else, or a room that they have been let into. The person who runs the event
 * opens the room by joining first.
 * @class HTTP Calendars join
 * @method POST
 * @param {array} $_REQUEST
 * @param {string} $_REQUEST.publisherId The event's publisher
 * @param {string} $_REQUEST.eventId The last part of the event's stream name
 * @return {array} The slot "join": array("kind" => "url", "url" => ...) or
 *  array("kind" => "room", "publisherId" => ..., "streamName" => ...)
 * @throws Calendars_Exception_Join If they are not going, attend in person, have not paid, or it is too early or late
 */
function Calendars_join_post($params)
{
	$user = Users::loggedInUser(true);
	$event = Calendars_Waitlist::eventFromRequest(array_merge($_REQUEST, $params), $user);
	Q_Response::setSlot('join', Calendars_Online::join($event, $user->id));
}
