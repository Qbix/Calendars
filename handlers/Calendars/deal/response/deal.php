<?php

/**
 * Where the deal of an event stands: whether it needs a minimum of people, how many have booked, how many are
 * missing, when it is decided, and whether it has been confirmed or has failed. Decides it first if its time
 * has come, so that the answer is current.
 * @param {array} $_REQUEST publisherId and eventId
 * @return {array} See Calendars_Deal::status, or array("state" => null) for an event that is not a deal
 */
function Calendars_deal_response_deal($params)
{
	$user = Users::loggedInUser();
	$event = Calendars_Waitlist::eventFromRequest(array_merge($_REQUEST, $params), $user);
	if (!Calendars_Deal::state($event)) {
		return array('state' => null);
	}
	Calendars_Deal::evaluate($event);
	$fresh = Calendars_Deal::fresh($event) ?: $event;
	$status = Calendars_Deal::status($fresh);
	$status['going'] = false;
	if ($user) {
		$participant = new Streams_Participant();
		$participant->publisherId = $event->publisherId;
		$participant->streamName = $event->name;
		$participant->userId = $user->id;
		$status['going'] = $participant->retrieve(null, false, array('ignoreCache' => true))
			&& $participant->state === 'participating' && $participant->getExtra('going') === 'yes';
	}
	return $status;
}
