<?php

/**
 * Finding services and providers, with the filtering done on the server so that it works when there are more
 * services than a page loads.
 *
 * The candidates are the availabilities related to the community's category `Calendars/availabilities/main`
 * (or to a provider's own category, when one provider is asked for), at most Calendars/directory/candidatesMax of
 * them, newest first. Filters and sorting run on that set in PHP, after batch queries for what they need: one for the
 * streams, one for each kind of rating, one for the providers' pages.
 *
 * Distance is exact: the great-circle distance from a point to the availability's `location` attribute. It does not
 * use the Places grid, whose block only approximates the circle near its edge. An availability without a
 * location is online only, and is kept in a search by distance unless the option inPersonOnly is set.
 *
 * "In demand" counts the places booked in the last Calendars/directory/demandDays days, which the booking hook
 * (Calendars/after/Calendars_event_going) keeps in the `demand` attribute of the availability and of the provider's
 * page. A service or provider is in demand with at least Calendars/directory/inDemandMin of them.
 * @class Calendars_Directory
 */
class Calendars_Directory
{
	/**
	 * A setting under Calendars/directory in the config
	 * @method setting
	 * @static
	 * @param {string} $name
	 * @param {mixed} [$default=null]
	 * @return {mixed}
	 */
	static function setting($name, $default = null)
	{
		return Q_Config::get('Calendars', 'directory', $name, $default);
	}

	/**
	 * The distance in meters between two points on the earth
	 * @method distance
	 * @static
	 * @param {double} $lat1
	 * @param {double} $lng1
	 * @param {double} $lat2
	 * @param {double} $lng2
	 * @return {double}
	 */
	static function distance($lat1, $lng1, $lat2, $lng2)
	{
		$p1 = deg2rad($lat1);
		$p2 = deg2rad($lat2);
		$dp = $p2 - $p1;
		$dl = deg2rad($lng2 - $lng1);
		$a = sin($dp / 2) * sin($dp / 2) + cos($p1) * cos($p2) * sin($dl / 2) * sin($dl / 2);
		return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
	}

	/**
	 * Where a customer books an availability: the services page of the Communities plugin, which opens the
	 * reservation for the one named in the address.
	 * @method bookUrl
	 * @static
	 * @param {Streams_Stream} $availability
	 * @return {string|null} Null when there is no such page
	 */
	static function bookUrl($availability)
	{
		if (!class_exists('Communities')) {
			return null;
		}
		return Q_Uri::url('Communities/services') . '?availability='
			. rawurlencode($availability->publisherId . '/' . $availability->name);
	}

	/**
	 * The search options that a request carries. Values are read as text, so booleans are parsed.
	 * @method optionsFromRequest
	 * @static
	 * @param {array} $r Usually $_REQUEST
	 * @return {array} For search()
	 */
	static function optionsFromRequest($r)
	{
		$options = array();
		foreach (array('q', 'interest', 'category', 'sort', 'view', 'providerId', 'experienceId') as $name) {
			if (isset($r[$name]) and is_string($r[$name]) and $r[$name] !== '') {
				$options[$name] = $r[$name];
			}
		}
		foreach (array('minRating', 'minPrice', 'maxPrice', 'meters', 'offset', 'limit') as $name) {
			if (isset($r[$name]) and $r[$name] !== '') {
				if (!is_numeric($r[$name])) {
					throw new Q_Exception_WrongValue(array('field' => $name, 'range' => 'a number'));
				}
				$options[$name] = $r[$name] + 0;
			}
		}
		foreach (array('inPersonOnly', 'free', 'inDemand', 'facets') as $name) {
			if (isset($r[$name])) {
				$options[$name] = filter_var($r[$name], FILTER_VALIDATE_BOOLEAN);
			}
		}
		if (isset($r['latitude']) and $r['latitude'] !== '' and isset($r['longitude']) and $r['longitude'] !== '') {
			$options['near'] = array($r['latitude'], $r['longitude']);
		}
		return $options;
	}

	/**
	 * Search the services, or the providers that offer them
	 * @method search
	 * @static
	 * @param {array} [$options]
	 * @param {string} [$options.communityId] Whose directory. Defaults to the current community
	 * @param {string} [$options.experienceId="main"] The list of availabilities to search
	 * @param {string} [$options.view="services"] "services", or "providers" to get one entry for each provider
	 * @param {string} [$options.providerId] Only this provider's services
	 * @param {string} [$options.q] Words that all have to be in the title, the description or the provider's name or tagline
	 * @param {string} [$options.interest] Services whose title, or an interest they are related to, has this in its title
	 * @param {string} [$options.category] The part of an interest's title before a colon
	 * @param {array} [$options.near] array(latitude, longitude) to search around
	 * @param {integer} [$options.meters=10000] The radius when near is set
	 * @param {boolean} [$options.inPersonOnly] When near is set, leave out the services that have no place
	 * @param {double} [$options.minRating] The lowest average rating, of the service (or the provider, in the providers view)
	 * @param {double} [$options.minPrice]
	 * @param {double} [$options.maxPrice]
	 * @param {boolean} [$options.free] Only the free ones
	 * @param {boolean} [$options.inDemand] Only the ones that have at least Calendars/directory/inDemandMin recent bookings
	 * @param {string} [$options.sort] "demand", "rating", "price", "distance" or "new". Distance if near is set, else demand
	 * @param {integer} [$options.since] A time. Only the availabilities that were listed after it
	 * @param {boolean} [$options.facets] Also return the interests found among the matches
	 * @param {integer} [$options.offset=0]
	 * @param {integer} [$options.limit] Defaults to Calendars/directory/limit
	 * @return {array} view, items, total (before paging), offset, limit, and facets (when asked)
	 */
	static function search($options = array())
	{
		$communityId = Q::ifset($options, 'communityId', Calendars_Alerts::communityId());
		$view = Q::ifset($options, 'view', 'services') === 'providers' ? 'providers' : 'services';
		$providerId = Q::ifset($options, 'providerId', null);
		$limitMax = (int)self::setting('limitMax', 50);
		$limit = max(1, min($limitMax, (int)Q::ifset($options, 'limit', self::setting('limit', 12))));
		$offset = max(0, (int)Q::ifset($options, 'offset', 0));
		$near = self::point(Q::ifset($options, 'near', null));
		$meters = max(1, (float)Q::ifset($options, 'meters', 10000));
		$inPersonOnly = !empty($options['inPersonOnly']);
		$inDemandMin = max(1, (int)self::setting('inDemandMin', 3));
		$words = self::words(Q::ifset($options, 'q', ''));
		$interest = mb_strtolower(trim((string)Q::ifset($options, 'interest', '')));
		$category = mb_strtolower(trim((string)Q::ifset($options, 'category', '')));
		$sort = Q::ifset($options, 'sort', $near ? 'distance' : 'demand');
		if (!in_array($sort, array('demand', 'rating', 'price', 'distance', 'new'), true)) {
			throw new Q_Exception_WrongValue(array('field' => 'sort', 'range' => 'demand, rating, price, distance or new'));
		}

		// 1. the candidates, newest first
		$categoryName = 'Calendars/availabilities/' . ($providerId ? Calendars_Provider::checkId($providerId) : Q::ifset($options, 'experienceId', 'main'));
		$where = array(
			'toPublisherId' => $communityId,
			'toStreamName' => $categoryName,
			'type' => Calendars_Alerts::$relationType
		);
		if (!empty($options['since'])) {
			// the weight of a relation is the time it was made, so this is what appeared after a time
			$where['weight'] = new Db_Range((int)$options['since'], false, false, null);
		}
		$relations = Streams_RelatedTo::select()->where($where)->orderBy('weight', false)->limit((int)self::setting('candidatesMax', 2000))->ignoreCache()->fetchDbRows();
		$names = array();
		foreach ($relations as $relation) {
			$names[$relation->fromPublisherId][] = $relation->fromStreamName;
		}
		$streams = self::publicStreams($names);

		// 2. what each candidate is
		$items = array();
		$order = 0;
		foreach ($relations as $relation) {
			$stream = Q::ifset($streams, $relation->fromPublisherId, $relation->fromStreamName, null);
			if (!$stream or $stream->type !== 'Calendars/availability') {
				continue;
			}
			$template = $stream->getAttribute('serviceTemplate', array());
			$ownerId = Q::ifset($template, 'publisherId', null);
			if (!$ownerId or ($providerId and $ownerId !== $providerId)) {
				continue;
			}
			$price = (float)Q::ifset($template, 'price', 0);
			$payment = Q::ifset($template, 'payment', 'required');
			$location = Calendars_Alerts::locationOf($stream);
			$serviceName = (string)Q::ifset($template, 'streamName', '');
			$items[] = array(
				'publisherId' => $stream->publisherId,
				'streamName' => $stream->name,
				'title' => (string)$stream->title,
				'content' => (string)$stream->content,
				'icon' => self::iconOf($stream),
				'providerId' => $ownerId,
				'serviceName' => $serviceName,
				'price' => $payment === 'free' ? 0.0 : $price,
				'currency' => (string)Q::ifset($template, 'currency', ''),
				'free' => $payment === 'free' or $price <= 0,
				'online' => Calendars_Online::modeOf($stream) !== Calendars_Online::IN_PERSON,
				'mode' => Calendars_Online::modeOf($stream),
				'latitude' => $location ? $location[0] : null,
				'longitude' => $location ? $location[1] : null,
				'demand' => Calendars_Provider::demand($stream),
				'inDemand' => Calendars_Provider::demand($stream) >= max(1, (int)self::setting('inDemandMin', 3)),
				'bookUrl' => self::bookUrl($stream),
				'order' => $order++
			);
		}

		// 3. filters that need nothing else
		$kept = array();
		foreach ($items as $item) {
			if (self::maxPriceExcludes($options, $item['price']) or self::minPriceExcludes($options, $item['price'])) {
				continue;
			}
			if (!empty($options['free']) and !$item['free']) {
				continue;
			}
			if ($near) {
				if ($item['latitude'] !== null) {
					$item['distance'] = self::distance($near[0], $near[1], $item['latitude'], $item['longitude']);
					if ($item['distance'] > $meters) {
						continue;
					}
				} elseif ($inPersonOnly or !$item['online']) {
					continue;
				} else {
					$item['distance'] = null;
				}
			} else {
				$item['distance'] = null;
			}
			if ($view === 'services' and !empty($options['inDemand']) and $item['demand'] < $inDemandMin) {
				continue;
			}
			$kept[] = $item;
		}
		$items = $kept;

		// 4. the providers, their pages, and the ratings: each in one query
		$providers = array();
		foreach ($items as $item) {
			$providers[$item['providerId']] = true;
		}
		$providerIds = array_keys($providers);
		$pages = self::publicStreams(array_fill_keys($providerIds, array(Calendars_Provider::NAME)));
		$people = array();
		if ($providerIds) {
			foreach (Users_User::select()->where(array('id' => $providerIds))->fetchDbRows() as $user) {
				$people[$user->id] = $user;
			}
		}
		$serviceNames = array();
		foreach ($items as $item) {
			if ($item['icon'] === null and $item['serviceName'] !== '') {
				$serviceNames[$item['providerId']][] = $item['serviceName'];
			}
		}
		$services = $serviceNames ? self::publicStreams($serviceNames) : array();
		$serviceRatings = self::ratings('service', array_map(function ($item) {
			return Calendars_Provider::serviceId($item['serviceName']);
		}, $items));
		$providerRatings = self::ratings('provider', $providerIds);

		foreach ($items as &$item) {
			$page = Q::ifset($pages, $item['providerId'], Calendars_Provider::NAME, null);
			$user = Q::ifset($people, $item['providerId'], null);
			if ($item['icon'] === null) {
				// an availability has the picture of its type until somebody gives it one. Its service has the real one
				$service = Q::ifset($services, $item['providerId'], $item['serviceName'], null);
				$item['icon'] = $service ? self::iconOf($service) : null;
			}
			$item['providerName'] = $user ? $user->displayName() : $item['providerId'];
			$item['tagline'] = $page ? (string)$page->getAttribute('tagline', '') : '';
			$id = $item['serviceName'] === '' ? null : Calendars_Provider::serviceId($item['serviceName']);
			$item['rating'] = Q::ifset($serviceRatings, $id, array('average' => null, 'count' => 0));
		}
		unset($item);

		// 5. filters that need them
		$kept = array();
		foreach ($items as $item) {
			if ($view === 'services' and isset($options['minRating']) and $options['minRating'] !== ''
			and (float)Q::ifset($item, 'rating', 'average', 0) < (float)$options['minRating']) {
				continue;
			}
			if ($words) {
				$haystack = mb_strtolower($item['title'] . ' ' . $item['content'] . ' ' . $item['providerName'] . ' ' . $item['tagline']);
				foreach ($words as $word) {
					if (mb_strpos($haystack, $word) === false) {
						continue 2;
					}
				}
			}
			$kept[] = $item;
		}
		$items = $kept;

		// 6. interests, if asked for or filtered on
		$facets = null;
		if ($interest !== '' or $category !== '' or !empty($options['facets'])) {
			$interests = self::interests($items);
			$kept = array();
			$counts = array();
			foreach ($items as $item) {
				$titles = $interests[$item['streamName']];
				$matches = true;
				if ($interest !== '') {
					$matches = false;
					foreach ($titles as $title) {
						if (mb_strpos(mb_strtolower($title), $interest) !== false) {
							$matches = true;
							break;
						}
					}
				}
				if ($matches and $category !== '') {
					$matches = false;
					foreach ($titles as $title) {
						$parts = explode(':', $title, 2);
						if (count($parts) === 2 and mb_strtolower(trim($parts[0])) === $category) {
							$matches = true;
							break;
						}
					}
				}
				if (!$matches) {
					continue;
				}
				$item['interests'] = $titles;
				foreach ($titles as $title) {
					$counts[$title] = (int)Q::ifset($counts, $title, 0) + 1;
				}
				$kept[] = $item;
			}
			$items = $kept;
			if (!empty($options['facets'])) {
				arsort($counts);
				$facets = array('interests' => array());
				foreach (array_slice($counts, 0, 20, true) as $title => $count) {
					$facets['interests'][] = array('title' => (string)$title, 'count' => $count);
				}
			}
		}

		// 7. the providers view: one entry for each
		if ($view === 'providers') {
			$items = self::groupByProvider($items, $pages, $people, $providerRatings, $options, $inDemandMin);
		}

		// 8. sort, page
		usort($items, function ($a, $b) use ($sort) {
			$cmp = 0;
			if ($sort === 'distance') {
				$da = $a['distance'] === null ? INF : $a['distance'];
				$db = $b['distance'] === null ? INF : $b['distance'];
				$cmp = $da <=> $db;
			} elseif ($sort === 'price') {
				$cmp = $a['price'] <=> $b['price'];
			} elseif ($sort === 'rating') {
				$cmp = Q::ifset($b, 'rating', 'average', 0) <=> Q::ifset($a, 'rating', 'average', 0);
				if ($cmp === 0) {
					$cmp = Q::ifset($b, 'rating', 'count', 0) <=> Q::ifset($a, 'rating', 'count', 0);
				}
			} elseif ($sort === 'demand') {
				$cmp = $b['demand'] <=> $a['demand'];
				if ($cmp === 0) {
					$cmp = Q::ifset($b, 'rating', 'average', 0) <=> Q::ifset($a, 'rating', 'average', 0);
				}
			}
			return $cmp !== 0 ? $cmp : $a['order'] <=> $b['order'];
		});
		$total = count($items);
		$items = array_slice($items, $offset, $limit);
		foreach ($items as &$item) {
			unset($item['order']);
			if (isset($item['distance'])) {
				$item['distance'] = (int)round($item['distance']);
			}
		}
		unset($item);

		$result = compact('view', 'items', 'total', 'offset', 'limit');
		if ($facets !== null) {
			$result['facets'] = $facets;
		}
		return $result;
	}

	/**
	 * The address of a stream's own picture, or null when it has none or only the one that stands for its type
	 * @method iconOf
	 * @static
	 * @protected
	 * @param {Streams_Stream} $stream
	 * @return {string|null}
	 */
	protected static function iconOf($stream)
	{
		$icon = (string)$stream->icon;
		if ($icon === '' or strpos($icon, '/img/icons/') !== false) {
			return null;
		}
		return Q_Uri::interpolateUrl($stream->iconUrl(400));
	}

	/**
	 * The streams that anybody can read, as Streams::fetchPublicStreams() gives them, but straight from the database:
	 * a directory that shows a booking count a minute old is better than one that shows a cached one.
	 * @method publicStreams
	 * @static
	 * @private
	 * @param {array} $names publisherId => array of stream names
	 * @return {array} publisherId => name => stream
	 */
	protected static function publicStreams($names)
	{
		$pairs = array();
		foreach ($names as $publisherId => $list) {
			foreach ($list as $name) {
				$pairs[] = array($publisherId, $name);
			}
		}
		$streams = array();
		if (!$pairs) {
			return $streams;
		}
		$rows = Streams_Stream::select('*')->where(array('publisherId,name' => $pairs))->ignoreCache()->fetchDbRows();
		foreach ($rows as $row) {
			if ($row->readLevel >= Streams::$READ_LEVEL['content']) {
				$streams[$row->publisherId][$row->name] = $row;
			}
		}
		return $streams;
	}

	/**
	 * One entry for each provider that has a matching service
	 * @method groupByProvider
	 * @static
	 * @private
	 */
	protected static function groupByProvider($items, $pages, $people, $providerRatings, $options, $inDemandMin)
	{
		$groups = array();
		foreach ($items as $item) {
			$id = $item['providerId'];
			if (!isset($groups[$id])) {
				$page = Q::ifset($pages, $id, Calendars_Provider::NAME, null);
				$brand = Calendars_Provider::brandOf($page);
				$groups[$id] = array(
					'providerId' => $id,
					'name' => $item['providerName'],
					'tagline' => $item['tagline'],
					'logo' => isset($brand['logo']) ? Calendars_Provider::imageUrl($brand['logo']) : null,
					'accent' => Q::ifset($brand, 'accent', null),
					'services' => 0,
					'titles' => array(),
					'price' => null,
					'distance' => null,
					'demand' => Calendars_Provider::demand($page),
					'inDemand' => Calendars_Provider::demand($page) >= $inDemandMin,
					'rating' => Q::ifset($providerRatings, $id, array('average' => null, 'count' => 0)),
					'order' => $item['order'],
					'url' => Q_Uri::url(array('module' => 'Calendars', 'action' => 'provider', 'providerId' => $id))
				);
			}
			$group = &$groups[$id];
			$group['services']++;
			if (count($group['titles']) < 3) {
				$group['titles'][] = $item['title'];
			}
			$group['price'] = $group['price'] === null ? $item['price'] : min($group['price'], $item['price']);
			if ($item['distance'] !== null) {
				$group['distance'] = $group['distance'] === null ? $item['distance'] : min($group['distance'], $item['distance']);
			}
			$group['order'] = min($group['order'], $item['order']);
			unset($group);
		}
		$result = array();
		foreach ($groups as $group) {
			if (!empty($options['inDemand']) and $group['demand'] < $inDemandMin) {
				continue;
			}
			if (isset($options['minRating']) and $options['minRating'] !== ''
			and (float)$group['rating']['average'] < (float)$options['minRating']) {
				continue;
			}
			$result[] = $group;
		}
		return $result;
	}

	/**
	 * The titles of the interests of each availability: its own title, its service's title, and the titles of the
	 * Streams/interest streams that the availability is related to.
	 * @method interests
	 * @static
	 * @private
	 * @param {array} $items
	 * @return {array} availability stream name => array of titles
	 */
	protected static function interests($items)
	{
		$result = array();
		$byName = array();
		foreach ($items as $item) {
			$result[$item['streamName']] = array($item['title']);
			$byName[$item['publisherId']][] = $item['streamName'];
		}
		foreach ($byName as $publisherId => $streamNames) {
			$relations = Streams_RelatedTo::select()->where(array(
				'fromPublisherId' => $publisherId,
				'fromStreamName' => $streamNames,
				'toStreamName like ' => 'Streams/interest/%'
			))->ignoreCache()->fetchDbRows();
			$interestNames = array();
			foreach ($relations as $relation) {
				$interestNames[$relation->toPublisherId][$relation->toStreamName] = true;
			}
			$titles = array();
			foreach ($interestNames as $interestPublisher => $set) {
				$rows = Streams_Stream::select('publisherId, name, title, type')->where(array(
					'publisherId' => $interestPublisher,
					'name' => array_keys($set)
				))->fetchDbRows();
				foreach ($rows as $row) {
					$titles[$row->publisherId . "\n" . $row->name] = (string)$row->title;
				}
			}
			foreach ($relations as $relation) {
				$title = Q::ifset($titles, $relation->toPublisherId . "\n" . $relation->toStreamName, null);
				if ($title !== null and !in_array($title, $result[$relation->fromStreamName], true)) {
					$result[$relation->fromStreamName][] = $title;
				}
			}
		}
		return $result;
	}

	/**
	 * The average and count of ratings for several ids in one query
	 * @method ratings
	 * @static
	 * @private
	 * @param {string} $of "service" or "provider"
	 * @param {array} $ids
	 * @return {array} id => array(average, count)
	 */
	protected static function ratings($of, $ids)
	{
		$type = Calendars_Provider::ratingType($of);
		$ids = array_values(array_unique(array_filter($ids)));
		if (!$type or !$ids) {
			return array();
		}
		$result = array();
		$rows = Users_Total::select()->where(array('forType' => $type, 'forId' => $ids))->ignoreCache()->fetchDbRows();
		foreach ($rows as $row) {
			if ($row->voteCount) {
				$result[$row->forId] = array('average' => round((float)$row->value, 2), 'count' => (int)$row->voteCount);
			}
		}
		return $result;
	}

	/**
	 * Read a point: array(latitude, longitude), or an array with those keys
	 * @method point
	 * @static
	 * @private
	 * @param {mixed} $value
	 * @return {array|null}
	 */
	protected static function point($value)
	{
		if (!is_array($value)) {
			return null;
		}
		$lat = Q::ifset($value, 'latitude', Q::ifset($value, 0, null));
		$lng = Q::ifset($value, 'longitude', Q::ifset($value, 1, null));
		if (!is_numeric($lat) or !is_numeric($lng) or abs($lat) > 90 or abs($lng) > 180) {
			throw new Q_Exception_WrongValue(array('field' => 'near', 'range' => 'latitude from -90 to 90 and longitude from -180 to 180'));
		}
		return array((double)$lat, (double)$lng);
	}

	/**
	 * Split search text into lowercase words
	 * @method words
	 * @static
	 * @private
	 * @param {string} $text
	 * @return {array}
	 */
	protected static function words($text)
	{
		$text = mb_strtolower(trim((string)$text));
		if ($text === '') {
			return array();
		}
		return array_slice(preg_split('/\s+/u', $text), 0, 8);
	}

	protected static function maxPriceExcludes($options, $price)
	{
		return isset($options['maxPrice']) and $options['maxPrice'] !== '' and $price > (float)$options['maxPrice'];
	}

	protected static function minPriceExcludes($options, $price)
	{
		return isset($options['minPrice']) and $options['minPrice'] !== '' and $price < (float)$options['minPrice'];
	}
}
