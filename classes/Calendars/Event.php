<?php
/**
 * @module Calendars
 */
/**
 * Class for dealing with calendar events
 * 
 * @class Calendars_Event
 */
class Calendars_Event extends Base_Calendars_Event
{
    /**
    * Call-scope registry used as a re-entrancy / duplicate-call guard.
    *
    * This static store tracks which operations are currently executing (optionally
    * keyed by a generated scope key), allowing callers to decide whether to invoke
    * a method again or skip it to avoid duplicate or recursive processing.
    *
    * Typical lifecycle:
    * - On method entry: set `$callScope[$op][$scopeKey] = <args or metadata>`
    * - On method exit (always, via try/finally): unset that entry
    *
    * @property {Object} callScope
    * @static
    */
    public static $callScope = array();

	static function defaultDuration()
	{
		return Q_Config::expect('Calendars', 'events', 'defaults', 'duration');
	}
	
	static function defaultListingDuration()
	{
		return Q_Config::expect('Calendars', 'events', 'listing', 'duration');
	}
	
	/**
	 * Gets the eventId from the request
	 * @method requestedId
	 * @static
	 * @return {string}
	 */
	static function requestedId()
	{
		$uri = Q_Dispatcher::uri();
		return Q::ifset($_REQUEST, 'eventId', Q::ifset($uri, 'eventId', null));
	}
	
	/**
	 * Gets event info to send to clients in iCal and other formats.
	 * The events are in the UTC time zone, unless a time zone is specified
	 * @method info
	 * @static
	 * @param {Streams_Stream} $stream - Calendars/event stream
	 * @param {string} [$timezoneName] - name of time zone to use, instead of location time zone
	 * @return {array} An array of possible keys:
	 * 	'publisherId', 'streamName',
	 * 	'startTime', 'endTime', 'start', 'end', 'timezone', 'timezoneName'
	 * 	'title', 'content', 'url', 'address'
	 */
	static function info($stream, $timezoneName=null)
	{
		$url = $stream->url();
		$duration = Calendars_Event::defaultDuration();
		$title = $stream->title;
		$location = Places_Location::fromStream($stream);
		$address = Q::ifset($location, "address", null);
		$startTime = (int)$stream->getAttribute('startTime', 0);
		$endTime = $stream->getAttribute('endTime', $startTime + $duration);
		$timezoneName = $timezoneName ?: $stream->getAttribute('timezoneName', 'UTC');

		$dt = new DateTime("now", new DateTimeZone($timezoneName));

		$start = $startTime ? $dt->setTimestamp($startTime)->format('Ymd\THis') : '';
		$end = $endTime ? $dt->setTimestamp($endTime)->format('Ymd\THis') : '';
		$createdTime = $dt->setTimestamp(time())->format('Ymd\THis');
		$publisherId = $stream->publisherId;
		$streamName = $stream->name;
		$content = $stream->content;
		return @compact(
			'publisherId', 'streamName',
			'startTime', 'endTime', 'start', 'end', 'timezoneName', 'timezoneName',
			'title', 'content', 'url', 'address', 'createdTime'
		);
	}
	
	/**
	 * Check if user have permissions to edit events in some community
	 * @method isAdmin
	 * @param {string} $userId if null - logged user id
	 * @param {string} $communityId if null - current community
	 * @return bool
	 */
	static function isAdmin ($userId = null, $communityId = null) {
		if (empty($userId)) {
			$user = Users::loggedInUser(false, false);
			if ($user) {
				$userId = $user->id;
			} else {
				return false;
			}
		}

		if (empty($communityId)) {
			$communityId = Users::currentCommunityId(true);
		}

		// labels allowed to edit recurring category
		$labels = array_map(function($value){
			return Q::interpolate($value, array('app' => Q::app()));
		}, (array)Q_Config::expect("Calendars", "events", "admins"));

		// check if user have permissions to edit recurring category
		return (bool)Users::roles($communityId, $labels, array(), $userId);
	}
	/**
	 * Get all the Calendars/event streams the user is participating in,
	 * as related to their "Calendars/participating/events" category stream.
	 * @method participating
	 * @param {string} $userId
	 * @param {integer} $fromTime The earliest endTime of the stream
	 * @param {integer} $untilTime The earliest startTime of the stream
	 * @param {string|array} [$going] Filter by either "yes" or "no" or "maybe"
	 * @param {array} [$options] Options to pass to Streams::participating()
	 *  and Streams::related(). For example you can pass "dontFilterUsers",
	 *  but don't pass "limit" because we apply a customer filter.
	 * @return {array} The streams, filtered by the above parameters
	 */
	static function participating(
		$userId = null,
		$fromTime = null,
		$untilTime = null,
		$going = null,
		$options = array()
	) {
		if (!isset($userId)) {
			$userId = Users::loggedInUser(true)->id;
		}
		if (is_string($going)) {
			$going = array($going);
		}
		$options = array_merge($options, array(
			'filter' => function ($relations) use ($going, $fromTime, $untilTime) {
				$result = array();
				foreach ($relations as $r) {
					$startTime = $r->getExtra('startTime');
					$duration = Calendars_Event::defaultDuration();
					$endTime = $r->getExtra('endTime', $startTime + $duration);
					if (($fromTime and $endTime < $fromTime)
					or ($untilTime and $startTime > $untilTime)
					or ($going !== null and !in_array($r->getExtra('going', 'no'), $going))) {
						continue;
					}
					$result[] = $r;
				}
				return $result;
			}
		));
		return Streams::participating("Calendars/event", $options);
	}

	/**
	 * Join random users to events with participants less than $lessThan
	 * @method joinRandomUsers
	 * @param {integer} [$lessThan=5] Events with more than this amount of participants will ignored.
	 * @param {string} [$publisherId]
	 * @param {array} [$streamName]
	 *
	 * @return {array} with keys "event" and "participant"
	 */
	static function joinRandomUsers($lessThan = 5, $publisherId=null, $streamName=array()) {
		$currentCommunityId = Users::currentCommunityId();
		Q_Config::set('Streams', 'db', 'limits', 'stream', 1000);
		if (!empty($publisherId) && !empty($streamName)) {
			$events = Streams::fetch($publisherId, $publisherId, $streamName);
		} else {
			$events = Streams::related($currentCommunityId, $currentCommunityId, "Calendars/calendar/main", true, array(
				'type' => 'Calendars/events',
				'weight' => new Db_Range(time(), false, false, null),
				'limit' => 1000
			))[1];
		}

		$users = Users_User::select()->where(array('username' => '', 'sessionCount > ' => 1))->fetchDbRows();

		if(empty($events) || !is_array($events)) {
			return;
		}

		// pause offline notifications
		Streams_Notification::pause();

		foreach ($events as $event) {
			if (!empty($event->closedTime)) {
				continue;
			}

			// check whether events have max participated users
			$participated = Streams_Participant::select("count(*) as res")
				->where(array(
					"streamName" => $event->name,
					"extra like " => '%"going":"yes"%'
				))
				->execute()
				->fetchAll(PDO::FETCH_ASSOC)[0]["res"];

			if ($participated >= $lessThan) {
				continue;
			}

			$randomAmount = rand(5, 10);

			shuffle($users);

			foreach ($users as $user) {
				if ($randomAmount <= 0) {
					break;
				}
				$participated = Streams_Participant::select("count(*) as res")
					->where(array(
						"streamName" => $event->name,
						"extra like " => '%"going":"yes"%',
						"userId" => $user->id
					))
					->execute()
					->fetchAll(PDO::FETCH_ASSOC)[0]["res"];
				if ($participated >= 1) {
					continue;
				}

				try {
					Calendars_Event::going($event, $user->id, 'yes');
				} catch (Exception $e) {}

				$randomAmount--;
			}
		}

		Streams_Notification::resume();
	}
	/**
	 * Resolve whatever timezone a client sent into something DateTimeZone
	 * accepts, or fail with an error naming the field that is wrong.
	 *
	 * Every caller below eventually does `new DateTimeZone($timezoneName)`,
	 * and that constructor throws on an empty or unknown value — which, from
	 * a browser's point of view, arrives as an opaque
	 * "Unknown or bad timezone ()" with a stack trace rather than as a field
	 * error it could show or retry. Two clients can legitimately be missing
	 * the name: an older browser with no Intl, and any composer whose
	 * timezone select ended up with nothing selected. Both of them do send
	 * the numeric offset, so prefer that over failing.
	 *
	 * @method normalizeTimezone
	 * @static
	 * @param {string} [$timezoneName] An IANA name ("America/New_York") or a
	 *  GMT offset string ("GMT-7"), as the event composer's select produces.
	 * @param {string|integer} [$timezoneOffset] Fallback, used only when
	 *  $timezoneName is empty: minutes *behind* UTC, i.e. exactly what
	 *  JavaScript's Date#getTimezoneOffset() returns. The sign is therefore
	 *  the opposite of the one in the string this returns.
	 * @return {string} A value `new DateTimeZone()` will accept.
	 * @throws {Q_Exception_BadValue} If a timezone was supplied and is unusable.
	 * @throws {Q_Exception_RequiredField} If neither argument yields a zone.
	 */
	static function normalizeTimezone($timezoneName, $timezoneOffset = null)
	{
		if (is_string($timezoneName) and $timezoneName !== '') {
			try {
				new DateTimeZone($timezoneName);
			} catch (Exception $e) {
				throw new Q_Exception_BadValue(array(
					'internal' => 'timezoneName',
					'problem' => "no such timezone: $timezoneName"
				), 'timezoneName');
			}
			return $timezoneName;
		}
		if (is_numeric($timezoneOffset)) {
			$minutes = -(int)round($timezoneOffset); // flip: JS counts westward
			if ($minutes < -12 * 60 or $minutes > 14 * 60) {
				throw new Q_Exception_BadValue(array(
					'internal' => 'timezone',
					'problem' => "offset out of range: $timezoneOffset"
				), 'timezone');
			}
			return sprintf(
				'%s%02d:%02d',
				$minutes < 0 ? '-' : '+',
				intdiv(abs($minutes), 60),
				abs($minutes) % 60
			);
		}
		throw new Q_Exception_RequiredField(
			array('field' => 'timezoneName'), 'timezoneName'
		);
	}
	/**
	 * Used to start a new group
	 * @method create
	 * @param {array} $options
	 * @param {string} $options.interestTitle Required. Title of an interest that exists in the system.
	 * @param {string} $options.placeId Required. Pass the id of a location where people will gather.
	 * @param {string} $options.localStartDateTime Local datetime when the people should gather at the location.
	 * @param {string} [$options.localEndDateTime]  Optional. Local datetime when people should start to disperse
	 * @param {string} [$options.startTime] If set, uses this time directly instead of localStartDateTime
	 * @param {string} [$options.endTime] If set, uses this time directly instead of localEndDateTime
	 * @param {string} [$options.icon] Event illustration image. Can be image URL or path or image contents data.
	 * @param {string} [$options.timezone=null] Optional. The timezone offset on the browser of the user who created the event.
	 * @param {string} [$options.timezoneName=null] Optional. The name of the timezone, out of the common ones e.g. "America/New_York".
	 * @param {string} [$options.labels=''] Optional. You can specify a tab-delimited string of labels to which access is granted. Otherwise access is public.
	 * @param {string} [$options.asUserId=Users::loggedInUser()] The user who is taking the action
	 * @param {string} [$options.publisherId=Users::loggedInUser()->id] Optional. The user who would publish the event. Defaults to the logged-in user.
	 * @param {string} [$options.communityId=Users::communityId()] Optional. The user id of the community, which will publish the streams to which this event would be related. Defaults to the main community's id.
	 * @param {string|array} [$options.experienceId="main"] Can set one or more ids of community experiences the event will be related to.
	 * @param {array} [$options.recurring] Info about recurring
	 * @param {array|string} [$options.relatedParticipantLabels] The event's own words, price factors and maximums for the kids,
	 * pets or others a customer registers, as in Calendars_RelatedParticipants::normalizeLabels
	 * @param {boolean} [$options.dropOff] With those labels: the customer leaves them and takes no place
	 * @param {bool} [$skipAccess=false] skipp access during stream create
	 * @throws Q_Exception
	 * @throws Q_Exception_MissingRow
	 *
	 * @return {array} with keys "event" and "participant"
	 */
	static function create($options, $skipAccess = false)
	{
		$user = Users::loggedInUser(true);
		$r = Q::take($options, array(
			'interestTitle' => null,
			'eventTitle' => null,
			'eventType' => null,
			'placeId' => null,
			'venueName' => null,
			'areaSelected' => null,
			'teleconference' => null,
			'teleconferenceData' => null,
			'startTime' => null,
			'localStartDateTime' => null,
			'endTime' => null,
			'localEndDateTime' => null,
			'duration' => null,
			'eventUrl' => null,
			'ticketsUrl' => null,
			'timezone' => null,
			'timezoneName' => null,
			'labels' => null,
			'asUserId' => null,
			'communityId' => null,
			'publisherId' => null,
			'peopleMin' => null,
			'peopleMax' => null,
			'experienceId' => null,
			'recurring' => null,
			'payment' => null,
			'icon' => null,
			'contact' => null,
			'relatedParticipantLabels' => null,
			'dropOff' => null,
			'description' => "",
			'askRsvpMessage' => null,
			'lockedFields' => null,
			'extensions' => null
		));

        $timezoneName = Q::ifset($r, 'timezoneName', Q_Config::get('Calendars', 'events', 'defaults', 'timezoneName', null));
		if (!$r['placeId'] && !$r['teleconference'] && !$timezoneName) {
			throw new Q_Exception_RequiredField(array('field' => 'location or teleconference URL or timezoneName'));
		}

		if (empty($r['localStartDateTime']) && empty($r['startTime'])) {
			throw new Q_Exception_RequiredField(array('field' => 'startTime or localStartDateTime'));
		}

		$rpid = Streams::requestedPublisherId();
		$publisherId = Q::ifset($r, 'publisherId', $rpid ? $rpid : $user->id);

		$defaults = Q_Config::expect('Calendars', 'events', 'defaults');
		$peopleMin = Q::ifset($r, 'peopleMin', $defaults['peopleMin']);
		$peopleMax = Q::ifset($r, 'peopleMax', $defaults['peopleMax']);
		if (!is_numeric($peopleMin) or floor($peopleMin) != $peopleMin) {
			throw new Q_Exception("Min event size must be a number");
		}
		if (!is_numeric($peopleMax) or floor($peopleMax) != $peopleMax) {
			throw new Q_Exception("Max event size must be a number");
		}
		$peopleMin = (integer)$peopleMin;
		$peopleMax = (integer)$peopleMax;
		if ($peopleMin >= $peopleMax) {
			throw new Q_Exception("Max event size can't be less than $peopleMin");
		}

		$communityId = Q::ifset($r, 'communityId', Users::currentCommunityId(true));
		$mainCommunityId = Users::communityId();
		$asUserId = Q::ifset($r, 'asUserId', $user->id);

		// validate labels
		$labelTitles = array('People');
		$labels = null;
		$r['labels'] = $r['labels'] == 'Calendars/*' ? '' : $r['labels'];
		if (!empty($r['labels'])) {
			$labelTitles = array();
			$labels = explode("\t", $r['labels']);
			$rows = Users_Label::fetch($publisherId, $labels, array(
				'checkContacts' => true
			));
			foreach ($labels as $label) {
				if ($label == 'Calendars/*') {
					continue;
				}

				if (!isset($rows[$label])) {
					throw new Q_Exception("No contacts found with label $label");
				}
				$labelTitles[] = $rows[$label]->title;
			}
		}
	
		// interest
		$interestIcon = null;
		$interests = $interestStreams = array();
		if (!empty($r['interestTitle'])) {
			if (!is_array($r['interestTitle'])) {
				$r['interestTitle'] = array($r['interestTitle']);
			}
			foreach ($r['interestTitle'] as $interestTitle) {
				if (empty($interestTitle)) {
					continue;
				}

				$interest = Streams::getInterest($interestTitle);

				$interests[] = array(
					'publisherId' => $interest->publisherId,
					'name' => $interest->name,
					'title' => $interest->title
				);

				$interestIcon = $interest->icon;
				$interestStreams[] = $interest;
			}
		}

		// event title custom or title of first interest
		$eventTitle = Q::ifset($r, 'eventTitle', Q::ifset($interests, 0, 'title', null));
		if (empty($eventTitle)) {
			throw new Exception("title required");
		}

		// search icon if not defined
		$searchFrom = Q_Config::get('Calendars', 'event', 'icon', 'search', array());
		if (empty($r['icon'] && !empty($searchFrom))) {
			foreach ($searchFrom as $service) {
				try {
					$results = call_user_func(array('Q_Image', $service), $eventTitle, array(
						"imgType" => "photo",
						"imgSize" => "large"
					), false);

					foreach ($results as $result) {
						// get just header
						$ch = curl_init($result);
						curl_setopt($ch, CURLOPT_HEADER, true);    // we want headers
						curl_setopt($ch, CURLOPT_NOBODY, true);    // we don't need body
						curl_setopt($ch, CURLOPT_RETURNTRANSFER,1);
						curl_setopt($ch, CURLOPT_TIMEOUT,10);
						curl_exec($ch);
						$HTTPcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
						curl_close($ch);

						if ($HTTPcode == 200) {
							$r['icon'] = $result;
							break;
						}
					}

				} catch (Exception $e) {}
			}
		}

		// start time calculation
		$startTime = (int)Q::ifset($r, 'startTime', null);
		$endTime = (int)Q::ifset($r, 'endTime', null);
		$localStartDateTime = Q::ifset($r, 'localStartDateTime', null);
		$localEndDateTime = Q::ifset($r, 'localEndDateTime', null);
		$duration = Q::ifset($r, 'duration', null);

		// location
		$venue = null;
		$locationStream = null;
		if ($r['placeId']) {
			$locationStream = Places_Location::stream($asUserId, $mainCommunityId, $r['placeId'], array(
				'throwIfBadValue' => true,
				'withTimeZone' => true
			));
			if ($r['areaSelected']) {
				if (gettype($r['areaSelected']) == 'string') {
					$areaSelected = json_decode($r['areaSelected']);
				} else {
					$areaSelected = $r['areaSelected'];
				}
			}
			$venue = Q::ifset($r, 'venueName', $locationStream->title);
			$lat = $locationStream->getAttribute('latitude');
			$lng = $locationStream->getAttribute('longitude');
            $timezoneName = $locationStream->getAttribute('timeZone');
		}

		// With no location there is nothing to look a zone up from, so whatever
		// the client sent is all there is. Validate it here, once, rather than
		// letting DateTimeZone() throw below with a message that names no field
		// — a livestream event satisfies the required-field check above on the
		// livestream URL alone, which is how an empty timezoneName got this far.
		// Scoped to the branches that actually construct a DateTimeZone: a
		// caller supplying startTime/endTime outright (the recurring handler,
		// Calendars_Availability) never needs a zone, and must not start
		// failing for want of one.
		if (!$locationStream
		and (!$startTime or (!$endTime and $localEndDateTime))) {
			$timezoneName = self::normalizeTimezone(
				$timezoneName, Q::ifset($r, 'timezone', null)
			);
		}

		if (!$startTime) {
			if ($locationStream) {
				$startTime = (int)self::calculateStartTime($localStartDateTime, $locationStream);
			} else {
				$startTime = new DateTime($localStartDateTime, new DateTimeZone($timezoneName));
				$startTime = (int)$startTime->format('U');
			}
		}

		// end time calculation
		if (!$endTime) {
			if ($localEndDateTime) {
				if ($locationStream) {
					$endTime = self::calculateStartTime($localEndDateTime, $locationStream);
				} else {
					$endTime = new DateTime($localEndDateTime, new DateTimeZone($timezoneName));
					$endTime = $endTime->format('U');
				}
			} elseif ($duration) {
				$duration = explode(':', $duration);
				$durationHours = (int)$duration[0];
				$durationMinutes = (int)$duration[1];

				$endTime = $startTime + $durationHours*3600 + $durationMinutes*60;
			} else {
				$endTime = $startTime + self::defaultDuration();
			}
		}

		$defaultAccess = array(
			'readLevel' => Q_Config::expect('Streams', 'types', 'Calendars/event', 'defaults', 'readLevel'),
			'writeLevel' => Q_Config::expect('Streams', 'types', 'Calendars/event', 'defaults', 'writeLevel'),
			'adminLevel' => Q_Config::expect('Streams', 'types', 'Calendars/event', 'defaults', 'adminLevel')
		);
		$fields = array_merge(array(
			// be default icon always from interest,
			// after event created, if icon defined in request, it will downloaded and
			// implemented with Q/image/post
			'icon' => $interestIcon,
			'title' => $eventTitle,
			'content' => $r['description'],
			'attributes' => array(
				'communityId' => $communityId,
				'eventType' => $r['eventType'],
				'venue' => $venue,
				'eventUrl' => $r['eventUrl'],
				'ticketsUrl' => $r['ticketsUrl'],
				'teleconference' => $r['teleconference'],
				'mode' => Calendars_Online::isOn($r['teleconference'])
					? ($r['placeId'] ? Calendars_Online::HYBRID : Calendars_Online::ONLINE)
					: Calendars_Online::IN_PERSON,
				'startTime' => $startTime,
				'localStartDateTime' => $localStartDateTime,
				'endTime' => $endTime,
				'timezoneName' => $timezoneName,
				'peopleMin' => $peopleMin,
				'peopleMax' => $peopleMax,
				'labels' => $labels,
				'labelTitles' => $labelTitles,
				'contact' => $r['contact'],
				'userId' => $user->id
			),
			'skipAccess' => $skipAccess
		), $defaultAccess);
		if (filter_var($r['askRsvpMessage'], FILTER_VALIDATE_BOOLEAN)) {
			$fields['attributes']['askRsvpMessage'] = true;
		}
		if ($locks = Calendars_Edit::sanitizeLocks($r['lockedFields'])) {
			$fields['attributes']['lockedFields'] = $locks;
		}
		// check extension settings before anything is created
		$extensions = is_string($r['extensions'])
			? Q::json_decode($r['extensions'], true)
			: (array)$r['extensions'];
		foreach ($extensions as $name => $settings) {
			Calendars_Extension::get($name)->sanitize($settings);
		}
		// the organizer's own words, price factors and maximums for the kids, pets or others who can be registered
		$relatedSet = Calendars_RelatedParticipants::normalizeLabels($r['relatedParticipantLabels']);
		if ($relatedSet) {
			$fields['attributes'][Calendars_RelatedParticipants::LABELS_ATTRIBUTE] = $relatedSet;
			if ($r['dropOff'] !== null and $r['dropOff'] !== '') {
				$fields['attributes'][Calendars_RelatedParticipants::DROP_OFF_ATTRIBUTE] = filter_var($r['dropOff'], FILTER_VALIDATE_BOOLEAN);
			}
		}
		if ($r['labels']) {
			$fields['readLevel'] = 0;
			$fields['writeLevel'] = 0;
			$fields['adminLevel'] = 0;
		} elseif ($r['payment']) {
            // because of changes in global access model (relation access 20 while fields access 25) we can't read attributes with level 20
            // so decided to leave readLevel 40
            //$fields['readLevel'] = 20;
        }

		// save the event in the database
		$event = Streams::create(null, $publisherId, 'Calendars/event', $fields, array('skipAccess' => $skipAccess));

		// relate event to Calendars/calendar/main of community category
		self::relateToCommunity($event, $communityId);

		// import icon to event stream
		self::importIcon($r['icon'], $event);

		// make event recurring
		Calendars_Recurring::makeRecurring($event, $r['recurring']);

		// validate payment info before save
		Calendars_Payment::setInfo($event, $r['payment']);

		// if request is POST means user just created event from web
		// so need join him to event, because publisher sure going
		if(Q_Request::method() === 'POST' && !Users::isCommunityId($publisherId)) {
			// join publisher to event
			$participant = self::going($event, $publisherId);
		}

		// save any access labels
		if (!empty($labels)) {
			foreach ($labels as $label) {
				$access = new Streams_Access();
				$access->publisherId = $event->publisherId;
				$access->streamName = $event->name;
				$access->ofContactLabel = $label;
				if ($access->retrieve()) {
					continue;
				}
				$access->readLevel = $defaultAccess['readLevel'];
				$access->writeLevel = $defaultAccess['writeLevel'];
				$access->adminLevel = $defaultAccess['adminLevel'];
				$access->save();
			}
		}

		// now, relate it to a few streams, so it can be found
		$o = array('skipAccess' => true, 'weight' => $startTime);
		$relationType = "Calendars/event";

		foreach ($interestStreams as $interest) {
			$event->relateTo($interest, $relationType, null, $o);
		}

		// relate to the location, area and nearby streams, so it can be found
		self::relateToPlaces($event, $locationStream, $areaSelected,
			Q::ifset($interests, 0, 'title', null),
			Q::ifset($r, 'experienceId', 'main'),
			$startTime
		);

		// save interests info to extended table
		$event->interests = Q::json_encode(self::getInterests($event));

		// save location info to extended table
		$location = self::getLocation($event);
		$event->location = $location ? Q::json_encode($location) : null;

		// A room is made here only when the caller sends what it takes (the composer's scheduler does).
		// An event made from an availability has none until the first of the people who run it joins,
		// so that a host owns it: see Calendars_Online::ensureRoom. Making one must not fail the event.
		if (Calendars_Online::isOn($r['teleconference']) and is_array($r['teleconferenceData'])
		and Calendars_Online::roomsAvailable()) {
			try {
				$webrtcAndLivestream = Media_WebRTC::scheduleOrUpdateRoomStream(null, null, $r['teleconferenceData']);
				if (isset($webrtcAndLivestream['livestreamStream'])) {
					$webrtcAndLivestream['livestreamStream']->relateTo($event, 'Media/livestream', null, $o);
				}
				if (isset($webrtcAndLivestream['webrtcStream'])) {
					$webrtcAndLivestream['webrtcStream']->relateTo($event, Calendars_Online::ROOM_RELATION, null, $o);
				}
			} catch (Exception $e) {
				Q::log("Calendars_Event::create: no room for " . $event->name . ": " . $e->getMessage());
			}
		}

		$event->changed();

		foreach ($extensions as $name => $settings) {
			Calendars_Extension::get($name)->enable($event, $settings, $asUserId, true);
		}

		return $event;
	}
	/**
	 * Relate an event to the streams for its place: the location, the area,
	 * and the geohash-based interest and "nearby" streams around it.
	 * @method relateToPlaces
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {Streams_Stream|null} $locationStream
	 * @param {object|array|null} $areaSelected with publisherId and streamName
	 * @param {string|null} $firstInterestTitle
	 * @param {string|array} $experienceId
	 * @param {integer} $startTime used as the relation weight
	 */
	static function relateToPlaces($event, $locationStream, $areaSelected, $firstInterestTitle, $experienceId, $startTime)
	{
		$o = array('skipAccess' => true, 'weight' => $startTime);
		$relationType = "Calendars/event";

		if ($locationStream) {
			$event->relateTo($locationStream, $relationType, null, $o);
		}

		$areaSelected = (object)$areaSelected;
		$areaPublisherId = Q::ifset($areaSelected, 'publisherId', null);
		$areaStreamName = Q::ifset($areaSelected, 'streamName', null);
		if ($areaPublisherId && $areaStreamName) {
			Streams::relate(
				null,
				$areaPublisherId,
				$areaStreamName,
				$relationType,
				$event->publisherId,
				$event->name,
				$o
			);
		}

		if ($firstInterestTitle && $locationStream) {
			$mainCommunityId = Users::communityId();
			$experienceIds = is_array($experienceId) ? $experienceId : array($experienceId);
			$streamNames = array();
			foreach ($experienceIds as $experienceId) {
				$co = array('skipAccess' => true, 'experienceId' => $experienceId);
				$latitude = $locationStream->getAttribute('latitude');
				$longitude = $locationStream->getAttribute('longitude');
				Places_Interest::streams(
					$mainCommunityId,
					$latitude,
					$longitude,
					$firstInterestTitle,
					$co,
					$streamNames
				);
				Places_Nearby::streams(
					$mainCommunityId,
					$latitude,
					$longitude,
					$co,
					$streamNames
				);
			}
			Streams::relate(
				null,
				$mainCommunityId,
				$streamNames,
				$relationType,
				$event->publisherId,
				$event->name,
				$o
			);
		}
	}
	/**
	 * Relate event to community Calendars/calendar/main category
	 * @method relateToCommunity
	 * @static
	 * @param {String} $communityId
	 * @param Streams_Stream $eventStream Event stream
	 * @return array
	 */
	static function relateToCommunity($event, $communityId) {
		$communityEventsCategory = Calendars::stream($communityId);
		$cn = $communityEventsCategory->name;
		$startTime = $event->getAttribute('startTime');
		$endTime = $event->getAttribute('endTime');
		$event->relateTo($communityEventsCategory, 'Calendars/events', null, array(
			'skipAccess' => true,
			'weight' => $startTime,
			'extra' => array($cn => array(
				'startTime' => $startTime,
				'endTime' => $endTime
			))
		));
	}
	/**
	 * Calculate event duration time
	 * @method calculateDuration
	 * @static
	 * @param {String} $startTime String in format 'yyyy-mm-dd hh:mm:ss'
	 * @param {String} [$endTime=null] String in format 'yyyy-mm-dd hh:mm:ss'. If null, default event duration will be used.
	 * @return integer
	 */
	static function calculateDuration ($startTime, $endTime=null) {
		$eventDuration = self::defaultDuration();
		if ($endTime) {
			$eventDuration = strtotime($endTime) - strtotime($startTime);

			if ($eventDuration <= 0) {
				throw new Q_Exception("Event duration can't be zero or negative");
			}
		}

		return $eventDuration;
	}
	/**
	 * Calculate start time for event
	 * @method calculateStartTime
	 * @static
	 * @param {String} $dateString String in format 'yyyy-mm-dd hh:mm:ss'
	 * @param Streams_Stream|null $locationStream Location stream. Null for events with no
	 *  physical place, such as teleconference services, which then need $timezone.
	 * @param {string} [$timezone] Timezone name to use when there is no location stream
	 * @return integer
	 */
	static function calculateStartTime ($dateString, $locationStream, $timezone = null) {
		if (!$locationStream) {
			$timezone = self::normalizeTimezone($timezone);
		} else {
			$lat = $locationStream->getAttribute('latitude');
			$lng = $locationStream->getAttribute('longitude');
			$timezone = $locationStream->getAttribute('timeZone');

			// shift times from timestamp formed by local time
			if (!$timezone) {
				$timezone = Places::timezone($lat, $lng);
				$timezone = $timezone['timeZoneId'];
				$locationStream->setAttribute('timeZone', $timezone);
				$locationStream->save();
			}
		}

		$startTime = new DateTime($dateString, new DateTimeZone($timezone));
		return $startTime->format('U');
	}
	/**
	 * Import icon to event stream
	 * @method importIcon
	 * @static
	 * @param {String|image source} $icon URL or local path to image or image source.
	 * @param Streams_Stream $eventStream Event stream
	 * @return array
	 */
	static function importIcon ($icon, $eventStream) {
		// if icon is URL, get image data
		if (Q_Valid::url($icon) || @file_exists($icon)) {
			if ($imageData = file_get_contents($icon)) {
				$icon = $imageData;
			}
		}

		// if icon is valid image
		if ($icon) {
			if (imagecreatefromstring($icon)) {
				// upload image to stream
				Q_Image::save(array(
					'data' => $icon, // these frills, with base64 and comma, to format image data for Q/image/post handler.
					'path' => "Q/uploads/Streams",
					'subpath' => Q_Utils::splitId($eventStream->publisherId, 3, '/')."/".$eventStream->name."/icon/".time(),
					'save' => "Calendars/event"
				));
			} else {
				$eventStream->icon = $icon;
			}
		}
	}
	/**
	 * Get event interests in one array
	 * return should be
		[
			{publisherId: "...", name: "...", title: "..."},
			{publisherId: "...", name: "...", title: "..."},
			...
		]
	 * @method getInterests
	 * @static
	 * @param Streams_Stream $event Event stream
	 * @return array
	 */
	static function getInterests($event)
	{
		$rows = Streams_Stream::select('ss.publisherId, ss.name, ss.title', 'ss')
			->join(Streams_relatedTo::table(true, 'srt'), array(
				'srt.toStreamName' => 'ss.name',
				'srt.toPublisherId' => 'ss.publisherId'
			))->where(array(
				'srt.fromPublisherId' => $event->publisherId,
				'srt.fromStreamName' => $event->name,
				'ss.type' => 'Streams/interest'
			))
			->orderBy('srt.weight', false)
			->fetchDbRows();

		return $rows;
	}
	/**
	 * Get event location with area in one array.
	 * return should be
	 * {
			publisherId: "...",
			name: "...",
			venue: "...",
			address: "...",
			latitude: ...,
			longitude: ...,
			area: {
				publisherId: "...",
				name: "...",
				title: "..."
			}
		}
	 * @method getLocation
	 * @static
	 * @param Streams_Stream $event Event stream
	 * @return array
	 */
	static function getLocation($event)
	{
		$rows = Streams_Stream::select('ss.publisherId, ss.name, ss.title, ss.type, ss.attributes', 'ss')
			->join(Streams_relatedTo::table(true, 'srt'), array(
				'srt.toStreamName' => 'ss.name',
				'srt.toPublisherId' => 'ss.publisherId'
			))->where(array(
				'srt.fromPublisherId' => $event->publisherId,
				'srt.fromStreamName' => $event->name,
				'ss.type' => array('Places/location', 'Places/area')
			))->fetchDbRows();

		$result = array();
		foreach ($rows as $row) {
			if ($row->type == 'Places/location') {
				$result['publisherId'] = $row->publisherId;
				$result['name'] = $row->name;

				$attributes = empty($row->attributes) ? array() : Q::json_decode($row->attributes);
				$result['address'] = $attributes->address;
				$result['latitude'] = $attributes->latitude;
				$result['longitude'] = $attributes->longitude;
				$result['timeZone'] = $attributes->timeZone;
			} elseif ($row->type == 'Places/area') {
				$result['area'] = array(
					'publisherId' => $row->publisherId,
					'name' => $row->name,
					'title' => $row->title
				);
			}
		}

		if (empty($result)) {
			return null;
		}

		$result['venue'] = $event->getAttribute('venue');
		return $result;
	}

    /**
     * Creates a unique call-scope key by imploding all provided arguments.
     *
     * @method callScopeKey
     * @static
     * @param {...*} args
     *   One or more values to be included in the scope key.
     * @return {String}
     *   A colon-delimited string composed of all arguments.
     */
    public static function callScopeKey() {
        return implode(':', func_get_args());
    }

	/**
	 * Join event and indicate whether you are going or not
	 * @method join
	 * @static
	 * @param {Streams_Stream} $stream Event stream
	 * @param {string} $userId Id of user need to participate
	 * @param {string} $going Whether user going. Can ge one of "yes", "no", "maybe"
	 * @param {array} [$options]
	 * @param {bool} [$options.skipPayment=false] Sometime need to skip payment, for instance when participate staffer,
	 * 	or to avoid infinite loop various callers of this function
	 * @param {boolean} [$options.paid] Send along with skipPayment if we want to indicate the event was already paid for
	 * @param {Boolean} [$options.skipRecurringParticipant=false] If true don't manage recurring participant
	 * @param {Boolean} [$options.skipSubscription=false] If true skip subscription to stream
	 * @param {bool} [$options.autoCharge=false] If true, automatically charge the payment method if possible. If false, throw exception.
	 *   This may surprise and upset some users, so the option only works if you also set "Calendars"/"events"/"allowAutoCharge" config
	 * @param {array} [$options.relatedParticipants] If defined array of related participants, relate all of them to event.
	 * Array format: array(array("publisherId" => ..., "streamName" => ...), ...)
	 * @throws Streams_Exception_Full
	 * @throws Q_Exception_MissingRow
	 * @return {Streams_Participating} The row representing the participant
	 */
	static function going($stream, $userId, $going = 'yes', $options = array()) {
		// check if event already started
		if ((int)$stream->getAttribute("startTime") < time()) {
			throw new Q_Exception("Event already started");
		}

        $callScopeKey = self::callScopeKey($stream->publisherId, $stream->name, $userId);
        self::$callScope['going'][$callScopeKey] = func_get_args();

        $_return = function ($value) use ($callScopeKey) {
            unset(self::$callScope['going'][$callScopeKey]);
            return $value;
        };

        // a way of attending that the event does not offer is refused, whether or not they are going already
        if ($going === 'yes' and Q::ifset($options, Calendars_Online::ATTEND, null) !== null) {
            Calendars_Online::chooseAttend($stream, $options[Calendars_Online::ATTEND]);
        }

        // check if $userId already have extra going===$going do nothing
        $getGoing = self::getGoing($stream, $userId, true);
        if ($getGoing['going'] === $going) {
            self::repairRole($getGoing['participant'], $going);
			// Someone already going can still register more related participants
			if ($going === 'yes' && $getGoing['participant']
			&& is_array(Q::ifset($options, 'relatedParticipants', null))
			&& !Q::ifset($options, 'skipPayment', false)) {
				self::addRelatedParticipants($stream, $userId, $options['relatedParticipants'], $options);
			}
            return $_return($getGoing['participant']);
        }

        $user = Users_User::fetch($userId, true);
		$isPublisher = $userId == $stream->publisherId;
		$isAdmin = (bool)Users::roles($stream->publisherId, Q_Config::expect('Calendars', 'events', 'admins'));
		$skipPayment = Q::ifset($options, 'skipPayment', false);
		$relatedParticipants = Q::ifset($options, "relatedParticipants", null);
		$paymentIntent = false;
		$paid = Q::ifset($options, 'paid', false);

		// how they come, when the event can be attended in person and online: what they asked for, else what
		// they had before, else the default of the event. The pricing reads it before the participant is saved
		$attend = null;
		if ($going === 'yes') {
			if (Q::ifset($options, Calendars_Online::ATTEND, null) !== null) {
				$attend = Calendars_Online::chooseAttend($stream, Q::ifset($options, Calendars_Online::ATTEND, null));
			} elseif ($getGoing['participant']) {
				$attend = Calendars_Online::normalizeAttend($getGoing['participant']->getExtra(Calendars_Online::ATTEND));
			}
			if (!$attend or !in_array($attend, Calendars_Online::offered($stream), true)) {
				$attend = Calendars_Online::chooseAttend($stream);
			}
			Calendars_Online::request($stream, $userId, $attend);
		}

		// an event that needs a minimum of people takes no booking once it has failed, or once its time to decide has passed
		if ($going !== 'no' and !$skipPayment and !$isPublisher and !$isAdmin) {
			Calendars_Deal::assertOpen($stream);
		}

		$recurringCategory = Calendars_Recurring::fromStream($stream);

		$options['userId'] = $userId;

        $payment = $stream->getAttribute("payment");
        $amount = Q::ifset($payment, "amount", 0);
        $discount = Q::ifset($payment, "discount", 0);
        $bonus = Q::ifset($payment, "bonus", 0);
        $paymentType = Q::ifset($payment, "type", null);

        if ($going == 'no') {
            // if user is not a participant, nothing to do
            if (!$getGoing['participant']) {
                $_return(null);
            }

            $stream->leave($options);

			// unrelate all relatedParticipants streams related by this user
			$relations = Streams_RelatedTo::select()->where(array(
				'toPublisherId' => $stream->publisherId,
				'toStreamName' => $stream->name,
				'fromPublisherId' => $userId
			))->orderBy('weight', false)->fetchDbRows();
			foreach ($relations as $relation) {
				//WebRTC rooms stream in online events is created in the event composer (via WebRTC scheduler tool) when an event is created. 
				//We should keep this relation even if publisher clicked on "No"
				if($isPublisher && $relation->type == 'Calendars/event/webrtc') {
					continue;
				}
				Streams::unrelate(
					$userId,
					$relation->toPublisherId,
					$relation->toStreamName,
					$relation->type,
					$relation->fromPublisherId,
					$relation->fromStreamName,
					array("skipAccess" => true)
				);
			}

			// unsubscribe from recurring category
			if ($recurringCategory instanceof Streams_Stream) {
				// the one who is leaving, which is not the logged-in user when a host cancels or a script runs
				$recurringCategory->unsubscribe(array('userId' => $userId, 'skipAccess' => true));
			}

			Q::event('Calendars/event/leave', array(
				'stream' => $stream,
				'user' => $user
			), 'after');
		} else { // yes or maybe
			if ($going == 'yes') {
				// check people max
				$peopleMax = $stream->getAttribute('peopleMax', 0);
				$participants = Streams_Participant::select()
					->where(array(
						'publisherId' => $stream->publisherId,
						'streamName' => $stream->name,
						'state' => 'participating'
					))->fetchDbRows();
				$yesCount = 0;
				$yesUserIds = array();
				foreach ($participants as $p) {
					if ($p->getExtra('going') === 'yes') {
						if ($p->userId == $userId) {
							// this user already participated
							self::repairRole($p, $going);

							// relate participants
							self::relateParticipants($userId, $stream, $relatedParticipants);

							// and do nothing...
							return $_return($p);
						}

						++$yesCount;
						$yesUserIds[$p->userId] = true;
					}
				}
				// Related participants (related participants) take a place each, so count the ones
				// other people registered with the people, and the ones this user is registering.
				// On a drop-off the customer leaves them, so only the related participants take places.
				$dropOff = Calendars_RelatedParticipants::dropOff($stream);
				$taken = $dropOff ? 0 : $yesCount;
				foreach (self::relatedParticipantRelations($stream) as $relatedParticipantRelation) {
					if ($relatedParticipantRelation->fromPublisherId !== $userId
					&& isset($yesUserIds[$relatedParticipantRelation->fromPublisherId])) {
						++$taken;
					}
				}
				$registering = self::relatedParticipantsOf($userId, $stream, $relatedParticipants);
				$relatedBefore = array();
				foreach (self::relatedParticipantRelations($stream, $userId) as $relation) {
					$relatedBefore[] = $relation->fromStreamName;
				}
				if ($dropOff && !$isPublisher && !$isAdmin && !$registering) {
					// a drop-off with nobody to drop off is not a booking
					throw new Q_Exception_RequiredField(array('field' => 'related participants'));
				}
				Calendars_RelatedParticipants::checkLimits($stream, $userId, $registering, array_diff($registering, $relatedBefore));
				// places held for people the waitlist offered one to are not for anybody else
				$held = Calendars_Waitlist::seatsHeld($stream, $userId);
				if ($taken + $held + ($dropOff ? 0 : 1) + count($registering) > $peopleMax) {
					throw new Streams_Exception_Full(array('type' => 'event'));
				}
				// Relate them now, so the payment below covers this user's seat and every
				// related participant in one charge. A relation made while the user is not yet a
				// participant charges nothing (see the Streams/relateTo handler).
				if (is_array($relatedParticipants)) {
					self::relateParticipants($userId, $stream, $relatedParticipants);
				}

				// check payment
				$paymentRequired = false;
				$resAmount = 0;
				$alreadyCovered = array();
				$chargedRelatedParticipants = array();
				if ($paymentType == "required" && ($isPublisher || $isAdmin)) {
					Streams_Message::post($userId, $userId, "Calendars/user/reminders", array(
						"type" => "Calendars/payment/skip",
						"instructions" => array(
							"publisherId" => $stream->publisherId,
							"streamName" => $stream->name,
							"reason" => $isPublisher ? "publisher" : "admin"
						)
					), true);
				} elseif (!$skipPayment && $paymentType == 'required') {
					if (!$dropOff && !Assets_Credits::getPaymentsInfo($userId, $stream)["conclusion"]["fullyPaid"]) {
						$resAmount += $amount;
						$paymentRequired = true;
					}

					// also check payment for all related streams
					$alreadyCovered = self::paidRelatedParticipants($stream, $userId);
					$relatedRows = self::relatedParticipantRelations($stream, $userId);
					$kinds = Calendars_RelatedParticipants::kindsOf($userId, array_map(function ($r) {
						return $r->fromStreamName;
					}, $relatedRows));
					$labels = Calendars_RelatedParticipants::labels($stream);
					foreach ($relatedRows as $relatedRow) {
						if (in_array($relatedRow->fromStreamName, $alreadyCovered)) {
							continue; // paid for in the same charge as the seat
						}
						$kind = $kinds[$relatedRow->fromStreamName];
						$factor = isset($labels[$kind]) ? $labels[$kind]['priceFactor'] : 1.0;
						$price = round($amount * $factor, 2);
						if ($price <= 0) {
							continue; // free, so there is nothing to charge or to refund
						}
						$info = Assets_Credits::getPaymentsInfo($userId, $stream, array(
							'publisherId' => $relatedRow->fromPublisherId,
							'streamName' => $relatedRow->fromStreamName
						));
						if (!$info["conclusion"]["fullyPaid"] and $info["conclusion"]["amount"] < $price) {
							$resAmount += $price;
							$paymentRequired = true;
							$chargedRelatedParticipants[] = $relatedRow->fromStreamName;
						}
					}

					if ($paymentRequired) {
						$token = Q::ifset($_SESSION, 'Streams', 'invite', 'token', null);
						try {
							$result = Assets::pay(
								Users::communityId(), 
								$userId, 
								$resAmount,
								Calendars::EVENT_PARTICIPATION,
								array_merge($options, array(
									'toPublisherId' => $stream->publisherId,
									'toStreamName' => $stream->name,
									// charge in the currency the event was priced in,
									// matching what Assets_Credits::getPaymentsInfo() reads
									'currency' => Q::ifset($payment, 'currency', 'credits'),
									'autoCharge' => $options['autoCharge']
										&& Q_Config::get('Calendars', 'events', 'allowAutoCharge', false)
								))
							);
						} catch (Exception $e) {
							// nothing was charged, so the related participants brought in this request do not stay on the event
							self::unrelateRelatedParticipants($stream, $userId, array_diff($registering, $relatedBefore));
							throw $e;
						}
						if (!empty($result['success'])) {
							// after a successful payment, set going and skip payment
							$options['paid'] = 'autoCharge';
							$options['skipPayment'] = true;
							$options['paidRelatedParticipants'] = array_values(array_unique(
								array_merge($alreadyCovered, $chargedRelatedParticipants)
							));
							// the below call to self::going() is optional, because
							// the webhook will call self::going() again after
							// the charge is processed.
							return self::going($stream, $userId, $going, $options);	
						}
						// Payment is required,
						// user doesn't have enough credits,
						// and can't automatically buy them.
						// So set their going = maybe, until they pay manually.
						// Then the Calendars/after/Assets/credits/spend hook
						// (called by our webhook) will set their going = yes.
						if ($going === 'yes') {
							$going = 'maybe';
							$paymentIntent = $result;
						}
					}
				}
			}

			if (!Q::ifset($options, 'skipSubscription', false)) {
				$stream->subscribe($options);
			} else {
				$stream->join($options); // simply join event
			}

			// collect stats by event
			$parts = explode('/', $stream->name);
			$eventId = end($parts);
			Users_Vote::saveActivity("Calendars/event", $eventId);

			// collect stats by availability
			$availability = self::getAvailability($stream);
			if ($availability) {
				$parts = explode('/', $availability->name);
				$availabilityId = end($parts);
				Users_Vote::saveActivity("Calendars/availability", $availabilityId);

				// collect stats by service
				$service = self::getService($stream);
				if ($service) {
					$parts = explode('/', $service->name);
					$serviceId = end($parts);
					Users_Vote::saveActivity("Assets/service", $serviceId);
				}
			}

			// if defined related participants, relate them to event
			if ($recurringCategory && !Q::ifset($options, "skipRecurringParticipant", false)) {
				// a hybrid event's way of attending carries over to the next ones
				Calendars_Recurring::setRecurringParticipant($stream,
					count(Calendars_Online::offered($stream)) > 1 ? array('attend' => $attend) : array());
			}

			self::relateParticipants($userId, $stream, $relatedParticipants);

			// add user to community as a Users/guests
			if (Users::isCommunityId($stream->publisherId)) {
				// join to Streams/experience/main of community
				$experienceStream = Streams_Stream::fetch($stream->publisherId, $stream->publisherId, "Streams/experience/main");
				if ($experienceStream instanceof Streams_Stream) {
					$participant = $experienceStream->participant($userId);
					if (!($participant instanceof Streams_Participant)
					|| $participant->state != 'participating') {
						$experienceStream->join($userId);
					}
				}

				// add contact
				if (!Users_Contact::fetchOne($stream->publisherId, "Users/guests", $userId)) {
					Users_Contact::addContact($stream->publisherId, "Users/guests", $userId, null, false, true);
				}
			}

			// subscribe to recurring category to get notifications about changes
			if ($recurringCategory instanceof Streams_Stream && !$recurringCategory->subscription($userId)) {
				$recurringCategory->subscribe(array('userId' => $userId));
			}
		}

		$participant = new Streams_Participant();
		$participant->publisherId = $stream->publisherId;
		$participant->streamName = $stream->name;
		$participant->userId = $user->id;
		if (!$participant->retrieve(null, false, array("ignoreCache" => true))) {
			// this shouldn't happen, but just in case
			throw new Q_Exception_MissingRow(array(
				'table' => 'participant',
				'criteria' => http_build_query($participant->toArray(), '', ' & ')
			));
		}
		$startTime = $stream->getAttribute('startTime');
		$participant->setExtra(@compact('going', 'startTime'));
		// how they attend belongs to a booking, so it goes when the booking does
		$participant->setExtra(Calendars_Online::ATTEND, $going === 'yes' ? $attend : null);
		if ($going === 'no') {
			// leaving refunds the whole charge, related participants included
			$participant->setExtra('paidRelatedParticipants', array());
		} elseif (!empty($options['paidRelatedParticipants'])) {
			// remember which related participants the seat's charge covered, so no later
			// relation of the same stream charges for it again
			$participant->setExtra('paidRelatedParticipants', $options['paidRelatedParticipants']);
		}
		if ($going === 'no') {
			$participant->revokeRoles(["registered", "requested"]);
        } else if($going === 'maybe') {
            self::grantRoles($participant, "requested");
		} else if ($going === 'yes') {
            self::grantRoles($participant, "registered");
		}
        $participant->save();

        if ($paymentIntent) {
            $participant->set('paymentIntent', $paymentIntent);
        } else if ($paid) {
            $participant->set('paymentMethod', $paid);
        }

		// Let everyone in the stream know of a change in going
		$stream->post($user->id, array(
			'type' => 'Calendars/going',
			'instructions' => array('going' => $going)
				+ Q::ifset($options, 'messageInstructions', array())
		), true);

		Q::event('Calendars/event/going', compact(
			'stream', 'user', 'participant', 'going', 'recurringCategory',
			'isAdmin', 'skipPayment', 'relatedParticipants'
		), 'after');

		return $_return($participant);
	}

	/**
	 * The personal stream on which a user is told things meant only for them.
	 * It is created and subscribed to the first time it's needed.
	 * @method remindersStream
	 * @static
	 * @param {string} $userId
	 * @return {Streams_Stream}
	 */
	static function remindersStream($userId)
	{
		$stream = Streams_Stream::fetch($userId, $userId, 'Calendars/user/reminders');
		if (!$stream) {
			// only installs which ran the 0.4.5.2 upgrade have this for everyone
			$stream = Streams::create($userId, $userId, 'Calendars/reminders', array(
				'name' => 'Calendars/user/reminders'
			), array('skipAccess' => true));
		}
		if (!Streams_Subscription::select()->where(array(
			'publisherId' => $userId,
			'streamName' => $stream->name,
			'ofUserId' => $userId
		))->fetchDbRow()) {
			$stream->subscribe(array('userId' => $userId, 'skipAccess' => true));
		}
		return $stream;
	}

	/**
	 * Save the message a participant left when RSVPing, in the participant's
	 * "content" extra, and let everyone watching the event know about it.
	 * Does nothing unless the event has the "askRsvpMessage" attribute.
	 * @method setRsvpMessage
	 * @static
	 * @param {Streams_Stream} $stream The event stream
	 * @param {Streams_Participant} $participant Updated in place
	 * @param {string} $message Pass an empty string to clear the message
	 */
	static function setRsvpMessage($stream, &$participant, $message)
	{
		if (!$participant or !$stream->getAttribute('askRsvpMessage')) {
			return;
		}
		$message = trim((string)$message);
		$message = mb_substr($message, 0, self::RSVP_MESSAGE_MAX_LENGTH, 'UTF-8');
		// participant extra is a small column and stores non-ASCII characters
		// as \uXXXX escapes, so limit the encoded size too
		while (strlen(Q::json_encode($message)) > self::RSVP_MESSAGE_MAX_BYTES) {
			$message = mb_substr($message, 0, -1, 'UTF-8');
		}
		if ($message === (string)$participant->getExtra('content', '')) {
			return;
		}
		$participant->setExtra('content', $message);
		$participant->save();
		$stream->post($participant->userId, array(
			'type' => 'Streams/extra/changed',
			'content' => $message
		), true);
	}

	const RSVP_MESSAGE_MAX_LENGTH = 100;
	const RSVP_MESSAGE_MAX_BYTES = 610;

    /**
     * Give back the role that goes with an answer, if the participant lost it.
     * The role is what carries permissions on the event.
     * @method repairRole
     * @static
     * @protected
     * @param {Streams_Participant} $participant
     * @param {string} $going
     */
    protected static function repairRole($participant, $going) {
        $roles = array('yes' => 'registered', 'maybe' => 'requested');
        if ($participant and isset($roles[$going])
        and !$participant->testRoles($roles[$going])) {
            self::grantRoles($participant, $roles[$going], true);
        }
    }

    /**
     * Grant roles to Calendars/event participants. Some roles can be grouped. Grouped roles excludes siblings.
     * @method grantRoles
     * @static
     * @param {Streams_Participant} $participant
     * @param {string|array} $roles
     * @paramt {bool} [$save] whether to make save after roles updated
     * @throws Q_Exception_BadValue
     * @throws Users_Exception_NotLoggedIn
     */
    static function grantRoles (&$participant, $roles, $save = false) {
        $groups = array(
            array('rejected', 'requested', 'registered'),
            array('attendee', 'arrived')
        );

        if (is_array($roles)) {
            foreach ($roles as $role) {
                self::grantRoles($participant, $role, $save);
            }
            return;
        } elseif (is_string($roles)) {
            $role = $roles;
        } else {
            throw new Q_Exception_BadValue(array(
                'internal' => $roles,
                'problem' => 'can be string or array of strings'
            ));
        }

        // role already exists
        if ($participant->testRoles($role)) {
            return;
        }

        $revokeRoles = array();
        foreach ($groups as $group) {
            if (in_array($role, $group)) {
                if ($participant->testRoles('rejected')) {
                    $adminLabels = Q_Config::get("Calendars", "events", "admins", array());
                    if(!($adminLabels && (bool)Users::roles(Users::communityId(), $adminLabels, array(), (Users::loggedInUser(true))->id))) {
                        return;
                    }
                }

                $revokeRoles = $group;
            }
        }

        if (!empty($revokeRoles)) {
            $participant->revokeRoles($revokeRoles);
        }
        $participant->grantRoles(array($role));
        $save && $participant->save();
    }

	/**
	 * Subscribe user on Media/livestream/started messages (when user clicks "Notify me when live" in event tool on front-end)
	 * @method subscribeOnLivestreamStart
	 * @static
	 * @param {Streams_Stream} $stream Event stream
	 * @param {string} $userId Id of user need to participate
	 * @return {Streams_Participating} The row representing the participant
	 */
	static function subscribeOnLivestreamStart() {

	}

	/**
	 * Set to true while the host cancels an event, so that everyone is refunded in full
	 * whatever the cancellation schedule says.
	 * @property $fullRefund
	 * @type boolean
	 * @static
	 */
	public static $fullRefund = false;

	/**
	 * The cancellation schedule of an event: a list of tiers, each array("hoursBefore" => N, "percent" => P).
	 * Cancelling at least N hours before the start refunds P percent of what was paid, and the tier with
	 * the largest N the cancellation still qualifies for applies. Cancelling later than every tier refunds nothing.
	 * It is read from the event's "cancellationSchedule" attribute, then its service's, then from the
	 * Calendars/cancellation/schedule config. There is none by default, and then the refund is everything
	 * paid, right up to the start.
	 * @method cancellationSchedule
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {array|null} The tiers sorted by hoursBefore, largest first, or null if no schedule applies
	 */
	static function cancellationSchedule($event)
	{
		$schedule = $event->getAttribute('cancellationSchedule');
		if (!is_array($schedule) or !$schedule) {
			$service = self::getService($event);
			$schedule = $service ? $service->getAttribute('cancellationSchedule') : null;
		}
		if (!is_array($schedule) or !$schedule) {
			$schedule = Q_Config::get('Calendars', 'cancellation', 'schedule', null);
		}
		if (!is_array($schedule) or !$schedule) {
			return null;
		}
		$tiers = array();
		foreach ($schedule as $tier) {
			if (!is_array($tier) or !isset($tier['hoursBefore']) or !isset($tier['percent'])) {
				continue;
			}
			$tiers[] = array(
				'hoursBefore' => (float)$tier['hoursBefore'],
				'percent' => max(0, min(100, (float)$tier['percent']))
			);
		}
		usort($tiers, function ($a, $b) {
			return $b['hoursBefore'] <=> $a['hoursBefore'];
		});
		return $tiers ?: null;
	}

	/**
	 * The percent of what a customer paid that comes back if they cancel at a given moment.
	 * @method refundPercent
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} [$now=time()]
	 * @return {number} 0 to 100. Always 100 when no schedule applies, the host is cancelling, or the event is a deal that has not yet got its minimum.
	 */
	static function refundPercent($event, $now = null)
	{
		if (self::$fullRefund) {
			return 100;
		}
		// an event that has not yet got its minimum of people may never run, so nothing is kept
		if (Calendars_Deal::state($event) === Calendars_Deal::PROPOSED) {
			return 100;
		}
		$tiers = self::cancellationSchedule($event);
		if (!$tiers) {
			return 100;
		}
		$now = $now ?: time();
		$hours = ((int)$event->getAttribute('startTime') - $now) / 3600;
		foreach ($tiers as $tier) {
			if ($hours >= $tier['hoursBefore']) {
				return $tier['percent'];
			}
		}
		return 0;
	}

	/**
	 * What a customer is refunded for cancelling now, given what they have paid and not yet been refunded.
	 * @method refundAmount
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {number} $net Credits paid and not refunded
	 * @param {integer} [$now=time()]
	 * @return {number}
	 */
	static function refundAmount($event, $net, $now = null)
	{
		$percent = self::refundPercent($event, $now);
		return $percent >= 100 ? (float)$net : round($net * $percent / 100, 2);
	}

	/**
	 * What cancelling would do for a user, for showing before they confirm.
	 * @method cancellationPreview
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {integer} [$now=time()]
	 * @return {array} "paid" (credits paid and not refunded), "refund", "fee", "percent" and "scheduled" (whether a schedule applies)
	 */
	static function cancellationPreview($event, $userId, $now = null)
	{
		$conclusion = Assets_Credits::getPaymentsInfo($userId, $event)['conclusion'];
		$net = max(0, (float)$conclusion['amount'] - (float)Q::ifset($conclusion, 'refunded', 0));
		$percent = self::refundPercent($event, $now);
		$refund = self::refundAmount($event, $net, $now);
		return array(
			'paid' => $net,
			'refund' => $refund,
			'fee' => round($net - $refund, 2),
			'percent' => $percent,
			'scheduled' => self::cancellationSchedule($event) !== null
		);
	}

	/**
	 * Give the people who work an event the access that running it takes. For each label in the config
	 * Calendars/events/staffAccess (label => admin level) the event gets a Streams_Access row for that label
	 * with the level, unless it already has one that is as high. By default staff, organizers and matchmakers get
	 * "manage" (30), which is what the Games plugin asks for before it starts a game or a tournament on an event
	 * and is also what the attendees panel counts as an administrator. A label set to 0 is left out.
	 * Called when an event is created and safe to call again, for events that already exist.
	 * @method grantStaffAccess
	 * @static
	 * @param {Streams_Stream} $event A Calendars/event stream
	 * @return {integer} How many access rows were added or raised
	 */
	static function grantStaffAccess($event)
	{
		$changed = 0;
		foreach ((array)Q_Config::get('Calendars', 'events', 'staffAccess', array()) as $label => $level) {
			$level = (int)$level;
			if ($level <= 0) {
				continue;
			}
			$access = new Streams_Access();
			$access->publisherId = $event->publisherId;
			$access->streamName = $event->name;
			$access->ofContactLabel = $label;
			if ($access->retrieve()) {
				if ((int)$access->adminLevel >= $level) {
					continue;
				}
				// raised by a query on the columns that name the row, which leaves its other levels as they are.
				// save() would key on the role column too, and SQLite stores a missing role as NULL, which no key matches
				Streams_Access::update()->set(array('adminLevel' => $level))->where(array(
					'publisherId' => $event->publisherId,
					'streamName' => $event->name,
					'ofContactLabel' => $label
				))->execute();
				++$changed;
				continue;
			}
			$access->adminLevel = $level;
			$access->save();
			++$changed;
		}
		return $changed;
	}

	/**
	 * Tell the Games plugin that a person has arrived at an event, if the app has it, so that one check-in
	 * leaves both the Calendars attendance record and the Games arrival. Games_Event::checkin() also joins the person to
	 * the event, unless the event Games/checkin/join says not to, which the hook Calendars/after/Games_checkin_join
	 * does for anyone who has not booked. Never throws, because a door scan must not fail for a game.
	 * @method recordArrival
	 * @static
	 * @param {Streams_Stream} $event A Calendars/event stream
	 * @param {string} $userId Who arrived
	 * @return {boolean|null} Whether this was the person's first arrival, or null when Games is not there
	 *  or Calendars/checkin/skipGames is true
	 */
	static function recordArrival($event, $userId)
	{
		if (Q_Config::get('Calendars', 'checkin', 'skipGames', false)
		or !class_exists('Games_Event', true)) {
			return null;
		}
		try {
			return Games_Event::checkin($event, $userId);
		} catch (Exception $e) {
			Q::log("Calendars_Event::recordArrival: " . $e->getMessage() . " (" . $event->name . ", " . $userId . ")");
			return null;
		}
	}

	/**
	 * The relation types under which streams can be related to an event as related participants,
	 * as configured in Assets/service/relatedParticipants.
	 * @method relatedParticipantRelationTypes
	 * @static
	 * @return {array}
	 */
	static function relatedParticipantRelationTypes()
	{
		$types = array();
		foreach (Q_Config::get('Assets', 'service', 'relatedParticipants', array()) as $info) {
			if (!empty($info['relationType'])) {
				$types[] = $info['relationType'];
			}
		}
		return array_values(array_unique($types));
	}

	/**
	 * The relations that attach related participants (kids, pets, ...) to an event.
	 * @method relatedParticipantRelations
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} [$userId] Only the related participants this user brought. By default everybody's.
	 * @return {array} Streams_RelatedTo rows
	 */
	static function relatedParticipantRelations($event, $userId = null)
	{
		$types = self::relatedParticipantRelationTypes();
		if (!$types) {
			return array();
		}
		$criteria = array(
			'toPublisherId' => $event->publisherId,
			'toStreamName' => $event->name,
			'type' => $types
		);
		if ($userId) {
			$criteria['fromPublisherId'] = $userId;
		}
		return Streams_RelatedTo::select()->where($criteria)->ignoreCache()->fetchDbRows();
	}

	/**
	 * The names of the related participant streams of a user that the charge for their seat already covered.
	 * @method paidRelatedParticipants
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {array}
	 */
	static function paidRelatedParticipants($event, $userId)
	{
		$participant = new Streams_Participant();
		$participant->publisherId = $event->publisherId;
		$participant->streamName = $event->name;
		$participant->userId = $userId;
		if (!$participant->retrieve(null, false, array('ignoreCache' => true))) {
			return array();
		}
		$paid = $participant->getExtra('paidRelatedParticipants');
		return is_array($paid) ? $paid : array();
	}

	/**
	 * The related participant streams a user is registering for an event: the ones passed in,
	 * or, if none are passed, the ones already related. Only streams the user
	 * publishes count, and each counts once.
	 * @method relatedParticipantsOf
	 * @static
	 * @param {string} $userId
	 * @param {Streams_Stream|null} $event Needed only when no list is passed
	 * @param {array|null} $relatedParticipants array(array("publisherId" => ..., "streamName" => ...), ...)
	 * @return {array} stream names
	 */
	static function relatedParticipantsOf($userId, $event, $relatedParticipants = null)
	{
		$names = array();
		if (is_array($relatedParticipants)) {
			foreach ($relatedParticipants as $related) {
				$publisherId = Q::ifset($related, 'publisherId', null);
				$streamName = Q::ifset($related, 'streamName', null);
				if ($publisherId === $userId && $streamName) {
					$names[$streamName] = true;
				}
			}
		} elseif ($event) {
			foreach (self::relatedParticipantRelations($event, $userId) as $relation) {
				$names[$relation->fromStreamName] = true;
			}
		}
		return array_keys($names);
	}

	/**
	 * Whether a customer has paid what their booking costs. For an ordinary booking this is what
	 * Assets_Credits::getPaymentsInfo says. On a drop-off the customer has no seat of their own, so the price is
	 * that of their related participants, at the price factor of each kind, and a booking of only free
	 * ones is paid for.
	 * @method fullyPaid
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {string} [$referrerUserId]
	 * @return {boolean}
	 */
	static function fullyPaid($event, $userId, $referrerUserId = null)
	{
		$info = Assets_Credits::getPaymentsInfo($userId, $event, null, $referrerUserId);
		if (!Calendars_RelatedParticipants::dropOff($event)) {
			return (bool)$info['conclusion']['fullyPaid'];
		}
		$payment = $event->getAttribute('payment');
		$names = self::relatedParticipantsOf($userId, $event);
		$list = Assets_Credits::convert(Q::ifset($payment, 'amount', 0), Q::ifset($payment, 'currency', 'credits'), 'credits');
		$due = round($list * Calendars_RelatedParticipants::seatFactor($event, $userId, $names), 2);
		if ($due <= 0) {
			return true;
		}
		$paid = $info['conclusion']['amount'];
		$discount = Assets_Credits::discountInfo($event, $userId, null, $referrerUserId);
		$pricing = Assets_Credits::pricingAdjustment($event, $userId, $due, array('paid' => $paid));
		return $paid > 0 and $paid >= $due - $discount['credits'] - $pricing['credits'];
	}

	/**
	 * How many places an event has taken: every participant who is going, and every
	 * related participant that one of them brought.
	 * @method seatsTaken
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {integer}
	 */
	static function seatsTaken($event)
	{
		$yes = array();
		$participants = Streams_Participant::select()->where(array(
			'publisherId' => $event->publisherId,
			'streamName' => $event->name,
			'state' => 'participating'
		))->ignoreCache()->fetchDbRows();
		foreach ($participants as $p) {
			if ($p->getExtra('going') === 'yes') {
				$yes[$p->userId] = true;
			}
		}
		$taken = Calendars_RelatedParticipants::dropOff($event) ? 0 : count($yes);
		foreach (self::relatedParticipantRelations($event) as $relation) {
			if (isset($yes[$relation->fromPublisherId])) {
				++$taken;
			}
		}
		return $taken;
	}

	/**
	 * Names of related participant streams that the caller is about to charge for in a single payment, so that
	 * the Streams/relateTo hook leaves them alone while they are being related.
	 * @property chargedTogether
	 * @static
	 * @type array
	 */
	public static $chargedTogether = array();

	/**
	 * Take related participants off an event again. Used when adding them failed before they were paid for. The
	 * hook on unrelating refunds only what a payment for that related participant stream recorded, and none was.
	 * @method unrelateRelatedParticipants
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {String} $userId The customer, who publishes the related participants
	 * @param {array} $names Stream names of the related participants
	 */
	static function unrelateRelatedParticipants($event, $userId, $names)
	{
		foreach (self::relatedParticipantRelations($event, $userId) as $relation) {
			if (!in_array($relation->fromStreamName, $names)) {
				continue;
			}
			try {
				Streams::unrelate($userId, $event->publisherId, $event->name, $relation->type,
					$userId, $relation->fromStreamName, array('skipAccess' => true));
			} catch (Exception $e) {
			}
		}
	}

	/**
	 * Add related participants to a booking that has already been made, and charge for the new ones.
	 * Related participants already on the event, and those already paid for, are left alone. Taking a
	 * related participant off a paid booking is not supported, because the charge for that place would
	 * stay with the host: cancel the booking and book again instead.
	 * @method addRelatedParticipants
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId Someone who is going to the event
	 * @param {array} $relatedParticipants array(array("publisherId" => ..., "streamName" => ...), ...)
	 * @param {array} [$options] Passed on to Assets::pay
	 * @throws Streams_Exception_Full If the new related participants do not fit under peopleMax
	 * @throws Assets_Exception_NotEnoughCredits If the user cannot pay for them. They are not added then.
	 * @return {array} The stream names of the related participants added
	 */
	static function addRelatedParticipants($event, $userId, $relatedParticipants, $options = array())
	{
		$before = array();
		foreach (self::relatedParticipantRelations($event, $userId) as $relation) {
			$before[$relation->fromStreamName] = true;
		}
		$new = array();
		foreach (self::relatedParticipantsOf($userId, $event, $relatedParticipants) as $name) {
			if (!isset($before[$name])) {
				$new[] = $name;
			}
		}
		if (!$new) {
			return array();
		}
		Calendars_RelatedParticipants::checkLimits($event, $userId, array_merge(array_keys($before), $new), $new);
		$peopleMax = (int)$event->getAttribute('peopleMax', 0);
		if (self::seatsTaken($event) + Calendars_Waitlist::seatsHeld($event, $userId) + count($new) > $peopleMax) {
			throw new Streams_Exception_Full(array('type' => 'event'));
		}
		$added = array();
		$relationTypes = array();
		// the customer is already going, so relating a related participant would charge for it on its own
		// (see the Streams/relateTo hook); this method charges for all of them in one payment instead
		$previous = self::$chargedTogether;
		self::$chargedTogether = array_merge($previous, $new);
		try {
			// relateParticipants makes the event's related participants of this customer exactly the list it is given,
			// so the ones already there are in it too
			$list = array();
			foreach (array_merge(array_keys($before), $new) as $name) {
				$list[] = array('publisherId' => $userId, 'streamName' => $name);
			}
			self::relateParticipants($userId, $event, $list);
		} catch (Exception $e) {
			self::$chargedTogether = $previous;
			self::unrelateRelatedParticipants($event, $userId, $new);
			throw $e;
		}
		self::$chargedTogether = $previous;
		foreach (self::relatedParticipantRelations($event, $userId) as $relation) {
			if (in_array($relation->fromStreamName, $new)) {
				$added[] = $relation->fromStreamName;
				$relationTypes[$relation->fromStreamName] = $relation->type;
			}
		}

		$payment = $event->getAttribute('payment');
		$isPublisher = $userId == $event->publisherId;
		$isAdmin = (bool)Users::roles($event->publisherId, Q_Config::expect('Calendars', 'events', 'admins'));
		if (Q::ifset($payment, 'type', null) === 'required' && !$isPublisher && !$isAdmin) {
			$covered = self::paidRelatedParticipants($event, $userId);
			$owed = array();
			foreach ($added as $name) {
				if (!in_array($name, $covered)) {
					$owed[] = $name;
				}
			}
			$due = round(Q::ifset($payment, 'amount', 0) * Calendars_RelatedParticipants::seatFactor($event, $userId, $owed), 2);
			if ($owed and $due <= 0) {
				// every one of them is free
				$owed = array();
			}
			if ($owed) {
				try {
					$result = Assets::pay(
						Users::communityId(),
						$userId,
						$due,
						Calendars::EVENT_PARTICIPATION,
						array_merge($options, array(
							'toPublisherId' => $event->publisherId,
							'toStreamName' => $event->name,
							'currency' => Q::ifset($payment, 'currency', 'credits'),
							'autoCharge' => Q::ifset($options, 'autoCharge', false)
								&& Q_Config::get('Calendars', 'events', 'allowAutoCharge', false)
						))
					);
				} catch (Exception $e) {
					// an automatic charge that fails throws, and the related participants were not paid for
					self::unrelateRelatedParticipants($event, $userId, $added);
					throw $e;
				}
				if (empty($result['success'])) {
					self::unrelateRelatedParticipants($event, $userId, $added);
					throw new Assets_Exception_NotEnoughCredits(array('missing' => $due));
				}
				$participant = new Streams_Participant();
				$participant->publisherId = $event->publisherId;
				$participant->streamName = $event->name;
				$participant->userId = $userId;
				if ($participant->retrieve(null, false, array('ignoreCache' => true))) {
					$participant->setExtra('paidRelatedParticipants', array_values(array_unique(array_merge($covered, $owed))));
					$participant->save();
				}
			}
		}
		Q::event('Calendars/event/relatedParticipants', compact('event', 'userId', 'added'), 'after');
		return $added;
	}

	/**
	 * Relate additional streams (pets, ...) to event
	 * @method relateParticipants
	 * @static
	 * @param {String} $userId
	 * @param {Streams_Stream} $event
	 * @param {Array} $relatedParticipants array in format [["publisherId" => ..., "streamName" => ...], ...]
	 * @throws
	 */
	static function relateParticipants ($userId, $event, $relatedParticipants) {
		if (!is_array($relatedParticipants)) {
			return;
		}

		$possibleRelatedParticipants = Q_Config::get('Assets', 'service', 'relatedParticipants', array());
		$possibleRelations = array();
		foreach ($possibleRelatedParticipants as $possibleRelatedParticipant) {
			$possibleRelations[] = $possibleRelatedParticipant["relationType"];
		}
		$alreadyRelatedParticipants = Streams_RelatedTo::select()->where(array(
			"toPublisherId" => $event->publisherId,
			"toStreamName" => $event->name,
			"fromPublisherId" => $userId,
			'type' => $possibleRelations
		))->fetchDbRows();

		// relate participants
		foreach ($relatedParticipants as $relatedParticipant) {
			$publisherId = Q::ifset($relatedParticipant, "publisherId", null);
			$streamName = Q::ifset($relatedParticipant, "streamName", null);

			if (!$publisherId || !$streamName) {
				continue;
			}
			// a user can only register streams of their own
			if ($publisherId !== $userId) {
				continue;
			}

			$streamToRelate = Streams_Stream::fetch($publisherId, $publisherId, $streamName);
			if (!$streamToRelate || !is_null($streamToRelate->closedTime)) {
				continue;
			}

			// remove participants
			foreach ($alreadyRelatedParticipants as $index => $alreadyRelatedParticipant) {
				if ($alreadyRelatedParticipant->fromStreamName == $streamName) {
					unset($alreadyRelatedParticipants[$index]);
				}
			}

			$streamToRelate->relateTo($event, $streamToRelate->type, null, array(
				"skipAccess" => true,
				"ignoreCache" => true,
				"weight" => time()
			));
		}

		// remove participants
		foreach ($alreadyRelatedParticipants as $alreadyRelatedParticipant) {
			Streams::unrelate(
				$userId,
				$alreadyRelatedParticipant->toPublisherId,
				$alreadyRelatedParticipant->toStreamName,
				$alreadyRelatedParticipant->type,
				$alreadyRelatedParticipant->fromPublisherId,
				$alreadyRelatedParticipant->fromStreamName,
				array("skipAccess" => true)
			);
		}
	}

    /**
     * Determines whether a user is marked as "going" to a given event stream.
     *
     * If no user ID is provided, the currently logged-in user will be used.
     * The method attempts to retrieve the corresponding Streams_Participant
     * record and returns either the "going" status or extended information
     * depending on the $withParticipant flag.
     *
     * @method getGoing
     * @static
     * @param {Object} event
     *   The event stream object. Must contain `publisherId` and `name` properties.
     * @param {Number|null} [userId=null]
     *   Optional user ID. If omitted or falsy, the currently logged-in user is used.
     * @param {Boolean} [withParticipant=false]
     *   Whether to return the participant object together with the going status.
     * @return {String|Object}
     *   Returns one of the following:
     *   - `"no"` if the user is not a participant and `$withParticipant` is false
     *   - A string value of the participant's `going` extra field if found
     *   - An object `{ participant: null, going: "no" }` if not found and `$withParticipant` is true
     *   - An object `{ participant: Streams_Participant, going: String }` if found and `$withParticipant` is true
     */
	static function getGoing($event, $userId = null, $withParticipant = false) {
		if (!$userId) {
			$loggedInUser = Users::loggedInUser();
			$userId = Q::ifset($loggedInUser, "id", null);
		}

		$participant = new Streams_Participant();
		$participant->publisherId = $event->publisherId;
		$participant->streamName = $event->name;
		$participant->userId = $userId;
		if (!$participant->retrieve(null, false, array("ignoreCache" => true))) {
            if ($withParticipant) {
                return array(
                    'participant' => null,
                    'going' => 'no'
                );
            }
			return 'no';
		}

        if ($withParticipant) {
            return array(
                'participant' => $participant,
                'going' => $participant->getExtra('going')
            );
        }

		return $participant->getExtra('going');
	}
	/**
	 * Make events import from CSV file.
	 * @method import
	 * @static
	 * @param {Streams_Stream} $taskStream Required. Stream with filled instruction field.
	 * @throws
	 * @return void
	 */
	static function import($taskStream)
	{
		// increase memory limit
		ini_set('memory_limit', '500M');
		
		$texts = Q_Text::get('Calendars/content')['import'];

		if (!($taskStream instanceof Streams_Stream)) {
			throw new Exception($texts['taskStreamInvalid']);
		}

		$instructions = $taskStream->instructions;
		if (empty($instructions)) {
			throw new Exception($texts['instructionsEmpty']);
		}
		$instructions = json_decode($instructions);

		$luid = Users::loggedInUser(true)->id;

		// Send the response and keep going.
		// WARN: this potentially ties up the PHP thread for a long time
		$timeLimit = Q_Config::get('Streams', 'import', 'timeLimit', 100000);
		ignore_user_abort(true);
		set_time_limit($timeLimit);
		session_write_close();

		// count the number of rows
		$lineCount = count($instructions);
		$taskStream->setAttribute('items', $lineCount);

		$requiredFields = array(
			'event_title',
			'interest',
			'venue_address',
			'start_time'
		);

		$mappedTitle = array(
			'interest' => 'interestTitle',
			'event_title' => 'eventTitle',
			'venue_name' => 'venueName',
			'venue_address' => 'placeId',
			'venue_area' => 'areaSelected',
			'start_time' => 'localStartDateTime',
			'end_time' => 'localEndDateTime',
			'event_main_url' => 'eventUrl',
			'event_image_url' => 'icon',
			'contact' => 'contact',
			'event_description' => 'description',
			'tickets_url' => 'ticketsUrl',
			'speaker' => 'speaker',
			'leader' => 'leader'
		);

		$arguments = @compact(
		"instructions","taskStream", "lineCount",
			"luid", "mappedTitle", "requiredFields", "texts"
		);

		// pause offline notifications
		Streams_Notification::pause();

		// test processing
		$exceptions = self::import_process($arguments);

		// resume offline notifications
		Streams_Notification::resume();

		if (count($exceptions)) {
			$taskStream->setAttribute("processed", 0);
			$taskStream->setAttribute("progress", 0);
			$taskStream->save();

			$errors = array();
			foreach($exceptions as $i => $exception) {
				$errors[Q::interpolate($texts['errorLine'], array($i))] = $exception->getMessage();
			}

			$taskStream->post($luid, array(
				'type' => 'Streams/task/error',
				'instructions' => $errors,
			), true);

			return;
		}

		// if we reached here, then the task has completed
		$taskStream->setAttribute('complete', 1);
		$taskStream->save();
		$taskStream->post($luid, array(
			'type' => 'Streams/task/complete'
		), true);
	}

	/**
	 * Make process of import task
	 * @method import_process
	 * @param {array} $params
	 * @throws
	 * @return {array} 	$exceptions
	 */
	private static function import_process($params) {
		$fields = array();

		$instructions = $params['instructions'];
		//$instructions = array($instructions[0], $instructions[1], $instructions[2]);
		$taskStream = $params['taskStream'];
		$currentCommunityId = $taskStream->getAttribute("communityId", Users::currentCommunityId(true));
		$mainCommunityId = Users::communityId();
		$lineCount = $params['lineCount'];
		$luid = $params['luid'];
		$mappedTitle = $params['mappedTitle'];
		$requiredFields = $params['requiredFields'];
		$texts = $params['texts'];

		$exceptions = array();

		function clear ($value) {
			$value = preg_replace("/[\n\r|\r|\n]/", " ", $value);
			return trim($value);
		}

		// start parsing the rows
		foreach ($instructions as $j => $line) {
			if (!$line) {
				continue;
			}
			if (++$j === 1) {
				// get the fields from the first row
				$fields = array_map(function ($val) {
					return Q_Utils::normalize(trim(preg_replace("/[^A-Za-z0-9 ]/", '', $val)));
				}, $line);

				// check for required fields
				foreach($requiredFields as $item) {
					if (!in_array($item, $fields)) {
						$exceptions[$j] = new Exception(Q::interpolate($texts['fieldNotFound'], array($item)));
						return $exceptions;
					}
				}

				continue;
			}

			$processed = $taskStream->getAttribute('processed', 0);
			if ($j <= $processed) {
				continue;
			}
			$empty = true;
			foreach ($line as $v) {
				if ($v) {
					$empty = false;
					break;
				}
			}
			if ($empty) {
				continue;
			}

			$data = array(
				'communityId' => $currentCommunityId,
				'publisherId' =>  $currentCommunityId
			);
			$start_time = $end_time = array();

			try {
				foreach ($line as $i => $value) {
					$field = $fields[$i];

					// skip fields not required for event
					if (!Q::ifset($mappedTitle, $field, null)) {
						continue;
					}

					if (empty($value)) {
						$value = clear($value);
					} elseif (in_array($field, array('interest', 'speaker', 'leader'))) {
						$result = array();
						$rows = array_map('trim', preg_split("/\r\n|\n|\r/", trim($value)));
						foreach ($rows as $row) {
							$result = array_merge($result, explode(',', $row));
						}
						$value = array_map('trim', $result);
					} elseif ($field == 'start_time') {
						$start_time = array_filter(explode("\n", $value));
						$start_time = array_map('clear', $start_time);
					} elseif ($field == 'end_time') {
						$end_time = array_filter(explode("\n", $value));
						$end_time = array_map('clear', $end_time);
					} else {
						$value = clear($value);
					}

					switch ($field) {
						case 'venue_address':
							if (empty($value)) {
								break;
							}
							// seems address, let's get placeId
							if (preg_match('/\s/', $value)) {
								$location = Places::autocomplete($value, true);
								$value = $location[0]['place_id'];
							}
							break;
						case 'venue_area':
							if (empty($value)) {
								break;
							}

							$locationStream = Places_Location::stream(null, $mainCommunityId, $data['placeId']);
							$areaStream = Places_Location::addArea($locationStream, $value)[0];
							$currentArea = $value; // need later to compare with already added events
							$value = json_encode(array(
								'publisherId' => $areaStream->publisherId,
								'streamName' => $areaStream->name,
								'text' => $value
							));
							break;
						case 'interest':
							if (empty($value)) {
								break;
							}
							foreach ($value as $item) {
								// create interest stream if not exists
								Streams::getInterest($item, $mainCommunityId);
							}
							break;
						case 'start_time':
						case 'end_time':
							// set dateTime to format yyyy/mm/dd hh:mm:ss
							break;
					}

					$data[$mappedTitle[$field]] = $value;
				}

				foreach ($start_time as $timeIndex => $localStartDateTime) {
					// check whether this event already created
					$addedEvents = Streams_Stream::select()->where(array(
						'title' => $data['eventTitle'],
						'type' => 'Calendars/event',
						'closedTime' => null
					))->fetchDbRows();
					$locationStream = Places_Location::stream($mainCommunityId, $mainCommunityId, $data['placeId']);
					$alreadyAdded = false;
					$addedEvent = null;
					foreach ($addedEvents as $addedEvent) {
						$addedEvent = Streams_Stream::fetch($addedEvent->publisherId, $addedEvent->publisherId, $addedEvent->name);
						$addedEventLocation = Places_Location::fromStream($addedEvent);
						if (
							$addedEventLocation['name'] == $locationStream->name
							&& (empty($currentArea) || Q::ifset($addedEventLocation, 'area', 'title', null) == $currentArea)
							&& $addedEvent->getAttribute('localStartDateTime') == $localStartDateTime
						) {
							$alreadyAdded = true;
							break 1;
						}
					}

					if ($alreadyAdded && $addedEvent instanceof Streams_Stream) {
						$event = $addedEvent;
						$startTime = self::calculateStartTime($localStartDateTime, $locationStream);
						$endTime = $startTime + self::calculateDuration($localStartDateTime, Q::ifset($end_time, $timeIndex, null));
						$event->setAttribute('startTime', $startTime);
						$event->setAttribute('endTime', $endTime);

						$event->content = $data['description'];
						$event->save();

						// import icon to existing event stream
						self::importIcon($data['icon'], $event);
					} else {
						$data['localStartDateTime'] = $localStartDateTime;
						$data['localEndDateTime'] = Q::ifset($end_time, $timeIndex, null);

						$event = self::create($data);
					}

					// relate event to Calendars/calendar/main category
					self::relateToCommunity($event, $currentCommunityId);

					if ($mainCommunityId != $currentCommunityId && (bool)$taskStream->getAttribute('toMainCommunityToo')) {
						self::relateToCommunity($event, $mainCommunityId);
					}

					// join speakers
					self::joinSpeakers($event, Q::ifset($data, 'speaker', null));
					// join leaders
					self::joinSpeakers($event, Q::ifset($data, 'leader', null), "leader");
				}
			} catch (Exception $e) {
				$exceptions[$j] = $e;
			}

			$processed = $j;
			$taskStream->setAttribute('processed', $processed);
			$progress = ($j/$lineCount) * 100;
			$taskStream->setAttribute('progress', $progress);
			$taskStream->save();
			$taskStream->post($luid, array(
				'type' => 'Streams/task/progress',
				'instructions' => @compact('processed', 'progress'),
			), true);
		}

		return $exceptions;
	}
	/**
	 * Participate speakers
	 * @method joinSpeakers
	 * @param {Streams_Stream} $event
	 * @param {array|string} $speakers emails or full names
	 * @param {string} $role
	 * @throws
	 */
	static function joinSpeakers ($event, $speakers, $role="speaker") {
		if (empty($speakers)) {
			return;
		}

		if (!($event instanceof Streams_Stream)) {
			throw new Exception('Calendars_Event::joinSpeakers: $event is not stream');
		}

		foreach ($speakers as $speaker) {
			if (empty($speaker)) {
				continue;
			}

			$userId = null;

			if (filter_var($speaker, FILTER_VALIDATE_EMAIL)) {
				$user = Users_User::select()->where(array(
					'emailAddress' => strtolower($speaker)
				))->orWhere(array(
					'emailAddressPending' => strtolower($speaker)
				))->fetchDbRow();

				if ($user) {
					$userId = $user->id;
				}
			} else {
				$streamsAvatar = Streams_Avatar::select()->where(new Db_Expression(
					"concat(firstName, ' ', lastName)='$speaker'"
				))->fetchDbRow();

				if ($streamsAvatar) {
					$userId = $streamsAvatar->publisherId;
				}
			}

			if ($userId) {
				self::going($event, $userId, 'yes', array(
					'skipPayment' => true,
					'skipSubscription' => true,
					'skipRecurringParticipant' => true,
					'extra' => compact("role")
				));

				$label = null;
				switch($role) {
					case "speaker":
						$label = "Users/speakers";
						break;
					case "leader":
						$label = "Users/hosts";
				}

				if ($label) {
					// add appropriate label
					Users_Contact::addContact($event->publisherId, $label, $userId, '', null, true);
					if ($event->publisherId != Users::communityId()) {
						Users_Contact::addContact(Users::communityId(), $label, $userId, '', null, true);
					}
				}
			}
		}
	}

	/**
	 * Get nearest date from time slots
	 * @method getNearestDate
	 * @param {array} $timeSlots
	 * @param {Streams_Stream|null} $locationStream
	 * @param {string} [$timezone] Used when there is no location stream
	 * @return {array} array of start, end dates as timestamps
	 */
	static function getNearestDate ($timeSlots, $locationStream, $timezone = null) {
		$currentTimestamp = self::calculateStartTime("now", $locationStream, $timezone);

		$timestamp = $currentTimestamp;
		for ($i = 0; $i < 8; $i++) {
			$weekDay = date('D', $timestamp);
			$dateString = date('Y-m-d', $timestamp);

			if ($timeSlots[$weekDay]) {
				foreach ($timeSlots[$weekDay] as $timeSlot) {
					$startTime = self::calculateStartTime($dateString.' '.$timeSlot[0], $locationStream, $timezone);
					if ($startTime <= $currentTimestamp) {
						continue;
					}

					$endTime = $timeSlot[1] ? self::calculateStartTime($dateString.' '.$timeSlot[1], $locationStream, $timezone) : null;

					return array($startTime, $endTime);
				}
			}

			$timestamp = strtotime('+1 day', $timestamp);
		}

		return null;
	}

	/**
	 * Get Calendars/availability by event
	 * @method getAvailability
	 * @param {Streams_Stream} $event
	 * @return {Streams_Stream|null}
	 */
	static function getAvailability ($event) {
		$relation = Streams_RelatedTo::select()->where(array(
			"fromPublisherId" => $event->publisherId,
			"fromStreamName" => $event->name,
			"toStreamName like " => 'Calendars/availability/%',
		))->fetchDbRow();

		if ($relation) {
			return Streams_Stream::fetch($relation->toPublisherId, $relation->toPublisherId, $relation->toStreamName);
		}

		return null;
	}

	/**
	 * Get Assets/service by event
	 * @method getAvailability
	 * @param {Streams_Stream} $event
	 * @return {Streams_Stream|null}
	 */
	static function getService ($event) {
		$availability = self::getAvailability($event);

		if (!$availability) {
			return  null;
		}

		$relation = Streams_RelatedTo::select()->where(array(
			"fromPublisherId" => $availability->publisherId,
			"fromStreamName" => $availability->name,
			"toStreamName like " => 'Assets/service/%',
		))->fetchDbRow();

		if ($relation) {
			return Streams_Stream::fetch($relation->toPublisherId, $relation->toPublisherId, $relation->toStreamName);
		}

		return null;
	}

	/**
	 * Post a message to Calendars/event about webrtc teleconference
	 * @method postMessage
	 * @param {Streams_Stream} $streamWebrtc
	 * @param {string} $action can be "join", "leave", "relate" and "unrelate"
	 * @param {Streams_Stream} [$relatedStream=null] pass it if action = "relate" or "unrelate"
	 */
	static function postMessage ($streamWebrtc, $action, $relatedStream = null) {
		list($relations, $streams) = $streamWebrtc->related(null, false, array(
			'type' => 'Calendars/event/webrtc',
			'where' => array(
				'toStreamName' => new Db_Range('Calendars/event/', false, false, true)
			),
			'skipAccess' => true
		));
		$streamEvent = reset($streams);
		if (empty($streamEvent)) {
			return;
		}
		$streamEvent = Streams::fetchOne(null, $streamEvent->publisherId, $streamEvent->name);
		$instructions = array(
			'publisherId' => $streamWebrtc->publisherId,
			'streamName' => $streamWebrtc->name,
			'url' => $streamWebrtc->url()
		);
		switch ($action) {
			case 'join':
				if ($streamWebrtc->participatingCount == 1) {
					$type = 'webrtc';
					$what = 'started';
				}
				break;
			case 'leave':
				if ($streamWebrtc->participatingCount == 0) {
					$type = 'webrtc';
					$what = 'ended';
				}
				break;
			case 'livestreamStart':
				$type = 'livestream';
				$what = 'started';
				/* $livestreamStream = Streams::fetchOne(null, $relatedStream['publisherId'], $relatedStream['streamName']);
		

				$addedUsers = Streams_Avatar::select()->where(array(
						'toUserId' => $relatedStream['publisherId']
					))->limit(1)->fetchDbRow();

				$addedUsers = Streams_Avatar::fetch('', $relatedStream['publisherId'])

				$user = Users::fetch($user, true);

				
				$instructions['url'] = $livestreamStream->url(); */
				$instructions['publisherId'] = $relatedStream['publisherId'];
				$instructions['streamName'] = $relatedStream['streamName'];
				Streams::relate(
					null,
					$streamEvent->publisherId,
					$streamEvent->name,
					'Media/livestream',
					$relatedStream['publisherId'],
					$relatedStream['streamName'],
					array('skipAccess' => true)

				);
				break;
			case 'livestreamStop':
				$type = 'livestream';
				$what = 'stopped';
			case 'relate': //probably we should remove relate and unrelate parts
				if ($relatedStream->type === 'Media/webrtc/livestream') {
					$type = 'livestream';
					$what = 'started';
					$instructions['related']['publisherId'] = $relatedStream->publisherId;
					$instructions['related']['streamName'] = $relatedStream->name;
					$instructions['related']['url'] = $relatedStream->url();
				}
				break;
			case 'unrelate':
				if ($relatedStream->type === 'Media/webrtc/livestream') {
					$type = 'livestream';
					$what = 'ended';
					$instructions['related']['publisherId'] = $relatedStream->publisherId;
					$instructions['related']['streamName'] = $relatedStream->name;
					$instructions['related']['url'] = $relatedStream->url();
				}
				break;
			default:
				return false;
		}
		if (!$type or !$what) {
			return false;
		}
		$messageType = ($type === 'livestream') 
			? "Media/livestream/$what" 
			: "Calendars/event/$type/$what";
		$streamEvent->post($streamEvent->publisherId, array(
			'type' => $messageType,
			'instructions' => $instructions
		), true);
		return true;
	}
	
	/**
	 * Generates ics rule for recurring event
	 * @method recurrenceRule
	 * @param {string} $publisherId
	 * @param {string} $streamName
	 * @param {string} $userId
	 */
	static function recurrenceRule ($publisherId, $streamName, $userId) {
		$participant = new Streams_Participant();
		$participant->userId = $userId;
		$participant->publisherId = $publisherId;
		$participant->streamName = $streamName;

		if($participant->retrieve(null, false, array("ignoreCache" => true))) {
			$freq = $participant->getExtra('period');
			$days = $participant->getExtra('days');
			$startDate = $participant->getExtra('startDate');
			$endDate = $participant->getExtra('endDate');
		} else {
			$freq = $recurringInfoStream->getAttribute('period');
			$days = $recurringInfoStream->getAttribute('days');
		}

		$origDaysAbbr = array_keys($days);
		$twoLattersAbbr = [];
		foreach($origDaysAbbr as $abbr) {
			if(strtolower($abbr) == 'sun') {
				$twoLattersAbbr[] = 'SU';
			} else if(strtolower($abbr) == 'mon') {
				$twoLattersAbbr[] = 'MO';
			} else if(strtolower($abbr) == 'tue') {
				$twoLattersAbbr[] = 'TU';
			} else if(strtolower($abbr) == 'wed') {
				$twoLattersAbbr[] = 'WE';
			} else if(strtolower($abbr) == 'thu') {
				$twoLattersAbbr[] = 'TH';
			} else if(strtolower($abbr) == 'fri') {
				$twoLattersAbbr[] = 'FR';
			} else if(strtolower($abbr) == 'sat') {
				$twoLattersAbbr[] = 'SA';
			}
		}
		$byDay = implode(',', $twoLattersAbbr);
		$rrule = 'RRULE:';
		if($freq && !empty($freq)) {
			$rrule .= "FREQ=" . strtoupper($freq);
		}
		if($endDate) {
			$tzFormat = date("Ymd\THis\Z", strtotime($endDate));
			$rrule .= ";UNTIL=" . $tzFormat;
		}
		if(count($twoLattersAbbr) > 0) {
			$rrule .= ";BYDAY=" . $byDay;
		}

		if($rrule != 'RRULE:') {
			return $rrule;
		} else {
			return null;
		}
	}

	/**
	 * Reschedule an event by updating its startTime and adjusting related events
	 * @method reschedule
	 * @static
	 * @param {string} $publisherId The publisher of the event
	 * @param {string} $streamName The name of the event stream
	 * @param {integer} $newStartTime The new start time timestamp
	 * @param {array} [$options=array()] Additional options
	 * @param {string} [$options.asUserId] The user performing the reschedule
	 * @return {Streams_Stream} The updated event stream
	 */
	static function reschedule($publisherId, $streamName, $newStartTime, $options = array())
	{
		$asUserId = Q::ifset($options, 'asUserId', Users::loggedInUser(true)->id);
		
		// Fetch the event stream
		$event = Streams::fetchOne($asUserId, $publisherId, $streamName, true);
		
		// Check if user has permission to edit this event
		// if (!$event->testWriteLevel('edit')) {
		// 	throw new Users_Exception_NotAuthorized();
		// }
		
		// Get old startTime and endTime
		$oldStartTime = (int)$event->getAttribute('startTime', 0);
		if (!$oldStartTime) {
			throw new Q_Exception("Event doesn't have a startTime");
		}
		$oldEndTime = (int)$event->getAttribute('endTime', 0);
		if (!$oldEndTime) {
			throw new Q_Exception("Event doesn't have an endTime");
		}
		
		// Calculate the event's duration
		$eventDuration = $oldEndTime - $oldStartTime;
		
		// Calculate the time shift for the event being rescheduled
		$timeShift = $newStartTime - $oldStartTime;
		
		if ($timeShift === 0) {
			return $event; // No change needed
		}
		
		// Events in between move in the OPPOSITE direction by the event's DURATION
		// If event moves forward (+timeShift), other events move backward (-eventDuration)
		// If event moves backward (-timeShift), other events move forward (+eventDuration)
		$otherEventsShift = $timeShift > 0 ? -$eventDuration : $eventDuration;
		
		// Find all calendars this event is related to
		list($relations, $calendars) = Streams::related(
			$asUserId,
			$publisherId,
			$streamName,
			false,
			array('type' => array('Calendars/event', 'Calendars/events'), 'skipAccess' => true)
		);
		
		// Determine the range of events to check
		// We need to select events that are IN BETWEEN the old and new positions
		// If moving forward: events between oldStartTime (inclusive) and newStartTime (inclusive)
		// If moving backward: events between newStartTime (inclusive) and oldStartTime (inclusive)
		if ($timeShift > 0) {
			// Moving forward - select events that will be pushed back
			$minTime = $oldStartTime;
			$maxTime = $newStartTime;
		} else {
			// Moving backward - select events that will be pushed forward
			$minTime = $newStartTime;
			$maxTime = $oldStartTime;
		}
		
		// Collect all events to update and check permissions
		$eventsToUpdate = array();
		$calendarUpdates = array();
		
		foreach ($calendars as $calendar) {
			// Check if user has permission to manage relations on this calendar
			// if (!$calendar->testWriteLevel('relations')) {
			// 	throw new Users_Exception_NotAuthorized();
			// }
			
			$relationType = null;
			foreach ($relations as $rel) {
				if ($rel->toStreamName === $calendar->name 
				&& $rel->toPublisherId === $calendar->publisherId) {
					$relationType = $rel->type;
					break;
				}
			}
			
			if (!$relationType) {
				continue;
			}
			
			// Get all events in this calendar within the affected time range
			// These are events whose weight (startTime in relations) falls in the range
			list($categoryRelations, $categoryEvents) = Streams::related(
				$asUserId,
				$calendar->publisherId,
				$calendar->name,
				true,
				array(
					'min' => $minTime,
					'max' => $maxTime,
					'type' => $relationType,
					'skipAccess' => true
				)
			);
			
			$calendarKey = $calendar->publisherId . "\t" . $calendar->name . "\t" . $relationType;
			$calendarUpdates[$calendarKey] = array(
				'calendar' => $calendar,
				'relationType' => $relationType,
				'updates' => array()
			);
			
			foreach ($categoryRelations as $relation) {
				$name = $relation->fromStreamName;
				$relatedEvent = Q::ifset($categoryEvents, $name, null);
				if (!$relatedEvent) {
					continue;
				}
				
				// Check if user has permission to edit this event
				// if (!$relatedEvent->testWriteLevel('edit')) {
				// 	throw new Users_Exception_NotAuthorized();
				// }
				
				$eventKey = $relatedEvent->publisherId . "\t" . $relatedEvent->name;
				
				if ($name === $streamName) {
					// This is the event being rescheduled
					$calendarUpdates[$calendarKey]['updates'][] = array(
						'fromStreamName' => $name,
						'newWeight' => $newStartTime
					);
				} else {
					// Other events in the range move by the event's duration in opposite direction
					$currentWeight = $relation->weight;
					$newWeight = $currentWeight + $otherEventsShift;
					
					$calendarUpdates[$calendarKey]['updates'][] = array(
						'fromStreamName' => $name,
						'newWeight' => $newWeight
					);
					
					// Store event for updating if not already stored
					if (!isset($eventsToUpdate[$eventKey])) {
						$eventsToUpdate[$eventKey] = $relatedEvent;
					}
				}
			}
		}
		
		// Update all affected events' startTime and endTime
		foreach ($eventsToUpdate as $relatedEvent) {
			$relatedStartTime = (int)$relatedEvent->getAttribute('startTime', 0);
			$relatedEndTime = (int)$relatedEvent->getAttribute('endTime', 0);
			
			$relatedEvent->setAttribute('startTime', $relatedStartTime + $otherEventsShift);
			if ($relatedEndTime) {
				$relatedEvent->setAttribute('endTime', $relatedEndTime + $otherEventsShift);
			}
			$relatedEvent->changed();
		}
		
		// Update the main event's startTime and endTime
		$event->setAttribute('startTime', $newStartTime);
		$newEndTime = $newStartTime + $eventDuration;
		$event->setAttribute('endTime', $newEndTime);
		$event->changed();
		
		// Update all relations in each calendar
		foreach ($calendarUpdates as $calendarUpdate) {
			$calendar = $calendarUpdate['calendar'];
			$relationType = $calendarUpdate['relationType'];
			
			foreach ($calendarUpdate['updates'] as $update) {
				Streams::updateRelations(
					$asUserId,
					$calendar->publisherId,
					$calendar->name,
					$publisherId,
					$update['fromStreamName'],
					array($relationType => $update['newWeight']),
					array('skipAccess' => true)
				);
			}
		}
		
		return $event;
	}
}