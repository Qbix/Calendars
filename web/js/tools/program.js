/**
 * Calendars/program tool.
 * The rounds of an online event: breakout rooms, speed dating, and hosts who walk between groups. See Calendars_Program.
 *
 * For the people who run the event it starts, extends, skips, groups again and ends the rounds, and lists the tables with
 * a button to go to each one. For everybody else it says where they sit in each round, counts down to each move, and
 * moves them: in "forced" mode the client switches the person to their table when the countdown ends, in "invite" mode it
 * offers a button, and in "roaming" mode nobody is moved.
 *
 * It moves a person with the Media plugin's WebRTC.switchTo on the conference they are in (Q.Calendars.conference, which
 * the Calendars/join tool sets). A host who is livestreaming is moved the same way, and the livestream follows the room
 * switch, so a host can walk around a virtual crowd and the audience sees the camera come up to each group. A person who
 * is not in a conference is offered a button that starts one at their table.
 *
 * The countdown is drawn over the whole page, because the conference covers it.
 *
 * @module Calendars-program
 * @class Calendars/program
 */
(function (Q, $, window, undefined) {

var Streams = Q.Streams;
var Calendars = Q.Calendars;

/**
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId The event's publisher
 * @param {String} [options.streamName] The event's stream name, or
 * @param {String} [options.eventId] the last part of it
 * @param {Function} [options.switcher] Called with a table (publisherId, streamName, title) to move the person there, instead
 *  of the conference switching its room. For tests and for sites that move people in another way
 * @param {Q.Event} [options.onMove] Called with the table when the person is moved or offered a move
 * @param {Q.Event} [options.onChange] Called with the status after it changes
 */
Q.Tool.define("Calendars/program", function (options) {
	var tool = this;
	var state = tool.state;

	state.streamName = state.streamName || (state.eventId ? 'Calendars/event/' + state.eventId : null);
	if (!state.publisherId || !state.streamName) {
		throw new Q.Error("Calendars/program: needs publisherId and streamName or eventId");
	}
	state.eventId = state.streamName.split('/').pop();
	tool.offset = 0;
	tool.done = {};
	tool.moves = [];
	tool.form = {preset: 'breakout'};

	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('program', text) || {};
		tool.refresh();
		tool.listen();
		tool.ticker = setInterval(function () {
			tool.tick();
		}, 250);
	});
},

{
	publisherId: null,
	streamName: null,
	eventId: null,
	switcher: null,
	onMove: new Q.Event(),
	onChange: new Q.Event()
},

{
	/**
	 * Ask the server where things stand and draw it
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Calendars/program', ['program'], function (err, response) {
			var status = !err && response && response.slots && response.slots.program;
			if (status) {
				tool.apply(status);
			}
		}, {fields: {publisherId: state.publisherId, eventId: state.eventId}});
	},

	/**
	 * Hear the messages of the program stream, and ask again when one comes
	 * @method listen
	 */
	listen: function () {
		var tool = this;
		var state = tool.state;
		var again = Q.debounce(function () {
			tool.refresh();
		}, 150);
		var name = 'Calendars/program/' + state.eventId;
		var types = ['Calendars/program/started', 'Calendars/program/retimed', 'Calendars/program/planned', 'Calendars/program/ended'];
		Q.each(types, function (i, type) {
			Streams.Stream.onMessage(state.publisherId, name, type).set(function () {
				again();
			}, tool);
		});
		// the event stream says when somebody joins, which is when the roster of a new run changes
		Streams.Stream.onMessage(state.publisherId, state.streamName, 'Streams/joined').set(function () {
			if (tool.status && tool.status.canManage) {
				again();
			}
		}, tool);
	},

	/**
	 * Take in a status from the server
	 * @method apply
	 * @param {Object} status See Calendars_Program::status
	 */
	apply: function (status) {
		var tool = this;
		var was = tool.status;
		tool.offset = status.now * 1000 - Date.now();
		tool.status = status;
		tool.moves = tool.buildMoves(status);
		if (was && was.state === 'running' && status.state === 'ended' && !(status.plan || {}).stayAtEnd && tool.at && status.main
		&& tool.at !== status.main.streamName) {
			tool.moveTo(status.main);
		}
		tool.draw();
		tool.tick();
		Q.handle(tool.state.onChange, tool, [status]);
	},

	/**
	 * The server's clock, in milliseconds
	 * @method now
	 * @return {Number}
	 */
	now: function () {
		return Date.now() + this.offset;
	},

	/**
	 * Where the person goes, and when: the start of each round (to their table, or the main room if they sit it out) and the
	 * end of a round (to the main room, when the next round does not begin at once)
	 * @method buildMoves
	 * @param {Object} status
	 * @return {Array} Each with at (ms), countdown (seconds), key, and room
	 */
	buildMoves: function (status) {
		var moves = [];
		var plan = status.plan || {};
		if (status.state !== 'running' || plan.mode === 'roaming' || !status.mine || !status.mine.length || !status.main) {
			return moves;
		}
		var by = {};
		Q.each(status.mine, function (i, m) {
			by[m.index] = m;
		});
		var timeline = status.timeline || [];
		var prev = null;
		var add = function (key, at, countdown, room, title) {
			if (prev && prev.room.streamName === room.streamName) {
				return;
			}
			prev = {key: key, at: at * 1000, countdown: countdown, room: room, title: title};
			moves.push(prev);
		};
		Q.each(timeline, function (i, round) {
			var mine = by[i];
			add(i + ':round', round.startsAt, round.countdown, mine ? mine.table : status.main, mine ? mine.table.title : null);
			var next = timeline[i + 1];
			if (round.endsAt && (!next || next.startsAt > round.endsAt) && (next || !plan.stayAtEnd)) {
				add(i + ':end', round.endsAt, round.countdown, status.main, null);
			}
		});
		return moves;
	},

	/**
	 * Count down, and move the person when the time comes. Called four times a second.
	 * @method tick
	 */
	tick: function () {
		var tool = this;
		var status = tool.status;
		var now = tool.now();
		var plan = status ? status.plan || {} : {};
		var due = null;
		var next = null;
		Q.each(tool.moves, function (i, move) {
			if (move.at <= now) {
				due = move;
			} else if (!next) {
				next = move;
			}
		});
		if (due) {
			// a move that is past is done once, and only the latest of them is made: a person who comes in the middle goes to where they belong now
			var key = status.programName + ':' + status.startedAt + ':' + due.key;
			if (!tool.done[key]) {
				tool.done[key] = true;
				tool.due = due;
				if (plan.mode === 'forced' && tool.canMove()) {
					tool.moveTo(due.room);
					tool.due = null;
				}
			}
		}
		if (tool.due && tool.at === tool.due.room.streamName) {
			tool.due = null;
		}
		tool.overlay(next, now);
		tool.clock(now);
		// the panel changes when a round starts (the yes and no buttons come) and when the last one ends (a host may start others)
		var stage = tool.stage();
		if (tool.wasStage !== stage) {
			tool.wasStage = stage;
			tool.draw();
		}
	},

	/**
	 * Where the rounds are by the clock of the server: the number of rounds that have started, or "over"
	 * @method stage
	 * @return {String}
	 */
	stage: function () {
		var status = this.status;
		if (!status || status.state !== 'running') {
			return 'none';
		}
		if (this.isOver()) {
			return 'over';
		}
		var at = this.now() / 1000;
		var started = 0;
		Q.each(status.timeline || [], function (i, round) {
			if (round.startsAt <= at) {
				started = i + 1;
			}
		});
		return String(started);
	},

	/**
	 * Whether the rounds that were running have all ended by the clock of the server
	 * @method isOver
	 * @return {Boolean}
	 */
	isOver: function () {
		var status = this.status;
		if (!status || status.state !== 'running' || !status.timeline || !status.timeline.length) {
			return false;
		}
		var last = status.timeline[status.timeline.length - 1];
		return !!last.endsAt && this.now() / 1000 >= last.endsAt;
	},

	/**
	 * Whether this client can switch the person's room right now
	 * @method canMove
	 * @return {Boolean}
	 */
	canMove: function () {
		var conference = Calendars.conference;
		return !!(this.state.switcher || (conference && conference.switchTo));
	},

	/**
	 * Move the person to a room: switch the conference they are in, or start one at that room
	 * @method moveTo
	 * @param {Object} room publisherId, streamName and title
	 * @return {Boolean} Whether a move was made
	 */
	moveTo: function (room) {
		var tool = this;
		var state = tool.state;
		var conference = Calendars.conference;
		tool.at = room.streamName;
		Q.handle(state.onMove, tool, [room]);
		if (state.switcher) {
			state.switcher(room, tool);
			return true;
		}
		if (conference && conference.switchTo) {
			// a conference that has ended cannot switch: the person is offered a button that starts one at the room
			var failed = function () {
				Calendars.conference = null;
				tool.at = null;
				tool.due = {room: room};
			};
			try {
				var promise = conference.switchTo(room.publisherId, room.streamName, {resumeClosed: true});
				if (promise && promise.catch) {
					promise.catch(failed);
				}
			} catch (e) {
				failed();
			}
			return true;
		}
		if (Q.getObject('Media.WebRTC.start', Q)) {
			// a person who is not in a conference joins the room directly, the way the Media plugin does for a room it knows
			Calendars.conference = Q.Media.WebRTC.start({
				roomId: room.streamName.split('/').pop(),
				roomPublisherId: room.publisherId,
				resumeClosed: true,
				tool: tool
			});
			return true;
		}
		return false;
	},

	/**
	 * The countdown and the offer of a move, drawn over the whole page
	 * @method overlay
	 * @param {Object|null} next The next move
	 * @param {Number} now
	 */
	overlay: function (next, now) {
		var tool = this;
		var text = tool.text;
		var plan = tool.status ? tool.status.plan || {} : {};
		var $o = tool.$overlay;
		var seconds = next ? Math.ceil((next.at - now) / 1000) : null;
		var counting = next && next.countdown > 0 && seconds <= next.countdown;
		var offer = tool.due && !(plan.mode === 'forced' && tool.canMove());
		if (!counting && !offer) {
			if ($o) {
				$o.remove();
				tool.$overlay = null;
			}
			return;
		}
		if (!$o) {
			$o = tool.$overlay = $('<div class="Calendars_program_overlay"></div>').appendTo(document.body);
		}
		var room = offer ? tool.due.room : next.room;
		var main = tool.status.main && room.streamName === tool.status.main.streamName;
		var title = main ? text.MainRoom : room.title;
		var kind = offer ? 'offer' : 'count';
		var signature = kind + '|' + room.streamName;
		if ($o.attr('data-signature') !== signature) {
			$o.attr('data-signature', signature).empty();
			$('<div class="Calendars_program_overlay_title"></div>').text(
				(offer ? text.MoveNow : text.MovingTo).interpolate({table: title})
			).appendTo($o);
			if (counting) {
				$('<div class="Calendars_program_overlay_count"></div>').appendTo($o);
			}
			if (offer) {
				$('<button type="button" class="Q_button Calendars_program_overlay_go"></button>')
					.text(main ? text.BackToMain : text.GoToTable.interpolate({table: title}))
					.on(Q.Pointer.fastclick, function () {
						tool.moveTo(room);
						tool.due = null;
						return false;
					}).appendTo($o);
			}
		}
		$o.attr('data-kind', kind);
		if (counting) {
			$('.Calendars_program_overlay_count', $o).text(Math.max(0, seconds));
		}
	},

	/**
	 * The time left in the round, in the panel
	 * @method clock
	 * @param {Number} now
	 */
	clock: function (now) {
		var tool = this;
		var status = tool.status;
		var $clock = $('.Calendars_program_clock', tool.element);
		if (!status || !$clock.length || status.state !== 'running') {
			return;
		}
		var phase = null;
		var timeline = status.timeline || [];
		var at = now / 1000;
		var text = tool.text;
		var label = '';
		Q.each(timeline, function (i, round) {
			if (phase) {
				return;
			}
			if (at < round.startsAt) {
				phase = true;
				label = text.StartsIn.interpolate({n: i + 1, total: timeline.length, time: tool.format(round.startsAt - at)});
			} else if (round.endsAt === null) {
				phase = true;
				label = text.Roaming;
			} else if (at < round.endsAt) {
				phase = true;
				label = text.RoundOf.interpolate({n: i + 1, total: timeline.length}) + ' · ' + text.EndsIn.interpolate({time: tool.format(round.endsAt - at)});
			}
		});
		$clock.text(phase ? label : text.RoundsOver);
	},

	/**
	 * Seconds as minutes and seconds
	 * @method format
	 * @param {Number} seconds
	 * @return {String}
	 */
	format: function (seconds) {
		seconds = Math.max(0, Math.round(seconds));
		var s = seconds % 60;
		return Math.floor(seconds / 60) + ':' + (s < 10 ? '0' : '') + s;
	},

	/**
	 * Call the endpoint with an action, and draw the status that comes back
	 * @method act
	 * @param {String} action
	 * @param {Object} [fields]
	 * @param {Function} [callback] Called with the result slot
	 */
	act: function (action, fields, callback) {
		var tool = this;
		var state = tool.state;
		Q.req('Calendars/program', ['program', 'result'], function (err, response) {
			var msg = Q.firstErrorMessage(err, response && response.errors);
			$('.Calendars_program_error', tool.element).remove();
			if (msg) {
				$('<p class="Calendars_program_error"></p>').text(msg).appendTo(tool.element);
				return;
			}
			if (response.slots.program) {
				tool.apply(response.slots.program);
			}
			Q.handle(callback, tool, [response.slots.result]);
		}, {method: 'post', fields: Q.extend({publisherId: state.publisherId, eventId: state.eventId, action: action}, fields)});
	},

	/**
	 * Draw the panel for this person
	 * @method draw
	 */
	draw: function () {
		var tool = this;
		var status = tool.status;
		var $element = $(tool.element);
		var text = tool.text;
		if (!status || (!status.exists && !status.canManage)) {
			$element.attr('data-state', 'hidden').empty();
			return;
		}
		var running = status.state === 'running' && !tool.isOver();
		var dating = (status.plan || {}).grouping === 'pairs' && status.mine && status.mine.length;
		if (!running && !status.canManage && !dating) {
			$element.attr('data-state', 'hidden').empty();
			return;
		}
		$element.attr('data-state', running ? 'running' : (status.exists ? 'ended' : 'none')).attr('data-host', status.canManage ? 'true' : 'false')
			.attr('data-mode', (status.plan || {}).mode || '');
		// the form keeps what the host typed while the panel is drawn again
		var typed = {};
		$('.Calendars_program_form [name]', $element).each(function () {
			typed[this.name] = this.type === 'checkbox' ? this.checked : $(this).val();
		});
		$element.empty();
		$('<h3 class="Calendars_program_title"></h3>').text(text.Title).appendTo($element);
		if (running) {
			$('<div class="Calendars_program_clock"></div>').appendTo($element);
		}
		if (status.canManage) {
			if (running) {
				tool.drawControls($element);
			} else {
				tool.drawForm($element, typed);
			}
		}
		if (running) {
			tool.drawMine($element);
			if (status.canManage || (status.plan || {}).openTables) {
				tool.drawTables($element);
			}
		} else if (dating) {
			tool.drawMine($element);
		}
		tool.drawMatches($element);
		if (tool.note) {
			$('<p class="Calendars_program_celebrate"></p>').text(tool.note).appendTo($element);
		}
	},

	/**
	 * The form that a host starts rounds with
	 * @method drawForm
	 * @param {jQuery} $element
	 * @param {Object} typed What was in the form before
	 */
	drawForm: function ($element, typed) {
		var tool = this;
		var text = tool.text;
		var presets = {
			breakout: {size: 4, rounds: 1, minutes: 10, countdown: 30, mode: 'forced', gap: 0},
			interest: {size: 5, rounds: 1, minutes: 10, countdown: 30, mode: 'forced', gap: 0},
			speedDating: {size: 2, rounds: 0, minutes: 4, countdown: 15, mode: 'forced', gap: 15},
			roaming: {size: 6, rounds: 1, minutes: 0, countdown: 0, mode: 'roaming', gap: 0}
		};
		var $form = $('<form class="Calendars_program_form"></form>').appendTo($element);
		// what the person chose last decides the preset; what was typed is kept only if it was typed for the same one
		var preset = tool.form.preset;
		var $presets = $('<div class="Calendars_program_presets"></div>').appendTo($form);
		Q.each(['breakout', 'interest', 'speedDating', 'roaming'], function (i, key) {
			$('<button type="button" class="Q_button Calendars_program_preset"></button>')
				.attr('data-preset', key).toggleClass('Q_selected', key === preset).text(text.presets[key])
				.on(Q.Pointer.fastclick, function () {
					tool.form.preset = key;
					tool.draw();
					return false;
				}).appendTo($presets);
		});
		$('<input type="hidden" name="preset">').val(preset).appendTo($form);
		var defaults = presets[preset];
		var field = function (name, label, input) {
			var $label = $('<label class="Calendars_program_field"></label>').attr('data-field', name);
			$('<span></span>').text(label).appendTo($label);
			$label.append(input);
			$form.append($label);
		};
		var number = function (name, value, min, max) {
			var v = typed[name] !== undefined && typed.preset === preset ? typed[name] : value;
			return $('<input type="number" inputmode="decimal" step="any">').attr({name: name, min: min, max: max}).val(v);
		};
		if (preset !== 'speedDating') {
			field('size', text.Size, number('size', defaults.size, 1, 50));
		}
		if (preset !== 'roaming') {
			field('rounds', preset === 'speedDating' ? text.RoundsDating : text.Rounds, number('rounds', defaults.rounds, 0, 30));
			field('minutes', text.Minutes, number('minutes', defaults.minutes, 0.1, 240));
			field('countdown', text.Countdown, number('countdown', defaults.countdown, 0, 600));
			field('gap', text.Gap, number('gap', defaults.gap, 0, 600));
		}
		var $mode = $('<select name="mode"></select>');
		Q.each(['forced', 'invite'], function (i, mode) {
			$('<option></option>').attr('value', mode).text(text.modes[mode]).appendTo($mode);
		});
		if (preset !== 'roaming') {
			$mode.val(typed.mode || defaults.mode);
			field('mode', text.Mode, $mode);
		}
		field('openTables', text.OpenTables, $('<input type="checkbox" name="openTables">').prop('checked', !!typed.openTables));
		field('includeHosts', text.IncludeHosts, $('<input type="checkbox" name="includeHosts">').prop('checked', !!typed.includeHosts));
		field('stayAtEnd', text.StayAtEnd, $('<input type="checkbox" name="stayAtEnd">').prop('checked', !!typed.stayAtEnd));
		$('<button type="submit" class="Q_button Calendars_program_start"></button>').text(text.Start).appendTo($form);
		$form.on('submit', function () {
			var plan = {preset: preset};
			var read = function (name) {
				return $('[name=' + name + ']', $form);
			};
			if (read('size').length) {
				plan.size = parseInt(read('size').val(), 10);
			}
			if (read('rounds').length) {
				plan.rounds = parseInt(read('rounds').val(), 10);
				plan.seconds = Math.round(parseFloat(read('minutes').val()) * 60);
				plan.countdown = parseInt(read('countdown').val(), 10);
			}
			if (preset !== 'roaming') {
				plan.mode = read('mode').val();
			}
			if (read('gap').length) {
				plan.gap = parseInt(read('gap').val(), 10) || 0;
			}
			plan.openTables = read('openTables').prop('checked');
			plan.includeHosts = read('includeHosts').prop('checked');
			plan.stayAtEnd = read('stayAtEnd').prop('checked');
			$('.Calendars_program_start', $form).prop('disabled', true);
			tool.act('start', {plan: JSON.stringify(plan)});
			return false;
		});
	},

	/**
	 * The buttons a host has while the rounds run
	 * @method drawControls
	 * @param {jQuery} $element
	 */
	drawControls: function ($element) {
		var tool = this;
		var text = tool.text;
		var plan = tool.status.plan || {};
		var $bar = $('<div class="Calendars_program_controls"></div>').appendTo($element);
		var button = function (key, label, handler) {
			$('<button type="button" class="Q_button"></button>').attr('data-action', key).text(label)
				.on(Q.Pointer.fastclick, function () {
					handler();
					return false;
				}).appendTo($bar);
		};
		if (plan.mode !== 'roaming') {
			button('extend', text.AddMinute, function () {
				tool.act('extend', {seconds: 60});
			});
			button('skip', text.Skip, function () {
				// by more than any round can be long, which the server cuts down to a second from now
				tool.act('extend', {seconds: -14400});
			});
		}
		if (plan.grouping !== 'manual') {
			button('replan', text.GroupAgain, function () {
				tool.act('replan');
			});
		}
		button('end', text.End, function () {
			tool.act('end');
		});
	},

	/**
	 * The person's own rounds: the table, who sits there, and for dates a yes and a no for each partner
	 * @method drawMine
	 * @param {jQuery} $element
	 */
	drawMine: function ($element) {
		var tool = this;
		var text = tool.text;
		var status = tool.status;
		var plan = status.plan || {};
		if (!status.mine || !status.mine.length) {
			return;
		}
		var $list = $('<ol class="Calendars_program_mine"></ol>').appendTo($element);
		var at = tool.now() / 1000;
		Q.each(status.mine, function (i, m) {
			var round = status.timeline[m.index] || {};
			var started = round.startsAt && round.startsAt <= at;
			var $li = $('<li class="Calendars_program_round"></li>').attr('data-index', m.index)
				.attr('data-started', started ? 'true' : 'false').appendTo($list);
			var head = text.RoundOf.interpolate({n: m.index + 1, total: status.timeline.length});
			$('<div class="Calendars_program_round_head"></div>').text(head + ' · ' + (m.table ? m.table.title : '')).appendTo($li);
			var $people = $('<div class="Calendars_program_partners"></div>').appendTo($li);
			Q.each(m.partners, function (j, partner) {
				var $p = $('<span class="Calendars_program_partner"></span>').attr('data-userId', partner.userId).appendTo($people);
				$('<span class="Calendars_program_partner_name"></span>').text(partner.name || '').appendTo($p);
				if (plan.grouping === 'pairs' && started) {
					var mark = m.marks && m.marks[partner.userId];
					var set = function (yes) {
						return function () {
							tool.act('mark', {partnerId: partner.userId, yes: yes ? 'true' : 'false'}, function (result) {
								if (result && result.match) {
									tool.celebrate(partner);
								}
							});
							return false;
						};
					};
					$('<button type="button" class="Q_button Calendars_program_yes"></button>').attr('data-userId', partner.userId)
						.toggleClass('Q_selected', mark === 1).text(text.Yes).on(Q.Pointer.fastclick, set(true)).appendTo($p);
					$('<button type="button" class="Q_button Calendars_program_no"></button>').attr('data-userId', partner.userId)
						.toggleClass('Q_selected', mark === 0).text(text.No).on(Q.Pointer.fastclick, set(false)).appendTo($p);
				}
			});
			if (!m.partners.length) {
				$('<span class="Calendars_program_alone"></span>').text(text.Alone).appendTo($people);
			}
		});
	},

	/**
	 * The tables, with how many sit at each, and a button for a host (or anybody, at open tables) to go there
	 * @method drawTables
	 * @param {jQuery} $element
	 */
	drawTables: function ($element) {
		var tool = this;
		var text = tool.text;
		var status = tool.status;
		if (!status.tables || !status.tables.length) {
			return;
		}
		var at = tool.now() / 1000;
		var current = 0;
		Q.each(status.timeline, function (i, round) {
			if (round.startsAt <= at) {
				current = i;
			}
		});
		var counts = (status.counts && status.counts[current]) || [];
		var $box = $('<div class="Calendars_program_tables"></div>').appendTo($element);
		$('<h4></h4>').text(text.Tables).appendTo($box);
		var $list = $('<ul></ul>').appendTo($box);
		Q.each(status.tables, function (i, table) {
			var $li = $('<li class="Calendars_program_table"></li>').attr('data-n', table.n).appendTo($list);
			$('<span class="Calendars_program_table_title"></span>').text(table.title).appendTo($li);
			$('<span class="Calendars_program_table_count"></span>').text(counts[i] === undefined ? '' : counts[i]).appendTo($li);
			$('<button type="button" class="Q_button Calendars_program_go"></button>').attr('data-n', table.n).text(text.Go)
				.on(Q.Pointer.fastclick, function () {
					tool.moveTo(table);
					return false;
				}).appendTo($li);
		});
		if (status.main) {
			$('<button type="button" class="Q_button Calendars_program_main"></button>').text(text.BackToMain)
				.on(Q.Pointer.fastclick, function () {
					tool.moveTo(status.main);
					return false;
				}).appendTo($box);
		}
	},

	/**
	 * The people the person and they both said yes to, and a button to ask who they are
	 * @method drawMatches
	 * @param {jQuery} $element
	 */
	drawMatches: function ($element) {
		var tool = this;
		var text = tool.text;
		var status = tool.status;
		if (!status.mine || !status.mine.length || (status.plan || {}).grouping !== 'pairs') {
			return;
		}
		var $box = $('<div class="Calendars_program_matches"></div>').appendTo($element);
		$('<button type="button" class="Q_button Calendars_program_matches_button"></button>').text(text.Matches)
			.on(Q.Pointer.fastclick, function () {
				// the answer comes with a fresh status, which draws the panel again, so the list is kept and drawn with it
				tool.act('matches', {}, function (result) {
					tool.matches = (result && result.matches) || [];
					tool.draw();
				});
				return false;
			}).appendTo($box);
		if (tool.matches) {
			var $list = $('<ul class="Calendars_program_matches_list"></ul>').appendTo($box);
			if (!tool.matches.length) {
				$('<li class="Calendars_program_matches_none"></li>').text(text.NoMatches).appendTo($list);
			}
			Q.each(tool.matches, function (i, m) {
				$('<li class="Calendars_program_match"></li>').attr('data-userId', m.userId).text(m.name || m.userId).appendTo($list);
			});
		}
	},

	/**
	 * Say that a mark made a match
	 * @method celebrate
	 * @param {Object} partner
	 */
	celebrate: function (partner) {
		var tool = this;
		tool.note = tool.text.ItsAMatch.interpolate({name: partner.name || ''});
		tool.matches = null;
		tool.draw();
		clearTimeout(tool.noteTimer);
		tool.noteTimer = setTimeout(function () {
			tool.note = null;
			tool.draw();
		}, 6000);
	},

	Q: {
		beforeRemove: function () {
			clearInterval(this.ticker);
			if (this.$overlay) {
				this.$overlay.remove();
			}
		}
	}
});

})(Q, Q.jQuery, window);
