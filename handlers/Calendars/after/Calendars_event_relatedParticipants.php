<?php

/**
 * Kids, pets and others registered for an event take places, so they can bring an event that needs a minimum of
 * people up to it.
 * @event Calendars/event/relatedParticipants {after}
 * @param {array} $params
 * @param {Streams_Stream} $params.event
 */
function Calendars_after_Calendars_event_relatedParticipants($params)
{
	$event = Q::ifset($params, 'event', null);
	if (!$event or !Calendars_Deal::state($event)) {
		return;
	}
	try {
		Calendars_Deal::evaluate($event);
	} catch (Exception $e) {
		Q::log('Calendars_after_Calendars_event_relatedParticipants: ' . $e->getMessage());
	}
}
