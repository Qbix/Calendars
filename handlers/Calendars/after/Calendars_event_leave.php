<?php

/**
 * When somebody leaves an event, the place they held goes to the first people in line on its waitlist.
 * @event Calendars/event/leave {after}
 * @param {array} $params
 * @param {Streams_Stream} $params.stream The event
 * @param {Users_User} $params.user
 */
function Calendars_after_Calendars_event_leave($params)
{
	Calendars_Waitlist::offer($params['stream']);
}
