<?php

/**
 * @module Calendars
 */

/**
 * Changes an event after it has been created. Keeps every copy of its time and
 * place up to date, and announces each save with one message on the event.
 * @class Calendars_Edit
 */
class Calendars_Edit
{
	const MESSAGE_TYPE = 'Calendars/event/changed';

	/**
	 * Sections a host can promise will not change
	 */
	static $lockable = array(
		'time', 'location', 'online', 'links', 'capacity', 'title', 'description'
	);

	/**
	 * Which section each editable field belongs to
	 */
	static $sections = array(
		'localStartDateTime' => 'time',
		'duration' => 'time',
		'placeId' => 'location',
		'venueName' => 'location',
		'areaSelected' => 'location',
		'teleconference' => 'online',
		'eventUrl' => 'links',
		'ticketsUrl' => 'links',
		'peopleMin' => 'capacity',
		'peopleMax' => 'capacity',
		'lockedFields' => null
	);

	/**
	 * Keep only known section names
	 * @method sanitizeLocks
	 * @static
	 * @param {array|string} $locks
	 * @return {array}
	 */
	static function sanitizeLocks($locks)
	{
		if (is_string($locks)) {
			$locks = $locks === '' ? array() : explode(',', $locks);
		}
		return array_values(array_intersect(self::$lockable, (array)$locks));
	}

	static function isLocked($event, $section)
	{
		return in_array($section, (array)$event->getAttribute('lockedFields', array()));
	}

	/**
	 * Fetch an event and make sure the user may manage it
	 * @method adminFetch
	 * @static
	 * @return {Streams_Stream}
	 */
	static function adminFetch($userId, $publisherId, $streamName)
	{
		if (!Q::startsWith($streamName, 'Calendars/event/')) {
			throw new Q_Exception_WrongValue(array(
				'field' => 'streamName',
				'range' => 'something beginning with Calendars/event/'
			));
		}
		$event = Streams_Stream::fetch($userId, $publisherId, $streamName, true);
		if (!self::isAdmin($event, $userId)) {
			throw new Users_Exception_NotAuthorized();
		}
		return $event;
	}

	static function isAdmin($event, $userId)
	{
		if ($userId === $event->publisherId or $event->testWriteLevel('close')) {
			return true;
		}
		$labels = Q_Config::get('Calendars', 'events', 'admins', array());
		return $labels && (bool)Users::roles(
			$event->getAttribute('communityId'), $labels, array(), $userId
		);
	}

	/**
	 * Apply changes to an event.
	 * @method edit
	 * @static
	 * @param {Streams_Stream} $event fetched for the acting user
	 * @param {array} $changes any of the keys of self::$sections
	 * @param {string} $userId the acting user
	 * @return {array} the changes that were actually made, as section => from/to
	 */
	static function edit($event, $changes, $userId)
	{
		if ((int)$event->getAttribute('startTime') <= time()) {
			throw new Q_Exception_BadValue(array(
				'internal' => 'event', 'problem' => 'it has already started'
			));
		}
		$changes = array_intersect_key($changes, self::$sections);
		foreach (array_keys($changes) as $field) {
			$section = self::$sections[$field];
			if ($section and self::isLocked($event, $section)) {
				$text = Q_Text::get('Calendars/content');
				throw new Q_Exception(Q::interpolate(
					$text['event']['edit']['Locked'],
					array('section' => $text['event']['edit']['sections'][$section])
				));
			}
		}

		$done = array();

		// locks can be added, never removed
		if (isset($changes['lockedFields'])) {
			$locks = self::sanitizeLocks(array_merge(
				(array)$event->getAttribute('lockedFields', array()),
				self::sanitizeLocks($changes['lockedFields'])
			));
			$event->setAttribute('lockedFields', $locks);
		}

		foreach (array('teleconference' => 'online', 'eventUrl' => 'links', 'ticketsUrl' => 'links') as $field => $section) {
			if (!array_key_exists($field, $changes)) {
				continue;
			}
			$value = trim((string)$changes[$field]);
			// "online" means the event has a scheduled room rather than a link
			if ($value !== '' and !($field === 'teleconference' and $value === 'online')) {
				if (!preg_match('/^https?:\/\//i', $value)) {
					$value = 'https://' . $value;
				}
				if (!Q_Valid::url($value)) {
					throw new Q_Exception_BadValue(array(
						'internal' => $field, 'problem' => 'not a valid link'
					), $field);
				}
			}
			$old = (string)$event->getAttribute($field);
			if ($old !== $value) {
				$event->setAttribute($field, $value === '' ? null : $value);
				$done[$section][$field] = array('from' => $old, 'to' => $value);
			}
		}

		if (isset($changes['peopleMin']) or isset($changes['peopleMax'])) {
			$min = Q::ifset($changes, 'peopleMin', $event->getAttribute('peopleMin'));
			$max = Q::ifset($changes, 'peopleMax', $event->getAttribute('peopleMax'));
			foreach (array($min, $max) as $n) {
				if (!is_numeric($n) or floor($n) != $n or $n < 0) {
					throw new Q_Exception_BadValue(array(
						'internal' => 'peopleMax', 'problem' => 'must be a whole number'
					), 'peopleMax');
				}
			}
			$going = self::countGoing($event);
			if ($max <= $min or $max < $going) {
				$text = Q_Text::get('Calendars/content');
				throw new Q_Exception(Q::interpolate(
					$text['event']['edit']['BadCapacity'], array('going' => $going)
				));
			}
			$from = $event->getAttribute('peopleMin') . '-' . $event->getAttribute('peopleMax');
			$to = (int)$min . '-' . (int)$max;
			if ($from !== $to) {
				$event->setAttribute('peopleMin', (int)$min);
				$event->setAttribute('peopleMax', (int)$max);
				$done['capacity'] = array('from' => $from, 'to' => $to);
			}
		}

		// location goes before time, because it decides the time zone
		$locationStream = null;
		$oldStart = (int)$event->getAttribute('startTime');
		$oldEnd = (int)$event->getAttribute('endTime');
		$areaSelected = null;
		if (!empty($changes['placeId'])) {
			$placeId = $changes['placeId'];
			$parts = explode('/', $placeId);
			$locationStream = Places_Location::stream(
				$userId, Users::communityId(), end($parts),
				array('throwIfBadValue' => true, 'withTimeZone' => true)
			);
			if (!empty($changes['areaSelected'])) {
				$areaSelected = is_string($changes['areaSelected'])
					? json_decode($changes['areaSelected'])
					: (object)$changes['areaSelected'];
			}
			$old = Calendars_Event::getLocation($event);
			$sameArea = Q::ifset($areaSelected, 'streamName', null) === Q::ifset($old, 'area', 'name', null);
			if (Q::ifset($old, 'name', null) === $locationStream->name and $sameArea) {
				$locationStream = null;
			} else {
				$venue = Q::ifset($changes, 'venueName', $locationStream->title);
				$done['location'] = array(
					'from' => (string)$event->getAttribute('venue'),
					'to' => $venue
				);
				$event->setAttribute('venue', $venue);
				$event->setAttribute('timezoneName', $locationStream->getAttribute('timeZone'));
			}
		}

		$newStart = $oldStart;
		$newEnd = $oldEnd;
		$local = Q::ifset($changes, 'localStartDateTime', $event->getAttribute('localStartDateTime'));
		if (isset($changes['localStartDateTime']) or isset($changes['duration']) or $locationStream) {
			$zone = $event->getAttribute('timezoneName');
			if (!$local) {
				// events created from a timestamp have no local wall clock time
				$d = new DateTime('@' . $oldStart);
				$d->setTimezone(new DateTimeZone($zone));
				$local = $d->format('Y-m-d H:i');
			}
			$d = new DateTime($local, new DateTimeZone($zone));
			$newStart = (int)$d->format('U');
			$length = $oldEnd > $oldStart ? $oldEnd - $oldStart : Calendars_Event::defaultDuration();
			if (!empty($changes['duration'])) {
				list($h, $m) = array_pad(explode(':', $changes['duration']), 2, 0);
				$length = (int)$h * 3600 + (int)$m * 60;
			}
			if ($length <= 0) {
				throw new Q_Exception_BadValue(array(
					'internal' => 'duration', 'problem' => 'must be positive'
				), 'duration');
			}
			$newEnd = $newStart + $length;
			if ($newStart !== $oldStart and $newStart <= time()) {
				throw new Q_Exception_BadValue(array(
					'internal' => 'localStartDateTime', 'problem' => 'must be in the future'
				), 'localStartDateTime');
			}
			if ($newStart !== $oldStart or $newEnd !== $oldEnd) {
				$done['time'] = array(
					'from' => array($oldStart, $oldEnd),
					'to' => array($newStart, $newEnd)
				);
				$event->setAttribute('startTime', $newStart);
				$event->setAttribute('endTime', $newEnd);
				$event->setAttribute('localStartDateTime', $local);
			}
		}

		if (!$done and !isset($changes['lockedFields'])) {
			return $done;
		}

		$moved = isset($done['time']) || isset($done['location']);
		if ($moved) {
			// let guests confirm that the new time or place still suits them
			$event->setAttribute('rescheduledTime', time());
		}
		$event->changed($userId);

		if ($locationStream) {
			self::replacePlaces($event, $locationStream, $areaSelected, $newStart);
		}
		if (isset($done['time'])) {
			self::updateTimes($event, $newStart, $newEnd);
		}
		if ($moved) {
			self::askToConfirm($event, $userId, $newStart);
		}
		if ($done) {
			self::announce($event, $userId, $done);
		}

		return $done;
	}

	static function countGoing($event)
	{
		$count = 0;
		foreach (self::participants($event) as $p) {
			if ($p->getExtra('going') === 'yes') {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Move the schedule of any video room attached to the event.
	 * The room scheduler stores these in milliseconds.
	 */
	static function moveRooms($event, $startTime, $endTime)
	{
		$rows = Streams_RelatedTo::select()->where(array(
			'toPublisherId' => $event->publisherId,
			'toStreamName' => $event->name,
			'type' => 'Calendars/event/webrtc'
		))->fetchDbRows();
		foreach ($rows as $row) {
			$room = Streams_Stream::fetch(
				$event->publisherId, $row->fromPublisherId, $row->fromStreamName
			);
			if (!$room) {
				continue;
			}
			$changed = false;
			$times = array('scheduledStartTime' => $startTime, 'scheduledEndTime' => $endTime);
			foreach ($times as $attribute => $time) {
				$old = $room->getAttribute($attribute);
				if (!$old) {
					continue;
				}
				$room->setAttribute($attribute, $old > 100000000000 ? $time * 1000 : $time);
				$changed = true;
			}
			if ($changed) {
				$room->changed($room->publisherId);
			}
		}
	}

	static function participants($event)
	{
		return Streams_Participant::select()->where(array(
			'publisherId' => $event->publisherId,
			'streamName' => $event->name,
			'state' => 'participating'
		))->fetchDbRows();
	}

	/**
	 * Post one message about a change. Subscribers get notified of it.
	 */
	static function announce($event, $userId, $changes)
	{
		$event->post($userId, array(
			'type' => self::MESSAGE_TYPE,
			'content' => '',
			'instructions' => array(
				'changes' => $changes,
				'eventTitle' => $event->title,
				'startTime' => (int)$event->getAttribute('startTime'),
				'timezoneName' => $event->getAttribute('timezoneName'),
				'venue' => $event->getAttribute('venue')
			)
		), true);
	}

	/**
	 * Move the event from the streams of its old place to those of its new one
	 */
	static function replacePlaces($event, $locationStream, $areaSelected, $startTime)
	{
		$rows = Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $event->publisherId,
			'fromStreamName' => $event->name,
			'type' => 'Calendars/event'
		))->fetchDbRows();

		$experienceIds = array();
		foreach ($rows as $row) {
			$parts = explode('/', $row->toStreamName);
			if ($parts[0] !== 'Places') {
				continue;
			}
			if ($parts[1] === 'nearby' or $parts[1] === 'interest') {
				$experienceIds[$parts[2]] = true;
			}
			Streams::unrelate(
				null, $row->toPublisherId, $row->toStreamName, $row->type,
				$event->publisherId, $event->name, array('skipAccess' => true)
			);
		}

		$interests = Calendars_Event::getInterests($event);
		$first = reset($interests);
		Calendars_Event::relateToPlaces(
			$event, $locationStream, $areaSelected,
			$first ? $first->title : null,
			$experienceIds ? array_keys($experienceIds) : 'main',
			$startTime
		);

		$location = Calendars_Event::getLocation($event);
		$event->location = $location ? Q::json_encode($location) : null;
		$event->save();
	}

	/**
	 * Update the start and end times that were copied into relations and
	 * participants when the event was created or joined
	 */
	static function updateTimes($event, $startTime, $endTime)
	{
		$rows = Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $event->publisherId,
			'fromStreamName' => $event->name,
			'type' => array('Calendars/event', 'Calendars/events')
		))->fetchDbRows();
		foreach ($rows as $row) {
			$extra = $row->extra ? Q::json_decode($row->extra, true) : array();
			$set = array();
			// a relation's extra may hold the times directly or under its category
			foreach (array(null, $row->toStreamName) as $key) {
				$node = $key ? Q::ifset($extra, $key, null) : $extra;
				if (!is_array($node) or !isset($node['startTime'])) {
					continue;
				}
				$node['startTime'] = $startTime;
				if (isset($node['endTime'])) {
					$node['endTime'] = $endTime;
				}
				if ($key) {
					$extra[$key] = $node;
				} else {
					$extra = $node;
				}
				$set['extra'] = Q::json_encode($extra, Q::JSON_FORCE_OBJECT);
			}
			// participants' own lists are ordered by when they joined, so
			// only the relations which were ordered by start time move
			if (!in_array($row->toStreamName, array('Streams/participating', 'Calendars/participating/events'))) {
				$set['weight'] = $startTime;
			}
			if ($set) {
				Streams_RelatedTo::update()->set($set)->where(array(
					'toPublisherId' => $row->toPublisherId,
					'toStreamName' => $row->toStreamName,
					'type' => $row->type,
					'fromPublisherId' => $row->fromPublisherId,
					'fromStreamName' => $row->fromStreamName
				))->execute();
			}
		}
		self::moveRooms($event, $startTime, $endTime);
		foreach (self::participants($event) as $p) {
			if ($p->getExtra('startTime') !== null) {
				$p->setExtra('startTime', $startTime);
				$p->save();
			}
		}
	}

	/**
	 * Flag everyone who had answered, except the person making the change
	 */
	static function askToConfirm($event, $userId, $startTime)
	{
		foreach (self::participants($event) as $p) {
			if ($p->userId === $userId or $p->getExtra('going', 'no') === 'no') {
				continue;
			}
			$p->setExtra('reconfirm', true);
			$p->save();
		}
	}
}
