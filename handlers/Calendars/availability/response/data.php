<?php
function Calendars_availability_response_data($params) {
	$availabilityStreamName = Q::ifset($params, 'availability', 'streamName', Communities::requestedId($params, 'streamName'));
	$availabilityPublisherId = Q::ifset($params, 'availability', 'publisherId', Communities::requestedId($params, 'publisherId'));

	// get available slots from availability stream
	$availabilityStream = Streams_Stream::fetch(null, $availabilityPublisherId, $availabilityStreamName);
	if (!$availabilityStream) {
		throw new Exception("Calendars/availability stream not found");
	}
	$availableSlots = $availabilityStream->getAttribute('timeSlots');

	// minus time slots of events where max people reached
	$eventsByStart = array();
	$related = Streams_RelatedTo::select()->where(array(
		'toPublisherId' => $availabilityStream->publisherId,
		'toStreamName' => $availabilityStream->name,
		'type' => 'Calendars/event',
		'weight >' => time()
	))->fetchDbRows();
	foreach ($related as $item) {
		$extra = Q::json_decode($item->extra);
		$usedTimeSlot = Q::ifset($extra, 'timeSlots', null);
		if (!$usedTimeSlot) {
			continue;
		}

		$eventStream = Streams_Stream::fetch(null, $item->fromPublisherId, $item->fromStreamName);
		$eventsByStart[(int)$item->weight] = $eventStream;
		// the places taken, which include the related participants customers registered, and on a drop-off not the customers
		$participated = Calendars_Event::seatsTaken($eventStream);

		// and the places held for people the waitlist offered one to
		$participated += Calendars_Waitlist::seatsHeld($eventStream);

		if ($participated >= $eventStream->getAttribute("peopleMax")) {
			// remove used slot from available slots
			foreach ($availableSlots as $day => $timeSlots) {
				foreach ($timeSlots as $index => $timeSlot) {
					if ($timeSlot === Q::ifset($usedTimeSlot, $day, null)) {
						array_splice($availableSlots[$day], $index, 1);
					}
				}

			}
		}
	}

	// an event that needs a minimum of people takes no booking once it has failed or its time to decide has passed,
	// and neither does a time that has no event yet and is already past it
	$dealEvents = array_filter($eventsByStart, function ($event) {
		return $event and Calendars_Deal::state($event);
	});
	if ($dealEvents or Calendars_Deal::settingsOf($availabilityStream)) {
		$location = $availabilityStream->getAttribute('location');
		$locationStream = $location ? Places_Location::stream(null, Users::communityId(), $location['placeId']) : null;
		$timezone = $availabilityStream->getAttribute('timezone');
		foreach ($availableSlots as $day => $timeSlots) {
			$kept = array();
			foreach ($timeSlots as $timeSlot) {
				$nearest = Calendars_Event::getNearestDate(array($day => array($timeSlot)), $locationStream, $timezone);
				$event = $nearest ? Q::ifset($eventsByStart, $nearest[0], null) : null;
				if ($event and Calendars_Deal::state($event)) {
					$status = Calendars_Deal::status($event);
					$open = $status['open'];
				} else {
					$open = !$nearest || Calendars_Deal::slotOpen($availabilityStream, $nearest[0]);
				}
				if ($open) {
					$kept[] = $timeSlot;
				}
			}
			$availableSlots[$day] = $kept;
		}
	}

	return @compact("availableSlots");
}
