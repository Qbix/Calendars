/**
 * Calendars/alerts tool.
 * The alerts a person has, and a form to add one: to be told when a kind of service, or any service, is offered
 * within a distance of a place. An alert is a subscription to the Places streams around the place, so it hears of
 * new availabilities and new events there. The tool lists the alerts, removes them, and adds them.
 *
 * The place is the person's current position (the browser asks for it) or the place they saved. An alert
 * is not shared with anyone: other people cannot read who is subscribed where.
 *
 * @module Calendars-alerts
 * @class Calendars/alerts
 */
(function (Q, $, window, undefined) {

/**
 * @constructor
 * @param {Object} [options]
 * @param {String} [options.interest] The kind of service the form starts with
 * @param {Number} [options.meters=10000] The distance the form starts with
 * @param {Boolean} [options.omitTitle=false] Leave out the heading, for a dialog that has the same title
 * @param {Q.Event} [options.onChange] Called with the list of alerts after one is added or removed
 */
Q.Tool.define("Calendars/alerts", function (options) {
	var tool = this;
	var state = tool.state;

	$(tool.element).on(Q.Pointer.fastclick + '.Calendars_alerts', '.Calendars_alerts_remove', function () {
		tool.remove(this.getAttribute('data-streamName'));
		return false;
	});
	$(tool.element).on('submit.Calendars_alerts', 'form', function () {
		tool.add();
		return false;
	});
	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('alerts', text) || {};
		tool.telegramText = Q.getObject('telegram', text) || {};
		tool.refresh();
	});
},

{
	interest: '',
	meters: 10000,
	onChange: new Q.Event()
},

{
	/**
	 * Load the alerts and draw them with the form
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		Q.req('Calendars/alert', ['alerts'], function (err, response) {
			var slot = !err && response && response.slots && response.slots.alerts;
			if (slot) {
				tool.draw(slot.alerts, slot.meters);
			}
		});
	},

	/**
	 * "5 km", from the meters in the config
	 * @method distance
	 * @param {Number} meters
	 * @return {String}
	 */
	distance: function (meters) {
		var km = meters / 1000;
		return this.text.Km.interpolate({km: Math.round(km * 10) / 10});
	},

	/**
	 * Draw the list of alerts and the form to add one
	 * @method draw
	 * @param {Array} alerts Each {streamName, interest, latitude, longitude, meters, label}
	 * @param {Array} meters The distances to choose from
	 */
	draw: function (alerts, meters) {
		var tool = this;
		var text = tool.text;
		var state = tool.state;
		var $element = $(tool.element).empty();
		tool.alerts = alerts;

		if (!state.omitTitle) {
			$('<h3 class="Calendars_alerts_title"></h3>').text(text.Title).appendTo($element);
		}
		$('<p class="Calendars_alerts_hint"></p>').text(text.Hint).appendTo($element);

		var $list = $('<ul class="Calendars_alerts_list"></ul>').appendTo($element);
		if (!alerts.length) {
			$('<li class="Calendars_alerts_none"></li>').text(text.None).appendTo($list);
		}
		Q.each(alerts, function (i, alert) {
			var $li = $('<li class="Calendars_alerts_item"></li>').attr('data-streamName', alert.streamName);
			$('<span class="Calendars_alerts_summary"></span>').text(text.WithinOf.interpolate({
				interest: alert.interest || text.Anything,
				distance: tool.distance(alert.meters),
				place: alert.label || text.Here
			})).appendTo($li);
			$('<button type="button" class="Calendars_alerts_remove"></button>')
				.attr('data-streamName', alert.streamName).text(text.Remove).appendTo($li);
			$li.appendTo($list);
		});

		var $form = $('<form class="Calendars_alerts_form"></form>').appendTo($element);
		$('<h4></h4>').text(text.AddTitle).appendTo($form);
		var $interest = $('<label></label>').appendTo($form);
		$('<span></span>').text(text.Interest).appendTo($interest);
		tool.$interest = $('<input type="text" name="interest" maxlength="100" autocomplete="off">')
			.attr('placeholder', text.InterestPlaceholder).val(state.interest || '').appendTo($interest);
		var $distance = $('<label></label>').appendTo($form);
		$('<span></span>').text(text.Distance).appendTo($distance);
		tool.$meters = $('<select name="meters"></select>').appendTo($distance);
		Q.each(meters || [], function (i, m) {
			$('<option></option>').attr('value', m).text(tool.distance(m)).appendTo(tool.$meters);
		});
		tool.$meters.val(String(state.meters));
		var $where = $('<label></label>').appendTo($form);
		$('<span></span>').text(text.Where).appendTo($where);
		tool.$where = $('<select name="where"></select>').appendTo($where);
		$('<option value="here"></option>').text(text.CurrentPlace).appendTo(tool.$where);
		$('<option value="saved"></option>').text(text.SavedPlace).appendTo(tool.$where);
		$('<button type="submit" class="Q_button Calendars_alerts_add"></button>').text(text.Add).appendTo($form);
		tool.$message = $('<p class="Calendars_alerts_message" role="status"></p>').appendTo($form);
		tool.drawMessaging();
	},

	/**
	 * Under the alerts: how often to be told of new services, and the link to Telegram, when the site has a bot.
	 * Each is read from the server when the section is drawn.
	 * @method drawMessaging
	 */
	drawMessaging: function () {
		var tool = this;
		var T = tool.telegramText || {};
		var $section = $('<div class="Calendars_alerts_messaging"></div>').appendTo(tool.element);
		Q.req('Calendars/digest', ['digest'], function (err, response) {
			var digest = !err && response && response.slots && response.slots.digest;
			if (!digest || !$section.closest('body').length) {
				return;
			}
			var $label = $('<label class="Calendars_alerts_digest"></label>').appendTo($section);
			$('<span></span>').text(T.Digest).appendTo($label);
			var $select = $('<select name="frequency"></select>').appendTo($label);
			Q.each(digest.choices, function (i, choice) {
				$('<option></option>').attr('value', choice).text(Q.getObject(['digest', choice], T) || choice).appendTo($select);
			});
			$select.val(digest.frequency).on('change', function () {
				Q.req('Calendars/digest', ['digest'], function (err, response) {
					var msg = Q.firstErrorMessage(err, response && response.errors);
					if (msg) {
						Q.alert(msg);
					}
				}, {method: 'post', fields: {frequency: $select.val()}});
			});
			Q.req('Calendars/telegram', ['telegram'], function (err, response) {
				var status = !err && response && response.slots && response.slots.telegram;
				if (status && $section.closest('body').length) {
					tool.drawTelegram($section, status);
				}
			});
		});
	},

	/**
	 * The Telegram part of the section: connect, open the chat, disconnect
	 * @method drawTelegram
	 * @param {jQuery} $section
	 * @param {Object} status enabled, linked, url
	 */
	drawTelegram: function ($section, status) {
		var tool = this;
		var T = tool.telegramText || {};
		$section.find('.Calendars_alerts_telegram').remove();
		var $box = $('<div class="Calendars_alerts_telegram"></div>').appendTo($section);
		if (!status.enabled) {
			return $box.hide();
		}
		$('<h4></h4>').text(T.Title).appendTo($box);
		$('<p class="Calendars_alerts_hint"></p>').text(T.Hint).appendTo($box);
		var change = function (method, done) {
			$(tool.element).addClass('Q_working');
			Q.req('Calendars/telegram', ['telegram'], function (err, response) {
				$(tool.element).removeClass('Q_working');
				var msg = Q.firstErrorMessage(err, response && response.errors);
				if (msg) {
					return Q.alert(msg);
				}
				done(response.slots.telegram);
			}, {method: method});
		};
		if (status.linked) {
			$('<span class="Calendars_alerts_connected"></span>').text(T.Connected).appendTo($box);
			if (status.url) {
				$('<a class="Q_button Calendars_alerts_open" target="_blank" rel="noopener"></a>')
					.attr('href', status.url).text(T.Open).appendTo($box);
			}
			$('<button type="button" class="Calendars_alerts_disconnect"></button>').text(T.Disconnect)
				.on(Q.Pointer.fastclick, function () {
					change('delete', function (next) { tool.drawTelegram($section, next); });
					return false;
				}).appendTo($box);
			return;
		}
		$('<button type="button" class="Q_button Calendars_alerts_connect"></button>').text(T.Connect)
			.on(Q.Pointer.fastclick, function () {
				change('post', function (next) {
					if (next.link) {
						window.open(next.link, '_blank');
					}
					tool.waitForTelegram($section);
				});
				return false;
			}).appendTo($box);
	},

	/**
	 * After the person went to Telegram, look every few seconds for a minute for the chat to be connected
	 * @method waitForTelegram
	 * @param {jQuery} $section
	 */
	waitForTelegram: function ($section) {
		var tool = this;
		var left = 20;
		(function look() {
			if (--left < 0 || !$section.closest('body').length) {
				return;
			}
			setTimeout(function () {
				Q.req('Calendars/telegram', ['telegram'], function (err, response) {
					var status = !err && response && response.slots && response.slots.telegram;
					if (status && status.linked) {
						return tool.drawTelegram($section, status);
					}
					look();
				});
			}, 3000);
		})();
	},

	/**
	 * Where the person is. The browser asks them for their position.
	 * @method position
	 * @param {Function} callback Called with ({latitude, longitude}) or with nothing when it cannot be found
	 */
	position: function (callback) {
		if (!navigator.geolocation) {
			return callback();
		}
		navigator.geolocation.getCurrentPosition(function (position) {
			callback({latitude: position.coords.latitude, longitude: position.coords.longitude});
		}, function () {
			callback();
		}, {timeout: 10000, maximumAge: 600000});
	},

	/**
	 * Add the alert in the form
	 * @method add
	 */
	add: function () {
		var tool = this;
		var text = tool.text;
		var fields = {
			interest: $.trim(tool.$interest.val()),
			meters: tool.$meters.val()
		};
		var saved = tool.$where.val() === 'saved';
		var send = function (position) {
			if (position) {
				fields.latitude = position.latitude;
				fields.longitude = position.longitude;
				fields.label = text.Mine;
			} else if (!saved) {
				return tool.$message.text(text.NoLocation);
			}
			var $element = $(tool.element).addClass('Q_working');
			// without a position, the server uses the place the person saved
			Q.req('Calendars/alert', ['alerts'], function (err, response) {
				$element.removeClass('Q_working');
				var msg = Q.firstErrorMessage(err, response && response.errors);
				if (msg) {
					return tool.$message.text(msg.indexOf('latitude') >= 0 ? text.NoLocation : msg);
				}
				var slot = response.slots.alerts;
				tool.draw(slot.alerts, slot.meters);
				Q.handle(tool.state.onChange, tool, [slot.alerts]);
			}, {method: 'post', fields: fields});
		};
		if (saved) {
			send();
		} else {
			tool.position(send);
		}
	},

	/**
	 * Remove an alert
	 * @method remove
	 * @param {String} streamName The alert's stream name
	 */
	remove: function (streamName) {
		var tool = this;
		var $element = $(tool.element).addClass('Q_working');
		Q.req('Calendars/alert', ['alerts'], function (err, response) {
			$element.removeClass('Q_working');
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				return Q.alert(msg);
			}
			var slot = response.slots.alerts;
			tool.draw(slot.alerts, slot.meters);
			Q.handle(tool.state.onChange, tool, [slot.alerts]);
		}, {method: 'delete', fields: {streamName: streamName}});
	}
}

);

})(Q, Q.jQuery, window);
