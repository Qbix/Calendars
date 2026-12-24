<?php

/**
 * A summary of the new services from the providers a person follows and from the places they watch, sent once a day
 * or once a week in place of a message for each one.
 *
 * A person who chooses a summary gets "digest" as the delivery of the subscriptions that follows and alerts make
 * (the Streams rule "to": "digest"). The app's config lists no destinations for that rule, so Streams keeps the
 * messages in the streams and sends nothing. The summary is made from the relations that the services were listed
 * with, newer than the last summary. It goes to Telegram when the person linked it, and by email when they have a
 * verified address.
 *
 * The choice is kept in a private stream the person publishes, Calendars/digest, with the attributes
 * "frequency" ("off", "daily" or "weekly"), "since" (the time the next summary starts from) and "sentAt".
 *
 * @module Calendars
 * @class Calendars_Digest
 */
class Calendars_Digest
{
	const TYPE = 'Calendars/digest';
	const NAME = 'Calendars/digest';

	/**
	 * The choices, with how many seconds there are between two summaries
	 * @method periods
	 * @static
	 * @return {array}
	 */
	static function periods()
	{
		return array('off' => 0, 'daily' => 86400, 'weekly' => 604800);
	}

	/**
	 * What a person chose
	 * @method get
	 * @static
	 * @param {string} $userId
	 * @return {array} frequency, since and sentAt (integers, or null)
	 */
	static function get($userId)
	{
		$stream = $userId ? Streams_Stream::fetch($userId, $userId, self::NAME) : null;
		return self::state($stream);
	}

	/**
	 * @method state
	 * @static
	 * @protected
	 * @param {Streams_Stream|null} $stream
	 * @return {array}
	 */
	protected static function state($stream)
	{
		$frequency = $stream ? (string)$stream->getAttribute('frequency', 'off') : 'off';
		if (!array_key_exists($frequency, self::periods())) {
			$frequency = 'off';
		}
		$since = $stream ? $stream->getAttribute('since', null) : null;
		$sentAt = $stream ? $stream->getAttribute('sentAt', null) : null;
		return array(
			'frequency' => $frequency,
			'since' => $since === null ? null : (int)$since,
			'sentAt' => $sentAt === null ? null : (int)$sentAt
		);
	}

	/**
	 * Choose how often a person hears of new services. The follows and alerts they have already are changed to match.
	 * @method set
	 * @static
	 * @param {string} $userId
	 * @param {string} $frequency "off", "daily" or "weekly"
	 * @return {array} What get() returns
	 * @throws {Q_Exception_WrongValue}
	 */
	static function set($userId, $frequency)
	{
		if (!array_key_exists($frequency, self::periods())) {
			throw new Q_Exception_WrongValue(array('field' => 'frequency', 'range' => 'off, daily or weekly', 'value' => $frequency));
		}
		$stream = Streams_Stream::fetchOrCreate($userId, $userId, self::NAME, array(
			'type' => self::TYPE,
			'skipAccess' => true,
			'fields' => array('title' => 'Digest')
		));
		$was = self::state($stream);
		$stream->setAttribute('frequency', $frequency);
		if ($frequency !== 'off' and ($was['frequency'] === 'off' or $was['since'] === null)) {
			// a summary tells what is new after the choice, not what was listed before it
			$stream->setAttribute('since', time());
		}
		$stream->save();
		self::applyRules($userId, $frequency);
		return self::state($stream);
	}

	/**
	 * The rule that follows and alerts are made with, so that a new one is delivered as the person chose.
	 * @method ruleFor
	 * @static
	 * @param {string} $userId
	 * @return {array|null} A rule for Streams::subscribe(), or null when each message is wanted as it comes
	 */
	static function ruleFor($userId)
	{
		if (self::get($userId)['frequency'] === 'off') {
			return null;
		}
		return array(
			'deliver' => array('to' => 'digest'),
			'filter' => array('types' => array(), 'labels' => array())
		);
	}

	/**
	 * The streams that a person's follows and alerts subscribe them to
	 * @method subscribed
	 * @static
	 * @param {string} $userId
	 * @return {array} Names of streams, by their publisher
	 */
	static function subscribed($userId)
	{
		$names = array();
		$communityId = Calendars_Alerts::communityId();
		foreach (Calendars_Alerts::followed($userId, $communityId) as $providerId) {
			$names[$communityId][] = Calendars_Alerts::providerCategoryName($providerId);
		}
		foreach (Calendars_Alerts::alerts($userId) as $alert) {
			foreach ($alert['streams'] as $name) {
				$names[$alert['communityId'] ?: $communityId][] = $name;
			}
		}
		return $names;
	}

	/**
	 * Set how the existing follows and alerts of a person are delivered
	 * @method applyRules
	 * @static
	 * @param {string} $userId
	 * @param {string} $frequency
	 * @return {integer} How many subscriptions were changed
	 */
	static function applyRules($userId, $frequency)
	{
		$deliver = Q::json_encode(array('to' => $frequency === 'off' ? 'default' : 'digest'));
		$count = 0;
		foreach (self::subscribed($userId) as $publisherId => $names) {
			$count += Streams_SubscriptionRule::update()->set(array('deliver' => $deliver))->where(array(
				'ofUserId' => $userId,
				'publisherId' => $publisherId,
				'streamName' => array_values(array_unique($names))
			))->execute()->rowCount();
		}
		return $count;
	}

	/**
	 * The services listed after a time, from the providers a person follows and near the places they watch
	 * @method collect
	 * @static
	 * @param {string} $userId
	 * @param {integer} $since
	 * @return {array} Items like the ones of Calendars_Directory::search(), each once, with the ones from providers first
	 */
	static function collect($userId, $since)
	{
		$items = array();
		$seen = array();
		$limit = (int)Q_Config::get('Calendars', 'directory', 'limitMax', 50);
		$add = function ($result) use (&$items, &$seen, $userId) {
			foreach ($result['items'] as $item) {
				$key = $item['publisherId'] . '/' . $item['streamName'];
				if (isset($seen[$key]) or $item['providerId'] === $userId) {
					continue;
				}
				$seen[$key] = true;
				$items[] = $item;
			}
		};
		foreach (Calendars_Alerts::followed($userId) as $providerId) {
			$add(Calendars_Directory::search(array(
				'providerId' => $providerId, 'since' => $since, 'sort' => 'new', 'limit' => $limit
			)));
		}
		foreach (Calendars_Alerts::alerts($userId) as $alert) {
			$options = array(
				'communityId' => $alert['communityId'],
				'near' => array($alert['latitude'], $alert['longitude']),
				'meters' => $alert['meters'],
				'since' => $since,
				'limit' => $limit
			);
			if (!empty($alert['interest'])) {
				$options['interest'] = $alert['interest'];
			}
			$add(Calendars_Directory::search(array_filter($options, function ($v) { return $v !== null; })));
		}
		return $items;
	}

	/**
	 * Send a person their summary, if there is anything new in it.
	 * It does not send before the time is due, unless asked to. When nothing is new, nothing is sent and the
	 * next summary starts from now.
	 * @method send
	 * @static
	 * @param {string} $userId
	 * @param {integer} [$now] A time
	 * @param {boolean} [$ignoreDue] Send even if the time is not due, for a person who asked for a summary now
	 * @return {string|false} "telegram" or "email" for where it went, "none" when there was nothing new, false when
	 *  nothing was done: the person has no summary chosen, it is not due, or there is nowhere to send it
	 */
	static function send($userId, $now = null, $ignoreDue = false)
	{
		$now = $now ?: time();
		$stream = Streams_Stream::fetch($userId, $userId, self::NAME);
		$state = self::state($stream);
		if ($state['frequency'] === 'off') {
			return false;
		}
		$period = self::periods()[$state['frequency']];
		$since = $state['since'] ?: ($now - $period);
		if (!$ignoreDue and $now < $since + $period - 600) {
			return false;
		}
		$items = self::collect($userId, $since);
		if (!$items) {
			self::mark($stream, $now, false);
			return 'none';
		}
		$where = self::deliver($userId, $items);
		if ($where) {
			self::mark($stream, $now, true);
		}
		return $where;
	}

	/**
	 * Move the start of the next summary to a time
	 * @method mark
	 * @static
	 * @protected
	 * @param {Streams_Stream} $stream
	 * @param {integer} $now
	 * @param {boolean} $sent
	 */
	protected static function mark($stream, $now, $sent)
	{
		$stream->setAttribute('since', $now);
		if ($sent) {
			$stream->setAttribute('sentAt', $now);
		}
		$stream->save();
	}

	/**
	 * The most items a summary lists. The rest are counted.
	 * @method max
	 * @static
	 * @return {integer}
	 */
	static function max()
	{
		return max(1, (int)Q_Config::get('Calendars', 'digest', 'max', 8));
	}

	/**
	 * The text of a summary
	 * @method fields
	 * @static
	 * @param {array} $items
	 * @return {array} items (title, providerName, price, url), more (how many are left out), title, moreText, url
	 */
	static function fields($items)
	{
		$t = Calendars_Telegram::text();
		$d = Q_Text::get('Calendars/content')['digest'];
		$shown = array_slice($items, 0, self::max());
		$rows = array();
		foreach ($shown as $item) {
			$rows[] = array(
				'title' => $item['title'],
				'providerName' => $item['providerName'],
				'price' => Calendars_Telegram::price($item),
				'url' => Q::ifset($item, 'bookUrl', '')
			);
		}
		$more = count($items) - count($shown);
		return array(
			'items' => $rows,
			'more' => $more,
			'title' => $t['DigestTitle'],
			'moreText' => $more > 0 ? Q::interpolate($t['DigestMore'], array('count' => $more)) : '',
			'url' => Q_Uri::url('Communities/services'),
			'intro' => $d['Intro'],
			'seeAll' => $t['DigestOpen'],
			'settings' => $d['Settings']
		);
	}

	/**
	 * Put a summary in front of a person: in Telegram if they linked it, else by email
	 * @method deliver
	 * @static
	 * @param {string} $userId
	 * @param {array} $items
	 * @return {string|false} Where it went
	 */
	static function deliver($userId, $items)
	{
		if (Calendars_Telegram::enabled() and Calendars_Telegram::xid($userId)) {
			list($html, $buttons) = Calendars_Telegram::servicesMessage(
				array_slice($items, 0, self::max()),
				Calendars_Telegram::text()['DigestTitle']
			);
			$more = count($items) - self::max();
			if ($more > 0) {
				$html .= "\n\n" . Calendars_Telegram::h(Q::interpolate(
					Calendars_Telegram::text()['DigestMore'], array('count' => $more)
				));
				$buttons[] = array(array('text' => Calendars_Telegram::text()['DigestOpen'], 'url' => Q_Uri::url('Communities/services')));
			}
			if (Calendars_Telegram::send($userId, $html, $buttons)) {
				return 'telegram';
			}
		}
		$user = Users_User::fetch($userId, false);
		if ($user and $user->emailAddress) {
			$email = new Users_Email(array('address' => $user->emailAddress));
			$email->sendMessage(
				array('Calendars/content', array('digest', 'Subject')),
				'Calendars/email/digest.handlebars',
				self::fields($items)
			);
			return 'email';
		}
		return false;
	}

	/**
	 * The people whose summary is due
	 * @method due
	 * @static
	 * @param {integer} [$now]
	 * @return {array} User ids
	 */
	static function due($now = null)
	{
		$now = $now ?: time();
		$result = array();
		$streams = Streams_Stream::select()->where(array(
			'type' => self::TYPE,
			'name' => self::NAME,
			'closedTime' => null
		))->ignoreCache()->fetchDbRows();
		foreach ($streams as $stream) {
			$state = self::state($stream);
			if ($state['frequency'] === 'off') {
				continue;
			}
			$period = self::periods()[$state['frequency']];
			if ($now >= ($state['since'] ?: 0) + $period - 600) {
				$result[] = $stream->publisherId;
			}
		}
		return $result;
	}

	/**
	 * Send the summaries that are due. Run it from cron, once an hour is enough.
	 * @method run
	 * @static
	 * @param {integer} [$now]
	 * @return {array} Where each summary went, by user id
	 */
	static function run($now = null)
	{
		$result = array();
		foreach (self::due($now) as $userId) {
			try {
				$result[$userId] = self::send($userId, $now);
			} catch (Exception $e) {
				Q::log('Calendars_Digest::run ' . $userId . ': ' . $e->getMessage(), 'digest');
				$result[$userId] = false;
			}
		}
		return $result;
	}
}
