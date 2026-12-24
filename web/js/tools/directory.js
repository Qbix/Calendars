/**
 * Calendars/directory tool.
 * Search for services, or for the providers that offer them. Every search runs on the server, so it covers all the
 * services and not only the ones a page has loaded: words, interest, distance from where the person is, rating,
 * price, free ones, and ones that are in demand.
 *
 * @module Calendars-directory
 * @class Calendars/directory
 */
(function (Q, $, window, undefined) {

Q.Calendars = Q.Calendars || {};

/**
 * Helpers for drawing a service the way the directory and the provider page list it
 * @class Q.Calendars.Directory
 */
Q.Calendars.Directory = {
	/**
	 * A card for one item of a search
	 * @method card
	 * @static
	 * @param {Object} item A service as Calendars_Directory::search() gives it
	 * @param {Object} text The texts under "provider"
	 * @return {jQuery}
	 */
	card: function (item, text) {
		var tag = item.bookUrl ? '<a></a>' : '<div></div>';
		var $card = $(tag).addClass('Calendars_directory_card');
		if (item.bookUrl) {
			$card.attr('href', item.bookUrl);
		}
		var $image = $('<span class="Calendars_directory_card_image"></span>').appendTo($card);
		if (item.icon) {
			$image.css('background-image', 'url("' + item.icon + '")');
		}
		var $body = $('<span class="Calendars_directory_card_body"></span>').appendTo($card);
		$('<span class="Calendars_directory_card_title"></span>').text(item.title).appendTo($body);
		if (item.providerName) {
			$('<span class="Calendars_directory_card_provider"></span>').text(item.providerName).appendTo($body);
		}
		if (item.content) {
			$('<span class="Calendars_directory_card_text"></span>').text(item.content).appendTo($body);
		}
		var $meta = $('<span class="Calendars_directory_card_meta"></span>').appendTo($body);
		$('<span class="Calendars_provider_chip Calendars_directory_price"></span>')
			.text(item.free ? text.Free : text.Credits.interpolate({amount: item.price}))
			.appendTo($meta);
		if (item.online) {
			$('<span class="Calendars_provider_chip Calendars_directory_online"></span>').text(text.Online).appendTo($meta);
		}
		if (item.distance !== null && item.distance !== undefined) {
			$('<span class="Calendars_provider_chip Calendars_directory_distance"></span>')
				.text(text.Away.interpolate({distance: Q.Calendars.Directory.distance(item.distance)})).appendTo($meta);
		}
		if (item.rating && item.rating.count) {
			$('<span class="Calendars_provider_chip Calendars_directory_rating"></span>')
				.text('\u2605 ' + item.rating.average + ' (' + item.rating.count + ')').appendTo($meta);
		}
		if (item.inDemand) {
			$('<span class="Calendars_provider_chip Calendars_provider_indemand"></span>').text(text.InDemand).appendTo($meta);
		}
		return $card;
	},

	/**
	 * A distance in meters, in words
	 * @method distance
	 * @static
	 * @param {Number} meters
	 * @return {String}
	 */
	distance: function (meters) {
		return meters < 1000 ? Math.round(meters / 10) * 10 + ' m' : (meters / 1000).toFixed(meters < 10000 ? 1 : 0) + ' km';
	}
};

/**
 * @constructor
 * @param {Object} [options]
 * @param {String} [options.view="services"] "services" or "providers"
 * @param {Boolean} [options.facets] Whether to show the interests found among the results, to filter by
 * @param {Number} [options.limit] How many results to ask for at a time
 * @param {String} [options.providerId] Only this provider's services
 * @param {Object} [options.fields] Filters to start with, such as {inDemand: true}
 * @param {Q.Event} [options.onResults] Called with what the server sent, after each search
 */
Q.Tool.define("Calendars/directory", function (options) {
	var tool = this;
	var state = tool.state;
	tool.seq = 0;
	tool.near = null;
	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('provider', text) || {};
		tool.dtext = Q.getObject('directory', text) || {};
		tool.draw();
		tool.search(true);
	});
},

{
	view: 'services',
	facets: false,
	limit: null,
	providerId: null,
	fields: null,
	onResults: new Q.Event()
},

{
	/**
	 * Draw the form and the places for the results
	 * @method draw
	 */
	draw: function () {
		var tool = this;
		var t = tool.dtext;
		var state = tool.state;
		var $element = $(tool.element).empty();
		var $form = tool.$form = $('<form class="Calendars_directory_form" autocomplete="off"></form>').appendTo($element);
		$form.on('submit', function () {
			tool.search(true);
			return false;
		});
		$('<input type="search" name="q" class="Calendars_directory_q">')
			.attr({placeholder: t.SearchPlaceholder, 'aria-label': t.Search}).appendTo($form);

		var $tabs = $('<div class="Calendars_directory_tabs" role="tablist"></div>').appendTo($form);
		['services', 'providers'].forEach(function (view) {
			$('<button type="button" role="tab" class="Calendars_directory_tab"></button>')
				.attr('data-view', view).text(t[view === 'services' ? 'Services' : 'Providers']).appendTo($tabs)
				.on(Q.Pointer.fastclick, function () {
					state.view = view;
					tool.markView();
					tool.search(true);
					return false;
				});
		});

		var $filters = $('<div class="Calendars_directory_filters"></div>').appendTo($form);
		var $sort = $('<select name="sort"></select>');
		[['demand', t.SortDemand], ['rating', t.SortRating], ['price', t.SortPrice], ['distance', t.SortDistance], ['new', t.SortNew]]
			.forEach(function (pair) {
				$('<option></option>').val(pair[0]).text(pair[1]).appendTo($sort);
			});
		tool.field(t.Sort, $sort).appendTo($filters);
		var $rating = $('<select name="minRating"></select>');
		[['', t.AnyRating], ['3', t.Rating3], ['4', t.Rating4], ['4.5', t.Rating45]].forEach(function (pair) {
			$('<option></option>').val(pair[0]).text(pair[1]).appendTo($rating);
		});
		tool.field(t.Rating, $rating).appendTo($filters);
		tool.field(t.MaxPrice, $('<input type="number" name="maxPrice" min="0" step="1" inputmode="decimal">')).appendTo($filters);
		tool.check('free', t.Free).appendTo($filters);
		tool.check('inDemand', t.InDemand).appendTo($filters);

		var $near = $('<span class="Calendars_directory_near"></span>').appendTo($filters);
		$('<button type="button" class="Calendars_directory_nearme"></button>').text(t.NearMe).appendTo($near)
			.on(Q.Pointer.fastclick, function () {
				tool.toggleNear();
				return false;
			});
		var $meters = $('<select name="meters" aria-label=""></select>').attr('aria-label', t.Radius);
		[1000, 5000, 10000, 25000, 50000].forEach(function (m) {
			$('<option></option>').val(m).text(m / 1000 + ' km').appendTo($meters);
		});
		$meters.val(10000).appendTo($near);
		$('<label class="Calendars_directory_inperson"></label>')
			.append($('<input type="checkbox" name="inPersonOnly">')).append($('<span></span>').text(t.InPersonOnly))
			.appendTo($near);

		tool.$interests = $('<div class="Calendars_directory_interests"></div>').appendTo($form);
		tool.$summary = $('<div class="Calendars_directory_summary" aria-live="polite"></div>').appendTo($element);
		tool.$results = $('<div class="Calendars_directory_results"></div>').appendTo($element);
		tool.$more = $('<button type="button" class="Q_button Calendars_directory_more"></button>')
			.text(t.ShowMore).hide().appendTo($element)
			.on(Q.Pointer.fastclick, function () {
				tool.search(false);
				return false;
			});

		var preset = state.fields || {};
		Object.keys(preset).forEach(function (name) {
			var $input = $form.find('[name="' + name + '"]');
			if ($input.is(':checkbox')) {
				$input.prop('checked', !!preset[name]);
			} else {
				$input.val(preset[name]);
			}
		});

		var timer = null;
		$form.on('input change', 'input, select', function (e) {
			if ($(e.target).is('[name=q]')) {
				clearTimeout(timer);
				timer = setTimeout(function () { tool.search(true); }, 250);
				return;
			}
			tool.search(true);
		});
		tool.markView();
	},

	field: function (label, $input) {
		return $('<label class="Calendars_directory_field"></label>')
			.append($('<span class="Calendars_directory_label"></span>').text(label))
			.append($input);
	},

	check: function (name, label) {
		return $('<label class="Calendars_directory_check"></label>')
			.append($('<input type="checkbox">').attr('name', name))
			.append($('<span></span>').text(label));
	},

	markView: function () {
		var view = this.state.view;
		$('.Calendars_directory_tab', this.element).each(function () {
			var on = $(this).attr('data-view') === view;
			$(this).toggleClass('Q_selected', on).attr('aria-selected', on ? 'true' : 'false');
		});
		$(this.element).attr('data-view', view);
	},

	/**
	 * Use where the person is, or stop using it
	 * @method toggleNear
	 */
	toggleNear: function () {
		var tool = this;
		if (tool.near) {
			return tool.setPlace(null);
		}
		if (!navigator.geolocation) {
			return tool.$summary.text(tool.dtext.NoLocation);
		}
		navigator.geolocation.getCurrentPosition(function (position) {
			tool.setPlace(position.coords.latitude, position.coords.longitude);
		}, function () {
			tool.$summary.text(tool.dtext.NoLocation);
		}, {timeout: 10000});
	},

	/**
	 * Search around a place. Pass nothing to search everywhere.
	 * @method setPlace
	 * @param {Number} [latitude]
	 * @param {Number} [longitude]
	 */
	setPlace: function (latitude, longitude) {
		var tool = this;
		tool.near = (latitude === null || latitude === undefined) ? null : {latitude: latitude, longitude: longitude};
		$(tool.element).attr('data-near', tool.near ? 'true' : 'false');
		$('.Calendars_directory_nearme', tool.element).toggleClass('Q_selected', !!tool.near);
		// nearest first is what a person who gives a place wants, until they pick another order
		tool.$form.find('[name=sort]').val(tool.near ? 'distance' : 'demand');
		tool.search(true);
	},

	/**
	 * The filters, as the server takes them
	 * @method fields
	 * @return {Object}
	 */
	filters: function () {
		var tool = this;
		var state = tool.state;
		var f = {view: state.view};
		var $form = tool.$form;
		var q = $.trim($form.find('[name=q]').val());
		if (q) { f.q = q; }
		f.sort = $form.find('[name=sort]').val();
		['minRating', 'maxPrice'].forEach(function (name) {
			var v = $form.find('[name=' + name + ']').val();
			if (v !== '' && v !== null && v !== undefined) { f[name] = v; }
		});
		['free', 'inDemand'].forEach(function (name) {
			if ($form.find('[name=' + name + ']').prop('checked')) { f[name] = 1; }
		});
		if (tool.interest) { f.interest = tool.interest; }
		if (state.providerId) { f.providerId = state.providerId; }
		if (tool.near) {
			f.latitude = tool.near.latitude;
			f.longitude = tool.near.longitude;
			f.meters = $form.find('[name=meters]').val();
			if ($form.find('[name=inPersonOnly]').prop('checked')) { f.inPersonOnly = 1; }
		}
		if (state.facets) { f.facets = 1; }
		if (state.limit) { f.limit = state.limit; }
		return f;
	},

	/**
	 * Run the search and draw the results
	 * @method search
	 * @param {Boolean} fresh True to start from the first result. False to add the next ones
	 */
	search: function (fresh) {
		var tool = this;
		var seq = ++tool.seq;
		var fields = tool.filters();
		if (!fresh) {
			fields.offset = tool.shown || 0;
		}
		$(tool.element).addClass('Q_working');
		Q.req('Calendars/directory', ['directory'], function (err, response) {
			if (seq !== tool.seq) {
				return; // a newer search is on its way
			}
			$(tool.element).removeClass('Q_working');
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				return tool.$summary.text(msg);
			}
			tool.show(response.slots.directory, fresh);
		}, {fields: fields});
	},

	/**
	 * Draw what the server found
	 * @method show
	 * @param {Object} result view, items, total, facets
	 * @param {Boolean} fresh Whether to replace the results drawn so far
	 */
	show: function (result, fresh) {
		var tool = this;
		var t = tool.dtext;
		if (fresh) {
			tool.$results.empty();
			tool.shown = 0;
		}
		result.items.forEach(function (item) {
			tool.$results.append(result.view === 'providers' ? tool.providerCard(item) : Q.Calendars.Directory.card(item, tool.text));
		});
		tool.shown += result.items.length;
		tool.$summary.text(result.total ? t.Results.interpolate({count: result.total}) : t.NoResults);
		tool.$results.attr('data-empty', result.total ? 'false' : 'true');
		tool.$more.toggle(tool.shown < result.total);
		if (result.facets && fresh && !tool.interest) {
			tool.drawInterests(result.facets.interests);
		}
		Q.handle(tool.state.onResults, tool, [result]);
	},

	drawInterests: function (interests) {
		var tool = this;
		tool.$interests.empty();
		if (!interests || interests.length < 2) {
			return;
		}
		interests.forEach(function (interest) {
			$('<button type="button" class="Calendars_directory_interest"></button>')
				.text(interest.title + ' (' + interest.count + ')').attr('data-interest', interest.title)
				.appendTo(tool.$interests)
				.on(Q.Pointer.fastclick, function () {
					tool.setInterest(interest.title);
					return false;
				});
		});
	},

	/**
	 * Show only the services of one interest, or all of them
	 * @method setInterest
	 * @param {String|null} title
	 */
	setInterest: function (title) {
		var tool = this;
		tool.interest = title || null;
		tool.$interests.empty();
		if (title) {
			$('<button type="button" class="Calendars_directory_interest Q_selected"></button>')
				.text(title + ' \u00d7').attr('aria-label', tool.dtext.ClearInterest).appendTo(tool.$interests)
				.on(Q.Pointer.fastclick, function () {
					tool.setInterest(null);
					return false;
				});
		}
		tool.search(true);
	},

	/**
	 * A card for a provider
	 * @method providerCard
	 * @param {Object} item
	 * @return {jQuery}
	 */
	providerCard: function (item) {
		var text = this.text;
		var $card = $('<a class="Calendars_directory_card Calendars_directory_provider"></a>').attr('href', item.url);
		var $image = $('<span class="Calendars_directory_card_image Calendars_directory_logo"></span>').appendTo($card);
		if (item.logo) {
			$image.css('background-image', 'url("' + item.logo + '")');
		} else {
			$image.text((item.name || '?').charAt(0).toUpperCase());
			if (item.accent) {
				$image.css('background-color', item.accent);
			}
		}
		var $body = $('<span class="Calendars_directory_card_body"></span>').appendTo($card);
		$('<span class="Calendars_directory_card_title"></span>').text(item.name).appendTo($body);
		if (item.tagline) {
			$('<span class="Calendars_directory_card_text"></span>').text(item.tagline).appendTo($body);
		}
		$('<span class="Calendars_directory_card_text"></span>').text(item.titles.join(', ')).appendTo($body);
		var $meta = $('<span class="Calendars_directory_card_meta"></span>').appendTo($body);
		$('<span class="Calendars_provider_chip"></span>')
			.text(this.dtext.ServicesCount.interpolate({count: item.services})).appendTo($meta);
		if (item.price !== null) {
			$('<span class="Calendars_provider_chip Calendars_directory_price"></span>')
				.text(item.price > 0 ? this.dtext.FromPrice.interpolate({amount: item.price}) : text.Free).appendTo($meta);
		}
		if (item.distance !== null && item.distance !== undefined) {
			$('<span class="Calendars_provider_chip Calendars_directory_distance"></span>')
				.text(text.Away.interpolate({distance: Q.Calendars.Directory.distance(item.distance)})).appendTo($meta);
		}
		if (item.rating && item.rating.count) {
			$('<span class="Calendars_provider_chip Calendars_directory_rating"></span>')
				.text('\u2605 ' + item.rating.average + ' (' + item.rating.count + ')').appendTo($meta);
		}
		if (item.inDemand) {
			$('<span class="Calendars_provider_chip Calendars_provider_indemand"></span>').text(text.InDemand).appendTo($meta);
		}
		return $card;
	}
}

);

})(Q, Q.jQuery, window);
