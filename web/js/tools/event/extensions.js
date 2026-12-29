(function (Q, $, window, undefined) {

/**
 * Shows the extensions of an event, lets guests use them,
 * and lets the host and admins turn them on, change them and turn them off.
 * @class Calendars/event/extensions
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.streamName
 */
Q.Tool.define("Calendars/event/extensions", function () {
	var tool = this;
	var state = tool.state;
	Q.Streams.Stream.onMessage(state.publisherId, state.streamName, 'Streams/extension/updated')
		.set(function () { tool.refresh(); }, tool);
	Q.addScript('{{Calendars}}/js/extensions.js', function () {
		tool.refresh();
	});
}, {
	publisherId: null,
	streamName: null
}, {
	refresh: function () {
		var tool = this;
		var state = tool.state;
		var E = Q.Calendars.Extensions;
		E.text(function (text) {
			E.fetch(state.publisherId, state.streamName, function (err, data) {
				if (err || tool.removed) {
					return;
				}
				tool.render(data, text);
			});
		});
	},

	render: function (data, text) {
		var tool = this;
		var $el = $(tool.element).empty();
		var t = text.extensions;

		Q.each(data.enabled, function (name, info) {
			var short = name.split('/').pop();
			var $section = $('<div class="Calendars_extension">').attr('data-extension', name);
			var $title = $('<h3>').text(t[short].Title).appendTo($section);
			if (data.isAdmin) {
				$('<button type="button" class="Calendars_pencil">')
					.attr('aria-label', t.Settings).text('✎').appendTo($title)
					.on('click', function () {
						tool.editSettings(name, info, text);
					});
			}
			tool['_render_' + short]($section, info, data, text);
			$el.append($section);
		});

		var missing = data.available.filter(function (name) {
			return !data.enabled[name];
		});
		if (missing.length) {
			var $add = $('<div class="Calendars_extension_add">');
			missing.forEach(function (name) {
				var short = name.split('/').pop();
				$('<button type="button" class="Q_button">').attr('data-extension', name)
					.text('+ ' + t[short].Title).appendTo($add)
					.on('click', function () {
						tool.editSettings(name, null, text);
					});
			});
			$el.append($add);
		}
		Q.activate(tool.element, function () {
			// on the body, which does nothing if touch labels are already on there;
			// a second listener on an inner element shows every label twice
			Q.Pointer.activateTouchlabels(document.body);
		});
	},

	_avatar: function (userId, label) {
		var $a = $('<div>').tool('Users/avatar', {
			userId: userId, icon: 40, contents: false
		}, userId.replace(/[^A-Za-z0-9]/g, '_') + '_' + (++Q.Calendars.Extensions.counter || (Q.Calendars.Extensions.counter = 1)));
		if (label) {
			$a.attr('data-touchlabel', String(label).encodeHTML());
		}
		return $a;
	},

	_render_bring: function ($section, info, data, text) {
		var tool = this;
		var t = text.extensions.bring;
		var userId = Q.Users.loggedInUserId();
		info.items.forEach(function (item) {
			var $row = $('<div class="Calendars_bring_item">').append(
				$('<span class="Calendars_bring_title">').text(item.title)
			);
			if (item.howMany) {
				$row.append($('<span class="Calendars_bring_count">').text(t.Count.interpolate({
					claimed: item.claims.length, howMany: item.howMany
				})));
			}
			// who is bringing it, under the item; what exactly is in the touch label
			if (item.claims.length) {
				var $who = $('<div class="Calendars_bring_who">').appendTo($row);
				item.claims.forEach(function (c) {
					tool._avatar(c.userId, c.note || item.title).appendTo($who);
				});
			}
			$section.append($row);
		});

		var going = data.going;
		if (!userId || (going !== 'yes' && going !== 'maybe')) {
			return;
		}
		$('<button type="button" class="Q_button Calendars_bring_choose">').text(t.Choose)
			.appendTo($section).on('click', function () {
				tool.choose(info, going, text);
			});
		if (info.allowGuestItems) {
			var $input = $('<input type="text" maxlength="100" name="ownItem">').attr('placeholder', t.AddOwn);
			var $add = $('<button type="button" class="Q_button Calendars_bring_addOwn">').text(text.extensions.Add);
			$add.on('click', function () {
				if ($input.val().trim()) {
					tool.post({ name: 'Calendars/bring', action: 'addItem', title: $input.val() });
				}
			});
			$section.append($('<div class="Calendars_bring_own">').append($input, $add));
		}
	},

	choose: function (info, going, text) {
		var tool = this;
		var state = tool.state;
		var E = Q.Calendars.Extensions;
		var list = E.bringList(info, text);
		E.dialog({
			title: text.extensions.bring.Choose,
			content: list.element,
			ok: text.edit.Save,
			getValue: function () {
				var value = list.getValue();
				if (going === 'yes' && value.items.length < list.required()) {
					Q.alert(text.extensions.ChooseAtLeast.interpolate({ count: list.required() }));
					return;
				}
				return value;
			},
			callback: function (value) {
				if (!value) {
					return;
				}
				Q.req('Calendars/going', ['participant'], function (err, response) {
					var msg = Q.firstErrorMessage(err, response && response.errors);
					if (msg) {
						Q.alert(msg);
					}
					tool.refresh();
				}, {
					method: 'post',
					fields: {
						publisherId: state.publisherId,
						eventId: state.streamName.split('/').pop(),
						going: going,
						extensions: JSON.stringify({ 'Calendars/bring': value })
					}
				});
			}
		});
	},

	_render_fundraise: function ($section, info, data, text) {
		var tool = this;
		var t = text.extensions.fundraise;
		var userId = Q.Users.loggedInUserId();
		if (info.purpose) {
			$section.append($('<div class="Calendars_fundraise_purpose">').text(info.purpose));
		}
		$section.append(
			$('<progress>').attr('max', info.goal).attr('value', Math.min(info.raised, info.goal)),
			$('<div class="Calendars_fundraise_raised">').text(t.Raised.interpolate({ raised: info.raised, goal: info.goal }))
		);
		var $who = $('<div class="Calendars_fundraise_people">').appendTo($section);
		(info.people || []).forEach(function (p) {
			tool._avatar(p.userId, p.amount).appendTo($who);
		});
		if (info.mine) {
			$section.append($('<div class="Calendars_fundraise_mine">').text(t.Yours.interpolate({ amount: info.mine })));
		}
		if (!userId || userId === tool.state.publisherId) {
			return;
		}
		var $amount = $('<input type="number" min="1" name="amount">').attr('placeholder', t.Amount);
		var $give = $('<button type="button" class="Q_button Calendars_fundraise_give">').text(t.Contribute);
		$give.on('click', function () {
			var amount = parseInt($amount.val(), 10);
			if (!(amount > 0)) {
				return $amount.focus();
			}
			Q.confirm(t.Confirm.interpolate({ amount: amount }), function (yes) {
				if (yes) {
					tool.post({ name: 'Calendars/fundraise', action: 'contribute', amount: amount });
				}
			}, { ok: t.Contribute, cancel: text.edit.Cancel });
		});
		$section.append(
			$('<div class="Calendars_fundraise_form">').append($amount, $give),
			$('<div class="Calendars_fundraise_balance">').text(t.Balance.interpolate({ balance: info.balance }))
		);
	},

	post: function (fields) {
		var tool = this;
		Q.Calendars.Extensions.post(tool.state.publisherId, tool.state.streamName, fields, function () {
			tool.refresh();
		});
	},

	editSettings: function (name, info, text) {
		var tool = this;
		var E = Q.Calendars.Extensions;
		var short = name.split('/').pop();
		var form = E.form(name, info, text);
		var $content = $('<div>').append(form.element);
		if (info) {
			$('<button type="button" class="Q_button Calendars_extension_off">')
				.text(text.extensions.TurnOff).appendTo($content)
				.on('click', function () {
					Q.Dialogs.pop();
					Q.confirm(text.extensions.TurnOffConfirm, function (yes) {
						if (yes) {
							tool.post({ name: name, action: 'disable' });
						}
					}, { ok: text.extensions.TurnOff, cancel: text.edit.Cancel });
				});
		}
		E.dialog({
			title: text.extensions[short].Title,
			content: $content,
			ok: text.edit.Save,
			getValue: function () { return form.getValue(); },
			callback: function (settings) {
				if (!settings) {
					return;
				}
				E.confirmNotify(tool.state.publisherId, tool.state.streamName, text, function () {
					tool.post({ name: name, action: info ? 'update' : 'enable', settings: settings });
				});
			}
		});
	}
});

})(Q, Q.jQuery, window);
