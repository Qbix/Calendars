<?php

/**
 * @module Calendars
 */

/**
 * The record of when a person was at an online event, and for how much of it, signed by the server.
 *
 * Each person has a private stream under their own name, Calendars/presence/<event>, whose content is the record:
 *
 *   {"v":1, "i":[[start,end],...], "o":1, "t":lastBeat, "c":cameraSeconds, "f":faceSeconds, "a":attentionSeconds,
 *    "m":matchSeconds, "r":longestFaceStreak, "w":bucketSeconds, "s":[[bucketStart,covered,face,attention,match],...]}
 *
 * i is the join and leave intervals. The page sends a heartbeat every few seconds while the person is in the room, and the
 * server extends the open interval to the time the beat arrived, by its own clock. A beat that comes after a long silence
 * starts a new interval, so a closed browser ends the interval at the last beat. c, f, a and m are the seconds of camera
 * measurement, with a face on it, with attention and with the face matching the one enrolled. They come from the page and
 * are capped here at the time that went by since the last beat, so a page cannot claim more time than passed. The camera
 * is never sent: the numbers are all that leave the device.
 *
 * The receipt is that record plus a signature made with Q_Utils::signature, which is an HMAC with the server's own secret
 * (the Q/internal/secret config, or the secret that the server makes for itself in APP_LOCAL_DIR/Q/entropy). Only this
 * server can make or check one. It shows what the server saw; it does not show that the page told the truth about the
 * face and the eyes, because a page that is changed can send any numbers. See Plan.md for what would make that stronger.
 *
 * What the people who run the event may see is set by the attribute presence.hostSees of the event, or else by the config
 * Calendars/presence/hostSees: "both" (the default), "each" for the person by person lists only, "aggregate" for totals only.
 *
 * @class Calendars_Presence
 */
class Calendars_Presence
{
	const TYPE = 'Calendars/presence';
	const VERSION = 1;
	const DOMAIN = 'Calendars/receipt/v1';

	/**
	 * The stream of a person's record for an event, published by the person
	 * @method stream
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {boolean} [$create=false]
	 * @return {Streams_Stream|null}
	 */
	static function stream($event, $userId, $create = false)
	{
		$name = self::TYPE . '/' . Calendars_Program::suffix($event);
		$stream = Streams_Stream::fetch(null, $userId, $name);
		if ($stream or !$create) {
			return $stream;
		}
		return Streams_Stream::fetchOrCreate($userId, $userId, $name, array(
			'type' => self::TYPE,
			'skipAccess' => true,
			'fields' => array('title' => (string)$event->title)
		));
	}

	/**
	 * The settings of the event for presence: what to measure and what the hosts see. An event with no presence
	 * attribute records join and leave only, and has no camera.
	 * @method settings
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {array} track (a list of face, attention, match), hostSees, and the timing the pages use
	 */
	static function settings($event)
	{
		$attribute = $event->getAttribute('presence');
		$attribute = is_array($attribute) ? $attribute : array();
		$track = array();
		foreach ((array)Q::ifset($attribute, 'track', array()) as $what) {
			if (in_array($what, array('face', 'attention', 'match'), true) and !in_array($what, $track, true)) {
				$track[] = $what;
			}
		}
		$hostSees = Q::ifset($attribute, 'hostSees', Q_Config::get('Calendars', 'presence', 'hostSees', 'both'));
		if (!in_array($hostSees, array('both', 'each', 'aggregate'), true)) {
			$hostSees = 'both';
		}
		return array(
			'track' => $track,
			'hostSees' => $hostSees,
			'beatSeconds' => (int)Q_Config::get('Calendars', 'presence', 'beatSeconds', 15),
			'matchThreshold' => (double)Q_Config::get('Calendars', 'presence', 'matchThreshold', 0.6)
		);
	}

	/**
	 * The people whose pages may be sent the live numbers of the others in the room: those who run the event by being its
	 * publisher or on its staff. (A site administrator runs every event, and sees the records of the server and not the
	 * live numbers.) None when the hosts see the totals only.
	 * @method viewers
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {array} User ids
	 */
	static function viewers($event)
	{
		if (self::settings($event)['hostSees'] === 'aggregate') {
			return array();
		}
		return array_values(array_unique(array_merge(array($event->publisherId), Calendars_Deal::staff($event))));
	}

	/**
	 * Set what an event measures, as a host
	 * @method configure
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $hostId
	 * @param {array} $options track (a list of face, attention, match) and hostSees
	 * @return {array} The settings
	 * @throws Users_Exception_NotAuthorized
	 */
	static function configure($event, $hostId, $options)
	{
		if (!Calendars_Program::canManage($event, $hostId)) {
			throw new Users_Exception_NotAuthorized();
		}
		$hostSees = Q::ifset($options, 'hostSees', 'both');
		if (!in_array($hostSees, array('both', 'each', 'aggregate'), true)) {
			throw new Q_Exception_WrongValue(array('field' => 'hostSees', 'range' => 'both, each or aggregate'));
		}
		$track = array();
		foreach ((array)Q::ifset($options, 'track', array()) as $what) {
			if (!in_array($what, array('face', 'attention', 'match'), true)) {
				throw new Q_Exception_WrongValue(array('field' => 'track', 'range' => 'face, attention and match'));
			}
			if (!in_array($what, $track, true)) {
				$track[] = $what;
			}
		}
		$event->setAttribute('presence', array('track' => $track, 'hostSees' => $hostSees));
		$event->save();
		return self::settings($event);
	}

	/**
	 * What the record looks like with nothing in it
	 * @method blank
	 * @static
	 * @return {array}
	 */
	static function blank()
	{
		return array('v' => self::VERSION, 'i' => array(), 'o' => 0, 't' => 0, 'c' => 0, 'f' => 0, 'a' => 0, 'm' => 0,
			'r' => 0, 'u' => 0, 'w' => 60, 's' => array());
	}

	/**
	 * The record of a person, as an array
	 * @method record
	 * @static
	 * @param {Streams_Stream|null} $stream
	 * @return {array}
	 */
	static function record($stream)
	{
		$data = $stream ? json_decode((string)$stream->content, true) : null;
		return is_array($data) ? array_merge(self::blank(), $data) : self::blank();
	}

	/**
	 * Whether the beats of the person count for the event: they run it, or they are on its list
	 * @method counts
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {boolean}
	 */
	protected static function counts($event, $userId)
	{
		return $userId && (Calendars_Online::isHost($event, $userId) || Calendars_Attendance::participant($event, $userId));
	}

	/**
	 * Throw unless the user runs the event
	 * @method requireHost
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @throws Users_Exception_NotAuthorized
	 */
	static function requireHost($event, $userId)
	{
		if (!Calendars_Program::canManage($event, $userId)) {
			throw new Users_Exception_NotAuthorized();
		}
	}

	/**
	 * Note that a person came into the room. Called by Calendars_Online::join.
	 * @method joined
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {integer} [$now]
	 * @return {array} The record
	 */
	static function joined($event, $userId, $now = null)
	{
		return self::beat($event, $userId, array(), $now ?: time(), true);
	}

	/**
	 * A heartbeat from the page of a person who is in the room.
	 * @method beat
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {array} [$sample] What the page measured since its last beat: covered (seconds the camera was watched), face,
	 *  attention and match (seconds of each), streak (the time in a row with a face, up to now, which goes on across beats)
	 *  and best (the longest time in a row with a face during these seconds)
	 * @param {integer} [$now]
	 * @param {boolean} [$joining=false] True for the first beat, which only opens an interval
	 * @return {array} The record
	 */
	static function beat($event, $userId, $sample = array(), $now = null, $joining = false)
	{
		$now = $now ?: time();
		if (!self::counts($event, $userId)) {
			throw new Users_Exception_NotAuthorized();
		}
		$stream = self::stream($event, $userId, true);
		$record = self::record($stream);
		$maxGap = (int)Q_Config::get('Calendars', 'presence', 'maxGapSeconds', 45);
		$last = (int)$record['t'];
		$open = !empty($record['o']) && !empty($record['i']);
		$elapsed = 0;
		if ($open and $now - $last <= $maxGap) {
			$count = count($record['i']);
			$record['i'][$count - 1][1] = max($record['i'][$count - 1][1], $now);
			$elapsed = max(0, $now - $last);
		} else {
			$record['i'][] = array($now, $now);
			$record['o'] = 1;
			$record['u'] = 0;
		}
		$record['t'] = $now;
		if (!$joining and $elapsed > 0) {
			self::count($record, $sample, $elapsed, $now);
		}
		self::tidy($record);
		self::save($stream, $record);
		return $record;
	}

	/**
	 * Add what the page measured, capped at the time that passed
	 * @method count
	 * @static
	 * @protected
	 * @param {array} &$record
	 * @param {array} $sample
	 * @param {integer} $elapsed Seconds since the last beat, by the clock of the server
	 * @param {integer} $now
	 */
	protected static function count(&$record, $sample, $elapsed, $now)
	{
		$slack = 2;
		$covered = min(max(0, (double)Q::ifset($sample, 'covered', 0)), $elapsed + $slack);
		if ($covered <= 0) {
			$record['u'] = 0;
			return;
		}
		$face = min(max(0, (double)Q::ifset($sample, 'face', 0)), $covered);
		$attention = min(max(0, (double)Q::ifset($sample, 'attention', 0)), $covered);
		$match = min(max(0, (double)Q::ifset($sample, 'match', 0)), $face);
		// the streak is the time in a row with a face up to now, and goes on from one beat to the next: it can be no longer
		// than the one before plus the seconds with a face in this one
		$cap = (double)$record['u'] + $face;
		$streak = min(max(0, (double)Q::ifset($sample, 'streak', 0)), $cap);
		$best = min(max($streak, (double)Q::ifset($sample, 'best', 0)), $cap);
		$record['u'] = round($streak, 1);
		$record['c'] = round($record['c'] + $covered, 1);
		$record['f'] = round($record['f'] + $face, 1);
		$record['a'] = round($record['a'] + $attention, 1);
		$record['m'] = round($record['m'] + $match, 1);
		$record['r'] = max($record['r'], round($best, 1));
		$width = max(1, (int)$record['w']);
		$bucket = (int)(floor($now / $width) * $width);
		$series = &$record['s'];
		$n = count($series);
		if ($n and $series[$n - 1][0] === $bucket) {
			$series[$n - 1][1] = round($series[$n - 1][1] + $covered, 1);
			$series[$n - 1][2] = round($series[$n - 1][2] + $face, 1);
			$series[$n - 1][3] = round($series[$n - 1][3] + $attention, 1);
			$series[$n - 1][4] = round($series[$n - 1][4] + $match, 1);
		} else {
			$series[] = array($bucket, round($covered, 1), round($face, 1), round($attention, 1), round($match, 1));
		}
	}

	/**
	 * Keep the record inside what a stream can hold: merge the shortest gaps between intervals, then pairs of buckets
	 * @method tidy
	 * @static
	 * @protected
	 * @param {array} &$record
	 */
	protected static function tidy(&$record)
	{
		$maxIntervals = (int)Q_Config::get('Calendars', 'presence', 'maxIntervals', 40);
		while (count($record['i']) > $maxIntervals) {
			$best = 1;
			$gap = PHP_INT_MAX;
			for ($k = 1; $k < count($record['i']); ++$k) {
				$g = $record['i'][$k][0] - $record['i'][$k - 1][1];
				if ($g < $gap) {
					$gap = $g;
					$best = $k;
				}
			}
			$record['i'][$best - 1][1] = $record['i'][$best][1];
			array_splice($record['i'], $best, 1);
		}
		$maxBuckets = (int)Q_Config::get('Calendars', 'presence', 'maxBuckets', 90);
		while (count($record['s']) > $maxBuckets) {
			$record['w'] = (int)$record['w'] * 2;
			$merged = array();
			foreach ($record['s'] as $row) {
				$bucket = (int)(floor($row[0] / $record['w']) * $record['w']);
				$n = count($merged);
				if ($n and $merged[$n - 1][0] === $bucket) {
					for ($j = 1; $j <= 4; ++$j) {
						$merged[$n - 1][$j] = round($merged[$n - 1][$j] + $row[$j], 1);
					}
				} else {
					$row[0] = $bucket;
					$merged[] = $row;
				}
			}
			$record['s'] = $merged;
		}
	}

	protected static function save($stream, $record)
	{
		$json = Q::json_encode($record);
		if (strlen($json) > 4095) {
			throw new Q_Exception_WrongValue(array('field' => 'record', 'range' => 'shorter than 4096 characters'));
		}
		$stream->content = $json;
		$stream->save();
	}

	/**
	 * The person left, or their page is closing: end the interval where the last beat put its end
	 * @method left
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {integer} [$now]
	 * @return {array} The record
	 */
	static function left($event, $userId, $now = null)
	{
		$now = $now ?: time();
		if (!self::counts($event, $userId)) {
			throw new Users_Exception_NotAuthorized();
		}
		$stream = self::stream($event, $userId, false);
		$record = self::record($stream);
		if ($stream && !empty($record['o']) && !empty($record['i'])) {
			$count = count($record['i']);
			$beat = (int)Q_Config::get('Calendars', 'presence', 'beatSeconds', 15);
			$record['i'][$count - 1][1] = max($record['i'][$count - 1][1], min($now, (int)$record['t'] + $beat));
			$record['o'] = 0;
			self::save($stream, $record);
		}
		return $record;
	}

	/**
	 * Close the intervals of people whose beats stopped, as of a time. Reading does this on the fly; this makes it permanent.
	 * @method seconds
	 * @static
	 * @param {array} $record
	 * @return {integer} The seconds inside the intervals
	 */
	static function seconds($record)
	{
		$total = 0;
		foreach ($record['i'] as $interval) {
			$total += max(0, $interval[1] - $interval[0]);
		}
		return (int)$total;
	}

	/**
	 * Whether the record has an interval that is still going at a time
	 * @method present
	 * @static
	 * @param {array} $record
	 * @param {integer} $now
	 * @return {boolean}
	 */
	static function present($record, $now)
	{
		$maxGap = (int)Q_Config::get('Calendars', 'presence', 'maxGapSeconds', 45);
		return !empty($record['o']) and $now - (int)$record['t'] <= $maxGap;
	}

	/**
	 * The numbers of a record as the fractions of the camera time and the seconds of the person's time
	 * @method figures
	 * @static
	 * @param {array} $record
	 * @return {array} seconds, first, last, and when the camera was used also camera, face, attention, match (fractions of
	 *  the camera time, 0 to 1) and streak (seconds)
	 */
	static function figures($record)
	{
		$out = array(
			'seconds' => self::seconds($record),
			'first' => $record['i'] ? (int)$record['i'][0][0] : null,
			'last' => $record['i'] ? (int)$record['i'][count($record['i']) - 1][1] : null,
			'intervals' => count($record['i'])
		);
		if ($record['c'] > 0) {
			$out['camera'] = round($record['c']);
			$out['face'] = round($record['f'] / $record['c'], 3);
			$out['attention'] = round($record['a'] / $record['c'], 3);
			$out['match'] = $record['f'] > 0 ? round($record['m'] / $record['f'], 3) : 0;
			$out['streak'] = round($record['r']);
		}
		return $out;
	}

	/**
	 * The text that is signed: the receipt with its keys in order, so that the same data always gives the same text
	 * @method canonical
	 * @static
	 * @param {array} $receipt
	 * @return {string}
	 */
	static function canonical($receipt)
	{
		$sort = function ($x) use (&$sort) {
			if (!is_array($x)) {
				return $x;
			}
			$isList = array_keys($x) === range(0, count($x) - 1);
			if (!$isList) {
				ksort($x);
			}
			return array_map($sort, $x);
		};
		return self::DOMAIN . '|' . json_encode($sort($receipt), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	/**
	 * The signed receipt of a person at an event, as of a time
	 * @method receipt
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {integer} [$now]
	 * @return {array} receipt and signature
	 */
	static function receipt($event, $userId, $now = null)
	{
		$now = $now ?: time();
		$record = self::record(self::stream($event, $userId, false));
		$receipt = array(
			'v' => self::VERSION,
			'event' => array('publisherId' => $event->publisherId, 'name' => $event->name),
			'userId' => $userId,
			'intervals' => $record['i'],
			'issuedAt' => $now
		) + self::figures($record);
		return array('receipt' => $receipt, 'signature' => Q_Utils::signature(self::canonical($receipt)));
	}

	/**
	 * Whether a receipt is one that this server made and nobody changed
	 * @method verify
	 * @static
	 * @param {array} $receipt
	 * @param {string} $signature
	 * @return {boolean}
	 */
	static function verify($receipt, $signature)
	{
		if (!is_array($receipt) or !is_string($signature)) {
			return false;
		}
		return Q_Utils::hashEquals(Q_Utils::signature(self::canonical($receipt)), $signature);
	}

	/**
	 * What a viewer may see of an event's presence: their own receipt, and for the people who run the event, the lists
	 * and the totals that the settings allow
	 * @method status
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string|null} $userId The viewer
	 * @param {integer} [$now]
	 * @return {array}
	 */
	static function status($event, $userId, $now = null)
	{
		$now = $now ?: time();
		$settings = self::settings($event);
		$manage = $userId ? Calendars_Program::canManage($event, $userId) : false;
		$settings['viewers'] = self::viewers($event);
		$out = array('now' => $now, 'settings' => $settings, 'canManage' => $manage);
		if ($userId) {
			$record = self::record(self::stream($event, $userId, false));
			$out['mine'] = self::figures($record) + array('present' => self::present($record, $now));
		}
		if ($manage) {
			$people = self::people($event, $now);
			if ($settings['hostSees'] !== 'aggregate') {
				$out['people'] = $people;
			}
			if ($settings['hostSees'] !== 'each') {
				$out['aggregate'] = self::aggregate($people);
			}
		}
		return $out;
	}

	/**
	 * Everybody who has a record for the event
	 * @method people
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {integer} $now
	 * @return {array} A list of userId, name and the figures, with present
	 */
	static function people($event, $now)
	{
		$name = self::TYPE . '/' . Calendars_Program::suffix($event);
		$rows = Streams_Stream::select()->where(array('name' => $name, 'type' => self::TYPE))->fetchDbRows();
		$out = array();
		foreach ($rows as $row) {
			$record = self::record($row);
			if (!$record['i']) {
				continue;
			}
			$user = Users_User::fetch($row->publisherId, false);
			$out[] = array('userId' => $row->publisherId, 'name' => $user ? $user->displayName() : $row->publisherId,
				'present' => self::present($record, $now)) + self::figures($record);
		}
		usort($out, function ($a, $b) {
			return strcmp($a['name'], $b['name']);
		});
		return $out;
	}

	/**
	 * Totals over the people: how many, how many are in now, the mean time, and the mean fractions among those who used a camera
	 * @method aggregate
	 * @static
	 * @param {array} $people
	 * @return {array}
	 */
	static function aggregate($people)
	{
		$n = count($people);
		$out = array('people' => $n, 'present' => 0, 'seconds' => 0, 'withCamera' => 0);
		$sums = array('face' => 0, 'attention' => 0, 'match' => 0);
		foreach ($people as $p) {
			$out['present'] += $p['present'] ? 1 : 0;
			$out['seconds'] += $p['seconds'];
			if (isset($p['camera'])) {
				++$out['withCamera'];
				foreach ($sums as $k => $v) {
					$sums[$k] += $p[$k];
				}
			}
		}
		$out['seconds'] = $n ? (int)round($out['seconds'] / $n) : 0;
		foreach ($sums as $k => $v) {
			if ($out['withCamera']) {
				$out[$k] = round($v / $out['withCamera'], 3);
			}
		}
		return $out;
	}

	/**
	 * The record as a WebVTT file of timed metadata, a cue for each bucket of the series, to go with a recording of the event.
	 * The text of a cue is JSON: {"face": 0 to 1, "attention": 0 to 1, "match": 0 to 1}. The times are seconds from the
	 * start of the event, or from $startAt when given.
	 * @method vtt
	 * @static
	 * @param {array} $record
	 * @param {integer} $startAt The time of the recording's start
	 * @return {string}
	 */
	static function vtt($record, $startAt)
	{
		$stamp = function ($seconds) {
			$seconds = max(0, $seconds);
			return sprintf('%02d:%02d:%06.3f', floor($seconds / 3600), floor(($seconds % 3600) / 60), fmod($seconds, 60));
		};
		$lines = array('WEBVTT', '', 'NOTE Presence of one person: the share of each bucket with a face, with attention and with the face matching');
		$width = max(1, (int)$record['w']);
		foreach ($record['s'] as $row) {
			list($bucket, $covered, $face, $attention, $match) = $row;
			if ($covered <= 0) {
				continue;
			}
			$lines[] = '';
			$lines[] = $stamp($bucket - $startAt) . ' --> ' . $stamp($bucket - $startAt + $width);
			$lines[] = json_encode(array(
				'face' => round($face / $covered, 2),
				'attention' => round($attention / $covered, 2),
				'match' => $face > 0 ? round($match / $face, 2) : 0
			));
		}
		return implode("\n", $lines) . "\n";
	}
}
