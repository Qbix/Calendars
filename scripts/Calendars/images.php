#!/usr/bin/env php
<?php

if (!defined('RUNNING_FROM_APP')) {
	die("This script must be run from an app context.\n");
}

set_time_limit(0);

echo "[init] Starting holiday image generation\n";

/**
 * CONFIG
 */
$VERSIONS_MAX = Q_Config::get('Calendars', 'holidays', 'images', 'versionsMax', 3);
$EXT = 'jpg';
echo "[config] versionsMax={$VERSIONS_MAX}, ext={$EXT}\n";

/**
 * Batch config
 */
$BATCH_SIZE = (int) Q_Config::get('AI', 'images', 'batch', 2);
if ($BATCH_SIZE <= 1) {
	$BATCH_SIZE = 0;
}
echo "[config] batchSize={$BATCH_SIZE}\n";

/**
 * CLI options
 */
$opts = getopt('', array(
    'size:',
    'orientation:',
    'image:',
    'llm:',
    'text',
    'importance:',
    'weeks:',
    'only-fill-missing',
	'create-missing-streams',
	'more-languages::',
	'exclude::',
	'only:', 'dry-run', 'limit:', 'timeout:', 'dates:'
));

// --dates narrows the UTC window to exact calendar entries. --limit caps image requests.
$preview = isset($opts['dry-run']);
foreach (array('timeout', 'limit', 'weeks') as $arg) {
	if (isset($opts[$arg]) && !filter_var($opts[$arg], FILTER_VALIDATE_INT, array('options'=>array('min_range'=>1)))) {
		fwrite(STDERR, "Invalid --$arg (expected a positive integer)\n");
		exit(2);
	}
}
$timeout = isset($opts['timeout']) ? (int)$opts['timeout'] : 300;
$limit = isset($opts['limit']) ? (int)$opts['limit'] : PHP_INT_MAX;
$dates = array();
if (isset($opts['dates'])) {
	foreach (explode(',', $opts['dates']) as $day) {
		$day = trim($day);
		$d = DateTime::createFromFormat('!Y-m-d', $day);
		if (!$d || $d->format('Y-m-d') !== $day) {
			fwrite(STDERR, "Invalid --dates value. Use YYYY-MM-DD separated by commas.\n");
			exit(2);
		}
		$dates[$day] = true;
	}
}
if (isset($opts['only']) && !trim($opts['only'])) exit(2);
$APPLE_LANGUAGES = array(
	'en',
	'ar', 'ca', 'cs', 'da', 'de', 'el',
	'es',
	'fi', 'fr', 'fr-CA',
	'he', 'hi', 'hr', 'hu',
	'id', 'it',
	'ja',
	'ko',
	'ms',
	'nl', 'no',
	'pl', 'pt',
	'ro', 'ru',
	'sk', 'sv',
	'th',
	'tr',
	'uk',
	'vi',
	'zh'
);

// How far into the future to generate (weeks)
$WEEKS = (int) Q_Config::get('Calendars', 'holidays', 'images', 'weeks', 12);
if ($WEEKS <= 0) {
	$WEEKS = 12;
}

if (isset($opts['weeks'])) {
	$cliWeeks = (int) $opts['weeks'];
	if ($cliWeeks > 0) {
		$WEEKS = $cliWeeks;
		echo "[config] weeks overridden from CLI: {$WEEKS}\n";
	}
}

$onlyFillMissing = isset($opts['only-fill-missing']);
echo "[opts] onlyFillMissing=" . ($onlyFillMissing ? '1' : '0') . "\n";

$createMissingStreams = isset($opts['create-missing-streams']);
echo "[opts] createMissingStreams=" . ($createMissingStreams ? '1' : '0') . "\n";

$moreLanguagesOpt = Q::ifset($opts, 'more-languages', null);
$moreLanguages = ($moreLanguagesOpt !== null);
echo "[opts] moreLanguages=" . ($moreLanguages ? '1' : '0') . "\n";

$maxDate = (new DateTime('now', new DateTimeZone('UTC')))
	->modify('+' . $WEEKS . ' weeks')
	->format('Y-m-d');

$today = gmdate("Y-m-d");
echo "[config] today={$today}, futureWeeks={$WEEKS}, maxDate={$maxDate}\n";




$IMAGE_FAILS = 0;
$IMAGE_FAILS_MAX = 3;
$pendingImages = $pendingVision = array();

$baseOut = APP_WEB_DIR . DS . 'Q' . DS . 'plugins' . DS . 'Calendars' . DS . 'img' . DS . 'holidays';
$HEAL_EMPTY = array();  // [culture][key][year][lang] => true
if (!$preview && (!$dates || $createMissingStreams)) {
	$leafDirs = glob($baseOut . '/*/*/*/*', GLOB_ONLYDIR) ?: array();
	foreach ($leafDirs as $dir) {
	
		foreach (glob($dir . DS . '*', GLOB_ONLYDIR) ?: array() as $langDir) {
			if (healHolidayImageDir($langDir) === 'EMPTY') {
				// parse path: .../{culture}/{key}/{year-n}/{lang}
				$rel = str_replace($baseOut . DS, '', $langDir);
				@list($culture, $key, $ver, $lang) = explode(DS, $rel, 4);
				if (preg_match('/^(\d{4})-/', $ver, $m)) {
					$year = $m[1];
					$HEAL_EMPTY[$culture][$key][$year][$lang] = true;
					echo "[heal] Queued empty dir for regen: {$culture}/{$key}/{$year}/{$lang}\n";
				}
			}
		}
	}
	// Also queue empty version dirs (no languages at all)
	$versionDirs = glob($baseOut . '/*/*/*', GLOB_ONLYDIR) ?: array();
	foreach ($versionDirs as $verDir) {
	    $langs = glob($verDir . DS . '*', GLOB_ONLYDIR);
	    if (!$langs) {
	        $rel = str_replace($baseOut . DS, '', $verDir);
	        @list($culture, $key, $ver) = explode(DS, $rel, 3);
	        if (preg_match('/^(\d{4})-/', $ver, $m)) {
	            $year = $m[1];
	            echo "[heal] Found empty version dir: {$culture}/{$key}/{$year}, forcing regen\n";
	            $HEAL_EMPTY[$culture][$key][$year]['*'] = true;
	        }
	    }
	}
	
	
	echo "[heal] Scan complete\n";
	
	if ($createMissingStreams) {
		echo "[heal] Scanning for missing Streams/image entries...\n";
	
		$langDirs = glob($baseOut . '/*/*/*/*', GLOB_ONLYDIR) ?: array();
	
		foreach ($langDirs as $langDir) {
	
			if (isBrokenHolidayDir($langDir)) {
				continue;
			}
	
			$icon = str_replace(array(DS, APP_WEB_DIR . '/'), array('/', ''), $langDir);
			$icon = str_replace('Q/plugins/Calendars/', '{{Calendars}}/', $icon);
	
			$exists = Streams_Stream::select()
				->where(array(
					'publisherId' => Q::app(),
					'icon LIKE '  => $icon . '%'
				))
				->limit(1)
				->fetch();
	
			if ($exists) {
				continue;
			}
	
			echo "[heal] Missing stream for {$icon}, creating...\n";
	
			$candidates = glob($langDir . '/*x*.jpg');
			if (!$candidates) {
				echo "[heal] No raw image in {$langDir}, skipping stream\n";
				continue;
			}
	
			usort($candidates, function ($a, $b) {
				return filesize($b) - filesize($a);
			});
			$raw  = $candidates[0];
			$data = file_get_contents($raw);
	
			AI_LLM::createStream(
				'Streams/image',
				'holiday',
				array('icon' => $icon),
				array(
					'icon' => $icon,
					'contentType' => 'greeting'
				),
				array('accept' => true)
			);
	
			Q_Image::save(array(
				'data' => $data,
				'path' => $icon,
				'subpath' => "",
				'save' => 'Streams/image',
				'skipAccess' => true
			));
	
			echo "[heal] Stream repaired for {$icon}\n";
		}
	
		echo "[heal] Stream scan complete\n";
	}
}


// adapters

$imageAdapter = Q::ifset($opts, 'image', null);
$llmAdapter   = Q::ifset($opts, 'llm', null);

$allowText = isset($opts['text']);
$minImportance = Q::ifset($opts, 'importance', 7);

// ---------------------------------------------
// Holiday filtering
// ---------------------------------------------

$excludeOpt = Q::ifset($opts, 'exclude', null);
$onlyOpt    = Q::ifset($opts, 'only', null);

$excluded = array();
$onlyList = array();

if ($excludeOpt) {
	$excluded = array_map(function ($h) {
		return Q_Utils::normalize(trim($h));
	}, explode(',', strtolower($excludeOpt)));
	echo "[opts] exclude=" . implode(',', $excluded) . "\n";
}

if ($onlyOpt) {
	$onlyList = array_map(function ($h) {
		return Q_Utils::normalize(trim($h));
	}, explode(',', strtolower($onlyOpt)));
	echo "[opts] only=" . implode(',', $onlyList) . "\n";
}

echo "[opts] imageAdapter={$imageAdapter}, llmAdapter={$llmAdapter}, allowText=" . ($allowText ? '1' : '0') . ", minImportance={$minImportance}\n";

/**
 * Default: OpenAI + text
 */
if (!$imageAdapter) {
	$imageAdapter = 'openai';
	$allowText = true;
	echo "[opts] defaulting to imageAdapter=openai, allowText=1\n";
}

/**
 * Resolve size / orientation
 */
$orientation = isset($opts['orientation'])
	? strtolower($opts['orientation'])
	: 'square';

if (!empty($opts['size']) && preg_match('/^(\d+)x(\d+)$/', $opts['size'], $m)) {
	$width  = (int) $m[1];
	$height = (int) $m[2];
} else {
	switch ($orientation) {
		case 'portrait':
			$width = 1024; $height = 1536;
			break;
		case 'landscape':
			$width = 1536; $height = 1024;
			break;
		default:
			$width = 1024; $height = 1024;
	}
}
$size = $width . 'x' . $height;
echo "[config] orientation={$orientation}, size={$size}\n";

/**
 * Load configs
 */
echo "[load] Loading holiday configs...\n";

$globalHolidays = json_decode(
	@file_get_contents(CALENDARS_PLUGIN_CONFIG_DIR . DS . 'holidays.json'),
	true
);
$holidaysWithCountries = json_decode(
	@file_get_contents(CALENDARS_PLUGIN_CONFIG_DIR . DS . 'holidaysWithCountries.json'),
	true
);
$holidaysWithDates = json_decode(
	@file_get_contents(CALENDARS_PLUGIN_CONFIG_DIR . DS . 'holidaysWithDates.json'),
	true
);
$countryLanguages = json_decode(
	@file_get_contents(PLACES_PLUGIN_CONFIG_DIR . DS . 'languages.json'),
	true
);
$festivenessMap = json_decode(
	@file_get_contents(CALENDARS_PLUGIN_CONFIG_DIR . DS . 'festiveness.json'),
	true
);
$holidayImportance = json_decode(
	@file_get_contents(CALENDARS_PLUGIN_CONFIG_DIR . DS . 'importance.json'),
	true
);

if (!$globalHolidays || !$countryLanguages) {
	die("[error] Failed to load configs\n");
}

echo "[load] Loaded " . count($globalHolidays) . " dates from holidays.json\n";
echo "[load] Loaded configs OK\n";

/**
 * Collect languages
 */
$allLanguages = array();
foreach ($countryLanguages as $langs) {
	if (!is_array($langs)) continue;
	foreach ($langs as $lang) {
		$allLanguages[$lang] = true;
	}
}
echo "[load] Collected " . count($allLanguages) . " unique languages\n";

/**
 * Scene templates
 */
$SCENES = array(
	'somber' => array(
		'a solemn ceremonial scene with restrained motion, symbolic objects, and reverent atmosphere',
		'a quiet commemorative composition with low movement and dignified presence',
		'a reflective painterly scene centered on remembrance and collective memory'
	),
	'universal' => array(
		'an ornate cultural scene featuring traditional objects and symbolism',
		'a richly detailed cultural environment emphasizing craftsmanship',
		'a layered painterly composition inspired by historical poster traditions'
	),
	'festive' => array(
		'a vivid celebratory scene filled with light, motion, and ornamentation',
		'a joyful composition combining cultural motifs and dramatic lighting',
		'a richly ornamented festive environment with gathering and ritual'
	)
);

/**
 * Prompt templates
 */
$TEMPLATES = array(
	'somber' => array(
		'Respectful commemorative image for {{culture}} holiday of {{holiday}}. {{scene}}. Text in {{language}}.',
		'Memorial-style image for {{culture}} holiday of {{holiday}}. {{scene}}. Text in {{language}}.'
	),
	'universal' => array(
		'Highly detailed cultural image for {{culture}} holiday of {{holiday}}. {{scene}}. Text in {{language}}.',
		'Artistic holiday illustration for {{culture}} holiday of {{holiday}}. {{scene}}. Text in {{language}}.'
	),
	'festive' => array(
		'Vibrant celebratory image for {{culture}} holiday of {{holiday}}. {{scene}}. Text in {{language}}.',
		'Festive holiday image for {{culture}} holiday of {{holiday}}. {{scene}}. Text in {{language}}.'
	)
);

echo "[templates] Loaded scene and prompt templates\n";

/**
 * Festiveness tier
 */
function festivenessTier($holidayKey, $festivenessMap)
{
	if (!isset($festivenessMap[$holidayKey])) return 'universal';
	$v = (int) $festivenessMap[$holidayKey];
	if ($v <= 3) return 'somber';
	if ($v <= 6) return 'universal';
	return 'festive';
}

/**
 * Prompt generator
 */
function generatePrompt(
	$culture,
	$holiday,
	$languageName,
	$scene,
	$template,
	$orientation,
	$allowText,
	$imageAdapter
) {
	$prompt = str_replace(
		array('{{culture}}', '{{holiday}}', '{{scene}}', '{{language}}'),
		array($culture, $holiday, $scene, $languageName),
		$template
	);

	switch ($orientation) {
		case 'portrait':  $prompt .= ' Vertical composition.'; break;
		case 'landscape': $prompt .= ' Wide cinematic composition.'; break;
		default:          $prompt .= ' Balanced square composition.';
	}

	if ($allowText) {
		$prompt .= "\nProminent holiday greeting with title and subtitle.";
	} else {
		$prompt .= "\nDo NOT render any text or writing.";
	}

	$prompt .= "\nHigh detail. Ornate. Painterly. Cinematic lighting.";

	/* IMPORTANT: style constraints ONLY for OpenAI */
	if ($imageAdapter === 'openai') {
		$prompt .= <<<EOT

No flat illustration.
No cartoon style.
No minimalism.
No flat vector art.
Very important:
No Studio Ghibli style.
No storybook illustration.
No pastel children's art.
EOT;
	}

	return $prompt;
}

/**
 * Adapters
 */
$image = AI_Image::create($imageAdapter);
$llm   = $llmAdapter ? AI_LLM::create($llmAdapter) : null;
if ($llmAdapter && (!$llm || !AI_LLM::observations('Streams/image', 'holiday'))) {
	fwrite(STDERR, "[error] Missing LLM adapter or holiday observations. Check AI configuration.\n");
	exit(2);
}

if (!$image) {
	die("[error] Missing image adapter: {$imageAdapter}\n");
}

echo "[adapters] image={$imageAdapter}, llm=" . ($llm ? $llmAdapter : 'none') . "\n";

/**
 * Batch helpers
 */
$batchCounts = array(
	'image' => 0,
	'llm' => 0
);
function batchUse($batchName) {
	global $batchCounts, $BATCH_SIZE;
	if ($BATCH_SIZE && $batchCounts[$batchName] === 0) {
		echo "[batch] begin {$batchName}\n";
		Q_Utils::batchUse($batchName);
	}
}
function batchCommit($batchName) {
	global $batchCounts, $BATCH_SIZE;
	$batchCounts[$batchName]++;
	echo "[batch] commit {$batchName} ({$batchCounts[$batchName]})\n";
	if ($BATCH_SIZE && $batchCounts[$batchName] >= $BATCH_SIZE) {
		echo "[batch] execute {$batchName}\n";
		Q_Utils::batchExecute($batchName);
		$batchCounts[$batchName] = 0;
	}
}

/**
 * MAIN LOOP
 */
echo "[main] Beginning main generation loop\n";

$stats = array(
	'dates_processed' => 0,
	'dates_skipped_past' => 0,
	'dates_skipped_future' => 0,
	'holidays_processed' => 0,
	'holidays_skipped_importance' => 0,
	'images_requested' => 0,
	'images_skipped_exists' => 0
);

$langInfo = Q_Text::languagesInfo();

echo "[loop] ========== GENERATION RUN ==========\n";
ksort($globalHolidays, SORT_STRING);
$seenRanges = array();
foreach ($globalHolidays as $date => $entries) {
	if ($dates && !isset($dates[$date])) continue;
	if ($date > $maxDate) {
		$stats['dates_skipped_future']++;
		continue;
	}
	$stats['dates_processed']++;
	echo "[date] Considering {$date}\n";
	$year = substr($date, 0, 4);

	$holidayCount = 0;
	foreach ($entries as $entry) {
		foreach ($entry as $culture => $holidays) {
			$holidayCount += count($holidays);
		}
	}
	echo "[date] {$date} has {$holidayCount} holiday(s)\n";

	foreach ($entries as $entry) {
		foreach ($entry as $culture => $holidays) {
			foreach ($holidays as $holiday) {

				$range = holidayImageRange($holidaysWithDates, $culture, $holiday, $date, $today, $maxDate);
				if (!$range) {
					echo "[skip] '{$holiday}' ({$culture}) not active or upcoming\n";
					continue;
				}


				$key = Q_Utils::normalize($holiday);
				$tier = festivenessTier($key, $festivenessMap);
				list($startDate, $endDate) = $range;
				$year = substr($startDate, 0, 4);
				$id = "$culture/$holiday/$startDate/$endDate";
				if (isset($seenRanges[$id])) continue;
				$seenRanges[$id] = true;
				$importance = Q::ifset($holidayImportance, $key, 0);

				if ($key === 'new_year_s_day' && !isset($holidayImportance[$key])) {
					$importance = Q::ifset($holidayImportance, 'new_year_s_day', 0);
				}
				// Apply CLI holiday filters

				if ($onlyList && !in_array($key, $onlyList, true)) {
					echo "[skip] '{$holiday}' not in --only list\n";
					continue;
				}

				if ($excluded && in_array($key, $excluded, true)) {
					echo "[skip] '{$holiday}' excluded via CLI\n";
					continue;
				}

				// If expanding to many languages, only do so for high-importance holidays
				$MORE_LANGUAGES_MIN_IMPORTANCE = 9;

				if ($moreLanguages && $importance < $MORE_LANGUAGES_MIN_IMPORTANCE) {
					echo "[skip] '{$holiday}' importance={$importance} < {$MORE_LANGUAGES_MIN_IMPORTANCE} for --more-languages\n";
					continue;
				}

				if ($importance < $minImportance) {
					echo "[skip] '{$holiday}' importance={$importance} < {$minImportance}\n";
					$stats['holidays_skipped_importance']++;
					continue;
				}

				$stats['holidays_processed']++;
				echo "[holiday] '{$holiday}' ({$culture}) tier={$tier} importance={$importance}\n";

				$countries = Q::ifset($holidaysWithCountries, $culture, $holiday, 'countries', array());
				$MAX_LANGUAGES_DEFAULT = 10;
				$languagesPerCountry = 4;
				$languageCounts = array();

				echo "[holiday] Found " . count($countries) . " countries\n";

				// Collect languages from actual holiday countries only
				$langs = array();
				foreach ($countries as $country) {
					if ($country === null) {
						echo "[holiday] Reached diaspora separator\n";
						break;
					}
					$countryLangs = Q::ifset($countryLanguages, $country, array());
					echo "[country] {$country}: " . count($countryLangs) . " languages\n";
					foreach ($countryLangs as $lang) {
						$langs[$lang] = true;
					}
				}
				$baseLanguages = array_keys($langs);

				// If --more-languages is provided, INTERSECT with Apple-supported languages
				if ($moreLanguages) {
					// Case 1: Explicit override list: --more-languages=ru,ko,ar
					if (is_string($moreLanguagesOpt) && strlen($moreLanguagesOpt)) {
						$forced = array_map('trim', explode(',', strtolower($moreLanguagesOpt)));
						$languages = array_values(array_unique(array_merge(
							$baseLanguages,
							$forced
						)));
						echo "[holiday] Forcing languages via CLI: " . implode(', ', $forced) . "\n";
					} else {
						$appleSet = array_fill_keys($APPLE_LANGUAGES, true);
						$languages = array_values(array_filter($baseLanguages, function ($l) use ($appleSet) {
							return isset($appleSet[$l]);
						}));
						echo "[holiday] Intersecting languages with Apple App Store list (" . count($APPLE_LANGUAGES) . ")\n";
					}
				} else {
					$languages = $baseLanguages;
				}

				// Filter invalid / unknown language codes
				$languages = array_values(array_filter($languages, function ($lang) use ($langInfo) {
					return !empty($langInfo[$lang]['name']);
				}));

				sort($languages);

				echo "[holiday] Selected " . count($languages) . " languages: " . implode(', ', $languages) . "\n";


				echo "[holiday] Selected " . count($languages) . " languages: " . implode(', ', $languages) . "\n";

				$base = $baseOut . DS . $culture . DS . $key;

				$dirs = glob($base . DS . $year . '-*', GLOB_ONLYDIR) ?: array();
				@sort($dirs, SORT_NATURAL);


				rsort($dirs, SORT_NATURAL);
				$reuseDir = null;
				if ($onlyFillMissing && $dirs) {
					// A partially completed batch can already have some healthy languages.
					$reuseDir = $dirs[0];
					foreach ($dirs as $version) {
						foreach ($languages as $index => $lang) {
							$candidate = $version . DS . $lang;
							if (is_dir($candidate) && !isBrokenHolidayDir($candidate)) {
								unset($languages[$index]);
								$stats['images_skipped_exists']++;
							}
						}
					}
					if (!$languages) {
						echo "[skip] All languages covered for $culture/$key/$year\n";
						continue;
					}
				} else {
					foreach ($dirs as $version) {
						foreach (glob($version . DS . '*', GLOB_ONLYDIR) ?: array() as $candidate) {
							if (!isBrokenHolidayDir($candidate)) continue 2;
						}
						$reuseDir = $version;
						break;
					}
				}

				if (!$reuseDir && !$onlyFillMissing) {
					$x = glob($base . DS . $year . '-*', GLOB_ONLYDIR);
					$existing = $x ? $x : array();
					if (count($existing) >= $VERSIONS_MAX) {
						echo "[skip] Version cap reached for {$culture}/{$key}/{$year}\n";
						continue;
					}
				}

				if (!$languages) {
					echo "[skip] No supported languages for $culture/$key\n";
					continue;
				}
				if ($preview) {
					echo "[dry-run] $startDate..$endDate $culture/$key languages=" . implode(',', $languages) . "\n";
					continue;
				}
				if ($reuseDir) {
					$outDir = $reuseDir;
				} else {
					$realVersion = nextHolidayVersion($baseOut, $culture, $key, $year);
					$outDir = $baseOut . DS . $culture . DS . $key . DS . $year . '-' . $realVersion;
					mkdir($outDir, 0755, true);
					echo "[mkdir] Created {$outDir}\n";
				}


				foreach ($languages as $lang) {

					if ($moreLanguages) {
						$langDir = $outDir . DS . $lang;
						if (is_dir($langDir) && !isBrokenHolidayDir($langDir)) {
							echo "[skip] {$lang} already exists, --more-languages only fills missing\n";
							continue;
						}
					}

					if (empty($langInfo[$lang]['name'])) {
						echo "[skip] Language '{$lang}' has no name info\n";
						continue;
					}

					echo "[lang] Processing {$lang} (" . $langInfo[$lang]['name'] . ")\n";

					$langDir = $outDir . DS . $lang;

					$forceHeal = isset($HEAL_EMPTY[$culture][$key][$year]['*'])
          			          || isset($HEAL_EMPTY[$culture][$key][$year][$lang]);


					if (is_dir($langDir) && !$forceHeal) {
						if (!isBrokenHolidayDir($langDir)) {
							echo "[skip] {$langDir} already exists with images\n";
							continue;
						}
						echo "[heal] Regenerating broken/empty dir {$langDir}\n";
					}

					if ($forceHeal) {
						echo "[heal] Forcing regeneration into empty dir: {$langDir}\n";
					}

					if (is_dir($langDir) && isBrokenHolidayDir($langDir)) {
						echo "[heal] Incomplete language dir detected: {$langDir}\n";
					}

					if (!is_dir($langDir)) {
						mkdir($langDir, 0755, true);
						echo "[mkdir] Created {$langDir}\n";
					}


					$path = $langDir . DS . $size . '.' . $EXT;

					$scene    = $SCENES[$tier][array_rand($SCENES[$tier])];
					$template = $TEMPLATES[$tier][array_rand($TEMPLATES[$tier])];

					$prompt = generatePrompt(
						$culture,
						$holiday,
						$langInfo[$lang]['name'],
						$scene,
						$template,
						$orientation,
						$allowText,
						$imageAdapter
					);

					echo "[gen] Target: {$path}\n";
					echo "[prompt] " . substr(str_replace("\n", " ", $prompt), 0, 120) . "...\n";


					$attributes = array(
						// semanticExtraction
						'title' => "Happy {$holiday}",
						'holidayName' => $holiday,
						'startDate' => $startDate,
						'endDate'   => $endDate,

						// Jewish,
						'culture' => $culture,

						// holidayAnalysis
						'holidayImportance' => $importance,

						// languageQuality
						'language' => $lang,

						// culturalRelevance
						'countries' => $countries,
						'culturalSpecificity' => count($countries) ? 7 : null,

						// timing
						'dates' => array(array($startDate, $endDate)),
						'evergreen' => 0,

						// contentClassification
						'contentType' => 'greeting',
						'occasion' => array($key),
						'tone' => array($tier),
						'sentiment' => 'positive',

						// discoveryQuality
						'keywords' => array_map('strtolower', preg_split('/\s+/', $holiday)),
						'confidence' => 0.6
					);


					batchUse('image');

					$streamType = 'Streams/image';
					$observationsType = 'holiday';
					$options = array(
						'format' => $EXT,
						'width'  => $width,
						'height' => $height,
						'callback' => function ($r) use (
							$path,
							$llm,
							$streamType,
							$observationsType,
							$attributes,
							$imageAdapter
						) {
							global $IMAGE_FAILS, $IMAGE_FAILS_MAX, $pendingImages;
							if (!isset($pendingImages[$path])) return;
							unset($pendingImages[$path]);
							if (empty($r['data'])) {
								$IMAGE_FAILS++;
								$reason = holidayImageError(isset($r['error']) ? $r['error'] : null);
								fwrite(STDERR, "[image error] $imageAdapter $path $reason\n");
								if ($IMAGE_FAILS >= $IMAGE_FAILS_MAX) exit(1);
								return;
							}
							processGeneratedImage($r, $path, $llm, $streamType, $observationsType, $attributes);
						}
					);

					/*
					* Adapter-specific options
					*/
					switch ($imageAdapter) {
						case 'google':
							$options['size'] = $size;
							echo "[adapter] Google: size={$size}\n";
							break;

						case 'openai':
							$options['timeout'] = $timeout;
							$options['size'] = $size;
							$options['quality'] = 'hd';
							echo "[adapter] OpenAI: size={$size}, quality=hd\n";
							break;

						case 'ideogram':
						default:
							echo "[adapter] Ideogram: using defaults\n";
							// ideogram: no size, no quality
							break;
					}

					echo "[api] Requesting image generation...\n";
					$pendingImages[$path] = true;
					try {
						$result = $image->generate($prompt, $options);
					} catch (Throwable $e) {
						fwrite(STDERR, "[generation] " . holidayImageError($e->getMessage()) . "\n");
						exit(1);
					}
					// Some adapters return immediate failures without invoking the callback.
					if (isset($pendingImages[$path]) && is_array($result)
						&& (!empty($result['error']) || !empty($result['data']))) {
						$options['callback']($result);
					}
					$stats['images_requested']++;

					batchCommit('image');
					if ($stats['images_requested'] >= $limit) break 5;
				}
			}
		}
	}
}

if ($BATCH_SIZE) {
	echo "[batch] Final flush starting\n";
	if ($batchCounts['image']) {
		echo "[batch] Flushing {$batchCounts['image']} pending image requests\n";
		Q_Utils::batchExecute('image');
	}
	if ($batchCounts['llm']) {
		echo "[batch] Flushing {$batchCounts['llm']} pending LLM requests\n";
		Q_Utils::batchExecute('llm');
	}
}

foreach (array_merge(array_keys($pendingImages), array_keys($pendingVision)) as $missing) {
	fwrite(STDERR, "[error] Missing image or vision callback for $missing\n");
	$IMAGE_FAILS++;
}

echo "\n[stats] ========== GENERATION COMPLETE ==========\n";
echo "[stats] Dates processed: {$stats['dates_processed']}\n";
echo "[stats] Dates skipped (past): {$stats['dates_skipped_past']}\n";
echo "[stats] Dates skipped (future): {$stats['dates_skipped_future']}\n";
echo "[stats] Holidays processed: {$stats['holidays_processed']}\n";
echo "[stats] Holidays skipped (importance): {$stats['holidays_skipped_importance']}\n";
echo "[stats] Images requested: {$stats['images_requested']}\n";
echo "[stats] Images skipped (exists): {$stats['images_skipped_exists']}\n";
if ($IMAGE_FAILS) {
	fwrite(STDERR, "[error] $IMAGE_FAILS failure(s). Check the messages above.\n");
	exit(1);
}
echo "[done] Holiday image generation complete\n";


function processGeneratedImage(
	$r,
	$path,
	$llm,
	$streamType,
	$observationsType,
	$attributes
) {
	if (empty($r['data'])) {
		echo "[callback] ERROR: empty image result for {$path}\n";
		@unlink($path);          // ensure healer can retry
		@rmdir(dirname($path)); // remove poisoned empty lang dir
		return;
	}

	// normalize OpenAI-style payloads
	if (is_array($r['data']) && isset($r['data'][0]['b64_json'])) {
		$r['data'] = base64_decode($r['data'][0]['b64_json']);
	}

	$data = $r['data'];

	echo "[callback] Image generated successfully\n";
	echo "[callback] Writing to: {$path}\n";
	if (file_put_contents($path, $data, LOCK_EX) !== strlen($data)) {
		$GLOBALS['IMAGE_FAILS']++;
		fwrite(STDERR, "[error] Could not write $path\n");
		return;
	}
	echo "[callback] File size: " . strlen($data) . " bytes\n";

	if (!$llm) {
		echo "[callback] No LLM configured, finalizing stream directly\n";
		finalizeStream($streamType, $observationsType, $path, $attributes, $data);
		return;
	}

	$GLOBALS['pendingVision'][$path] = true;
	batchUse('llm');

	echo "[llm] Processing observations for generated image\n";

	$llm->process(
		array('images' => array($r['data'])),
		AI_LLM::observations($streamType, $observationsType),
		array(),
		array(
			'callback' => function ($results) use (
				$attributes,
				$streamType,
				$observationsType,
				$path,
				$data
			) {
				unset($GLOBALS['pendingVision'][$path]);
				echo "[llm] Observations processing complete\n";
				$llmAttrs = AI_LLM::attributesFromObservationResults(
					$results,
					$streamType,
					$observationsType
				);
				// Never allow LLM to override canonical calendar truth
				unset(
					$llmAttrs['startDate'],
					$llmAttrs['endDate'],
					$llmAttrs['dates']
				);
				$attributes = array_merge($attributes, $llmAttrs);
				finalizeStream($streamType, $observationsType, $path, $attributes, $data);
			}
		)
	);

	batchCommit('llm');
}

function finalizeStream($streamType, $observationsType, $path, $attributes, $data) {
	echo "[finalize] Starting finalization for {$path}\n";

	$icon = str_replace(array(DS, APP_WEB_DIR . '/'), array('/', ''), dirname($path));
	$icon = str_replace('Q/plugins/Calendars/', '{{Calendars}}/', $icon);
	echo "[finalize] Icon path: {$icon}\n";

	$ok = AI_LLM::createStream(
		$streamType,
		$observationsType,
		array(
			'icon' => $icon
		),
		$attributes,
		array(
			'accept' => true // NOTE: we are assuming the LLM generates acceptable images here
		)
	);

	if ($ok) {
		echo "[finalize] Stream created successfully\n";
		$tempKey = 'tmp_' . uniqid('', true);
		echo "[finalize] Saving image with tempKey: {$tempKey}\n";
		$paths = Q_Image::save(array(
			'data' => $data,
			'path' => $icon,
			'subpath' => "",
			'save' => 'Streams/image',
			'skipAccess' => true
		));
		if (!$paths) {
			$GLOBALS['IMAGE_FAILS']++;
			fwrite(STDERR, "[error] Q_Image::save failed. Keeping $path\n");
			return;
		}
		echo "[finalize] Image saved, unlinking temp file: {$path}\n";
		@unlink($path);
		echo "[finalize] Finalization complete\n";
	} else {
		$GLOBALS['IMAGE_FAILS']++;
		echo "[finalize] ERROR: Stream creation failed for {$path}\n";
	}
}

function nextHolidayVersion($baseDir, $culture, $key, $year)
{
	$dir = $baseDir . DS . $culture . DS . $key;
	if (!is_dir($dir)) return 1;

	$max = 0;
	foreach (glob($dir . DS . $year . '-*', GLOB_ONLYDIR) as $d) {
		if (preg_match('/-(\d+)$/', $d, $m)) {
			$max = max($max, (int) $m[1]);
		}
	}
	return $max + 1;
}

function healHolidayImageDir($dir)
{
	// If already finalized (any *x*.jpg exists), do nothing
	$finals = glob($dir . DS . '*x*.jpg');
	if ($finals) {
		return false; // fully healthy
	}

	// Detect raw image variants
	$candidates = glob($dir . DS . '*x*.jpg');
	if (!$candidates) {
		echo "[heal] No raw source in {$dir}, queuing regen\n";
		return 'EMPTY';
	}

	// Pick the largest available raw image
	usort($candidates, function ($a, $b) {
		return filesize($b) - filesize($a);
	});
	$raw = $candidates[0];

	echo "[heal] Repairing {$dir} from " . basename($raw) . "\n";

	$data = file_get_contents($raw);
	if (!$data) {
		echo "[heal] ERROR: Could not read {$raw}\n";
		return;
	}

	$icon = str_replace(array(DS, APP_WEB_DIR . '/'), array('/', ''), $dir);
	$icon = str_replace('Q/plugins/Calendars/', '{{Calendars}}/', $icon);

	$paths = Q_Image::save(array(
		'data' => $data,
		'path' => $icon,
		'subpath' => "",
		'save' => 'Streams/image',
		'skipAccess' => true
	));

	if ($paths) {
		echo "[heal] Repaired {$dir}\n";
		foreach ($candidates as $f) {
			@unlink($f);
		}
		return true;
	}

	echo "[heal] ERROR: Q_Image::save failed for {$dir}\n";
	return false;
}

function isBrokenHolidayDir($dir)
{
	if (!is_dir($dir)) return false;

	$files = glob($dir . DS . '*x*.jpg');
	if (!$files) {
		return true; // EMPTY DIR IS BROKEN
	}

	foreach ($files as $f) {
		if (!is_file($f) || filesize($f) === 0) {
			return true;
		}
	}
	return false;
}

// Tie both eligibility and metadata to the same occurrence, including multi-day holidays.
function holidayImageRange($calendar, $culture, $holiday, $date, $today, $maxDate)
{
	$name = trim($holiday);
	if (empty($calendar[$culture][$name])) return false;
	foreach ($calendar[$culture][$name] as $range) {
		if (!isset($range[0], $range[1])) continue;
		list($start, $end) = $range;
		if ($start <= $date && $date <= $end && $end >= $today && $start <= $maxDate) {
			return array($start, $end);
		}
	}
	return false;
}

// Only log diagnostic fields. Never dump image bytes or request headers.
function holidayImageError($error)
{
	if (is_array($error) && isset($error['error'])) $error = $error['error'];
	$parts = array();
	if (is_array($error)) {
		foreach (array('status', 'type', 'code', 'param', 'message') as $key) {
			if (isset($error[$key]) && is_scalar($error[$key])) $parts[] = "$key=" . $error[$key];
		}
	} elseif (is_string($error)) {
		$parts[] = $error;
	}
	$msg = trim(implode(' ', $parts));
	if ($msg === '') return 'No adapter error details. Check API logs and transport timeout.';
	$msg = preg_replace('/Bearer\s+\S+|sk-[^\s,]+/i', '[redacted]', $msg);
	return substr(preg_replace('/[[:cntrl:]]+/', ' ', $msg), 0, 800);
}

function getAppleLanguages()
{
	return array(
		"ar","ca","cs","da","de","el","en","es","fi","fr","he","hi","hr","hu","id",
		"it","ja","ko","ms","nl","no","pl","pt","ro","ru","sk","sv","th","tr","uk",
		"vi","zh"
	);
}
