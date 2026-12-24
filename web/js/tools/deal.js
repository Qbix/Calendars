/**
 * Calendars/deal tool.
 * What a person sees on an event that runs only if enough people book it: how many have booked and how many are
 * still needed, when it is decided, and then that it is on or that it was cancelled and everyone was refunded.
 * It shows nothing for an event that is not a deal.
 *
 * It follows the event: someone booking or leaving, or the decision being made, redraws it.
 *
 * @module Calendars-deal
 * @class Calendars/deal
 */
(function (Q, $, window, undefined) {

var Streams = Q.Streams;

/**
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId The event's publisher
 * @param {String} [options.streamName] The event's stream name, or
 * @param {String} [options.eventId] the last part of it
 * @param {Q.Event} [options.onChange] Called with the status after it changes
 */
Q.Tool.define("Calendars/deal", function (options) {
	var tool = this;
	var state = tool.state;

	state.streamName = state.streamName || (state.eventId ? 'Calendars/event/' + state.eventId : null);
	if (!state.publisherId || !state.streamName) {
		throw new Q.Error("Calendars/deal: needs publisherId and streamName or eventId");
	}
	state.eventId = state.streamName.split('/').pop();

	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('deal', text) || {};
		tool.refresh();
		var _refresh = Q.debounce(function () {
			tool.refresh();
		}, 400);
		Streams.retainWith(tool).get(state.publisherId, state.streamName, function (err) {
			if (Q.firstErrorMessage(err)) {
				return;
			}
			var stream = this;
			Q.each(['Calendars/going', 'Calendars/deal', 'Streams/joined', 'Streams/left', 'Streams/participant/extraUpdated'], function (i, type) {
				stream.onMessage(type).set(_refresh, tool);
			});
		});
	});
},

{
	publisherId: null,
	streamName: null,
	eventId: null,
	onChange: new Q.Event()
},

{
	/**
	 * Ask where the deal stands and draw it
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Calendars/deal', ['deal'], function (err, response) {
			var status = !err && response && response.slots && response.slots.deal;
			if (status) {
				tool.draw(status);
			}
		}, {fields: {publisherId: state.publisherId, eventId: state.eventId}});
	},

	/**
	 * Draw the status the server gave, or nothing for an event that is not a deal
	 * @method draw
	 * @param {Object} status {state, minimum, booked, missing, deadline, confirmAt, open, going}
	 */
	draw: function (status) {
		var tool = this;
		var text = tool.text;
		var $element = $(tool.element).empty();
		tool.status = status;
		if (!status.state) {
			$element.attr('data-state', 'hidden');
			return;
		}
		var when = status.deadline
			? new Date(status.deadline * 1000).toLocaleString([], {
				weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
			})
			: '';
		$element.attr('data-state', status.state).attr('data-open', status.open ? 'true' : 'false');

		if (status.state === 'failed') {
			$('<p class="Calendars_deal_message"></p>').text(text.Failed.interpolate({minimum: status.minimum})).appendTo($element);
		} else if (status.state === 'confirmed') {
			$('<p class="Calendars_deal_message"></p>').text(text.Confirmed.interpolate({booked: status.booked})).appendTo($element);
		} else {
			var percent = Math.min(100, Math.round(100 * status.booked / Math.max(1, status.minimum)));
			$('<p class="Calendars_deal_progress"></p>')
				.text(text.Progress.interpolate({booked: status.booked, minimum: status.minimum}))
				.appendTo($element);
			$('<div class="Calendars_deal_bar" role="progressbar"></div>')
				.attr({'aria-valuemin': 0, 'aria-valuemax': status.minimum, 'aria-valuenow': status.booked})
				.append($('<div class="Calendars_deal_bar_fill"></div>').css('width', percent + '%'))
				.appendTo($element);
			if (status.missing > 0) {
				$('<p class="Calendars_deal_message Calendars_deal_needed"></p>')
					.text(status.missing === 1 ? text.NeededOne : text.Needed.interpolate({count: status.missing}))
					.appendTo($element);
			}
			if (status.open) {
				$('<p class="Calendars_deal_hint"></p>')
					.text((status.confirmAt === 'deadline' ? text.Decided : text.DecidedAtMinimum)
						.interpolate({deadline: when, minimum: status.minimum}))
					.appendTo($element);
			} else {
				$('<p class="Calendars_deal_message"></p>').text(text.Closed.interpolate({deadline: when})).appendTo($element);
			}
		}
		if (status.going && status.state !== 'failed') {
			$('<p class="Calendars_deal_going"></p>').text(text.Going).appendTo($element);
		}
		Q.handle(tool.state.onChange, tool, [status]);
	}
}

);

})(Q, Q.jQuery, window);
