<?php

/**
 * @module Calendars
 */

/**
 * A list of things to bring. Each item is a stream, and a guest claims an item
 * by joining it. The participant's "note" extra can say which brand, etc.
 * @class Calendars_Bring
 * @extends Calendars_Extension
 */
class Calendars_Bring extends Calendars_Extension
{
	const ITEM = 'Calendars/bring/item';
	const ITEMS = 'Calendars/bring/items';
	const MAX_ITEMS = 50;

	function sanitize($settings)
	{
		$items = array();
		foreach ((array)Q::ifset($settings, 'items', array()) as $item) {
			$title = mb_substr(trim((string)Q::ifset($item, 'title', '')), 0, 100, 'UTF-8');
			if ($title === '') {
				continue;
			}
			$items[] = array(
				'name' => Q::ifset($item, 'name', null),
				'title' => $title,
				'howMany' => max(0, (int)Q::ifset($item, 'howMany', 0))
			);
		}
		if (!$items or count($items) > self::MAX_ITEMS) {
			throw new Q_Exception(self::text('BadItems', array('max' => self::MAX_ITEMS)));
		}
		return array(
			'minPerPerson' => max(0, min(2, (int)Q::ifset($settings, 'minPerPerson', 0))),
			'allowGuestItems' => filter_var(Q::ifset($settings, 'allowGuestItems', false), FILTER_VALIDATE_BOOLEAN),
			'items' => $items
		);
	}

	function attributes($settings)
	{
		return array(
			'minPerPerson' => $settings['minPerPerson'],
			'allowGuestItems' => $settings['allowGuestItems']
		);
	}

	function settings($stream)
	{
		$items = array();
		foreach ($this->items($stream) as $item) {
			$items[] = array(
				'title' => $item->title,
				'howMany' => (int)$item->getAttribute('howMany', 0)
			);
		}
		return array(
			'minPerPerson' => (int)$stream->getAttribute('minPerPerson', 0),
			'allowGuestItems' => (bool)$stream->getAttribute('allowGuestItems', false),
			'items' => $items
		);
	}

	/**
	 * @return {array} name => Streams_Stream, in list order
	 */
	function items($list)
	{
		$relations = Streams_RelatedTo::select()->where(array(
			'toPublisherId' => $list->publisherId,
			'toStreamName' => $list->name,
			'type' => self::ITEMS
		))->orderBy('weight', true)->fetchDbRows();
		$result = array();
		foreach ($relations as $r) {
			$item = Streams_Stream::fetch('', $r->fromPublisherId, $r->fromStreamName);
			if ($item) {
				$result[$item->name] = $item;
			}
		}
		return $result;
	}

	function claims($item)
	{
		$rows = Streams_Participant::select()->where(array(
			'publisherId' => $item->publisherId,
			'streamName' => $item->name,
			'state' => 'participating'
		))->orderBy('insertedTime', true)->fetchDbRows();
		$result = array();
		foreach ($rows as $row) {
			$result[$row->userId] = (string)$row->getExtra('note', '');
		}
		return $result;
	}

	private function createItem($list, $title, $howMany, $weight)
	{
		return $this->createStream(
			$list->publisherId, self::ITEM, array('howMany' => $howMany), $title,
			$list, self::ITEMS, $weight
		);
	}

	protected function apply($event, $list, $settings)
	{
		$existing = $this->items($list);
		$weight = 0;
		foreach ($settings['items'] as $item) {
			++$weight;
			$name = $item['name'];
			if ($name and isset($existing[$name])) {
				$stream = $existing[$name];
				unset($existing[$name]);
				$stream->title = $item['title'];
				$stream->setAttribute('howMany', $item['howMany']);
				$stream->save();
				Streams_RelatedTo::update()->set(array('weight' => $weight))->where(array(
					'toPublisherId' => $list->publisherId,
					'toStreamName' => $list->name,
					'type' => self::ITEMS,
					'fromPublisherId' => $stream->publisherId,
					'fromStreamName' => $stream->name
				))->execute();
			} else {
				$this->createItem($list, $item['title'], $item['howMany'], $weight);
			}
		}
		foreach ($existing as $removed) {
			foreach (array_keys($this->claims($removed)) as $userId) {
				$this->notifyRemoved($event, $removed, $userId);
			}
			$this->removeStream($removed, $list, self::ITEMS);
		}
	}

	private function notifyRemoved($event, $item, $userId)
	{
		Calendars_Event::remindersStream($userId)->post($event->publisherId, array(
			'type' => 'Calendars/bring/removed',
			'instructions' => array(
				'item' => $item->title,
				'eventTitle' => $event->title,
				'url' => $event->url(),
				'link' => $event->url()
			)
		), true);
	}

	/**
	 * Tell the other guests what someone is now bringing
	 */
	private function announceClaims($event, $userId, $titles)
	{
		$event->post($userId, array(
			'type' => 'Calendars/bring/claimed',
			'instructions' => array(
				'items' => implode(', ', $titles),
				'eventTitle' => $event->title
			)
		), true);
	}

	/**
	 * The titles of the items chosen in an RSVP, for the "is coming" message
	 */
	function titles($list, $data)
	{
		$items = $this->items($list);
		$result = array();
		foreach ($this->chosen($data) as $name => $note) {
			if (isset($items[$name])) {
				$result[] = $items[$name]->title;
			}
		}
		return $result;
	}

	function data($event, $list, $userId, $isAdmin)
	{
		$items = array();
		foreach ($this->items($list) as $item) {
			$claims = array();
			foreach ($this->claims($item) as $uid => $note) {
				$claims[] = array('userId' => $uid, 'note' => $note);
			}
			$items[] = array(
				'name' => $item->name,
				'title' => $item->title,
				'howMany' => (int)$item->getAttribute('howMany', 0),
				'claims' => $claims
			);
		}
		return array(
			'minPerPerson' => (int)$list->getAttribute('minPerPerson', 0),
			'allowGuestItems' => (bool)$list->getAttribute('allowGuestItems', false),
			'items' => $items
		);
	}

	/**
	 * How many of the required items this user can still choose
	 */
	private function required($list, $userId)
	{
		$open = 0;
		foreach ($this->items($list) as $item) {
			$claims = $this->claims($item);
			$howMany = (int)$item->getAttribute('howMany', 0);
			if (!$howMany or isset($claims[$userId]) or count($claims) < $howMany) {
				++$open;
			}
		}
		return min($open, (int)$list->getAttribute('minPerPerson', 0));
	}

	private function mine($list, $userId)
	{
		$result = array();
		foreach ($this->items($list) as $name => $item) {
			$claims = $this->claims($item);
			if (isset($claims[$userId])) {
				$result[$name] = $claims[$userId];
			}
		}
		return $result;
	}

	/**
	 * $data is array('items' => array(array('name' => ..., 'note' => ...)))
	 */
	private function chosen($data)
	{
		$result = array();
		foreach ((array)Q::ifset($data, 'items', array()) as $item) {
			if (!empty($item['name'])) {
				$result[$item['name']] = mb_substr(trim((string)Q::ifset($item, 'note', '')), 0, 100, 'UTF-8');
			}
		}
		return $result;
	}

	function validateRsvp($event, $list, $userId, $data, $going)
	{
		$items = $this->items($list);
		$chosen = isset($data) ? $this->chosen($data) : $this->mine($list, $userId);
		foreach ($chosen as $name => $note) {
			if (!isset($items[$name])) {
				throw new Q_Exception(self::text('ItemGone'));
			}
			$claims = $this->claims($items[$name]);
			$howMany = (int)$items[$name]->getAttribute('howMany', 0);
			if ($howMany and !isset($claims[$userId]) and count($claims) >= $howMany) {
				throw new Q_Exception(self::text('ItemTaken', array('item' => $items[$name]->title)));
			}
		}
		$required = $this->required($list, $userId);
		if ($going === 'yes' and count($chosen) < $required) {
			throw new Q_Exception(self::text('ChooseAtLeast', array('count' => $required)));
		}
	}

	function saveRsvp($event, $list, $userId, $data, $going, $announced = false)
	{
		if (!isset($data)) {
			return;
		}
		$chosen = $this->chosen($data);
		$changed = false;
		$added = array();
		foreach ($this->items($list) as $name => $item) {
			$claims = $this->claims($item);
			if (isset($chosen[$name])) {
				if (!isset($claims[$userId]) or $claims[$userId] !== $chosen[$name]) {
					if (!isset($claims[$userId])) {
						$added[] = $item->title;
					}
					$this->claim($item, $userId, $chosen[$name]);
					$changed = true;
				}
			} else if (isset($claims[$userId])) {
				$item->leave(array('userId' => $userId, 'skipAccess' => true));
				$changed = true;
			}
		}
		if ($changed) {
			self::live($event, $userId, $this->name);
		}
		if ($added and !$announced and $going !== 'no') {
			$this->announceClaims($event, $userId, $added);
		}
	}

	/**
	 * Join an item, holding a lock so two guests can't take the last place
	 */
	private function claim($item, $userId, $note)
	{
		$locked = Streams_Stream::fetch('', $item->publisherId, $item->name);
		$locked->retrieve('*', true, array('begin' => true, 'rollbackIfMissing' => true));
		try {
			// SQLite has no SELECT ... FOR UPDATE, so take its write lock too
			Streams_Stream::update()
				->set(array('messageCount' => new Db_Expression('messageCount')))
				->where(array('publisherId' => $item->publisherId, 'name' => $item->name))
				->execute();
			$claims = $this->claims($item);
			$howMany = (int)$item->getAttribute('howMany', 0);
			if ($howMany and !isset($claims[$userId]) and count($claims) >= $howMany) {
				throw new Q_Exception(self::text('ItemTaken', array('item' => $item->title)));
			}
			$item->join(array(
				'userId' => $userId,
				'skipAccess' => true,
				'extra' => array('note' => $note)
			));
			$locked->executeCommit();
		} catch (Exception $e) {
			$locked->executeRollback();
			throw $e;
		}
	}

	/**
	 * A guest adds an item to the list, if the host allows it
	 */
	function addItem($event, $userId, $title)
	{
		$list = $this->requireStream($event);
		if (!$list->getAttribute('allowGuestItems', false)) {
			throw new Users_Exception_NotAuthorized();
		}
		$title = mb_substr(trim($title), 0, 100, 'UTF-8');
		$items = $this->items($list);
		if ($title === '' or count($items) >= self::MAX_ITEMS) {
			throw new Q_Exception(self::text('BadItems', array('max' => self::MAX_ITEMS)));
		}
		$item = $this->createItem($list, $title, 0, count($items) + 1);
		$this->claim($item, $userId, '');
		self::live($event, $userId, $this->name);
		$this->announceClaims($event, $userId, array($title));
	}

	function leave($event, $list, $userId)
	{
		$changed = false;
		foreach ($this->mine($list, $userId) as $name => $note) {
			$item = Streams_Stream::fetch('', $list->publisherId, $name);
			$item->leave(array('userId' => $userId, 'skipAccess' => true));
			$changed = true;
		}
		return $changed;
	}
}
