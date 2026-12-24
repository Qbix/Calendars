<?php

/**
 * A provider's page: who offers the services, how they look, and how much they are booked.
 *
 * A provider is the user or community that publishes services (Assets/service streams). Each has one page stream,
 * `Calendars/provider/main`, published by the provider. The page carries
 *
 * - the `content` field: the "about" text, plain text
 * - the attribute `tagline`: one line under the name
 * - the attribute `brand`: colors, a font key, and the logo and cover images
 * - the attribute `demand`: how many places were booked on each recent day, for ranking
 *
 * The page streams are related to a category stream of the community, `Calendars/providers/main`, so the directory
 * can list them. A provider gets a page the first time one of their availabilities is listed
 * (Calendars_Alerts::relateAvailability), or when they first edit it.
 *
 * Branding applies to the provider's page only. The brand is not stored as CSS. It is a few validated values (colors
 * as #rrggbb, a font key that names one of the font stacks in the config, and image paths under the provider's own
 * upload folder), and style() turns them into CSS custom properties that go on the element that wraps the page. A
 * value that does not pass the checks is refused when it is saved, so the style attribute holds nothing else.
 * @class Calendars_Provider
 */
class Calendars_Provider
{
	/**
	 * The type of the page stream
	 * @property TYPE
	 * @type string
	 */
	const TYPE = 'Calendars/provider';

	/**
	 * The name of the page stream, published by the provider
	 * @property NAME
	 * @type string
	 */
	const NAME = 'Calendars/provider/main';

	/**
	 * The category stream of the community that the page streams are related to
	 * @property CATEGORY
	 * @type string
	 */
	const CATEGORY = 'Calendars/providers/main';

	/**
	 * The type of the relation from a page stream to the category
	 * @property RELATION
	 * @type string
	 */
	const RELATION = 'Calendars/provider';

	/**
	 * The names of the colors a brand can set. The key is the brand field and the value is the CSS custom property.
	 * @property $colors
	 * @type array
	 */
	static $colors = array('accent' => '--accent', 'ink' => '--ink', 'background' => '--surface');

	/**
	 * A setting under Calendars/providers in the config
	 * @method setting
	 * @static
	 * @param {string} $name
	 * @param {mixed} [$default=null]
	 * @return {mixed}
	 */
	static function setting($name, $default = null)
	{
		return Q_Config::get('Calendars', 'providers', $name, $default);
	}

	/**
	 * The name of the Users_Vote type behind a rating, from the config. The Calendars plugin does not collect
	 * ratings itself, so it has no type until an app sets one.
	 * @method ratingType
	 * @static
	 * @param {string} $of "service" or "provider"
	 * @return {string|null}
	 */
	static function ratingType($of)
	{
		return Q_Config::get('Calendars', 'ratings', $of, null);
	}

	/**
	 * Check a provider id, because it becomes part of a folder name
	 * @method checkId
	 * @static
	 * @param {string} $providerId
	 * @return {string}
	 */
	static function checkId($providerId)
	{
		if (!is_string($providerId) or !preg_match('/^[A-Za-z0-9_]{1,31}$/', $providerId)) {
			throw new Q_Exception_WrongValue(array(
				'field' => 'providerId', 'range' => 'the id of a user or community', 'value' => json_encode($providerId)
			));
		}
		return $providerId;
	}

	/**
	 * The category stream that lists the providers' pages
	 * @method category
	 * @static
	 * @param {string} [$communityId] Defaults to the current community
	 * @param {boolean} [$create=false] Make it if it does not exist
	 * @return {Streams_Stream|null}
	 */
	static function category($communityId = null, $create = false)
	{
		$communityId = $communityId ?: Calendars_Alerts::communityId();
		$stream = Streams_Stream::fetch($communityId, $communityId, self::CATEGORY);
		if ($stream or !$create) {
			return $stream ?: null;
		}
		return Streams::create($communityId, $communityId, 'Streams/category', array(
			'name' => self::CATEGORY,
			'title' => 'Providers',
			'readLevel' => Calendars_Alerts::READ_LEVEL
		), array('skipAccess' => true));
	}

	/**
	 * The page stream of a provider
	 * @method fetch
	 * @static
	 * @param {string} $providerId
	 * @return {Streams_Stream|null}
	 */
	static function fetch($providerId)
	{
		self::checkId($providerId);
		$stream = Streams_Stream::fetch(null, $providerId, self::NAME);
		return $stream ?: null;
	}

	/**
	 * Get the page stream of a provider, making it and listing it in the category if it is not there
	 * @method ensure
	 * @static
	 * @param {string} $providerId
	 * @param {string} [$communityId] Whose category lists it. Defaults to the current community
	 * @return {Streams_Stream}
	 */
	static function ensure($providerId, $communityId = null)
	{
		$stream = self::fetch($providerId);
		if (!$stream) {
			$user = Users_User::fetch($providerId, false);
			if (!$user) {
				throw new Q_Exception_MissingRow(array('table' => 'user', 'criteria' => $providerId));
			}
			$stream = Streams::create($providerId, $providerId, self::TYPE, array(
				'name' => self::NAME,
				'title' => $user->displayName(),
				'content' => '',
				'readLevel' => Streams::$READ_LEVEL['content'],
				'writeLevel' => 0,
				'adminLevel' => 0,
				'attributes' => array('providerId' => $providerId)
			), array('skipAccess' => true));
		}
		$communityId = $communityId ?: Calendars_Alerts::communityId();
		$category = self::category($communityId, true);
		$listed = Streams_RelatedTo::select()->where(array(
			'toPublisherId' => $category->publisherId,
			'toStreamName' => $category->name,
			'type' => self::RELATION,
			'fromPublisherId' => $stream->publisherId,
			'fromStreamName' => $stream->name
		))->ignoreCache()->limit(1)->fetchDbRow();
		if (!$listed) {
			Streams::relate(null, $category->publisherId, $category->name, self::RELATION,
				$stream->publisherId, $stream->name, array('skipAccess' => true, 'weight' => time()));
		}
		return $stream;
	}

	/**
	 * Whether a user may change a provider's page: the provider, or an administrator of the community
	 * when the provider is one
	 * @method canEdit
	 * @static
	 * @param {string|null} $userId
	 * @param {string} $providerId
	 * @return {boolean}
	 */
	static function canEdit($userId, $providerId)
	{
		if (!$userId) {
			return false;
		}
		if ($userId === $providerId) {
			return true;
		}
		return class_exists('Communities')
			and Users::isCommunityId($providerId)
			and Communities::isAdmin($userId, $providerId);
	}

	/**
	 * The name people see for a provider
	 * @method name
	 * @static
	 * @param {string} $providerId
	 * @return {string}
	 */
	static function name($providerId)
	{
		$user = Users_User::fetch($providerId, false);
		return $user ? $user->displayName() : $providerId;
	}

	/**
	 * Parse a color: #rgb, #rrggbb, or rgb()/rgba() with whole numbers
	 * @method parseColor
	 * @static
	 * @param {mixed} $value
	 * @return {array|null} array(r, g, b), or null if it is not one of those forms
	 */
	static function parseColor($value)
	{
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		if (preg_match('/^#([0-9a-f]{3})$/i', $value, $m)) {
			$h = $m[1];
			return array(hexdec($h[0] . $h[0]), hexdec($h[1] . $h[1]), hexdec($h[2] . $h[2]));
		}
		if (preg_match('/^#([0-9a-f]{6})$/i', $value, $m)) {
			return array(hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2)));
		}
		if (preg_match('/^rgba?\(\s*(\d{1,3})\s*[, ]\s*(\d{1,3})\s*[, ]\s*(\d{1,3})\s*(?:[,\/]\s*[0-9.]+%?\s*)?\)$/i', $value, $m)) {
			$rgb = array((int)$m[1], (int)$m[2], (int)$m[3]);
			return max($rgb) > 255 ? null : $rgb;
		}
		return null;
	}

	/**
	 * A color as #rrggbb
	 * @method hex
	 * @static
	 * @param {array} $rgb array(r, g, b)
	 * @return {string}
	 */
	static function hex($rgb)
	{
		return sprintf('#%02x%02x%02x', round($rgb[0]), round($rgb[1]), round($rgb[2]));
	}

	/**
	 * Mix two colors
	 * @method mix
	 * @static
	 * @param {array} $a array(r, g, b)
	 * @param {array} $b array(r, g, b)
	 * @param {double} $t How much of $b, from 0 to 1
	 * @return {array}
	 */
	static function mix($a, $b, $t)
	{
		return array(
			$a[0] + ($b[0] - $a[0]) * $t,
			$a[1] + ($b[1] - $a[1]) * $t,
			$a[2] + ($b[2] - $a[2]) * $t
		);
	}

	/**
	 * The relative luminance of a color, from 0 (black) to 1 (white), as WCAG defines it
	 * @method luminance
	 * @static
	 * @param {array} $rgb
	 * @return {double}
	 */
	static function luminance($rgb)
	{
		$c = array();
		foreach ($rgb as $v) {
			$v = $v / 255;
			$c[] = $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
		}
		return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
	}

	/**
	 * The contrast ratio between two colors, from 1 to 21
	 * @method contrast
	 * @static
	 * @param {array} $a
	 * @param {array} $b
	 * @return {double}
	 */
	static function contrast($a, $b)
	{
		$la = self::luminance($a);
		$lb = self::luminance($b);
		return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
	}

	/**
	 * Check a brand that came from a person, and merge it with the one the page has. A field that is missing keeps
	 * its value. A field that is an empty string or null is removed. Anything else must pass its check.
	 * @method cleanBrand
	 * @static
	 * @param {array} $new The fields to change: accent, ink, background (colors), font (a key of the fonts in the
	 *  config), site (an http or https address), logo and cover (a path this class made, see saveImage)
	 * @param {array} [$old=array()] The brand the page has now
	 * @return {array}
	 */
	static function cleanBrand($new, $old = array())
	{
		$brand = is_array($old) ? $old : array();
		foreach (self::$colors as $field => $property) {
			if (!array_key_exists($field, $new)) {
				continue;
			}
			if ($new[$field] === '' or $new[$field] === null) {
				unset($brand[$field]);
				continue;
			}
			$rgb = self::parseColor($new[$field]);
			if (!$rgb) {
				throw new Q_Exception_WrongValue(array(
					'field' => "brand.$field", 'range' => 'a color such as #2d6cdf', 'value' => json_encode($new[$field])
				));
			}
			$brand[$field] = self::hex($rgb);
		}
		if (array_key_exists('font', $new)) {
			if ($new['font'] === '' or $new['font'] === null) {
				unset($brand['font']);
			} else {
				$fonts = array_keys((array)self::setting('fonts', array()));
				if (!in_array($new['font'], $fonts, true)) {
					throw new Q_Exception_WrongValue(array(
						'field' => 'brand.font', 'range' => implode(', ', $fonts), 'value' => json_encode($new['font'])
					));
				}
				$brand['font'] = $new['font'];
			}
		}
		if (array_key_exists('site', $new)) {
			if ($new['site'] === '' or $new['site'] === null) {
				unset($brand['site']);
			} else {
				$site = trim((string)$new['site']);
				if (!preg_match('~^https?://[^\s"\'<>]{1,300}$~i', $site)) {
					throw new Q_Exception_WrongValue(array(
						'field' => 'brand.site', 'range' => 'an http or https address', 'value' => json_encode($new['site'])
					));
				}
				$brand['site'] = $site;
			}
		}
		foreach (array('logo', 'cover') as $field) {
			if (!array_key_exists($field, $new)) {
				continue;
			}
			if ($new[$field] === '' or $new[$field] === null) {
				unset($brand[$field]);
				continue;
			}
			if (!self::isImagePath($new[$field], $field)) {
				throw new Q_Exception_WrongValue(array(
					'field' => "brand.$field", 'range' => 'an image saved for this provider', 'value' => json_encode($new[$field])
				));
			}
			$brand[$field] = $new[$field];
		}
		return $brand;
	}

	/**
	 * Whether a string is a path that saveImage() makes
	 * @method isImagePath
	 * @static
	 * @param {mixed} $path
	 * @param {string} [$field] "logo" or "cover". Any provider's folder if omitted
	 * @return {boolean}
	 */
	static function isImagePath($path, $field = null)
	{
		$field = $field ?: '(?:logo|cover)';
		return is_string($path)
			and preg_match('~^Q/uploads/Calendars/provider/[A-Za-z0-9_]{1,31}/' . $field . '/[A-Za-z0-9x._-]{1,40}(\?v=\d{1,12})?$~', $path);
	}

	/**
	 * The CSS custom properties for a brand, to go in the style attribute of the element that wraps the page.
	 * Every value in it is a color made by hex(), or a font stack from the config, so nothing else gets through.
	 * @method style
	 * @static
	 * @param {array} $brand
	 * @return {string}
	 */
	static function style($brand)
	{
		$brand = is_array($brand) ? $brand : array();
		$parts = array();
		$white = array(255, 255, 255);
		$accent = isset($brand['accent']) ? self::parseColor($brand['accent']) : null;
		$ink = isset($brand['ink']) ? self::parseColor($brand['ink']) : null;
		$surface = isset($brand['background']) ? self::parseColor($brand['background']) : null;
		if ($accent) {
			$parts[] = '--accent:' . self::hex($accent);
			$parts[] = '--accent-soft:' . self::hex(self::mix($accent, $surface ?: $white, 0.88));
			// text on the accent: white or near black, whichever reads better
			$dark = array(17, 24, 39);
			$parts[] = '--on-accent:' . (self::contrast($accent, $white) >= self::contrast($accent, $dark) ? '#ffffff' : '#111827');
		}
		if ($ink) {
			$parts[] = '--ink:' . self::hex($ink);
			$parts[] = '--muted:' . self::hex(self::mix($ink, $surface ?: $white, 0.4));
		}
		if ($surface) {
			$parts[] = '--surface:' . self::hex($surface);
		}
		$fonts = (array)self::setting('fonts', array());
		if (!empty($brand['font']) and isset($fonts[$brand['font']])) {
			$parts[] = '--font:' . str_replace(array(';', '{', '}', '<', '>', '\\'), '', $fonts[$brand['font']]);
		}
		return implode(';', $parts);
	}

	/**
	 * Pick the brand out of an analysis of a website, the array that Websites_Webpage::analyze() makes, the way
	 * Websites_Webpage::generateThemeCss() reads it. The result is a brand for cleanBrand(), not CSS.
	 * @method brandFromAnalysis
	 * @static
	 * @param {array} $analysis The fields used: brandColor, linkColor, bodyForeground, bodyBackground,
	 *  headingFont, bodyFont
	 * @return {array} The fields it could use. Colors that are not in a form parseColor() reads are left out.
	 */
	static function brandFromAnalysis($analysis)
	{
		$brand = array();
		$pick = function ($paths) use ($analysis) {
			foreach ($paths as $path) {
				$value = $analysis;
				foreach ((array)$path as $key) {
					if (!is_array($value) or !array_key_exists($key, $value)) {
						$value = null;
						break;
					}
					$value = $value[$key];
				}
				$rgb = self::parseColor($value);
				if ($rgb) {
					return self::hex($rgb);
				}
			}
			return null;
		};
		$accent = $pick(array('brandColor', array('colorRoles', 'foreground', 1, 'hex'), 'linkColor'));
		$ink = $pick(array('bodyForeground', array('colorRoles', 'foreground', 0, 'hex')));
		$surface = $pick(array('bodyBackground', array('colorRoles', 'background', 0, 'hex')));
		if ($accent) {
			$brand['accent'] = $accent;
		}
		if ($ink) {
			$brand['ink'] = $ink;
		}
		if ($surface) {
			$brand['background'] = $surface;
		}
		// the text has to be readable on the background, or the analysis picked the wrong pair
		if ($ink and $surface and self::contrast(self::parseColor($ink), self::parseColor($surface)) < 4.5) {
			unset($brand['ink'], $brand['background']);
		}
		$fonts = (array)self::setting('fonts', array());
		$family = strtolower((string)Q::ifset($analysis, 'headingFont', Q::ifset($analysis, 'bodyFont', Q::ifset($analysis, 'fonts', 0, ''))));
		if ($family !== '') {
			$key = 'sans';
			if (preg_match('/mono|courier|consolas|menlo/', $family)) {
				$key = 'mono';
			} elseif (preg_match('/rounded|nunito|quicksand|poppins|varela/', $family)) {
				$key = 'rounded';
			} elseif (preg_match('/georgia|times|garamond|playfair|merriweather|lora|baskerville|cambria|(?<!sans[- ])serif/', $family)
			and !preg_match('/sans/', $family)) {
				$key = 'serif';
			}
			if (isset($fonts[$key])) {
				$brand['font'] = $key;
			}
		}
		return $brand;
	}

	/**
	 * Save a logo or a cover image sent as a data address, in the sizes the config lists, in the provider's
	 * own upload folder.
	 * @method saveImage
	 * @static
	 * @param {string} $providerId
	 * @param {string} $field "logo" or "cover"
	 * @param {string} $dataUri For example data:image/png;base64,...
	 * @return {string} The path to put in the brand
	 */
	static function saveImage($providerId, $field, $dataUri)
	{
		self::checkId($providerId);
		if (!in_array($field, array('logo', 'cover'), true)) {
			throw new Q_Exception_WrongValue(array('field' => 'image', 'range' => 'logo or cover'));
		}
		if (!is_string($dataUri) or !preg_match('~^data:image/(?:png|jpe?g|gif|webp);base64,([A-Za-z0-9+/=\s]+)$~', $dataUri, $m)) {
			throw new Q_Exception_WrongValue(array('field' => $field, 'range' => 'a PNG, JPEG, GIF or WebP image sent as a data address'));
		}
		$max = (int)self::setting('imageMaxBytes', 4000000);
		if (strlen($m[1]) > $max * 4 / 3 + 8) {
			throw new Q_Exception_WrongValue(array('field' => $field, 'range' => "an image under $max bytes"));
		}
		$data = base64_decode($m[1], true);
		$info = $data === false ? false : @getimagesizefromstring($data);
		if (!$info or !in_array($info[2], array(IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP), true)) {
			throw new Q_Exception_WrongValue(array('field' => $field, 'range' => 'a PNG, JPEG, GIF or WebP image'));
		}
		$save = "Calendars/provider/$field";
		$saved = Q_Image::save(array(
			'data' => $data,
			'path' => 'Q/uploads',
			'subpath' => "Calendars/provider/$providerId/$field",
			'save' => $save,
			'skipAccess' => true
		));
		$default = Q_Config::get('Q', 'images', $save, 'defaultSize', null);
		if (!$default or empty($saved[$default])) {
			throw new Q_Exception_MissingConfig(array('fieldpath' => "Q/images/$save/defaultSize"));
		}
		return $saved[$default] . '?v=' . time();
	}

	/**
	 * The address of a saved image
	 * @method imageUrl
	 * @static
	 * @param {string} $path
	 * @return {string|null}
	 */
	static function imageUrl($path)
	{
		return self::isImagePath($path) ? Q_Uri::interpolateUrl('{{baseUrl}}/' . $path) : null;
	}

	/**
	 * Change a provider's page
	 * @method update
	 * @static
	 * @param {string} $userId Who is changing it. They must be allowed to (canEdit)
	 * @param {string} $providerId
	 * @param {array} $fields tagline, about, brand: an array for cleanBrand() where logo and cover may also be
	 *  data addresses (see saveImage)
	 * @return {Streams_Stream} The page
	 */
	static function update($userId, $providerId, $fields)
	{
		if (!self::canEdit($userId, $providerId)) {
			throw new Users_Exception_NotAuthorized();
		}
		$stream = self::ensure($providerId);
		if (array_key_exists('tagline', $fields)) {
			$tagline = trim(preg_replace('/\s+/', ' ', strip_tags((string)$fields['tagline'])));
			$max = (int)self::setting('taglineMax', 140);
			if (mb_strlen($tagline) > $max) {
				throw new Q_Exception_WrongValue(array('field' => 'tagline', 'range' => "at most $max characters"));
			}
			if ($tagline === '') {
				$stream->clearAttribute('tagline');
			} else {
				$stream->setAttribute('tagline', $tagline);
			}
		}
		if (array_key_exists('about', $fields)) {
			$about = trim(str_replace("\r\n", "\n", strip_tags((string)$fields['about'])));
			$max = (int)self::setting('aboutMax', 4000);
			if (mb_strlen($about) > $max) {
				throw new Q_Exception_WrongValue(array('field' => 'about', 'range' => "at most $max characters"));
			}
			$stream->content = $about;
		}
		if (isset($fields['brand']) and is_array($fields['brand'])) {
			$new = $fields['brand'];
			foreach (array('logo', 'cover') as $field) {
				if (isset($new[$field]) and is_string($new[$field]) and strpos($new[$field], 'data:') === 0) {
					$new[$field] = self::saveImage($providerId, $field, $new[$field]);
				}
			}
			$brand = self::cleanBrand($new, $stream->getAttribute('brand', array()));
			if ($brand) {
				$stream->setAttribute('brand', $brand);
			} else {
				$stream->clearAttribute('brand');
			}
		}
		$stream->save();
		$stream->changed($userId);
		return self::fetch($providerId);
	}

	/**
	 * The brand of a page, with the images as addresses
	 * @method brandOf
	 * @static
	 * @param {Streams_Stream|null} $stream
	 * @return {array}
	 */
	static function brandOf($stream)
	{
		$brand = $stream ? $stream->getAttribute('brand', array()) : array();
		return is_array($brand) ? $brand : array();
	}

	/**
	 * The number of places booked in the last days, from a stream's demand attribute
	 * @method demand
	 * @static
	 * @param {Streams_Stream|null} $stream A provider's page or an availability
	 * @param {integer} [$now] A time, for tests. Defaults to now
	 * @return {integer}
	 */
	static function demand($stream, $now = null)
	{
		if (!$stream) {
			return 0;
		}
		$days = $stream->getAttribute('demand', array());
		if (!is_array($days)) {
			return 0;
		}
		$since = gmdate('Y-m-d', ($now ?: time()) - (Q_Config::get('Calendars', 'directory', 'demandDays', 30) - 1) * 86400);
		$sum = 0;
		foreach ($days as $day => $count) {
			if ($day >= $since) {
				$sum += (int)$count;
			}
		}
		return $sum;
	}

	/**
	 * Count a booking on a stream's demand attribute, and drop the days that no longer count
	 * @method countBooking
	 * @static
	 * @param {Streams_Stream} $stream A provider's page or an availability
	 * @param {integer} [$count=1]
	 * @param {integer} [$now] A time, for tests. Defaults to now
	 */
	static function countBooking($stream, $count = 1, $now = null)
	{
		$now = $now ?: time();
		$attempts = 20;
		for ($attempt = 1; ; ++$attempt) {
			try {
				self::addToDemand($stream, $count, $now);
				return;
			} catch (Exception $e) {
				// two bookings at once can make the database refuse one of the writes (a deadlock in MySQL,
				// "database is locked" in SQLite). The write was rolled back, so it is tried again
				if ($attempt >= $attempts) {
					throw $e;
				}
				usleep(mt_rand(5000, 50000));
			}
		}
	}

	/**
	 * One try at adding to the counter, inside a transaction, on the row as it is in the database
	 * @method addToDemand
	 * @static
	 * @protected
	 * @param {Streams_Stream} $stream
	 * @param {integer} $count
	 * @param {integer} $now
	 */
	protected static function addToDemand($stream, $count, $now)
	{
		$criteria = array('publisherId' => $stream->publisherId, 'name' => $stream->name);
		$begin = Streams_Stream::begin();
		$commit = Streams_Stream::commit();
		$begin->execute(null, $begin->shard(null, $criteria));
		try {
			// a write first, so that the row is locked before it is read: MySQL waits here for a booking that is
			// being counted, and SQLite, which cannot upgrade a read lock while another process is writing, does too
			Streams_Stream::update()->set(array('attributes' => new Db_Expression('attributes')))->where($criteria)->execute();
			$row = Streams_Stream::select()->where($criteria)->lock()->ignoreCache()->fetchDbRow();
			if ($row) {
				$attributes = $row->attributes ? json_decode($row->attributes, true) : array();
				$attributes = is_array($attributes) ? $attributes : array();
				$days = isset($attributes['demand']) && is_array($attributes['demand']) ? $attributes['demand'] : array();
				$since = gmdate('Y-m-d', $now - (Q_Config::get('Calendars', 'directory', 'demandDays', 30) - 1) * 86400);
				foreach (array_keys($days) as $day) {
					if ($day < $since) {
						unset($days[$day]);
					}
				}
				$today = gmdate('Y-m-d', $now);
				$days[$today] = (int)Q::ifset($days, $today, 0) + $count;
				ksort($days);
				$attributes['demand'] = $days;
				$json = Q::json_encode($attributes, Q::JSON_FORCE_OBJECT);
				Streams_Stream::update()->set(array('attributes' => $json))->where($criteria)->execute();
				$stream->attributes = $json;
			}
			$commit->execute(null, $commit->shard(null, $criteria));
		} catch (Exception $e) {
			// a write or a commit that the database refused leaves the transaction open: end it before trying again
			try {
				Streams_Stream::rollback()->execute(null, $commit->shard(null, $criteria));
			} catch (Exception $ignored) {
			}
			throw $e;
		}
	}

	/**
	 * The average and the count of the votes for a provider or a service
	 * @method rating
	 * @static
	 * @param {string} $of "service" or "provider"
	 * @param {string|null} $forId The id the votes were cast for
	 * @return {array} "average" (null without votes) and "count"
	 */
	static function rating($of, $forId)
	{
		$none = array('average' => null, 'count' => 0);
		$type = self::ratingType($of);
		if (!$type or !$forId) {
			return $none;
		}
		$total = new Users_Total();
		$total->forType = $type;
		$total->forId = $forId;
		if (!$total->retrieve('*', false, array('ignoreCache' => true)) or !$total->voteCount) {
			return $none;
		}
		return array('average' => round((float)$total->value, 2), 'count' => (int)$total->voteCount);
	}

	/**
	 * The last part of a service's stream name, which is the id that votes for the service use
	 * @method serviceId
	 * @static
	 * @param {Streams_Stream|string} $service The service stream, or its name
	 * @return {string}
	 */
	static function serviceId($service)
	{
		$parts = explode('/', is_string($service) ? $service : $service->name);
		return end($parts);
	}

	/**
	 * Reviews listed on a provider's page: the streams related to it with the relation type in the config
	 * Calendars/providers/reviewRelation. A review needs the attributes "rating" and "reviewerId"; its content is the text.
	 * @method reviews
	 * @static
	 * @param {string} $providerId
	 * @param {integer} [$limit] Defaults to Calendars/providers/reviewsLimit
	 * @return {array}
	 */
	static function reviews($providerId, $limit = null)
	{
		$type = self::setting('reviewRelation', null);
		if (!$type) {
			return array();
		}
		$limit = $limit ?: (int)self::setting('reviewsLimit', 5);
		$relations = Streams_RelatedTo::select()->where(array(
			'toPublisherId' => $providerId,
			'toStreamName' => self::NAME,
			'type' => $type
		))->orderBy('weight', false)->limit($limit)->ignoreCache()->fetchDbRows();
		$reviews = array();
		foreach ($relations as $relation) {
			$review = Streams_Stream::fetch(null, $relation->fromPublisherId, $relation->fromStreamName);
			if (!$review) {
				continue;
			}
			$reviewerId = $review->getAttribute('reviewerId');
			$reviews[] = array(
				'rating' => (int)$review->getAttribute('rating'),
				'text' => (string)$review->content,
				'title' => (string)$review->title,
				'reviewerId' => $reviewerId,
				'reviewer' => $reviewerId ? self::name($reviewerId) : '',
				'time' => $review->insertedTime
			);
		}
		return $reviews;
	}

	/**
	 * Suggest a brand from the colors and fonts of a website the provider already has. It runs the analysis of the
	 * Websites plugin, which needs a browser on the server, and changes nothing: the provider sees the suggestion
	 * and saves it.
	 * @method suggestBrand
	 * @static
	 * @param {string} $site An http or https address of a public site
	 * @return {array} A brand for cleanBrand(), with "site" set
	 */
	static function suggestBrand($site)
	{
		$site = trim((string)$site);
		$parts = parse_url($site);
		if (!preg_match('~^https?://~i', $site) or empty($parts['host'])) {
			throw new Q_Exception_WrongValue(array('field' => 'site', 'range' => 'an http or https address', 'value' => json_encode($site)));
		}
		// the analysis opens the address from the server, so it must not be one inside the server's network
		$ip = filter_var($parts['host'], FILTER_VALIDATE_IP) ? $parts['host'] : gethostbyname($parts['host']);
		if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			throw new Q_Exception_WrongValue(array('field' => 'site', 'range' => 'a public website', 'value' => json_encode($parts['host'])));
		}
		if (!class_exists('Websites_Webpage')) {
			throw new Q_Exception_MissingPlugin(array('plugin' => 'Websites'));
		}
		$analysis = Websites_Webpage::analyze($site);
		$brand = self::brandFromAnalysis($analysis);
		$brand['site'] = $site;
		return $brand;
	}

	/**
	 * A provider's page with everything it shows: the brand, the services, the reviews
	 * @method page
	 * @static
	 * @param {string} $providerId
	 * @param {string|null} [$viewerId]
	 * @return {array} What export() gives, and "services" and "reviews"
	 */
	static function page($providerId, $viewerId = null)
	{
		$page = self::export($providerId, $viewerId);
		$search = Calendars_Directory::search(array(
			'providerId' => $providerId,
			'limit' => (int)self::setting('servicesLimit', 24),
			'sort' => 'demand'
		));
		$page['services'] = $search['items'];
		$page['servicesTotal'] = $search['total'];
		$page['reviews'] = self::reviews($providerId);
		return $page;
	}

	/**
	 * A provider's page as it is sent to a browser
	 * @method export
	 * @static
	 * @param {string} $providerId
	 * @param {string|null} [$viewerId] Who is looking. Defaults to nobody
	 * @return {array} providerId, name, tagline, about, brand (the images as addresses), style, canEdit, exists,
	 *  rating, demand, url
	 */
	static function export($providerId, $viewerId = null)
	{
		$stream = self::fetch($providerId);
		$brand = self::brandOf($stream);
		$shown = $brand;
		foreach (array('logo', 'cover') as $field) {
			if (isset($shown[$field])) {
				$shown[$field] = self::imageUrl($shown[$field]);
				if (!$shown[$field]) {
					unset($shown[$field]);
				}
			}
		}
		return array(
			'providerId' => $providerId,
			'name' => self::name($providerId),
			'tagline' => $stream ? (string)$stream->getAttribute('tagline', '') : '',
			'about' => $stream ? (string)$stream->content : '',
			'brand' => $shown,
			'style' => self::style($brand),
			'canEdit' => self::canEdit($viewerId, $providerId),
			'fonts' => (object)self::setting('fonts', array()),
			'exists' => (bool)$stream,
			'rating' => self::rating('provider', $providerId),
			'demand' => self::demand($stream),
			'inDemand' => self::demand($stream) >= max(1, (int)Q_Config::get('Calendars', 'directory', 'inDemandMin', 3)),
			'url' => Q_Uri::url(array('module' => 'Calendars', 'action' => 'provider', 'providerId' => $providerId))
		);
	}
}
