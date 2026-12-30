<?php

/**
 * Used to change the "going" status in an event
 *
 * @param {array} $params 
 * @param {string} [$params.publisherId] Required. The id of the event's publisher
 * @param {string} [$params.eventId] Required. The id of the event.
 * @param {string} [$params.going] Required. Can be one of "no", "maybe" or "yes"
 * @param {string} [$params.message] Optional. Saved only if the event has the "askRsvpMessage" attribute.
 * @param {array} [$params.extensions] Optional. What the guest chose for each extension, by name.
 * @param {array} [$params.relatedParticipants] With "yes", the related participants to bring, as a list of
 *  array("publisherId" => ..., "streamName" => ...). Only the user's own streams count. Those not yet paid
 *  for are charged. Saying "yes" again with more of them adds them to a booking already made.
 */
function Calendars_going_post($params)
{
	$r = array_merge($_REQUEST, $params);
	$required = array('going', 'eventId', 'publisherId');
	Q_Valid::requireFields($required, $r, true);
	$publisherId = $r['publisherId'];
	$streamName = 'Calendars/event/'.$r['eventId'];
	$going = $r['going'];
	$values = array('no', 'yes', 'maybe');
	if (!in_array($going, $values)) {
		throw new Q_Exception_WrongValue(array(
			'field' => 'going',
			'range' => 'no, yes or maybe'
		));
	}
	$prefix = 'Calendars/event/';
	if (substr($streamName, 0, strlen($prefix)) !== $prefix) {
		throw new Q_Exception_WrongValue(array(
			'field '=> 'stream name',
			'range' => 'something beginning with Calendars/event/'
		));
	}
	$user = Users::loggedInUser(true);
	$stream = Streams_Stream::fetch($user->id, $publisherId, $streamName, true);
	if (!$stream->testWriteLevel('join')) {
		throw new Users_Exception_NotAuthorized();
	}

	// let every extension refuse the answer before anything is saved
	$extensions = $going === 'no' ? array() : Calendars_Extension::enabled($stream);
	$data = Q::ifset($r, 'extensions', array());
	if (is_string($data)) {
		$data = Q::json_decode($data, true);
	}
	$previous = Calendars_Event::getGoing($stream, $user->id);
	foreach ($extensions as $name => $pair) {
		if (isset($data[$name]) or $going !== $previous) {
			$pair[0]->validateRsvp($stream, $pair[1], $user->id, Q::ifset($data, $name, null), $going);
		}
	}

	// someone who is joining now can be announced together with what they bring
	$options = array();
	if ($going === 'yes' and $previous !== 'yes') {
		$bringing = array();
		foreach ($extensions as $name => $pair) {
			if (isset($data[$name]) and method_exists($pair[0], 'titles')) {
				$bringing = array_merge($bringing, $pair[0]->titles($pair[1], $data[$name]));
			}
		}
		if ($bringing) {
			$options['messageInstructions'] = array('bringing' => implode(', ', $bringing));
		}
	}

	$location = Places_Location::fromStream($stream);
	$endTime = $stream->getAttribute('endTime');
	$text = Q_Text::get("Calendars/content");
	switch ($going) {
		case 'no':
			// user can't leave ended event
			if ($endTime < time()) {
				throw new Exception($text["event"]["ErrorLeaveEndedEvent"]);
			}

			//--check if participated in trips--
			$relatedTrips = $stream->related($user->id, "Travel/trip");
			foreach($relatedTrips[1] as $tripStream){
				$participant = new Streams_Participant();
				$participant->publisherId = $tripStream->publisherId;
				$participant->streamName = $tripStream->name;
				$participant->userId = $user->id;
				$participant->state = "participating";
				if($participant->retrieve() && $participant->getExtra("going") == "yes") {
					throw new Exception('You are taking part in rides to and from "'.Q::ifset($location, "venue", null).'".');
				}
			}
			//----------------------------------

			$participant = Calendars_Event::going($stream, $user->id, 'no');
			break;
		case 'maybe':
			$participant = Calendars_Event::going($stream, $user->id, $going);
			break;
		case 'yes':
			if (isset($r['relatedParticipants']) and is_array($r['relatedParticipants'])) {
				$options['relatedParticipants'] = $r['relatedParticipants'];
			}
			$participant = Calendars_Event::going($stream, $user->id, $going, array("autoCharge" => true) + $options);
			break;
	}

	if ($going !== 'no' and isset($r['message'])) {
		Calendars_Event::setRsvpMessage($stream, $participant, $r['message']);
	}
	foreach ($extensions as $name => $pair) {
		$pair[0]->saveRsvp($stream, $pair[1], $user->id, Q::ifset($data, $name, null), $going,
			!empty($options['messageInstructions']));
	}

	// answering again confirms that a new time or place still suits them
	$row = new Streams_Participant();
	$row->publisherId = $stream->publisherId;
	$row->streamName = $stream->name;
	$row->userId = $user->id;
	if ($row->retrieve() and $row->getExtra('reconfirm')) {
		$row->setExtra('reconfirm', false);
		$row->save();
		$participant = $row;
	}

	Q_Response::setSlot('stream', $stream->exportArray());
	Q_Response::setSlot('participant', $participant->exportArray());
	Q_Response::setSlot('payment', $participant->get('paymentIntent', false));
	Q_Response::setSlot('paid', $participant->get('paid', false));
}
