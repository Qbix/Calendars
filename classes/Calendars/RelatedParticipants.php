<?php

/**
 * The people and animals a customer registers for a booking, who come along or are left there: kids, pets, and so on.
 *
 * A related participant is a stream, not a user. It has the type Calendars/relatedParticipant, the customer
 * publishes it, its title is the name and its "kind" attribute says what it is. Booking
 * relates it to the event with the relation type Calendars/relatedParticipant, which Calendars_Event
 * finds through the Assets/service/relatedParticipants config (see the README). The event charges
 * a related participant like a seat and counts it against its peopleMax.
 *
 * Related participants are off until a site turns them on by adding that config entry, and an availability
 * offers them only when its "relatedParticipants" attribute is true or it has its own labels.
 *
 * What people see is a label, such as Kids or Pets or Pioneers, and the organizer chooses the labels.
 * A set of labels is a map from a kind (the key stored on the related participant) to
 * array('singular', 'plural', 'icon', 'priceFactor', 'max'). The set is kept in the attribute
 * "relatedParticipantLabels" of a service, an availability or an event. labels() finds the one that applies:
 * the event's, then its availability's, then its service's, then the site's default in the config
 * Calendars/relatedParticipants/labels, then the one built in below. A new availability copies its
 * service's set and a new event copies its availability's (copyDown), so each level can change without
 * touching the one above.
 */
class Calendars_RelatedParticipants
{
	const TYPE = 'Calendars/relatedParticipant';
	const LABELS_ATTRIBUTE = 'relatedParticipantLabels';

	/**
	 * The attribute that makes a booking a drop-off: the customer leaves the related participants (kids at a
	 * daycare, a dog at a groomer) and does not take a place themselves. It is set on a service, an
	 * availability or an event, and is found the way the labels are.
	 */
	const DROP_OFF_ATTRIBUTE = 'dropOff';

	/**
	 * The kinds a related participant has when no organizer has set labels, and the words for them.
	 * A site changes them with the config Calendars/relatedParticipants/labels.
	 * @property $defaultLabels
	 * @type array
	 * @static
	 */
	static $defaultLabels = array(
		'child' => array('singular' => 'Kid', 'plural' => 'Kids'),
		'pet' => array('singular' => 'Pet', 'plural' => 'Pets'),
		'other' => array('singular' => 'Guest', 'plural' => 'Guests')
	);

	/**
	 * What a seat costs for a related participant: a full seat, half of one, or nothing.
	 * @property $priceFactors
	 * @type array
	 * @static
	 */
	static $priceFactors = array(1.0, 0.5, 0.0);

	/**
	 * The most labels a set can have, so a form cannot grow a stream's attributes without limit
	 */
	const MAX_KINDS = 8;

	/**
	 * The related participants a user has saved, oldest first.
	 * @method forUser
	 * @static
	 * @param {string} $userId
	 * @return {array} Each has "publisherId", "streamName", "title" and "kind"
	 */
	static function forUser($userId)
	{
		$rows = Streams_Stream::select()->where(array(
			'publisherId' => $userId,
			'type' => self::TYPE,
			'closedTime' => null
		))->orderBy('insertedTime', true)->ignoreCache()->fetchDbRows();
		$result = array();
		foreach ($rows as $row) {
			$result[] = self::export($row);
		}
		return $result;
	}

	/**
	 * Save a new related participant for a user.
	 * @method add
	 * @static
	 * @param {string} $userId
	 * @param {string} $name What to call them, up to 40 characters
	 * @param {string} $kind One of the kinds in $allowedKinds
	 * @param {array} [$allowedKinds] The kinds that may be used. Defaults to those of the default labels.
	 * @return {array} As in forUser
	 */
	static function add($userId, $name, $kind, $allowedKinds = null)
	{
		$name = trim(preg_replace('/\s+/', ' ', strip_tags((string)$name)));
		if ($name === '' or mb_strlen($name) > 40) {
			throw new Q_Exception_WrongValue(array('field' => 'name', 'range' => 'a name of 1 to 40 characters', 'value' => $name));
		}
		if (!is_array($allowedKinds)) {
			$allowedKinds = array_keys(self::defaultLabels());
		}
		if (!is_string($kind) or !in_array($kind, $allowedKinds, true)) {
			throw new Q_Exception_WrongValue(array('field' => 'kind', 'range' => implode(', ', $allowedKinds), 'value' => is_string($kind) ? $kind : ''));
		}
		foreach (self::forUser($userId) as $existing) {
			if (mb_strtolower($existing['title']) === mb_strtolower($name)) {
				return $existing; // the same name again is the same related participant
			}
		}
		$stream = Streams::create($userId, $userId, self::TYPE, array('title' => $name), array('skipAccess' => true));
		$stream->setAttribute('kind', $kind);
		$stream->save();
		return self::export($stream);
	}

	/**
	 * Remove a related participant. One that is booked on an event that has not started is refused,
	 * because the charge for that seat covers it, and taking it out would not return the money.
	 * @method remove
	 * @static
	 * @param {string} $userId
	 * @param {string} $streamName
	 * @throws {Q_Exception_WrongValue}
	 */
	static function remove($userId, $streamName)
	{
		$stream = Streams_Stream::fetch($userId, $userId, $streamName);
		if (!$stream or $stream->type !== self::TYPE or !is_null($stream->closedTime)) {
			throw new Q_Exception_MissingRow(array('table' => 'related participant', 'criteria' => $streamName));
		}
		$relations = Streams_RelatedTo::select()->where(array(
			'fromPublisherId' => $userId,
			'fromStreamName' => $streamName,
			'type' => self::TYPE
		))->fetchDbRows();
		foreach ($relations as $relation) {
			$event = Streams_Stream::fetch(null, $relation->toPublisherId, $relation->toStreamName);
			if ($event and (int)$event->getAttribute('startTime') > time()) {
				throw new Q_Exception_WrongValue(array(
					'field' => 'related participant',
					'range' => 'one that is not booked on an upcoming event. Cancel that booking first',
					'value' => $stream->title
				));
			}
		}
		$stream->close($userId);
	}

	/**
	 * @method export
	 * @static
	 * @param {Streams_Stream} $stream
	 * @return {array}
	 */
	static function export($stream)
	{
		return array(
			'publisherId' => $stream->publisherId,
			'streamName' => $stream->name,
			'title' => $stream->title,
			'kind' => $stream->getAttribute('kind', 'other')
		);
	}

	/**
	 * The labels that apply to a stream: the first set found on it, on the availability it belongs to,
	 * or on that availability's service, and otherwise the site's default.
	 * @method labels
	 * @static
	 * @param {Streams_Stream} [$context] An event, an availability or a service. Without one, the default.
	 * @return {array} A map from kind to array('singular', 'plural', 'icon', 'priceFactor', 'max'). Never empty.
	 */
	static function labels($context = null)
	{
		foreach (self::chain($context) as $stream) {
			$set = self::explicitLabels($stream);
			if ($set) {
				return $set;
			}
		}
		return self::defaultLabels();
	}

	/**
	 * The labels the site uses when nothing more specific is set
	 * @method defaultLabels
	 * @static
	 * @return {array} As in labels
	 */
	static function defaultLabels()
	{
		$set = self::normalizeLabels(Q_Config::get('Calendars', 'relatedParticipants', 'labels', null));
		return $set ? $set : self::normalizeLabels(self::$defaultLabels);
	}

	/**
	 * The labels stored on this stream itself, if any
	 * @method explicitLabels
	 * @static
	 * @param {Streams_Stream} $stream
	 * @return {array} As in labels, or an empty array if the stream has none of its own
	 */
	static function explicitLabels($stream)
	{
		return self::normalizeLabels($stream->getAttribute(self::LABELS_ATTRIBUTE));
	}

	/**
	 * Clean up a set of labels that came from a form or an attribute: keys are lower case words, names have
	 * no markup and at most 30 characters, and anything that is not a valid row is dropped.
	 * @method normalizeLabels
	 * @static
	 * @param {mixed} $set
	 * @return {array} A map from kind to array('singular', 'plural', 'icon', 'priceFactor', 'max'), possibly empty
	 */
	static function normalizeLabels($set)
	{
		if (is_string($set)) {
			$set = json_decode($set, true);
		}
		if (!is_array($set)) {
			return array();
		}
		$result = array();
		foreach ($set as $kind => $row) {
			if (count($result) >= self::MAX_KINDS) {
				break;
			}
			$kind = is_string($kind) ? $kind : '';
			if (!preg_match('/^[a-z][a-z0-9_]{0,23}$/', $kind) or !is_array($row)) {
				continue;
			}
			$singular = self::cleanName(Q::ifset($row, 'singular', ''));
			if ($singular === '') {
				continue;
			}
			$plural = self::cleanName(Q::ifset($row, 'plural', ''));
			$icon = trim(strip_tags((string)Q::ifset($row, 'icon', '')));
			$factor = Q::ifset($row, 'priceFactor', 1);
			$factor = is_numeric($factor) ? (float)$factor : 1.0;
			$max = Q::ifset($row, 'max', null);
			$result[$kind] = array(
				'singular' => $singular,
				'plural' => $plural !== '' ? $plural : $singular . 's',
				'icon' => mb_substr($icon, 0, 8),
				'priceFactor' => in_array($factor, self::$priceFactors, true) ? $factor : 1.0,
				'max' => (is_numeric($max) and $max >= 1 and $max <= 20) ? (int)$max : null
			);
		}
		return $result;
	}

	/**
	 * Give a stream the labels, and the drop-off setting, of the stream it comes from, unless it has its own.
	 * Only what an organizer set is copied, so a stream that has nothing keeps following the site's default.
	 * The caller saves $to.
	 * @method copyDown
	 * @static
	 * @param {Streams_Stream} $from An availability or service, or a stream whose chain has labels
	 * @param {Streams_Stream} $to The stream that is getting its own copy
	 * @return {boolean} Whether $to changed
	 */
	static function copyDown($from, $to)
	{
		$changed = false;
		if (!self::explicitLabels($to)) {
			foreach (self::chain($from) as $stream) {
				$set = self::explicitLabels($stream);
				if ($set) {
					$to->setAttribute(self::LABELS_ATTRIBUTE, $set);
					$changed = true;
					break;
				}
			}
		}
		if ($to->getAttribute(self::DROP_OFF_ATTRIBUTE, null) === null) {
			foreach (self::chain($from) as $stream) {
				$value = $stream->getAttribute(self::DROP_OFF_ATTRIBUTE, null);
				if ($value !== null) {
					$to->setAttribute(self::DROP_OFF_ATTRIBUTE, (bool)$value);
					$changed = true;
					break;
				}
			}
		}
		return $changed;
	}

	/**
	 * Whether the customer leaves the related participants and takes no place of their own. The first stream in
	 * the chain that says so, either way, decides, and otherwise the site's config
	 * Calendars/relatedParticipants/dropOff does. It is off by default.
	 * @method dropOff
	 * @static
	 * @param {Streams_Stream} [$context] An event, an availability or a service
	 * @return {boolean}
	 */
	static function dropOff($context = null)
	{
		foreach (self::chain($context) as $stream) {
			$value = $stream->getAttribute(self::DROP_OFF_ATTRIBUTE, null);
			if ($value !== null) {
				return (bool)$value;
			}
		}
		return (bool)Q_Config::get('Calendars', 'relatedParticipants', 'dropOff', false);
	}

	/**
	 * Put what an organizer chose in a form onto a service, an availability or an event. The caller saves it.
	 * @method applySettings
	 * @static
	 * @param {Streams_Stream} $stream
	 * @param {mixed} $labels A set of labels, as an array or as JSON. Null, an empty array or an empty string
	 *  removes the stream's own set, so it follows the one above it again.
	 * @param {mixed} [$dropOff] true or false to set it, and null to leave it out. Removed along with the labels.
	 * @return {array} The set that was stored, possibly empty
	 */
	static function applySettings($stream, $labels, $dropOff = null)
	{
		$set = self::normalizeLabels($labels);
		if ($set) {
			$stream->setAttribute(self::LABELS_ATTRIBUTE, $set);
			if ($dropOff === null) {
				$stream->clearAttribute(self::DROP_OFF_ATTRIBUTE);
			} else {
				$stream->setAttribute(self::DROP_OFF_ATTRIBUTE, filter_var($dropOff, FILTER_VALIDATE_BOOLEAN));
			}
		} else {
			$stream->clearAttribute(self::LABELS_ATTRIBUTE);
			$stream->clearAttribute(self::DROP_OFF_ATTRIBUTE);
		}
		return $set;
	}

	/**
	 * The kinds of some related participants a customer has saved.
	 * @method kindsOf
	 * @static
	 * @param {string} $userId The customer, who publishes them
	 * @param {array} $names Stream names
	 * @return {array} Map from stream name to kind
	 */
	static function kindsOf($userId, $names)
	{
		$kinds = array();
		foreach ($names as $name) {
			$stream = Streams_Stream::fetch($userId, $userId, $name);
			$kinds[$name] = $stream ? $stream->getAttribute('kind', 'other') : 'other';
		}
		return $kinds;
	}

	/**
	 * Related participants of a customer, grouped by kind, as a host reads them. The groups follow the order of
	 * the label set, with a kind the set no longer has after it, and the names within a group are in
	 * alphabetical order. A related participant whose stream is closed or missing is left out.
	 * @method grouped
	 * @static
	 * @param {string} $userId The customer, who publishes them
	 * @param {array} $names Stream names
	 * @param {array} $labels The set that applies, as labels() returns it
	 * @return {array} A list of array('kind', 'singular', 'plural', 'icon', 'people' => array(array('name', 'streamName'), ...))
	 */
	static function grouped($userId, $names, $labels)
	{
		$byKind = array();
		foreach ($names as $streamName) {
			$stream = Streams_Stream::fetch($userId, $userId, $streamName);
			if (!$stream) {
				continue;
			}
			$kind = $stream->getAttribute('kind', 'other');
			$byKind[$kind][] = array('name' => (string)$stream->title, 'streamName' => $streamName);
		}
		$groups = array();
		$order = array_merge(array_keys($labels), array_diff(array_keys($byKind), array_keys($labels)));
		foreach ($order as $kind) {
			if (empty($byKind[$kind])) {
				continue;
			}
			$people = $byKind[$kind];
			usort($people, function ($a, $b) {
				return strcasecmp($a['name'], $b['name']) ?: strcmp($a['streamName'], $b['streamName']);
			});
			$label = Q::ifset($labels, $kind, null);
			$groups[] = array(
				'kind' => $kind,
				'singular' => $label ? $label['singular'] : ucfirst($kind),
				'plural' => $label ? $label['plural'] : ucfirst($kind),
				'icon' => $label ? (string)$label['icon'] : '',
				'people' => $people
			);
		}
		return $groups;
	}

	/**
	 * How many full seats these related participants add up to: each counts for the price factor
	 * of its kind in the labels that apply to the event. A kind that is not in the set counts as a full seat.
	 * @method seatFactor
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId The customer
	 * @param {array} $names Stream names of the related participants
	 * @return {float}
	 */
	static function seatFactor($event, $userId, $names)
	{
		if (!$names) {
			return 0.0;
		}
		$labels = self::labels($event);
		$sum = 0.0;
		foreach (self::kindsOf($userId, $names) as $kind) {
			$sum += isset($labels[$kind]) ? $labels[$kind]['priceFactor'] : 1.0;
		}
		return $sum;
	}

	/**
	 * Refuse related participants that the event's labels do not allow: a kind it does not offer, or more of
	 * a kind than its maximum for one booking.
	 * @method checkLimits
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId The customer
	 * @param {array} $names Stream names the customer will have on the event after this
	 * @param {array} [$new] Stream names being added now. Only these are checked for being allowed, so a kind the
	 *  organizer took away later does not block a customer from adding someone else.
	 * @throws {Q_Exception_WrongValue}
	 */
	static function checkLimits($event, $userId, $names, $new = null)
	{
		$labels = self::labels($event);
		$kinds = self::kindsOf($userId, $names);
		$new = is_array($new) ? $new : $names;
		$counts = array();
		foreach ($kinds as $name => $kind) {
			if (in_array($name, $new, true) and !isset($labels[$kind])) {
				throw new Q_Exception_WrongValue(array(
					'field' => 'related participants',
					'range' => implode(', ', array_map(function ($row) { return $row['plural']; }, $labels)),
					'value' => $kind
				));
			}
			$counts[$kind] = Q::ifset($counts, $kind, 0) + 1;
		}
		foreach ($counts as $kind => $count) {
			$max = Q::ifset($labels, $kind, 'max', null);
			if ($max and $count > $max) {
				throw new Q_Exception_WrongValue(array(
					'field' => $labels[$kind]['plural'],
					'range' => 'at most ' . $max . ' for one booking',
					'value' => $count
				));
			}
		}
	}

	/**
	 * The stream and then the streams it takes its labels from: an event, then its availability, then
	 * the service of that availability.
	 * @method chain
	 * @static
	 * @param {Streams_Stream} [$stream]
	 * @return {array} Streams, most specific first
	 */
	static function chain($stream)
	{
		$chain = array();
		while ($stream and count($chain) < 3) {
			$chain[] = $stream;
			$stream = self::parentOf($stream);
		}
		return $chain;
	}

	/**
	 * The availability an event was made from, or the service an availability sells
	 * @method parentOf
	 * @static
	 * @param {Streams_Stream} $stream
	 * @return {Streams_Stream|null}
	 */
	static function parentOf($stream)
	{
		if ($stream->type === 'Calendars/event') {
			$row = Streams_RelatedFrom::select()->where(array(
				'fromPublisherId' => $stream->publisherId,
				'fromStreamName' => $stream->name,
				'type' => 'Calendars/event'
			))->limit(1)->fetchDbRow();
			return $row ? Streams_Stream::fetch(null, $row->toPublisherId, $row->toStreamName) : null;
		}
		if ($stream->type === 'Calendars/availability') {
			$template = $stream->getAttribute('serviceTemplate');
			$publisherId = Q::ifset($template, 'publisherId', null);
			$streamName = Q::ifset($template, 'streamName', null);
			return ($publisherId and $streamName) ? Streams_Stream::fetch(null, $publisherId, $streamName) : null;
		}
		return null;
	}

	/**
	 * @method cleanName
	 * @static
	 * @private
	 * @param {mixed} $name
	 * @return {string}
	 */
	private static function cleanName($name)
	{
		$name = trim(preg_replace('/\s+/', ' ', strip_tags((string)$name)));
		return mb_substr($name, 0, 30);
	}
}
