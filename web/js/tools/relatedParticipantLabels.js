(function (Q, $, window, undefined) {

/**
 * Lets an organizer say who can be registered for a booking besides the customer, and how they are named
 * and priced: kids at a daycare, pets at a groomer, Pioneers in a club. It is for the form of a service,
 * an availability or an event. The set it edits is stored in the attribute "relatedParticipantLabels" of that
 * stream (see Calendars_RelatedParticipants), and the drop-off setting in "dropOff".
 *
 * Each kind has a name in the singular and the plural, an icon, a price (full, half or free) and an
 * optional most-per-booking. The tool does not save anything. The form that holds it asks
 * for value() or fields() when it saves.
 * @class Calendars/relatedParticipantLabels
 * @constructor
 * @param {Object} [options]
 * @param {Object} [options.labels] The stream's own set, a map from kind to
 *  {singular, plural, icon, priceFactor, max}. Leave it out if the stream has none and follows the one above.
 * @param {Boolean} [options.dropOff] The stream's own drop-off setting, if it has one
 * @param {Object} [options.inherited] The set that applies when the stream has none of its own, to show it
 * @param {String} [options.inheritedFrom="site"] Where that set comes from: "service", "availability" or "site"
 * @param {Q.Event} [options.onChange] Called with the value whenever something changes
 */
Q.Tool.define("Calendars/relatedParticipantLabels", function (options) {
	var tool = this;
	var state = tool.state;
	Q.addStylesheet("{{Calendars}}/css/relatedParticipants.css");
	tool.mode = Q.isEmpty(state.labels) ? 'inherit' : 'own';
	tool.dropOff = !!state.dropOff;
	tool.rows = [];
	Q.each(state.labels || {}, function (kind, row) {
		tool.rows.push(Q.extend({kind: kind}, row));
	});
	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('relatedParticipants.Editor', text) || {};
		tool.draw();
	});
},

{
	labels: null,
	dropOff: null,
	inherited: null,
	inheritedFrom: 'site',
	onChange: new Q.Event()
},

{
	/**
	 * Draw the tool from what it holds
	 * @method draw
	 */
	draw: function () {
		var tool = this;
		var state = tool.state;
		var text = tool.text;
		var $el = $(tool.element).empty().addClass('Calendars_relatedParticipantLabels');

		$('<h4></h4>').text(text.Title || '').appendTo($el);
		$('<p class="Calendars_relatedParticipantLabels_hint"></p>').text(text.Hint || '').appendTo($el);

		var from = text['InheritFrom' + {
			service: 'Service', availability: 'Availability', site: 'Site'
		}[state.inheritedFrom || 'site']] || '';
		var $mode = $('<select name="words"></select>')
			.append($('<option value="inherit"></option>').text((text.Inherit || '').interpolate({from: from})))
			.append($('<option value="own"></option>').text(text.Own || ''))
			.val(tool.mode)
			.on('change', function () {
				tool.read();
				tool.mode = $mode.val();
				if (tool.mode === 'own' && !tool.rows.length) {
					// start from what applies now, so the organizer changes it instead of typing it all
					Q.each(state.inherited || {}, function (kind, row) {
						tool.rows.push(Q.extend({kind: kind}, row));
					});
					if (!tool.rows.length) {
						tool.rows.push({kind: '', singular: '', plural: '', icon: '', priceFactor: 1, max: null});
					}
				}
				tool.draw();
				tool.changed();
			});
		$('<label class="Calendars_relatedParticipantLabels_words"></label>')
			.append($('<span></span>').text(text.Words || ''))
			.append($mode)
			.appendTo($el);

		if (tool.mode === 'inherit') {
			var names = [];
			Q.each(state.inherited || {}, function (kind, row) {
				names.push(row.plural || row.singular);
			});
			if (names.length) {
				$('<p class="Calendars_relatedParticipantLabels_uses"></p>')
					.text((text.Uses || '').interpolate({names: names.join(', ')}))
					.appendTo($el);
			}
			return;
		}

		var $rows = $('<div class="Calendars_relatedParticipantLabels_rows"></div>').appendTo($el);
		Q.each(tool.rows, function (i, row) {
			$rows.append(tool.drawRow(row));
		});
		var $add = $('<button type="button" class="Q_button Calendars_relatedParticipantLabels_add"></button>')
			.text(text.AddKind || '')
			.on(Q.Pointer.fastclick, function () {
				tool.read();
				if (tool.rows.length >= 8) {
					return alert(text.TooMany || '');
				}
				tool.rows.push({kind: '', singular: '', plural: '', icon: '', priceFactor: 1, max: null});
				tool.draw();
				tool.changed();
				$('.Calendars_relatedParticipantLabels_row:last .singular', $el).focus();
			})
			.appendTo($el);
		$('<p class="Calendars_relatedParticipantLabels_hint"></p>').text(text.Empty || '').appendTo($el);

		var $dropOff = $('<input type="checkbox" name="dropOff">').prop('checked', tool.dropOff)
			.on('change', function () {
				tool.dropOff = $dropOff.is(':checked');
				tool.changed();
			});
		$('<label class="Calendars_relatedParticipantLabels_dropOff"></label>')
			.append($dropOff)
			.append($('<span></span>').text(text.DropOff || ''))
			.appendTo($el);
		$('<p class="Calendars_relatedParticipantLabels_hint"></p>').text(text.DropOffHint || '').appendTo($el);
	},

	/**
	 * One row of the editor: icon, the two names, price and the most per booking
	 * @method drawRow
	 * @param {Object} row
	 * @return {jQuery}
	 */
	drawRow: function (row) {
		var tool = this;
		var text = tool.text;
		var $row = $('<div class="Calendars_relatedParticipantLabels_row"></div>').attr('data-kind', row.kind || '');
		var change = function () {
			tool.changed();
		};
		$('<input type="text" class="icon" maxlength="8">')
			.attr({placeholder: '🙂', 'aria-label': text.Icon || ''}).val(row.icon || '')
			.on('input', change).appendTo($row);
		$('<input type="text" class="singular" maxlength="30">')
			.attr({placeholder: text.One || '', 'aria-label': text.One || ''}).val(row.singular || '')
			.on('input', change).appendTo($row);
		$('<input type="text" class="plural" maxlength="30">')
			.attr({placeholder: text.Many || '', 'aria-label': text.Many || ''}).val(row.plural || '')
			.on('input', change).appendTo($row);
		var factor = parseFloat(row.priceFactor);
		$('<select class="price"></select>').attr('aria-label', text.Price || '')
			.append($('<option value="1"></option>').text(text.Full || ''))
			.append($('<option value="0.5"></option>').text(text.HalfPrice || ''))
			.append($('<option value="0"></option>').text(text.FreeOfCharge || ''))
			.val(isNaN(factor) ? '1' : String(factor))
			.on('change', change).appendTo($row);
		$('<input type="number" class="max" min="1" max="20" step="1">')
			.attr({placeholder: text.Max || '', 'aria-label': text.Max || ''}).val(row.max || '')
			.on('input', change).appendTo($row);
		$('<button type="button" class="remove"></button>')
			.attr({'aria-label': text.Remove || '', title: text.Remove || ''}).text('×')
			.on(Q.Pointer.fastclick, function () {
				tool.read();
				var index = $row.index();
				tool.rows.splice(index, 1);
				tool.draw();
				tool.changed();
			}).appendTo($row);
		return $row;
	},

	/**
	 * Copy what is typed in the rows into tool.rows, keeping the kind each row started with
	 * @method read
	 */
	read: function () {
		var tool = this;
		var rows = [];
		$('.Calendars_relatedParticipantLabels_row', tool.element).each(function () {
			var $row = $(this);
			var max = parseInt($('.max', $row).val(), 10);
			rows.push({
				kind: $row.attr('data-kind') || '',
				icon: $('.icon', $row).val().trim(),
				singular: $('.singular', $row).val().trim(),
				plural: $('.plural', $row).val().trim(),
				priceFactor: parseFloat($('.price', $row).val()),
				max: isNaN(max) ? null : Math.max(1, Math.min(20, max))
			});
		});
		if (tool.mode === 'own' && $('.Calendars_relatedParticipantLabels_row', tool.element).length) {
			tool.rows = rows;
		}
	},

	/**
	 * A key for a new kind, made from its name: lower case letters and digits, not used by another row
	 * @method makeKey
	 * @param {String} name
	 * @param {Object} used Keys taken so far
	 * @return {String}
	 */
	makeKey: function (name, used) {
		var key = name.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 18);
		if (!/^[a-z]/.test(key)) {
			key = 'kind' + (key ? '_' + key : '');
		}
		var candidate = key;
		for (var i = 2; used[candidate]; ++i) {
			candidate = key + i;
		}
		return candidate;
	},

	/**
	 * What the form saves
	 * @method value
	 * @return {Object} {labels, dropOff}. Both are null when the stream follows the one above it, and labels
	 *  never has a row without a singular name.
	 */
	value: function () {
		var tool = this;
		tool.read();
		if (tool.mode !== 'own') {
			return {labels: null, dropOff: null};
		}
		var labels = {};
		var used = {};
		Q.each(tool.rows, function (i, row) {
			if (row.kind) {
				used[row.kind] = true;
			}
		});
		Q.each(tool.rows, function (i, row) {
			if (!row.singular) {
				return;
			}
			var kind = row.kind || tool.makeKey(row.singular, used);
			used[kind] = true;
			labels[kind] = {
				singular: row.singular,
				plural: row.plural || (row.singular + 's'),
				icon: row.icon || '',
				priceFactor: isNaN(row.priceFactor) ? 1 : row.priceFactor,
				max: row.max || null
			};
		});
		if (Q.isEmpty(labels)) {
			return {labels: null, dropOff: null};
		}
		return {labels: labels, dropOff: !!tool.dropOff};
	},

	/**
	 * The request fields for a form that saves this: always present, so that going back to "same as" removes
	 * the stream's own set. relatedParticipantLabels is JSON.
	 * @method fields
	 * @return {Object}
	 */
	fields: function () {
		var value = this.value();
		var fields = {relatedParticipantLabels: JSON.stringify(value.labels || {})};
		if (value.dropOff !== null) {
			fields.dropOff = value.dropOff ? 'true' : 'false';
		}
		return fields;
	},

	/**
	 * Say where the words come from when the stream has none of its own, and show them.
	 * @method inheritFrom
	 * @param {Streams_Stream|null} stream The service or availability above this one. Without one, the site's default applies.
	 * @param {String} from "service" or "availability", for the label "Same as the service"
	 */
	inheritFrom: function (stream, from) {
		var tool = this;
		var state = tool.state;
		var own = stream && stream.getAttribute('relatedParticipantLabels');
		var show = function () {
			if (tool.text && tool.mode === 'inherit') {
				tool.draw();
			}
		};
		if (own && !Q.isEmpty(own)) {
			state.inherited = own;
			state.inheritedFrom = from;
			return show();
		}
		Q.req('Calendars/relatedParticipants', ['relatedParticipantLabels'], function (err, response) {
			var set = !err && response && response.slots && response.slots.relatedParticipantLabels;
			state.inherited = set || {};
			state.inheritedFrom = 'site';
			show();
		});
	},

	/**
	 * @method changed
	 */
	changed: function () {
		Q.handle(this.state.onChange, this, [this.value()]);
	}
});

})(Q, Q.jQuery, window);
