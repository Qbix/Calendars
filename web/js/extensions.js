/**
 * Shared by the event composer, the event tool and the RSVP flow:
 * settings forms for event extensions, and the dialog shown when answering.
 * @module Calendars
 */
(function (Q, $) {

var Calendars = Q.Calendars;
var E = Calendars.Extensions = Calendars.Extensions || {};

E.text = function (callback) {
	Q.Text.get('Calendars/content', function (err, text) {
		callback(text.event);
	});
};

E.fetch = function (publisherId, streamName, callback) {
	Q.req('Calendars/extensions', ['data'], function (err, response) {
		var msg = Q.firstErrorMessage(err, response && response.errors);
		callback(msg, msg ? null : response.slots.data);
	}, { fields: { publisherId: publisherId, streamName: streamName } });
};

E.post = function (publisherId, streamName, fields, callback) {
	Q.req('Calendars/extensions', ['result'], function (err, response) {
		var msg = Q.firstErrorMessage(err, response && response.errors);
		if (msg) {
			Q.alert(msg);
		}
		Q.handle(callback, null, [msg]);
	}, {
		method: 'post',
		fields: Q.extend({ publisherId: publisherId, streamName: streamName }, fields)
	});
};

E.parseItems = function (value, existing) {
	var names = {};
	(existing || []).forEach(function (item) {
		names[item.title] = item.name;
	});
	return value.split('\n').map(function (line) {
		line = line.trim();
		var m = line.match(/^(.*\S)\s+[x×]\s*(\d+)$/i);
		var title = m ? m[1] : line;
		return { name: names[title], title: title, howMany: m ? parseInt(m[2], 10) : 0 };
	}).filter(function (item) {
		return item.title;
	});
};

/**
 * Warn that a change will notify people, before making it
 */
E.confirmNotify = function (publisherId, streamName, text, callback) {
	E.fetch(publisherId, streamName, function (err, data) {
		var count = data ? data.notifyCount : 0;
		if (!count) {
			return callback();
		}
		var message = count === 1
			? text.edit.ConfirmOne
			: text.edit.Confirm.interpolate({ count: count });
		Q.confirm(message, function (yes) {
			if (yes) {
				callback();
			}
		}, { title: text.edit.ConfirmTitle, ok: text.edit.Change, cancel: text.edit.Cancel });
	});
};

/**
 * Settings inputs for one extension
 * @return {Object} with "element" (jQuery) and "getValue"
 */
E.form = function (name, settings, text) {
	var t = text.extensions;
	var $el = $('<div class="Calendars_extension_form">').attr('data-extension', name);
	settings = settings || {};
	if (name === 'Calendars/bring') {
		var $items = $('<textarea rows="4" name="bringItems">').val(
			(settings.items || []).map(function (i) {
				return i.title + (i.howMany ? ' x' + i.howMany : '');
			}).join('\n')
		);
		var $min = $('<select name="minPerPerson">');
		[0, 1, 2].forEach(function (n) {
			$min.append($('<option>').val(n).text(n));
		});
		$min.val(settings.minPerPerson || 0);
		var $guest = $('<input type="checkbox" name="allowGuestItems">')
			.prop('checked', !!settings.allowGuestItems);
		$el.append(
			$('<label class="Calendars_field">').text(t.bring.Items).append($items),
			$('<label class="Calendars_field">').text(t.bring.MinPerPerson).append($min),
			$('<label class="Calendars_check">').append($guest, $('<span>').text(t.bring.AllowGuestItems))
		);
		return {
			element: $el,
			getValue: function () {
				return {
					items: E.parseItems($items.val(), settings.items),
					minPerPerson: $min.val(),
					allowGuestItems: $guest.prop('checked') ? 1 : 0
				};
			}
		};
	}
	var $goal = $('<input type="number" min="1" name="goal">').val(settings.goal || '');
	var $purpose = $('<input type="text" maxlength="100" name="purpose">').val(settings.purpose || '');
	$el.append(
		$('<label class="Calendars_field">').text(t.fundraise.Goal).append($goal),
		$('<label class="Calendars_field">').text(t.fundraise.Purpose).append($purpose)
	);
	return {
		element: $el,
		getValue: function () {
			return { goal: $goal.val(), purpose: $purpose.val() };
		}
	};
};

/**
 * A dialog with a form and one confirming button.
 * The callback gets null if it was closed without confirming.
 * @param {Object} options
 * @param {String} options.title
 * @param {jQuery} options.content
 * @param {String} options.ok
 * @param {Function} options.getValue return undefined to keep the dialog open
 * @param {Function} options.callback
 */
E.dialog = function (options) {
	var result = null;
	// the body scrolls, and the button stays at the bottom of the dialog
	var $body = $('<div class="Calendars_dialog_body">').append(options.content);
	var $content = $('<div class="Calendars_extension_dialog">').append($body);
	var $ok = $('<button class="Q_button Calendars_dialog_ok" type="button">').text(options.ok);
	$content.append($ok);
	$ok.on('click', function () {
		var value = options.getValue();
		if (value === undefined) {
			return;
		}
		result = value;
		Q.Dialogs.pop();
	});
	Q.Dialogs.push({
		title: options.title,
		emoji: options.emoji || '🧩',
		className: 'Calendars_extension_dialog_container',
		content: $content[0],
		destroyOnClose: true,
		onClose: function () {
			setTimeout(function () {
				options.callback(result);
			}, 0);
		}
	});
};

/**
 * The checklist of things to bring
 */
E.bringList = function (data, text) {
	var t = text.extensions.bring;
	var userId = Q.Users.loggedInUserId();
	var $el = $('<div class="Calendars_bring_choices">');
	data.items.forEach(function (item) {
		var mine = item.claims.filter(function (c) { return c.userId === userId; })[0];
		var full = !mine && item.howMany && item.claims.length >= item.howMany;
		var $check = $('<input type="checkbox">').val(item.name)
			.prop('checked', !!mine).prop('disabled', !!full);
		var $note = $('<input type="text" maxlength="100" class="Calendars_bring_note">')
			.attr('placeholder', t.Note).val(mine ? mine.note : '').prop('hidden', !mine);
		$check.on('change', function () {
			$note.prop('hidden', !this.checked);
		});
		var suffix = full ? ' (' + t.Full + ')'
			: (item.howMany ? ' (' + t.Count.interpolate({
				claimed: item.claims.length, howMany: item.howMany
			}) + ')' : '');
		$el.append($('<div class="Calendars_bring_choice">').append(
			$('<label class="Calendars_check">').append($check, $('<span>').text(item.title + suffix)),
			$note
		));
	});
	return {
		element: $el,
		getValue: function () {
			var items = [];
			$el.find('.Calendars_bring_choice').each(function () {
				var $c = $(this).find('input[type=checkbox]');
				if ($c.prop('checked')) {
					items.push({ name: $c.val(), note: $(this).find('.Calendars_bring_note').val() });
				}
			});
			return { items: items };
		},
		required: function () {
			var open = $el.find('input[type=checkbox]:not(:disabled)').length;
			return Math.min(open, data.minPerPerson);
		}
	};
};

})(Q, Q.jQuery);
