<?php

/**
 * @module Calendars
 */

/**
 * Collect Credits for an event. A contribution moves Credits from the guest to
 * the event's publisher, and is recorded on the guest's participant row in the
 * fundraiser stream. Contributions are returned if the fundraiser is turned off
 * or the event is closed before it starts.
 * @class Calendars_Fundraise
 * @extends Calendars_Extension
 */
class Calendars_Fundraise extends Calendars_Extension
{
	const REASON = 'Calendars/fundraise';

	function sanitize($settings)
	{
		$goal = (int)Q::ifset($settings, 'goal', 0);
		if ($goal < 1 or $goal > 10000000) {
			throw new Q_Exception(self::text('BadGoal'));
		}
		return array(
			'goal' => $goal,
			'purpose' => mb_substr(trim((string)Q::ifset($settings, 'purpose', '')), 0, 100, 'UTF-8')
		);
	}

	function attributes($settings)
	{
		return $settings;
	}

	function settings($stream)
	{
		return array(
			'goal' => (int)$stream->getAttribute('goal'),
			'purpose' => (string)$stream->getAttribute('purpose')
		);
	}

	private function contributions($stream)
	{
		$rows = Streams_Participant::select()->where(array(
			'publisherId' => $stream->publisherId,
			'streamName' => $stream->name
		))->fetchDbRows();
		$result = array();
		foreach ($rows as $row) {
			if ($amount = (int)$row->getExtra('amount', 0)) {
				$result[$row->userId] = $amount;
			}
		}
		return $result;
	}

	function data($event, $stream, $userId, $isAdmin)
	{
		$contributions = $this->contributions($stream);
		$people = array();
		foreach ($contributions as $uid => $amount) {
			// amounts are only shown to the host and to the giver
			$people[] = ($isAdmin or $uid === $userId)
				? array('userId' => $uid, 'amount' => $amount)
				: array('userId' => $uid);
		}
		return array_merge($this->settings($stream), array(
			'raised' => array_sum($contributions),
			'mine' => Q::ifset($contributions, $userId, 0),
			'balance' => $userId ? Assets_Credits::amount(null, $userId) : 0,
			'people' => $people
		));
	}

	function contribute($event, $userId, $amount)
	{
		$stream = $this->requireStream($event);
		$amount = (int)$amount;
		if ($amount < 1 or $amount > 10000000) {
			throw new Q_Exception(self::text('BadAmount'));
		}
		if ($userId === $event->publisherId) {
			throw new Q_Exception(self::text('HostCannotContribute'));
		}
		Assets_Credits::transfer(null, $amount, self::REASON, $event->publisherId, $userId, array(
			'toPublisherId' => $event->publisherId,
			'toStreamName' => $event->name,
			'fromPublisherId' => $stream->publisherId,
			'fromStreamName' => $stream->name
		));
		$total = $amount + Q::ifset($this->contributions($stream), $userId, 0);
		$stream->join(array(
			'userId' => $userId,
			'skipAccess' => true,
			'extra' => array('amount' => $total)
		));
		self::live($event, $userId, $this->name);
	}

	function release($event, $stream)
	{
		foreach ($this->contributions($stream) as $userId => $amount) {
			Assets_Credits::transfer(null, $amount, self::REASON, $userId, $event->publisherId, array(
				'toPublisherId' => $event->publisherId,
				'toStreamName' => $event->name
			));
			$participant = new Streams_Participant();
			$participant->publisherId = $stream->publisherId;
			$participant->streamName = $stream->name;
			$participant->userId = $userId;
			if ($participant->retrieve()) {
				$participant->setExtra('amount', 0);
				$participant->save();
			}
		}
	}
}
