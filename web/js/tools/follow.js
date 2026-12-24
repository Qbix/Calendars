/**
 * Calendars/follow tool.
 * A button to follow the provider of a service, availability or event, so that each new availability they
 * publish is a notification. It shows nothing to someone who is not logged in and to the provider.
 *
 * @module Calendars-follow
 * @class Calendars/follow
 */
(function (Q, $, window, undefined) {

/**
 * @constructor
 * @param {Object} [options]
 * @param {String} [options.providerId] The user or community to follow
 * @param {String} [options.publisherId] Or the publisher of a service, availability or event, whose provider it is
 * @param {String} [options.streamName] Used with publisherId
 * @param {Q.Event} [options.onChange] Called with whether the viewer follows, after it changes
 */
Q.Tool.define("Calendars/follow", function (options) {
	var tool = this;
	var state = tool.state;

	if (!state.providerId && !(state.publisherId && state.streamName)) {
		throw new Q.Error("Calendars/follow: needs providerId, or publisherId and streamName");
	}
	$(tool.element).on(Q.Pointer.fastclick + '.Calendars_follow', 'button', function () {
		tool.toggle();
		return false;
	});
	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('follow', text) || {};
		tool.refresh();
	});
},

{
	providerId: null,
	publisherId: null,
	streamName: null,
	onChange: new Q.Event()
},

{
	/**
	 * Ask who the provider is and whether the viewer follows them, then draw the button
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		if (!Q.Users.loggedInUserId()) {
			$(tool.element).empty();
			return;
		}
		Q.req('Calendars/follow', ['following'], function (err, response) {
			var status = !err && response && response.slots && response.slots.following;
			if (status) {
				tool.draw(status);
			}
		}, {fields: tool.fields()});
	},

	fields: function () {
		var state = this.state;
		return state.providerId
			? {providerId: state.providerId}
			: {publisherId: state.publisherId, streamName: state.streamName};
	},

	/**
	 * Draw the button for a status the server gave
	 * @method draw
	 * @param {Object} status {providerId, name, following, self, followers}
	 */
	draw: function (status) {
		var tool = this;
		var text = tool.text;
		var $element = $(tool.element).empty();
		tool.status = status;
		tool.state.providerId = status.providerId;
		if (status.self) {
			$element.attr('data-hidden', 'true');
			return;
		}
		$element.attr({'data-hidden': 'false', 'data-following': status.following ? 'true' : 'false'});
		var label = (status.following ? text.Following : text.Follow).interpolate({name: status.name});
		var $button = $('<button type="button" class="Q_button Calendars_follow_button"></button>')
			.attr('aria-pressed', status.following ? 'true' : 'false')
			.attr('title', status.following ? text.Unfollow : text.Hint.interpolate({name: status.name}))
			.text(label).appendTo($element);
		if (status.followers > 0) {
			$('<span class="Calendars_follow_count"></span>')
				.text(text.Followers.interpolate({count: status.followers})).appendTo($element);
		}
		return $button;
	},

	/**
	 * Follow, or stop following
	 * @method toggle
	 */
	toggle: function () {
		var tool = this;
		var following = tool.status && tool.status.following;
		var $element = $(tool.element).addClass('Q_working');
		Q.req('Calendars/follow', ['following'], function (err, response) {
			$element.removeClass('Q_working');
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				return Q.alert(msg);
			}
			var status = response.slots.following;
			tool.draw(status);
			Q.handle(tool.state.onChange, tool, [status.following]);
		}, {method: following ? 'delete' : 'post', fields: tool.fields()});
	}
}

);

})(Q, Q.jQuery, window);
