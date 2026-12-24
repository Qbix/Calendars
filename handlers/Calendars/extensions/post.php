<?php

/**
 * Change an event's extensions.
 * @param {array} $params
 * @param {string} $params.publisherId
 * @param {string} $params.streamName
 * @param {string} $params.name The extension, e.g. "Calendars/bring"
 * @param {string} $params.action "enable", "update" or "disable" for the host
 *   and admins; "addItem" or "contribute" for guests
 */
function Calendars_extensions_post($params)
{
	$r = array_merge($_REQUEST, $params);
	Q_Valid::requireFields(array('publisherId', 'streamName', 'name', 'action'), $r, true);
	$user = Users::loggedInUser(true);
	$action = $r['action'];
	$extension = Calendars_Extension::get($r['name']);

	if (in_array($action, array('enable', 'update', 'disable'))) {
		$event = Calendars_Edit::adminFetch($user->id, $r['publisherId'], $r['streamName']);
		if ((int)$event->getAttribute('startTime') <= time()) {
			throw new Q_Exception_BadValue(array(
				'internal' => 'event', 'problem' => 'it has already started'
			));
		}
		if ($action === 'disable') {
			$extension->disable($event, $user->id);
		} else {
			$extension->$action($event, Q::ifset($r, 'settings', array()), $user->id);
		}
	} else {
		$event = Streams_Stream::fetch($user->id, $r['publisherId'], $r['streamName'], true);
		if (!Q::startsWith($event->name, 'Calendars/event/') or !$event->testWriteLevel('join')) {
			throw new Users_Exception_NotAuthorized();
		}
		if ($action === 'addItem' and $extension instanceof Calendars_Bring) {
			$going = Calendars_Event::getGoing($event, $user->id);
			if ($going !== 'yes' and $going !== 'maybe') {
				throw new Q_Exception(Calendars_Extension::text('RsvpFirst'));
			}
			$extension->addItem($event, $user->id, Q::ifset($r, 'title', ''));
		} else if ($action === 'contribute' and $extension instanceof Calendars_Fundraise) {
			$extension->contribute($event, $user->id, Q::ifset($r, 'amount', 0));
		} else {
			throw new Q_Exception_WrongValue(array('field' => 'action', 'range' => 'a known action'));
		}
	}
	Q_Response::setSlot('result', true);
}
