/**
 * Calendars/presence tool.
 * What an online event knows about who was there. A person sees their own time in the room, and what the camera on their
 * device measured when the event asked for it, with a receipt the server has signed. A person who runs the event also
 * chooses what is measured and what the hosts see, and sees each person's numbers and the totals (as far as the
 * event lets them), live while the person is in the room.
 *
 * Needs Calendars.Presence (js/presence.js), which it loads.
 *
 * @module Calendars-presence
 * @class Calendars/presence
 */
(function (Q, $, window, undefined) {

/**
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId The event's publisher
 * @param {String} [options.streamName] The event's stream name, or
 * @param {String} [options.eventId] the last part of it
 * @param {Number} [options.refreshSeconds=20] How often the hosts' lists are asked for again
 */
Q.Tool.define("Calendars/presence", function (options) {
	var tool = this;
	var state = tool.state;
	state.streamName = state.streamName || (state.eventId ? 'Calendars/event/' + state.eventId : null);
	if (!state.publisherId || !state.streamName) {
		throw new Q.Error("Calendars/presence: needs publisherId and streamName or eventId");
	}
	state.eventId = state.streamName.split('/').pop();
	tool.live = {};
	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('presence', text) || {};
		Q.addScript('{{Calendars}}/js/presence.js', function () {
			Q.Calendars.Presence.onLive.set(function (message) {
				tool.live[message.userId] = message;
				tool.drawLive();
			}, tool);
			tool.refresh();
			tool.timer = setInterval(function () {
				tool.refresh();
			}, state.refreshSeconds * 1000);
		});
	});
},

{
	publisherId: null,
	streamName: null,
	eventId: null,
	refreshSeconds: 20
},

{
	/**
	 * Ask the server what this person may see, and draw it
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Calendars/presence', ['presence'], function (err, response) {
			var status = !err && response && response.slots && response.slots.presence;
			if (status) {
				tool.status = status;
				tool.draw();
			}
		}, {fields: {publisherId: state.publisherId, eventId: state.eventId}});
	},

	/**
	 * Draw the status the server gave
	 * @method draw
	 */
	draw: function () {
		var tool = this;
		var text = tool.text;
		var status = tool.status;
		var mine = status.mine;
		var $element = $(tool.element);
		// the people who only came see nothing until there is something to see
		var visible = status.canManage || (mine && mine.seconds > 0);
		$element.attr('data-state', visible ? 'shown' : 'hidden');
		if (!visible) {
			$element.empty();
			tool.settingsKey = null;
			return;
		}
		if (!$element.children('.Calendars_presence_title').length) {
			$element.empty();
			$('<h3 class="Calendars_presence_title"></h3>').text(text.Title).appendTo($element);
			$('<div class="Calendars_presence_mine_box"></div>').appendTo($element);
			$('<div class="Calendars_presence_settings_box"></div>').appendTo($element);
			$('<div class="Calendars_presence_people_box"></div>').appendTo($element);
		}
		// the figures and the people are drawn again each time; the form is drawn again only when what it holds has changed on
		// the server, so that a host who is in the middle of changing it does not lose the change to the next refresh
		var $mineBox = $element.children('.Calendars_presence_mine_box').empty();
		var $settingsBox = $element.children('.Calendars_presence_settings_box');
		var $peopleBox = $element.children('.Calendars_presence_people_box').empty();
		if (mine && mine.seconds > 0) {
			tool.drawMine($mineBox);
		}
		if (status.canManage) {
			var key = JSON.stringify(status.settings.track) + status.settings.hostSees;
			if (key !== tool.settingsKey || !$settingsBox.children().length) {
				tool.settingsKey = key;
				$settingsBox.empty();
				tool.drawSettings($settingsBox);
			}
			if (status.people || status.aggregate) {
				tool.drawPeople($peopleBox);
			}
		} else {
			$settingsBox.empty();
		}
	},

	/**
	 * A person's own figures and receipt
	 * @method drawMine
	 * @param {jQuery} $element
	 */
	drawMine: function ($element) {
		var tool = this;
		var text = tool.text;
		var mine = tool.status.mine;
		var $box = $('<div class="Calendars_presence_mine"></div>').appendTo($element);
		$('<p class="Calendars_presence_line"></p>')
			.text(text.InTheRoom.interpolate({time: tool.duration(mine.seconds)})).appendTo($box);
		if (mine.camera) {
			$('<p class="Calendars_presence_line Calendars_presence_figures"></p>').text(text.Figures.interpolate({
				face: tool.percent(mine.face), attention: tool.percent(mine.attention), match: tool.percent(mine.match)
			})).appendTo($box);
		}
		$('<button type="button" class="Q_button Calendars_presence_receipt"></button>')
			.text(text.Receipt).on(Q.Pointer.fastclick, function () {
				tool.showReceipt($box);
				return false;
			}).appendTo($box);
	},

	/**
	 * Get the signed receipt and show it with its check
	 * @method showReceipt
	 * @param {jQuery} $box
	 */
	showReceipt: function ($box) {
		var tool = this;
		var state = tool.state;
		var text = tool.text;
		Q.req('Calendars/presence', ['receipt'], function (err, response) {
			var data = !err && response && response.slots && response.slots.receipt;
			if (!data) {
				return;
			}
			tool.receipt = data;
			$box.find('.Calendars_presence_receipt_text').remove();
			var $text = $('<div class="Calendars_presence_receipt_text"></div>').appendTo($box);
			$('<pre class="Calendars_presence_receipt_json"></pre>').text(JSON.stringify(data.receipt, null, 1)).appendTo($text);
			$('<p class="Calendars_presence_signature"></p>').text(text.Signature.interpolate({signature: data.signature})).appendTo($text);
			Q.req('Calendars/presence', ['result'], function (err, response) {
				var result = !err && response && response.slots && response.slots.result;
				$('<p class="Calendars_presence_check"></p>')
					.attr('data-valid', result && result.valid ? 'true' : 'false')
					.text(result && result.valid ? text.Valid : text.NotValid).appendTo($text);
			}, {method: 'post', fields: {
				publisherId: state.publisherId, eventId: state.eventId, action: 'verify',
				receipt: JSON.stringify(data.receipt), signature: data.signature
			}});
		}, {fields: {publisherId: state.publisherId, eventId: state.eventId}});
	},

	/**
	 * What the event measures and what the hosts see, for the people who run it
	 * @method drawSettings
	 * @param {jQuery} $element
	 */
	drawSettings: function ($element) {
		var tool = this;
		var state = tool.state;
		var text = tool.text;
		var settings = tool.status.settings;
		var $form = $('<form class="Calendars_presence_settings"></form>').appendTo($element);
		$('<p class="Calendars_presence_hint"></p>').text(text.Hint).appendTo($form);
		['face', 'attention', 'match'].forEach(function (what) {
			var $label = $('<label class="Calendars_presence_option"></label>').appendTo($form);
			$('<input type="checkbox" name="track">').val(what).prop('checked', settings.track.indexOf(what) >= 0).appendTo($label);
			$('<span></span>').text(text.track[what]).appendTo($label);
		});
		var $label = $('<label class="Calendars_presence_option Calendars_presence_hostsees"></label>').appendTo($form);
		$('<span></span>').text(text.HostSees).appendTo($label);
		var $select = $('<select name="hostSees"></select>').appendTo($label);
		['both', 'each', 'aggregate'].forEach(function (value) {
			$('<option></option>').val(value).text(text.hostSees[value]).prop('selected', settings.hostSees === value).appendTo($select);
		});
		var $save = $('<button type="submit" class="Q_button Calendars_presence_save"></button>').text(text.Save).appendTo($form);
		$form.on('submit', function () {
			var track = [];
			$form.find('input[name=track]:checked').each(function () {
				track.push($(this).val());
			});
			$save.prop('disabled', true);
			Q.req('Calendars/presence', ['presence'], function (err, response) {
				$save.prop('disabled', false);
				var status = !err && response && response.slots && response.slots.presence;
				if (status) {
					tool.status = status;
					tool.draw();
				}
			}, {method: 'post', fields: {
				publisherId: state.publisherId, eventId: state.eventId, action: 'configure',
				track: JSON.stringify(track), hostSees: $select.val()
			}});
			return false;
		});
	},

	/**
	 * Each person and the totals, as far as the event lets the hosts see them
	 * @method drawPeople
	 * @param {jQuery} $element
	 */
	drawPeople: function ($element) {
		var tool = this;
		var text = tool.text;
		var status = tool.status;
		var $box = $('<div class="Calendars_presence_people"></div>').appendTo($element);
		if (status.aggregate) {
			var a = status.aggregate;
			var $total = $('<p class="Calendars_presence_aggregate"></p>').appendTo($box);
			$total.text(text.Aggregate.interpolate({
				people: a.people, present: a.present, time: tool.duration(a.seconds),
				face: a.face == null ? '-' : tool.percent(a.face),
				attention: a.attention == null ? '-' : tool.percent(a.attention),
				match: a.match == null ? '-' : tool.percent(a.match)
			}));
		}
		if (status.people) {
			var $list = $('<ul class="Calendars_presence_list"></ul>').appendTo($box);
			status.people.forEach(function (p) {
				var $li = $('<li class="Calendars_presence_person"></li>').attr('data-user-id', p.userId)
					.attr('data-present', p.present ? 'true' : 'false').appendTo($list);
				$('<span class="Calendars_presence_name"></span>').text(p.name).appendTo($li);
				$('<span class="Calendars_presence_time"></span>').text(tool.duration(p.seconds)).appendTo($li);
				if (p.camera) {
					['face', 'attention', 'match'].forEach(function (what) {
						$('<span class="Calendars_presence_bar"></span>').attr('data-what', what)
							.attr('title', text.track[what] + ' ' + tool.percent(p[what]))
							.append($('<i></i>').css('width', tool.percent(p[what]))).appendTo($li);
					});
				}
				$('<span class="Calendars_presence_live"></span>').appendTo($li);
			});
		}
		tool.drawLive();
	},

	/**
	 * Show the numbers of this second next to the people who are in the room
	 * @method drawLive
	 */
	drawLive: function () {
		var tool = this;
		var text = tool.text;
		$('.Calendars_presence_person', tool.element).each(function () {
			var $li = $(this);
			var live = tool.live[$li.attr('data-user-id')];
			var fresh = live && Date.now() - live.at < 5000;
			var parts = [];
			if (fresh) {
				if (live.f !== null && live.f !== undefined) { parts.push(text.track.face + ' ' + (live.f ? '1' : '0')); }
				if (live.a !== null && live.a !== undefined) { parts.push(text.track.attention + ' ' + (live.a ? '1' : '0')); }
				if (live.m !== null && live.m !== undefined) { parts.push(text.track.match + ' ' + live.m); }
			}
			$li.find('.Calendars_presence_live').text(parts.join(' · ')).attr('data-fresh', fresh ? 'true' : 'false');
		});
	},

	duration: function (seconds) {
		var minutes = Math.floor(seconds / 60);
		return minutes >= 1 ? minutes + ' min ' + (seconds % 60) + ' s' : seconds + ' s';
	},

	percent: function (fraction) {
		return Math.round((fraction || 0) * 100) + '%';
	},

	Q: {
		beforeRemove: function () {
			clearInterval(this.timer);
		}
	}
});

})(Q, Q.jQuery, window);
