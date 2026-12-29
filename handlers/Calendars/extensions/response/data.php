<?php

/**
 * The extensions of an event, as the logged-in user may see them.
 * @param {array} $_REQUEST
 * @param {string} $_REQUEST.publisherId
 * @param {string} $_REQUEST.streamName
 */
function Calendars_extensions_response_data()
{
	Q_Valid::requireFields(array('publisherId', 'streamName'), $_REQUEST, true);
	$user = Users::loggedInUser();
	$userId = $user ? $user->id : '';
	$event = Streams_Stream::fetch($userId, $_REQUEST['publisherId'], $_REQUEST['streamName'], true);
	if (!Q::startsWith($event->name, 'Calendars/event/') or !$event->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}
	$isAdmin = $user ? Calendars_Edit::isAdmin($event, $userId) : false;
	$showPeople = $event->testReadLevel('participants');
	$enabled = array();
	foreach (Calendars_Extension::enabled($event) as $name => $pair) {
		$data = $pair[0]->data($event, $pair[1], $userId, $isAdmin);
		if (!$showPeople) {
			foreach (Q::ifset($data, 'items', array()) as $i => $item) {
				$data['items'][$i]['claims'] = array();
			}
			unset($data['people']);
		}
		$enabled[$name] = $data;
	}
	$notifyCount = 0;
	if ($isAdmin) {
		foreach (Calendars_Edit::participants($event) as $row) {
			if ($row->userId !== $userId and $row->subscribed === 'yes') {
				++$notifyCount;
			}
		}
	}
	$participant = $user ? $event->participant() : null;
	return array(
		// someone who has left keeps their old answer in "extra"
		'going' => ($participant and $participant->state === 'participating')
			? $participant->getExtra('going', 'no') : 'no',
		'notifyCount' => $notifyCount,
		'available' => $isAdmin ? array_keys(Calendars_Extension::available()) : array(),
		'enabled' => (object)$enabled,
		'isAdmin' => $isAdmin
	);
}
