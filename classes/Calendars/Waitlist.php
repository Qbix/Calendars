<?php

/**
 * A waitlist for an event that is full.
 *
 * A person who wants a place in a full event joins its waitlist, a `Calendars/waitlist` stream whose participants are
 * the people waiting, in the order they joined. When a place opens (somebody leaves, or removes a related
 * participant) the first people in line who fit are offered it: it is held for them for a time, and nobody else can
 * book it meanwhile. They book in the usual way, which takes them off the list. If the hold runs out, they
 * are taken off the list and the place goes to the next in line.
 *
 * The waitlist is not readable by clients. What a person can ask for is their own place in line and how many
 * are waiting.
 *
 * An offer is a message `Calendars/waitlist/offer` on the person's own `Calendars/user/reminders` stream, which is
 * where reminders go, and `Calendars/waitlist/expired` is the message when the hold ran out.
 *
 * Two bookings or cancellations at the same instant can each make an offer from the same free place. The check made
 * when somebody books still counts the places held, so nobody can book past peopleMax, but the second person
 * offered a place may find it gone.
 * @class Calendars_Waitlist
 */
class Calendars_Waitlist
{
	/**
	 * The event a request names, as the given user sees it. The handlers for the waitlist share this.
	 * @method eventFromRequest
	 * @static
	 * @param {array} $r publisherId and eventId
	 * @param {Users_User|null} $user
	 * @return {Streams_Stream}
	 * @throws {Users_Exception_NotAuthorized} If there is no such event or the user may not read it
	 */
	static function eventFromRequest($r, $user)
	{
		Q_Valid::requireFields(array('publisherId', 'eventId'), $r, true);
		$event = Streams_Stream::fetch($user ? $user->id : null, $r['publisherId'], 'Calendars/event/' . $r['eventId']);
		if (!$event or !$event->testReadLevel('content')) {
			throw new Users_Exception_NotAuthorized();
		}
		return $event;
	}

	/**
	 * The name of an event's waitlist stream
	 * @method streamName
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {string}
	 */
	static function streamName($event)
	{
		return 'Calendars/waitlist/' . substr($event->name, strlen('Calendars/event/'));
	}

	/**
	 * The waitlist stream of an event
	 * @method stream
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {boolean} [$create=false] Make it when it does not exist
	 * @return {Streams_Stream|null}
	 */
	static function stream($event, $create = false)
	{
		$name = self::streamName($event);
		$stream = Streams_Stream::fetch($event->publisherId, $event->publisherId, $name);
		if ($stream or !$create) {
			return $stream ?: null;
		}
		return Streams::create($event->publisherId, $event->publisherId, 'Calendars/waitlist', array(
			'name' => $name,
			'title' => $event->title,
			'attributes' => array('eventStreamName' => $event->name)
		), array('skipAccess' => true));
	}

	/**
	 * How long a place is held for the person it is offered to, in seconds. An event can set it in the
	 * attribute waitlistHoldSeconds, else the config Calendars/waitlist/holdSeconds
	 * @method holdSeconds
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {integer}
	 */
	static function holdSeconds($event)
	{
		$seconds = $event->getAttribute('waitlistHoldSeconds', null);
		if (!is_numeric($seconds) or $seconds <= 0) {
			$seconds = Q_Config::get('Calendars', 'waitlist', 'holdSeconds', 3600);
		}
		return (int)$seconds;
	}

	/**
	 * The people waiting, first in line first
	 * @method entries
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {array} A list of array(userId, seats, joinedAt, offeredAt, holdUntil)
	 */
	static function entries($event)
	{
		$stream = self::stream($event);
		if (!$stream) {
			return array();
		}
		$rows = Streams_Participant::select()->where(array(
			'publisherId' => $stream->publisherId,
			'streamName' => $stream->name,
			'state' => 'participating'
		))->ignoreCache()->fetchDbRows();
		$entries = array();
		foreach ($rows as $row) {
			$entries[] = array(
				'userId' => $row->userId,
				'seats' => max(1, (int)$row->getExtra('seats', 1)),
				'joinedAt' => (double)$row->getExtra('joinedAt', 0),
				'offeredAt' => $row->getExtra('offeredAt', null),
				'holdUntil' => $row->getExtra('holdUntil', null)
			);
		}
		usort($entries, function ($a, $b) {
			if ($a['joinedAt'] == $b['joinedAt']) {
				return strcmp($a['userId'], $b['userId']);
			}
			return $a['joinedAt'] < $b['joinedAt'] ? -1 : 1;
		});
		return $entries;
	}

	/**
	 * The places held for people who have been offered one and have not yet booked
	 * @method seatsHeld
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} [$exceptUserId] Not counting the places held for this person, who is about to book
	 * @return {integer}
	 */
	static function seatsHeld($event, $exceptUserId = null)
	{
		$held = 0;
		foreach (self::entries($event) as $entry) {
			if ($entry['holdUntil'] and $entry['holdUntil'] > time() and $entry['userId'] !== $exceptUserId) {
				$held += $entry['seats'];
			}
		}
		return $held;
	}

	/**
	 * The places that somebody else could book right now: peopleMax less the places taken and the places held
	 * @method free
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} [$exceptUserId] Counting the places held for this person as free, because they are the one booking
	 * @return {integer}
	 */
	static function free($event, $exceptUserId = null)
	{
		$free = (int)$event->getAttribute('peopleMax', 0)
			- Calendars_Event::seatsTaken($event)
			- self::seatsHeld($event, $exceptUserId);
		return max(0, $free);
	}

	/**
	 * Whether a booking of some places would be refused, for want of room
	 * @method isFull
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} [$seats=1]
	 * @param {string} [$userId] The person who would book, whose own hold does not count against them
	 * @return {boolean}
	 */
	static function isFull($event, $seats = 1, $userId = null)
	{
		return self::free($event, $userId) < $seats;
	}

	/**
	 * Join the waitlist of a full event.
	 * @method join
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {integer} [$seats=1] The places they need, themselves and the related participants they would bring
	 * @return {array} The status, as status() gives it
	 * @throws Q_Exception when the event has room, has started or closed, or the user is going already
	 */
	static function join($event, $userId, $seats = 1)
	{
		$seats = max(1, (int)$seats);
		if ($event->closedTime or (int)$event->getAttribute('startTime') <= time()) {
			throw new Q_Exception("This event is closed or has started, so it has no waitlist", 'waitlist');
		}
		$participant = new Streams_Participant();
		$participant->publisherId = $event->publisherId;
		$participant->streamName = $event->name;
		$participant->userId = $userId;
		if ($participant->retrieve(null, false, array('ignoreCache' => true))
		and $participant->state === 'participating' and $participant->getExtra('going') === 'yes') {
			throw new Q_Exception("You are going to this event already", 'waitlist');
		}
		foreach (self::entries($event) as $entry) {
			if ($entry['userId'] === $userId) {
				return self::status($event, $userId);
			}
		}
		if (!self::isFull($event, $seats)) {
			throw new Q_Exception("This event has room for " . $seats . ", so you can book it", 'waitlist');
		}
		$stream = self::stream($event, true);
		Streams::join($userId, $stream->publisherId, array($stream->name => $stream), array(
			'skipAccess' => true,
			'noVisit' => true
		));
		// the extra of a person who was on the list before is still there, with a hold that has run out,
		// so each field is set, not merged
		$participant = new Streams_Participant();
		$participant->publisherId = $stream->publisherId;
		$participant->streamName = $stream->name;
		$participant->userId = $userId;
		$participant->retrieve(null, true, array('ignoreCache' => true));
		$participant->extra = Q::json_encode((object)array('seats' => $seats, 'joinedAt' => microtime(true)));
		$participant->save();
		return self::status($event, $userId);
	}

	/**
	 * Leave the waitlist. A place that was held for the person goes to the next in line.
	 * @method leave
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {boolean} Whether they were on it
	 */
	static function leave($event, $userId)
	{
		$stream = self::stream($event);
		if (!$stream) {
			return false;
		}
		$participant = new Streams_Participant();
		$participant->publisherId = $stream->publisherId;
		$participant->streamName = $stream->name;
		$participant->userId = $userId;
		if (!$participant->retrieve(null, false, array('ignoreCache' => true)) or $participant->state !== 'participating') {
			return false;
		}
		Streams::leave($userId, $stream->publisherId, array($stream->name => $stream), array(
			'skipAccess' => true, 'skipMessage' => true
		));
		return true;
	}

	/**
	 * Where a person stands in line, counting from 1
	 * @method position
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {integer|null} Null when they are not waiting
	 */
	static function position($event, $userId)
	{
		foreach (self::entries($event) as $i => $entry) {
			if ($entry['userId'] === $userId) {
				return $i + 1;
			}
		}
		return null;
	}

	/**
	 * What a person may know about the waitlist of an event: whether it is full, their place in line,
	 * how many are waiting, and whether a place is held for them
	 * @method status
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} [$userId]
	 * @return {array} array(full, free, size, onList, position, seats, holdUntil, holdSeconds)
	 */
	static function status($event, $userId = null)
	{
		$entries = self::entries($event);
		$mine = null;
		$position = null;
		foreach ($entries as $i => $entry) {
			if ($userId and $entry['userId'] === $userId) {
				$mine = $entry;
				$position = $i + 1;
			}
		}
		$holdUntil = ($mine and $mine['holdUntil'] and $mine['holdUntil'] > time()) ? (int)$mine['holdUntil'] : null;
		return array(
			'full' => self::isFull($event, 1, $userId),
			'free' => self::free($event, $userId),
			'size' => count($entries),
			'onList' => (bool)$mine,
			'position' => $position,
			'seats' => $mine ? $mine['seats'] : null,
			'holdUntil' => $holdUntil,
			'holdSeconds' => self::holdSeconds($event)
		);
	}

	/**
	 * Offer the free places to the people in line. Each person offered gets their places held for the hold
	 * time, and a message. Call it whenever places may have opened. Holds that have run out are cleared first.
	 *
	 * The first person in line whose places do not fit stops the offers, unless Calendars/waitlist/skipOver is
	 * true, in which case the next person who fits is offered, and a large party can wait while smaller ones
	 * are served.
	 * @method offer
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {array} The people offered a place, as array(userId => seats)
	 */
	static function offer($event)
	{
		self::expire($event);
		$offered = array();
		if ($event->closedTime or (int)$event->getAttribute('startTime') <= time()) {
			return $offered;
		}
		$stream = self::stream($event);
		if (!$stream) {
			return $offered;
		}
		$free = self::free($event);
		if ($free <= 0) {
			return $offered;
		}
		$skipOver = (bool)Q_Config::get('Calendars', 'waitlist', 'skipOver', false);
		$hold = self::holdSeconds($event);
		foreach (self::entries($event) as $entry) {
			if ($free <= 0) {
				break;
			}
			if ($entry['holdUntil'] and $entry['holdUntil'] > time()) {
				continue;
			}
			if ($entry['seats'] > $free) {
				if ($skipOver) {
					continue;
				}
				break;
			}
			$participant = new Streams_Participant();
			$participant->publisherId = $stream->publisherId;
			$participant->streamName = $stream->name;
			$participant->userId = $entry['userId'];
			if (!$participant->retrieve(null, false, array('ignoreCache' => true))) {
				continue;
			}
			$participant->setExtra(array('offeredAt' => time(), 'holdUntil' => time() + $hold));
			$participant->save();
			$free -= $entry['seats'];
			$offered[$entry['userId']] = $entry['seats'];
			self::tell($entry['userId'], 'Calendars/waitlist/offer', $event, array(
				'seats' => $entry['seats'],
				'minutes' => (int)ceil($hold / 60),
				'holdUntil' => time() + $hold
			));
		}
		return $offered;
	}

	/**
	 * Take off the list the people whose hold ran out, and tell them
	 * @method expire
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {array} The ids of the people taken off
	 */
	static function expire($event)
	{
		$expired = array();
		foreach (self::entries($event) as $entry) {
			if ($entry['holdUntil'] and $entry['holdUntil'] <= time()) {
				self::leave($event, $entry['userId']);
				self::tell($entry['userId'], 'Calendars/waitlist/expired', $event, array());
				$expired[] = $entry['userId'];
			}
		}
		return $expired;
	}

	/**
	 * A person has booked. They come off the list, and the places they held and did not take go to the next in line.
	 * @method claimed
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {array} The people offered a place now, as offer() gives them
	 */
	static function claimed($event, $userId)
	{
		if (!self::stream($event)) {
			return array();
		}
		self::leave($event, $userId);
		return self::offer($event);
	}

	/**
	 * Every event that has a waitlist and has not started: clear the holds that ran out and offer places.
	 * The script scripts/Calendars/waitlist.php calls it, so that a hold expires without somebody having to book.
	 * @method sweep
	 * @static
	 * @return {array} array(eventName => array(userId => seats)) for the offers made
	 */
	static function sweep()
	{
		$result = array();
		$lists = Streams_Stream::select()->where(array(
			'type' => 'Calendars/waitlist',
			'closedTime' => null
		))->ignoreCache()->fetchDbRows();
		foreach ($lists as $list) {
			$event = Streams_Stream::fetch($list->publisherId, $list->publisherId, 'Calendars/event/' . substr($list->name, strlen('Calendars/waitlist/')));
			if (!$event) {
				continue;
			}
			$offered = self::offer($event);
			if ($offered) {
				$result[$event->name] = $offered;
			}
		}
		return $result;
	}

	/**
	 * A person's reminders stream, made when they do not have one yet. New users get it when they are made
	 * (the Calendars/onInsert config), and people who were already here get it from a migration, but a user
	 * made before either, or by a script, may not have it.
	 * @method remindersStream
	 * @static
	 * @param {string} $userId
	 * @return {Streams_Stream}
	 */
	static function remindersStream($userId)
	{
		$stream = Streams_Stream::fetch($userId, $userId, 'Calendars/user/reminders');
		if ($stream) {
			return $stream;
		}
		$stream = Streams::create($userId, $userId, 'Calendars/reminders', array(
			'name' => 'Calendars/user/reminders'
		), array('skipAccess' => true));
		$stream->subscribe(array('userId' => $userId));
		return $stream;
	}

	/**
	 * Post a message to a person's own reminders stream, where they are notified
	 */
	private static function tell($userId, $type, $event, $more)
	{
		self::remindersStream($userId);
		Streams_Message::post($userId, $userId, 'Calendars/user/reminders', array(
			'type' => $type,
			'instructions' => array_merge(array(
				'publisherId' => $event->publisherId,
				'streamName' => $event->name,
				'name' => $event->title
			), $more)
		), true);
	}
}
