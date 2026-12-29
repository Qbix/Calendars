<?php

/**
 * Calendars 0.5.7: let people who RSVP act on the event.
 *
 * The role given on RSVP was renamed from "attendee" to "registered" by editing
 * the 0.5.2 script. Installs which had already run 0.5.2 never got the access
 * row for "registered", so guests had no permissions on events they attend.
 */
function Calendars_0_5_7_Streams()
{
	$access = new Streams_Access();
	$access->publisherId = "";
	$access->streamName = "Calendars/event*";
	$access->ofParticipantRole = "registered";
	if ($access->retrieve()) {
		$access->addPermission("Places/location");
		$access->addPermission("Media/livestream");
	} else {
		$access->permissions = '["Places/location", "Media/livestream"]';
	}
	$access->readLevel = 40;
	$access->writeLevel = 23;
	$access->save(true);
}

Calendars_0_5_7_Streams();
