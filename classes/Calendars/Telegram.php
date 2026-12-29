<?php

/**
 * The Calendars side of a Telegram bot: what the bot answers, the link between a Telegram chat and an account,
 * and a direct message to a person who linked one. It uses the Telegram plugin for everything that talks to
 * Telegram (the webhook, the dispatcher, Telegram_Bot, the account an update belongs to), and does nothing
 * when that plugin is not installed or the app has no bot.
 *
 * The Telegram plugin sends a Streams notification to a person who linked their account (the `telegram` destination
 * in Streams/rules/deliver). This class adds the commands, which are handled by
 * handlers/Calendars/telegram/message/response.php and handlers/Calendars/telegram/callback_query/response.php.
 * The app turns it on in config, under Users/apps/telegram/{appId}, with "module": "Calendars" so that the
 * Telegram plugin's dispatcher asks these handlers first.
 *
 * @module Calendars
 * @class Calendars_Telegram
 */
class Calendars_Telegram
{
	/**
	 * The app id of the bot, under Users/apps/telegram
	 * @method appId
	 * @static
	 * @return {string}
	 */
	static function appId()
	{
		return Q_Config::get('Calendars', 'telegram', 'appId', Q::app());
	}

	/**
	 * Whether this app has a bot that we can talk through
	 * @method enabled
	 * @static
	 * @return {boolean}
	 */
	static function enabled()
	{
		if (!class_exists('Telegram_Bot')) {
			return false;
		}
		list($appId, $info) = Users::appInfo('telegram', self::appId());
		return !empty($info['token']);
	}

	/**
	 * The text of this part of the app, in the user's language
	 * @method text
	 * @static
	 * @return {array}
	 */
	static function text()
	{
		$texts = Q_Text::get('Calendars/content');
		return $texts['telegram'];
	}

	/**
	 * Text with {{names}} in it filled in
	 * @method say
	 * @static
	 * @param {string} $string
	 * @param {array} [$fields]
	 * @return {string}
	 */
	static function say($string, $fields = array())
	{
		return Q::interpolate($string, $fields);
	}

	/**
	 * Escape text for a message in HTML mode
	 * @method h
	 * @static
	 * @param {string} $string
	 * @return {string}
	 */
	static function h($string)
	{
		return htmlspecialchars((string)$string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * The Telegram id that a person linked, or null
	 * @method xid
	 * @static
	 * @param {string} $userId
	 * @return {string|null}
	 */
	static function xid($userId)
	{
		if (!class_exists('Users_ExternalFrom')) {
			return null;
		}
		$row = Users_ExternalFrom::select()->where(array(
			'userId' => $userId,
			'platform' => 'telegram',
			'appId' => self::appId()
		))->ignoreCache()->fetchDbRow();
		return $row ? $row->xid : null;
	}

	/**
	 * What the website shows about a person's Telegram link
	 * @method status
	 * @static
	 * @param {string} $userId
	 * @return {array} enabled, linked, botUsername, url (a link that opens the chat), name (the person's Telegram name, when known)
	 */
	static function status($userId)
	{
		$enabled = self::enabled();
		$result = array('enabled' => $enabled, 'linked' => false, 'botUsername' => null, 'url' => null);
		if (!$enabled) {
			return $result;
		}
		list($appId, $info) = Users::appInfo('telegram', self::appId());
		$result['botUsername'] = Q::ifset($info, 'botUsername', null);
		$result['url'] = $result['botUsername'] ? 'https://t.me/' . $result['botUsername'] : null;
		$result['linked'] = self::xid($userId) !== null;
		return $result;
	}

	/**
	 * A link that opens the bot in Telegram and connects that chat to the person's account when they press Start.
	 * It is made by a Users_Intent of the person's session, which Telegram's /start intent-{token} accepts.
	 * @method link
	 * @static
	 * @param {Users_User} $user
	 * @return {string}
	 * @throws {Q_Exception_MissingConfig} when the app has no bot
	 */
	static function link($user)
	{
		if (!self::enabled()) {
			throw new Q_Exception_MissingConfig(array('fieldpath' => 'Users/apps/telegram/' . self::appId() . '/token'));
		}
		list($appId, $info) = Users::appInfo('telegram', self::appId());
		if (empty($info['botUsername'])) {
			throw new Q_Exception_MissingConfig(array('fieldpath' => 'Users/apps/telegram/' . self::appId() . '/botUsername'));
		}
		$intent = Users_Intent::newIntent('Users/authenticate', $user->id, array('platform' => 'telegram'));
		return 'https://t.me/' . $info['botUsername'] . '?start=intent-' . $intent->token;
	}

	/**
	 * Forget the person's Telegram link. The chat stays what it was in Telegram.
	 * @method unlink
	 * @static
	 * @param {string} $userId
	 * @return {integer} How many links were removed
	 */
	static function unlink($userId)
	{
		$count = 0;
		$rows = Users_ExternalFrom::select()->where(array(
			'userId' => $userId,
			'platform' => 'telegram'
		))->ignoreCache()->fetchDbRows();
		foreach ($rows as $row) {
			$row->remove();
			++$count;
		}
		return $count;
	}

	/**
	 * Send a message to a person who linked Telegram
	 * @method send
	 * @static
	 * @param {string} $userId
	 * @param {string} $html The text, with the tags that Telegram allows in HTML mode
	 * @param {array} [$buttons] Rows of array('text' => ..., 'url' => ...) or array('text' => ..., 'callback_data' => ...)
	 * @return {boolean} False when the person has not linked Telegram, or Telegram did not accept the message
	 */
	static function send($userId, $html, $buttons = array())
	{
		$xid = self::enabled() ? self::xid($userId) : null;
		if (!$xid) {
			return false;
		}
		try {
			Telegram_Bot::sendMessage(self::appId(), $xid, $html, self::options($buttons));
			return true;
		} catch (Exception $e) {
			Q::log('Calendars_Telegram::send to ' . $userId . ': ' . $e->getMessage(), 'telegram');
			return false;
		}
	}

	/**
	 * The options of a message in HTML mode, with inline buttons
	 * @method options
	 * @static
	 * @param {array} [$buttons] Rows of buttons
	 * @param {array} [$more] More options for sendMessage
	 * @return {array}
	 */
	static function options($buttons = array(), $more = array())
	{
		$options = array_merge(array(
			'parse_mode' => 'HTML',
			'link_preview_options' => array('is_disabled' => true)
		), $more);
		if ($buttons and !isset($options['reply_markup'])) {
			$options['reply_markup'] = array('inline_keyboard' => $buttons);
		}
		return $options;
	}

	/**
	 * A time as a short text in the zone that the event is in
	 * @method when
	 * @static
	 * @param {integer} $timestamp
	 * @param {string} [$timezoneName]
	 * @return {string}
	 */
	static function when($timestamp, $timezoneName = null)
	{
		$dt = new DateTime('@' . (int)$timestamp);
		try {
			$dt->setTimezone(new DateTimeZone($timezoneName ?: 'UTC'));
		} catch (Exception $e) {
			$dt->setTimezone(new DateTimeZone('UTC'));
		}
		return $dt->format('D M j, g:i A T');
	}

	/**
	 * A price as a short text
	 * @method price
	 * @static
	 * @param {array} $item An item of Calendars_Directory::search()
	 * @return {string}
	 */
	static function price($item)
	{
		$t = self::text();
		if (!empty($item['free']) or empty($item['price'])) {
			return $t['Free'];
		}
		return self::say($t['Price'], array('amount' => $item['price'], 'currency' => Q::ifset($item, 'currency', '')));
	}

	/**
	 * The text and buttons that list some services
	 * @method servicesMessage
	 * @static
	 * @param {array} $items Items of Calendars_Directory::search()
	 * @param {string} $title The line above the list
	 * @return {array} array($html, $buttons)
	 */
	static function servicesMessage($items, $title)
	{
		$t = self::text();
		$lines = array('<b>' . self::h($title) . '</b>');
		$buttons = array();
		foreach ($items as $item) {
			$bits = array(self::price($item));
			if (!empty($item['online'])) {
				$bits[] = $t['Online'];
			}
			if (isset($item['distance']) and $item['distance'] !== null) {
				$bits[] = self::say($t['Away'], array('distance' => self::distance($item['distance'])));
			}
			$lines[] = self::h($item['title']) . ' - ' . self::h($item['providerName']) . ' (' . self::h(implode(', ', $bits)) . ')';
			if (!empty($item['bookUrl'])) {
				$buttons[] = array(array(
					'text' => mb_substr(self::say($t['Book'], array('title' => $item['title'])), 0, 60),
					'url' => $item['bookUrl']
				));
			}
		}
		return array(implode("\n", $lines), $buttons);
	}

	/**
	 * A distance in meters as a short text
	 * @method distance
	 * @static
	 * @param {integer} $meters
	 * @return {string}
	 */
	static function distance($meters)
	{
		return $meters < 1000 ? ((int)$meters . ' m') : (round($meters / 1000, 1) . ' km');
	}

	/**
	 * The list of upcoming bookings of a person
	 * @method bookings
	 * @static
	 * @param {string} $userId
	 * @param {integer} [$limit=8]
	 * @return {array} Streams of events, soonest first
	 */
	static function bookings($userId, $limit = 8)
	{
		$relations = Calendars_Event::participating($userId, time(), null, 'yes', array(
			'publisherId' => $userId,
			'asUserId' => $userId,
			'relationsOnly' => true
		));
		$sorted = array();
		foreach ($relations as $relation) {
			$sorted[] = $relation;
		}
		usort($sorted, function ($a, $b) {
			return (int)$a->getExtra('startTime', 0) <=> (int)$b->getExtra('startTime', 0);
		});
		$events = array();
		foreach (array_slice($sorted, 0, $limit) as $relation) {
			$event = Streams_Stream::fetch($userId, $relation->fromPublisherId, $relation->fromStreamName);
			if ($event) {
				$events[] = $event;
			}
		}
		return $events;
	}

	/**
	 * The commands of the bot with their descriptions, for Telegram's list of commands
	 * @method commands
	 * @static
	 * @return {array} of array('command' => ..., 'description' => ...)
	 */
	static function commands()
	{
		$t = self::text();
		$result = array();
		foreach ($t['Commands'] as $command => $description) {
			$result[] = array('command' => $command, 'description' => $description);
		}
		return $result;
	}

	/**
	 * Tell Telegram the commands of the bot, so that it shows them in the menu
	 * @method registerCommands
	 * @static
	 * @return {boolean}
	 */
	static function registerCommands()
	{
		if (!self::enabled()) {
			return false;
		}
		Telegram_Bot::setMyCommands(self::appId(), self::commands());
		return true;
	}

	/**
	 * Send a message in the chat that an update came from
	 * @method reply
	 * @static
	 * @param {array} $params The parameters of the handler: appId, update, updateType
	 * @param {string} $html
	 * @param {array} [$buttons] Rows of inline buttons
	 * @param {array} [$more] More options for sendMessage, such as a reply keyboard
	 * @return {mixed} What Telegram answers
	 */
	static function reply($params, $html, $buttons = array(), $more = array())
	{
		$chatId = Telegram_Bot::chatIdForReply($params);
		return Telegram_Bot::sendMessage($params['appId'], $chatId, $html, self::options($buttons, $more));
	}

	/**
	 * What the bot does with a message: a command, a location, or words to look for
	 * @method handleMessage
	 * @static
	 * @param {array} $params The parameters of the Telegram/telegram/message/response event
	 * @return {boolean} Whether it was handled. False when the default handler should have it
	 */
	static function handleMessage($params)
	{
		$message = Q::ifset($params, 'update', 'message', array());
		if (Q::ifset($message, 'chat', 'type', 'private') !== 'private') {
			return true; // the bot talks to a person, and does not answer in groups
		}
		$user = Users::loggedInUser();
		if (!$user) {
			return false;
		}
		$text = trim((string)Q::ifset($message, 'text', ''));
		if (isset($message['location'])) {
			self::near($params, $user, $message['location']['latitude'], $message['location']['longitude']);
			return true;
		}
		if (!preg_match('/^\/(\w+)(?:@\w+)?(?:\s+(.*))?$/su', $text, $m)) {
			if ($text === '') {
				return false;
			}
			self::book($params, $user, $text); // words alone look for something to book
			return true;
		}
		$command = strtolower($m[1]);
		$argument = trim(Q::ifset($m, 2, ''));
		switch ($command) {
		case 'start':
			return self::start($params, $user, $argument);
		case 'help':
			self::help($params);
			return true;
		case 'mine':
			self::mine($params, $user);
			return true;
		case 'near':
			self::askForLocation($params);
			return true;
		case 'book':
			self::book($params, $user, $argument);
			return true;
		case 'follow':
			self::follow($params, $user, $argument);
			return true;
		case 'digest':
			self::digest($params, $user, $argument);
			return true;
		}
		self::help($params);
		return true;
	}

	/**
	 * /start, which is also how a link from the website arrives: /start intent-{token}
	 * @method start
	 * @static
	 * @param {array} $params
	 * @param {Users_User} $user
	 * @param {string} $argument
	 * @return {boolean} False when the default handler should handle it (an invitation, or a link for something else)
	 */
	static function start($params, $user, $argument)
	{
		$t = self::text();
		if ($argument !== '') {
			$intent = Users::$intent;
			if (Q::startsWith($argument, 'intent-')) {
				if ($intent and $intent->action === 'Users/authenticate') {
					self::reply($params, self::h($t['Linked']));
					return true;
				}
				if (!$intent) {
					// a link that was used, or has run out, connects nobody. The person gets the same as for /start
					$argument = '';
				}
			}
			if ($argument !== '') {
				return false;
			}
		}
		$name = Q::ifset($params, 'update', 'message', 'from', 'first_name', null) ?: $user->displayName();
		self::reply($params, self::h(self::say($t['Hello'], array('name' => $name))));
		self::help($params);
		return true;
	}

	/**
	 * What the bot can do
	 * @method help
	 * @static
	 * @param {array} $params
	 */
	static function help($params)
	{
		$t = self::text();
		$lines = array($t['Help'], $t['HelpMine'], $t['HelpNear'], $t['HelpBook'], $t['HelpFollow'], $t['HelpDigest']);
		self::reply($params, implode("\n", array_map(array('Calendars_Telegram', 'h'), $lines)));
	}

	/**
	 * /mine: the upcoming bookings of the person
	 * @method mine
	 * @static
	 * @param {array} $params
	 * @param {Users_User} $user
	 */
	static function mine($params, $user)
	{
		$t = self::text();
		$events = self::bookings($user->id);
		if (!$events) {
			self::reply($params, self::h($t['NoBookings']));
			return;
		}
		$lines = array('<b>' . self::h($t['Bookings']) . '</b>');
		foreach ($events as $event) {
			$title = self::h($event->title);
			try {
				$title = '<a href="' . self::h($event->url()) . '">' . $title . '</a>';
			} catch (Exception $e) {
			}
			$lines[] = $title . ' - ' . self::h(self::when(
				$event->getAttribute('startTime', 0),
				$event->getAttribute('timezoneName', null)
			));
		}
		self::reply($params, implode("\n", $lines));
	}

	/**
	 * Ask the person to share where they are, with a button that does it
	 * @method askForLocation
	 * @static
	 * @param {array} $params
	 */
	static function askForLocation($params)
	{
		$t = self::text();
		$km = (int)(self::meters() / 1000);
		self::reply($params, self::h(self::say($t['ShareLocation'], array('km' => $km))), array(), array(
			'reply_markup' => array(
				'keyboard' => array(array(array('text' => $t['ShareButton'], 'request_location' => true))),
				'resize_keyboard' => true,
				'one_time_keyboard' => true
			)
		));
	}

	/**
	 * How far from a place the bot looks, in meters
	 * @method meters
	 * @static
	 * @return {integer}
	 */
	static function meters()
	{
		return (int)Q_Config::get('Calendars', 'telegram', 'meters', 10000);
	}

	/**
	 * The services near a place that the person shared
	 * @method near
	 * @static
	 * @param {array} $params
	 * @param {Users_User} $user
	 * @param {double} $latitude
	 * @param {double} $longitude
	 */
	static function near($params, $user, $latitude, $longitude)
	{
		$t = self::text();
		$meters = self::meters();
		$km = (int)($meters / 1000);
		$result = Calendars_Directory::search(array(
			'near' => array($latitude, $longitude),
			'meters' => $meters,
			'inPersonOnly' => true, // a service online is near nobody. /book finds those
			'limit' => (int)Q_Config::get('Calendars', 'telegram', 'limit', 5)
		));
		$here = array(array(
			'text' => $t['AlertMe'],
			'callback_data' => 'cal-alert-' . round($latitude, 4) . ',' . round($longitude, 4)
		));
		if (!$result['items']) {
			self::reply($params, self::h(self::say($t['NearNothing'], array('km' => $km))), array($here));
			return;
		}
		list($html, $buttons) = self::servicesMessage($result['items'], self::say($t['NearTitle'], array('km' => $km)));
		$buttons[] = $here;
		self::reply($params, $html, $buttons);
	}

	/**
	 * /book words: services to book, with buttons that open the booking on the website, where the payment is
	 * @method book
	 * @static
	 * @param {array} $params
	 * @param {Users_User} $user
	 * @param {string} $words
	 */
	static function book($params, $user, $words)
	{
		$t = self::text();
		$result = Calendars_Directory::search(array(
			'q' => $words,
			'limit' => (int)Q_Config::get('Calendars', 'telegram', 'limit', 5)
		));
		if (!$result['items']) {
			self::reply($params, self::h($t['BookNothing']));
			return;
		}
		list($html, $buttons) = self::servicesMessage($result['items'], $t['BookTitle']);
		self::reply($params, $html, $buttons);
	}

	/**
	 * The button that follows or unfollows a provider, with the one it shows now
	 * @method followButton
	 * @static
	 * @param {string} $providerId
	 * @param {string} $name
	 * @param {boolean} $following
	 * @return {array}
	 */
	static function followButton($providerId, $name, $following)
	{
		$t = self::text();
		return array(
			'text' => mb_substr(self::say($following ? $t['Unfollow'] : $t['Follow'], array('name' => $name)), 0, 60),
			'callback_data' => ($following ? 'cal-unfollow-' : 'cal-follow-') . $providerId
		);
	}

	/**
	 * /follow, alone to list the providers that the person follows, or with words to find one to follow
	 * @method follow
	 * @static
	 * @param {array} $params
	 * @param {Users_User} $user
	 * @param {string} $words
	 */
	static function follow($params, $user, $words)
	{
		$t = self::text();
		$buttons = array();
		if ($words === '') {
			foreach (Calendars_Alerts::followed($user->id) as $providerId) {
				$provider = Users_User::fetch($providerId, false);
				$name = $provider ? $provider->displayName() : $providerId;
				$buttons[] = array(self::followButton($providerId, $name, true));
			}
			if (!$buttons) {
				self::reply($params, self::h($t['FollowingNone']));
				return;
			}
			self::reply($params, '<b>' . self::h($t['FollowingTitle']) . '</b>', $buttons);
			return;
		}
		$result = Calendars_Directory::search(array(
			'view' => 'providers',
			'q' => $words,
			'limit' => (int)Q_Config::get('Calendars', 'telegram', 'limit', 5)
		));
		foreach ($result['items'] as $item) {
			if ($item['providerId'] === $user->id) {
				continue;
			}
			$buttons[] = array(self::followButton(
				$item['providerId'],
				$item['name'],
				Calendars_Alerts::following($user->id, $item['providerId'])
			));
		}
		if (!$buttons) {
			self::reply($params, self::h($t['FollowNothing']));
			return;
		}
		self::reply($params, '<b>' . self::h($t['FollowFound']) . '</b>', $buttons);
	}

	/**
	 * The words for a choice of how often to be told
	 * @method digestChoice
	 * @static
	 * @param {string} $frequency
	 * @return {string}
	 */
	static function digestChoice($frequency)
	{
		$t = self::text();
		return $t['digest'][$frequency];
	}

	/**
	 * /digest, alone to see and choose, or with daily, weekly or off
	 * @method digest
	 * @static
	 * @param {array} $params
	 * @param {Users_User} $user
	 * @param {string} $argument
	 */
	static function digest($params, $user, $argument)
	{
		$t = self::text();
		$argument = strtolower($argument);
		if ($argument === '') {
			$now = Calendars_Digest::get($user->id)['frequency'];
			$buttons = array();
			foreach (array_keys(Calendars_Digest::periods()) as $frequency) {
				$buttons[] = array(array(
					'text' => ($frequency === $now ? '✓ ' : '') . self::digestChoice($frequency),
					'callback_data' => 'cal-digest-' . $frequency
				));
			}
			self::reply($params, self::h(self::say($t['DigestNow'], array('choice' => self::digestChoice($now)))
				. "\n" . $t['DigestPick']), $buttons);
			return;
		}
		if (!array_key_exists($argument, Calendars_Digest::periods())) {
			self::reply($params, self::h($t['DigestUnknown']));
			return;
		}
		Calendars_Digest::set($user->id, $argument);
		self::reply($params, self::h(self::say($t['DigestSet'], array('choice' => self::digestChoice($argument)))));
	}

	/**
	 * What the bot does when a person presses one of its buttons
	 * @method handleCallback
	 * @static
	 * @param {array} $params The parameters of the Telegram/telegram/callback_query/response event
	 * @return {boolean} Whether it was handled. False when the default handler should have it
	 */
	static function handleCallback($params)
	{
		$query = Q::ifset($params, 'update', 'callback_query', array());
		$data = (string)Q::ifset($query, 'data', '');
		if (!Q::startsWith($data, 'cal-')) {
			return false;
		}
		$user = Users::loggedInUser();
		$t = self::text();
		$appId = $params['appId'];
		$answer = $t['Failed'];
		$parts = explode('-', $data, 3);
		$verb = Q::ifset($parts, 1, '');
		$value = Q::ifset($parts, 2, '');
		try {
			if (!$user) {
				throw new Q_Exception('No user');
			}
			if ($verb === 'follow' or $verb === 'unfollow') {
				if (!$value or !Users_User::fetch($value, false)
				or ($verb === 'follow' and !Calendars_Alerts::providerCategory($value, null, false))) {
					throw new Q_Exception_WrongValue(array('field' => 'providerId', 'range' => 'a provider that offers services', 'value' => $value));
				}
				$provider = Users_User::fetch($value, false);
				$name = $provider ? $provider->displayName() : $value;
				if ($verb === 'follow') {
					Calendars_Alerts::follow($user->id, $value);
					$answer = self::say($t['Followed'], array('name' => $name));
				} else {
					Calendars_Alerts::unfollow($user->id, $value);
					$answer = self::say($t['Unfollowed'], array('name' => $name));
				}
				self::swapButton($params, $data, self::followButton($value, $name, $verb === 'follow'));
			} elseif ($verb === 'digest') {
				Calendars_Digest::set($user->id, $value);
				$answer = self::say($t['DigestSet'], array('choice' => self::digestChoice($value)));
				$rows = array();
				foreach (array_keys(Calendars_Digest::periods()) as $frequency) {
					$rows[] = array(array(
						'text' => ($frequency === $value ? '✓ ' : '') . self::digestChoice($frequency),
						'callback_data' => 'cal-digest-' . $frequency
					));
				}
				self::editButtons($params, $rows);
			} elseif ($verb === 'alert') {
				list($latitude, $longitude) = array_map('floatval', explode(',', $value, 2));
				Calendars_Alerts::addAlert($user->id, array(
					'latitude' => $latitude,
					'longitude' => $longitude,
					'meters' => self::meters()
				));
				$answer = self::say($t['AlertAdded'], array('km' => (int)(self::meters() / 1000)));
			}
		} catch (Exception $e) {
			Q::log('Calendars_Telegram callback ' . $data . ': ' . $e->getMessage(), 'telegram');
			$answer = ($verb === 'alert' and $e->getCode() === 0 and Q::startsWith($e->getMessage(), 'You can have up to'))
				? $t['AlertTooMany'] : $t['Failed'];
		}
		Telegram_Bot::answerCallbackQuery($appId, $query['id'], array('text' => mb_substr($answer, 0, 200)));
		return true;
	}

	/**
	 * Replace one button of the message that a button was pressed on
	 * @method swapButton
	 * @static
	 * @protected
	 * @param {array} $params
	 * @param {string} $data The callback_data of the button to replace
	 * @param {array} $button The new button
	 */
	protected static function swapButton($params, $data, $button)
	{
		$rows = Q::ifset($params, 'update', 'callback_query', 'message', 'reply_markup', 'inline_keyboard', array());
		foreach ($rows as &$row) {
			foreach ($row as &$old) {
				if (Q::ifset($old, 'callback_data', null) === $data) {
					$old = $button;
				}
			}
			unset($old);
		}
		unset($row);
		self::editButtons($params, $rows);
	}

	/**
	 * Change the buttons of the message that a button was pressed on
	 * @method editButtons
	 * @static
	 * @protected
	 * @param {array} $params
	 * @param {array} $rows
	 */
	protected static function editButtons($params, $rows)
	{
		$message = Q::ifset($params, 'update', 'callback_query', 'message', null);
		if (!$message) {
			return;
		}
		Telegram_Bot::editMessageReplyMarkup($params['appId'], array(
			'chat_id' => $message['chat']['id'],
			'message_id' => $message['message_id'],
			'reply_markup' => array('inline_keyboard' => $rows)
		));
	}
}
