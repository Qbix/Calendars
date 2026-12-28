/**
 * Calendars/provider tool.
 * The page of a provider: cover and logo, name and tagline, rating, a Follow button, the about text, the services
 * they offer and the latest reviews. A person who may edit the page also gets an Edit button, which opens
 * Calendars/provider/edit.
 *
 * The colors and the font of the page come from CSS custom properties on the element around the tool (the server puts
 * them there), so the tool's own CSS only uses var(--accent) and the rest, with fallbacks.
 *
 * @module Calendars-provider
 * @class Calendars/provider
 */
(function (Q, $, window, undefined) {

/**
 * @constructor
 * @param {Object} options
 * @param {String} options.providerId The user or community whose page it is
 * @param {Q.Event} [options.onRefresh] Called with the page data after it is drawn
 */
Q.Tool.define("Calendars/provider", function (options) {
	var tool = this;
	var state = tool.state;
	if (!state.providerId) {
		throw new Q.Error("Calendars/provider: needs providerId");
	}
	// the cards of the services are drawn by helpers that the directory tool's file defines
	Q.addScript('{{Calendars}}/js/tools/directory.js', function () {
		Q.Text.get('Calendars/content', function (err, text) {
			tool.text = Q.getObject('provider', text) || {};
			tool.refresh();
		});
	});
},

{
	providerId: null,
	onRefresh: new Q.Event()
},

{
	/**
	 * Ask for the page and draw it
	 * @method refresh
	 */
	refresh: function () {
		var tool = this;
		$(tool.element).addClass('Q_working');
		Q.req('Calendars/provider', ['provider'], function (err, response) {
			$(tool.element).removeClass('Q_working');
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				return $(tool.element).text(msg);
			}
			tool.draw(response.slots.provider);
		}, {fields: {providerId: tool.state.providerId}});
	},

	/**
	 * Apply the colors and the font of a page to the element around the tool
	 * @method applyStyle
	 * @param {String} style The custom properties, as the server makes them
	 */
	applyStyle: function (style) {
		var $wrap = $(this.element).closest('.Calendars_provider_page');
		if (!$wrap.length) {
			return;
		}
		$wrap[0].setAttribute('style', style || '');
	},

	/**
	 * Draw a page
	 * @method draw
	 * @param {Object} page What the server gave: name, tagline, about, brand, style, canEdit, rating, demand, services, reviews
	 */
	draw: function (page) {
		var tool = this;
		var text = tool.text;
		var state = tool.state;
		tool.page = page;
		var $element = $(tool.element).empty();
		tool.applyStyle(page.style);

		var $cover = $('<div class="Calendars_provider_cover"></div>').appendTo($element);
		if (page.brand && page.brand.cover) {
			$cover.css('background-image', 'url("' + page.brand.cover + '")').attr('data-has-cover', 'true');
		}
		var $head = $('<header class="Calendars_provider_head"></header>').appendTo($element);
		var $logo = $('<div class="Calendars_provider_logo"></div>').appendTo($head);
		if (page.brand && page.brand.logo) {
			$('<img alt="">').attr('src', page.brand.logo).appendTo($logo);
		} else {
			$logo.text((page.name || '?').charAt(0).toUpperCase()).attr('aria-hidden', 'true');
		}
		var $who = $('<div class="Calendars_provider_who"></div>').appendTo($head);
		$('<h1 class="Calendars_provider_name"></h1>').text(page.name).appendTo($who);
		if (page.tagline) {
			$('<p class="Calendars_provider_tagline"></p>').text(page.tagline).appendTo($who);
		}
		var $facts = $('<div class="Calendars_provider_facts"></div>').appendTo($who);
		tool.ratingElement(page.rating).appendTo($facts);
		if (page.inDemand) {
			$('<span class="Calendars_provider_chip Calendars_provider_indemand"></span>').text(text.InDemand).appendTo($facts);
		}
		var $actions = $('<div class="Calendars_provider_actions"></div>').appendTo($head);
		$('<div class="Calendars_provider_follow"></div>')
			.tool('Calendars/follow', {providerId: page.providerId}).appendTo($actions).activate();
		if (page.canEdit) {
			$('<button type="button" class="Q_button Calendars_provider_edit_button"></button>')
				.text(text.Edit).appendTo($actions)
				.on(Q.Pointer.fastclick, function () {
					tool.edit();
					return false;
				});
		}

		if (page.about) {
			var $about = $('<section class="Calendars_provider_about"></section>').appendTo($element);
			$('<h2></h2>').text(text.About).appendTo($about);
			String(page.about).split(/\n{2,}/).forEach(function (paragraph) {
				$('<p></p>').text(paragraph).appendTo($about);
			});
		}

		var $services = $('<section class="Calendars_provider_services"></section>').appendTo($element);
		$('<h2></h2>').text(text.Services).appendTo($services);
		if (!page.services || !page.services.length) {
			$('<p class="Calendars_provider_none"></p>').text(text.NoServices).appendTo($services);
		} else {
			var $list = $('<div class="Calendars_provider_cards"></div>').appendTo($services);
			page.services.forEach(function (service) {
				$list.append(Q.Calendars.Directory.card(service, text));
			});
			if (page.servicesTotal > page.services.length) {
				$('<p class="Calendars_provider_more"></p>')
					.text(text.MoreServices.interpolate({count: page.servicesTotal - page.services.length}))
					.appendTo($services);
			}
		}

		var $reviews = $('<section class="Calendars_provider_reviews"></section>').appendTo($element);
		$('<h2></h2>').text(text.Reviews).appendTo($reviews);
		if (!page.reviews || !page.reviews.length) {
			$('<p class="Calendars_provider_none"></p>').text(text.NoReviews).appendTo($reviews);
		} else {
			page.reviews.forEach(function (review) {
				var $review = $('<article class="Calendars_provider_review"></article>').appendTo($reviews);
				var $line = $('<div class="Calendars_provider_review_line"></div>').appendTo($review);
				$('<span class="Calendars_provider_stars"></span>')
					.text(tool.stars(review.rating))
					.attr('aria-label', text.OutOfFive.interpolate({rating: review.rating}))
					.appendTo($line);
				$('<span class="Calendars_provider_reviewer"></span>').text(review.reviewer).appendTo($line);
				if (review.title) {
					$('<span class="Calendars_provider_review_title"></span>').text(review.title).appendTo($line);
				}
				if (review.text) {
					$('<p class="Calendars_provider_review_text"></p>').text(review.text).appendTo($review);
				}
			});
		}
		Q.handle(state.onRefresh, tool, [page]);
	},

	/**
	 * The stars of a whole rating, as text
	 * @method stars
	 * @param {Number} rating
	 * @return {String}
	 */
	stars: function (rating) {
		rating = Math.max(0, Math.min(5, Math.round(rating)));
		return '\u2605\u2605\u2605\u2605\u2605'.slice(0, rating) + '\u2606\u2606\u2606\u2606\u2606'.slice(0, 5 - rating);
	},

	/**
	 * An element with the average of a rating and how many votes it has
	 * @method ratingElement
	 * @param {Object} rating {average, count}
	 * @return {jQuery}
	 */
	ratingElement: function (rating) {
		var text = this.text;
		var $rating = $('<span class="Calendars_provider_rating"></span>');
		if (!rating || !rating.count) {
			return $rating.attr('data-rated', 'false').text(text.NoRatings);
		}
		$('<span class="Calendars_provider_stars"></span>').text(this.stars(rating.average)).appendTo($rating);
		$('<span class="Calendars_provider_rating_text"></span>')
			.text(text.Rating.interpolate({average: rating.average, count: rating.count})).appendTo($rating);
		return $rating.attr('data-rated', 'true');
	},

	/**
	 * Open the editor. It is shown to people who may edit the page.
	 * @method edit
	 */
	edit: function () {
		var tool = this;
		Q.Dialogs.push({
			emoji: '✏️',
			title: tool.text.EditTitle,
			className: 'Calendars_provider_edit_dialog',
			content: Q.Tool.setUpElement('div', 'Calendars/provider/edit', {
				providerId: tool.state.providerId,
				page: tool.page,
				onSaved: function (page) {
					Q.Dialogs.pop();
					tool.draw(page);
				},
				onCancel: function () {
					tool.applyStyle(tool.page.style);
					Q.Dialogs.pop();
				},
				onPreview: function (style) {
					tool.applyStyle(style);
				}
			}),
			destroyOnClose: true
		});
	}
}

);

})(Q, Q.jQuery, window);
