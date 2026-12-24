<?php
/**
 * Keep the Games door scan from making someone a participant of a Calendars event they have not booked.
 * Games_Event::checkin() joins the scanner to the host stream. On an event that is a booking, and for a paid
 * one a payment, so the scan records the arrival only. Someone who already participates in the event is
 * left to the join, which changes nothing for them.
 * @event Games/checkin/join {after}
 * @param {array} $params
 * @param {Streams_Stream} $params.hostStream
 * @param {string} $params.userId Who scanned
 * @param {boolean} &$result Set to false to skip the join
 */
function Calendars_after_Games_checkin_join(&$params, &$result)
{
	$event = Q::ifset($params, 'hostStream', null);
	if (!$event or $event->type !== 'Calendars/event') {
		return;
	}
	$participant = new Streams_Participant();
	$participant->publisherId = $event->publisherId;
	$participant->streamName = $event->name;
	$participant->userId = Q::ifset($params, 'userId', null);
	if (!$participant->retrieve(null, false, array('ignoreCache' => true))
	or $participant->state !== 'participating') {
		$result = false;
	}
}
