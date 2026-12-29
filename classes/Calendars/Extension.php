<?php

/**
 * @module Calendars
 */

/**
 * An optional module of an event, turned on by its host.
 *
 * Each extension keeps its data in a stream of its own, related to the event
 * with type "Calendars/event/extension", because event attributes and
 * participant extra are too small to hold it. Apps choose which extensions
 * they offer in Calendars/event/extensions config.
 *
 * These streams are private. Clients read and change them through
 * Calendars/extensions, which checks access against the event.
 *
 * @class Calendars_Extension
 */
abstract class Calendars_Extension
{
	const RELATION = 'Calendars/event/extension';

	/**
	 * Posted on the event so open pages reload an extension. Subscription
	 * filters skip "Streams/" types, so this notifies nobody.
	 */
	const LIVE_MESSAGE = 'Streams/extension/updated';

	protected $name;

	static function available()
	{
		$result = array();
		foreach (Q_Config::get('Calendars', 'event', 'extensions', array()) as $name => $info) {
			if ($info and class_exists($info['class'])) {
				$result[$name] = $info;
			}
		}
		return $result;
	}

	/**
	 * @method get
	 * @static
	 * @return {Calendars_Extension}
	 */
	static function get($name)
	{
		$all = self::available();
		if (!isset($all[$name])) {
			throw new Q_Exception_WrongValue(array(
				'field' => 'extension', 'range' => implode(', ', array_keys($all))
			));
		}
		$class = $all[$name]['class'];
		$extension = new $class();
		$extension->name = $name;
		return $extension;
	}

	/**
	 * The extensions which are turned on for an event
	 * @return {array} name => array(Calendars_Extension, Streams_Stream)
	 */
	static function enabled($event)
	{
		$relations = Streams_RelatedTo::select()->where(array(
			'toPublisherId' => $event->publisherId,
			'toStreamName' => $event->name,
			'type' => self::RELATION
		))->orderBy('weight', true)->fetchDbRows();

		$result = array();
		$all = self::available();
		foreach ($relations as $r) {
			foreach ($all as $name => $info) {
				if (!Q::startsWith($r->fromStreamName, "$name/")) {
					continue;
				}
				$stream = Streams_Stream::fetch('', $r->fromPublisherId, $r->fromStreamName);
				if ($stream) {
					$result[$name] = array(self::get($name), $stream);
				}
			}
		}
		return $result;
	}

	function stream($event)
	{
		$enabled = self::enabled($event);
		return isset($enabled[$this->name]) ? $enabled[$this->name][1] : null;
	}

	/**
	 * Create a private stream belonging to this extension and relate it
	 */
	protected function createStream($publisherId, $type, $attributes, $title, $category, $relationType, $weight)
	{
		$stream = Streams::create($publisherId, $publisherId, $type, array(
			'title' => $title,
			'attributes' => $attributes,
			'readLevel' => 0,
			'writeLevel' => 0,
			'adminLevel' => 0,
			'skipAccess' => true
		));
		Streams::relate(
			$publisherId, $category->publisherId, $category->name, $relationType,
			$stream->publisherId, $stream->name,
			array('skipAccess' => true, 'skipMessageTo' => true, 'weight' => $weight)
		);
		return $stream;
	}

	protected function removeStream($stream, $category, $relationType)
	{
		Streams::unrelate(
			null, $category->publisherId, $category->name, $relationType,
			$stream->publisherId, $stream->name,
			array('skipAccess' => true, 'skipMessageTo' => true)
		);
		$stream->closedTime = new Db_Expression('CURRENT_TIMESTAMP');
		$stream->save();
	}

	/**
	 * Turn the extension on
	 */
	function enable($event, $settings, $userId, $skipAnnounce = false)
	{
		if ($this->stream($event)) {
			return $this->update($event, $settings, $userId);
		}
		$settings = $this->sanitize($settings);
		$stream = $this->createStream(
			$event->publisherId, $this->name, $this->attributes($settings), $this->name,
			$event, self::RELATION, count(self::enabled($event)) + 1
		);
		$this->apply($event, $stream, $settings);
		if (!$skipAnnounce) {
			$this->changed($event, $userId);
		}
	}

	function update($event, $settings, $userId)
	{
		$stream = $this->requireStream($event);
		$settings = $this->sanitize($settings);
		foreach ($this->attributes($settings) as $k => $v) {
			$stream->setAttribute($k, $v);
		}
		$stream->save();
		$this->apply($event, $stream, $settings);
		$this->changed($event, $userId);
	}

	function disable($event, $userId)
	{
		$stream = $this->requireStream($event);
		$this->release($event, $stream);
		$this->removeStream($stream, $event, self::RELATION);
		$this->changed($event, $userId);
	}

	protected function requireStream($event)
	{
		$stream = $this->stream($event);
		if (!$stream) {
			throw new Q_Exception_MissingObject(array('name' => $this->name));
		}
		return $stream;
	}

	/**
	 * Notify guests that the host changed something, and reload open pages
	 */
	protected function changed($event, $userId)
	{
		self::live($event, $userId, $this->name);
		Calendars_Edit::announce($event, $userId, array($this->name => true));
	}

	static function live($event, $userId, $name)
	{
		$event->post($userId, array(
			'type' => self::LIVE_MESSAGE,
			'instructions' => array('extension' => $name)
		), true);
	}

	/**
	 * Called when a guest leaves the event
	 */
	static function leaveAll($event, $userId)
	{
		foreach (self::enabled($event) as $name => $pair) {
			list($extension, $stream) = $pair;
			if ($extension->leave($event, $stream, $userId)) {
				self::live($event, $userId, $name);
			}
		}
	}

	/**
	 * Called before an event which has not started is closed
	 */
	static function releaseAll($event)
	{
		foreach (self::enabled($event) as $pair) {
			$pair[0]->release($event, $pair[1]);
		}
	}

	/**
	 * Give the next occurrence of a recurring event the same settings,
	 * with nothing claimed or donated yet
	 */
	static function copyAll($fromEvent, $toEvent, $userId)
	{
		foreach (self::enabled($fromEvent) as $pair) {
			$pair[0]->enable($toEvent, $pair[0]->settings($pair[1]), $userId, true);
		}
	}

	/**
	 * Check what a guest chose while answering, before the answer is saved.
	 * Throw to refuse the answer.
	 * @param {array|null} $data null if the client sent nothing
	 */
	function validateRsvp($event, $stream, $userId, $data, $going) {}

	function saveRsvp($event, $stream, $userId, $data, $going) {}

	/** @return {boolean} whether anything changed */
	function leave($event, $stream, $userId) { return false; }

	/** Undo what guests did, when the extension or event goes away */
	function release($event, $stream) {}

	/** Clean up settings received from a client */
	abstract function sanitize($settings);

	/** Attributes to store on the extension stream */
	abstract function attributes($settings);

	/** The settings, in the form sanitize() accepts */
	abstract function settings($stream);

	/** Apply settings which are not attributes */
	protected function apply($event, $stream, $settings) {}

	/** What to show to $userId */
	abstract function data($event, $stream, $userId, $isAdmin);

	static function text($key, $params = array())
	{
		$text = Q_Text::get('Calendars/content');
		return Q::interpolate(Q::ifset($text, 'event', 'extensions', $key, $key), $params);
	}
}
