<?php

/**
 * Act on the rounds of an event.
 * @class HTTP Calendars program
 * @method POST
 * @param {array} $_REQUEST
 * @param {string} $_REQUEST.publisherId The event's publisher
 * @param {string} $_REQUEST.eventId The last part of the event's stream name
 * @param {string} $_REQUEST.action One of:
 *  "start" (for the people who run the event: the plan is in $_REQUEST.plan, see Calendars_Program::plan),
 *  "end", "extend" ($_REQUEST.seconds, negative to shorten; a skip is a change by the time that is left), "replan",
 *  "move" ($_REQUEST.userId, $_REQUEST.index, $_REQUEST.table, empty to take the person out of the round),
 *  "mark" ($_REQUEST.partnerId, $_REQUEST.yes, for anybody who took part) and "matches"
 * @return {array} The slot "program", which is Calendars_Program::status for the person, and for "mark" and
 *  "matches" the slot "result"
 * @throws Calendars_Exception_Program
 */
function Calendars_program_post($params)
{
	$user = Users::loggedInUser(true);
	$r = array_merge($_REQUEST, $params);
	$event = Calendars_Waitlist::eventFromRequest($r, $user);
	$action = Q::ifset($r, 'action', '');
	$result = null;
	switch ($action) {
	case 'start':
		$plan = Q::ifset($r, 'plan', array());
		$plan = is_string($plan) ? Q::json_decode($plan, true) : $plan;
		$status = Calendars_Program::start($event, $user->id, (array)$plan);
		break;
	case 'end':
		$status = Calendars_Program::end($event, $user->id);
		break;
	case 'extend':
		Q_Valid::requireFields(array('seconds'), $r, true);
		$status = Calendars_Program::adjust($event, $user->id, (int)$r['seconds']);
		break;
	case 'replan':
		$status = Calendars_Program::replan($event, $user->id);
		break;
	case 'move':
		Q_Valid::requireFields(array('userId', 'index'), $r, true);
		$table = Q::ifset($r, 'table', null);
		$status = Calendars_Program::move($event, $user->id, $r['userId'], $r['index'],
			($table === null or $table === '') ? null : (int)$table);
		break;
	case 'mark':
		Q_Valid::requireFields(array('partnerId'), $r, true);
		$result = Calendars_Program::mark($event, $user->id, $r['partnerId'], filter_var(Q::ifset($r, 'yes', false), FILTER_VALIDATE_BOOLEAN));
		$status = Calendars_Program::status($event, $user->id);
		break;
	case 'matches':
		$result = array('matches' => Calendars_Program::matches($event, $user->id));
		$status = Calendars_Program::status($event, $user->id);
		break;
	default:
		throw new Q_Exception_WrongValue(array('field' => 'action', 'range' => 'start, end, extend, replan, move, mark or matches'));
	}
	Q_Response::setSlot('program', $status);
	// a slot that was asked for and is not set is an error to the client, so the actions with nothing to report give an empty one
	Q_Response::setSlot('result', $result !== null ? $result : new stdClass());
}
