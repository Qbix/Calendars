<?php

/**
 * When somebody books a place, they come off the event's waitlist, and the places they were holding and did not
 * take are offered to the next people in line. An event that needs a minimum of people is confirmed when the booking
 * brings it to the minimum (Calendars_Deal::evaluate). The booking is also counted as demand for the availability and for
 * the provider (Calendars_Provider::countBooking).
 * @event Calendars/event/going {after}
 * @param {array} $params
 * @param {Streams_Stream} $params.stream The event
 * @param {Users_User} $params.user
 * @param {string} $params.going
 */
function Calendars_after_Calendars_event_going($params)
{
	if (Q::ifset($params, 'going', null) !== 'yes') {
		return;
	}
	Calendars_Waitlist::claimed($params['stream'], $params['user']->id);

	// a booking can complete an event that needs a minimum of people
	if (Calendars_Deal::state($params['stream'])) {
		try {
			Calendars_Deal::evaluate($params['stream']);
		} catch (Exception $e) {
			// the booking has been made, and the next booking or the script scripts/Calendars/deals.php decides it
			Q::log('Calendars_after_Calendars_event_going: ' . $e->getMessage());
		}
	}

	// the booking counts as demand for the availability and for the provider, for the directory to rank by.
	// Whoever runs the service, and its staff, booking a place in it are not demand.
	$event = $params['stream'];
	$providerId = Calendars_Alerts::providerOf($event);
	if (!$providerId or $params['user']->id === $providerId or $params['user']->id === $event->publisherId) {
		return;
	}
	// staff and speakers join their own sessions with a role besides the one that every participant has
	if (!empty($params['participant'])) {
		$roles = (array)$params['participant']->getExtra('role', array());
		if (array_diff($roles, array('registered'))) {
			return;
		}
	}
	try {
		$availability = Calendars_Event::getAvailability($event);
		if ($availability) {
			Calendars_Provider::countBooking($availability);
		}
		Calendars_Provider::countBooking(Calendars_Provider::ensure($providerId, $event->publisherId));
	} catch (Exception $e) {
		// a count that could not be written must not undo a booking that has been made
		Q::log('Calendars_after_Calendars_event_going: ' . $e->getMessage());
	}
}
