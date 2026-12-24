<?php

/**
 * An event that runs only if enough people book it. An availability, or a service, can say "decide this many hours
 * before the start". The events made from it start as `proposed`. They become `confirmed` when the minimum
 * (the event's `peopleMin`) is reached, or `failed` when the decision time comes and it has not been, and a failed
 * event is closed, which refunds everyone in full through the same path as a cancelled event.
 *
 * People pay when they book, as for any event, so a failed deal is a refund and not the release of a hold. While an
 * event is proposed, cancelling returns everything paid, whatever the cancellation schedule says, because the event
 * may never run.
 *
 * A provider chooses when a deal is confirmed: "minimum" (the default) confirms it the moment the minimum is reached,
 * "deadline" waits for the decision time, so that people who booked can still cancel for nothing until then.
 *
 * The state is in the attributes of the event: `deal` (array("hours" => 48, "confirmAt" => "minimum"), copied from the
 * availability or service when the event is made, so that later edits do not change events that exist),
 * `dealState` (proposed, confirmed or failed; an event without it is not a deal), `dealDecided` (the time it was
 * decided) and `dealNudged` (how many places were missing when the people who booked were last told).
 *
 * The script scripts/Calendars/deals.php calls Calendars_Deal::sweep() from cron, so that a deadline is acted on
 * without somebody having to look at the event.
 *
 * @class Calendars_Deal
 */
class Calendars_Deal
{
	const ATTRIBUTE = 'deal';
	const STATE = 'dealState';
	const DECIDED = 'dealDecided';
	const NUDGED = 'dealNudged';
	const CLOSING = 'dealClosing';
	const CLOSING_SECONDS = 300;

	const PROPOSED = 'proposed';
	const CONFIRMED = 'confirmed';
	const FAILED = 'failed';

	/**
	 * Clean up deal settings that came from a form or an attribute
	 * @method normalize
	 * @static
	 * @param {mixed} $set array("hours" => ..., "confirmAt" => ...), or JSON
	 * @return {array|null} The settings, or null if they do not describe a deal
	 */
	static function normalize($set)
	{
		if (is_string($set)) {
			$set = json_decode($set, true);
		}
		if (!is_array($set)) {
			return null;
		}
		$hours = Q::ifset($set, 'hours', null);
		$max = (int)Q_Config::get('Calendars', 'deals', 'hoursMax', 720);
		if (!is_numeric($hours) or floor($hours) != $hours or $hours < 1 or $hours > $max) {
			return null;
		}
		$confirmAt = Q::ifset($set, 'confirmAt', null);
		if (!in_array($confirmAt, array('minimum', 'deadline'), true)) {
			$confirmAt = Q_Config::get('Calendars', 'deals', 'confirmAt', 'minimum');
		}
		return array('hours' => (int)$hours, 'confirmAt' => $confirmAt === 'deadline' ? 'deadline' : 'minimum');
	}

	/**
	 * Put what an organizer chose in a form onto an availability, a service or an event. The caller saves it.
	 * @method applySettings
	 * @static
	 * @param {Streams_Stream} $stream
	 * @param {mixed} $hours How many hours before the start the deal is decided. Empty or zero removes the stream's own setting.
	 * @param {string} [$confirmAt] "minimum" or "deadline"
	 * @return {array|null} The settings that were stored
	 */
	static function applySettings($stream, $hours, $confirmAt = null)
	{
		$set = self::normalize(array('hours' => $hours, 'confirmAt' => $confirmAt));
		if ($set) {
			$stream->setAttribute(self::ATTRIBUTE, $set);
		} else {
			$stream->clearAttribute(self::ATTRIBUTE);
		}
		return $set;
	}

	/**
	 * The deal settings an availability or service has of its own, or that the availability's service has
	 * @method settingsOf
	 * @static
	 * @param {Streams_Stream} $stream An availability, a service, or an event
	 * @return {array|null}
	 */
	static function settingsOf($stream)
	{
		foreach (Calendars_RelatedParticipants::chain($stream) as $one) {
			$set = self::normalize($one->getAttribute(self::ATTRIBUTE));
			if ($set) {
				return $set;
			}
		}
		return null;
	}

	/**
	 * Make a new event a proposed deal when the availability, or its service, asks for one.
	 * The caller saves $event.
	 * @method copyDown
	 * @static
	 * @param {Streams_Stream} $from The availability
	 * @param {Streams_Stream} $event
	 * @return {boolean} Whether $event changed
	 */
	static function copyDown($from, $event)
	{
		if ($event->getAttribute(self::STATE, null) !== null) {
			return false;
		}
		$set = self::settingsOf($from);
		if (!$set) {
			return false;
		}
		$event->setAttribute(self::ATTRIBUTE, $set);
		$event->setAttribute(self::STATE, self::PROPOSED);
		return true;
	}

	/**
	 * @method state
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {string|null} proposed, confirmed or failed, or null for an event that is not a deal
	 */
	static function state($event)
	{
		$state = $event->getAttribute(self::STATE, null);
		return in_array($state, array(self::PROPOSED, self::CONFIRMED, self::FAILED), true) ? $state : null;
	}

	/**
	 * @method minimum
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {integer} The places that have to be booked for the event to run, at least 1
	 */
	static function minimum($event)
	{
		return max(1, (int)$event->getAttribute('peopleMin', 0));
	}

	/**
	 * The time by which the event has to have its minimum
	 * @method deadline
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {integer|null} A timestamp, or null for an event that is not a deal
	 */
	static function deadline($event)
	{
		$set = self::normalize($event->getAttribute(self::ATTRIBUTE));
		$start = (int)$event->getAttribute('startTime', 0);
		return ($set and $start) ? $start - $set['hours'] * 3600 : null;
	}

	/**
	 * The people who booked an event and will be charged for it: not its provider or publisher, and not the staff and
	 * speakers who join their own sessions.
	 * @method customers
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {array} User ids
	 */
	static function customers($event)
	{
		$providerId = Calendars_Alerts::providerOf($event);
		$participants = Streams_Participant::select()->where(array(
			'publisherId' => $event->publisherId,
			'streamName' => $event->name,
			'state' => 'participating'
		))->ignoreCache()->fetchDbRows();
		$result = array();
		foreach ($participants as $p) {
			if ($p->getExtra('going') !== 'yes' or $p->userId === $event->publisherId or $p->userId === $providerId) {
				continue;
			}
			if (array_diff((array)$p->getExtra('role', array()), array('registered'))) {
				continue;
			}
			$result[] = $p->userId;
		}
		return $result;
	}

	/**
	 * The people who run the event: the staff who joined it
	 * @method staff
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {array} User ids
	 */
	static function staff($event)
	{
		$participants = Streams_Participant::select()->where(array(
			'publisherId' => $event->publisherId,
			'streamName' => $event->name,
			'state' => 'participating'
		))->ignoreCache()->fetchDbRows();
		$result = array();
		foreach ($participants as $p) {
			if ($p->getExtra('going') === 'yes' and in_array('staff', (array)$p->getExtra('role', array()))) {
				$result[] = $p->userId;
			}
		}
		return $result;
	}

	/**
	 * The places the customers have booked, which include the related participants they registered (kids, pets) and,
	 * on a drop-off, only those
	 * @method booked
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {integer}
	 */
	static function booked($event)
	{
		$customers = array_flip(self::customers($event));
		$booked = Calendars_RelatedParticipants::dropOff($event) ? 0 : count($customers);
		foreach (Calendars_Event::relatedParticipantRelations($event) as $relation) {
			if (isset($customers[$relation->fromPublisherId])) {
				++$booked;
			}
		}
		return $booked;
	}

	/**
	 * Where a deal stands
	 * @method status
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} [$now=time()]
	 * @return {array|null} null for an event that is not a deal. Otherwise "state", "minimum", "booked",
	 *  "missing" (places still needed, 0 once the event is confirmed), "hours", "confirmAt", "deadline", "startTime",
	 *  "open" (whether a new booking is accepted) and "refundable" (whether a booking is refunded in full on cancelling)
	 */
	static function status($event, $now = null)
	{
		$state = self::state($event);
		if (!$state) {
			return null;
		}
		$now = $now ?: time();
		$set = self::normalize($event->getAttribute(self::ATTRIBUTE)) ?: array('hours' => 0, 'confirmAt' => 'minimum');
		$minimum = self::minimum($event);
		$booked = $state === self::FAILED ? 0 : self::booked($event);
		$deadline = self::deadline($event);
		return array(
			'state' => $state,
			'minimum' => $minimum,
			'booked' => $booked,
			'missing' => $state === self::PROPOSED ? max(0, $minimum - $booked) : 0,
			'hours' => $set['hours'],
			'confirmAt' => $set['confirmAt'],
			'deadline' => $deadline,
			'startTime' => (int)$event->getAttribute('startTime', 0),
			'open' => $state === self::CONFIRMED or ($state === self::PROPOSED and $deadline !== null and $now < $deadline),
			'refundable' => $state === self::PROPOSED
		);
	}

	/**
	 * Whether a booking for a time that has no event yet would be accepted, for an availability that asks for a deal
	 * @method slotOpen
	 * @static
	 * @param {Streams_Stream} $availability
	 * @param {integer} $startTime The start of the occurrence
	 * @param {integer} [$now=time()]
	 * @return {boolean} True when the availability is not a deal, or the decision time of the occurrence has not come
	 */
	static function slotOpen($availability, $startTime, $now = null)
	{
		$set = self::settingsOf($availability);
		if (!$set) {
			return true;
		}
		return ($now ?: time()) < $startTime - $set['hours'] * 3600;
	}

	/**
	 * What a deal would look like for an occurrence of an availability that has no event yet
	 * @method virtualStatus
	 * @static
	 * @param {Streams_Stream} $availability
	 * @param {integer} $startTime
	 * @param {integer} [$now=time()]
	 * @return {array|null} As status(), or null if the availability does not ask for a deal
	 */
	static function virtualStatus($availability, $startTime, $now = null)
	{
		$set = self::settingsOf($availability);
		if (!$set) {
			return null;
		}
		$minimum = max(1, (int)$availability->getAttribute('peopleMin', 0));
		$deadline = $startTime - $set['hours'] * 3600;
		return array(
			'state' => self::PROPOSED,
			'minimum' => $minimum,
			'booked' => 0,
			'missing' => $minimum,
			'hours' => $set['hours'],
			'confirmAt' => $set['confirmAt'],
			'deadline' => $deadline,
			'startTime' => (int)$startTime,
			'open' => ($now ?: time()) < $deadline,
			'refundable' => true
		);
	}

	/**
	 * Why a booking was refused
	 * @method closedMessage
	 * @static
	 * @param {array} $status As status() gives it
	 * @return {string}
	 */
	static function closedMessage($status)
	{
		return $status['state'] === self::FAILED
			? 'This was cancelled because fewer than ' . $status['minimum'] . ' people booked it.'
			: 'Booking for this closed when its time to decide passed.';
	}

	/**
	 * Refuse a booking for an event whose deal is over
	 * @method assertOpen
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} [$now=time()]
	 * @throws {Calendars_Exception_DealClosed}
	 */
	static function assertOpen($event, $now = null)
	{
		if (!self::state($event)) {
			return;
		}
		// decide it first if its time has come, so that the answer is not out of date
		self::evaluate($event, $now);
		$status = self::status(self::fresh($event) ?: $event, $now);
		if ($status and !$status['open']) {
			throw new Calendars_Exception_DealClosed(array('message' => self::closedMessage($status)));
		}
	}

	/**
	 * Confirm or fail a proposed deal if its time has come, and say how many are still missing when it is close
	 * to the minimum. Safe to call at any time and from several processes: a deal is decided once.
	 * @method evaluate
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} [$now=time()]
	 * @return {string|null} The state after, or null for an event that is not a deal
	 */
	static function evaluate($event, $now = null)
	{
		$now = $now ?: time();
		$event = self::fresh($event);
		if (!$event) {
			return null;
		}
		$state = self::state($event);
		if ($state !== self::PROPOSED) {
			return $state;
		}
		$set = self::normalize($event->getAttribute(self::ATTRIBUTE)) ?: array('hours' => 0, 'confirmAt' => 'minimum');
		$minimum = self::minimum($event);
		$booked = self::booked($event);
		$deadline = self::deadline($event);
		$started = (int)$event->getAttribute('startTime', 0) <= $now;
		$decide = ($deadline !== null && $now >= $deadline) || $started;
		if ($booked >= $minimum and ($set['confirmAt'] === 'minimum' or $decide)) {
			return self::confirm($event, $now);
		}
		if ($decide) {
			if ($started) {
				// leaving an event refunds nothing once it has started, so failing it now would keep everyone's money
				Q::log('Calendars_Deal: ' . $event->name . ' started with ' . $booked . ' of ' . $minimum . ' booked and nobody had decided');
				return self::PROPOSED;
			}
			return self::fail($event, $now);
		}
		self::nudge($event, $minimum - $booked);
		return self::PROPOSED;
	}

	/**
	 * Every proposed deal whose time has come is decided, and every failed one that is not yet closed is closed.
	 * @method sweep
	 * @static
	 * @param {integer} [$now=time()]
	 * @return {array} "confirmed", "failed", "closed" (failed events closed that an earlier run left open),
	 *  "proposed" (still waiting), "late" (proposed, started, and under the minimum, which cannot be refunded),
	 *  "errors" (events that could not be decided this time) and "checked", each a count
	 */
	static function sweep($now = null)
	{
		$now = $now ?: time();
		$result = array('checked' => 0, 'confirmed' => 0, 'failed' => 0, 'closed' => 0, 'proposed' => 0, 'late' => 0, 'errors' => 0);
		$rows = Streams_Stream::select()->where(array(
			'type' => 'Calendars/event',
			'closedTime' => null,
			'attributes like ' => '%"' . self::STATE . '":"' . self::PROPOSED . '"%'
		))->ignoreCache()->fetchDbRows();
		foreach ($rows as $row) {
			++$result['checked'];
			try {
				$state = self::evaluate($row, $now);
			} catch (Exception $e) {
				// one event that cannot be decided now must not stop the rest; the next run tries it again
				++$result['errors'];
				Q::log('Calendars_Deal::sweep: ' . $row->name . ': ' . $e->getMessage());
				continue;
			}
			if (isset($result[$state])) {
				++$result[$state];
			}
			if ($state === self::PROPOSED and (int)$row->getAttribute('startTime', 0) <= $now) {
				++$result['late']; // started under its minimum with nobody having decided; see evaluate()
			}
		}
		// a failed deal that was not closed, because the run that failed it stopped before refunding everyone
		$rows = Streams_Stream::select()->where(array(
			'type' => 'Calendars/event',
			'closedTime' => null,
			'attributes like ' => '%"' . self::STATE . '":"' . self::FAILED . '"%'
		))->ignoreCache()->fetchDbRows();
		foreach ($rows as $row) {
			try {
				if (self::closeFailed($row, $now)) {
					++$result['closed'];
				}
			} catch (Exception $e) {
				++$result['errors'];
				Q::log('Calendars_Deal::sweep: ' . $row->name . ': ' . $e->getMessage());
			}
		}
		return $result;
	}

	/**
	 * Tell the people who booked an event, and the provider's followers, that it needs only a few more
	 * @method nudge
	 * @static
	 * @param {Streams_Stream} $event A proposed event
	 * @param {integer} $missing
	 * @return {boolean} Whether anybody was told
	 */
	static function nudge($event, $missing)
	{
		$within = (int)Q_Config::get('Calendars', 'deals', 'nudgeWhenMissing', 2);
		if ($missing < 1 or $missing > $within) {
			return false;
		}
		$last = $event->getAttribute(self::NUDGED, null);
		if ($last !== null and (int)$last <= $missing) {
			return false; // somebody was told of this many missing, or of fewer
		}
		$changed = self::change($event, function (&$attributes) use ($missing) {
			if (Q::ifset($attributes, self::STATE, null) !== self::PROPOSED) {
				return false;
			}
			$was = Q::ifset($attributes, self::NUDGED, null);
			if ($was !== null and (int)$was <= $missing) {
				return false;
			}
			$attributes[self::NUDGED] = $missing;
			return true;
		});
		if (!$changed) {
			return false;
		}
		$more = array('missing' => $missing, 'minimum' => self::minimum($event), 'deadline' => self::deadline($event));
		foreach (self::customers($event) as $userId) {
			self::tell($userId, 'Calendars/deal/near', $event, $more);
		}
		// the provider's followers hear of it on the category they follow, as they do of a new availability
		$providerId = Calendars_Alerts::providerOf($event);
		if ($providerId) {
			$category = Calendars_Alerts::providerCategory(
				$providerId, Users::isCommunityId($event->publisherId) ? $event->publisherId : null, false
			);
			if ($category) {
				$category->post($event->publisherId, array(
					'type' => 'Calendars/deal/near',
					'instructions' => array_merge($more, array(
						'publisherId' => $event->publisherId,
						'streamName' => $event->name,
						'name' => $event->title,
						'startTime' => (int)$event->getAttribute('startTime', 0)
					))
				), true);
			}
		}
		return true;
	}

	/**
	 * @method confirm
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} [$now=time()]
	 * @return {string} The state, which is confirmed unless another process failed the deal first
	 */
	static function confirm($event, $now = null)
	{
		$now = $now ?: time();
		$changed = self::change($event, function (&$attributes) use ($now) {
			if (Q::ifset($attributes, self::STATE, null) !== self::PROPOSED) {
				return false;
			}
			$attributes[self::STATE] = self::CONFIRMED;
			$attributes[self::DECIDED] = $now;
			return true;
		});
		if ($changed) {
			self::announce($event, self::CONFIRMED, array_merge(self::customers($event), self::staff($event)));
		}
		$fresh = self::fresh($event);
		return $fresh ? self::state($fresh) : self::CONFIRMED;
	}

	/**
	 * Fail a deal: say so, close the event and so refund everyone in full. The process that decides claims the closing in
	 * the same write (see closeFailed), so a sweep that runs at the same moment leaves the closing to it.
	 * @method fail
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} [$now=time()]
	 * @return {string} failed, or the state another process gave the deal first
	 */
	static function fail($event, $now = null)
	{
		$now = $now ?: time();
		$claimed = false;
		$changed = self::change($event, function (&$attributes) use ($now, &$claimed) {
			if (Q::ifset($attributes, self::STATE, null) !== self::PROPOSED) {
				return false;
			}
			$attributes[self::STATE] = self::FAILED;
			$attributes[self::DECIDED] = $now;
			$attributes['state'] = 'closed'; // what the event page checks, as when a host closes an event
			if ((int)Q::ifset($attributes, 'startTime', 0) > $now) {
				// the process that decides also closes the event, so it claims the closing in the same write; a sweep
				// that finds the event failed but open in the meantime would close it before everyone has been told
				$attributes[self::CLOSING] = $now;
				$claimed = true;
			}
			return true;
		});
		$fresh = self::fresh($event);
		if ($changed and $fresh) {
			self::announce($fresh, self::FAILED, array_merge(self::customers($fresh), self::staff($fresh)));
			$closing = $claimed ? self::fresh($event) : null;
			if ($closing) {
				$closing->close($closing->publisherId);
			}
		}
		return $fresh ? self::state($fresh) : self::FAILED;
	}

	/**
	 * Close a failed event, which returns what each customer paid. Only one process does it at a time: the one that
	 * claims the event with the attribute dealClosing. A claim older than five minutes is that of a process that
	 * stopped, and is taken over. Whoever closes it is repeating the refunds that an earlier attempt did not finish,
	 * which is safe because a customer who has left is not refunded again.
	 * @method closeFailed
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} [$now=time()]
	 * @return {boolean} Whether this process closed it
	 */
	static function closeFailed($event, $now = null)
	{
		$now = $now ?: time();
		// read the row as it is before trying to write it: a process that decided the deal has claimed the closing,
		// and a write that finds that out only makes it wait for the locks that process needs
		$event = self::fresh($event);
		if (!$event or self::state($event) !== self::FAILED) {
			return false;
		}
		$since = $event->getAttribute(self::CLOSING, null);
		if ($since !== null and $now - (int)$since < self::CLOSING_SECONDS) {
			return false;
		}
		if ((int)$event->getAttribute('startTime', 0) <= $now) {
			// leaving an event refunds nothing once it has started, so closing it now would keep everyone's money
			Q::log('Calendars_Deal: ' . $event->name . ' failed but had started before it was closed; it needs the provider');
			return false;
		}
		$claimed = self::change($event, function (&$attributes) use ($now) {
			if (Q::ifset($attributes, self::STATE, null) !== self::FAILED) {
				return false;
			}
			$since = Q::ifset($attributes, self::CLOSING, null);
			if ($since !== null and $now - (int)$since < self::CLOSING_SECONDS) {
				return false;
			}
			$attributes[self::CLOSING] = $now;
			return true;
		});
		$fresh = $claimed ? self::fresh($event) : null;
		if (!$fresh) {
			return false;
		}
		$fresh->close($fresh->publisherId);
		return true;
	}

	/**
	 * Post the decision on the event, for pages that are open, and to each person's own reminders stream, where
	 * they are notified
	 * @method announce
	 * @static
	 * @private
	 * @param {Streams_Stream} $event
	 * @param {string} $state
	 * @param {array} $userIds
	 */
	protected static function announce($event, $state, $userIds)
	{
		$event->post($event->publisherId, array(
			'type' => 'Calendars/deal',
			'instructions' => array('state' => $state)
		), true);
		foreach (array_unique($userIds) as $userId) {
			self::tell($userId, 'Calendars/deal/' . $state, $event, array(
				'minimum' => self::minimum($event)
			));
		}
	}

	/**
	 * Post a message to a person's own reminders stream, where they are notified
	 * @method tell
	 * @static
	 * @private
	 */
	protected static function tell($userId, $type, $event, $more)
	{
		try {
			Calendars_Waitlist::remindersStream($userId);
			Streams_Message::post($userId, $userId, 'Calendars/user/reminders', array(
				'type' => $type,
				'instructions' => array_merge(array(
					'publisherId' => $event->publisherId,
					'streamName' => $event->name,
					'name' => $event->title,
					'startTime' => (int)$event->getAttribute('startTime', 0)
				), $more)
			), true);
		} catch (Exception $e) {
			// one person who cannot be told must not stop the others from being told, or the refund
			Q::log('Calendars_Deal::tell: ' . $e->getMessage());
		}
	}

	/**
	 * The event as it is now in the database
	 * @method fresh
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {Streams_Stream|null}
	 */
	static function fresh($event)
	{
		return Streams_Stream::select()->where(array(
			'publisherId' => $event->publisherId,
			'name' => $event->name
		))->ignoreCache()->fetchDbRow() ?: null;
	}

	/**
	 * Change the attributes of an event on the row as it is now, so that a stale copy never writes over a change that
	 * somebody else made, and so that two processes cannot both make the same decision. $callback is given the
	 * attributes by reference and returns whether it changed them. A write the database refuses is tried again.
	 * @method change
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {callable} $callback
	 * @return {boolean} What the callback returned
	 */
	static function change($event, $callback)
	{
		$attempts = 20;
		for ($attempt = 1; ; ++$attempt) {
			try {
				return self::changeOnce($event, $callback);
			} catch (Exception $e) {
				if ($attempt >= $attempts) {
					throw $e;
				}
				usleep(mt_rand(5000, 50000));
			}
		}
	}

	/**
	 * @method changeOnce
	 * @static
	 * @protected
	 */
	protected static function changeOnce($event, $callback)
	{
		$criteria = array('publisherId' => $event->publisherId, 'name' => $event->name);
		$begin = Streams_Stream::begin();
		$commit = Streams_Stream::commit();
		$begin->execute(null, $begin->shard(null, $criteria));
		$changed = false;
		try {
			// a write first, so that the row is locked before it is read (see Calendars_Provider::addToDemand)
			Streams_Stream::update()->set(array('attributes' => new Db_Expression('attributes')))->where($criteria)->execute();
			$row = Streams_Stream::select()->where($criteria)->lock()->ignoreCache()->fetchDbRow();
			if ($row) {
				$attributes = $row->attributes ? json_decode($row->attributes, true) : array();
				$attributes = is_array($attributes) ? $attributes : array();
				$changed = (bool)call_user_func_array($callback, array(&$attributes));
				if ($changed) {
					$json = Q::json_encode($attributes, Q::JSON_FORCE_OBJECT);
					Streams_Stream::update()->set(array('attributes' => $json))->where($criteria)->execute();
					$event->attributes = $json;
				}
			}
			$commit->execute(null, $commit->shard(null, $criteria));
		} catch (Exception $e) {
			try {
				Streams_Stream::rollback()->execute(null, $commit->shard(null, $criteria));
			} catch (Exception $ignored) {
			}
			throw $e;
		}
		return $changed;
	}
}
