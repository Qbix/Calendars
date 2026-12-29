/**
 * Calendars/provider/edit tool.
 * The form for a provider's page: tagline, about text, colors, font, logo and cover. Colors and font show on the
 * page behind the dialog as they are chosen, and go back if the dialog is cancelled. The images are cut down in the
 * browser before they are sent, and the server cuts them to their sizes again.
 *
 * A provider can also give the address of their website, and the colors and the font are filled in from it. That runs
 * on the server, and nothing is saved until the form is.
 *
 * @module Calendars-provider
 * @class Calendars/provider/edit
 */
(function (Q, $, window, undefined) {

/**
 * @constructor
 * @param {Object} options
 * @param {String} options.providerId
 * @param {Object} options.page What the server gave for the page
 * @param {Q.Event} [options.onSaved] Called with the page the server saved
 * @param {Q.Event} [options.onCancel]
 * @param {Q.Event} [options.onPreview] Called with the style string for the page as the form has it
 */
Q.Tool.define("Calendars/provider/edit", function (options) {
	var tool = this;
	Q.Text.get('Calendars/content', function (err, text) {
		tool.text = Q.getObject('provider', text) || {};
		tool.draw();
	});
},

{
	providerId: null,
	page: null,
	onSaved: new Q.Event(),
	onCancel: new Q.Event(),
	onPreview: new Q.Event()
},

{
	draw: function () {
		var tool = this;
		var t = tool.text;
		var page = tool.state.page;
		var brand = page.brand || {};
		tool.images = {};
		var $form = tool.$form = $('<form class="Calendars_provider_form" autocomplete="off"></form>')
			.appendTo($(tool.element).empty());
		$form.on('submit', function () {
			tool.save();
			return false;
		});

		tool.row(t.Tagline, $('<input type="text" name="tagline" maxlength="140">')
			.attr('placeholder', t.TaglinePlaceholder).val(page.tagline || '')).appendTo($form);
		tool.row(t.AboutLabel, $('<textarea name="about" rows="6" maxlength="4000"></textarea>').val(page.about || '')).appendTo($form);

		var $colors = $('<fieldset class="Calendars_provider_colors"></fieldset>').appendTo($form);
		$('<legend></legend>').text(t.Colors).appendTo($colors);
		[['accent', t.Accent, '#2d6cdf'], ['ink', t.Ink, '#1d2939'], ['background', t.Background, '#ffffff']].forEach(function (c) {
			var $row = $('<div class="Calendars_provider_color"></div>').appendTo($colors);
			var $input = $('<input type="color">').attr('name', c[0]).val(brand[c[0]] || c[2])
				.attr('data-set', brand[c[0]] ? 'true' : 'false').appendTo($('<label></label>').append($('<span></span>').text(c[1])).appendTo($row));
			$input.on('input change', function () {
				$input.attr('data-set', 'true');
				tool.preview();
			});
			$('<button type="button" class="Calendars_provider_color_clear"></button>').text(t.Clear)
				.appendTo($row).on(Q.Pointer.fastclick, function () {
					$input.val(c[2]).attr('data-set', 'false');
					tool.preview();
					return false;
				});
		});

		var $font = $('<select name="font"></select>');
		$('<option value=""></option>').text(t.FontDefault).appendTo($font);
		Object.keys(page.fonts || {}).forEach(function (key) {
			$('<option></option>').val(key).text(Q.getObject(['Fonts', key], t) || key).appendTo($font);
		});
		$font.val(brand.font || '').on('change', function () { tool.preview(); });
		tool.row(t.Font, $font).appendTo($form);

		['logo', 'cover'].forEach(function (field) {
			var $row = $('<div class="Calendars_provider_image"></div>').attr('data-field', field).appendTo($form);
			$('<span class="Calendars_provider_image_label"></span>').text(t[field === 'logo' ? 'Logo' : 'Cover']).appendTo($row);
			var $preview = $('<span class="Calendars_provider_image_preview"></span>').appendTo($row);
			if (brand[field]) {
				$preview.css('background-image', 'url("' + brand[field] + '")');
			}
			var $file = $('<input type="file" accept="image/png,image/jpeg,image/gif,image/webp">').attr('name', field + 'File');
			$('<label class="Q_button Calendars_provider_choose"></label>').text(t.Choose).append($file).appendTo($row);
			$file.on('change', function () {
				var file = this.files && this.files[0];
				if (!file) {
					return;
				}
				tool.readImage(file, field === 'logo' ? 400 : 1600, field === 'logo' ? 'image/png' : 'image/jpeg', function (err, data) {
					if (err) {
						return tool.message(err);
					}
					tool.images[field] = data;
					$preview.css('background-image', 'url("' + data + '")');
				});
			});
			$('<button type="button" class="Calendars_provider_image_remove"></button>').text(t.Remove).appendTo($row)
				.on(Q.Pointer.fastclick, function () {
					tool.images[field] = '';
					$preview.css('background-image', 'none');
					return false;
				});
		});

		var $site = $('<input type="url" name="site" placeholder="https://">').attr('placeholder', t.SitePlaceholder).val(brand.site || '');
		var $siteRow = tool.row(t.Site, $site).appendTo($form);
		$('<button type="button" class="Q_button Calendars_provider_suggest"></button>').text(t.Suggest).appendTo($siteRow)
			.on(Q.Pointer.fastclick, function () {
				tool.suggest($site.val());
				return false;
			});

		tool.$message = $('<p class="Calendars_provider_message" aria-live="polite"></p>').appendTo($form);
		var $buttons = $('<div class="Calendars_provider_buttons"></div>').appendTo($form);
		$('<button type="submit" class="Q_button Calendars_provider_save"></button>').text(t.Save).appendTo($buttons);
		$('<button type="button" class="Q_button Calendars_provider_cancel"></button>').text(t.Cancel).appendTo($buttons)
			.on(Q.Pointer.fastclick, function () {
				Q.handle(tool.state.onCancel, tool);
				return false;
			});
	},

	row: function (label, $input) {
		return $('<label class="Calendars_provider_row"></label>')
			.append($('<span class="Calendars_provider_row_label"></span>').text(label)).append($input);
	},

	message: function (text) {
		this.$message.text(text || '');
	},

	/**
	 * The color fields that are set, as #rrggbb
	 * @method colors
	 * @return {Object}
	 */
	colors: function () {
		var colors = {};
		this.$form.find('input[type=color]').each(function () {
			if ($(this).attr('data-set') === 'true') {
				colors[this.name] = $(this).val();
			}
		});
		return colors;
	},

	/**
	 * Show the colors and the font as they are in the form, on the page
	 * @method preview
	 */
	preview: function () {
		var tool = this;
		var c = tool.colors();
		var fonts = tool.state.page.fonts || {};
		var parts = [];
		var rgb = function (hex) {
			return [parseInt(hex.substr(1, 2), 16), parseInt(hex.substr(3, 2), 16), parseInt(hex.substr(5, 2), 16)];
		};
		var hex = function (v) {
			return '#' + v.map(function (n) { return ('0' + Math.round(n).toString(16)).slice(-2); }).join('');
		};
		var mix = function (a, b, k) {
			return [a[0] + (b[0] - a[0]) * k, a[1] + (b[1] - a[1]) * k, a[2] + (b[2] - a[2]) * k];
		};
		var lum = function (v) {
			var l = v.map(function (n) { n = n / 255; return n <= 0.03928 ? n / 12.92 : Math.pow((n + 0.055) / 1.055, 2.4); });
			return 0.2126 * l[0] + 0.7152 * l[1] + 0.0722 * l[2];
		};
		var contrast = function (a, b) {
			var la = lum(a), lb = lum(b);
			return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
		};
		var white = [255, 255, 255];
		var surface = c.background ? rgb(c.background) : null;
		if (c.accent) {
			var a = rgb(c.accent);
			parts.push('--accent:' + c.accent, '--accent-soft:' + hex(mix(a, surface || white, 0.88)),
				'--on-accent:' + (contrast(a, white) >= contrast(a, [17, 24, 39]) ? '#ffffff' : '#111827'));
		}
		if (c.ink) {
			parts.push('--ink:' + c.ink, '--muted:' + hex(mix(rgb(c.ink), surface || white, 0.4)));
		}
		if (c.background) {
			parts.push('--surface:' + c.background);
		}
		var font = this.$form.find('[name=font]').val();
		if (font && fonts[font]) {
			parts.push('--font:' + fonts[font]);
		}
		Q.handle(tool.state.onPreview, tool, [parts.join(';')]);
	},

	/**
	 * Read an image file, cut it down to a size, and give it as a data address
	 * @method readImage
	 * @param {File} file
	 * @param {Number} maxSide The longest side, in pixels
	 * @param {String} mime The type to save as
	 * @param {Function} callback (err, dataUri)
	 */
	readImage: function (file, maxSide, mime, callback) {
		var t = this.text;
		if (!/^image\/(png|jpeg|gif|webp)$/.test(file.type)) {
			return callback(t.NotAnImage);
		}
		var reader = new FileReader();
		reader.onerror = function () { callback(t.NotAnImage); };
		reader.onload = function () {
			var img = new Image();
			img.onerror = function () { callback(t.NotAnImage); };
			img.onload = function () {
				var scale = Math.min(1, maxSide / Math.max(img.width, img.height));
				var canvas = document.createElement('canvas');
				canvas.width = Math.max(1, Math.round(img.width * scale));
				canvas.height = Math.max(1, Math.round(img.height * scale));
				var ctx = canvas.getContext('2d');
				if (mime === 'image/jpeg') {
					ctx.fillStyle = '#ffffff';
					ctx.fillRect(0, 0, canvas.width, canvas.height);
				}
				ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
				callback(null, canvas.toDataURL(mime, 0.85));
			};
			img.src = reader.result;
		};
		reader.readAsDataURL(file);
	},

	/**
	 * Fill in the colors and the font from a website
	 * @method suggest
	 * @param {String} site
	 */
	suggest: function (site) {
		var tool = this;
		var t = tool.text;
		if (!$.trim(site)) {
			return tool.message(t.SiteNeeded);
		}
		tool.message(t.Looking);
		$(tool.element).addClass('Q_working');
		Q.req('Calendars/provider', ['brand'], function (err, response) {
			$(tool.element).removeClass('Q_working');
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				return tool.message(msg);
			}
			var brand = response.slots.brand;
			['accent', 'ink', 'background'].forEach(function (name) {
				if (brand[name]) {
					tool.$form.find('[name=' + name + ']').val(brand[name]).attr('data-set', 'true');
				}
			});
			if (brand.font) {
				tool.$form.find('[name=font]').val(brand.font);
			}
			tool.preview();
			tool.message(t.Suggested);
		}, {method: 'post', fields: {providerId: tool.state.providerId, site: $.trim(site)}});
	},

	/**
	 * Send the form
	 * @method save
	 */
	save: function () {
		var tool = this;
		var $form = tool.$form;
		var brand = {accent: '', ink: '', background: '', font: $form.find('[name=font]').val(), site: $.trim($form.find('[name=site]').val())};
		$.extend(brand, tool.colors());
		['logo', 'cover'].forEach(function (field) {
			if (tool.images[field] !== undefined) {
				brand[field] = tool.images[field];
			}
		});
		tool.message('');
		$(tool.element).addClass('Q_working');
		Q.req('Calendars/provider', ['provider'], function (err, response) {
			$(tool.element).removeClass('Q_working');
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				return tool.message(msg);
			}
			Q.handle(tool.state.onSaved, tool, [response.slots.provider]);
		}, {
			method: 'put',
			fields: {
				providerId: tool.state.providerId,
				tagline: $form.find('[name=tagline]').val(),
				about: $form.find('[name=about]').val(),
				brand: JSON.stringify(brand)
			}
		});
	}
}

);

})(Q, Q.jQuery, window);
