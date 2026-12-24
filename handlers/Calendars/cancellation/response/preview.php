<?php

/**
 * What cancelling an event would return to the logged-in user, so the page can say so before they confirm.
 * With no cancellation schedule configured the refund is everything paid and "fee" is 0.
 *
 * @param {string} $_REQUEST.publisherId The event's publisher
 * @param {string} $_REQUEST.eventId The id of the event
 * @return {array} "paid", "refund", "fee", "percent" and "scheduled", as Calendars_Event::cancellationPreview gives them
 */
function Calendars_cancellation_response_preview($params)
{
	$r = array_merge($_REQUEST, $params);
	Q_Valid::requireFields(array('publisherId', 'eventId'), $r, true);
	$user = Users::loggedInUser(true);
	$event = Streams_Stream::fetch($user->id, $r['publisherId'], 'Calendars/event/' . $r['eventId'], true);
	return Calendars_Event::cancellationPreview($event, $user->id);
}
