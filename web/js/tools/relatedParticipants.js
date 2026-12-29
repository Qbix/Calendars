(function (Q, $, window, undefined) {

/**
 * Lets a customer pick, and save, the people and animals they are registering for an event: kids, pets
 * and anyone else who takes a place. They are streams of the type Calendars/relatedParticipant that the
 * customer publishes (see Calendars_RelatedParticipants). The tool lists the ones the customer has saved,
 * with a tick box for each, and a small form to save another.
 *
 * What the customer reads, such as "Booking for Kids?" or "Add Pet", comes from the labels that apply to the
 * event, availability or service the tool is given (see Calendars_RelatedParticipants::labels). When the
 * labels have one kind the tool names it everywhere. When they have several it asks for the kind
 * of the one being added.
 * @class Calendars/relatedParticipants
 * @constructor
 * @param {Object} [options]
 * @param {String} [options.publisherId] With streamName, the event, availability or service whose labels to use.
 *  Without them the site's default labels apply.
 * @param {String} [options.streamName]
 * @param {String} [options.streamType="Calendars/relatedParticipant"] The type of stream to list, and the relation type
 * @param {Array} [options.selected=[]] Stream names that start ticked
 * @param {Array} [options.locked=[]] Stream names that start ticked and cannot be unticked, such as
 *  related participants already paid for on a booking
 * @param {Boolean} [options.showHeading=false] Set to true to show the heading and hint. A dialog that has its
 *  own heading leaves this off.
 * @param {Q.Event} [options.onChange] Called with the list of ticked related participants, each
 *  {publisherId, streamName, streamType, title, kind}, whenever a tick box changes or one is added
 */
Q.Tool.define("Calendars/relatedParticipants", function (options) {
	var tool = this;
	var state = tool.state;
	state.ticked = {};
	Q.each((state.selected || []).concat(state.locked || []), function (i, name) {
		state.ticked[name] = true;
	});
	Q.addStylesheet("{{Calendars}}/css/relatedParticipants.css");
	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('relatedParticipants', text) || {};
		tool.refresh();
	});
},

{
	publisherId: null,
	streamName: null,
	streamType: "Calendars/relatedParticipant",
	selected: [],
	locked: [],
	showHeading: false,
	onChange: new Q.Event()
},

{
	/**
	 * Load the labels and the customer's related participants, then draw the tool.
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		var state = tool.state;
		var fields = {};
		if (state.publisherId && state.streamName) {
			fields = {publisherId: state.publisherId, streamName: state.streamName};
		}
		Q.req('Calendars/relatedParticipants', [
			'relatedParticipants', 'relatedParticipantLabels', 'relatedParticipantDropOff'
		], function (err, response) {
			var slots = !err && response && response.slots;
			if (!slots || !slots.relatedParticipants) {
				return;
			}
			tool.kinds = slots.relatedParticipantLabels || {};
			tool.dropOff = !!slots.relatedParticipantDropOff;
			tool.draw();
			tool.list(slots.relatedParticipants);
			if (tool.getSelected().length || tool.dropOff) {
				tool.changed();
			}
		}, {fields: fields});
	},

	/**
	 * Draw the heading, the list and the form, in the words of the labels
	 * @method draw
	 */
	draw: function () {
		var tool = this;
		var state = tool.state;
		var text = tool.text;
		var kinds = tool.kinds;
		var keys = Object.keys(kinds);
		var one = keys.length === 1 ? kinds[keys[0]] : null;
		var $element = $(tool.element).empty().attr('data-bare', state.showHeading ? 'false' : 'true');

		if (state.showHeading) {
			$('<h3></h3>').text(one ? text.TitleOne.interpolate({plural: one.plural}) : text.Title).appendTo($element);
			var hint = one ? text.HintOne : text.Hint;
			if (hint) {
				$('<p class="Calendars_relatedParticipants_hint"></p>').text(hint).appendTo($element);
			}
		}
		if (tool.dropOff && state.showHeading && text.DropOffNote) {
			$('<p class="Calendars_relatedParticipants_hint"></p>').text(text.DropOffNote).appendTo($element);
		}
		tool.$list = $('<ul class="Calendars_relatedParticipants_list"></ul>').appendTo($element);
		tool.$empty = $('<p class="Calendars_relatedParticipants_empty"></p>')
			.text(one ? text.NobodyOne.interpolate({plural: Q.Calendars.lowerFirst(one.plural)}) : text.Nobody)
			.hide().appendTo($element);

		var $form = $('<form class="Calendars_relatedParticipants_add"></form>').appendTo($element);
		var $name = $('<input type="text" name="name" maxlength="40" autocomplete="off">')
			.attr('placeholder', one ? text.NameOne.interpolate({singular: one.singular}) : text.Name)
			.appendTo($form);
		var $kind = $('<select name="kind"></select>').appendTo($form);
		Q.each(keys, function (i, kind) {
			var label = kinds[kind];
			$('<option></option>').attr('value', kind)
				.text((label.icon ? label.icon + ' ' : '') + label.singular).appendTo($kind);
		});
		$kind.toggle(!one);
		$('<button type="submit" class="Q_button"></button>')
			.text(one ? text.AddOne.interpolate({singular: one.singular}) : text.Add).appendTo($form);

		$element.on('change', 'input[type=checkbox]', function () {
			var name = $(this).attr('data-streamName');
			state.ticked[name] = this.checked;
			if (this.checked && tool.overMax(name)) {
				// the organizer allows only so many of this kind for one booking
				state.ticked[name] = false;
				this.checked = false;
				var kind = tool.kindOf(name);
				var label = tool.kinds[kind] || {};
				Q.alert(text.MostOfKind.interpolate({max: label.max, plural: Q.Calendars.lowerFirst(label.plural || '')}));
				return;
			}
			tool.changed();
		});
		$form.on('submit', function (e) {
			e.preventDefault();
			var name = $.trim($name.val());
			if (!name) {
				return;
			}
			var fields = {name: name, kind: $kind.val()};
			if (state.publisherId && state.streamName) {
				fields.publisherId = state.publisherId;
				fields.streamName = state.streamName;
			}
			Q.req('Calendars/relatedParticipants', ['relatedParticipants'], function (err, response) {
				var list = !err && response && response.slots && response.slots.relatedParticipants;
				if (!list) {
					return Q.alert(Q.firstErrorMessage(err, response && response.errors) || text.CouldNotAdd);
				}
				var added = Q.first(list.filter(function (r) {
					return r.title.toLowerCase() === name.toLowerCase();
				}));
				if (added) {
					state.ticked[added.streamName] = true;
				}
				$name.val('');
				tool.list(list);
				tool.changed();
			}, {method: 'post', fields: fields});
		});
	},

	/**
	 * Show the customer's related participants as tick boxes. A saved one whose kind the labels
	 * do not offer here stays out of the list, unless it is already ticked or paid for.
	 * @method list
	 * @param {Array} relatedParticipants Each {publisherId, streamName, title, kind}
	 */
	list: function (relatedParticipants) {
		var tool = this;
		var state = tool.state;
		var text = tool.text;
		var kinds = tool.kinds || {};
		tool.$list.empty();
		tool.relatedParticipants = relatedParticipants;
		var shown = 0;
		Q.each(relatedParticipants, function (i, r) {
			var locked = state.locked.indexOf(r.streamName) >= 0;
			var label = kinds[r.kind];
			if (!label && !locked && !state.ticked[r.streamName]) {
				return;
			}
			++shown;
			var $li = $('<li></li>').attr('data-locked', locked ? 'true' : 'false').appendTo(tool.$list);
			var $label = $('<label></label>').appendTo($li);
			$('<input type="checkbox">')
				.attr({'data-publisherId': r.publisherId, 'data-streamName': r.streamName})
				.prop('checked', !!state.ticked[r.streamName] || locked)
				.prop('disabled', locked)
				.appendTo($label);
			$('<span class="Calendars_relatedParticipants_name"></span>').text(r.title).appendTo($label);
			var kindText = locked && text.Paid ? text.Paid : (label ? label.singular : '');
			if (!locked && label && label.priceFactor === 0 && text.Free) {
				kindText += ' · ' + text.Free;
			} else if (!locked && label && label.priceFactor === 0.5 && text.Half) {
				kindText += ' · ' + text.Half;
			}
			$('<span class="Calendars_relatedParticipants_kind"></span>').text(kindText).appendTo($label);
		});
		tool.$empty.toggle(!shown);
	},

	/**
	 * The related participants that are ticked
	 * @method getSelected
	 * @return {Array} Each {publisherId, streamName, streamType, title, kind}
	 */
	getSelected: function () {
		var tool = this;
		var state = tool.state;
		var selected = [];
		Q.each(tool.relatedParticipants || [], function (i, r) {
			if (state.ticked[r.streamName] || state.locked.indexOf(r.streamName) >= 0) {
				selected.push(Q.extend({streamType: state.streamType}, r));
			}
		});
		return selected;
	},

	/**
	 * The kind of a saved related participant
	 * @method kindOf
	 * @param {String} streamName
	 * @return {String}
	 */
	kindOf: function (streamName) {
		var found = null;
		Q.each(this.relatedParticipants || [], function (i, r) {
			if (r.streamName === streamName) {
				found = r.kind;
				return false;
			}
		});
		return found;
	},

	/**
	 * Whether the ticked ones include more of some kind than its maximum for one booking
	 * @method overMax
	 * @param {String} [streamName] If given, only this stream's kind is checked
	 * @return {Boolean}
	 */
	overMax: function (streamName) {
		var tool = this;
		var counts = {};
		Q.each(tool.getSelected(), function (i, r) {
			counts[r.kind] = (counts[r.kind] || 0) + 1;
		});
		var only = streamName ? tool.kindOf(streamName) : null;
		var over = false;
		Q.each(counts, function (kind, count) {
			var max = Q.getObject([kind, 'max'], tool.kinds);
			if (max && count > max && (!only || only === kind)) {
				over = true;
			}
		});
		return over;
	},

	/**
	 * What a place for each of these costs, in full seats: the price factor of the kind of each
	 * @method seatFactor
	 * @param {Array} [selected] Defaults to the ticked ones
	 * @return {Number}
	 */
	seatFactor: function (selected) {
		var tool = this;
		var sum = 0;
		Q.each(selected || tool.getSelected(), function (i, r) {
			var factor = Q.getObject([r.kind, 'priceFactor'], tool.kinds);
			sum += (factor === undefined || factor === null) ? 1 : factor;
		});
		return sum;
	},

	/**
	 * Tell the page that the selection changed
	 * @method changed
	 */
	changed: function () {
		var tool = this;
		Q.handle(tool.state.onChange, tool, [tool.getSelected()]);
	}
}

);

})(Q, Q.jQuery, window);
