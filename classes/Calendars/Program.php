<?php

/**
 * @module Calendars
 */

/**
 * Rounds of small rooms inside an online event: breakout rooms, speed dating, and hosts who walk between groups.
 *
 * One Calendars/program stream belongs to an event. Its attributes hold the plan (how people are grouped and moved),
 * its content holds the timeline (when each round starts and ends, as server timestamps), and its messages announce
 * what happens: Calendars/program/started, /retimed, /planned and /ended. Every person who takes part gets a private
 * Calendars/schedule stream of their own, published by them, which says which table they sit at in each round, who
 * sits with them, and whom they marked. Nobody else can read it.
 *
 * The tables are Media/webrtc rooms made by the person who starts the program, related to the program stream as
 * Calendars/program/table. The people move between them with the Media plugin's WebRTC.switchTo, from the client: the
 * server only says when and where. A host who is livestreaming switches the same way, and the livestream follows
 * (the Media plugin's livestream editor listens to the room switch).
 *
 * The ways of moving people (the "mode" of the plan):
 * - forced: at the end of the countdown the client switches the person to their table
 * - invite: the client offers a button and does not switch anybody
 * - roaming: nobody is assigned a time; the hosts walk between the tables, and attendees stay where they were put
 *   (or walk too, when "openTables" is true)
 *
 * The ways of grouping:
 * - size: groups of about "size", and a person is not put with someone they have already met when there is a choice
 * - interest: the same, with the groups first made from the people who share the most interests
 * - pairs: every person meets every other person once (the circle method); a person left over sits out a round
 * - manual: the groups are given by the host, one list of groups for each round
 *
 * @class Calendars_Program
 */
class Calendars_Program
{
	const TYPE = 'Calendars/program';
	const SCHEDULE = 'Calendars/schedule';
	/** The relation of a program stream to its event */
	const RELATION = 'Calendars/event/program';
	/** The relation of a table (a Media/webrtc room) to the program stream. Its weight is the number of the table */
	const TABLE_RELATION = 'Calendars/program/table';
	/** The Users contact label that two people who both marked "yes" are put in, for each other */
	const MATCHES = 'Calendars/matches';

	const READY = 'ready';
	const RUNNING = 'running';
	const ENDED = 'ended';

	/**
	 * The defaults of a plan. Booleans are off unless the plan turns them on.
	 * @property $defaults
	 * @static
	 * @type {array}
	 */
	static $defaults = array(
		'preset' => 'breakout',
		'mode' => 'forced',           // forced, invite or roaming
		'grouping' => 'size',         // size, interest, pairs or manual
		'size' => 4,                  // people at a table
		'rounds' => 1,                // 0 with pairs means that everybody meets everybody
		'seconds' => 600,             // length of a round. 0 is for roaming, which has no end
		'countdown' => 30,            // seconds of warning before each move
		'gap' => 0,                   // seconds in the main room between two rounds. 0 moves from table to table
		'stayAtEnd' => false,         // true leaves people at their tables after the last round, instead of the main room
		'allowRepeats' => false,      // true puts people together again even when they could meet others
		'includeHosts' => false,      // true moves the people who run the event as well, and counts them in the groups
		'openTables' => false,        // true lets every attendee walk into every table
		'roster' => 'joined'          // joined: the people who have joined online. going: everybody who is going and not in person
	);

	/**
	 * Whether a person may start, change and end the program of an event: whoever runs the event, which includes the
	 * labels that Calendars.events.staffAccess gives manage access to (staff, organizers and matchmakers)
	 * @method canManage
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {boolean}
	 */
	static function canManage($event, $userId)
	{
		if (!$userId) {
			return false;
		}
		if (Calendars_Online::isHost($event, $userId)) {
			return true;
		}
		$asUser = Streams_Stream::fetch($userId, $event->publisherId, $event->name);
		return $asUser ? (bool)$asUser->testAdminLevel('manage') : false;
	}

	/**
	 * The last part of an event's stream name, which the program and schedule streams use as well
	 * @method suffix
	 * @static
	 * @param {Streams_Stream} $event
	 * @return {string}
	 */
	static function suffix($event)
	{
		return substr($event->name, strlen('Calendars/event/'));
	}

	/**
	 * The program stream of an event
	 * @method stream
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {boolean} [$create=false] Make it when there is none
	 * @return {Streams_Stream|null}
	 */
	static function stream($event, $create = false)
	{
		$name = self::TYPE . '/' . self::suffix($event);
		$stream = Streams_Stream::fetch(null, $event->publisherId, $name);
		if ($stream or !$create) {
			return $stream;
		}
		$stream = Streams_Stream::fetchOrCreate($event->publisherId, $event->publisherId, $name, array(
			'type' => self::TYPE,
			'skipAccess' => true,
			'fields' => array('title' => (string)$event->title)
		));
		$stream->relateTo($event, self::RELATION, null, array('skipAccess' => true));
		return $stream;
	}

	/**
	 * A person's schedule stream for an event, published by the person
	 * @method schedule
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @param {boolean} [$create=false]
	 * @return {Streams_Stream|null}
	 */
	static function schedule($event, $userId, $create = false)
	{
		$name = self::SCHEDULE . '/' . self::suffix($event);
		$stream = Streams_Stream::fetch(null, $userId, $name);
		if ($stream or !$create) {
			return $stream;
		}
		return Streams_Stream::fetchOrCreate($userId, $userId, $name, array(
			'type' => self::SCHEDULE,
			'skipAccess' => true,
			'fields' => array('title' => (string)$event->title)
		));
	}

	/**
	 * What a schedule stream holds: "r" the rounds ({index: {t: table, p: [partners]}}), "m" the marks
	 * ({partnerId: 1 or 0})
	 * @method scheduleData
	 * @static
	 * @param {Streams_Stream|null} $schedule
	 * @return {array} The keys "r" and "m"
	 */
	static function scheduleData($schedule)
	{
		$data = ($schedule and $schedule->content) ? json_decode($schedule->content, true) : array();
		$data = is_array($data) ? $data : array();
		$data += array('r' => array(), 'm' => array());
		foreach (array('r', 'm') as $key) {
			if (!is_array($data[$key])) {
				$data[$key] = array();
			}
		}
		return $data;
	}

	protected static function saveSchedule($schedule, $data)
	{
		$json = Q::json_encode(array('r' => (object)$data['r'], 'm' => (object)$data['m']));
		if (strlen($json) > 4095) {
			throw new Calendars_Exception_Program(array(
				'reason' => 'tooBig',
				'message' => 'The schedule would be too long: use fewer rounds'
			));
		}
		$schedule->content = $json;
		$schedule->save();
	}

	/**
	 * Check the options of a plan and fill in what they leave out, from the preset and then the defaults
	 * @method plan
	 * @static
	 * @param {array} $options Any of the keys of Calendars_Program::$defaults, and "preset" naming the set of defaults
	 *  (breakout, speedDating or roaming, or one that Calendars.program.presets adds)
	 * @return {array} The plan
	 * @throws {Q_Exception_WrongValue}
	 */
	static function plan($options = array())
	{
		$presets = (array)Q_Config::get('Calendars', 'program', 'presets', array());
		$preset = isset($options['preset']) ? (string)$options['preset'] : self::$defaults['preset'];
		if (!isset($presets[$preset])) {
			throw new Q_Exception_WrongValue(array(
				'field' => 'preset', 'range' => implode(', ', array_keys($presets))
			));
		}
		$plan = array_merge(self::$defaults, (array)$presets[$preset], array_intersect_key($options, self::$defaults));
		$plan['preset'] = $preset;
		foreach (array('mode' => array('forced', 'invite', 'roaming'),
			'grouping' => array('size', 'interest', 'pairs', 'manual'),
			'roster' => array('joined', 'going')) as $field => $allowed) {
			if (!in_array($plan[$field], $allowed, true)) {
				throw new Q_Exception_WrongValue(array('field' => $field, 'range' => implode(', ', $allowed)));
			}
		}
		$maxRounds = (int)Q_Config::get('Calendars', 'program', 'maxRounds', 30);
		$ranges = array(
			'size' => array(1, 50), 'rounds' => array(0, $maxRounds), 'seconds' => array(0, 14400),
			'countdown' => array(0, 600), 'gap' => array(0, 600)
		);
		foreach ($ranges as $field => $range) {
			if (!is_numeric($plan[$field]) or $plan[$field] < $range[0] or $plan[$field] > $range[1]) {
				throw new Q_Exception_WrongValue(array('field' => $field, 'range' => $range[0] . ' to ' . $range[1]));
			}
			$plan[$field] = (int)$plan[$field];
		}
		foreach (array('stayAtEnd', 'allowRepeats', 'includeHosts', 'openTables') as $field) {
			$plan[$field] = !empty($plan[$field]);
		}
		if ($plan['mode'] === 'roaming') {
			$plan['rounds'] = 1;
			$plan['seconds'] = 0;
			$plan['countdown'] = 0;
			$plan['gap'] = 0;
		} elseif ($plan['seconds'] < 1) {
			throw new Q_Exception_WrongValue(array('field' => 'seconds', 'range' => '1 to 14400, unless the mode is roaming'));
		}
		if ($plan['grouping'] === 'pairs') {
			$plan['size'] = 2;
		}
		if ($plan['mode'] !== 'roaming' and $plan['countdown'] >= $plan['seconds']) {
			$plan['countdown'] = max(0, $plan['seconds'] - 1);
		}
		return $plan;
	}

	/**
	 * Everybody meets everybody once: the circle method. One person stays put and the others go around, so with
	 * 2k people there are 2k-1 rounds, and with an odd number someone sits out each round.
	 * @method circle
	 * @static
	 * @param {array} $ids
	 * @param {integer} [$rounds=0] How many rounds to make. 0 or too many makes them all
	 * @return {array} A list of rounds. Each is array("groups" => list of pairs, "out" => list of people who sit out)
	 */
	static function circle($ids, $rounds = 0)
	{
		$ids = array_values($ids);
		if (count($ids) < 2) {
			return array();
		}
		if (count($ids) % 2) {
			$ids[] = null;
		}
		$n = count($ids);
		$all = $n - 1;
		$rounds = ($rounds > 0 and $rounds < $all) ? $rounds : $all;
		$result = array();
		for ($r = 0; $r < $rounds; ++$r) {
			$groups = array();
			$out = array();
			for ($i = 0; $i < $n / 2; ++$i) {
				$a = $ids[$i];
				$b = $ids[$n - 1 - $i];
				if ($a === null or $b === null) {
					$out[] = $a === null ? $b : $a;
				} else {
					$groups[] = array($a, $b);
				}
			}
			$result[] = compact('groups', 'out');
			// the first stays, the others turn by one place
			$last = array_pop($ids);
			array_splice($ids, 1, 0, array($last));
		}
		return $result;
	}

	/**
	 * Divide people into groups of about the same size, putting each person where they know the fewest of the people
	 * already there.
	 * @method deal
	 * @static
	 * @param {array} $ids
	 * @param {integer} $size The size to aim for. The groups are no larger than this, and none is smaller by more than one person
	 * @param {array} [$met=array()] Map of userId => map of the userIds met before => true
	 * @param {array} [$interests=null] Map of userId => map of interest => true. When given, people who share interests are
	 *  preferred, as much as people they have not met are
	 * @return {array} A list of groups, each a list of userIds
	 */
	static function deal($ids, $size, $met = array(), $interests = null)
	{
		$ids = array_values($ids);
		$n = count($ids);
		if ($n === 0) {
			return array();
		}
		$size = max(1, (int)$size);
		$k = (int)ceil($n / $size);
		$capacity = array();
		for ($g = 0; $g < $k; ++$g) {
			$capacity[$g] = intdiv($n, $k) + ($g < $n % $k ? 1 : 0);
		}
		$groups = array_fill(0, $k, array());
		if ($interests !== null) {
			// the person with the most interests starts each group, and the group fills with those who share the most
			$order = $ids;
			usort($order, function ($a, $b) use ($interests) {
				return count(isset($interests[$b]) ? $interests[$b] : array()) - count(isset($interests[$a]) ? $interests[$a] : array());
			});
			$placed = array();
			for ($g = 0; $g < $k; ++$g) {
				$seed = null;
				foreach ($order as $id) {
					if (!isset($placed[$id])) {
						$seed = $id;
						break;
					}
				}
				if ($seed === null) {
					break;
				}
				$groups[$g][] = $seed;
				$placed[$seed] = true;
				$shared = isset($interests[$seed]) ? $interests[$seed] : array();
				while (count($groups[$g]) < $capacity[$g]) {
					$best = null;
					$bestScore = null;
					foreach ($order as $id) {
						if (isset($placed[$id])) {
							continue;
						}
						$score = count(array_intersect_key(isset($interests[$id]) ? $interests[$id] : array(), $shared));
						foreach ($groups[$g] as $other) {
							if (isset($met[$id][$other])) {
								$score -= 100;
							}
						}
						if ($bestScore === null or $score > $bestScore) {
							$best = $id;
							$bestScore = $score;
						}
					}
					if ($best === null) {
						break;
					}
					$groups[$g][] = $best;
					$placed[$best] = true;
					foreach ((isset($interests[$best]) ? $interests[$best] : array()) as $interest => $yes) {
						$shared[$interest] = true;
					}
				}
			}
			return array_values(array_filter($groups));
		}
		// a greedy placement from a random order, a number of times, keeping the one with the fewest people put with someone they met
		$tries = $met ? 24 : 1;
		$bestGroups = null;
		$bestRepeats = null;
		for ($t = 0; $t < $tries; ++$t) {
			shuffle($ids);
			$groups = array_fill(0, $k, array());
			$repeats = 0;
			foreach ($ids as $id) {
				$best = null;
				$bestScore = null;
				for ($g = 0; $g < $k; ++$g) {
					if (count($groups[$g]) >= $capacity[$g]) {
						continue;
					}
					$score = 0;
					foreach ($groups[$g] as $other) {
						if (isset($met[$id][$other])) {
							++$score;
						}
					}
					if ($bestScore === null or $score < $bestScore) {
						$best = $g;
						$bestScore = $score;
					}
				}
				$groups[$best][] = $id;
				$repeats += $bestScore;
			}
			if ($bestRepeats === null or $repeats < $bestRepeats) {
				$bestGroups = $groups;
				$bestRepeats = $repeats;
			}
			if ($bestRepeats === 0) {
				break;
			}
		}
		return array_values(array_filter($bestGroups));
	}

	/**
	 * The groups for every round of a plan
	 * @method groups
	 * @static
	 * @param {array} $ids The people
	 * @param {array} $plan See Calendars_Program::plan
	 * @param {integer} $count How many rounds
	 * @param {array} [$interests=null] userId => interests, for the interest grouping
	 * @param {array} [$met=array()] Who has met whom already, which grows as the rounds are made
	 * @param {array} [$sizes=array()] The size of the group in each round, where it is not the plan's
	 * @return {array} A list of rounds, each array("groups" => ..., "out" => ...)
	 */
	static function groups($ids, $plan, $count, $interests = null, $met = array(), $sizes = array())
	{
		if ($plan['grouping'] === 'pairs') {
			return self::circle($ids, $count);
		}
		$rounds = array();
		for ($i = 0; $i < $count; ++$i) {
			$size = isset($sizes[$i]) ? (int)$sizes[$i] : $plan['size'];
			$groups = self::deal($ids, $size, $plan['allowRepeats'] ? array() : $met,
				$plan['grouping'] === 'interest' ? $interests : null);
			foreach ($groups as $group) {
				foreach ($group as $a) {
					foreach ($group as $b) {
						if ($a !== $b) {
							$met[$a][$b] = true;
						}
					}
				}
			}
			$rounds[] = array('groups' => $groups, 'out' => array());
		}
		return $rounds;
	}

	/**
	 * The timeline of a plan
	 * @method timeline
	 * @static
	 * @param {array} $plan
	 * @param {integer} $startedAt
	 * @param {integer} $count How many rounds
	 * @param {array} [$perRound=array()] For a round, array("seconds" => ..., "title" => ..., "size" => ...) to override the plan
	 * @return {array} A list of array("startsAt", "endsAt" (null if the round has no end), "countdown", "title", "size")
	 */
	static function timeline($plan, $startedAt, $count, $perRound = array())
	{
		$timeline = array();
		$at = $startedAt + $plan['countdown'];
		for ($i = 0; $i < $count; ++$i) {
			$spec = isset($perRound[$i]) ? (array)$perRound[$i] : array();
			$seconds = isset($spec['seconds']) ? max(1, (int)$spec['seconds']) : $plan['seconds'];
			$entry = array(
				'startsAt' => $at,
				'endsAt' => $seconds ? $at + $seconds : null,
				'countdown' => $plan['countdown'],
				'title' => isset($spec['title']) ? mb_substr(trim(strip_tags((string)$spec['title'])), 0, 60) : '',
				'size' => isset($spec['size']) ? (int)$spec['size'] : $plan['size']
			);
			$timeline[] = $entry;
			$at = $entry['endsAt'] ? $entry['endsAt'] + $plan['gap'] : $at;
		}
		return $timeline;
	}

	/**
	 * Where a timeline is at a moment
	 * @method phase
	 * @static
	 * @param {array} $timeline
	 * @param {integer} $now
	 * @return {array} "phase" is "before" (the first round has not started), "round", "gap" (in the main room between rounds) or
	 *  "over", and "index" is the round the phase is about
	 */
	static function phase($timeline, $now)
	{
		if (!$timeline) {
			return array('phase' => 'over', 'index' => -1);
		}
		if ($now < $timeline[0]['startsAt']) {
			return array('phase' => 'before', 'index' => 0);
		}
		foreach ($timeline as $i => $round) {
			if ($now >= $round['startsAt'] and ($round['endsAt'] === null or $now < $round['endsAt'])) {
				return array('phase' => 'round', 'index' => $i);
			}
			$next = isset($timeline[$i + 1]) ? $timeline[$i + 1]['startsAt'] : null;
			if ($round['endsAt'] !== null and $now >= $round['endsAt'] and $next !== null and $now < $next) {
				return array('phase' => 'gap', 'index' => $i);
			}
		}
		return array('phase' => 'over', 'index' => count($timeline) - 1);
	}

	/**
	 * What the program holds in its content: "t" the timeline, "c" the number of people at each table in each round
	 * @method content
	 * @static
	 * @param {Streams_Stream} $program
	 * @return {array}
	 */
	static function content($program)
	{
		$data = $program->content ? json_decode($program->content, true) : array();
		$data = is_array($data) ? $data : array();
		return $data + array('t' => array(), 'c' => array());
	}

	protected static function saveContent($program, $data)
	{
		$json = Q::json_encode($data);
		if (strlen($json) > 4095) {
			throw new Calendars_Exception_Program(array(
				'reason' => 'tooBig',
				'message' => 'The program would be too long: use fewer rounds or tables'
			));
		}
		$program->content = $json;
	}

	/**
	 * The tables of a program, in order
	 * @method tables
	 * @static
	 * @param {Streams_Stream} $program
	 * @return {array} A list of array("n", "title", "publisherId", "streamName")
	 */
	static function tables($program)
	{
		$relations = Streams_RelatedTo::select()->where(array(
			'toPublisherId' => $program->publisherId,
			'toStreamName' => $program->name,
			'type' => self::TABLE_RELATION
		))->orderBy('weight')->ignoreCache()->fetchDbRows();
		$tables = array();
		foreach ($relations as $relation) {
			$room = Streams_Stream::fetch(null, $relation->fromPublisherId, $relation->fromStreamName);
			if (!$room) {
				continue;
			}
			$tables[] = array(
				'n' => (int)$relation->weight,
				'title' => (string)$room->title,
				'publisherId' => $room->publisherId,
				'streamName' => $room->name
			);
		}
		return $tables;
	}

	/**
	 * The people to put in rounds
	 * @method roster
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {array} $plan
	 * @return {array} User ids, sorted
	 */
	static function roster($event, $plan)
	{
		$participants = Streams_Participant::select()->where(array(
			'publisherId' => $event->publisherId,
			'streamName' => $event->name,
			'state' => 'participating'
		))->ignoreCache()->fetchDbRows();
		$ids = array();
		foreach ($participants as $p) {
			if ($p->getExtra('going') !== 'yes') {
				continue;
			}
			if ($plan['roster'] === 'joined') {
				if (!$p->getExtra(Calendars_Online::JOINED)) {
					continue;
				}
			} elseif ($p->getExtra(Calendars_Online::ATTEND) === Calendars_Online::IN_PERSON) {
				continue;
			}
			if (!$plan['includeHosts'] and Calendars_Online::isHost($event, $p->userId)) {
				continue;
			}
			$ids[] = $p->userId;
		}
		sort($ids);
		return $ids;
	}

	/**
	 * Who each person has met, from their schedules, so that a plan made later does not put them together again
	 * @method met
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {array} $ids
	 * @param {integer} $beforeIndex Only the rounds before this one count
	 * @return {array}
	 */
	protected static function met($event, $ids, $beforeIndex)
	{
		$met = array();
		foreach ($ids as $id) {
			$data = self::scheduleData(self::schedule($event, $id));
			foreach ($data['r'] as $index => $entry) {
				if ((int)$index < $beforeIndex) {
					foreach ((array)Q::ifset($entry, 'p', array()) as $partner) {
						$met[$id][$partner] = true;
					}
				}
			}
		}
		return $met;
	}

	protected static function interestsOf($ids)
	{
		// the interests of a person are the streams related to their Streams/user/interests category
		$interests = array();
		foreach ($ids as $id) {
			$interests[$id] = array();
			$relations = Streams_RelatedTo::select()->where(array(
				'toPublisherId' => $id,
				'toStreamName' => 'Streams/user/interests',
				'type' => 'Streams/interests'
			))->ignoreCache()->fetchDbRows();
			foreach ($relations as $relation) {
				$interests[$id][$relation->fromPublisherId . "\t" . $relation->fromStreamName] = true;
			}
		}
		return $interests;
	}

	protected static function tableTitle($n)
	{
		return str_replace('{n}', $n, (string)Q_Config::get('Calendars', 'program', 'tableTitle', 'Table {n}'));
	}

	/**
	 * Make the rooms that are missing, so that there are $count tables, and let people in
	 * @method makeTables
	 * @static
	 * @protected
	 * @param {Streams_Stream} $program
	 * @param {Streams_Stream} $event
	 * @param {integer} $count
	 * @param {array} $titles Table number => title
	 * @param {integer} $endsAt
	 * @return {array} The tables, as Calendars_Program::tables gives them
	 */
	protected static function makeTables($program, $event, $count, $titles, $endsAt)
	{
		$tables = self::tables($program);
		$have = count($tables);
		for ($n = $have + 1; $n <= $count; ++$n) {
			$title = isset($titles[$n]) ? $titles[$n] : self::tableTitle($n);
			$result = Media_WebRTC::scheduleOrUpdateRoomStream(null, null, array(
				'accessType' => 'trusted',
				'topic' => $title,
				'startTimeTs' => time() * 1000,
				'endTimeTs' => ($endsAt + 1800) * 1000,
				'timeZoneString' => (string)$event->getAttribute('timezoneName'),
				'scheduleLivestream' => false
			));
			$room = Q::ifset($result, 'webrtcStream', null);
			if (!$room) {
				throw new Calendars_Exception_Program(array(
					'reason' => 'noRooms', 'message' => 'This server cannot make rooms'
				));
			}
			$room->relateTo($program, self::TABLE_RELATION, null, array('skipAccess' => true, 'weight' => $n));
		}
		// rooms of an earlier run are used again, with the titles of this one
		$tables = array_slice(self::tables($program), 0, $count);
		foreach ($tables as $i => $table) {
			$title = isset($titles[$table['n']]) ? $titles[$table['n']] : self::tableTitle($table['n']);
			if ($table['title'] !== $title) {
				$room = Streams_Stream::fetch(null, $table['publisherId'], $table['streamName']);
				if ($room) {
					$room->title = $title;
					$room->save();
					$tables[$i]['title'] = $title;
				}
			}
		}
		return $tables;
	}

	/**
	 * How many tables the rounds of a program use: the most that any round has
	 * @method tablesInUse
	 * @static
	 * @protected
	 */
	protected static function tablesInUse($content)
	{
		$most = 0;
		foreach ((array)$content['c'] as $row) {
			$most = max($most, count((array)$row));
		}
		return $most;
	}

	/**
	 * Put the assignments of the rounds from an index on into the schedules of the people, let them into their tables,
	 * and say how many sit at each table. Marks and the rounds before the index are kept.
	 * @method apply
	 * @static
	 * @protected
	 */
	protected static function apply($event, $program, $assignments, $fromIndex, $tables, $plan, $hostIds)
	{
		$byNumber = array();
		foreach ($tables as $table) {
			$byNumber[$table['n']] = $table;
		}
		$perPerson = array();
		$counts = array();
		foreach ($assignments as $offset => $round) {
			$index = $fromIndex + $offset;
			$counts[$index] = array();
			foreach ($round['groups'] as $g => $group) {
				$counts[$index][$g] = count($group);
				foreach ($group as $userId) {
					$perPerson[$userId][$index] = array(
						't' => $g + 1,
						'p' => array_values(array_diff($group, array($userId)))
					);
				}
			}
		}
		// the people who were in the plan and are not any more lose the rounds that are replaced
		foreach (Streams_Participant::select()->where(array(
			'publisherId' => $program->publisherId,
			'streamName' => $program->name,
			'state' => 'participating'
		))->ignoreCache()->fetchDbRows() as $participant) {
			if (isset($perPerson[$participant->userId])) {
				continue;
			}
			$gone = self::schedule($event, $participant->userId);
			if (!$gone) {
				continue;
			}
			$data = self::scheduleData($gone);
			$changed = false;
			foreach (array_keys($data['r']) as $index) {
				if ((int)$index >= $fromIndex) {
					unset($data['r'][$index]);
					$changed = true;
				}
			}
			if ($changed) {
				self::saveSchedule($gone, $data);
			}
		}
		$people = array_keys($perPerson);
		foreach ($people as $userId) {
			$schedule = self::schedule($event, $userId, true);
			$data = self::scheduleData($schedule);
			foreach (array_keys($data['r']) as $index) {
				if ((int)$index >= $fromIndex) {
					unset($data['r'][$index]);
				}
			}
			foreach ($perPerson[$userId] as $index => $entry) {
				$data['r'][$index] = $entry;
				$room = Streams_Stream::fetch(null, $byNumber[$entry['t']]['publisherId'], $byNumber[$entry['t']]['streamName']);
				if ($room) {
					Calendars_Online::admit($room, $userId, false);
				}
			}
			self::saveSchedule($schedule, $data);
		}
		foreach ($hostIds as $hostId) {
			foreach ($tables as $table) {
				$room = Streams_Stream::fetch(null, $table['publisherId'], $table['streamName']);
				if ($room) {
					Calendars_Online::admit($room, $hostId, true);
				}
			}
		}
		if (!empty($plan['openTables'])) {
			foreach ($people as $userId) {
				foreach ($tables as $table) {
					$room = Streams_Stream::fetch(null, $table['publisherId'], $table['streamName']);
					if ($room) {
						Calendars_Online::admit($room, $userId, false);
					}
				}
			}
		}
		return $counts;
	}

	/**
	 * The people who run an event and take part in the room, who are let into every table
	 * @method hostIds
	 * @static
	 * @protected
	 */
	protected static function hostIds($event, $extra)
	{
		return array_values(array_unique(array_merge(array($event->publisherId), Calendars_Deal::staff($event), (array)$extra)));
	}

	/**
	 * Take the rounds of an earlier run out of the schedules of the people who took part in it. Their marks stay, so that
	 * a match made then is still a match.
	 * @method clearRounds
	 * @static
	 * @protected
	 */
	protected static function clearRounds($event, $program)
	{
		foreach (Streams_Participant::select()->where(array(
			'publisherId' => $program->publisherId,
			'streamName' => $program->name,
			'state' => 'participating'
		))->ignoreCache()->fetchDbRows() as $p) {
			$schedule = self::schedule($event, $p->userId);
			if (!$schedule) {
				continue;
			}
			$data = self::scheduleData($schedule);
			if ($data['r']) {
				$data['r'] = array();
				self::saveSchedule($schedule, $data);
			}
		}
	}

	/**
	 * Start a program: group the people, make the tables, let people in, and announce the timeline. The person who starts it
	 * must be logged in, because the tables are rooms that they publish.
	 * @method start
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $hostId The logged-in person who starts it
	 * @param {array} [$options] The plan (see Calendars_Program::plan), and also:
	 * @param {array} [$options.perRound] For a round, array("seconds", "title", "size")
	 * @param {array} [$options.assignments] For "manual" grouping: a list with one entry for each round, each a list of
	 *  array("title" => ..., "userIds" => [...])
	 * @param {integer} [$options.seed] Makes the grouping repeatable, for tests
	 * @param {integer} [$now] For tests
	 * @return {array} The status for the host, as Calendars_Program::status gives it
	 * @throws {Users_Exception_NotAuthorized}
	 * @throws {Calendars_Exception_Program} If the event has no rooms, it is running already, or there is nobody to group
	 */
	static function start($event, $hostId, $options = array(), $now = null)
	{
		$now = $now ?: time();
		if (!self::canManage($event, $hostId)) {
			throw new Users_Exception_NotAuthorized();
		}
		if (!Calendars_Online::roomsAvailable() or Calendars_Online::url($event)) {
			throw new Calendars_Exception_Program(array(
				'reason' => 'noRooms',
				'message' => 'Rounds need an event with a room of its own, not a link to a meeting held elsewhere'
			));
		}
		$plan = self::plan($options);
		$program = self::stream($event, true);
		if ($program->getAttribute('state') === self::RUNNING) {
			$timeline = self::content($program)['t'];
			$phase = self::phase($timeline, $now);
			if ($phase['phase'] !== 'over') {
				throw new Calendars_Exception_Program(array(
					'reason' => 'running', 'message' => 'A program is running already. End it first'
				));
			}
		}
		if (isset($options['seed'])) {
			mt_srand((int)$options['seed']);
		}
		$perRound = (array)Q::ifset($options, 'perRound', array());
		$manual = (array)Q::ifset($options, 'assignments', array());
		if ($plan['grouping'] === 'manual') {
			$ids = array();
			$rounds = array();
			foreach ($manual as $groups) {
				$round = array('groups' => array(), 'out' => array());
				foreach ((array)$groups as $group) {
					$round['groups'][] = array_values(array_unique((array)Q::ifset($group, 'userIds', array())));
				}
				$rounds[] = $round;
			}
			$count = count($rounds);
			if (!$count) {
				throw new Calendars_Exception_Program(array(
					'reason' => 'nobody', 'message' => 'Say who sits where in each round'
				));
			}
		} else {
			$ids = self::roster($event, $plan);
			$max = (int)Q_Config::get('Calendars', 'program', 'maxPeople', 400);
			if (count($ids) > $max) {
				throw new Calendars_Exception_Program(array(
					'reason' => 'tooMany', 'message' => "A program takes up to $max people"
				));
			}
			if (count($ids) < 2) {
				throw new Calendars_Exception_Program(array(
					'reason' => 'nobody', 'message' => 'There are not enough people in the room to make groups'
				));
			}
			$count = $plan['rounds'];
			if ($plan['grouping'] === 'pairs') {
				$count = self::circle($ids, $plan['rounds']) ? count(self::circle($ids, $plan['rounds'])) : 0;
			}
			$sizes = array();
			foreach ($perRound as $i => $spec) {
				if (!empty($spec['size'])) {
					$sizes[(int)$i] = (int)$spec['size'];
				}
			}
			$interests = $plan['grouping'] === 'interest' ? self::interestsOf($ids) : null;
			$rounds = self::groups($ids, $plan, $count, $interests, array(), $sizes);
		}
		$timeline = self::timeline($plan, $now, $count, $perRound);
		$tableCount = 0;
		$titles = array();
		foreach ($rounds as $r => $round) {
			$tableCount = max($tableCount, count($round['groups']));
			if ($plan['grouping'] === 'manual' and $r === 0) {
				foreach ((array)$manual[0] as $g => $group) {
					if (!empty($group['title'])) {
						$titles[$g + 1] = mb_substr(trim(strip_tags((string)$group['title'])), 0, 60);
					}
				}
			}
		}
		$endsAt = $plan['mode'] === 'roaming' ? $now + 14400 : (int)end($timeline)['endsAt'];
		$main = Calendars_Online::ensureRoom($event, $hostId);
		if (!$main) {
			throw new Calendars_Exception_Program(array(
				'reason' => 'noRooms', 'message' => 'The room of the event could not be opened'
			));
		}
		$tables = self::makeTables($program, $event, $tableCount, $titles, $endsAt);
		self::clearRounds($event, $program);
		$counts = self::apply($event, $program, $rounds, 0, $tables, $plan, self::hostIds($event, array($hostId)));
		$store = $plan;
		$program->setAttribute('plan', $store);
		$program->setAttribute('state', self::RUNNING);
		$program->setAttribute('startedAt', $now);
		$program->setAttribute('main', array('publisherId' => $main->publisherId, 'streamName' => $main->name));
		self::saveContent($program, array('t' => $timeline, 'c' => $counts));
		$program->save();
		// everybody who takes part follows the stream, to hear its messages as they happen
		$people = $ids;
		foreach ($rounds as $round) {
			foreach ($round['groups'] as $group) {
				$people = array_merge($people, $group);
			}
		}
		foreach (array_unique(array_merge($people, self::hostIds($event, array($hostId)))) as $userId) {
			try {
				$program->join(array('userId' => $userId, 'skipAccess' => true, 'noVisit' => true));
			} catch (Exception $e) {
				Q::log('Calendars_Program::start: ' . $e->getMessage());
			}
		}
		$program->post($hostId, array(
			'type' => 'Calendars/program/started',
			'instructions' => array('startedAt' => $now, 'timeline' => $timeline, 'mode' => $plan['mode'])
		), true);
		return self::status($event, $hostId, $now);
	}

	/**
	 * End the program. People who are at their tables go back to the main room, unless the plan said to stay.
	 * @method end
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $hostId
	 * @param {integer} [$now] For tests
	 * @return {array} The status for the host
	 */
	static function end($event, $hostId, $now = null)
	{
		$now = $now ?: time();
		if (!self::canManage($event, $hostId)) {
			throw new Users_Exception_NotAuthorized();
		}
		$program = self::stream($event);
		if (!$program or $program->getAttribute('state') !== self::RUNNING) {
			throw new Calendars_Exception_Program(array('reason' => 'notRunning', 'message' => 'No program is running'));
		}
		$program->setAttribute('state', self::ENDED);
		$program->setAttribute('endedAt', $now);
		$program->save();
		$program->post($hostId, array(
			'type' => 'Calendars/program/ended',
			'instructions' => array('endedAt' => $now)
		), true);
		return self::status($event, $hostId, $now);
	}

	/**
	 * Make the round that is running longer or shorter, which moves every later round by the same time. A round cannot be
	 * made shorter than what has passed of it, and a skip is a change by the time that is left.
	 * @method adjust
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $hostId
	 * @param {integer} $seconds Positive to extend, negative to shorten
	 * @param {integer} [$now] For tests
	 * @return {array} The status for the host
	 */
	static function adjust($event, $hostId, $seconds, $now = null)
	{
		$now = $now ?: time();
		if (!self::canManage($event, $hostId)) {
			throw new Users_Exception_NotAuthorized();
		}
		$program = self::stream($event);
		if (!$program or $program->getAttribute('state') !== self::RUNNING) {
			throw new Calendars_Exception_Program(array('reason' => 'notRunning', 'message' => 'No program is running'));
		}
		$data = self::content($program);
		$timeline = $data['t'];
		$phase = self::phase($timeline, $now);
		if ($phase['phase'] === 'over') {
			throw new Calendars_Exception_Program(array('reason' => 'notRunning', 'message' => 'The rounds are over'));
		}
		$i = $phase['index'];
		if ($timeline[$i]['endsAt'] === null) {
			throw new Calendars_Exception_Program(array('reason' => 'noEnd', 'message' => 'This round has no end to move'));
		}
		$seconds = (int)$seconds;
		if ($phase['phase'] === 'round') {
			// the round keeps at least a second from now
			$seconds = max($seconds, $now + 1 - $timeline[$i]['endsAt']);
		} elseif ($phase['phase'] === 'before') {
			$seconds = max($seconds, $now + 1 - $timeline[$i]['startsAt']);
		}
		$from = $phase['phase'] === 'before' ? $i : $i;
		for ($j = $from; $j < count($timeline); ++$j) {
			if ($j > $from or $phase['phase'] === 'before') {
				$timeline[$j]['startsAt'] += $seconds;
			}
			$timeline[$j]['endsAt'] += $seconds;
		}
		$data['t'] = $timeline;
		self::saveContent($program, $data);
		$program->save();
		$program->post($hostId, array(
			'type' => 'Calendars/program/retimed',
			'instructions' => array('timeline' => $timeline, 'seconds' => $seconds)
		), true);
		return self::status($event, $hostId, $now);
	}

	/**
	 * Group again the rounds that have not started, with the people who are in the room now: for people who came late, and people who
	 * left. Rounds that have started are kept as they were.
	 * @method replan
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $hostId
	 * @param {integer} [$now] For tests
	 * @return {array} The status for the host
	 */
	static function replan($event, $hostId, $now = null)
	{
		$now = $now ?: time();
		if (!self::canManage($event, $hostId)) {
			throw new Users_Exception_NotAuthorized();
		}
		$program = self::stream($event);
		if (!$program or $program->getAttribute('state') !== self::RUNNING) {
			throw new Calendars_Exception_Program(array('reason' => 'notRunning', 'message' => 'No program is running'));
		}
		$plan = self::plan((array)$program->getAttribute('plan'));
		if ($plan['grouping'] === 'manual') {
			throw new Calendars_Exception_Program(array('reason' => 'manual', 'message' => 'Rounds that were made by hand are changed by hand'));
		}
		$data = self::content($program);
		$timeline = $data['t'];
		$from = count($timeline);
		foreach ($timeline as $i => $round) {
			if ($round['startsAt'] > $now) {
				$from = $i;
				break;
			}
		}
		$ids = self::roster($event, $plan);
		if ($from >= count($timeline) or count($ids) < 2) {
			return self::status($event, $hostId, $now);
		}
		$count = count($timeline) - $from;
		$sizes = array();
		for ($i = 0; $i < $count; ++$i) {
			$sizes[$i] = $timeline[$from + $i]['size'];
		}
		$met = $plan['allowRepeats'] ? array() : self::met($event, $ids, $from);
		$interests = $plan['grouping'] === 'interest' ? self::interestsOf($ids) : null;
		$replan = $plan;
		if ($plan['grouping'] === 'pairs') {
			// the circle method starts again with the people who are here: meetings already had are not counted
			$rounds = self::circle($ids, $count);
		} else {
			$rounds = self::groups($ids, $replan, $count, $interests, $met, $sizes);
		}
		$tableCount = 0;
		foreach ($rounds as $round) {
			$tableCount = max($tableCount, count($round['groups']));
		}
		$last = end($timeline);
		$tables = self::makeTables($program, $event, $tableCount, array(), (int)$last['endsAt']);
		$counts = self::apply($event, $program, $rounds, $from, $tables, $plan, self::hostIds($event, array($hostId)));
		foreach ($counts as $index => $row) {
			$data['c'][$index] = $row;
		}
		self::saveContent($program, $data);
		$program->save();
		$people = $ids;
		foreach ($people as $userId) {
			try {
				$program->join(array('userId' => $userId, 'skipAccess' => true, 'noVisit' => true));
			} catch (Exception $e) {
				Q::log('Calendars_Program::replan: ' . $e->getMessage());
			}
		}
		$program->post($hostId, array(
			'type' => 'Calendars/program/planned',
			'instructions' => array('fromIndex' => $from)
		), true);
		return self::status($event, $hostId, $now);
	}

	/**
	 * Put one person at another table (or, with null, out of the groups) in a round that has not ended
	 * @method move
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $hostId
	 * @param {string} $userId Who to move
	 * @param {integer} $index The round
	 * @param {integer|null} $table The number of the table, or null to take them out of the round
	 * @param {integer} [$now] For tests
	 * @return {array} The status for the host
	 */
	static function move($event, $hostId, $userId, $index, $table, $now = null)
	{
		$now = $now ?: time();
		if (!self::canManage($event, $hostId)) {
			throw new Users_Exception_NotAuthorized();
		}
		$program = self::stream($event);
		if (!$program or $program->getAttribute('state') !== self::RUNNING) {
			throw new Calendars_Exception_Program(array('reason' => 'notRunning', 'message' => 'No program is running'));
		}
		$data = self::content($program);
		$index = (int)$index;
		if (!isset($data['t'][$index]) or ($data['t'][$index]['endsAt'] !== null and $data['t'][$index]['endsAt'] <= $now)) {
			throw new Q_Exception_WrongValue(array('field' => 'index', 'range' => 'a round that has not ended'));
		}
		$tables = self::tables($program);
		$room = null;
		foreach ($tables as $t) {
			if ($table !== null and $t['n'] === (int)$table) {
				$room = Streams_Stream::fetch(null, $t['publisherId'], $t['streamName']);
			}
		}
		if ($table !== null and !$room) {
			throw new Q_Exception_WrongValue(array('field' => 'table', 'range' => 'the number of a table of this program'));
		}
		// the person they leave and the people they join each have a changed list of partners
		$schedule = self::schedule($event, $userId, true);
		$mine = self::scheduleData($schedule);
		$old = isset($mine['r'][$index]) ? $mine['r'][$index] : null;
		if ($old) {
			foreach ($old['p'] as $partner) {
				$other = self::schedule($event, $partner, true);
				$theirs = self::scheduleData($other);
				if (isset($theirs['r'][$index])) {
					$theirs['r'][$index]['p'] = array_values(array_diff($theirs['r'][$index]['p'], array($userId)));
					self::saveSchedule($other, $theirs);
				}
			}
			$data['c'][$index][$old['t'] - 1] = max(0, (int)Q::ifset($data, 'c', $index, $old['t'] - 1, 1) - 1);
		}
		unset($mine['r'][$index]);
		if ($table !== null) {
			$partners = array();
			foreach (self::membersOf($event, $program, $index, (int)$table, $userId) as $partner) {
				$partners[] = $partner;
				$other = self::schedule($event, $partner, true);
				$theirs = self::scheduleData($other);
				if (isset($theirs['r'][$index]) and !in_array($userId, $theirs['r'][$index]['p'], true)) {
					$theirs['r'][$index]['p'][] = $userId;
					self::saveSchedule($other, $theirs);
				}
			}
			$mine['r'][$index] = array('t' => (int)$table, 'p' => $partners);
			Calendars_Online::admit($room, $userId, false);
			$data['c'][$index][(int)$table - 1] = (int)Q::ifset($data, 'c', $index, (int)$table - 1, 0) + 1;
		}
		self::saveSchedule($schedule, $mine);
		self::saveContent($program, $data);
		$program->save();
		$program->post($hostId, array(
			'type' => 'Calendars/program/planned',
			'instructions' => array('fromIndex' => $index)
		), true);
		return self::status($event, $hostId, $now);
	}

	/**
	 * The people at a table in a round, from the schedules of the people who take part
	 * @method membersOf
	 * @static
	 * @protected
	 */
	protected static function membersOf($event, $program, $index, $table, $exceptUserId)
	{
		$members = array();
		foreach (Streams_Participant::select()->where(array(
			'publisherId' => $program->publisherId,
			'streamName' => $program->name,
			'state' => 'participating'
		))->ignoreCache()->fetchDbRows() as $p) {
			if ($p->userId === $exceptUserId) {
				continue;
			}
			$data = self::scheduleData(self::schedule($event, $p->userId));
			if (isset($data['r'][$index]) and (int)$data['r'][$index]['t'] === $table) {
				$members[] = $p->userId;
			}
		}
		return $members;
	}

	/**
	 * Where a person stands in the program of an event
	 * @method status
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string|null} $userId
	 * @param {integer} [$now] For tests
	 * @return {array} The keys "exists", "state", "canManage", "now", and when it exists "plan", "timeline", "main", "phase",
	 *  "mine" (the rounds of this person: index, table, partners), and for people who run the event "tables" and "counts"
	 */
	static function status($event, $userId, $now = null)
	{
		$now = $now ?: time();
		$manage = self::canManage($event, $userId);
		$program = self::stream($event);
		$out = array('exists' => false, 'state' => null, 'canManage' => $manage, 'now' => $now);
		if (!$program or !$program->getAttribute('state')) {
			return $out;
		}
		$content = self::content($program);
		$plan = (array)$program->getAttribute('plan');
		$out['exists'] = true;
		$out['state'] = $program->getAttribute('state');
		$out['plan'] = $plan;
		$out['timeline'] = $content['t'];
		$out['main'] = $program->getAttribute('main');
		$out['phase'] = self::phase($content['t'], $now);
		$out['programName'] = $program->name;
		$out['startedAt'] = (int)$program->getAttribute('startedAt');
		$tables = array_slice(self::tables($program), 0, self::tablesInUse($content));
		$byNumber = array();
		foreach ($tables as $table) {
			$byNumber[$table['n']] = $table;
		}
		$out['mine'] = array();
		if ($userId) {
			$data = self::scheduleData(self::schedule($event, $userId));
			foreach ($data['r'] as $index => $entry) {
				$table = isset($byNumber[$entry['t']]) ? $byNumber[$entry['t']] : null;
				$out['mine'][] = array(
					'index' => (int)$index,
					'table' => $table,
					'partners' => self::people($userId, $entry['p']),
					'marks' => (object)array_intersect_key($data['m'], array_flip($entry['p']))
				);
			}
			usort($out['mine'], function ($a, $b) { return $a['index'] - $b['index']; });
		}
		if ($manage or !empty($plan['openTables'])) {
			$out['tables'] = $tables;
			$out['counts'] = $content['c'];
		}
		return $out;
	}

	/**
	 * Names for people
	 * @method people
	 * @static
	 * @protected
	 */
	protected static function people($asUserId, $ids)
	{
		$people = array();
		foreach ($ids as $id) {
			$name = '';
			try {
				$avatar = Streams_Avatar::fetch($asUserId, $id);
				$name = $avatar ? $avatar->displayName(array('short' => true), '') : '';
			} catch (Exception $e) {
			}
			$people[] = array('userId' => $id, 'name' => $name);
		}
		return $people;
	}

	/**
	 * Say yes or no to a person you sat with. Nobody sees a mark but the person who made it. When both say yes, each is put in
	 * the other's contacts under the label Calendars/matches, and the answer says so.
	 * @method mark
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId The person marking
	 * @param {string} $partnerId Who they sat with
	 * @param {boolean} $yes
	 * @param {integer} [$now] For tests
	 * @return {array} The keys "marked" and "match" (true when the other person said yes as well)
	 * @throws {Q_Exception_WrongValue} If they did not sit with that person in a round that has started
	 */
	static function mark($event, $userId, $partnerId, $yes, $now = null)
	{
		$now = $now ?: time();
		$program = self::stream($event);
		if (!$program) {
			throw new Calendars_Exception_Program(array('reason' => 'notRunning', 'message' => 'There is no program'));
		}
		$content = self::content($program);
		$schedule = self::schedule($event, $userId);
		$data = self::scheduleData($schedule);
		$sat = false;
		foreach ($data['r'] as $index => $entry) {
			if (in_array($partnerId, $entry['p'], true) and isset($content['t'][$index]) and $content['t'][$index]['startsAt'] <= $now) {
				$sat = true;
			}
		}
		if (!$sat) {
			throw new Q_Exception_WrongValue(array('field' => 'partnerId', 'range' => 'a person you sat with in a round that has started'));
		}
		$data['m'][$partnerId] = $yes ? 1 : 0;
		self::saveSchedule($schedule, $data);
		$match = $yes && self::isMatch($event, $userId, $partnerId);
		if ($match) {
			foreach (array(array($userId, $partnerId), array($partnerId, $userId)) as $pair) {
				try {
					Users_Contact::addContact($pair[0], self::MATCHES, $pair[1], '', null, true, true);
				} catch (Exception $e) {
					Q::log('Calendars_Program::mark: ' . $e->getMessage());
				}
			}
		}
		return array('marked' => (bool)$yes, 'match' => (bool)$match);
	}

	protected static function isMatch($event, $userId, $partnerId)
	{
		$mine = self::scheduleData(self::schedule($event, $userId));
		$theirs = self::scheduleData(self::schedule($event, $partnerId));
		return !empty($mine['m'][$partnerId]) and !empty($theirs['m'][$userId]);
	}

	/**
	 * The people a person and they both said yes to
	 * @method matches
	 * @static
	 * @param {Streams_Stream} $event
	 * @param {string} $userId
	 * @return {array} A list of array("userId", "name")
	 */
	static function matches($event, $userId)
	{
		$mine = self::scheduleData(self::schedule($event, $userId));
		$ids = array();
		foreach ($mine['m'] as $partnerId => $yes) {
			if ($yes and self::isMatch($event, $userId, $partnerId)) {
				$ids[] = (string)$partnerId;
			}
		}
		return self::people($userId, $ids);
	}
}
