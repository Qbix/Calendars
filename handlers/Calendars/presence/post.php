<?php

/**
 * Presence actions of the logged in user at an online event.
 * @param {array} $_REQUEST publisherId, eventId and action:
 *  "beat" ($_REQUEST.sample is JSON of covered, face, attention, match and streak), "joined" and "left" for the person,
 *  "configure" ($_REQUEST.track as a list and $_REQUEST.hostSees) for the people who run the event, and
 *  "verify" ($_REQUEST.receipt as JSON and $_REQUEST.signature) for anybody
 * @return {void} Slots: presence is the status, result is the answer of verify
 */
function Calendars_presence_post($params)
{
	$request = array_merge($_REQUEST, $params);
	$user = Users::loggedInUser(true);
	$event = Calendars_Waitlist::eventFromRequest($request, $user);
	$action = Q::ifset($request, 'action', 'beat');
	$result = new stdClass();
	switch ($action) {
	case 'beat':
		$sample = isset($request['sample']) ? json_decode($request['sample'], true) : array();
		Calendars_Presence::beat($event, $user->id, is_array($sample) ? $sample : array());
		break;
	case 'joined':
		Calendars_Presence::joined($event, $user->id);
		break;
	case 'left':
		Calendars_Presence::left($event, $user->id);
		break;
	case 'configure':
		$track = isset($request['track']) ? (is_array($request['track']) ? $request['track'] : json_decode($request['track'], true)) : array();
		Calendars_Presence::configure($event, $user->id, array('track' => (array)$track, 'hostSees' => Q::ifset($request, 'hostSees', 'both')));
		break;
	case 'verify':
		$receipt = isset($request['receipt']) ? json_decode($request['receipt'], true) : null;
		$result = array('valid' => Calendars_Presence::verify($receipt, (string)Q::ifset($request, 'signature', '')));
		break;
	default:
		throw new Q_Exception_WrongValue(array('field' => 'action', 'range' => 'beat, joined, left, configure or verify'));
	}
	Q_Response::setSlot('presence', Calendars_Presence::status($event, $user->id));
	Q_Response::setSlot('result', $result);
}
