(function (Q, $, window, undefined) {

/**
 * Lets the host and admins of an event change it: a pencil on each section,
 * and a warning before guests are notified. Also asks guests to confirm
 * after the time or place has changed.
 * @class Calendars/event/edit
 * @constructor
 * @param {Object} options
 * @param {Q.Streams.Stream} options.stream the event
 * @param {Boolean} options.isAdmin
 */
Q.Tool.define("Calendars/event/edit", function () {
	var tool = this;
	Q.addScript('{{Calendars}}/js/extensions.js', function () {
		Q.Calendars.Extensions.text(function (text) {
			if (tool.removed) {
				return;
			}
			tool.textEvent = text;
			tool.render();
		});
	});
}, {
	stream: null,
	isAdmin: false
}, {
	render: function () {
		var tool = this;
		var state = tool.state;
		var stream = state.stream;
		var text = tool.textEvent;
		var $event = $(tool.element).closest('.Calendars_event_tool');
		var started = parseInt(stream.getAttribute('startTime')) * 1000 <= Date.now();
		var locked = stream.getAttribute('lockedFields') || [];
		$(tool.element).empty();

		var participant = stream.participant;
		var userId = Q.Users.loggedInUserId();
		if (userId && !started) {
			stream.getParticipant(userId, function (err, p) {
				if (p && p.state !== 'left'
				&& p.getExtra('reconfirm') && p.getExtra('going') !== 'no') {
					tool._askToConfirm(p.getExtra('going'));
				}
			});
		}

		if (!state.isAdmin || started) {
			return;
		}

		function _pencil($target, section) {
			if (!$target.length || locked.indexOf(section) >= 0) {
				return false;
			}
			$target.find('.Calendars_pencil[data-section="' + section + '"]').remove();
			$('<button type="button" class="Calendars_pencil">')
				.attr('data-section', section)
				.attr('aria-label', text.edit.Edit + ': ' + text.edit.sections[section])
				.text('✎')
				.appendTo($target)
				.on('click', function (e) {
					e.preventDefault();
					e.stopPropagation();
					tool.edit(section);
				});
			return true;
		}

		var rows = {
			time: $event.find('.Q_aspect_when'),
			location: $event.find('.Q_aspect_where'),
			capacity: $event.find('.Calendars_participants_info').not('.Calendars_payment')
		};
		var $tools = $('<div class="Calendars_event_hostTools">')
			.append($('<h3>').text(text.edit.HostTools));
		['time', 'location', 'online', 'links', 'capacity'].forEach(function (section) {
			if (rows[section] && _pencil(rows[section], section)) {
				return;
			}
			if (locked.indexOf(section) >= 0) {
				return;
			}
			var $row = $('<div class="Calendars_event_hostRow">').attr('data-section', section)
				.append($('<span>').text(text.edit.sections[section])).appendTo($tools);
			_pencil($row, section);
		});
		var lockable = ['time', 'location', 'online', 'links', 'capacity', 'title', 'description']
			.filter(function (s) { return locked.indexOf(s) < 0; });
		if (lockable.length) {
			var $lock = $('<div class="Calendars_event_hostRow" data-section="locks">')
				.append($('<span>').text(text.edit.LockMore)).appendTo($tools);
			$('<button type="button" class="Calendars_pencil" data-section="locks">')
				.attr('aria-label', text.edit.LockMore).text('✎').appendTo($lock)
				.on('click', function () {
					tool.lock(lockable);
				});
		}
		$(tool.element).append($tools);
	},

	_askToConfirm: function (going) {
		var tool = this;
		var text = tool.textEvent;
		var $event = $(tool.element).closest('.Calendars_event_tool');
		$event.find('.Calendars_reconfirm').remove();
		var $banner = $('<div class="Calendars_reconfirm" role="status">')
			.append($('<div>').text(text.edit.Reconfirm));
		$('<button type="button" class="Q_button Calendars_reconfirm_yes">')
			.text(text.edit.StillComing).appendTo($banner)
			.on('click', function () {
				var stream = tool.state.stream;
				Q.req('Calendars/going', ['participant'], function (err, response) {
					var msg = Q.firstErrorMessage(err, response && response.errors);
					if (msg) {
						return Q.alert(msg);
					}
					$banner.remove();
				}, {
					method: 'post',
					fields: {
						publisherId: stream.fields.publisherId,
						eventId: stream.fields.name.split('/').pop(),
						going: going
					}
				});
			});
		$('<button type="button" class="Q_button Calendars_reconfirm_no">')
			.text(text.edit.CantCome).appendTo($banner)
			.on('click', function () {
				var eventTool = Q.Tool.from($event[0], 'Calendars/event');
				eventTool.going('no', function (ok) {
					if (ok) {
						$banner.remove();
					}
				});
			});
		$event.find('.Calendars_info').first().prepend($banner);
	},

	edit: function (section) {
		var tool = this;
		var stream = tool.state.stream;
		var text = tool.textEvent;
		var t = text.edit;
		var $content = $('<div class="Calendars_edit_form">').attr('data-section', section);
		var getValue;

		function _field(label, $input) {
			$content.append($('<label class="Calendars_field">').text(label).append($input));
			return $input;
		}
		function _text(name, label) {
			return _field(label, $('<input type="url">').attr('name', name)
				.val(stream.getAttribute(name) || ''));
		}

		if (section === 'time') {
			var local = stream.getAttribute('localStartDateTime') || '';
			var length = stream.getAttribute('endTime') - stream.getAttribute('startTime');
			var $start = _field(t.Start, $('<input type="datetime-local" name="localStartDateTime">')
				.val(local.replace(' ', 'T').substring(0, 16)));
			var $h = _field(t.Hours, $('<input type="number" min="0" max="168" name="hours">')
				.val(Math.floor(length / 3600)));
			var $m = _field(t.Minutes, $('<input type="number" min="0" max="59" name="minutes">')
				.val(Math.round(length % 3600 / 60)));
			getValue = function () {
				if (!$start.val()) {
					return;
				}
				return {
					localStartDateTime: $start.val().replace('T', ' '),
					duration: (parseInt($h.val()) || 0) + ':' + (parseInt($m.val()) || 0)
				};
			};
		} else if (section === 'location') {
			var current = Q.Places.Location.fromStream(stream) || {};
			var chosen = null;
			var $picker = $('<div>').tool('Places/location', {
				showCurrent: false,
				showAreas: true
			}, 'edit' + Date.now()).appendTo($content);
			$content.prepend($('<div class="Calendars_edit_current">')
				.text([current.venue, current.address].filter(Boolean).join(', ')));
			getValue = function () {
				var picker = Q.Tool.from($picker[0], 'Places/location');
				if (!picker) {
					return;
				}
				// A saved place is known from its preview as soon as it is picked,
				// without waiting for the geocoder to answer.
				var placeId = Q.getObject('state.location.placeId', picker);
				var selected = picker.$('.Streams_preview_tool.Q_selected')[0];
				if (selected) {
					placeId = Q.Tool.from(selected, 'Streams/preview').state.streamName;
				} else if (!placeId) {
					placeId = Q.getObject('addressTool.place.id', picker);
				}
				if (!placeId) {
					return;
				}
				var value = { placeId: placeId.split('/').pop() };
				var areas = picker.$('.Places_areas_tool')[0];
				areas = areas && Q.Tool.from(areas, 'Places/areas');
				if (areas && areas.state.areaSelected) {
					value.areaSelected = JSON.stringify(areas.state.areaSelected);
				}
				return value;
			};
		} else if (section === 'online') {
			var $tc = _text('teleconference', t.Link);
			getValue = function () { return { teleconference: $tc.val() }; };
		} else if (section === 'links') {
			var $info = _text('eventUrl', t.InfoLink);
			var $tickets = _text('ticketsUrl', t.TicketsLink);
			getValue = function () {
				return { eventUrl: $info.val(), ticketsUrl: $tickets.val() };
			};
		} else if (section === 'capacity') {
			var $min = _field(t.Min, $('<input type="number" min="0" name="peopleMin">')
				.val(stream.getAttribute('peopleMin')));
			var $max = _field(t.Max, $('<input type="number" min="1" name="peopleMax">')
				.val(stream.getAttribute('peopleMax')));
			getValue = function () {
				return { peopleMin: $min.val(), peopleMax: $max.val() };
			};
		}

		var E = Q.Calendars.Extensions;
		E.dialog({
			title: t.sections[section],
			content: $content,
			ok: t.Save,
			getValue: getValue,
			callback: function (value) {
				if (!value) {
					return;
				}
				E.confirmNotify(stream.fields.publisherId, stream.fields.name, text, function () {
					tool.save(value);
				});
			}
		});
		setTimeout(function () {
			Q.activate($content[0]);
		}, 0);
	},

	lock: function (sections) {
		var tool = this;
		var text = tool.textEvent;
		var $content = $('<div class="Calendars_edit_form" data-section="locks">');
		sections.forEach(function (s) {
			$content.append($('<label class="Calendars_check">').append(
				$('<input type="checkbox">').val(s),
				$('<span>').text(text.edit.sections[s])
			));
		});
		Q.Calendars.Extensions.dialog({
			title: text.edit.LockMore,
			content: $content,
			ok: text.edit.Save,
			getValue: function () {
				var locks = $content.find('input:checked').map(function () {
					return this.value;
				}).get();
				return locks.length ? { lockedFields: locks.join(',') } : undefined;
			},
			callback: function (value) {
				if (value) {
					tool.save(value);
				}
			}
		});
	},

	save: function (value) {
		var tool = this;
		var stream = tool.state.stream;
		Q.req('Calendars/edit', ['changes'], function (err, response) {
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				return Q.alert(msg);
			}
			var $event = $(tool.element).closest('.Calendars_event_tool');
			var eventTool = Q.Tool.from($event[0], 'Calendars/event');
			eventTool && eventTool.reload();
		}, {
			method: 'post',
			fields: Q.extend({
				publisherId: stream.fields.publisherId,
				streamName: stream.fields.name
			}, value)
		});
	}
});

})(Q, Q.jQuery, window);
