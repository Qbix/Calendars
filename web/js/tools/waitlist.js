/**
 * Calendars/waitlist tool.
 * What a person sees under a full event: that it is full and a way onto its waitlist, their place in line once
 * they are on it, and, when a place has opened and is held for them, a way to book it. It shows nothing while
 * the event has room and the person is not on the list.
 *
 * It follows the event: someone leaving, or the count of places changing, redraws it, and a hold that runs out
 * redraws it when it does.
 *
 * @module Calendars-waitlist
 * @class Calendars/waitlist
 */
(function (Q, $, window, undefined) {

var Streams = Q.Streams;

/**
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId The event's publisher
 * @param {String} [options.streamName] The event's stream name, or
 * @param {String} [options.eventId] the last part of it
 * @param {Q.Event} [options.onBook] Called when the person presses "Book it now" while a place is held for them
 * @param {Q.Event} [options.onChange] Called with the status after it changes
 */
Q.Tool.define("Calendars/waitlist", function (options) {
	var tool = this;
	var state = tool.state;

	state.streamName = state.streamName || (state.eventId ? 'Calendars/event/' + state.eventId : null);
	if (!state.publisherId || !state.streamName) {
		throw new Q.Error("Calendars/waitlist: needs publisherId and streamName or eventId");
	}
	state.eventId = state.streamName.split('/').pop();

	$(tool.element).on(Q.Pointer.fastclick + '.Calendars_waitlist', 'button', function () {
		var action = this.getAttribute('data-action');
		if (action === 'join') {
			tool.join();
		} else if (action === 'leave') {
			tool.leave();
		} else if (action === 'book') {
			Q.handle(state.onBook, tool, []);
		}
		return false;
	});

	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('waitlist', text) || {};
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
		// An offer, and a hold that ran out, are posted to the person's own reminders stream
		var userId = Q.Users.loggedInUserId();
		if (userId) {
			Streams.retainWith(tool).get(userId, 'Calendars/user/reminders', function (err) {
				if (Q.firstErrorMessage(err)) {
					return;
				}
				var reminders = this;
				Q.each(['Calendars/waitlist/offer', 'Calendars/waitlist/expired'], function (i, type) {
					reminders.onMessage(type).set(_refresh, tool);
				});
			});
		}
	});
},

{
	publisherId: null,
	streamName: null,
	eventId: null,
	onBook: new Q.Event(),
	onChange: new Q.Event()
},

{
	fields: function () {
		var state = this.state;
		return {publisherId: state.publisherId, eventId: state.eventId};
	},

	/**
	 * Ask where the person stands and draw it
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		if (!Q.Users.loggedInUserId()) {
			$(tool.element).empty().attr('data-state', 'hidden');
			return;
		}
		Q.req('Calendars/waitlist', ['waitlist'], function (err, response) {
			var status = !err && response && response.slots && response.slots.waitlist;
			if (status) {
				tool.draw(status);
			}
		}, {fields: tool.fields()});
	},

	/**
	 * Draw one of the three states, or nothing
	 * @method draw
	 * @param {Object} status {full, free, size, onList, position, seats, holdUntil, holdSeconds}
	 */
	draw: function (status) {
		var tool = this;
		var text = tool.text;
		var $element = $(tool.element).empty();
		tool.status = status;
		clearTimeout(tool.holdTimer);

		if (status.holdUntil) {
			$element.attr('data-state', 'held');
			var when = new Date(status.holdUntil * 1000).toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'});
			$('<p class="Calendars_waitlist_message"></p>').text(text.Held.interpolate({time: when})).appendTo($element);
			$('<button type="button" class="Q_button Calendars_waitlist_primary" data-action="book"></button>')
				.text(text.BookNow).appendTo($element);
			// when the hold runs out, ask again, since the place has gone to someone else
			tool.holdTimer = setTimeout(function () {
				tool.refresh();
			}, Math.max(1000, status.holdUntil * 1000 - Date.now() + 1000));
		} else if (status.onList) {
			$element.attr('data-state', 'waiting');
			$('<p class="Calendars_waitlist_message"></p>')
				.text(text.Position.interpolate({position: status.position, size: status.size})).appendTo($element);
			$('<button type="button" class="Q_button Calendars_waitlist_secondary" data-action="leave"></button>')
				.text(text.Leave).appendTo($element);
		} else if (status.full) {
			$element.attr('data-state', 'full');
			$('<p class="Calendars_waitlist_message"></p>').text(text.Full + ' ' + text.Hint).appendTo($element);
			var $places = $('<label class="Calendars_waitlist_places"></label>').appendTo($element);
			$('<span></span>').text(text.Places).appendTo($places);
			tool.$seats = $('<select name="seats"></select>').attr('aria-label', text.PlacesHint).appendTo($places);
			for (var n = 1; n <= 6; ++n) {
				$('<option></option>').attr('value', n).text(n).appendTo(tool.$seats);
			}
			$('<button type="button" class="Q_button Calendars_waitlist_primary" data-action="join"></button>')
				.text(text.Join).appendTo($element);
		} else {
			$element.attr('data-state', 'hidden');
		}
		Q.handle(tool.state.onChange, tool, [status]);
	},

	/**
	 * Join the waitlist
	 * @method join
	 */
	join: function () {
		var tool = this;
		var fields = Q.extend({seats: tool.$seats ? parseInt(tool.$seats.val()) || 1 : 1}, tool.fields());
		tool.send('post', fields);
	},

	/**
	 * Leave the waitlist
	 * @method leave
	 */
	leave: function () {
		this.send('delete', this.fields());
	},

	send: function (method, fields) {
		var tool = this;
		var $element = $(tool.element).addClass('Q_working');
		Q.req('Calendars/waitlist', ['waitlist'], function (err, response) {
			$element.removeClass('Q_working');
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				Q.alert(msg);
				return tool.refresh();
			}
			tool.draw(response.slots.waitlist);
		}, {method: method, fields: fields});
	}
}

);

})(Q, Q.jQuery, window);
