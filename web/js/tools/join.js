/**
 * Calendars/join tool.
 * The "Join online" button on an event that is held online or both online and in person. It is there for the people
 * who may join, and says when and why not for the others who booked. The button opens ten minutes before the start
 * (thirty for the people who run the event, who open the room for everyone else), and only for someone who booked to
 * attend online and has paid.
 *
 * An event that points at a meeting held somewhere else (Zoom, say) opens that link in a new tab. An event with a
 * room of its own opens the Media plugin's video conference.
 *
 * It shows nothing for an event that is not online, and for someone who booked to attend in person.
 *
 * @module Calendars-join
 * @class Calendars/join
 */
(function (Q, $, window, undefined) {

var Streams = Q.Streams;

/**
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId The event's publisher
 * @param {String} [options.streamName] The event's stream name, or
 * @param {String} [options.eventId] the last part of it
 * @param {Q.Event} [options.onJoin] Called with the answer of the server (kind "url" or "room") after joining
 * @param {Q.Event} [options.onChange] Called with the status after it changes
 */
Q.Tool.define("Calendars/join", function (options) {
	var tool = this;
	var state = tool.state;

	state.streamName = state.streamName || (state.eventId ? 'Calendars/event/' + state.eventId : null);
	if (!state.publisherId || !state.streamName) {
		throw new Q.Error("Calendars/join: needs publisherId and streamName or eventId");
	}
	state.eventId = state.streamName.split('/').pop();

	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('online', text) || {};
		tool.presenceText = Q.getObject('presence', text) || {};
		tool.refresh();
		var _refresh = Q.debounce(function () {
			tool.refresh();
		}, 400);
		Streams.retainWith(tool).get(state.publisherId, state.streamName, function (err) {
			if (Q.firstErrorMessage(err)) {
				return;
			}
			var stream = this;
			Q.each(['Calendars/going', 'Streams/joined', 'Streams/left', 'Streams/participant/extraUpdated'], function (i, type) {
				stream.onMessage(type).set(_refresh, tool);
			});
		});
	});
},

{
	publisherId: null,
	streamName: null,
	eventId: null,
	onJoin: new Q.Event(),
	onChange: new Q.Event()
},

{
	/**
	 * Ask where the person stands and draw it
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Calendars/join', ['join'], function (err, response) {
			var status = !err && response && response.slots && response.slots.join;
			if (status) {
				tool.draw(status);
			}
		}, {fields: {publisherId: state.publisherId, eventId: state.eventId}});
	},

	/**
	 * Draw the status the server gave
	 * @method draw
	 * @param {Object} status {online, mode, attend, going, host, canJoin, reason, reasonText, opensAt, closesAt, joined, now}
	 */
	draw: function (status) {
		var tool = this;
		var text = tool.text;
		var state = tool.state;
		var $element = $(tool.element).empty();
		tool.status = status;
		clearTimeout(tool.timer);

		// what is said when the person cannot join now, and for which reasons nothing is said at all
		var silent = ['notOnline', 'inPerson', 'ended', 'closed'];
		var reason = status.reason;
		if (!status.online || (!status.canJoin && silent.indexOf(reason) >= 0)) {
			$element.attr('data-state', 'hidden').removeAttr('data-reason');
			Q.handle(state.onChange, tool, [status]);
			return;
		}

		var wait = !status.canJoin;
		$element.attr('data-state', wait ? 'waiting' : 'ready')
			.attr('data-reason', reason || '')
			.attr('data-host', status.host ? 'true' : 'false');

		if (!wait) {
			$('<button type="button" class="Q_button Calendars_join_button"></button>')
				.text(status.joined ? text.InTheRoom : text.Join)
				.on(Q.Pointer.fastclick, function () {
					tool.join($(this));
					return false;
				})
				.appendTo($element);
		}

		var message = wait ? (status.reasonText || (text.reasons || {})[reason]) : null;
		if (reason === 'early' && status.opensAt) {
			var when = new Date(status.opensAt * 1000).toLocaleString([], {
				weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
			});
			message = (status.host ? text.HostOpensAt : text.OpensAt).interpolate({time: when});
		}
		if (message) {
			$('<p class="Calendars_join_message"></p>').text(message).appendTo($element);
		}

		// ask again when the window opens, with the server's clock and not this one's
		if (reason === 'early' && status.opensAt && status.now) {
			var ms = (status.opensAt - status.now) * 1000 + 500;
			if (ms > 0 && ms < 2147483000) {
				tool.timer = setTimeout(function () {
					tool.refresh();
				}, ms);
			}
		}
		Q.handle(state.onChange, tool, [status]);
	},

	/**
	 * Join: the server lets the person in and says where to go
	 * @method join
	 * @param {jQuery} [$button] The button, to show it working
	 */
	join: function ($button) {
		var tool = this;
		var state = tool.state;
		var text = tool.text;
		$button && $button.addClass('Q_working').prop('disabled', true).text(text.Joining);
		Q.req('Calendars/join', ['join'], function (err, response) {
			$button && $button.removeClass('Q_working').prop('disabled', false);
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				$button && $button.text(text.Join);
				$('.Calendars_join_message', tool.element).remove();
				$('<p class="Calendars_join_message Calendars_join_error"></p>').text(msg).appendTo(tool.element);
				tool.refresh();
				return;
			}
			var answer = response.slots.join || {};
			$('.Calendars_join_message', tool.element).remove();
			if (answer.kind === 'url') {
				var opened = window.open(answer.url, '_blank', 'noopener');
				var $note = $('<p class="Calendars_join_message"></p>').appendTo(tool.element);
				if (opened) {
					$note.text(text.OpenedLink);
				} else {
					// a browser that blocks the new tab still gets the link
					$('<a class="Calendars_join_link" target="_blank" rel="noopener"></a>')
						.attr('href', answer.url).text(text.Join).appendTo($note);
				}
			} else if (answer.kind === 'room') {
				if (Q.getObject('Media.WebRTC.start', Q)) {
					// kept, so that the Calendars/program tool can move the person to another room while they are in this one
					Q.Calendars.conference = Q.Media.WebRTC.start({
						publisherId: state.publisherId,
						streamName: state.streamName,
						relationType: 'Calendars/event/webrtc',
						tool: tool,
						useRelatedTo: true,
						onWebRTCRoomEnded: function () {
							tool.stopPresence();
						}
					});
					tool.startPresence();
				} else {
					$('<p class="Calendars_join_message Calendars_join_error"></p>')
						.text((text.reasons || {}).noRoom).appendTo(tool.element);
				}
			}
			Q.handle(state.onJoin, tool, [answer]);
			tool.refresh();
		}, {method: 'post', fields: {publisherId: state.publisherId, eventId: state.eventId}});
	},

	/**
	 * Start the record of the person's time in the room, and the camera measurements if the event asks for them and the
	 * person agrees. The video never leaves the device: see Calendars.Presence.
	 * @method startPresence
	 */
	startPresence: function () {
		var tool = this;
		var state = tool.state;
		tool.stopPresence();
		Q.addScript('{{Calendars}}/js/presence.js', function () {
			Q.req('Calendars/presence', ['presence'], function (err, response) {
				var status = !err && response && response.slots && response.slots.presence;
				if (!status) {
					return;
				}
				var settings = status.settings;
				if (!settings.track.length) {
					return tool.beginPresence(settings, []);
				}
				tool.askPresence(settings);
			}, {fields: {publisherId: state.publisherId, eventId: state.eventId}});
		});
	},

	/**
	 * Say what the event measures and ask first
	 * @method askPresence
	 * @param {Object} settings
	 */
	askPresence: function (settings) {
		var tool = this;
		var text = tool.text;
		var what = settings.track.map(function (t) {
			return ((Q.getObject('presence.track', {presence: tool.presenceText}) || {})[t]) || t;
		}).join(', ');
		var $card = $('<div class="Calendars_presence_consent"></div>').appendTo(tool.element);
		$('<p></p>').text((tool.presenceText.Consent || '').interpolate({what: what})).appendTo($card);
		$('<button type="button" class="Q_button Calendars_presence_consent_yes"></button>')
			.text(tool.presenceText.Allow).on(Q.Pointer.fastclick, function () {
				$card.remove();
				tool.beginPresence(settings, settings.track);
				return false;
			}).appendTo($card);
		$('<button type="button" class="Q_button Calendars_presence_consent_no"></button>')
			.text(tool.presenceText.Decline).on(Q.Pointer.fastclick, function () {
				$card.remove();
				tool.beginPresence(settings, []);
				return false;
			}).appendTo($card);
	},

	/**
	 * @method beginPresence
	 * @param {Object} settings
	 * @param {Array} track What this person agreed to have measured
	 */
	beginPresence: function (settings, track) {
		var tool = this;
		var state = tool.state;
		var Presence = Q.Calendars.Presence;
		var mine = Q.extend({}, settings, {track: track});
		function go(template) {
			var source = Presence.sourceFor(mine, {template: template});
			tool.presence = new Presence.Session({
				publisherId: state.publisherId,
				eventId: state.eventId,
				settings: mine,
				source: source,
				conference: function () { return Q.Calendars.conference; }
			});
			tool.presence.start();
		}
		if (track.indexOf('match') >= 0) {
			Presence.template(Q.Users.loggedInUserId(), go);
		} else {
			go(null);
		}
	},

	/**
	 * @method stopPresence
	 */
	stopPresence: function () {
		if (this.presence) {
			this.presence.stop();
			this.presence = null;
		}
	},

	Q: {
		beforeRemove: function () {
			clearTimeout(this.timer);
			this.stopPresence();
		}
	}
});

})(Q, Q.jQuery, window);
