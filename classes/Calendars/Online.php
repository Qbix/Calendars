<?php

/**
 * Online and hybrid events. An availability, and the events made from it, can be held in person, online, or both.
 *
 * The mode follows from what the availability has: a location and no online part is "inPerson", an online part and
 * no location is "online", and both is "hybrid". The online part is the attribute `teleconference` (true, or "true"
 * as the editor saves it), with an optional `teleconferenceUrl` for a meeting held somewhere else, such as Zoom.
 * When there is no link, the online part is a Media/webrtc room of this platform.
 *
 * On a hybrid event each person chooses how they come when they book: "inPerson" or "online". The choice is the
 * participant's extra `attend`, so it is a property of the booking and can differ between two people at one event.
 * It can also price differently, through the `mode` rule of the app's pricing (see CalendarsApp_Pricing). A person who
 * attends online does not scan a QR code: pressing "Join online" marks them as arrived, the same as a check-in does.
 *
 * A person can join from `Calendars.online.joinOpensMinutes` before the start until the end, if they are going,
 * attend online, and have paid in full (or the event is free). Staff, the provider and administrators can join from
 * `Calendars.online.hostOpensMinutes` before the start, and are the ones who open the room: a room is created when
 * the first of them joins, and so is hosted by them. A link to another service is given only to people who may join,
 * but it is stored in an attribute that anyone who can read the event can read, so it is not a secret.
 *
 * @class Calendars_Online
 */
class Calendars_Online
{
	const IN_PERSON = 'inPerson';
	const ONLINE = 'online';
	const HYBRID = 'hybrid';

	/**
	 * The event attribute that has the mode
	 */
	const MODE = 'mode';

	/**
	 * The key in a participant's extra that says how they attend: "inPerson" or "online"
	 */
	const ATTEND = 'attend';

	/**
	 * The key in a participant's extra that has the time they first joined online
	 */
	const JOINED = 'joinedOnline';

	/**
	 * The relation type of the room under the event
	 */
	const ROOM_RELATION = 'Calendars/event/webrtc';

	/**
	 * How people said they would attend during this request, by "userId|publisherId/streamName" of the event
	 * ("*" for an event that is not made yet). The price of a booking is worked out before the participant row
	 * has been saved, and this is where the pricing finds the choice in the meantime.
	 * @property $requested
	 * @type array
	 * @static
	 */
	static $requested = array();

	/**
	 * Whether a value, as an availability or an event keeps it, says that there is an online part
	 * @method isOn
	 * @static
	 * @param {mixed} $value true or "true" on an availability; a link, "online" or true on an event
	 * @return {boolean}
	 */
	static function isOn($value)
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) or is_float($value)) {
			return $value != 0;
		}
		if (!is_string($value)) {
			return false;
		}
		$value = strtolower(trim($value));
		return $value !== '' and !in_array($value, array('false', '0', 'no', 'off', 'null'), true);
	}

	/**
	 * The link to a meeting held somewhere else, if the availability or the event has one
	 * @method url
	 * @static
	 * @param {Streams_Stream} $stream An availability or an event
	 * @return {string|null}
	 */
	static function url($stream)
	{
		$value = $stream->type === 'Calendars/availability'
			? $stream->getAttribute('teleconferenceUrl')
			: $stream->getAttribute('teleconference');
		if (is_string($value) and preg_match('#^https?://\S+$#i', trim($value))) {
			return trim($value);
		}
		return null;
	}

	/**
	 * Whether an availability or an event has a place where people gather
	 * @method hasPlace
	 * @static
	 * @param {Streams_Stream} $stream An availability or an event
	 * @return {boolean}
	 */
	static function hasPlace($stream)
	{
		if ($stream->type === 'Calendars/availability') {
			$location = $stream->getAttribute('location');
			return !empty($location['placeId']) or !empty($location['venue'])
				or (isset($location['latitude']) and isset($location['longitude']));
		}
		if ((string)$stream->getAttribute('venue') !== '') {
			return true;
		}
		return !empty($stream->location) and $stream->location !== 'null';
	}

	/**
	 * Clean up a mode that came from a form
	 * @method normalizeMode
	 * @static
	 * @param {mixed} $value "inPerson", "online" or "hybrid" ("both" is taken as "hybrid")
	 * @return {string|null} null if it is none of them
	 */
	static function normalizeMode($value)
	{
		if (!is_string($value)) {
			return null;
		}
		$value = strtolower(str_replace(array('_', '-', ' '), '', $value));
		$modes = array(
			'inperson' => self::IN_PERSON,
			'online' => self::ONLINE,
			'hybrid' => self::HYBRID,
			'both' => self::HYBRID
		);
		return isset($modes[$value]) ? $modes[$value] : null;
	}

	/**
	 * How an availability or an event is held. An event has the mode it was made with; for an older event, or
	 * an availability, it follows from the place and the online part.
	 * @method modeOf
	 * @static
	 * @param {Streams_Stream} $stream An availability or an event
	 * @return {string} "inPerson", "online" or "hybrid"
	 */
	static function modeOf($stream)
	{
		$set = self::normalizeMode($stream->getAttribute(self::MODE));
		if ($set) {
			return $set;
		}
		$online = self::isOn($stream->getAttribute('teleconference'));
		$place = self::hasPlace($stream);
		if ($online and $place) {
			return self::HYBRID;
		}
		return $online ? self::ONLINE : self::IN_PERSON;
	}

	/**
	 * How a person can attend: one of these for each, according to the mode
	 * @method offered
	 * @static
	 * @param {Streams_Stream} $stream An availability or an event
	 * @return {array} A list of "inPerson" and "online"
	 */
	static function offered($stream)
	{
		switch (self::modeOf($stream)) {
		case self::ONLINE:
			return array(self::ONLINE);
		case self::HYBRID:
			return array(self::IN_PERSON, self::ONLINE);
		}
		return array(self::IN_PERSON);
	}

	/**
	 * Clean up how somebody said they would attend
	 * @method normalizeAttend
	 * @static
	 * @param {mixed} $value
	 * @return {string|null} "inPerson", "online", or null when it is neither
	 */
	static function normalizeAttend($value)
	{
		if (!is_string($value)) {
			return null;
		}
		$value = strtolower(str_replace(array('_', '-', ' '), '', $value));
		if ($value === 'online') {
			return self::ONLINE;
		}
		if ($value === 'inperson') {
			return self::IN_PERSON;
		}
		return null;
	}

	/**
	 * How a person will attend, from what they asked for and what the event offers
	 * @method chooseAttend
	 * @static
	 * @param {Streams_Stream} $stream An availability or an event
	 * @param {string} [$requested] "inPerson" or "online". Without it, the only way there is, or in person.
	 * @return {string}
	 * @throws Q_Exception_WrongValue If it asks for a way that the event does not offer
	 */
	static function chooseAttend($stream, $requested = null)
	{
		$offered = self::offered($stream);
		if ($requested !== null and $requested !== '') {
			$attend = self::normalizeAttend($requested);
			if (!$attend or !in_array($attend, $offered, true)) {
				throw new Q_Exception_WrongValue(array(
					'field' => 'attend',
					'range' => implode(' or ', $offered)
				));
			}
			return $attend;
		}
		return in_array(self::IN_PERSON, $offered, true) ? self::IN_PERSON : self::ONLINE;
	}

	/**
	 * Note how a person said they would attend, for the pricing that is worked out before their booking is saved
	 * @method request
	 * @static
	 * @param {Streams_Stream|null} $event The event, or null for one that is not made yet
	 * @param {string} $userId
	 * @param {string|null} $attend
	 */
	static function request($event, $userId, $attend)
	{
		$key = $userId . '|' . ($event ? $event->publisherId . '/' . $event->name : '*');
		if ($attend) {
			self::$requested[$key] = $attend;
		} else {
			unset(self::$requested[$key]);
		}
	}

	/**
	 * How a person attends an event: what they said in this request, else what their booking says, else the way
	 * that the event offers if it has only one
	 * @method attendOf
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {string|null}
	 */
	static function attendOf($event, $userId)
	{
		$key = $userId . '|' . $event->publisherId . '/' . $event->name;
		if (isset(self::$requested[$key])) {
			return self::$requested[$key];
		}
		if ($userId) {
			$participant = new Streams_Participant();
			$participant->publisherId = $event->publisherId;
			$participant->streamName = $event->name;
			$participant->userId = $userId;
			if ($participant->retrieve(null, false, array('ignoreCache' => true))) {
				$attend = self::normalizeAttend($participant->getExtra(self::ATTEND));
				if ($attend) {
					return $attend;
				}
			}
		}
		$offered = self::offered($event);
		return count($offered) === 1 ? $offered[0] : null;
	}

	/**
	 * Whether this server can make and run rooms: the Media plugin is there and so are the libraries it loads
	 * @method roomsAvailable
	 * @static
	 * @return {boolean}
	 */
	static function roomsAvailable()
	{
		if (defined('USERS_PLUGIN_DIR')
		and !is_file(USERS_PLUGIN_DIR . DS . 'vendor' . DS . 'autoload.php')) {
			return false;
		}
		return class_exists('Media_WebRTC')
			and method_exists('Media_WebRTC', 'scheduleOrUpdateRoomStream');
	}

	/**
	 * The times between which people can join an event, in seconds
	 * @method window
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {boolean} [$host=false] Whether it is for people who run the event
	 * @return {array} The keys "opensAt" and "closesAt"
	 */
	static function window($event, $host = false)
	{
		$start = (int)$event->getAttribute('startTime');
		$end = (int)$event->getAttribute('endTime');
		if ($end <= $start) {
			$end = $start + (int)Calendars_Event::defaultDuration();
		}
		$before = (int)Q_Config::get('Calendars', 'online', $host ? 'hostOpensMinutes' : 'joinOpensMinutes', $host ? 30 : 10);
		$after = (int)Q_Config::get('Calendars', 'online', 'keepOpenMinutes', 0);
		return array(
			'opensAt' => $start - 60 * $before,
			'closesAt' => $end + 60 * $after
		);
	}

	/**
	 * Whether a person runs an event: staff, the provider, or an administrator
	 * @method isHost
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {boolean}
	 */
	static function isHost($event, $userId)
	{
		if (!$userId) {
			return false;
		}
		return $userId === $event->publisherId
			or in_array($userId, Calendars_Deal::staff($event), true)
			or Calendars_Availability::isAdmin($userId);
	}

	/**
	 * The room of an event, if it has one
	 * @method room
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {Streams_Stream|null}
	 */
	static function room($event)
	{
		$relations = Streams_RelatedTo::select()->where(array(
			'toPublisherId' => $event->publisherId,
			'toStreamName' => $event->name,
			'type' => self::ROOM_RELATION
		))->ignoreCache()->fetchDbRows();
		foreach ($relations as $relation) {
			$room = Streams_Stream::fetch(null, $relation->fromPublisherId, $relation->fromStreamName);
			if ($room and $room->type === 'Media/webrtc' and empty($room->closedTime)) {
				return $room;
			}
		}
		return null;
	}

	/**
	 * Where a person stands with an event that has an online part: whether they can join now, and if not why not.
	 * @method status
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {integer} [$now] For tests
	 * @return {array} The keys are "online" (whether the event has an online part), "mode", "attend", "going",
	 *  "host", "canJoin", "reason" (null, or "notOnline", "notGoing", "inPerson", "unpaid", "early", "ended",
	 *  "closed", "proposed"), "opensAt", "closesAt" (seconds), "joined" (the time they first joined, or null),
	 *  "hasLink", "roomReady"
	 */
	static function status($event, $userId, $now = null)
	{
		$now = $now ?: time();
		$mode = self::modeOf($event);
		$result = array(
			'online' => $mode !== self::IN_PERSON,
			'mode' => $mode,
			'attend' => null,
			'going' => 'no',
			'host' => false,
			'canJoin' => false,
			'reason' => null,
			'opensAt' => null,
			'closesAt' => null,
			'joined' => null,
			'hasLink' => (bool)self::url($event),
			'roomReady' => false
		);
		if (!$result['online']) {
			$result['reason'] = 'notOnline';
			return $result;
		}
		$host = self::isHost($event, $userId);
		$window = self::window($event, $host);
		$result['host'] = $host;
		$result['opensAt'] = $window['opensAt'];
		$result['closesAt'] = $window['closesAt'];
		$result['roomReady'] = (bool)self::room($event);

		$info = $userId ? Calendars_Event::getGoing($event, $userId, true) : array('participant' => null, 'going' => 'no');
		$participant = $info['participant'];
		$result['going'] = $info['going'] ?: 'no';
		if ($participant) {
			$result['attend'] = self::normalizeAttend($participant->getExtra(self::ATTEND));
			$result['joined'] = $participant->getExtra(self::JOINED) ?: null;
		}

		if (!$host) {
			if ($result['going'] !== 'yes') {
				$result['reason'] = 'notGoing';
				return $result;
			}
			if ($result['attend'] !== self::ONLINE) {
				$result['reason'] = 'inPerson';
				return $result;
			}
			$paymentType = Q::ifset($event->getAttribute('payment'), 'type', null);
			if ($paymentType === 'required' and $participant->getExtra('paid') !== 'fully') {
				$result['reason'] = 'unpaid';
				return $result;
			}
		}
		if (!empty($event->closedTime) or Calendars_Deal::state($event) === Calendars_Deal::FAILED) {
			$result['reason'] = 'closed';
			return $result;
		}
		if (!$host and Calendars_Deal::state($event) === Calendars_Deal::PROPOSED) {
			$result['reason'] = 'proposed';
			return $result;
		}
		if ($now < $window['opensAt']) {
			$result['reason'] = 'early';
			return $result;
		}
		if ($now > $window['closesAt']) {
			$result['reason'] = 'ended';
			return $result;
		}
		$result['canJoin'] = true;
		return $result;
	}

	/**
	 * Make the room of an event, as the person who runs it, if there is not one yet. It is the host's room.
	 * @method ensureRoom
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $hostId Who is logged in, and runs the event
	 * @return {Streams_Stream|null} The room, or null if this server cannot make rooms
	 */
	static function ensureRoom($event, $hostId)
	{
		$room = self::room($event);
		if ($room) {
			return $room;
		}
		$loggedIn = Users::loggedInUser();
		if (!$loggedIn or $loggedIn->id !== $hostId or !self::roomsAvailable()) {
			return null;
		}
		$start = (int)$event->getAttribute('startTime');
		$end = (int)$event->getAttribute('endTime');
		$result = Media_WebRTC::scheduleOrUpdateRoomStream(null, null, array(
			'accessType' => 'trusted',
			'topic' => (string)$event->title,
			'startTimeTs' => $start * 1000,
			'endTimeTs' => $end * 1000,
			'timeZoneString' => (string)$event->getAttribute('timezoneName'),
			'scheduleLivestream' => false
		));
		$room = Q::ifset($result, 'webrtcStream', null);
		if (!$room) {
			return null;
		}
		$room->relateTo($event, self::ROOM_RELATION, null, array('skipAccess' => true, 'weight' => $start));
		return $room;
	}

	/**
	 * Let a person into a room: read it, take part in it and, for a host, manage it. This is the access
	 * Media_WebRTC::admitUserToRoom gives, which only the person who manages the room may call, and here the
	 * eligibility has been checked by status().
	 * @method admit
	 * @static
	 * @param {Streams_Stream} $room
	 * @param {string} $userId
	 * @param {boolean} [$host=false]
	 */
	static function admit($room, $userId, $host = false)
	{
		if ($userId === $room->publisherId) {
			return;
		}
		// someone a host removed from the call stays out until the host lets them back in
		if (method_exists('Media_WebRTC', 'isRemoved')
		&& Media_WebRTC::isRemoved($room->publisherId, $room->name, $userId)) {
			return;
		}
		$levels = array(
			'readLevel' => Streams::$READ_LEVEL['max'],
			'writeLevel' => $host ? Streams::$WRITE_LEVEL['max'] : Streams::$WRITE_LEVEL['relate'],
			'adminLevel' => $host ? Streams::$ADMIN_LEVEL['manage'] : Streams::$ADMIN_LEVEL['invite']
		);
		$access = new Streams_Access();
		$access->publisherId = $room->publisherId;
		$access->streamName = $room->name;
		$access->ofUserId = $userId;
		if ($access->retrieve()) {
			// raised by a query on the columns that name the row; see Calendars_Event::grantStaffAccess
			Streams_Access::update()->set($levels)->where(array(
				'publisherId' => $room->publisherId,
				'streamName' => $room->name,
				'ofUserId' => $userId
			))->execute();
			return;
		}
		foreach ($levels as $field => $level) {
			$access->$field = $level;
		}
		// part of the primary key: left NULL, later changes to the row are lost
		$access->ofContactLabel = '';
		$access->ofParticipantRole = '';
		$access->save();
	}

	/**
	 * Join an event online. Marks the person as arrived, as a check-in does, and says where to go: a link, or a room
	 * that they have been let into.
	 * @method join
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {integer} [$now] For tests
	 * @return {array} The keys "kind" ("url" or "room"), then "url", or "publisherId" and "streamName" of the room
	 * @throws Calendars_Exception_Join If the person cannot join now
	 */
	static function join($event, $userId, $now = null)
	{
		$status = self::status($event, $userId, $now);
		if (!$status['canJoin']) {
			throw new Calendars_Exception_Join(array(
				'reason' => $status['reason'],
				'message' => self::reasonText($status['reason'])
			));
		}
		$host = $status['host'];
		$url = self::url($event);
		$result = null;
		if ($url) {
			$result = array('kind' => 'url', 'url' => $url);
		} else {
			// the first of the people who run the event to join makes the room, and so hosts it
			$room = $host ? self::ensureRoom($event, $userId) : self::room($event);
			if (!$room) {
				$reason = $host ? 'noRoom' : 'notOpen';
				throw new Calendars_Exception_Join(array('reason' => $reason, 'message' => self::reasonText($reason)));
			}
			self::admit($room, $userId, $host);
			$result = array(
				'kind' => 'room',
				'publisherId' => $room->publisherId,
				'streamName' => $room->name
			);
		}

		// people who run the event are not its attendees. Everybody else is, from the moment they join
		$participant = Calendars_Attendance::participant($event, $userId);
		if ($participant and !$status['joined']) {
			$participant->setExtra(self::JOINED, $now ?: time());
			$participant->save();
		}
		// every time a person comes in starts an interval of the signed record of when they were there
		if ($participant or $host) {
			try {
				Calendars_Presence::joined($event, $userId, $now);
			} catch (Exception $e) {
				Q::log("Calendars_Online::join: " . $e->getMessage() . " (" . $event->name . ", " . $userId . ")");
			}
		}
		if (!$host) {
			try {
				Calendars_Attendance::setAttending($event, $userId, true, $userId, false);
			} catch (Exception $e) {
				Q::log("Calendars_Online::join: " . $e->getMessage() . " (" . $event->name . ", " . $userId . ")");
			}
		}
		return $result;
	}

	/**
	 * The words for a reason that someone cannot join
	 * @method reasonText
	 * @static
	 * @param {string} $reason
	 * @return {string}
	 */
	static function reasonText($reason)
	{
		$text = Q_Text::get('Calendars/content');
		$words = Q::ifset($text, 'online', 'reasons', $reason, null);
		return $words ?: Q::ifset($text, 'online', 'reasons', 'closed', 'This event cannot be joined now.');
	}
}
