<?php
/**
 * @module Calendars
 */
/**
 * Class for dealing with calendar availabilities
 * 
 * @class Calendars_Availability
 */
class Calendars_Availability {
	/**
	 * relation type recurring category related to availability
	 */
	const recurringRelationType = "Calendars/recurring";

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
	 * Get all the Calendars/availability streams the user is participating in
	 * @method participating
	 * @param {string} $userId If null, currently logged in user used.
	 * @return {array} The streams, filtered by the above parameters
	 */
	static function participating($userId = null) {
		if (!isset($userId)) {
			$userId = Users::loggedInUser(true)->id;
		}

		return Streams::participating("Calendars/availability", @compact("userId"));
	}
	/**
	 * Used to create or update availability
	 * @method aggregate
	 * @param {array} $options
	 * @param {array} $options.template Required. Calendars availability stream info array('publisherId' => ..., 'streamName' => ...)
	 * @param {array} $options.location Required. Location info in format:
	 * array(
	 * 		'publisherId' => ...,
	 * 		'placeId' => ...,
	 * 		'area' => array(
	 * 			'publisherId' => ...,
	 * 			'streamName' => ...
	 * 		)
	 *  )
	 * @param {array} $options.timeSlots Required. Time slots in format array('Mon' => array(array('7:00', '8:00'), ...), ...)
	 * @param {array} [$options.availability] Availability stream data array('publisherId' => ..., 'streamName' => ...). If this
	 * param defined - it means 'edit' mode.
	 * @param {array} [$options.labels]	Optional. Labels in format array('Users/guests' => "Guest")
	 * @param {Int} [$options.peopleMin] People minimum. If omit, default used from Calendars/events/defaults config.
	 * @param {Int} [$options.peopleMax] People max. If omit, default used from Calendars/events/defaults config.
	 * @param {array|string} [$options.relatedParticipantLabels] The words, price factors and maximums for the kids,
	 * pets or others a customer registers, as in Calendars_RelatedParticipants::normalizeLabels. If the key is
	 * present and the set is empty, the availability's own set is removed and it follows its service again.
	 * If the key is missing, nothing changes.
	 * @param {boolean} [$options.dropOff] With a set of labels: whether the customer leaves them and takes no place
	 * @param {integer|string} [$options.dealHours] Makes the events of this availability deals: each runs only if its
	 * peopleMin is booked this many hours before it starts, and is cancelled and refunded if not. If the key is present
	 * and empty, the availability's own setting is removed and it follows its service again. If it is missing, nothing changes.
	 * @param {string} [$options.dealConfirmAt] "minimum" (confirm the moment the minimum is booked) or "deadline"
	 * @throws Q_Exception
	 * @throws Q_Exception_MissingRow
	 *
	 * @return {Streams_Stream} Availability stream
	 */
	static function aggregate($options, $skipAccess = false)
	{
		$user = Users::loggedInUser(true);
		$data = Q::take($options, array(
			'availability' => null,
			'location' => null,
			'template' => null,
			'timeSlots' => null,
			'teleconference' => null,
			'teleconferenceUrl' => null,
			'timezone' => null,
			'recurringStartDate' => null,
			'recurringEndDate' => null,
			'labels' => null,
			'peopleMin' => null,
			'peopleMax' => null
		));

		// how it is held: in person, online or both. With a mode, the mode decides what is kept of the
		// location and the online part, so that an availability that changes from one to the other leaves nothing behind
		$mode = Calendars_Online::normalizeMode(Q::ifset($options, 'mode', null));
		if ($mode) {
			if ($mode === Calendars_Online::ONLINE) {
				$data['location'] = null;
			} elseif (empty($data['location'])) {
				throw new Q_Exception_RequiredField(array('field' => 'location'));
			}
			if ($mode === Calendars_Online::IN_PERSON) {
				$data['teleconference'] = false;
				$data['teleconferenceUrl'] = null;
			} else {
				$data['teleconference'] = true;
			}
		}

		if (empty($data['template'])) {
			throw new Q_Exception_RequiredField(array('field' => 'Service template'));
		}

		if (empty($data['location']) && empty($data['teleconference'])) {
			throw new Q_Exception_RequiredField(array('field' => 'location'));
		}

		if (empty($data['timeSlots'])) {
			throw new Q_Exception_RequiredField(array('field' => 'Time slots'));
		}

		$availabilityPublisherId = Q::ifset($data, 'availability', "publisherId", null);
		$availabilityStreamName = Q::ifset($data, 'availability', "streamName", null);
		$availabilityStream = null;
		if ($availabilityPublisherId && $availabilityStreamName) {
			$availabilityStream = Streams_Stream::fetch(null, $availabilityPublisherId, $availabilityStreamName);
		}

		$currentCommunity = Users::currentCommunityId(true);
		$publisherId = $currentCommunity;

		$templatePublisherId = Q::ifset($data, 'template', 'publisherId', null);
		$templateStreamName = Q::ifset($data, 'template', 'streamName', null);
		if (!$templatePublisherId || !$templateStreamName) {
			throw new Q_Exception("Assets/service template missing");
		}
		$assetsService = Streams_Stream::fetch($user->id, $templatePublisherId, $templateStreamName, true);

		$defaults = Q_Config::expect('Calendars', 'events', 'defaults');
		$peopleMin = $data['peopleMin'] ?: $defaults['peopleMin'];
		$peopleMax = $data['peopleMax'] ?: $defaults['peopleMax'];
		if (!is_numeric($peopleMin) or floor($peopleMin) != $peopleMin) {
			throw new Q_Exception("Min availability size must be a number");
		}
		if (!is_numeric($peopleMax) or floor($peopleMax) != $peopleMax) {
			throw new Q_Exception("Max availability size must be a number");
		}
		$peopleMin = (integer)$peopleMin;
		$peopleMax = (integer)$peopleMax;
		if ($peopleMin >= $peopleMax) {
			throw new Q_Exception("Max event size can't be less than $peopleMin");
		}

		// location
		$placeId = Q::ifset($data, 'location', 'placeId', null);
		$area = Q::ifset($data, 'location', 'area', null);

		$attributes = array(
			'timeSlots' => $data['timeSlots'],
			'recurringStartDate' => $data['recurringStartDate'],
			'recurringEndDate' => $data['recurringEndDate'],
			'teleconference' => $data['teleconference'],
			'teleconferenceUrl' => $data['teleconferenceUrl'],
			'mode' => $mode,
			'timezone' => $data['timezone'],
			'peopleMin' => $peopleMin,
			'peopleMax' => $peopleMax
		);

		if ($labels = $data['labels']) {
			$attributes['labels'] = $labels;
		}

		// the words for related participants, and whether a customer drops them off
		$hasRelatedSettings = array_key_exists('relatedParticipantLabels', $options);
		$relatedSet = $hasRelatedSettings ? Calendars_RelatedParticipants::normalizeLabels($options['relatedParticipantLabels']) : array();
		$dropOff = Q::ifset($options, 'dropOff', null);
		if ($dropOff === '' or $dropOff === 'null') {
			$dropOff = null;
		}

		// run only if enough people book
		$hasDeal = array_key_exists('dealHours', $options);
		$dealSet = $hasDeal ? Calendars_Deal::normalize(array(
			'hours' => $options['dealHours'], 'confirmAt' => Q::ifset($options, 'dealConfirmAt', null)
		)) : null;
		if ($hasDeal and !$dealSet and $options['dealHours'] !== '' and $options['dealHours'] !== null and $options['dealHours'] !== false
		and (string)$options['dealHours'] !== '0') {
			// a number that is no use should not quietly leave the events as they were
			throw new Q_Exception_WrongValue(array(
				'field' => 'dealHours',
				'range' => 'a whole number of hours from 1 to ' . (int)Q_Config::get('Calendars', 'deals', 'hoursMax', 720),
				'value' => is_scalar($options['dealHours']) ? (string)$options['dealHours'] : 'that'
			));
		}
		if ($dealSet and $peopleMin < 2) {
			throw new Q_Exception("A deal needs a minimum of at least 2 people");
		}

		// if availability stream defined - edit mode
		if ($availabilityStream) {
			foreach ($attributes as $name => $attribute) {
				$availabilityStream->setAttribute($name, $attribute);
			}
			if ($hasDeal) {
				Calendars_Deal::applySettings(
					$availabilityStream, $dealSet ? $dealSet['hours'] : null, $dealSet ? $dealSet['confirmAt'] : null
				);
			}
			if ($hasRelatedSettings) {
				Calendars_RelatedParticipants::applySettings($availabilityStream, $relatedSet, $dropOff);
				if ($relatedSet) {
					$availabilityStream->setAttribute('relatedParticipants', true);
				}
			}
			$availabilityStream->changed();

			self::relateToAssetsService($availabilityStream, $assetsService);
			if ($placeId) {
				self::relateToLocation($availabilityStream, $placeId);
				if ($area) {
					self::relateToArea($availabilityStream, $area);
				}
			} elseif ($mode === Calendars_Online::ONLINE) {
				self::clearLocation($availabilityStream);
			}
			self::updateRecurringCategory($availabilityStream);
			self::listForFollowers($availabilityStream, $assetsService);
		} else {
			// create availabilityies main category if not exists
			$categoryStreamName = "Calendars/availabilities/main";
			if (empty(Streams_Stream::fetch($currentCommunity, $currentCommunity, $categoryStreamName))) {
				Streams::create($currentCommunity, $currentCommunity, 'Streams/category', array('name' => $categoryStreamName));
			}

			if ($relatedSet) {
				$attributes[Calendars_RelatedParticipants::LABELS_ATTRIBUTE] = $relatedSet;
				$attributes['relatedParticipants'] = true;
				if ($dropOff !== null) {
					$attributes[Calendars_RelatedParticipants::DROP_OFF_ATTRIBUTE] = filter_var($dropOff, FILTER_VALIDATE_BOOLEAN);
				}
			}
			if ($dealSet) {
				$attributes[Calendars_Deal::ATTRIBUTE] = $dealSet;
			}
			$availabilityStream = Streams::create(null, $publisherId, 'Calendars/availability', array(
				'title' => $assetsService->title,
				'content' => $assetsService->content,
				'attributes' => $attributes
			), array(
				'skipAccess' => $skipAccess
			));

			self::relateToAssetsService($availabilityStream, $assetsService);
			if ($placeId) {
				self::relateToLocation($availabilityStream, $placeId);
				if ($area) {
					self::relateToArea($availabilityStream, $area);
				}
			}
			self::getRecurringCategory($availabilityStream); // create recurring stream for availability

			$availabilityStream->relateTo(
				(object)array('publisherId' => $currentCommunity, 'name' => $categoryStreamName),
				'Calendars/availability',
				null,
				array(
					'skipAccess' => $skipAccess,
					'inheritAccess' => true,
					'weight' => time()
			));
			self::listForFollowers($availabilityStream, $assetsService);
		}

		return $availabilityStream;
	}

	/**
	 * Put the availability where followers of its provider and people watching its area will hear of it.
	 * A failure here is logged, and does not stop the availability from being saved.
	 * @method listForFollowers
	 * @static
	 * @private
	 * @param {Streams_Stream} $availability
	 * @param {Streams_Stream} $assetsService
	 */
	private static function listForFollowers($availability, $assetsService)
	{
		try {
			Calendars_Alerts::relateAvailability($availability, $assetsService);
		} catch (Exception $e) {
			Q::log("Calendars_Availability::listForFollowers failed: " . $e->getMessage(), 'Calendars');
		}
	}
	/**
	 * Relate availability to Assets service stream (template)
	 * @method relateToAssetsService
	 * @static
	 * @param {Streams_Stream} $availability
	 * @param {Streams_Stream} $assetsService
	 */
	private static function relateToAssetsService($availability, $assetsService) {
		// if availability stream doesn't changed - nothing to do
		if (Q::ifset($availability->getAttribute('serviceTemplate'), 'streamName', null) == $assetsService->name) {
			return;
		}

		// unrelate from old location
		$related = Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $availability->publisherId,
			'fromStreamName' => $availability->name,
			'type' => 'Calendars/availability'
		))->fetchDbRows();
		foreach ($related as $item) {
			if (!Q::startsWith($item->toStreamName, 'Assets/service')) {
				continue;
			}

			$availability->unrelateTo((object)array(
				'publisherId' => $item->toPublisherId,
				'name' => $item->toStreamName
			), 'Calendars/availability');
		}

		$availability->relateTo($assetsService, 'Calendars/availability', null, array(
			'skipAccess' => true,
			'weight' => time()
		));

		$availability->title = $assetsService->title;
		$availability->content = $assetsService->content;
		$availability->setAttribute('serviceTemplate', array(
			"publisherId" => $assetsService->publisherId,
			"streamName" => $assetsService->name,
			"price" => $assetsService->getAttribute('price'),
			"currency" => $assetsService->getAttribute('currency'),
			"requiredParticipants" => $assetsService->getAttribute('requiredParticipants'),
			"payment" => $assetsService->getAttribute('payment'),
			"link" => $assetsService->getAttribute('link')
		));
		// the availability starts with the service's labels for related participants and can change them on its own
		Calendars_RelatedParticipants::copyDown($assetsService, $availability);
		$availability->changed();
	}
	/**
	 * Relate availability to location stream
	 * @method relateToLocation
	 * @static
	 * @param {Streams_Stream} $availability
	 * @param {Streams_Stream} $placeId
	 */
	/**
	 * Take the place away from an availability that is now held online only
	 * @method clearLocation
	 * @static
	 * @private
	 * @param {Streams_Stream} $availability
	 */
	private static function clearLocation($availability) {
		foreach (Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $availability->publisherId,
			'fromStreamName' => $availability->name,
			'type' => 'Calendars/availability'
		))->fetchDbRows() as $item) {
			if (Q::startsWith($item->toStreamName, 'Places/location') or Q::startsWith($item->toStreamName, 'Places/area')) {
				$availability->unrelateTo((object)array(
					'publisherId' => $item->toPublisherId,
					'name' => $item->toStreamName
				), 'Calendars/availability', null, array('skipAccess' => true));
			}
		}
		if ($availability->getAttribute('location')) {
			$availability->clearAttribute('location');
			$availability->changed();
		}
	}

	private static function relateToLocation($availability, $placeId) {
		$location = $availability->getAttribute('location') ?: array();

		if (Q::ifset($location, 'placeId', null) == $placeId) {
			return;
		}

		// unrelate from old location
		$related = Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $availability->publisherId,
			'fromStreamName' => $availability->name,
			'type' => 'Calendars/availability'
		))->fetchDbRows();
		foreach ($related as $item) {
			if (!Q::startsWith($item->toStreamName, 'Places/location')) {
				continue;
			}

			$availability->unrelateTo((object)array(
				'publisherId' => $item->toPublisherId,
				'name' => $item->toStreamName
			), 'Calendars/availability');
		}

		$locationStream = Places_Location::stream(null, Users::communityId(), $placeId, array(
			'throwIfBadValue' => true,
			'withTimeZone' => true
		));
		$location['placeId'] = $placeId;
		$location['latitude'] = $locationStream->getAttribute('latitude');
		$location['longitude'] = $locationStream->getAttribute('longitude');
		$location['venue'] = $locationStream->title;
		$location['address'] = $locationStream->getAttribute("address");
		$location['timeZone'] = $locationStream->getAttribute('timeZone');

		// relate to new location
		$availability->relateTo($locationStream, 'Calendars/availability', null, array(
			'skipAccess' => true,
			'weight' => time()
		));

		$availability->setAttribute('location', $location);
		$availability->changed();
	}
	/**
	 * Relate availability to area stream
	 * @method relateToArea
	 * @static
	 * @param {Streams_Stream} $availability
	 * @param {array} $area
	 */
	private static function relateToArea($availability, $area)
	{
		$location = $availability->getAttribute('location') ?: array();
		$areaPublisherId = Q::ifset($area, 'publisherId', null);
		$areaStreamName = Q::ifset($area, 'streamName', null);

		if (Q::ifset($location, 'area', 'publisherId', null) == $areaPublisherId && Q::ifset($location, 'area', 'streamName', null) == $areaStreamName) {
			return;
		}

		// unrelate from old location
		$related = Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $availability->publisherId,
			'fromStreamName' => $availability->name,
			'type' => 'Calendars/availability'
		))->fetchDbRows();
		foreach ($related as $item) {
			if (!Q::startsWith($item->toStreamName, 'Places/area')) {
				continue;
			}

			$availability->unrelateTo((object)array(
				'publisherId' => $item->toPublisherId,
				'name' => $item->toStreamName
			), 'Calendars/availability');
		}

		if ($areaPublisherId && $areaStreamName) {
			$areaStream = Streams_Stream::fetch(null, $areaPublisherId, $areaStreamName, true);
			$location['area'] = array(
				'publisherId' => $areaStream->publisherId,
				'streamName' => $areaStream->name,
				'text' => $areaStream->title
			);

			// relate to new area
			$availability->relateTo($areaStream, 'Calendars/availability', null, array(
				'skipAccess' => true,
				'weight' => time()
			));
		} else {
			unset($location['area']);
		}

		$availability->setAttribute('location', $location);
		$availability->changed();
	}

	/**
	 * Get availability and create future events
	 * @method createEvents
	 * @static
	 * @param {Streams_Stream} $availability
	 * @param {array} $params array of params needed to create events
	 * @param {boolean} [$params.paymentCheck=false] If true, check whether user have enough enough credits to pay for participate to events
	 * @param {boolean} [$params.userId] If defined, calculate events related to this user.
	 * @param {boolean} [$params.recurring=false] If true, participate user during event creation.
	 * This flag defined as true if user reserve availability from web and set "recurring/just once" switch selected "recurring".
	 * Otherwise this option false.
	 *
	 * @return {array} events streams created
	 */
	static function createEvents ($availabilityStream, $params = array()) {
		$params['publisherId'] = $availabilityStream->publisherId;
		$params['interestTitle'] = $availabilityStream->title;
		// How it is held is the availability's, whatever the person who books chooses for themselves: the place of
		// an availability that is online only is not used, and the online part of one that is in person only is not
		$mode = Calendars_Online::modeOf($availabilityStream);
		$location = $mode === Calendars_Online::ONLINE ? null : $availabilityStream->getAttribute('location');
		$locationStream = null;
		if (!empty($location['placeId'])) {
			$locationStream = Places_Location::stream(null, Users::communityId(), $location['placeId']);
		}
		$params['placeId'] = Q::ifset($location, 'placeId', null);
		$params['areaSelected'] = Q::ifset($location, 'area', null);
		// An external link is kept as it is; with none, the event is held in a room of this platform
		$params['teleconference'] = $mode !== Calendars_Online::IN_PERSON
			? (Calendars_Online::url($availabilityStream) ?: 'online')
			: null;
		$params['teleconferenceData'] = null;
		// how the person who books will attend: it prices a booking, and is checked here so that a quote refuses too
		$attend = Calendars_Online::chooseAttend($availabilityStream, Q::ifset($params, Calendars_Online::ATTEND, null));
		$paymentCheck = Q::ifset($params, "paymentCheck", false);
		$userId = Q::ifset($params, "userId", null);
		$isPublisher = $userId == $params['publisherId'];

		$assetsService = $availabilityStream->getAttribute('serviceTemplate');
		$assetsService = Streams_Stream::fetch(null, $assetsService['publisherId'], $assetsService['streamName']);
		if ($assetsService->icon != "default") {
			$params['icon'] = $assetsService->icon;
		}
		$params['eventUrl'] = $assetsService->getAttribute('link');
		$assetsServicePayment = array(
			'type' => $assetsService->getAttribute('payment'),
			'amount' => $assetsService->getAttribute('price'),
			'currency' => $assetsService->getAttribute('currency') ?: "USD"
		);
		$params["payment"] = $assetsServicePayment;

		$requiredParticipants = $assetsService->getAttribute('requiredParticipants');
		$params['peopleMin'] = $availabilityStream->getAttribute('peopleMin');
		$params['peopleMax'] = $availabilityStream->getAttribute('peopleMax');
		$params['labels'] = $availabilityStream->getAttribute('labels');
		if (is_array($params['labels'])) {
			$params['labels'] = implode("\t", array_keys($params['labels']));
		}

		// get related recurring category
		$recurringCategory = self::getRecurringCategory($availabilityStream);
		$recurringDays = $recurringCategory->getAttribute("days");

		// default time slots from availability
		if (empty($params['timeSlots'])) {
			$availabilityTimeSlots = $availabilityStream->getAttribute("timeSlots");

			// if recurring days, filter by days
			if (is_array($recurringDays)) {
				foreach ($availabilityTimeSlots as $weekDay => $timeSlots) {
					if (!Q::ifset($recurringDays, $weekDay, null)) {
						unset($availabilityTimeSlots[$weekDay]);
						continue;
					}
					foreach ($timeSlots as $i => $timeSlot) {
						if (!in_array($timeSlot, $recurringDays[$weekDay])) {
							unset($availabilityTimeSlots[$weekDay][$i]);
						}
					}
				}
			}

			$params['timeSlots'] = $availabilityTimeSlots;
		}
		$recurringInfo = array(
			"period" => "weekly",
			"recurringCategory" => $recurringCategory,
			"skipParticipating" => $params['recurring'] !== true, //If true, participate user during event creation
			"days" => $params['timeSlots']
		);

		// With no location stream (teleconference services) slot times are read in the
		// availability's own timezone, else the one the client reported.
		$slotTimezone = $availabilityStream->getAttribute('timezone')
			?: Q::ifset($params, 'timezoneName', null);
		// an event with neither a place nor an online part still needs a zone to be read in
		if (empty($params['timezoneName']) and $slotTimezone) {
			$params['timezoneName'] = $slotTimezone;
		}

		$startDate = null;
		$endDate = null;
		$events = array();
		// A booking buys a seat for the user and one for each related participant (a child, a pet)
		// they register, so the payment check prices that many seats. A kind that costs half a seat counts
		// as half, and a free one as nothing. On a drop-off the customer has no seat of their own.
		$registering = array();
		if ($paymentCheck && $userId) {
			$registering = Calendars_Event::relatedParticipantsOf(
				$userId, null, Q::ifset($params, 'relatedParticipants', null)
			);
		}
		$seatsFor = function ($context) use ($userId, $registering) {
			$own = Calendars_RelatedParticipants::dropOff($context) ? 0 : 1;
			return $own + ($registering ? Calendars_RelatedParticipants::seatFactor($context, $userId, $registering) : 0);
		};
		$needCredits = 0; // will collect credits need to pay to join events
		$listCredits = 0; // the same before any pricing rule, for showing the user what changed
		$pricingNotes = array(); // what the pricing rules did to each event
		$dealNotes = array(); // where the deal of each event stands, for the events that need a minimum of people
		// An event that needs a minimum of people takes no booking after its time to decide, or once it has failed.
		// A quote ($params['quote']) describes that and does not refuse. The provider and administrators book anyway.
		$checkDeal = function ($event, $startTime) use (&$dealNotes, $userId, $isPublisher, $availabilityStream, $params) {
			if (!$userId or $isPublisher or self::isAdmin($userId)) {
				return;
			}
			if ($event) {
				if (!Calendars_Deal::state($event)) {
					return;
				}
				Calendars_Deal::evaluate($event);
				$status = Calendars_Deal::status(Calendars_Deal::fresh($event) ?: $event);
			} else {
				$status = Calendars_Deal::virtualStatus($availabilityStream, $startTime);
				if (!$status) {
					return;
				}
			}
			$dealNotes[] = $status;
			if (!$status['open'] and !Q::ifset($params, 'quote', false)) {
				throw new Calendars_Exception_DealClosed(array('message' => Calendars_Deal::closedMessage($status)));
			}
		};
		$eventsAmount = 0;
		foreach ($params['timeSlots'] as $weekDay => $timeSlots) {
			foreach ($timeSlots as $timeSlot) {
				$timeSlot = array($weekDay => array($timeSlot));
				$nearestDate = Calendars_Event::getNearestDate($timeSlot, $locationStream, $slotTimezone);
				$eventsAmount++;

				// check if event already exists
				$eventExists = Streams_RelatedTo::select()->where(array(
					'toPublisherId' => $availabilityStream->publisherId,
					'toStreamName' => $availabilityStream->name,
					'type' => 'Calendars/event',
					'weight' => $nearestDate[0]
				))->fetchDbRows();
				if (count($eventExists)) {
					$eventExists = reset($eventExists);
					$event = Streams_Stream::fetch($eventExists->fromPublisherId, $eventExists->fromPublisherId, $eventExists->fromStreamName);
					$checkDeal($event, $nearestDate[0]);

					$participated = false;
					if ($userId) {
						$participated = Streams_Participant::select("count(*) as res")->where(array(
							"streamName" => $event->name,
							"userId" => $userId,
							"state" => "participating",
							"extra like " => '%"going":"yes"%'
						))->ignoreCache()->execute()->fetchAll(PDO::FETCH_ASSOC)[0]["res"];

						if ($params['recurring']) {
							// update recurring participant with day
							Calendars_Recurring::setRecurringParticipant($event, array("period" => $recurringInfo["period"], "days" => array($weekDay => $timeSlots)), true);
						}
					}

					$events[] = $event;

					if ($paymentCheck && !$participated && !$isPublisher) {
						$payment = $event->getAttribute("payment");
						if (Q::ifset($payment, "type", null) == "required") {
							$eventCredits = $seatsFor($event) * Assets_Credits::convert($payment["amount"], $payment["currency"], "credits");
							Calendars_Online::request($event, $userId, $attend);
							$pricing = Assets_Credits::pricingAdjustment($event, $userId, $eventCredits);
							$listCredits += $eventCredits;
							$needCredits += max(0, $eventCredits - $pricing['credits']);
							$pricingNotes[] = array('startTime' => $nearestDate[0], 'credits' => $pricing['credits'], 'description' => $pricing['description']);
						}
					}
					continue;
				} elseif ($paymentCheck) {
					$checkDeal(null, $nearestDate[0]);
					if (!$isPublisher && $assetsServicePayment["type"] == "required") {
						$eventCredits = $seatsFor($availabilityStream) * Assets_Credits::convert($assetsServicePayment["amount"], $assetsServicePayment["currency"], "credits");
						// the event doesn't exist yet, so describe it for the pricing rules
						$pricing = Assets_Credits::pricingAdjustment(null, $userId, $eventCredits, array(
							'virtual' => array(
								'service' => $assetsService,
								'availability' => $availabilityStream,
								'startTime' => $nearestDate[0],
								'timezone' => $slotTimezone,
								'seatsTaken' => 0,
								'seatsMax' => Q::ifset($params, 'peopleMax', null),
								'attend' => $attend
							)
						));
						$listCredits += $eventCredits;
						$needCredits += max(0, $eventCredits - $pricing['credits']);
						$pricingNotes[] = array('startTime' => $nearestDate[0], 'credits' => $pricing['credits'], 'description' => $pricing['description']);
					}
					continue;
				}

				$checkDeal(null, $nearestDate[0]);
				$params['startTime'] = $nearestDate[0];
				$params['endTime'] = $nearestDate[1];

				// make event recurring anyway, because all availability events are recurring
				$params['recurring'] = $recurringInfo;

				// if non logged user, login as availability publisher
				if (!Users::loggedInUser()) {
					Users::setLoggedInUser($params['publisherId']);
				}

				// create event
				$event = Calendars_Event::create($params, true);

				// relate event to availability stream
				$event->relateTo($availabilityStream, 'Calendars/event', null, array(
					'skipAccess' => true,
					'extra' => array(
						$availabilityStream->name => array('timeSlots' => $timeSlot)
					),
					'weight' => $event->getAttribute('startTime')
				));

				// the event starts with its availability's labels for related participants
				$copied = Calendars_RelatedParticipants::copyDown($availabilityStream, $event);
				// and the deal, if it is one: it starts proposed
				$copied = Calendars_Deal::copyDown($availabilityStream, $event) || $copied;
				if ($copied) {
					$event->save();
				}

				// join staff users
				$staffParticipants = Streams_Participant::select()->where(array(
					'publisherId' => $availabilityStream->publisherId,
					'streamName' => $availabilityStream->name,
					'state' => 'participating'
				))->ignoreCache()->fetchDbRows();
				foreach ($staffParticipants as $staffParticipant) {
					if (!$staffParticipant->testRoles('staff')) {
						continue;
					}

					Calendars_Event::going($event, $staffParticipant->userId, 'yes', array(
						'skipPayment' => true,
						'extra' => array('role' => 'staff')
					));
				}

				// set required participants
				if ($requiredParticipants) {
					$event->setAttribute("requiredParticipants", $requiredParticipants)->save();
				}

				$events[] = $event;
			}
		}

		// if paymentCheck==true, return check results
		if ($paymentCheck) {
			return @compact("needCredits", "eventsAmount", "listCredits", "pricingNotes", "dealNotes");
		}

		return $events;
	}

	/**
	 * get recurring category related to availability
	 * @method getRecurringCategory
	 * @static
	 * @param {Streams_Stream|array|object} $availabilityStream Stream or array("publisherId" => ..., "streamName" => ...)
	 * @return Streams_Stream|null
	 */
	static function getRecurringCategory ($availabilityStream) {
		// $availabilityStream can be array or object with publisherId and streamName
		$availabilityStream = Calendars_Recurring::toStream($availabilityStream);
		$recurringCategory = $availabilityStream->related($availabilityStream->publisherId, true, array(
			'type' => self::recurringRelationType,
			'streamsOnly' => true
		));
		if (is_array($recurringCategory) && sizeof($recurringCategory)) {
			return reset($recurringCategory);
		}

		// each availability must have recurring category
		$recurringCategory = Calendars_Recurring::create($availabilityStream->publisherId, array("days" => $availabilityStream->getAttribute("timeSlots")));
		$recurringCategory->relateTo($availabilityStream, self::recurringRelationType, null, array("skipAccess" => true));

		return $recurringCategory;
	}

	/**
	 * get recurring category related to availability
	 * @method updateRecurringCategory
	 * @static
	 * @param {Streams_Stream|array|object} $availabilityStream Stream or array("publisherId" => ..., "streamName" => ...)
	 */
	static function updateRecurringCategory ($availabilityStream) {
		// update recurring category if exists
		$recurringCategory = self::getRecurringCategory($availabilityStream);
		if (empty($recurringCategory)) {
			return;
		}

		// check recurring days
		// recurring category can't include days absent in availability,
		// but can omit days exist in availability, because recurring category created "on demand" when event reserved
		$recurringCategory->setAttribute("days", $availabilityStream->getAttribute("timeSlots"));
		$recurringCategory->setAttribute("startDate", $availabilityStream->getAttribute("recurringStartDate"));
		$recurringCategory->setAttribute("endDate", $availabilityStream->getAttribute("recurringEndDate"));
		$recurringCategory->changed();
	}
}