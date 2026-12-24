<?php

/**
 * Following a provider, and being told when something new appears near you.
 *
 * Two kinds of category stream carry the news, and a person subscribes to them with the platform's own subscriptions:
 *
 * - The provider's category, `Calendars/availabilities/{providerId}`, published by the community. Every availability
 *   made from one of the provider's services is related to it, so a follower hears about each new one.
 * - The Places streams around a venue. An availability is related to the Places/interest streams of its service
 *   title (the service title is an interest, as it is for events) and to the Places/nearby streams, on a grid of
 *   cells at each distance in the Places/nearby/meters config. An alert is a subscription to the four cells that
 *   contain a circle of one distance around a point, for one interest or for anything.
 *
 * An alert is a stream, `Calendars/alert`, that the user publishes, so that the alerts can be listed and removed.
 * Events are related to the same Places streams when they are created (Calendars_Event::create), so an alert hears
 * about new sessions as well as new availabilities.
 *
 * The messages are posted by Streams when a stream is related to a category. Delivering them is done by the Streams
 * notification pipeline, which runs in the node server.
 * @class Calendars_Alerts
 */
class Calendars_Alerts
{
	/**
	 * The relation type of an availability to the categories it is listed in
	 * @property $relationType
	 * @type string
	 */
	static $relationType = 'Calendars/availability';

	/**
	 * Read level for the category streams that people subscribe to. It is below "participants", so one person
	 * cannot read who else follows a provider or where somebody wants to be told about things.
	 * @property $READ_LEVEL
	 * @type integer
	 */
	const READ_LEVEL = 25;

	/**
	 * The name of the category stream of a provider's availabilities
	 * @method providerCategoryName
	 * @static
	 * @param {string} $providerId
	 * @return {string}
	 */
	static function providerCategoryName($providerId)
	{
		return 'Calendars/availabilities/' . $providerId;
	}

	/**
	 * The community whose categories are used when none is given
	 * @method communityId
	 * @static
	 * @return {string}
	 */
	static function communityId()
	{
		return Users::currentCommunityId() ?: Users::communityId();
	}

	/**
	 * Get the category stream of a provider's availabilities.
	 * @method providerCategory
	 * @static
	 * @param {string} $providerId The user or community that publishes the service
	 * @param {string} [$communityId] Who publishes the category. Defaults to the current community
	 * @param {boolean} [$create=false] Make it if it does not exist
	 * @return {Streams_Stream|null}
	 */
	static function providerCategory($providerId, $communityId = null, $create = false)
	{
		if (!$providerId or $providerId === 'main') {
			throw new Q_Exception_WrongValue(array('field' => 'providerId', 'range' => 'the id of a user or community', 'value' => (string)$providerId));
		}
		$communityId = $communityId ?: self::communityId();
		$name = self::providerCategoryName($providerId);
		$stream = Streams_Stream::fetch($communityId, $communityId, $name);
		if ($stream or !$create) {
			return $stream ?: null;
		}
		$provider = Users_User::fetch($providerId, false);
		return Streams::create($communityId, $communityId, 'Streams/category', array(
			'name' => $name,
			'title' => $provider ? $provider->displayName() : $providerId,
			'readLevel' => self::READ_LEVEL,
			'attributes' => array('providerId' => $providerId)
		), array('skipAccess' => true));
	}

	/**
	 * The provider of a stream: the publisher of the service, whether the stream is the service,
	 * an availability made from it, or an event made from that.
	 * @method providerOf
	 * @static
	 * @param {Streams_Stream} $stream An Assets/service, a Calendars/availability or a Calendars/event
	 * @return {string|null}
	 */
	static function providerOf($stream)
	{
		if ($stream->type === 'Assets/service') {
			return $stream->publisherId;
		}
		if ($stream->type === 'Calendars/event') {
			$service = Calendars_Event::getService($stream);
			return $service ? $service->publisherId : null;
		}
		if ($stream->type === 'Calendars/availability') {
			$service = self::serviceOf($stream);
			return $service ? $service->publisherId : null;
		}
		return null;
	}

	/**
	 * The provider that a request names, either directly or as the provider of a service, availability or event
	 * @method providerFromRequest
	 * @static
	 * @param {array} $r The request fields: providerId, or publisherId and streamName
	 * @return {string}
	 * @throws Q_Exception_RequiredField
	 */
	static function providerFromRequest($r)
	{
		$providerId = Q::ifset($r, 'providerId', null);
		if (!$providerId and !empty($r['publisherId']) and !empty($r['streamName'])) {
			$stream = Streams_Stream::fetch(null, $r['publisherId'], $r['streamName']);
			$providerId = $stream ? self::providerOf($stream) : null;
		}
		if (!$providerId) {
			throw new Q_Exception_RequiredField(array('field' => 'providerId'));
		}
		return $providerId;
	}

	/**
	 * What the follow button needs to know
	 * @method followStatus
	 * @static
	 * @param {string|null} $userId The viewer
	 * @param {string} $providerId
	 * @return {array} array(providerId, name, following, self, followers). The count is a number, not a list
	 */
	static function followStatus($userId, $providerId)
	{
		$provider = Users_User::fetch($providerId, false);
		return array(
			'providerId' => $providerId,
			'name' => $provider ? $provider->displayName() : $providerId,
			'following' => $userId ? self::following($userId, $providerId) : false,
			'self' => $userId === $providerId,
			'followers' => self::followerCount($providerId)
		);
	}

	/**
	 * The service that an availability was made from
	 * @method serviceOf
	 * @static
	 * @param {Streams_Stream} $availability
	 * @return {Streams_Stream|null}
	 */
	static function serviceOf($availability)
	{
		$template = $availability->getAttribute('serviceTemplate');
		$publisherId = Q::ifset($template, 'publisherId', null);
		$streamName = Q::ifset($template, 'streamName', null);
		if ($publisherId and $streamName) {
			$service = Streams_Stream::fetch(null, $publisherId, $streamName);
			if ($service) {
				return $service;
			}
		}
		$relations = Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $availability->publisherId,
			'fromStreamName' => $availability->name,
			'type' => self::$relationType
		))->fetchDbRows();
		foreach ($relations as $relation) {
			if (Q::startsWith($relation->toStreamName, 'Assets/service/')) {
				return Streams_Stream::fetch(null, $relation->toPublisherId, $relation->toStreamName);
			}
		}
		return null;
	}

	/**
	 * Where an availability is, from its location attribute
	 * @method locationOf
	 * @static
	 * @param {Streams_Stream} $availability
	 * @return {array|null} array(latitude, longitude), or null when it has no place, as an online one has not
	 */
	static function locationOf($availability)
	{
		$location = $availability->getAttribute('location');
		$latitude = Q::ifset($location, 'latitude', null);
		$longitude = Q::ifset($location, 'longitude', null);
		if (!is_numeric($latitude) or !is_numeric($longitude)) {
			return null;
		}
		return array((double)$latitude, (double)$longitude);
	}

	/**
	 * Put an availability where people who follow or watch for it will hear of it: in its provider's category, and
	 * in the Places/interest and Places/nearby streams around its venue. It can be called again after the availability
	 * has been edited. What is already related is left alone, so nobody is told twice, and the area streams of
	 * a venue that it no longer uses are dropped.
	 * @method relateAvailability
	 * @static
	 * @param {Streams_Stream} $availability
	 * @param {Streams_Stream} [$service] The service it is made from. Found from the availability when omitted
	 * @return {array} array('provider' => the category name, 'area' => the names of the Places streams it is in)
	 */
	static function relateAvailability($availability, $service = null)
	{
		$service = $service ?: self::serviceOf($availability);
		$result = array('provider' => null, 'area' => array());
		if (!$service) {
			return $result;
		}
		$communityId = $availability->publisherId;
		$options = array('skipAccess' => true, 'weight' => time());

		$category = self::providerCategory($service->publisherId, $communityId, true);
		if (!self::isRelated($availability, $communityId, $category->name)) {
			$availability->relateTo($category, self::$relationType, null, $options);
		}
		$result['provider'] = $category->name;

		// whoever publishes a service has a page, for the services and the directory to point to
		Calendars_Provider::ensure($service->publisherId, $communityId);

		$names = array();
		if ($place = self::locationOf($availability)) {
			list($latitude, $longitude) = $place;
			$create = array('skipAccess' => true);
			// the Places streams are created in the name of whoever is logged in, which a script has no one to be
			self::asCommunity($communityId, function () use ($communityId, $latitude, $longitude, $service, $create, &$names) {
				Calendars_Alerts::limitReadLevel(
					Places_Interest::streams($communityId, $latitude, $longitude, $service->title, $create, $names)
				);
				Calendars_Alerts::limitReadLevel(
					Places_Nearby::streams($communityId, $latitude, $longitude, $create, $names)
				);
			});
		}
		$result['area'] = array_values($names);

		$existing = array();
		$relations = Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $availability->publisherId,
			'fromStreamName' => $availability->name,
			'type' => self::$relationType
		))->fetchDbRows();
		foreach ($relations as $relation) {
			if (Q::startsWith($relation->toStreamName, 'Places/interest/')
			or Q::startsWith($relation->toStreamName, 'Places/nearby/')) {
				$existing[$relation->toStreamName] = $relation->toPublisherId;
			}
		}
		foreach ($existing as $name => $publisherId) {
			if (!in_array($name, $names)) {
				Streams::unrelate(null, $publisherId, $name, self::$relationType,
					$availability->publisherId, $availability->name, array('skipAccess' => true));
			}
		}
		$new = array_values(array_diff($names, array_keys($existing)));
		if ($new) {
			Streams::relate(null, $communityId, $new, self::$relationType,
				$availability->publisherId, $availability->name, $options);
		}
		return $result;
	}

	/**
	 * Run something with the community as the logged in user when nobody is logged in, as a script or a cron job
	 * runs. When somebody is logged in already, it runs as they are, and logs nobody out.
	 * @method asCommunity
	 * @static
	 * @private
	 * @param {string} $communityId
	 * @param {callable} $callback
	 * @return {mixed} What the callback returns
	 */
	private static function asCommunity($communityId, $callback)
	{
		if (Users::loggedInUser(false, false)) {
			return call_user_func($callback);
		}
		$community = Users_User::fetch($communityId, false);
		if (!$community) {
			return call_user_func($callback);
		}
		Users::setLoggedInUser($community);
		try {
			return call_user_func($callback);
		} finally {
			Users::setLoggedInUser(null);
		}
	}

	/**
	 * Whether the availability is already related to the category
	 */
	private static function isRelated($availability, $communityId, $categoryName)
	{
		return (bool)Streams_RelatedTo::select()->where(array(
			'toPublisherId' => $communityId,
			'toStreamName' => $categoryName,
			'type' => self::$relationType,
			'fromPublisherId' => $availability->publisherId,
			'fromStreamName' => $availability->name
		))->fetchDbRow();
	}

	/**
	 * Follow a provider: subscribe to their category, so that each new availability is a message to the follower.
	 * @method follow
	 * @static
	 * @param {string} $userId The follower
	 * @param {string} $providerId The user or community who publishes the services
	 * @param {string} [$communityId] Defaults to the current community
	 * @return {boolean} False for a provider following themselves, which does nothing
	 */
	static function follow($userId, $providerId, $communityId = null)
	{
		if ($userId === $providerId) {
			return false;
		}
		$category = self::providerCategory($providerId, $communityId, true);
		$options = array('skipAccess' => true);
		if ($rule = Calendars_Digest::ruleFor($userId)) {
			$options['rule'] = $rule; // the person wants a summary, not a message for each
		}
		Streams::subscribe($userId, $category->publisherId, array($category->name => $category), $options);
		return true;
	}

	/**
	 * Stop following a provider
	 * @method unfollow
	 * @static
	 * @param {string} $userId
	 * @param {string} $providerId
	 * @param {string} [$communityId]
	 * @return {boolean} Whether the user was following
	 */
	static function unfollow($userId, $providerId, $communityId = null)
	{
		$category = self::providerCategory($providerId, $communityId, false);
		if (!$category or !self::following($userId, $providerId, $communityId)) {
			return false;
		}
		Streams::unsubscribe($userId, $category->publisherId, array($category->name => $category), array(
			'skipAccess' => true, 'leave' => true, 'skipMessage' => true
		));
		return true;
	}

	/**
	 * Whether a user follows a provider
	 * @method following
	 * @static
	 * @param {string} $userId
	 * @param {string} $providerId
	 * @param {string} [$communityId]
	 * @return {boolean}
	 */
	static function following($userId, $providerId, $communityId = null)
	{
		$category = self::providerCategory($providerId, $communityId, false);
		if (!$category or !$userId) {
			return false;
		}
		$participant = new Streams_Participant();
		$participant->publisherId = $category->publisherId;
		$participant->streamName = $category->name;
		$participant->userId = $userId;
		return $participant->retrieve(null, false, array('ignoreCache' => true))
			and $participant->state === 'participating' and $participant->subscribed === 'yes';
	}

	/**
	 * The providers that a user follows
	 * @method followed
	 * @static
	 * @param {string} $userId
	 * @param {string} [$communityId] Defaults to the current community
	 * @return {array} Provider ids, in the order they were followed
	 */
	static function followed($userId, $communityId = null)
	{
		$communityId = $communityId ?: self::communityId();
		$prefix = self::providerCategoryName('');
		$rows = Streams_Participant::select()->where(array(
			'publisherId' => $communityId,
			'streamName' => new Db_Range($prefix, true, false, true),
			'userId' => $userId,
			'state' => 'participating',
			'subscribed' => 'yes'
		))->ignoreCache()->orderBy('insertedTime')->fetchDbRows();
		$result = array();
		foreach ($rows as $row) {
			$result[] = substr($row->streamName, strlen($prefix));
		}
		return $result;
	}

	/**
	 * How many people follow a provider. A count, so a provider sees a number and not who.
	 * @method followerCount
	 * @static
	 * @param {string} $providerId
	 * @param {string} [$communityId]
	 * @return {integer}
	 */
	static function followerCount($providerId, $communityId = null)
	{
		$category = self::providerCategory($providerId, $communityId, false);
		if (!$category) {
			return 0;
		}
		$row = Streams_Participant::select('COUNT(1) c')->where(array(
			'publisherId' => $category->publisherId,
			'streamName' => $category->name,
			'state' => 'participating',
			'subscribed' => 'yes'
		))->ignoreCache()->execute()->fetch(PDO::FETCH_ASSOC);
		return (int)$row['c'];
	}

	/**
	 * The category streams that an alert for a point and a distance subscribes to
	 * @method alertStreams
	 * @static
	 * @param {string} $communityId
	 * @param {double} $latitude
	 * @param {double} $longitude
	 * @param {integer} $meters One of the distances in the Places/nearby/meters config
	 * @param {string} [$interest] The service title to watch for. Everything nearby when empty
	 * @return {array} The streams, by name. They are made when they do not exist
	 */
	static function alertStreams($communityId, $latitude, $longitude, $meters, $interest = null)
	{
		$options = array('forSubscribers' => true, 'meters' => $meters, 'skipAccess' => true);
		$streams = $interest
			? Places_Interest::streams($communityId, $latitude, $longitude, $interest, $options)
			: Places_Nearby::streams($communityId, $latitude, $longitude, $options);
		self::limitReadLevel($streams);
		return $streams;
	}

	/**
	 * Places streams are readable by everyone, participants included, unless told otherwise. Who is subscribed
	 * to the streams around a place says where they are and what they look for, which other people should not be
	 * able to read. So the streams that people subscribe to are lowered to a read level below "participants".
	 * @method limitReadLevel
	 * @static
	 * @param {array} $streams Streams_Stream objects
	 */
	static function limitReadLevel($streams)
	{
		foreach ($streams as $stream) {
			if ($stream->readLevel > self::READ_LEVEL) {
				$stream->readLevel = self::READ_LEVEL;
				$stream->save();
			}
		}
	}

	/**
	 * Tell a user when a service they care about is offered within a distance of a point.
	 * It does nothing new when the user already has the same alert.
	 * @method addAlert
	 * @static
	 * @param {string} $userId
	 * @param {array} $fields
	 * @param {double} $fields.latitude
	 * @param {double} $fields.longitude
	 * @param {integer} $fields.meters One of the distances in the Places/nearby/meters config
	 * @param {string} [$fields.interest] The service title. Anything nearby when empty
	 * @param {string} [$fields.label] What to call the place, for the list of alerts
	 * @param {string} [$fields.communityId] Defaults to the current community
	 * @return {Streams_Stream} The Calendars/alert stream, published by the user
	 * @throws Q_Exception_WrongValue, Q_Exception_RequiredField, Q_Exception when the user has too many alerts
	 */
	static function addAlert($userId, $fields)
	{
		foreach (array('latitude', 'longitude', 'meters') as $field) {
			if (!isset($fields[$field]) or !is_numeric($fields[$field])) {
				throw new Q_Exception_RequiredField(array('field' => $field));
			}
		}
		$latitude = (double)$fields['latitude'];
		$longitude = (double)$fields['longitude'];
		$meters = (int)$fields['meters'];
		if ($latitude < -90 or $latitude > 90) {
			throw new Q_Exception_WrongValue(array('field' => 'latitude', 'range' => 'between -90 and 90', 'value' => $latitude));
		}
		if ($longitude < -180 or $longitude > 180) {
			throw new Q_Exception_WrongValue(array('field' => 'longitude', 'range' => 'between -180 and 180', 'value' => $longitude));
		}
		$distances = Q_Config::expect('Places', 'nearby', 'meters');
		if (!in_array($meters, $distances)) {
			throw new Q_Exception_WrongValue(array('field' => 'meters', 'range' => implode(', ', $distances), 'value' => $meters));
		}
		$interest = trim((string)Q::ifset($fields, 'interest', ''));
		if (mb_strlen($interest) > 100) {
			throw new Q_Exception_WrongValue(array('field' => 'interest', 'range' => 'up to 100 characters', 'value' => mb_substr($interest, 0, 20) . '...'));
		}
		$label = mb_substr(trim((string)Q::ifset($fields, 'label', '')), 0, 100);
		$communityId = Q::ifset($fields, 'communityId', null) ?: self::communityId();

		$streams = self::alertStreams($communityId, $latitude, $longitude, $meters, $interest ?: null);
		$names = array_keys($streams);
		sort($names);

		$existing = self::alerts($userId);
		foreach ($existing as $alert) {
			$known = $alert['streams'];
			sort($known);
			if ($known === $names) {
				return Streams_Stream::fetch($userId, $userId, $alert['streamName']);
			}
		}
		$max = (int)Q_Config::get('Calendars', 'alerts', 'max', 20);
		if (count($existing) >= $max) {
			throw new Q_Exception("You can have up to $max alerts. Remove one to add another.", 'alerts');
		}

		$alert = Streams::create($userId, $userId, 'Calendars/alert', array(
			'title' => $interest ?: 'Anything',
			'attributes' => array(
				'interest' => $interest,
				'latitude' => $latitude,
				'longitude' => $longitude,
				'meters' => $meters,
				'label' => $label,
				'communityId' => $communityId,
				'streams' => $names
			)
		), array('skipAccess' => true));
		$options = array('skipAccess' => true);
		if ($rule = Calendars_Digest::ruleFor($userId)) {
			$options['rule'] = $rule;
		}
		Streams::subscribe($userId, $communityId, $streams, $options);
		return $alert;
	}

	/**
	 * The alerts of a user
	 * @method alerts
	 * @static
	 * @param {string} $userId
	 * @return {array} A list of array(streamName, interest, latitude, longitude, meters, label, communityId, streams), oldest first
	 */
	static function alerts($userId)
	{
		$rows = Streams_Stream::select()->where(array(
			'publisherId' => $userId,
			'type' => 'Calendars/alert',
			'closedTime' => null
		))->orderBy('insertedTime', true)->ignoreCache()->fetchDbRows();
		$result = array();
		foreach ($rows as $row) {
			$stream = Streams_Stream::fetch($userId, $userId, $row->name);
			$result[] = array(
				'streamName' => $row->name,
				'interest' => (string)$stream->getAttribute('interest', ''),
				'latitude' => (double)$stream->getAttribute('latitude'),
				'longitude' => (double)$stream->getAttribute('longitude'),
				'meters' => (int)$stream->getAttribute('meters'),
				'label' => (string)$stream->getAttribute('label', ''),
				'communityId' => $stream->getAttribute('communityId'),
				'streams' => (array)$stream->getAttribute('streams', array())
			);
		}
		return $result;
	}

	/**
	 * The alerts of a user and the distances to choose from, as the page's slot "alerts" gives them
	 * @method alertsSlot
	 * @static
	 * @param {string} $userId
	 * @return {array} array(alerts, meters)
	 */
	static function alertsSlot($userId)
	{
		return array(
			'alerts' => self::alerts($userId),
			'meters' => Q_Config::expect('Places', 'nearby', 'meters')
		);
	}

	/**
	 * Remove an alert. The user stays subscribed to a cell that another of their alerts uses.
	 * @method removeAlert
	 * @static
	 * @param {string} $userId
	 * @param {string} $streamName The name of the Calendars/alert stream
	 * @return {boolean} Whether there was such an alert
	 */
	static function removeAlert($userId, $streamName)
	{
		$stream = Streams_Stream::fetch($userId, $userId, $streamName);
		if (!$stream or $stream->type !== 'Calendars/alert' or $stream->closedTime) {
			return false;
		}
		$communityId = $stream->getAttribute('communityId');
		$names = (array)$stream->getAttribute('streams', array());
		$stream->close($userId);
		$inUse = array();
		foreach (self::alerts($userId) as $alert) {
			if ($alert['streamName'] !== $streamName and $alert['communityId'] === $communityId) {
				$inUse = array_merge($inUse, $alert['streams']);
			}
		}
		$drop = array_values(array_diff($names, $inUse));
		if ($drop) {
			Streams::unsubscribe($userId, $communityId, $drop, array(
				'skipAccess' => true, 'leave' => true, 'skipMessage' => true
			));
		}
		return true;
	}
}
