<?php
if (!defined('ABSPATH')) exit;

// Hook to apply server-side translations before output is sent to the browser
add_action ( 'template_redirect', function () {
	// Some themes/plugins (e.g. certain LMS course player templates) trigger the
	// template_redirect action more than once within the same request. This closure
	// declares several named global functions (normalizeText, processTextNodes, etc.);
	// running it again would attempt to redeclare them and cause a PHP fatal error.
	static $gptranslate_serverside_already_ran = false;
	if ($gptranslate_serverside_already_ran) {
		return;
	}
	$gptranslate_serverside_already_ran = true;

	if (is_admin ()) {
		return;
	}

	$raw_request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
	$uri = esc_url_raw( $raw_request_uri );
		
	$settings = get_option ( 'gptranslate_options', [ ] );

	if (empty ( $settings ['serverside_translations'] ) || $settings ['serverside_translations'] != 1)
		return;

	// Skip translating 404 pages, unless the admin explicitly opted in via
	// the "Translate 404 pages" setting.
	if ( is_404() && empty( $settings['translate_404_pages'] ) ) {
		return;
	}

	// Pages excluded from translation ("Exclude links from rewriting" patterns) are never translated
	if ( ! empty( $GLOBALS['gptranslate_page_excluded'] ) ) {
		return;
	}

	// Skip static assets and admin/API routes
	if (preg_match ( '#\.(ico|png|jpe?g|gif|svg|css|js|woff2?|ttf|eot|mp4|webm)$#i', $uri ) || strpos ( $uri, '/wp-' ) === 0 || strpos ( $uri, '/wp-json/' ) === 0) {
		return;
	}

	function gpt_sanitize_translation_values($json) {
		$arr = json_decode($json ?? '', true);
		if (!is_array($arr)) return [];
		// Blank keys (only whitespace) would match everywhere in the page: never use them
		return array_map('gpt_clean_translation_value', gpt_remove_blank_translation_keys($arr));
	}

	/**
	 * Decode the HTML entities of the rendered page into UTF-8 characters, except the ones of the markup characters
	 * (&lt; &gt; &amp; in any form) and the quotes: an encoded text must stay text and never turn into a live tag
	 *
	 * @param string $html
	 * @return string
	 */
	function gpt_decode_page_entities($html) {
		$result = preg_replace_callback('~&(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#[xX][0-9a-fA-F]+);~', function ($matches) {
			$decoded = html_entity_decode($matches[0], ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
			if ($decoded === $matches[0] || strpbrk($decoded, '<>&') !== false) {
				return $matches[0];
			}
			return $decoded;
		}, $html);
		return $result === null ? $html : $result;
	}

	/**
	 * Replace the value of an attribute of an HTML tag. The value ends at the same quote that opens it (an apostrophe
	 * inside "..." or a double quote inside '...' is part of the value) and the new value is inserted as it is: a plain
	 * preg_replace() replacement would read $1, \1 or ${1} in a text as back references and drop them (e.g. "Only $5").
	 *
	 * @param string $tag
	 * @param string $attribute Attribute name
	 * @param string $quote The quote used by the attribute in the tag
	 * @param string $value New value, already escaped
	 * @return string
	 */
	function gpt_replace_tag_attribute($tag, $attribute, $quote, $value) {
		$quoteRe = preg_quote($quote, '/');
		$replacement = $attribute . '=' . $quote . $value . $quote;
		$result = preg_replace_callback('/\b' . preg_quote($attribute, '/') . '\s*=\s*' . $quoteRe . '.*?' . $quoteRe . '/i', function ($matches) use ($replacement) {
			return $replacement;
		}, $tag, 1);
		return $result === null ? $tag : $result;
	}

	/**
	 * Translate the placeholder attribute of the form controls (option "Translate placeholders") from the translations stored with the page
	 * (alt_translations: the client side saves them as it does for the alt of the images). Exact match of the whole value. The translated tags
	 * are marked (data-gpt-placeholder-translated) so that the client side does not send them again to the translation engine
	 *
	 * @param string $html
	 * @param array $altTranslations
	 * @param bool $caseInsensitive
	 * @return string
	 */
	function gpt_apply_placeholder_translations($html, $altTranslations, $caseInsensitive) {
		if (empty($altTranslations) || !is_array($altTranslations)) {
			return $html;
		}
		$normalize = function ($text) use ($caseInsensitive) {
			$text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$text = trim(preg_replace('~(?:\s|\xC2\xA0)+~', ' ', str_replace('"', "'", $text)));

			return $caseInsensitive ? (function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text)) : $text;
		};
		$lookup = [];
		foreach ($altTranslations as $originalText => $translatedText) {
			$key = $normalize($originalText);
			if ($key !== '' && is_string($translatedText) && trim($translatedText) !== '' && !isset($lookup[$key])) {
				$lookup[$key] = htmlspecialchars(wp_strip_all_tags(trim($translatedText)), ENT_QUOTES, 'UTF-8', false);
			}
		}
		if (!$lookup) {
			return $html;
		}
		$result = preg_replace_callback('~(<[a-z][a-z0-9:-]*(?:\s[^>]*?)?\s)placeholder(\s*=\s*)(["\'])(.*?)\3([^>]*>)~is', function ($m) use ($lookup, $normalize) {
			// A tag with another tag inside its attributes (e.g. a LiteSpeed <esi:include>): left untouched. Already translated: left as it is
			if (strpos(substr($m[0], 1), '<') !== false || strpos($m[1], 'data-gpt-placeholder-translated') !== false) {
				return $m[0];
			}
			$key = $normalize($m[4]);
			if ($key === '' || !isset($lookup[$key])) {
				return $m[0];
			}

			return $m[1] . 'data-gpt-placeholder-translated="1" placeholder' . $m[2] . $m[3] . $lookup[$key] . $m[3] . $m[5];
		}, $html);

		return $result === null ? $html : $result;
	}

	/**
	 * Whether the query string of a URL has one of the parameters of the "Strip server query string" setting: comma-separated names, case
	 * insensitive; a name ending with * matches all the parameters starting with it
	 *
	 *
	 * @param string $url
	 * @param string $list
	 * @return bool
	 */
	function gpt_has_strip_query_param($url, $list) {
		$names = array();
		$prefixes = array();
		foreach (explode(',', strtolower((string) $list)) as $configuredName) {
			$configuredName = trim($configuredName);
			if ($configuredName === '') {
				continue;
			}
			if (substr($configuredName, -1) === '*') {
				if (strlen($configuredName) > 1) {
					$prefixes[] = substr($configuredName, 0, -1);
				}
			} else {
				$names[] = $configuredName;
			}
		}
		if (!$names && !$prefixes) {
			return false;
		}
		$url = (string) $url;
		$queryPos = strpos($url, '?');
		if ($queryPos === false) {
			return false;
		}
		$hashPos = strpos($url, '#', $queryPos);
		$query = $hashPos !== false ? substr($url, $queryPos + 1, $hashPos - $queryPos - 1) : substr($url, $queryPos + 1);
		foreach (explode('&', $query) as $pair) {
			if ($pair === '') {
				continue;
			}
			$name = strtolower(preg_replace('~\[.*$~', '', urldecode((string) strtok($pair, '='))));
			if (in_array($name, $names, true)) {
				return true;
			}
			foreach ($prefixes as $prefix) {
				if (strpos($name, $prefix) === 0) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a query string parameter never identifies a page: campaign, click and referral tracking (utm_*, gclid, fbclid...), cache busting
	 * of Cloudflare, Joomla Smart Search highlight. The names are case insensitive. Pages that differ only by these parameters are the same page:
	 * they share the same translation record
	 *
	 * @param string $name Parameter name
	 * @return bool
	 */
	function gpt_is_ignored_query_param($name) {
		static $names = array('highlight', 'gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'fbclid', 'yclid', 'ttclid', 'twclid', 'igshid',
			'li_fat_id', 'mc_cid', 'mc_eid', '_ga', '_gl', '_hsenc', '_hsmi', 'srsltid', 'gad_source', 'gad_campaignid');
		static $prefixes = array('utm_', 'fb_', 'x-wblr-', '__cf_chl_');
		$name = strtolower((string) $name);
		if (in_array($name, $names, true)) {
			return true;
		}
		foreach ($prefixes as $prefix) {
			if (strpos($name, $prefix) === 0) {
				return true;
			}
		}

		static $configuredNames = null;
		static $configuredPrefixes = array();
		if ($configuredNames === null) {
			$configuredNames = array();
			$options = get_option('gptranslate_options', array());
			$list = is_array($options) && isset($options['ignored_query_params']) ? (string) $options['ignored_query_params'] : '';
			foreach (explode(',', strtolower($list)) as $configuredName) {
				$configuredName = trim($configuredName);
				if ($configuredName === '') {
					continue;
				}
				if (substr($configuredName, -1) === '*') {
					if (strlen($configuredName) > 1) {
						$configuredPrefixes[] = substr($configuredName, 0, -1);
					}
				} else {
					$configuredNames[] = $configuredName;
				}
			}
		}
		if (in_array($name, $configuredNames, true)) {
			return true;
		}
		foreach ($configuredPrefixes as $configuredPrefix) {
			if (strpos($name, $configuredPrefix) === 0) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove from a URL the query string parameters that never identify a page (see gpt_is_ignored_query_param()). Only when one is present
	 * the query string is rewritten: the other parameters, their order and their encoding are kept, and so is the fragment
	 *
	 * @param string $url
	 * @return string
	 */
	function gpt_remove_ignored_query_params($url) {
		$url = (string) $url;
		$queryPos = strpos($url, '?');
		if ($queryPos === false) {
			return $url;
		}
		$hashPos = strpos($url, '#', $queryPos);
		$fragment = $hashPos !== false ? substr($url, $hashPos) : '';
		$query = $hashPos !== false ? substr($url, $queryPos + 1, $hashPos - $queryPos - 1) : substr($url, $queryPos + 1);
		$kept = array();
		$changed = false;
		foreach (explode('&', $query) as $pair) {
			$name = preg_replace('~\[.*$~', '', urldecode((string) strtok($pair, '=')));
			if ($pair !== '' && gpt_is_ignored_query_param($name)) {
				$changed = true;
				continue;
			}
			$kept[] = $pair;
		}
		if (!$changed) {
			return $url;
		}
		$kept = array_filter($kept, 'strlen');

		return substr($url, 0, $queryPos) . ($kept ? '?' . implode('&', $kept) : '') . $fragment;
	}

	/**
	 * Pattern of the partial match of a stored translation inside a text segment. The original text must not be a part of a
	 * word of a language that separates the words with spaces ("Home" is not replaced in "Homepage"), while next to Chinese,
	 * Japanese, Korean, Thai... characters (no spaces between the words there) it is always replaced. Same rule as the client side
	 *
	 * @param string $trimmed The trimmed original text
	 * @param string $flags The regex flags
	 * @return string
	 */
	function gpt_partial_match_pattern($trimmed, $flags) {
		$word = '\p{L}\p{N}\p{M}_';
		$noSpace = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}\x{3005}\x{3006}\x{30FC}\x{FF70}\x{3099}-\x{309C}';
		$spacedWordChar = '/^(?![' . $noSpace . '])[' . $word . ']/u';
		$lastChar = preg_match('/(.)$/us', $trimmed, $lastMatch) ? $lastMatch[1] : '';

		return '/'
			. (preg_match($spacedWordChar, $trimmed) ? '(?:(?<![' . $word . '])|(?<=[' . $noSpace . ']))' : '')
			. preg_quote($trimmed, '/')
			. ($lastChar !== '' && !preg_match('/^[' . $noSpace . ']/u', $lastChar) ? '(?:(?![' . $word . '])|(?=[' . $noSpace . ']))' : '')
			. '/' . $flags;
	}

	/**
	 * Server-side translation (regex method): the stored translations prepared once per page. The segments were translated by
	 * building the regular expression of every translation again for every segment (and normalizing its text): thousands of
	 * texts by thousands of translations, seconds for a page. Here the expressions and the normalized texts are computed once,
	 * and the expression of a translation is tried only when its text is found in the segment. Same order, same results.
	 *
	 * @param array $translations Original text => translated text, in the order they are tried
	 * @param bool $caseInsensitive
	 * @return array
	 */
	function gpt_prepare_segment_translations($translations, $caseInsensitive) {
		$list = array();
		foreach ($translations as $originalText => $translatedText) {
			$trimmed = trim(normalizeText((string) $originalText));
			$list[] = array(
				'pattern' => gpt_partial_match_pattern($trimmed, $caseInsensitive ? 'ui' : 'u'),
				'trans'   => (string) $translatedText,
				'needle'  => $trimmed,
				'length'  => strlen($trimmed),
				'ascii'   => preg_match('/[\x80-\xFF]/', $trimmed) !== 1
			);
		}
		return array('list' => $list, 'caseInsensitive' => (bool) $caseInsensitive);
	}

	/**
	 * Translation of a text segment with the prepared translations (see gpt_prepare_segment_translations()): the first
	 * translation that changes it, or all of them in sequence with "wrap excluded words". The text is searched with mb_stripos()
	 * (the case folding of the /i regular expressions, that strtolower() does not have, e.g. the Greek final sigma)
	 * before trying the regular expression.
	 *
	 * @param string $segment
	 * @param array $prepared
	 * @param bool $applyAll
	 * @return string
	 */
	function gpt_apply_segment_translations($segment, $prepared, $applyAll) {
		$caseInsensitive = $prepared['caseInsensitive'];
		// mb_stripos() has the case folding of the /i regular expressions only from PHP 7.3
		$hasMbStripos = function_exists('mb_stripos') && PHP_VERSION_ID >= 70300;
		$segmentAscii = !$hasMbStripos && $caseInsensitive && preg_match('/[\x80-\xFF]/', $segment) !== 1;
		foreach ($prepared['list'] as $translation) {
			if ($translation['length'] === 0) {
				continue;
			}
			if ($caseInsensitive) {
				if ($hasMbStripos) {
					if (mb_stripos($segment, $translation['needle'], 0, 'UTF-8') === false) {
						continue;
					}
				} elseif ($segmentAscii && $translation['ascii'] && stripos($segment, $translation['needle']) === false) {
					// Without that case folding only an ASCII text and an ASCII key are searched here, otherwise the regular expression decides
					continue;
				}
			} elseif (strpos($segment, $translation['needle']) === false) {
				continue;
			}
			$translated = preg_replace($translation['pattern'], $translation['trans'], $segment);
			if ($translated !== $segment) {
				if (!$applyAll) {
					return $translated;
				}
				$segment = $translated;
				if (!$hasMbStripos && $caseInsensitive) {
					$segmentAscii = preg_match('/[\x80-\xFF]/', (string) $segment) !== 1;
				}
			}
		}

		return $segment;
	}

	function normalizeText($text) {
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace(["\xC2\xA0", "\n", "\r", "\t"], ' ', $text); // NBSP e spazi strani
		$text = preg_replace('/\s+/u', ' ', $text); // spazi multipli → singolo spazio
		$text = trim($text);
		return $text;
	}

	// Normalizza senza trim per preservare spazi iniziali/finali (utile per SimpleHTMLDOM).
	function normalizeTextNoTrim($text) {
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace(["\xC2\xA0", "\n", "\r", "\t"], ' ', $text); // NBSP e spazi strani
		$text = preg_replace('/\s+/u', ' ', $text); // spazi multipli -> singolo spazio
		return $text;
	}

	// Normalizza il testo per l'incremental translation detection con dictionary replacement
	// Applica le stesse trasformazioni del client-side JS per far corrispondere i testi nel DB
	function normalizeTextForIncremental($text, $settings, $originalLang, $translatedLang) {
		// Normalizzazione base
		$text = normalizeText($text);

		// Il dictionary viene decodificato e filtrato per coppia di lingue una sola volta:
		// questa funzione gira per ogni nodo di testo della pagina.
		static $compiledRulesCache = [];
		$cacheKey = $originalLang . '|' . $translatedLang;

		if (!isset($compiledRulesCache[$cacheKey])) {
			$compiledRules = [];

			// Carica il dictionary come array (è una stringa JSON)
			$dictionary = isset($settings['words_leafnodes_excluded_bylanguage_repeatable'])
				? $settings['words_leafnodes_excluded_bylanguage_repeatable']
				: [];

			// Decodifica la stringa JSON se necessario
			if (is_string($dictionary)) {
				$dictionary = json_decode($dictionary, true);
			}

			if (is_array($dictionary)) {
				// Iterare su tutte le entries del dictionary
				foreach ($dictionary as $entry) {
					// Filtrare per lingua (fallback a "*" per all languages)
					$langOriginal = isset($entry['langOriginal']) ? $entry['langOriginal'] : '*';
					$langTranslated = isset($entry['langTranslated']) ? $entry['langTranslated'] : '*';

					// Verifica che le lingue corrispondano (considerando "*" come wildcard)
					if (($langOriginal !== '*' && $langOriginal !== $originalLang) || ($langTranslated !== '*' && $langTranslated !== $translatedLang)) {
						continue;
					}

					// Parse words (CSV format: "word1,word2,word3")
					$words = isset($entry['word']) ? array_map('trim', explode(',', $entry['word'])) : [];

					// Parse translations (CSV format: "trans1,trans2,trans3")
					$translations = isset($entry['optionalTranslation']) ? array_map('trim', explode(',', $entry['optionalTranslation'])) : [];

					// Applica sostituzioni per indice (word[0] -> translation[0], ecc.)
					foreach ($words as $i => $word) {
						if (empty($word)) continue;

						$replacement = isset($translations[$i]) ? $translations[$i] : '';
						if (empty($replacement)) continue;

						// Word-boundary matching: sostituisce solo le parole intere, non substring
						// Esempio: 'di' non sostituisce 'di' dentro 'modify' o 'indifferenziato'
						$compiledRules[] = [
							'pattern'     => '/\b' . preg_quote($word, '/') . '\b/u', // case-sensitive like the client: "SELL" and "Sell" are separate dictionary entries
							'replacement' => $replacement,
						];
					}
				}
			}

			$compiledRulesCache[$cacheKey] = $compiledRules;
		}

		foreach ($compiledRulesCache[$cacheKey] as $rule) {
			$text = preg_replace($rule['pattern'], $rule['replacement'], $text);
		}

		return $text;
	}

	// Incremental exact-match applicato a un singolo nodo di testo, condiviso dai metodi
	// regex / domdocument / simplehtmldom.
	// Il testo viene sostituito solo su corrispondenza intera (o per frammenti delimitati
	// dalle excluded words), mai a substring: contenuto nuovo resta intatto invece di
	// essere corrotto da chiavi corte accumulate nel DB dalle incremental translations.
	// $incr e' il contesto precalcolato una volta per pagina (vedi gpt_build_incremental_context).
	function gpt_incremental_translate_text($text, $incr) {
		// Extract leading/trailing whitespace from original text
		preg_match('/^(\s*)(.*?)(\s*)$/s', $text, $wsMatches);
		$leadingWhitespace = $wsMatches[1] ?? '';
		$trailingWhitespace = $wsMatches[3] ?? '';

		// Apply dictionary replacement for incremental matching (matches client-side behavior)
		$normalizedText = normalizeTextForIncremental($text, $incr['settings'], $incr['originalLang'], $incr['translatedLang']);
		if ($incr['caseInsensitive']) {
			$normalizedText = mb_strtolower($normalizedText, 'UTF-8');
		}
		$normalizedText = trim($normalizedText);
		// Blank texts (e.g. the indentation between the tags) are never translated
		if ($normalizedText === '' || gpt_is_blank_translation_text($normalizedText)) {
			return $text;
		}

		// Step 1: Exact match
		if (isset($incr['lookup'][$normalizedText])) {
			return $leadingWhitespace . $incr['lookup'][$normalizedText] . $trailingWhitespace;
		}

		// Step 2: Excluded-words-aware fragment matching
		// Mirrors client-side wrap_excluded_words behavior: client creates SEPARATE text nodes
		// around excluded words, so DB stores fragments separately, NOT the full text.
		// Example: "Now i add a new text and modify the page" with 'text' excluded
		//   Client creates 3 nodes: "Now i add a new ", "text" (preserved), " and modify the page"
		//   DB stores: "Now i add a new " -> "Ora aggiungo un nuovo ", " and modify the page" -> " e modificare la pagina"
		// We split the text by excluded words, translate each fragment, preserve excluded words.
		if ($incr['excludedPattern'] === '') {
			return $text;
		}

		// Split keeping excluded words as delimiters (PREG_SPLIT_DELIM_CAPTURE).
		// Always case-insensitive here, regardless of $incr['caseInsensitive']: the client
		// protects/wraps excluded words with a hardcoded case-insensitive match (ssProtectExcludedWords
		// and the original wrap_excluded_words splitting both use the 'i' flag unconditionally), so a
		// mixed-case source word (e.g. "Magnets" ... "magnets") is already split into separate DB
		// fragments on the client side. Splitting here case-sensitively would leave the lowercase
		// occurrences bundled into a larger segment that matches no stored key, and the paragraph
		// would fall through untranslated even though every piece is already known.
		$parts = preg_split(
			'/((?<!\w)(?:' . $incr['excludedPattern'] . ')(?!\w))/ui',
			$text,
			-1,
			PREG_SPLIT_DELIM_CAPTURE
		);

		if (!is_array($parts) || count($parts) < 2) {
			return $text;
		}

		$rebuiltText = '';
		$anyTranslated = false;

		foreach ($parts as $part) {
			if ($part === '') {
				continue;
			}

			// Check if this part is an excluded word - preserve as-is
			$excludedSetKey = strtolower(trim($part));
			if (isset($incr['excludedWordsSet'][$excludedSetKey])) {
				$replacement = $incr['replacementMap'][$incr['excludedWordsSet'][$excludedSetKey]] ?? '';
				if ($replacement !== '') {
					$rebuiltText .= $replacement;
					$anyTranslated = true;
				} else {
					$rebuiltText .= $part;
				}
				continue;
			}

			// Try to find an exact match for this fragment in DB
			// Capture the fragment's own leading/trailing whitespace before trimming for the
			// lookup key, same as the whole-text match above: the stored value never carries
			// this whitespace (it was trimmed when saved), so pasting it in without restoring
			// the fragment's original spacing glues it straight onto the adjacent word (e.g.
			// "Magnetsysteme" + " und Baugruppen" -> "sistemi magnetici" + "e gruppi" becomes
			// "sistemi magneticie gruppi" with no space at the join).
			preg_match('/^(\s*)(.*?)(\s*)$/s', $part, $partWsMatches);
			$partLeadingWhitespace = $partWsMatches[1] ?? '';
			$partTrailingWhitespace = $partWsMatches[3] ?? '';

			$normalizedPart = normalizeTextForIncremental($part, $incr['settings'], $incr['originalLang'], $incr['translatedLang']);
			if ($incr['caseInsensitive']) {
				$normalizedPart = mb_strtolower($normalizedPart, 'UTF-8');
			}
			$normalizedPart = trim($normalizedPart);

			if ($normalizedPart !== '' && isset($incr['lookup'][$normalizedPart])) {
				$rebuiltText .= $partLeadingWhitespace . $incr['lookup'][$normalizedPart] . $partTrailingWhitespace;
				$anyTranslated = true;
			} else {
				// Fragment not found in DB - keep original
				$rebuiltText .= $part;
			}
		}

		return $anyTranslated ? $rebuiltText : $text;
	}

	ob_start ( function ($html) use ($uri, $settings) {
		global $wpdb;

		$originalLang = $settings ['language'] ?? '';

		if (! defined ( 'GPTRANSLATE_CURRENT_LANG' )) {
			return $html;
		}

		$translatedLang = GPTRANSLATE_CURRENT_LANG;
		
		if (empty ( $originalLang ) || $originalLang === $translatedLang)
			return $html;

		if ($settings['subfolder_installation'] && ! $settings ['rewrite_language_alias']) {
			$uri_parts = explode('/', ltrim($uri, '/'));
			
			// Remove the first part (subfolder name)
			$subfolder_prefix = '/' . array_shift($uri_parts);
			
			// Rebuild URI without subfolder
			$uri = '/' . implode('/', $uri_parts);
		}

		$pageLink = rtrim ( get_site_url (), '/' ) . '/' . ltrim ( GPTRANSLATE_CURRENT_LANG, '/' ) . $uri;

		if ( $settings ['serverside_translations_urldecode'] ) {
			$pageLink = urldecode ( $pageLink );
		}
		
		if ($settings ['serverside_translations_ignore_querystring'] == 1) {
			// Remove query string
			$pageLink = strtok ( $pageLink, '?' );
		} elseif (! empty ( $_SERVER ['QUERY_STRING'] )) {
			// Sanitize and rebuild query string
			$raw_qs = isset($_SERVER['QUERY_STRING']) ? wp_unslash($_SERVER['QUERY_STRING']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			
			parse_str ( $raw_qs, $qs_args );

			$clean_args = [ ];
			foreach ( $qs_args as $key => $value ) {
				$clean_key = sanitize_key ( $key );
				$clean_value = is_array ( $value ) ? array_map ( 'sanitize_text_field', $value ) : sanitize_text_field ( $value );
				$clean_args [$clean_key] = $clean_value;
			}

			$clean_qs = http_build_query ( $clean_args, '', '&', PHP_QUERY_RFC3986 );

			if ($clean_qs !== '') {
				$pageLink = strtok ( $pageLink, '?' ) . '?' . $clean_qs;
			}
		}

		// Strip entire query string if any server-injected parameter is detected (e.g. q, fbclid)
		// Acts as a conditional ignore_querystring=1 triggered by specific parameter names
		if (!empty($settings['serverside_translations_strip_querystring_params']) && strpos($pageLink, '?') !== false && gpt_has_strip_query_param($pageLink, $settings['serverside_translations_strip_querystring_params'])) {
			$pageLink = strtok($pageLink, '?');
		}

		// Parameters that never identify a page (tracking...) do not make another page: after the "Strip server query string" check
		$pageLink = gpt_remove_ignored_query_params($pageLink);

		if ( $settings ['serverside_translations_urlencode_space'] ) {
			$pageLink = str_ireplace ( ' ', '%20', $pageLink );
		}

		$table = $wpdb->prefix . 'gptranslate';
		
		if( $settings ['rewrite_language_url'] && $settings ['rewrite_language_alias'] ) {
			$row = $wpdb->get_row ( $wpdb->prepare ( "SELECT pagelink, translations, alt_translations FROM {$wpdb->prefix}gptranslate" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
													 "\n WHERE ( pagelink = %s OR pagelink = %s OR translated_alias = %s OR translated_alias = %s) AND languageoriginal = %s AND languagetranslated = %s AND published = 1",
													 rtrim($pageLink, '/'), rtrim($pageLink, '/') . '/', rtrim($pageLink, '/'), rtrim($pageLink, '/') . '/', $originalLang, $translatedLang ), ARRAY_A );
		} else {
			$row = $wpdb->get_row ( $wpdb->prepare ( "SELECT pagelink, translations, alt_translations FROM {$wpdb->prefix}gptranslate" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	        		 								 "\n WHERE ( pagelink = %s OR pagelink = %s ) AND languageoriginal = %s AND languagetranslated = %s AND published = 1",
	        		 								 rtrim($pageLink, '/'), rtrim($pageLink, '/') . '/', $originalLang, $translatedLang ), ARRAY_A );
		}

		if (! $row) {
			return $html;
		}

		// Load translated aliases to replace on page links
		$translatedAliasesMap = []; // Map absolute URLs
		$translatedAliasesRelativeMap = []; // Map relative URL (pathname)
		
		// Store settings for keep context flatten tags
		// 0 = No, 1 = Yes (flatten the inner formatting tags), 2 = Placeholders (the tags are kept, represented by markers)
		$flattenInnerFormattingTags = (isset($settings['flatten_inner_formatting_tags']) && (int) $settings['flatten_inner_formatting_tags'] === 1) ? 1 : 0;
		$inlinePlaceholders = gpt_inline_placeholders_mode($settings);
		$inlineTokenStore = [];
		$flattenInnerFormattingTagsToRemove = isset($settings['flatten_inner_formatting_tags_to_remove']) ? explode(',', $settings['flatten_inner_formatting_tags_to_remove']) : explode(',', 'strong,em,u,b,i');
		$wrapExcludedWords = isset($settings['wrap_excluded_words']) ? $settings['wrap_excluded_words'] : 0;
		
		if (!empty($settings['rewrite_page_links']) && !empty($settings['rewrite_language_url']) && !empty($settings['rewrite_language_alias'])) {
			try {
				$aliasesResult = $wpdb->get_results( $wpdb->prepare(
						"SELECT pagelink, translated_alias" .
						"\n FROM {$table}" .
						"\n WHERE languagetranslated = %s" .
						"\n AND published = 1",
						$translatedLang
				), ARRAY_A );
				
				if ($aliasesResult) {
					$parsedRoot = trailingslashit(get_site_url());
					
					foreach ($aliasesResult as $rowAliasResult) {
						// NORMALIZE, WORDPRESS STYLE (KEEP TRAILING SLASH)
						$pagelink = gpt_trailingslashit_url($rowAliasResult['pagelink']);
						$translatedAlias = $rowAliasResult['translated_alias'] ?? '';
						
						if (empty($translatedAlias)) continue;
						
						$translatedAlias = gpt_trailingslashit_url($translatedAlias);

						// First pass: use decoded pagelink and alias as key (DB stores decoded UTF-8)
						$translatedAliasesMap[$pagelink] = $translatedAlias;
						
						// Second pass: use decoded relative path as key
						$relativePath = str_replace($parsedRoot, '/', $pagelink);
						$relativePath = parse_url($relativePath, PHP_URL_PATH);
						if ($relativePath) {
							$translatedAliasesRelativeMap[gpt_trailingslashit_url($relativePath)] = $translatedAlias;
						}
					}
				}
			} catch (Exception $e) {
				// Silently fail
			}
		}

		// Check if incremental mode is enabled and preserve new texts option is active
		$incrementalEnabledPreserveNewTexts = !empty($settings['incremental_enabled']) && !empty($settings['incremental_preserve_new_texts']);

		// Load excluded words list for incremental preserve mode
		// When incremental_preserve_new_texts is ON, we use excluded words to do a "partial greedy match":
		// - strip excluded words from the segment, then compare remainder with DB keys
		// - this lets "Test new post" (Test=excluded) match DB key "new post" → "nuovo post"
		// - without accidentally applying partial translations like "now"→"ora" to new untranslated text
		$excludedWordsList = [];
		$excludedWordsReplacementMap = [];
		if ($incrementalEnabledPreserveNewTexts) {
			// 1. Simple excluded words (words_leafnodes_excluded)
			$rawExcluded = $settings['words_leafnodes_excluded'] ?? '';
			$rawExcluded = str_ireplace(["\r", "\n"], ",", $rawExcluded);
			$rawExcluded = preg_replace('/,+/', ',', $rawExcluded);
			$excludedWordsList = array_filter(array_map('trim', explode(',', $rawExcluded)));
			foreach ($excludedWordsList as $word) {
				$key = mb_strtolower(trim($word), 'UTF-8');
				if ($key !== '' && !isset($excludedWordsReplacementMap[$key])) {
					$excludedWordsReplacementMap[$key] = '';
				}
			}
			
			// 2. Dictionary (words_leafnodes_excluded_bylanguage_repeatable)
			// Each entry has: word (CSV), langOriginal, langTranslated, optionalTranslation
			// Only include entries that match the current language pair (* = any language)
			$dictionaryRaw = $settings['words_leafnodes_excluded_bylanguage_repeatable'] ?? '[]';
			if (is_string($dictionaryRaw)) {
				$dictionary = json_decode($dictionaryRaw, true) ?? [];
			} else {
				$dictionary = (array) $dictionaryRaw;
			}
			foreach ($dictionary as $entry) {
				$entryLangOrig   = $entry['langOriginal']   ?? '*';
				$entryLangTarget = $entry['langTranslated'] ?? '*';
				$matchesOrig     = ($entryLangOrig   === '*' || $entryLangOrig   === $originalLang);
				$matchesTarget   = ($entryLangTarget  === '*' || $entryLangTarget  === $translatedLang);
				if ($matchesOrig && $matchesTarget) {
					$words = array_filter(array_map('trim', explode(',', $entry['word'] ?? '')));
					$translations = array_map('trim', explode(',', $entry['optionalTranslation'] ?? ''));
					foreach ($words as $i => $word) {
						if (!empty($word)) {
							$excludedWordsList[] = $word;
							$key = mb_strtolower(trim($word), 'UTF-8');
							$replacement = isset($translations[$i]) ? $translations[$i] : '';
							if ($key !== '' && !isset($excludedWordsReplacementMap[$key])) {
								$excludedWordsReplacementMap[$key] = $replacement;
							} elseif ($key !== '' && $excludedWordsReplacementMap[$key] === '' && $replacement !== '') {
								$excludedWordsReplacementMap[$key] = $replacement;
							}
						}
					}
				}
			}
			
			$excludedWordsList = array_unique($excludedWordsList);
		}

		// Precalcola una sola volta per pagina tutto cio' che serve all'incremental exact-match.
		// Prima la normalizzazione col dictionary veniva rifatta per ogni chiave del DB su ogni
		// nodo di testo, rendendo il costo O(nodi x traduzioni x dictionary): su pagine lunghe
		// con molte traduzioni accumulate questo poteva mandare la richiesta in timeout.
		$incrementalContext = null;
		if ($incrementalEnabledPreserveNewTexts) {
			$incrCaseInsensitive = ! empty ( $settings ['serverside_translations_caseinsensitive'] );

			$incrTranslations = gpt_sanitize_translation_values( $row ['translations'] );
			// NO sort here: when two DB keys normalize to the same value, the original
			// sequential loop picked whichever came FIRST in json_decode's (insertion) order,
			// and "first wins" below only reproduces that if the array keeps its natural order.
			$incrementalLookup = [];
			foreach ( $incrTranslations as $originalText => $translatedText ) {
				$normalizedOrig = normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang);
				if ($incrCaseInsensitive) {
					$normalizedOrig = mb_strtolower($normalizedOrig, 'UTF-8');
				}
				$normalizedOrig = trim($normalizedOrig);
				if ($normalizedOrig === '' || gpt_is_blank_translation_text($normalizedOrig)) {
					continue;
				}
				if (!isset($incrementalLookup[$normalizedOrig])) {
					$incrementalLookup[$normalizedOrig] = $translatedText;
				}
			}

			// La membership test originale usava strcasecmp (ASCII), mentre la chiave della
			// replacement map e' mb_strtolower: la mappa qui conserva entrambe le forme.
			// Ordina per lunghezza decrescente prima di costruire l'alternanza regex: altrimenti
			// una voce piu' corta (es. "Haftkraft") puo' precedere nell'alternanza una voce piu'
			// lunga e piu' specifica che la contiene come prefisso (es. "Haftkraft berechnen"),
			// e la regex si ferma al primo match valido invece che al piu' lungo/corretto.
			$excludedWordsListSorted = $excludedWordsList;
			usort($excludedWordsListSorted, fn($a, $b) => mb_strlen($b, 'UTF-8') - mb_strlen($a, 'UTF-8'));

			$incrementalExcludedWordsSet = [];
			$incrementalExcludedPattern = '';
			foreach ($excludedWordsListSorted as $excludedWord) {
				$excludedWord = trim($excludedWord);
				if ($excludedWord === '') {
					continue;
				}
				$incrementalExcludedPattern .= ($incrementalExcludedPattern ? '|' : '') . preg_quote($excludedWord, '/');
				$setKey = strtolower($excludedWord);
				if (!isset($incrementalExcludedWordsSet[$setKey])) {
					$incrementalExcludedWordsSet[$setKey] = mb_strtolower($excludedWord, 'UTF-8');
				}
			}

			$incrementalContext = [
				'settings'         => $settings,
				'originalLang'     => $originalLang,
				'translatedLang'   => $translatedLang,
				'caseInsensitive'  => $incrCaseInsensitive,
				'lookup'           => $incrementalLookup,
				'excludedPattern'  => $incrementalExcludedPattern,
				'excludedWordsSet' => $incrementalExcludedWordsSet,
				'replacementMap'   => $excludedWordsReplacementMap,
			];
		}

		// Process replacement method
		if ($settings ['serverside_translations_method'] == 'regex') {
			$translations = gpt_sanitize_translation_values( $row ['translations'] );
			$altTranslations = gpt_sanitize_translation_values( $row ['alt_translations'] );
			// Placeholders mode: invalid markers are never used, the edges of the translations with markers are repaired
			if ($inlinePlaceholders) {
				foreach ($translations as $originalText => $translatedText) {
					if (strpos((string) $originalText, '[[') !== false && !gpt_inline_markers_valid((string) $originalText, $translatedText)) {
						unset($translations[$originalText]);
					}
				}
				$translations = gpt_fix_translations_edges($translations);
			}
			uksort ( $translations, fn ($a, $b) => strlen ( $b ) - strlen ( $a ) );
			uksort ( $altTranslations, fn ($a, $b) => strlen ( $b ) - strlen ( $a ) );

			// Placeholders mode: the inline formatting tags become tokens, restored after the translation
			if ($inlinePlaceholders) {
				$html = gpt_inline_tokenize_tags($html, array_merge($flattenInnerFormattingTagsToRemove, ['a']), $inlineTokenStore);
			}
			// Flatten formatting tags in the body to improve matching if enabled
			elseif ($flattenInnerFormattingTags) {
				$regexTagsToRemove = implode('|', array_map('preg_quote', $flattenInnerFormattingTagsToRemove));
				function gp_flatten_formatting_tags_regex($html, $regexTagsToRemove) {
					$pattern = '~<(' . $regexTagsToRemove . ')(\s[^>]*)?>(.*?)</\1>~is';

					// Keep the formatting tags that are the only content of their parent (a single text block): flattening
					// them recovers no context and only loses the formatting. They are renamed to be skipped and restored later
					// (empty elements around, such as icons, do not count as content of the parent)
					$html = preg_replace_callback('~(<(?!/)[a-z][a-z0-9:-]*(?:\s[^>]*)?>)((?:\s*<(?P<e1>[a-z][a-z0-9]*)(?:\s[^>]*)?>\s*</(?P=e1)>)*\s*)((?:<(?:' . $regexTagsToRemove . ')(?:\s[^>]*)?>\s*)+)([^<]+)((?:\s*</(?:' . $regexTagsToRemove . ')>)+)((?:\s*<(?P<e2>[a-z][a-z0-9]*)(?:\s[^>]*)?>\s*</(?P=e2)>)*\s*)(?=</[a-z])~i', function ($m) use ($regexTagsToRemove) {
						if (trim(str_replace(['&nbsp;', "\xc2\xa0", "\xa0"], '', $m[5])) === '') {
							return $m[0];
						}
						if (preg_match_all('~<(?:' . $regexTagsToRemove . ')[\s>]~i', $m[4]) !== preg_match_all('~</(?:' . $regexTagsToRemove . ')>~i', $m[6])) {
							return $m[0];
						}
						$keep = function ($tags) use ($regexTagsToRemove) {
							return preg_replace('~<(/?)(' . $regexTagsToRemove . ')(?=[\s>])~i', '<$1gptkeep-$2', $tags);
						};
						return $m[1] . $m[2] . $keep($m[4]) . $m[5] . $keep($m[6]) . $m[7];
					}, $html);

					// Same for a formatting tag spanning a whole line: nothing but whitespace between it and a <br>, a block element or
					// the parent edge on both sides (e.g. <h1><strong>EVERY BID</strong><br>DRIVES A DREAM</h1>). The <br> splits the
					// text anyway, so flattening it would recover no context and only lose the formatting
					$lineBreakTags = 'br|p|div|ul|ol|li|h[1-6]|table|thead|tbody|tfoot|tr|td|th|section|article|header|footer|nav|aside|blockquote|pre|hr|figure|figcaption|dl|dt|dd|form|fieldset|address|main';
					$html = preg_replace_callback('~(<br\s*/?>|<(?!/)[a-z][a-z0-9:-]*(?:\s[^>]*)?>|</(?:' . $lineBreakTags . ')>)(\s*)((?:<(?:' . $regexTagsToRemove . ')(?:\s[^>]*)?>\s*)+)([^<]+)((?:\s*</(?:' . $regexTagsToRemove . ')>)+)(?=\s*(?:</[a-z]|<(?:' . $lineBreakTags . ')[\s>/]))~i', function ($m) use ($regexTagsToRemove) {
						if (trim(str_replace(array('&nbsp;', "\xc2\xa0", "\xa0"), '', $m[4])) === '') {
							return $m[0];
						}
						if (preg_match_all('~<(?:' . $regexTagsToRemove . ')[\s>]~i', $m[3]) !== preg_match_all('~</(?:' . $regexTagsToRemove . ')>~i', $m[5])) {
							return $m[0];
						}
						return $m[1] . $m[2] . preg_replace('~<(/?)(' . $regexTagsToRemove . ')(?=[\s>])~i', '<$1gptkeep-$2', $m[3]) . $m[4] . preg_replace('~<(/?)(' . $regexTagsToRemove . ')(?=[\s>])~i', '<$1gptkeep-$2', $m[5]);
					}, $html);

					// Ripeti finché non ci sono più match (gestisce annidamenti semplici)
					$prev = null;
					while ($prev !== $html) {
						$prev = $html;
						$html = preg_replace_callback($pattern, function ($m) {
							// Preserva elementi che contengono form elements o media (select, input, textarea, button, img, ecc.)
							if (preg_match('/<(select|input|textarea|button|option|optgroup|fieldset|datalist|output|label|form|img|video|audio|canvas|svg|iframe)[\s>\/]/i', $m[3])) {
								return $m[0]; // restituisci il tag originale intatto
							}
							// Preserva elementi vuoti (es. <i> FontAwesome/icon fonts)
							if (trim(str_replace(['&nbsp;', "\xc2\xa0", "\xa0"], '', strip_tags($m[3]))) === '') {
								return $m[0];
							}
							// tieni SOLO il testo interno (se dentro c’è altro HTML lo butta via)
							$inner = strip_tags($m[3]);
							return $inner;
						}, $html);
					}
					
					return $html;
				}
				$html = gp_flatten_formatting_tags_regex($html, $regexTagsToRemove);
				// Restore the formatting tags kept by the flatten because they were the only content of their parent
				$html = preg_replace('~<(/?)gptkeep-~i', '<$1', $html);
			}
			
			$caseInsensitive = ! empty ( $settings ['serverside_translations_caseinsensitive'] );
			$matchQuotes = ! empty ( $settings ['serverside_translations_matchquotes'] );
			$excludedPatterns = [ ];

			// Placeholders mode: translations of whole sentences with markers, found by exact match of the segment
			$inlinePlaceholdersLookup = [];
			if ($inlinePlaceholders) {
				foreach ($translations as $originalText => $translatedText) {
					if (strpos((string) $originalText, '[[1]]') !== false) {
						$inlinePlaceholdersLookup[gpt_inline_normalize_key($originalText, $caseInsensitive, $matchQuotes)] = $translatedText;
					}
				}
			}

			$excludedCss = preg_replace ( '/,+/', ',', str_ireplace ( [ 
					"\r",
					"\n",
					'"'
			], [ 
					',',
					',',
					''
			], $settings ['css_selector_serverside_leafnodes_excluded'] ?? '') );
			$excludedCss = array_filter ( array_map ( 'trim', explode ( ',', $excludedCss ) ) );

			foreach ( $excludedCss as $selector ) {
				if (preg_match ( '/^([a-z0-9]+)\.(.+)$/i', $selector, $m )) {
					$excludedPatterns [] = '/<' . preg_quote ( $m [1], '/' ) . '(?=[^>]*\sclass\s*=\s*["\'][^"\']*\b' . preg_quote ( $m [2], '/' ) . '\b)[^>]*>/i';
				} elseif (preg_match ( '/^\.(.+)$/', $selector, $m )) {
					$excludedPatterns [] = '/<([a-z0-9]+)(?=[^>]*\sclass\s*=\s*["\'][^"\']*\b' . preg_quote ( $m [1], '/' ) . '\b)[^>]*>/i';
				}
			}

			// PROTECT script/style content before splitting (if option enabled)
			$protectedScriptsStyles = [];
			
			if (!empty($settings['protect_script_style'])) {
				$protectCounter = 0;

				// Extract <script>...</script> tags
				$html = preg_replace_callback(
					'/<script\b[^>]*>.*?<\/script>/is',
					function ($matches) use (&$protectedScriptsStyles, &$protectCounter) {
						$placeholder = "___GPTRANSLATE_SCRIPT_" . ($protectCounter++) . "___";
						$protectedScriptsStyles[$placeholder] = $matches[0];
						return $placeholder;
					},
					$html
				);

				// Extract <style>...</style> tags
				$html = preg_replace_callback(
					'/<style\b[^>]*>.*?<\/style>/is',
					function ($matches) use (&$protectedScriptsStyles, &$protectCounter) {
						$placeholder = "___GPTRANSLATE_STYLE_" . ($protectCounter++) . "___";
						$protectedScriptsStyles[$placeholder] = $matches[0];
						return $placeholder;
					},
					$html
				);
			}

			$segments = preg_split ( '/(<[^>]+>)/i', $html, - 1, PREG_SPLIT_DELIM_CAPTURE );

			$skipStack = [ ];
			// Translations prepared once for all the segments (see gpt_prepare_segment_translations())
			$preparedSegmentTranslations = $incrementalEnabledPreserveNewTexts ? null : gpt_prepare_segment_translations($translations, $caseInsensitive);
			foreach ( $segments as $index => $segment ) {
				if (preg_match ( '/^<\s*(script|style)(\s|>)/i', $segment, $matches )) {
					$skipStack [] = strtolower ( $matches [1] );
				} elseif (preg_match ( '/<\/\s*(script|style)[^>]*>/i', $segment, $matches )) { // <--- FIX QUI
					$tag = strtolower ( $matches [1] );
					if (! empty ( $skipStack ) && end ( $skipStack ) === $tag) {
						array_pop ( $skipStack );
					}
				} elseif (preg_match ( '/^<\s*([a-zA-Z0-9]+)/', $segment, $tagMatch )) {
					$tagName = strtolower ( $tagMatch [1] );
					foreach ( $excludedPatterns as $pattern ) {
						if (preg_match ( $pattern, $segment )) {
							$skipStack [] = $tagName;
							break;
						}
					}
				} elseif (preg_match ( '/^<\/\s*([a-zA-Z0-9]+)/', $segment, $tagMatch )) {
					$tagName = strtolower ( $tagMatch [1] );
					if (! empty ( $skipStack ) && end ( $skipStack ) === $tagName) {
						array_pop ( $skipStack );
					}
				} elseif (! preg_match ( '/^<[^>]+>$/', $segment )) {
					// Segments with whitespace only (the indentation between the tags) are left untouched:
					// not translated and not normalized, so the HTML formatting of the page is kept
					if (empty ( $skipStack ) && ! gpt_is_blank_translation_text($segment)) {
						// A segment without translation is left exactly as it is (the normalizations below are only needed to match
						// the keys): e.g. the quotes between the ESI tags written inside an attribute, src="<esi:include ... />",
						// that are not text and must not become single quotes
						$originalSegment = $segment;
						// The leading and trailing whitespace (newlines and indentation) is kept as it is
						$segmentTrimmed = ltrim($segment, " \t\n\r\0\x0B\f");
						$segmentLeading = (string) substr($segment, 0, strlen($segment) - strlen($segmentTrimmed));
						$segment = rtrim($segmentTrimmed, " \t\n\r\0\x0B\f");
						$segmentTrailing = (string) substr($segmentTrimmed, strlen($segment));
						if ($matchQuotes) {
							$segment = str_ireplace ( '"', "'", $segment );
						}
						// Normalize once without trimming to preserve spaces between nodes
						$segment = normalizeTextNoTrim($segment);
						$normalizedSegment = $segment;

						// Translation of a text, as without the placeholders
						$translateTextAsIs = function ($text) use ($incrementalEnabledPreserveNewTexts, $incrementalContext, $preparedSegmentTranslations, $wrapExcludedWords) {
							// INCREMENTAL FIX: Use exact match only if incremental preserve new texts is enabled
							if ($incrementalEnabledPreserveNewTexts) {
								return gpt_incremental_translate_text($text, $incrementalContext);
							}
							// Normal pattern matching (standard behavior), with the translations prepared once for the page
							return gpt_apply_segment_translations($text, $preparedSegmentTranslations, (bool) $wrapExcludedWords);
						};

						// The stored keys come from the client side textContent, with the HTML entities decoded, while the HTML of the page
						// may contain them (e.g. "Andr&eacute;s", saved so by the editor): a text with entities not translated as it is
						// is translated decoded, and the result encoded back for the HTML (the entities already there are kept)
						$translateText = function ($text) use ($translateTextAsIs) {
							$translated = $translateTextAsIs($text);
							if ($translated !== $text || strpos($text, '&') === false || !preg_match('~&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);~i', $text)) {
								return $translated;
							}
							$decodedText = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
							if ($decodedText === $text) {
								return $translated;
							}
							$decodedTranslated = $translateTextAsIs($decodedText);
							if ($decodedTranslated === $decodedText) {
								return $translated;
							}
							return htmlspecialchars($decodedTranslated, ENT_NOQUOTES | ENT_HTML5, 'UTF-8', false);
						};

						// Placeholders mode: a segment with inline tags is translated as a whole sentence with the markers (key built by the client
						// side); without such a translation its parts (the texts between the tags and the texts of the tags) are translated
						// separately, as when the option is disabled. The tags are never dropped
						$inlineLocalMap = [];
						if ($inlinePlaceholders) {
							$segment = gpt_inline_localize_tokens($segment, $inlineLocalMap);
						}
						if ($inlineLocalMap) {
							$lookupKey = gpt_inline_normalize_key($segment, $caseInsensitive, $matchQuotes);
							// Only a sentence with text outside the tags is a whole-sentence key (an element made only of tags, e.g. a menu item, is
							// translated by its parts, with the plain keys of the texts)
							$textOutsideTags = trim(preg_replace('~\[\[(\d+)\]\].*?\[\[/\1\]\]~su', '', $segment));
							if ($textOutsideTags !== '' && isset($inlinePlaceholdersLookup[$lookupKey])) {
								preg_match('~^\s*~', $segment, $leadingSpace);
								preg_match('~\s*$~', $segment, $trailingSpace);
								$segment = $leadingSpace[0] . trim($inlinePlaceholdersLookup[$lookupKey]) . $trailingSpace[0];
							} else {
								$parts = preg_split('~(\[\[/?\d+\]\])~', $segment, -1, PREG_SPLIT_DELIM_CAPTURE);
								foreach ($parts as $partIndex => $part) {
									if (trim($part) !== '' && !preg_match('~^\[\[/?\d+\]\]$~', $part)) {
										$parts[$partIndex] = $translateText($part);
									}
								}
								$segment = implode('', $parts);
							}
							$segment = gpt_inline_globalize_markers($segment, $inlineLocalMap);
						} else {
							$segment = $translateText($segment);
						}
						// Not translated: the original segment, as it was. Translated: with its original leading and trailing whitespace
						$segment = $segment === $normalizedSegment ? $originalSegment : $segmentLeading . $segment . $segmentTrailing;
					}
				}

				$segments [$index] = $segment;
			}

			$html = implode ( '', $segments );

			// RESTORE protected script/style content (if protection was enabled)
			if (!empty($settings['protect_script_style'])) {
				foreach ($protectedScriptsStyles as $placeholder => $originalContent) {
					$html = str_replace($placeholder, $originalContent, $html);
				}
			}

			// Placeholders mode: restore the original inline tags
			if ($inlinePlaceholders) {
				$html = gpt_inline_restore_tokens($html, $inlineTokenStore);
			}

			// Replace alt and title in images
			if (! empty ( $settings ['translate_altimages'] )) {
				$html = preg_replace_callback ( '/<img[^>]*\b(alt|title)\s*=\s*([\"\'])(.*?)\2[^>]*>/i', function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
					// A tag with another tag inside its attributes (e.g. a LiteSpeed <esi:include> in href, src, alt or title): the
					// match ends at the end of the inner tag, so the tag is left untouched
					if (strpos(substr($matches[0], 1), '<') !== false) {
						return $matches[0];
					}
					$attr = $matches [1];
					$quote = $matches [2];
					$value = $matches [3];
					if ($matchQuotes)
						$value = str_ireplace ( '"', "'", $value );
					foreach ( $altTranslations as $original => $translated ) {
						$original = normalizeText($original);
						$value = normalizeText($value);
						
						$value = $caseInsensitive ? str_ireplace ( trim ( $original ), $translated, $value ) : str_replace ( trim ( $original ), $translated, $value );
					}
					return gpt_replace_tag_attribute ( $matches [0], $attr, $quote, esc_attr($value) );
				}, $html );
				
				// Check if also images 'src' are enabled to be translated
				if (! empty ( $settings ['translate_srcimages'] )) {
					$html = preg_replace_callback('/<img\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1[^>]*>/i', function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
						// A tag with another tag inside its attributes (e.g. a LiteSpeed <esi:include> in href, src, alt or title): the
						// match ends at the end of the inner tag, so the tag is left untouched
						if (strpos(substr($matches[0], 1), '<') !== false) {
							return $matches[0];
						}
						$originalTag = $matches[0];
						$quote = $matches[1];
						$srcValue = ltrim($matches[2], '/');
						
						if ($matchQuotes) {
							$srcValue = str_ireplace('"', "'", $srcValue);
						}
						
						$translatedSrcValue = null;
						foreach ($altTranslations as $originalText => $translatedText) {
							$originalText = ltrim($originalText, '/');
							if ($caseInsensitive) {
								if (strcasecmp(trim($originalText), $srcValue) === 0) {
									$translatedSrcValue = $translatedText;
									break;
								}
							} else {
								if (trim($originalText) === $srcValue) {
									$translatedSrcValue = $translatedText;
									break;
								}
							}
						}
						
						// If a translation was found, replace src and srcset
						if ($translatedSrcValue !== null) {
							// Replace the src attribute
							$modifiedTag = preg_replace('/\bsrc\s*=\s*["\'].*?["\']/i', 'src=' . $quote . esc_attr($translatedSrcValue) . $quote, $originalTag);

							// Check if srcset exists and replace it with the translated src value
							if (preg_match('/\bsrcset\s*=\s*(["\'])(.*?)\1/i', $modifiedTag, $srcsetMatch)) {
								$srcsetQuote = $srcsetMatch[1];
								$modifiedTag = preg_replace('/\bsrcset\s*=\s*["\'].*?["\']/i', 'srcset=' . $srcsetQuote . esc_attr($translatedSrcValue) . $srcsetQuote, $modifiedTag);
							}
							
							return $modifiedTag;
						}
						
						return $originalTag;
					}, $html);
				}

				// Check if also iframes 'src' are enabled to be translated
				if (! empty ( $settings ['translate_srciframes'] )) {
					$html = preg_replace_callback('/<iframe\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1[^>]*>/i', function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
						// A tag with another tag inside its attributes (e.g. a LiteSpeed <esi:include> in href, src, alt or title): the
						// match ends at the end of the inner tag, so the tag is left untouched
						if (strpos(substr($matches[0], 1), '<') !== false) {
							return $matches[0];
						}
						$originalTag = $matches[0];
						$quote = $matches[1];
						$srcValue = ltrim($matches[2], '/');
						
						if ($matchQuotes) {
							$srcValue = str_ireplace('"', "'", $srcValue);
						}
						
						$translatedSrcValue = null;
						foreach ($altTranslations as $originalText => $translatedText) {
							$originalText = ltrim($originalText, '/');
							if ($caseInsensitive) {
								if (strcasecmp(trim($originalText), $srcValue) === 0) {
									$translatedSrcValue = $translatedText;
									break;
								}
							} else {
								if (trim($originalText) === $srcValue) {
									$translatedSrcValue = $translatedText;
									break;
								}
							}
						}
						
						if ($translatedSrcValue !== null) {
							return preg_replace('/\bsrc\s*=\s*["\'].*?["\']/i', 'src=' . $quote . esc_attr($translatedSrcValue) . $quote, $originalTag);
						}

						return $originalTag;
					}, $html);
				}

				// Check if also videos 'src' are enabled to be translated
				if (! empty ( $settings ['translate_srcvideos'] )) {
					$html = preg_replace_callback('/<(video|source)\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\2[^>]*>/i', function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
						// A tag with another tag inside its attributes (e.g. a LiteSpeed <esi:include> in href, src, alt or title): the
						// match ends at the end of the inner tag, so the tag is left untouched
						if (strpos(substr($matches[0], 1), '<') !== false) {
							return $matches[0];
						}
						$originalTag = $matches[0];
						$quote = $matches[2];
						$srcValue = ltrim($matches[3], '/');
						
						if ($matchQuotes) {
							$srcValue = str_ireplace('"', "'", $srcValue);
						}
						
						$translatedSrcValue = null;
						foreach ($altTranslations as $originalText => $translatedText) {
							$originalText = ltrim($originalText, '/');
							if ($caseInsensitive) {
								if (strcasecmp(trim($originalText), $srcValue) === 0) {
									$translatedSrcValue = $translatedText;
									break;
								}
							} else {
								if (trim($originalText) === $srcValue) {
									$translatedSrcValue = $translatedText;
									break;
								}
							}
						}
						
						if ($translatedSrcValue !== null) {
							return preg_replace('/\bsrc\s*=\s*["\'].*?["\']/i', 'src=' . $quote . esc_attr($translatedSrcValue) . $quote, $originalTag);
						}

						return $originalTag;
					}, $html);
				}
			}

			// Translate iframe locale parameter (e.g. Stripe payment forms)
			if (! empty ( $settings ['translate_iframe_locale'] )) {
				$currentLangCode = strtolower(explode('-', $currentLanguage)[0]);
				$html = preg_replace('/(<iframe[^>]*\bsrc=["\'"])([^"\']*?locale=)[a-z]{2}([^"\']*["\'])/i', '$1${2}' . $currentLangCode . '$3', $html);
			}

			// Translate <meta name="description" content="...">
			$html = preg_replace_callback(
				'~<meta\s+(?:name|property)=["\'](?:description|og:description|twitter:description|dc\.description)["\']\s+content=(["\'])(.*?)\1[^>]*>~i',
				function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
					$originalTag = $matches[0];
					$contentValue = $matches[2];
					
					// DECODIFICA HTML entities PRIMA del confronto
					$contentValue = html_entity_decode($contentValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
					
					if ($matchQuotes) {
						$contentValue = str_ireplace('"', "'", $contentValue);
					}
					
					foreach ($altTranslations as $originalText => $translatedText) {
						$prev = $contentValue;
						if ($caseInsensitive) {
							$contentValue = str_ireplace(trim($originalText), $translatedText, $contentValue);
						} else {
							$contentValue = str_replace(trim($originalText), $translatedText, $contentValue);
						}
						if ($contentValue !== $prev) break;
					}
					
					// RI-ENCODIFICA per l'HTML output (sicurezza)
					$contentValue = htmlspecialchars($contentValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
					
					return gpt_replace_tag_attribute($originalTag, 'content', $matches[1], $contentValue);
				},
				$html
			);

			// Translate <meta property="og:title"> with the same value as <title> tag
			// Step 1: Extract the translated title content
			if (preg_match('~<title[^>]*>(.*?)</title>~is', $html, $titleMatch)) {
				$translatedTitle = trim(strip_tags($titleMatch[1]));

				// Step 2: Replace og:title content directly
				$html = preg_replace(
						'~(<meta\s+property=["\']og:title["\']\s+content=["\']).*?(["\'][^>]*>)~i',
						'$1' . htmlspecialchars($translatedTitle, ENT_QUOTES, 'UTF-8') . '$2',
					$html
				);

				// Step 3: Replace twitter:title content with the same translated title
				$html = preg_replace(
					'~(<meta\s+name=["\']twitter:title["\']\s+content=["\']).*?(["\'][^>]*>)~i',
					'$1' . htmlspecialchars($translatedTitle, ENT_QUOTES, 'UTF-8') . '$2',
					$html
				);

				// Step 4: Replace Dublin Core (SEOPress) dc.title content with the same translated title
				$html = preg_replace(
					'~(<meta\s+name=["\']dc\.title["\']\s+content=["\']).*?(["\'][^>]*>)~i',
					'$1' . htmlspecialchars($translatedTitle, ENT_QUOTES, 'UTF-8') . '$2',
					$html
				);
			}

			// Translate <meta property="og:url"> to the current translated URL, so themes/SEO
			// plugins that already output og:url with the original-language URL get corrected
			// to point to the actual translated page being served
			$currentPageUrl = home_url($uri);
			$html = preg_replace(
				'~(<meta\s+property=["\']og:url["\']\s+content=["\']).*?(["\'][^>]*>)~i',
				'$1' . htmlspecialchars($currentPageUrl, ENT_QUOTES, 'UTF-8') . '$2',
				$html
			);

			// Add skip marker
			$html = preg_replace ( '/<body/i', '<body data-gptranslateskip="1" data-gptranslateoriginalalias="' . $row['pagelink'] . '"', $html, 1 );
			
			// Replace page links in <a href="..."> tags based on translated aliases
			if (!empty($translatedAliasesMap) || !empty($translatedAliasesRelativeMap)) {
				$exclusions = $settings['rewrite_page_links_exclusions'] ?? '';
				$page_exclusions = $settings['page_exclusions'] ?? '';
				$html = preg_replace_callback(
						'/<a\s+([^>]*\s)?href\s*=\s*(["\'])(.*?)\2([^>]*)>/i',
						function($matches) use ($translatedAliasesMap, $translatedAliasesRelativeMap, $settings, $exclusions, $page_exclusions) {
							// A tag with another tag inside its attributes (e.g. a LiteSpeed <esi:include> in href, src, alt or title): the
							// match ends at the end of the inner tag, so the tag is left untouched
							if (strpos(substr($matches[0], 1), '<') !== false) {
								return $matches[0];
							}
							$fullTag = $matches[0];
							$quote = $matches[2];
							$href = $matches[3];

							// The links to the other languages printed by the module (hidden nav) are never rewritten
							if (strpos($fullTag, 'data-gpt-ssr-link') !== false) {
								return $fullTag;
							}

							// Check if link should be excluded from rewriting
							if (gptranslate_should_exclude_link($href, $exclusions, $page_exclusions)) {
								return $fullTag;
							}

							// Decode href attribute to match database entries
							$decodedHref = rawurldecode(html_entity_decode($href, ENT_QUOTES, 'UTF-8'));

							// Extract hash/fragment if present
							$hashFragment = '';
							if (strpos($decodedHref, '#') !== false) {
								$parts = explode('#', $decodedHref, 2);
								$decodedHref = $parts[0]; // URL without hash
								$hashFragment = '#' . $parts[1]; // Save the hash
							}

							$queryString = '';
							if ($settings ['ignore_querystring'] == 1 && strpos($decodedHref, '?') !== false) {
								$parts = explode('?', $decodedHref, 2);
								$decodedHref = $parts[0];
								$queryString = '?' . $parts[1];
							}
							$originalPathBeforeNormalization = $decodedHref;

							$decodedHref = gpt_trailingslashit_url($decodedHref);

							$translatedAlias = null;

							// First pass, check in absolute URLs
							if (isset($translatedAliasesMap[$decodedHref])) {
								$translatedAlias = $translatedAliasesMap[$decodedHref];
							}
							// Second pass, check in relative URLs (pathname)
							elseif (isset($translatedAliasesRelativeMap[$decodedHref])) {
								$translatedAlias = $translatedAliasesRelativeMap[$decodedHref];
							}

							// If found a translated alias, replace href and add data-originalhref if not present
							if ($translatedAlias) {
								$finalHref = $translatedAlias . $queryString . $hashFragment;

								$originalHrefFull = $originalPathBeforeNormalization . $queryString . $hashFragment;
								
								// Check if data-originalhref already exists in the tag
								if (strpos($fullTag, 'data-originalhref') === false) {
									$dataAttr = ' data-originalhref=' . $quote . htmlspecialchars($originalHrefFull, ENT_QUOTES, 'UTF-8') . $quote;
									$newTag = str_ireplace('<a ', '<a' . $dataAttr . ' ', $fullTag);
									$newTag = str_ireplace('href=' . $quote . $href . $quote, 'href=' . $quote . htmlspecialchars($finalHref, ENT_QUOTES, 'UTF-8') . $quote, $newTag);
									return $newTag;
								} else {
									return str_ireplace('href=' . $quote . $href . $quote, 'href=' . $quote . htmlspecialchars($finalHref, ENT_QUOTES, 'UTF-8') . $quote, $fullTag);
								}
							}
							
							return $fullTag;
						},
					$html
				);

				// Replace form action URLs: add language prefix and apply translated aliases
				if (!empty($settings['rewrite_form_actions'])) {
					$siteUrl = trailingslashit(get_site_url());
					$siteHost = parse_url($siteUrl, PHP_URL_HOST);
					$knownLangs = (isset($settings['languages']) && is_array($settings['languages'])) ? array_map('strtolower', $settings['languages']) : [$originalLang, $translatedLang];
					$html = preg_replace_callback(
						'/<form\s+([^>]*\s)?action\s*=\s*(["\'])(.*?)\2([^>]*)>/i',
						function($matches) use ($translatedAliasesMap, $translatedAliasesRelativeMap, $settings, $translatedLang, $siteUrl, $siteHost, $knownLangs) {
							// A tag with another tag inside its attributes (e.g. a LiteSpeed <esi:include> in href, src, alt or title): the
							// match ends at the end of the inner tag, so the tag is left untouched
							if (strpos(substr($matches[0], 1), '<') !== false) {
								return $matches[0];
							}
							$fullTag = $matches[0];
							$quote = $matches[2];
							$action = $matches[3];

							$decodedAction = rawurldecode(html_entity_decode($action, ENT_QUOTES, 'UTF-8'));

							// Skip anchors, mailto, tel, javascript, .php endpoints
							if (preg_match('/^(mailto:|tel:|javascript:|#)/i', $decodedAction)) return $fullTag;
							if (preg_match('/\.php($|\?|\#)/i', $decodedAction)) return $fullTag;

							// Skip external URLs
							if (preg_match('/^https?:\/\//i', $decodedAction)) {
								$actionHost = parse_url($decodedAction, PHP_URL_HOST);
								if ($actionHost !== $siteHost) return $fullTag;
							}

							// Extract query string
							$queryString = '';
							if ($settings['ignore_querystring'] == 1 && strpos($decodedAction, '?') !== false) {
								$parts = explode('?', $decodedAction, 2);
								$decodedAction = $parts[0];
								$queryString = '?' . $parts[1];
							}
							$originalActionFull = $decodedAction . $queryString;

							// Extract relative path
							$actionPath = $decodedAction;
							$isAbsolute = false;
							if (preg_match('/^https?:\/\//i', $actionPath)) {
								$isAbsolute = true;
								$actionPath = parse_url($actionPath, PHP_URL_PATH) ?: '/';
							}

							// Split path and determine language index
							$pathParts = explode('/', $actionPath);
							$langIndex = 1;
							if (isset($pathParts[$langIndex]) && $pathParts[$langIndex] === 'index.php') {
								$langIndex = 2;
							}
							if (!empty($settings['subfolder_installation'])) {
								$langIndex = 2;
							}

							// Check if already has a language prefix, replace or insert
							if (isset($pathParts[$langIndex]) && in_array(strtolower($pathParts[$langIndex]), $knownLangs)) {
								$pathParts[$langIndex] = $translatedLang;
							} else {
								array_splice($pathParts, $langIndex, 0, [$translatedLang]);
							}

							// Rebuild path
							$rebuiltPath = '/' . implode('/', array_filter($pathParts, function($p) { return $p !== ''; }));
							$rebuiltPath = gpt_trailingslashit_url($rebuiltPath);

							// Rebuild full URL if original was absolute
							$computedAction = $isAbsolute ? (rtrim($siteUrl, '/') . $rebuiltPath) : $rebuiltPath;
							$computedAction = gpt_trailingslashit_url($computedAction);

							// Try alias match
							$translatedAlias = null;
							if (!empty($translatedAliasesMap) || !empty($translatedAliasesRelativeMap)) {
								if (isset($translatedAliasesMap[$computedAction])) {
									$translatedAlias = $translatedAliasesMap[$computedAction];
								} elseif (isset($translatedAliasesRelativeMap[$rebuiltPath])) {
									$translatedAlias = $translatedAliasesRelativeMap[$rebuiltPath];
								} elseif (!$isAbsolute && !empty($settings['subfolder_installation'])) {
									// Fallback: form action is relative and includes subfolder path
									// Map keys strip the subfolder, so retry after stripping it
									$siteBasePath = rtrim(parse_url(rtrim($siteUrl, '/'), PHP_URL_PATH) ?: '', '/');
									if ($siteBasePath !== '' && strpos($rebuiltPath, $siteBasePath . '/') === 0) {
										$rebuiltPathNoSubfolder = substr($rebuiltPath, strlen($siteBasePath));
										if (isset($translatedAliasesRelativeMap[$rebuiltPathNoSubfolder])) {
											$translatedAlias = $translatedAliasesRelativeMap[$rebuiltPathNoSubfolder];
										}
									}
								}
							}

							$finalAction = $translatedAlias ? ($translatedAlias . $queryString) : ($computedAction . $queryString);

							if (strpos($fullTag, 'data-originalaction') === false) {
								$dataAttr = ' data-originalaction=' . $quote . htmlspecialchars($originalActionFull, ENT_QUOTES, 'UTF-8') . $quote;
								$newTag = str_ireplace('<form ', '<form' . $dataAttr . ' ', $fullTag);
								$newTag = str_ireplace('action=' . $quote . $action . $quote, 'action=' . $quote . htmlspecialchars($finalAction, ENT_QUOTES, 'UTF-8') . $quote, $newTag);
								return $newTag;
							} else {
								return str_ireplace('action=' . $quote . $action . $quote, 'action=' . $quote . htmlspecialchars($finalAction, ENT_QUOTES, 'UTF-8') . $quote, $fullTag);
							}
						},
						$html
					);
				} // end rewrite_form_actions
			}
		} elseif ($settings ['serverside_translations_method'] == 'domdocument') {
			// Solution 2: classic DOMDocument approach, effective but could cause closing tags and encoding issues
			try {
				$translationsArray = gpt_sanitize_translation_values( $row['translations'] );
				$altTranslationsArray = gpt_sanitize_translation_values( $row['alt_translations'] ?? '' );

				// Sort the translation keys in descending order by length.
				uksort ( $translationsArray, function ( $a, $b ) {
					return strlen ( $b ) - strlen ( $a );
				} );

				// Sort the alt translation keys in descending order by length.
				uksort ( $altTranslationsArray, function ( $a, $b ) {
					return strlen ( $b ) - strlen ( $a );
				} );

				// Flatten formatting tags in the body to improve matching if enabled
				if($flattenInnerFormattingTags) {
					// True when the formatting element is the only content of its parent and contains a single text block: flattening it
					// recovers no context and only loses the formatting (e.g. <h4><b>Support</b></h4>)
					function gp_is_sole_formatting_wrapper_dom($node, $tagsToRemove) {
						$tags = array_map(function ($t) { return strtolower(trim($t)); }, $tagsToRemove);
						$nbsp = array('&nbsp;', "\xc2\xa0", "\xa0");
						$parent = $node->parentNode;
						if (!$parent || $parent->nodeType !== XML_ELEMENT_NODE) {
							return false;
						}

						// The element must contain a single text node and only other formatting tags
						$state = array('textNodes' => 0, 'onlyFormatting' => true);
						$inspect = function ($element) use (&$inspect, &$state, $tags, $nbsp) {
							foreach ($element->childNodes as $child) {
								if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
									if (trim(str_replace($nbsp, '', $child->textContent)) !== '') {
										$state['textNodes']++;
									}
								} elseif ($child->nodeType === XML_ELEMENT_NODE) {
									if (in_array(strtolower($child->nodeName), $tags)) {
										$inspect($child);
									} else {
										$state['onlyFormatting'] = false;
									}
								}
							}
						};
						$inspect($node);
						if (!$state['onlyFormatting'] || $state['textNodes'] !== 1) {
							return false;
						}

						// No other text on the same line: walk the siblings on both sides up to a <br>, a block element or the parent edge
						// (elements without text, such as icons, do not count). A tag spanning a whole line recovers no context once flattened,
						// since the <br> splits the text anyway, so flattening it would only lose the formatting
						// (e.g. <h1><strong>EVERY BID</strong><br>DRIVES A DREAM</h1>)
						$lineBreakTags = array('br', 'p', 'div', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'section', 'article', 'header', 'footer', 'nav', 'aside', 'blockquote', 'pre', 'hr', 'figure', 'figcaption', 'dl', 'dt', 'dd', 'form', 'fieldset', 'address', 'main');
						foreach (array('previousSibling', 'nextSibling') as $direction) {
							for ($sibling = $node->$direction; $sibling; $sibling = $sibling->$direction) {
								if ($sibling->nodeType === XML_ELEMENT_NODE && in_array(strtolower($sibling->nodeName), $lineBreakTags)) {
									break;
								}
								if (($sibling->nodeType === XML_TEXT_NODE || $sibling->nodeType === XML_ELEMENT_NODE) && trim(str_replace($nbsp, '', $sibling->textContent)) !== '') {
									return false;
								}
							}
						}

						return true;
					}
					function gp_flatten_inner_formatting_tags($html, $tagsToRemove) {
						$dom = new DOMDocument();
						libxml_use_internal_errors(true);
						
						// Usa lo stesso metodo del codice principale con l'hack XML encoding
						$dom->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
						
						libxml_clear_errors();
						
						$xpath = new DOMXPath($dom);
						
						// Seleziona tutti i tag da rimuovere, ovunque
						$query = '//' . implode(' | //', array_map(function($t) { return strtolower($t); }, $tagsToRemove));
						
						$nodes = $xpath->query($query);
						
						// Importante: sostituire dal "basso verso l'alto" per evitare problemi mentre modifichi il DOM
						// Convertiamo NodeList in array e invertiamo
						$toReplace = [];
						foreach ($nodes as $n)
							$toReplace[] = $n;
							$toReplace = array_reverse($toReplace);
							
							foreach ($toReplace as $node) {
								// Preserva elementi vuoti (es. <i> FontAwesome/icon fonts)
								if (trim(str_replace(['&nbsp;', "\xc2\xa0", "\xa0"], '', $node->textContent)) === '') {
									continue;
								}
								// Preserva elementi che contengono form elements (select, input, textarea, button, ecc.)
								$interactiveTags = ['select', 'input', 'textarea', 'button', 'option', 'optgroup', 'fieldset', 'datalist', 'output', 'label', 'form', 'img', 'video', 'audio', 'canvas', 'svg', 'iframe'];
								$hasInteractive = false;
								foreach ($interactiveTags as $iTag) {
									if ($node->getElementsByTagName($iTag)->length > 0) {
										$hasInteractive = true;
										break;
									}
								}
								if ($hasInteractive) {
									continue;
								}

								// Keep the formatting tag when it is the only content of its parent: there is no context to recover
								if (gp_is_sole_formatting_wrapper_dom($node, $tagsToRemove)) {
									continue;
								}
								$text = $node->textContent; // prende il testo "visibile" (quello che vuoi)
								$textNode = $dom->createTextNode($text);

								if ($node->parentNode) {
									$node->parentNode->replaceChild($textNode, $node);
								}
							}
							
							// Salva l'HTML modificato
							$out = $dom->saveHTML();
							
							return $out;
					}
					$html = gp_flatten_inner_formatting_tags($html, $flattenInnerFormattingTagsToRemove);
				}
					
				// Initialize DOMDocument without converting the body content via mb_convert_encoding.
				$doc = new DOMDocument ();
				libxml_use_internal_errors ( true );
				// Use an XML encoding hack to inform DOMDocument about UTF-8 while preserving original characters.

				// PROTECT script/style content before DOMDocument loading (if option enabled)
				$protectedScriptsStyles = [];
				if (!empty($settings['protect_script_style'])) {
					$protectCounter = 0;
					
					// Extract <script>...</script> tags and replace with marker meta tags
					$html = preg_replace_callback(
						'/<script\b[^>]*>.*?<\/script>/is',
						function ($matches) use (&$protectedScriptsStyles, &$protectCounter) {
							$placeholder = "___GPTRANSLATE_SCRIPT_" . ($protectCounter++) . "___";
							$protectedScriptsStyles[$placeholder] = $matches[0];
							// Use a data attribute to preserve position - DOMDocument won't move these
							return '<meta data-gptranslate-script="' . htmlspecialchars($placeholder, ENT_QUOTES) . '">';
						},
						$html
					);
					
					// Extract <style>...</style> tags and replace with marker meta tags
					$html = preg_replace_callback(
						'/<style\b[^>]*>.*?<\/style>/is',
						function ($matches) use (&$protectedScriptsStyles, &$protectCounter) {
							$placeholder = "___GPTRANSLATE_STYLE_" . ($protectCounter++) . "___";
							$protectedScriptsStyles[$placeholder] = $matches[0];
							// Use a data attribute to preserve position
							return '<meta data-gptranslate-style="' . htmlspecialchars($placeholder, ENT_QUOTES) . '">';
						},
						$html
					);
				}
				$doc->loadHTML ( '<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
				libxml_clear_errors ();
				
				// Use XPath to locate text nodes, skipping those in <script> or <style> tags.
				$xpath = new DOMXPath ( $doc );
				$cssSelectorLeafnodesExcluded = str_ireplace ( '"', '', trim ( trim ( preg_replace ( '/,+/', ',', str_ireplace ( [ "\r", "\n" ], ",", $settings['css_selector_serverside_leafnodes_excluded'] ?? '' ) ) ), ',' ) );
				$excludedNodes = [ ];
				
				if (! empty ( $cssSelectorLeafnodesExcluded )) {
					$selectors = explode ( ',', $cssSelectorLeafnodesExcluded );
					$xpathQueries = [ ];
					
					foreach ( $selectors as $selector ) {
						$selector = trim ( $selector );
						if (empty ( $selector ))
							continue;
							
							// Convert CSS selector to XPath
							$selector = preg_replace ( '/\s+/', ' ', $selector ); // Normalize spaces
							$selectorParts = explode ( ' ', $selector );
							
							$xpathQuery = '';
							foreach ( $selectorParts as $part ) {
								if (preg_match ( '/^([a-zA-Z0-9_-]+)?(\.[a-zA-Z0-9_-]+)?(#[a-zA-Z0-9_-]+)?$/', $part, $matches )) {
									$tag = ! empty ( $matches[1] ) ? $matches[1] : '*'; // If no tag, use '*'
									$class = ! empty ( $matches[2] ) ? substr ( $matches[2], 1 ) : ''; // Remove leading '.'
									$id = ! empty ( $matches[3] ) ? substr ( $matches[3], 1 ) : ''; // Remove leading '#'
									
									$conditions = [ ];
									if ($class) {
										$conditions[] = "contains(concat(' ', normalize-space(@class), ' '), ' $class ')";
									}
									if ($id) {
										$conditions[] = "@id='$id'";
									}
									
									$xpathQuery .= "//{$tag}" . (! empty ( $conditions ) ? "[" . implode ( " and ", $conditions ) . "]" : "");
								}
							}
							
							if (! empty ( $xpathQuery )) {
								$xpathQueries[] = $xpathQuery;
							}
					}
					
					// Execute all XPath queries and collect excluded nodes
					foreach ( $xpathQueries as $query ) {
						foreach ( $xpath->query ( $query ) as $excludedNode ) {
							$excludedNodes[] = $excludedNode;
						}
					}
				}
				
				$textNodes = $xpath->query ( '//text()[not(ancestor::script) and not(ancestor::style) and normalize-space()]' );
				$caseInsensitive = ! empty ( $settings['serverside_translations_caseinsensitive'] );
				$matchQuotes = ! empty ( $settings['serverside_translations_matchquotes'] );
				
				// Process each text node with translation replacements.
				foreach ( $textNodes as $textNode ) {
					if ($cssSelectorLeafnodesExcluded) {
						$skipNode = false;
						foreach ( $excludedNodes as $excludedNode ) {
							if ($excludedNode->isSameNode ( $textNode->parentNode )) {
								$skipNode = true;
								break;
							}
						}
						if ($skipNode)
							continue;
					}
					
					$originalTextContent = $textNode->nodeValue;
					$textContent = $textNode->nodeValue;
					if ($matchQuotes) {
						$textContent = str_ireplace ( '"', "'", $textContent );
					}
					// Normalize once without trimming to preserve spaces between nodes
					$textContent = normalizeTextNoTrim($textContent);

					// INCREMENTAL FIX: Use exact match only if incremental preserve new texts is enabled
					if ($incrementalEnabledPreserveNewTexts) {
						$textContent = gpt_incremental_translate_text($textContent, $incrementalContext);
					} else {
						// Normal pattern matching (standard behavior)
						foreach ( $translationsArray as $originalText => $translatedText ) {
							$originalText = normalizeText($originalText);

							$prevTextContent = $textContent; // Save the current state
							if ($wrapExcludedWords) {
								// Use word boundaries to avoid sub-replacing inside already translated words
								$pattern = gpt_partial_match_pattern(trim($originalText), $caseInsensitive ? 'ui' : 'u');
								$textContent = preg_replace($pattern, $translatedText, $textContent);
							} else {
								// Use word boundaries to avoid sub-replacing inside already translated words
								$pattern = gpt_partial_match_pattern(trim($originalText), $caseInsensitive ? 'ui' : 'u');
								$textContent = preg_replace($pattern, $translatedText, $textContent);
								if ($textContent !== $prevTextContent) {
									break;
								}
							}
						}
					}
					$textNode->nodeValue = $textContent;
				}
				
				// Replace page links in <a href="..."> tags based on translated aliases
				if (!empty($translatedAliasesMap) || !empty($translatedAliasesRelativeMap)) {
					$exclusions = $settings['rewrite_page_links_exclusions'] ?? '';
					$page_exclusions = $settings['page_exclusions'] ?? '';
					$linkNodes = $xpath->query('//a[@href]');
					foreach ($linkNodes as $linkNode) {
						$href = $linkNode->getAttribute('href');

						// The links to the other languages printed by the module (hidden nav) are never rewritten
						if ($linkNode->hasAttribute('data-gpt-ssr-link')) {
							continue;
						}

						// Check if link should be excluded from rewriting
						if (gptranslate_should_exclude_link($href, $exclusions, $page_exclusions)) {
							continue;
						}

						// Decode href attribute (WordPress-style, KEEP trailing slash)
						$decodedHref = rawurldecode(html_entity_decode($href, ENT_QUOTES, 'UTF-8'));

						// Extract hash/fragment if present
						$hashFragment = '';
						if (strpos($decodedHref, '#') !== false) {
							$parts = explode('#', $decodedHref, 2);
							$decodedHref = $parts[0]; // URL without hash
							$hashFragment = '#' . $parts[1]; // Save the hash
						}
						
						$queryString = '';
						if ($settings['ignore_querystring'] == 1 && strpos($decodedHref, '?') !== false) {
							$parts = explode('?', $decodedHref, 2);
							$decodedHref = $parts[0];
							$queryString = '?' . $parts[1];
						}
						$originalPathBeforeNormalization = $decodedHref;
						
						$decodedHref = gpt_trailingslashit_url($decodedHref);
						
						$translatedAlias = null;
						
						// Cerca prima negli URL assoluti
						if (isset($translatedAliasesMap[$decodedHref])) {
							$translatedAlias = $translatedAliasesMap[$decodedHref];
						}
						// Poi cerca negli URL relativi
						elseif (isset($translatedAliasesRelativeMap[$decodedHref])) {
							$translatedAlias = $translatedAliasesRelativeMap[$decodedHref];
						}
						
						// Se trovato un alias tradotto, sostituisci
						if ($translatedAlias) {
							// Aggiungi data-originalhref se non presente
							if (!$linkNode->hasAttribute('data-originalhref')) {
								$linkNode->setAttribute('data-originalhref', $originalPathBeforeNormalization . $queryString . $hashFragment);
							}
							$linkNode->setAttribute('href', $translatedAlias . $queryString . $hashFragment);
						}
					}
				}

				// Replace form action URLs: add language prefix and apply translated aliases
				if (!empty($settings['rewrite_form_actions'])) {
					$siteUrl = trailingslashit(get_site_url());
					$siteHost = parse_url($siteUrl, PHP_URL_HOST);
					$knownLangs = (isset($settings['languages']) && is_array($settings['languages'])) ? array_map('strtolower', $settings['languages']) : [$originalLang, $translatedLang];
					$formNodes = $xpath->query('//form[@action]');
					foreach ($formNodes as $formNode) {
						$action = $formNode->getAttribute('action');
						$decodedAction = rawurldecode(html_entity_decode($action, ENT_QUOTES, 'UTF-8'));

						// Skip non-rewritable actions
						if (preg_match('/^(mailto:|tel:|javascript:|#)/i', $decodedAction)) continue;
						if (preg_match('/\.php($|\?|\#)/i', $decodedAction)) continue;
						if (preg_match('/^https?:\/\//i', $decodedAction) && parse_url($decodedAction, PHP_URL_HOST) !== $siteHost) continue;

						$queryString = '';
						if ($settings['ignore_querystring'] == 1 && strpos($decodedAction, '?') !== false) {
							$parts = explode('?', $decodedAction, 2);
							$decodedAction = $parts[0];
							$queryString = '?' . $parts[1];
						}
						$originalActionFull = $decodedAction . $queryString;

						// Extract relative path
						$actionPath = $decodedAction;
						$isAbsolute = false;
						if (preg_match('/^https?:\/\//i', $actionPath)) {
							$isAbsolute = true;
							$actionPath = parse_url($actionPath, PHP_URL_PATH) ?: '/';
						}

						// Add/replace language prefix
						$pathParts = explode('/', $actionPath);
						$langIndex = 1;
						if (isset($pathParts[$langIndex]) && $pathParts[$langIndex] === 'index.php') $langIndex = 2;
						if (!empty($settings['subfolder_installation'])) $langIndex = 2;

						if (isset($pathParts[$langIndex]) && in_array(strtolower($pathParts[$langIndex]), $knownLangs)) {
							$pathParts[$langIndex] = $translatedLang;
						} else {
							array_splice($pathParts, $langIndex, 0, [$translatedLang]);
						}

						$rebuiltPath = '/' . implode('/', array_filter($pathParts, function($p) { return $p !== ''; }));
						$rebuiltPath = gpt_trailingslashit_url($rebuiltPath);
						$computedAction = $isAbsolute ? (rtrim($siteUrl, '/') . $rebuiltPath) : $rebuiltPath;
						$computedAction = gpt_trailingslashit_url($computedAction);

						// Try alias match
						$translatedAlias = null;
						if (!empty($translatedAliasesMap) || !empty($translatedAliasesRelativeMap)) {
							if (isset($translatedAliasesMap[$computedAction])) {
								$translatedAlias = $translatedAliasesMap[$computedAction];
							} elseif (isset($translatedAliasesRelativeMap[$rebuiltPath])) {
								$translatedAlias = $translatedAliasesRelativeMap[$rebuiltPath];
							} elseif (!$isAbsolute && !empty($settings['subfolder_installation'])) {
								// Fallback: form action is relative and includes subfolder path
								// Map keys strip the subfolder, so retry after stripping it
								$siteBasePath = rtrim(parse_url(rtrim($siteUrl, '/'), PHP_URL_PATH) ?: '', '/');
								if ($siteBasePath !== '' && strpos($rebuiltPath, $siteBasePath . '/') === 0) {
									$rebuiltPathNoSubfolder = substr($rebuiltPath, strlen($siteBasePath));
									if (isset($translatedAliasesRelativeMap[$rebuiltPathNoSubfolder])) {
										$translatedAlias = $translatedAliasesRelativeMap[$rebuiltPathNoSubfolder];
									}
								}
							}
						}

						$finalAction = $translatedAlias ? ($translatedAlias . $queryString) : ($computedAction . $queryString);

						if (!$formNode->hasAttribute('data-originalaction')) {
							$formNode->setAttribute('data-originalaction', $originalActionFull);
						}
						$formNode->setAttribute('action', $finalAction);
					}
				}

				// Check if also images 'alt' are enabled to be translated
				if (! empty ( $settings['translate_altimages'] )) {
					$imgNodesAlt = $xpath->query ( '//img[@alt]' );
					foreach ( $imgNodesAlt as $imgNode ) {
						$altText = $imgNode->getAttribute ( 'alt' );
						if ($matchQuotes) {
							$altText = str_ireplace ( '"', "'", $altText );
						}
						foreach ( $altTranslationsArray as $originalText => $translatedText ) {
							$originalText = normalizeText($originalText);
							$altText = normalizeText($altText);
							
							$prevAltText = $altText;
							if ($caseInsensitive) {
								$altText = str_ireplace ( trim ( $originalText ), $translatedText, $altText );
							} else {
								$altText = str_replace ( trim ( $originalText ), $translatedText, $altText );
							}
							if ($altText !== $prevAltText) {
								break;
							}
						}
						$imgNode->setAttribute ( 'alt', esc_attr($altText) );
					}

					$imgNodesTitle = $xpath->query ( '//img[@title]' );
					foreach ( $imgNodesTitle as $imgNode ) {
						$titleText = $imgNode->getAttribute ( 'title' );
						if ($matchQuotes) {
							$titleText = str_ireplace ( '"', "'", $titleText );
						}
						foreach ( $altTranslationsArray as $originalText => $translatedText ) {
							$originalText = normalizeText($originalText);
							$titleText = normalizeText($titleText);
							
							$prevTitleText = $titleText;
							if ($caseInsensitive) {
								$titleText = str_ireplace ( trim ( $originalText ), $translatedText, $titleText );
							} else {
								$titleText = str_replace ( trim ( $originalText ), $translatedText, $titleText );
							}
							if ($titleText !== $prevTitleText) {
								break;
							}
						}
						$imgNode->setAttribute ( 'title', esc_attr($titleText) );
					}

					// Check if also images 'src' are enabled to be translated
					if (! empty ( $settings ['translate_srcimages'] )) {
						$imgNodesSrc = $xpath->query ( '//img[@src]' );
						foreach ( $imgNodesSrc as $imgNode ) {
							$srcValue = ltrim ( $imgNode->getAttribute ( 'src' ), '/' );
							
							if ($matchQuotes) {
								$srcValue = str_ireplace ( '"', "'", $srcValue );
							}
							
							$translatedSrcValue = null;
							foreach ( $altTranslationsArray as $originalText => $translatedText ) {
								$originalText = normalizeText($originalText);
								$srcValue = normalizeText($srcValue);
								
								$originalText = ltrim ( $originalText, '/' );
								if ($caseInsensitive) {
									if (strcasecmp ( trim ( $originalText ), $srcValue ) === 0) {
										$translatedSrcValue = $translatedText;
										break;
									}
								} else {
									if (trim ( $originalText ) === $srcValue) {
										$translatedSrcValue = $translatedText;
										break;
									}
								}
							}
							
							// If a translation was found, replace src and srcset
							if ($translatedSrcValue !== null) {
								// Replace the src attribute
								$imgNode->setAttribute ( 'src', esc_attr($translatedSrcValue) );

								// Check if srcset exists and replace it with the translated src value
								if ($imgNode->hasAttribute ( 'srcset' )) {
									$imgNode->setAttribute ( 'srcset', esc_attr($translatedSrcValue) );
								}
							}
						}
					}
					
					// Check if also iframes 'src' are enabled to be translated
					if (! empty ( $settings ['translate_srciframes'] )) {
						$iframeNodesSrc = $xpath->query ( '//iframe[@src]' );
						foreach ( $iframeNodesSrc as $iframeNode ) {
							$srcValue = ltrim ( $iframeNode->getAttribute ( 'src' ), '/' );
							
							if ($matchQuotes) {
								$srcValue = str_ireplace ( '"', "'", $srcValue );
							}
							
							$translatedSrcValue = null;
							foreach ( $altTranslationsArray as $originalText => $translatedText ) {
								$originalText = normalizeText($originalText);
								$srcValue = normalizeText($srcValue);
								
								$originalText = ltrim ( $originalText, '/' );
								if ($caseInsensitive) {
									if (strcasecmp ( trim ( $originalText ), $srcValue ) === 0) {
										$translatedSrcValue = $translatedText;
										break;
									}
								} else {
									if (trim ( $originalText ) === $srcValue) {
										$translatedSrcValue = $translatedText;
										break;
									}
								}
							}
							
							if ($translatedSrcValue !== null) {
								$iframeNode->setAttribute ( 'src', esc_attr($translatedSrcValue) );
							}
						}
					}
					
					// Check if also videos 'src' are enabled to be translated
					if (! empty ( $settings ['translate_srcvideos'] )) {
						$videoNodesSrc = $xpath->query ( '//video[@src] | //video//source[@src]' );
						foreach ( $videoNodesSrc as $videoNode ) {
							$srcValue = ltrim ( $videoNode->getAttribute ( 'src' ), '/' );
							
							if ($matchQuotes) {
								$srcValue = str_ireplace ( '"', "'", $srcValue );
							}
							
							$translatedSrcValue = null;
							foreach ( $altTranslationsArray as $originalText => $translatedText ) {
								$originalText = normalizeText($originalText);
								$srcValue = normalizeText($srcValue);
								
								$originalText = ltrim ( $originalText, '/' );
								if ($caseInsensitive) {
									if (strcasecmp ( trim ( $originalText ), $srcValue ) === 0) {
										$translatedSrcValue = $translatedText;
										break;
									}
								} else {
									if (trim ( $originalText ) === $srcValue) {
										$translatedSrcValue = $translatedText;
										break;
									}
								}
							}
							
							if ($translatedSrcValue !== null) {
								$videoNode->setAttribute ( 'src', esc_attr($translatedSrcValue) );
							}
						}
					}
				}

				// Translate iframe locale parameter (e.g. Stripe payment forms)
				if (! empty ( $settings ['translate_iframe_locale'] )) {
					$currentLangCode = strtolower(explode('-', $currentLanguage)[0]);
					$iframeNodes = $xpath->query ( '//iframe[@src]' );
					foreach ( $iframeNodes as $iframeNode ) {
						$src = $iframeNode->getAttribute ( 'src' );
						if (strpos ( $src, 'locale=' ) !== false) {
							$translatedSrc = preg_replace ( '/locale=[a-z]{2}/i', 'locale=' . $currentLangCode, $src );
							$iframeNode->setAttribute ( 'src', $translatedSrc );
						}
					}
				}

				// Translate meta descriptions (standard, Open Graph, Twitter, Dublin Core)
				$metaDescriptions = $xpath->query(
					'//meta[
						(@name="description")
						or (@name="twitter:description")
						or (@property="og:description")
						or (@name="dc.description")
					]'
				);
				foreach ($metaDescriptions as $meta) {
					$contentValue = $meta->getAttribute('content');
					
					if ($matchQuotes) {
						$contentValue = str_ireplace('"', "'", $contentValue);
					}
					
					foreach ($altTranslationsArray as $originalText => $translatedText) {
						$prev = $contentValue;
						if ($caseInsensitive) {
							$contentValue = str_ireplace(trim($originalText), $translatedText, $contentValue);
						} else {
							$contentValue = str_replace(trim($originalText), $translatedText, $contentValue);
						}
						if ($contentValue !== $prev) break;
					}
					
					$meta->setAttribute('content', esc_attr($contentValue));
				}

				$ogTitleNodes = $xpath->query('//meta[@property="og:title"]');
				if ($ogTitleNodes->length > 0) {
					// Find the <title> tag to get the translated title
					$titleNodes = $xpath->query('//title');
					
					if ($titleNodes->length > 0) {
						$titleNode = $titleNodes->item(0);
						$translatedTitle = $titleNode->textContent;
						
						// Set og:title with the same value as <title>
						foreach ($ogTitleNodes as $ogTitleNode) {
							$ogTitleNode->setAttribute('content', trim($translatedTitle));
						}
						
						// Set twitter:title with the same value as <title>
						$twitterTitleNodes = $xpath->query('//meta[@name="twitter:title"]');
						foreach ($twitterTitleNodes as $twitterTitleNode) {
							$twitterTitleNode->setAttribute('content', trim($translatedTitle));
						}

						// Set Dublin Core (SEOPress) dc:title with the same value as <title>
						$dcTitleNodes = $xpath->query('//meta[@name="dc.title"]');
						foreach ($dcTitleNodes as $dcTitleNode) {
							$dcTitleNode->setAttribute('content', trim($translatedTitle));
						}
					}
				}

				// Translate <meta property="og:url"> to the current translated URL, so themes/SEO
				// plugins that already output og:url with the original-language URL get corrected
				// to point to the actual translated page being served
				$ogUrlNodes = $xpath->query('//meta[@property="og:url"]');
				if ($ogUrlNodes->length > 0) {
					$currentPageUrl = home_url($uri);
					foreach ($ogUrlNodes as $ogUrlNode) {
						$ogUrlNode->setAttribute('content', $currentPageUrl);
					}
				}

				// Optionally, add an attribute to the <body> tag to signal that translations were applied.
				$bodyTag = $doc->getElementsByTagName ( 'body' )->item ( 0 );
				if ($bodyTag) {
					$bodyTag->setAttribute ( 'data-gptranslateskip', '1' );
					$bodyTag->setAttribute ( 'data-gptranslateoriginalalias', htmlspecialchars($row['pagelink'], ENT_QUOTES, 'UTF-8') );
				}
				
				// Save the modified HTML and strip the XML processing instruction
				// that was injected as a UTF-8 encoding hint for DOMDocument.
				$html = $doc->saveHTML ();
				$html = preg_replace ( '/<\?xml[^>]*>\s*/i', '', $html );
				
				// RESTORE protected script/style content (if protection was enabled)
				if (!empty($settings['protect_script_style'])) {
					// Restore scripts from meta markers
					$html = preg_replace_callback(
						'/<meta\s+data-gptranslate-script="([^"]+)"[^>]*>/i',
						function ($matches) use ($protectedScriptsStyles) {
							$placeholder = $matches[1];
							return isset($protectedScriptsStyles[$placeholder]) ? $protectedScriptsStyles[$placeholder] : $matches[0];
						},
						$html
					);
					
					// Restore styles from meta markers
					$html = preg_replace_callback(
						'/<meta\s+data-gptranslate-style="([^"]+)"[^>]*>/i',
						function ($matches) use ($protectedScriptsStyles) {
							$placeholder = $matches[1];
							return isset($protectedScriptsStyles[$placeholder]) ? $protectedScriptsStyles[$placeholder] : $matches[0];
						},
						$html
					);
				}
				
				// Decode HTML entities back into UTF-8 characters, but preserve
				// quote entities (&quot; &#039;) so esc_attr() output on attributes is not undone.
				$html = gpt_decode_page_entities ( $html );
	
			} catch ( Exception $e ) {
				// Handle exception if needed
			}
		} elseif ($settings['serverside_translations_method'] == 'simplehtmldom') {
			require_once plugin_dir_path(__FILE__) . 'simplehtmldom.php';
			
			// Helper: checks if $child is inside (or is) $parent.
			function nodeIsInsideExcluded($child, $excludedNodes) {
				while ($child !== null) {
					foreach ($excludedNodes as $ex) {
						if ($child === $ex) {
							return true;
						}
					}
					$child = $child->parent;
				}
				return false;
			}
			
			// Helper: checks if $node is inside (or is) any of the specified tags.
			function nodeIsInsideTags($node, $tagNames) {
				$tagNames = array_map('strtolower', $tagNames);
				while ($node !== null) {
					$tag = strtolower($node->tag ?? '');
					if (in_array($tag, $tagNames, true)) {
						return true;
					}
					$node = $node->parent;
				}
				return false;
			}
			
			// Recursive function to process all text nodes.
			function processTextNodes($node, $excludedNodes, $translationsArray, $caseInsensitive, $matchQuotes, $incrementalEnabledPreserveNewTexts, $incrementalContext) {
				if ($node->tag === 'text') {
					if (! nodeIsInsideExcluded($node, $excludedNodes) && ! nodeIsInsideTags($node, ['script', 'style', 'noscript']) && trim($node->innertext) && $node->innertext != "\t") {
						$text = $node->innertext;
						if ($matchQuotes) {
							$text = str_ireplace('"', "'", $text);
						}

						// Normalize once to avoid stripping spaces added by replacements
						$text = normalizeTextNoTrim($text);

						// INCREMENTAL FIX: Use exact match only if incremental preserve new texts is enabled
						if ($incrementalEnabledPreserveNewTexts) {
							$text = gpt_incremental_translate_text($text, $incrementalContext);
						} else {
							// Normal pattern matching (standard behavior)
							// Apply translations without overriding longer translations
							$processedParts = [];
							foreach ($translationsArray as $originalText => $translatedText) {
								$originalText = normalizeText($originalText);

								if ($caseInsensitive) {
									$text = preg_replace_callback(
											gpt_partial_match_pattern(trim($originalText), 'ui'),
											function ($matches) use ($translatedText, &$processedParts) {
												if (in_array($matches[0], $processedParts, true)) {
													return $matches[0];
												}
												$processedParts[] = $translatedText;
												return $translatedText;
											},
											$text
											);
								} else {
									$text = preg_replace_callback(
											gpt_partial_match_pattern(trim($originalText), 'u'),
											function ($matches) use ($translatedText, &$processedParts) {
												if (in_array($matches[0], $processedParts, true)) {
													return $matches[0];
												}
												$processedParts[] = $translatedText;
												return $translatedText;
											},
											$text
											);
								}
							}
						}
						$node->innertext = $text;
					}
				} else {
					$tagLower = strtolower($node->tag ?? '');
					if (in_array($tagLower, ['script', 'style'])) {
						return;
					}
					if (isset($node->nodes) && is_array($node->nodes)) {
						foreach ($node->nodes as $child) {
							processTextNodes($child, $excludedNodes, $translationsArray, $caseInsensitive, $matchQuotes, $incrementalEnabledPreserveNewTexts, $incrementalContext);
						}
					}
				}
			}
			
			// Main processing code.
			try {
				$translationsArray = gpt_sanitize_translation_values($row['translations']);
				$altTranslationsArray = gpt_sanitize_translation_values($row['alt_translations'] ?? '');

				// Sort translations by descending key length
				uksort($translationsArray, function ($a, $b) {
					return strlen($b) - strlen($a);
				});

				// Sort alt translations by descending key length
				uksort($altTranslationsArray, function ($a, $b) {
					return strlen($b) - strlen($a);
				});
				
				// Flatten formatting tags regex
				if($flattenInnerFormattingTags) {
					// Flatten formatting tags in the body to improve matching if enabled
					// True when the formatting element is the only content of its parent and contains a single text block: flattening it
					// recovers no context and only loses the formatting (e.g. <h4><b>Support</b></h4>)
					function gp_is_sole_formatting_wrapper_simplehtmldom($n, $tagsToRemove) {
						$tags = array_map(function ($t) { return strtolower(trim($t)); }, $tagsToRemove);
						$nbsp = array('&nbsp;', "\xc2\xa0", "\xa0");
						$parent = $n->parent();
						if (!$parent || $parent->tag === 'root') {
							return false;
						}

						// The element must contain a single text node and only other formatting tags
						$state = array('textNodes' => 0, 'onlyFormatting' => true);
						$inspect = function ($element) use (&$inspect, &$state, $tags, $nbsp) {
							$children = is_array($element->nodes) ? $element->nodes : array();
							foreach ($children as $child) {
								if ($child->tag === 'text') {
									if (trim(str_replace($nbsp, '', $child->plaintext)) !== '') {
										$state['textNodes']++;
									}
								} elseif ($child->nodetype == 1) {
									if (in_array(strtolower($child->tag), $tags)) {
										$inspect($child);
									} else {
										$state['onlyFormatting'] = false;
									}
								}
							}
						};
						$inspect($n);
						if (!$state['onlyFormatting'] || $state['textNodes'] !== 1) {
							return false;
						}

						// No other text on the same line: walk the siblings on both sides up to a <br>, a block element or the parent edge
						// (elements without text, such as icons, do not count). A tag spanning a whole line recovers no context once flattened,
						// since the <br> splits the text anyway, so flattening it would only lose the formatting
						// (e.g. <h1><strong>EVERY BID</strong><br>DRIVES A DREAM</h1>)
						$lineBreakTags = array('br', 'p', 'div', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'section', 'article', 'header', 'footer', 'nav', 'aside', 'blockquote', 'pre', 'hr', 'figure', 'figcaption', 'dl', 'dt', 'dd', 'form', 'fieldset', 'address', 'main');
						$siblings = is_array($parent->nodes) ? array_values($parent->nodes) : array();
						$position = array_search($n, $siblings, true);
						if ($position === false) {
							return false;
						}
						foreach (array(-1, 1) as $step) {
							for ($i = $position + $step; $i >= 0 && $i < count($siblings); $i += $step) {
								$sibling = $siblings[$i];
								if ($sibling->nodetype == 1 && in_array(strtolower($sibling->tag), $lineBreakTags)) {
									break;
								}
								if (($sibling->tag === 'text' || $sibling->nodetype == 1) && trim(str_replace($nbsp, '', $sibling->plaintext)) !== '') {
									return false;
								}
							}
						}

						return true;
					}
					function gp_flatten_inner_formatting_tags_simplehtmldom($htmlString, $tagsToRemove ) {
						// Complete body parsing
						$doc = gptranslate_simplehtmldom_str_get_html ( $htmlString );
						if (! $doc)
							return $htmlString;
							
							$selector = implode ( ',', $tagsToRemove );
							
							$found = $doc->find($selector);
							if (!empty($found)) {
								for ($i = count($found) - 1; $i >= 0; $i--) {
									$n = $found[$i];
									// Preserva elementi vuoti (es. <i> FontAwesome/icon fonts)
									if (trim(str_replace(['&nbsp;', "\xc2\xa0", "\xa0"], '', $n->plaintext)) === '') {
										continue;
									}
									// Preserva elementi che contengono form elements (select, input, textarea, button, ecc.)
									$interactiveTags = ['select', 'input', 'textarea', 'button', 'option', 'optgroup', 'fieldset', 'datalist', 'output', 'label', 'form', 'img', 'video', 'audio', 'canvas', 'svg', 'iframe'];
									$hasInteractive = false;
									foreach ($interactiveTags as $iTag) {
										if (!empty($n->find($iTag))) {
											$hasInteractive = true;
											break;
										}
									}
									if ($hasInteractive) {
										continue;
									}
									// Keep the formatting tag when it is the only content of its parent: there is no context to recover
									if (gp_is_sole_formatting_wrapper_simplehtmldom($n, $tagsToRemove)) {
										continue;
									}
									$n->outertext = $n->plaintext;
								}
							}
							
							$out = $doc->save();
							
							if (method_exists($doc, 'clear')) $doc->clear();
							unset($doc);
							
							return $out;
					}
					$html = gp_flatten_inner_formatting_tags_simplehtmldom($html, $flattenInnerFormattingTagsToRemove);
				}

				// PROTECT script/style content before SimpleHtmlDom parsing (if option enabled)
				$protectedScriptsStyles = [];
				if (!empty($settings['protect_script_style'])) {
					$protectCounter = 0;
					$html = preg_replace_callback(
						'/<script[^>]*>.*?<\/script>/is',
						function ($matches) use (&$protectedScriptsStyles, &$protectCounter) {
							$placeholder = "___GPTRANSLATE_SCRIPT_" . ($protectCounter++) . "___";
							$protectedScriptsStyles[$placeholder] = $matches[0];
							return $placeholder;
						},
						$html
					);
					$html = preg_replace_callback(
						'/<style[^>]*>.*?<\/style>/is',
						function ($matches) use (&$protectedScriptsStyles, &$protectCounter) {
							$placeholder = "___GPTRANSLATE_STYLE_" . ($protectCounter++) . "___";
							$protectedScriptsStyles[$placeholder] = $matches[0];
							return $placeholder;
						},
						$html
					);
				}
				$htmlObj = gptranslate_simplehtmldom_str_get_html($html);
				
				$cssSelectorLeafnodesExcluded = str_ireplace(
						'"',
						'',
						trim(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", $settings['css_selector_serverside_leafnodes_excluded'] ?? ''))), ',')
						);
				
				$excludedNodes = [];
				if (! empty($cssSelectorLeafnodesExcluded)) {
					$selectors = explode(',', $cssSelectorLeafnodesExcluded);
					foreach ($selectors as $selector) {
						$selector = trim($selector);
						if (! empty($selector)) {
							$foundNodes = $htmlObj->find($selector);
							foreach ($foundNodes as $node) {
								$excludedNodes[] = $node;
							}
						}
					}
				}
				
				$caseInsensitive = ! empty($settings['serverside_translations_caseinsensitive']);
				$matchQuotes = ! empty($settings['serverside_translations_matchquotes']);

				// Walk from the root node: the DOM object itself lists every node of the page in its flat $nodes array, so starting
				// from it visited each text node once per ancestor and re-applied translations that contain their own key (iPhone -> iPhone-IT-IT-...)
				processTextNodes($htmlObj->root, $excludedNodes, $translationsArray, $caseInsensitive, $matchQuotes, $incrementalEnabledPreserveNewTexts, $incrementalContext);
				
				// Replace page links in <a href="..."> tags based on translated aliases
				if (!empty($translatedAliasesMap) || !empty($translatedAliasesRelativeMap)) {
					$exclusions = $settings['rewrite_page_links_exclusions'] ?? '';
					$page_exclusions = $settings['page_exclusions'] ?? '';
					foreach ($htmlObj->find('a[href]') as $linkNode) {
						$href = $linkNode->href;

						// The links to the other languages printed by the module (hidden nav) are never rewritten
						if (isset($linkNode->attr['data-gpt-ssr-link'])) {
							continue;
						}

						// Check if link should be excluded from rewriting
						if (gptranslate_should_exclude_link($href, $exclusions, $page_exclusions)) {
							continue;
						}

						// Decode href attribute (WordPress-style, KEEP trailing slash)
						$decodedHref = rawurldecode(html_entity_decode($href, ENT_QUOTES, 'UTF-8'));

						// Extract hash/fragment if present
						$hashFragment = '';
						if (strpos($decodedHref, '#') !== false) {
							$parts = explode('#', $decodedHref, 2);
							$decodedHref = $parts[0]; // URL without hash
							$hashFragment = '#' . $parts[1]; // Save the hash
						}

						// Extract query string if ignore_querystring is enabled
						$queryString = '';
						if ($settings['ignore_querystring'] == 1 && strpos($decodedHref, '?') !== false) {
							$parts = explode('?', $decodedHref, 2);
							$decodedHref = $parts[0];
							$queryString = '?' . $parts[1];
						}
						$originalPathBeforeNormalization = $decodedHref;

						$decodedHref = gpt_trailingslashit_url($decodedHref);
						
						$translatedAlias = null;
						
						// Cerca prima negli URL assoluti
						if (isset($translatedAliasesMap[$decodedHref])) {
							$translatedAlias = $translatedAliasesMap[$decodedHref];
						}
						// Poi cerca negli URL relativi
						elseif (isset($translatedAliasesRelativeMap[$decodedHref])) {
							$translatedAlias = $translatedAliasesRelativeMap[$decodedHref];
						}
						
						// Se trovato un alias tradotto, sostituisci
						if ($translatedAlias) {
							// Aggiungi data-originalhref se non presente
							if (!isset($linkNode->{'data-originalhref'})) {
								$linkNode->{'data-originalhref'} = $originalPathBeforeNormalization . $queryString . $hashFragment;
							}
							$linkNode->href = $translatedAlias . $queryString . $hashFragment;
						}
					}
				}

				// Replace form action URLs: add language prefix and apply translated aliases
				if (!empty($settings['rewrite_form_actions'])) {
					$siteUrl = trailingslashit(get_site_url());
					$siteHost = parse_url($siteUrl, PHP_URL_HOST);
					$knownLangs = (isset($settings['languages']) && is_array($settings['languages'])) ? array_map('strtolower', $settings['languages']) : [$originalLang, $translatedLang];
					foreach ($htmlObj->find('form[action]') as $formNode) {
						$action = $formNode->action;
						$decodedAction = rawurldecode(html_entity_decode($action, ENT_QUOTES, 'UTF-8'));

						// Skip non-rewritable actions
						if (preg_match('/^(mailto:|tel:|javascript:|#)/i', $decodedAction)) continue;
						if (preg_match('/\.php($|\?|\#)/i', $decodedAction)) continue;
						if (preg_match('/^https?:\/\//i', $decodedAction) && parse_url($decodedAction, PHP_URL_HOST) !== $siteHost) continue;

						$queryString = '';
						if ($settings['ignore_querystring'] == 1 && strpos($decodedAction, '?') !== false) {
							$parts = explode('?', $decodedAction, 2);
							$decodedAction = $parts[0];
							$queryString = '?' . $parts[1];
						}
						$originalActionFull = $decodedAction . $queryString;

						// Extract relative path
						$actionPath = $decodedAction;
						$isAbsolute = false;
						if (preg_match('/^https?:\/\//i', $actionPath)) {
							$isAbsolute = true;
							$actionPath = parse_url($actionPath, PHP_URL_PATH) ?: '/';
						}

						// Add/replace language prefix
						$pathParts = explode('/', $actionPath);
						$langIndex = 1;
						if (isset($pathParts[$langIndex]) && $pathParts[$langIndex] === 'index.php') $langIndex = 2;
						if (!empty($settings['subfolder_installation'])) $langIndex = 2;

						if (isset($pathParts[$langIndex]) && in_array(strtolower($pathParts[$langIndex]), $knownLangs)) {
							$pathParts[$langIndex] = $translatedLang;
						} else {
							array_splice($pathParts, $langIndex, 0, [$translatedLang]);
						}

						$rebuiltPath = '/' . implode('/', array_filter($pathParts, function($p) { return $p !== ''; }));
						$rebuiltPath = gpt_trailingslashit_url($rebuiltPath);
						$computedAction = $isAbsolute ? (rtrim($siteUrl, '/') . $rebuiltPath) : $rebuiltPath;
						$computedAction = gpt_trailingslashit_url($computedAction);

						// Try alias match
						$translatedAlias = null;
						if (!empty($translatedAliasesMap) || !empty($translatedAliasesRelativeMap)) {
							if (isset($translatedAliasesMap[$computedAction])) {
								$translatedAlias = $translatedAliasesMap[$computedAction];
							} elseif (isset($translatedAliasesRelativeMap[$rebuiltPath])) {
								$translatedAlias = $translatedAliasesRelativeMap[$rebuiltPath];
							} elseif (!$isAbsolute && !empty($settings['subfolder_installation'])) {
								// Fallback: form action is relative and includes subfolder path
								// Map keys strip the subfolder, so retry after stripping it
								$siteBasePath = rtrim(parse_url(rtrim($siteUrl, '/'), PHP_URL_PATH) ?: '', '/');
								if ($siteBasePath !== '' && strpos($rebuiltPath, $siteBasePath . '/') === 0) {
									$rebuiltPathNoSubfolder = substr($rebuiltPath, strlen($siteBasePath));
									if (isset($translatedAliasesRelativeMap[$rebuiltPathNoSubfolder])) {
										$translatedAlias = $translatedAliasesRelativeMap[$rebuiltPathNoSubfolder];
									}
								}
							}
						}

						$finalAction = $translatedAlias ? ($translatedAlias . $queryString) : ($computedAction . $queryString);

						if (!isset($formNode->{'data-originalaction'})) {
							$formNode->{'data-originalaction'} = $originalActionFull;
						}
						$formNode->action = $finalAction;
					}
				}

				// Check if also images 'alt' are enabled to be translated
				if (! empty($settings['translate_altimages'])) {
					foreach ($htmlObj->find('img[alt]') as $imgNode) {
						$altText = $imgNode->alt;
						if ($matchQuotes) {
							$altText = str_ireplace('"', "'", $altText);
						}
						foreach ($altTranslationsArray as $originalText => $translatedText) {
							$originalText = normalizeText($originalText);
							$altText = normalizeText($altText);
							
							$prevAltText = $altText;
							if ($caseInsensitive) {
								$altText = str_ireplace(trim($originalText), $translatedText, $altText);
							} else {
								$altText = str_replace(trim($originalText), $translatedText, $altText);
							}
							if ($altText !== $prevAltText) {
								break;
							}
						}
						$imgNode->alt = esc_attr($altText);
					}
					
					foreach ($htmlObj->find('img[title]') as $imgNode) {
						$titleText = $imgNode->title;
						if ($matchQuotes) {
							$titleText = str_ireplace('"', "'", $titleText);
						}
						foreach ($altTranslationsArray as $originalText => $translatedText) {
							$originalText = normalizeText($originalText);
							$titleText = normalizeText($titleText);
							
							$prevTitleText = $titleText;
							if ($caseInsensitive) {
								$titleText = str_ireplace(trim($originalText), $translatedText, $titleText);
							} else {
								$titleText = str_replace(trim($originalText), $translatedText, $titleText);
							}
							if ($titleText !== $prevTitleText) {
								break;
							}
						}
						$imgNode->title = esc_attr($titleText);
					}
					
					// Check if also images 'src' are enabled to be translated
					if (! empty($settings['translate_srcimages'])) {
						foreach ($htmlObj->find('img[src]') as $imgNode) {
							$srcValue = ltrim($imgNode->src, '/');
							
							if ($matchQuotes) {
								$srcValue = str_ireplace('"', "'", $srcValue);
							}
							
							$translatedSrcValue = null;
							foreach ($altTranslationsArray as $originalText => $translatedText) {
								$originalText = normalizeText($originalText);
								$srcValue = normalizeText($srcValue);
								
								$originalText = ltrim($originalText, '/');
								if ($caseInsensitive) {
									if (strcasecmp(trim($originalText), $srcValue) === 0) {
										$translatedSrcValue = $translatedText;
										break;
									}
								} else {
									if (trim($originalText) === $srcValue) {
										$translatedSrcValue = $translatedText;
										break;
									}
								}
							}
							
							// If a translation was found, replace src and srcset
							if ($translatedSrcValue !== null) {
								// Replace the src attribute
								$imgNode->src = esc_attr($translatedSrcValue);

								// Check if srcset exists and replace it with the translated src value
								if (isset($imgNode->srcset)) {
									$imgNode->srcset = esc_attr($translatedSrcValue);
								}
							}
						}
					}

					// Check if also iframes 'src' are enabled to be translated
					if (! empty($settings['translate_srciframes'])) {
						foreach ($htmlObj->find('iframe[src]') as $iframeNode) {
							$srcValue = ltrim($iframeNode->src, '/');
							
							if ($matchQuotes) {
								$srcValue = str_ireplace('"', "'", $srcValue);
							}
							
							$translatedSrcValue = null;
							foreach ($altTranslationsArray as $originalText => $translatedText) {
								$originalText = normalizeText($originalText);
								$srcValue = normalizeText($srcValue);
								
								$originalText = ltrim($originalText, '/');
								if ($caseInsensitive) {
									if (strcasecmp(trim($originalText), $srcValue) === 0) {
										$translatedSrcValue = $translatedText;
										break;
									}
								} else {
									if (trim($originalText) === $srcValue) {
										$translatedSrcValue = $translatedText;
										break;
									}
								}
							}
							
							if ($translatedSrcValue !== null) {
								$iframeNode->src = esc_attr($translatedSrcValue);
							}
						}
					}

					// Check if also videos 'src' are enabled to be translated
					if (! empty($settings['translate_srcvideos'])) {
						foreach ($htmlObj->find('video[src], video source[src]') as $videoNode) {
							$srcValue = ltrim($videoNode->src, '/');
							
							if ($matchQuotes) {
								$srcValue = str_ireplace('"', "'", $srcValue);
							}
							
							$translatedSrcValue = null;
							foreach ($altTranslationsArray as $originalText => $translatedText) {
								$originalText = normalizeText($originalText);
								$srcValue = normalizeText($srcValue);
								
								$originalText = ltrim($originalText, '/');
								if ($caseInsensitive) {
									if (strcasecmp(trim($originalText), $srcValue) === 0) {
										$translatedSrcValue = $translatedText;
										break;
									}
								} else {
									if (trim($originalText) === $srcValue) {
										$translatedSrcValue = $translatedText;
										break;
									}
								}
							}
							
							if ($translatedSrcValue !== null) {
								$videoNode->src = esc_attr($translatedSrcValue);
							}
						}
					}
				}

				// Translate iframe locale parameter (e.g. Stripe payment forms)
				if (! empty($settings['translate_iframe_locale'])) {
					$currentLangCode = strtolower(explode('-', $currentLanguage)[0]);
					foreach ($htmlObj->find('iframe[src]') as $iframeNode) {
						$src = $iframeNode->src;
						if (strpos($src, 'locale=') !== false) {
							$iframeNode->src = preg_replace('/locale=[a-z]{2}/i', 'locale=' . $currentLangCode, $src);
						}
					}
				}

				// Translate <meta name="description">
				foreach ($htmlObj->find('meta[name=description], meta[name=twitter:description], meta[property=og:description], meta[name=dc.description]') as $metaNode) {
					$contentValue = $metaNode->content;
					
					// DECODIFICA HTML entities PRIMA del confronto
					$contentValue = html_entity_decode($contentValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
					
					if ($matchQuotes) {
						$contentValue = str_ireplace('"', "'", $contentValue);
					}
					
					foreach ($altTranslationsArray as $originalText => $translatedText) {
						$prev = $contentValue;
						if ($caseInsensitive) {
							$contentValue = str_ireplace(trim($originalText), $translatedText, $contentValue);
						} else {
							$contentValue = str_replace(trim($originalText), $translatedText, $contentValue);
						}
						if ($contentValue !== $prev) break;
					}
					
					// RI-ENCODIFICA per l'HTML output (sicurezza)
					$contentValue = htmlspecialchars($contentValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
					
					$metaNode->content = $contentValue;
				}
				
				foreach ($htmlObj->find('meta[property=og:title]') as $metaOgTitleNode) {
					// Find the <title> tag to get the translated title
					$titleNode = $htmlObj->find('title', 0);
					
					if ($titleNode) {
						// Get the translated title text
						$translatedTitle = $titleNode->plaintext;
						
						// Set og:title with the same value as <title>
						$metaOgTitleNode->content = esc_attr(trim($translatedTitle));
					}
				}
				
				// Translate <meta name="twitter:title"> with the same value as <title> tag
				foreach ($htmlObj->find('meta[name=twitter:title]') as $metaTwitterTitleNode) {
					// Find the <title> tag to get the translated title
					$titleNode = $htmlObj->find('title', 0);
					
					if ($titleNode) {
						// Get the translated title text
						$translatedTitle = $titleNode->plaintext;
						
						// Set twitter:title with the same value as <title>
						$metaTwitterTitleNode->content = esc_attr(trim($translatedTitle));
					}
				}

				// Translate <meta name="dc:title"> (Dublin Core - SEOPress) with the same value as <title> tag
				foreach ($htmlObj->find('meta[name=dc.title]') as $metaDcTitleNode) {
					// Find the <title> tag to get the translated title
					$titleNode = $htmlObj->find('title', 0);

					if ($titleNode) {
						// Get the translated title text
						$translatedTitle = $titleNode->plaintext;

						// Set dc:title with the same value as <title>
						$metaDcTitleNode->content = esc_attr(trim($translatedTitle));
					}
				}

				// Translate <meta property="og:url"> to the current translated URL, so themes/SEO
				// plugins that already output og:url with the original-language URL get corrected
				// to point to the actual translated page being served
				foreach ($htmlObj->find('meta[property=og:url]') as $metaOgUrlNode) {
					$metaOgUrlNode->content = home_url($uri);
				}

				if ($bodyElement = $htmlObj->find('body', 0)) {
					$bodyElement->setAttribute('data-gptranslateskip', '1');
					$bodyElement->setAttribute ( 'data-gptranslateoriginalalias', htmlspecialchars($row['pagelink'], ENT_QUOTES, 'UTF-8') );
				}
				
				$modifiedHtml = $htmlObj->save();
				$modifiedHtml = gpt_decode_page_entities($modifiedHtml);

				// RESTORE protected script/style content (if protection was enabled)
				if (!empty($settings['protect_script_style'])) {
					foreach ($protectedScriptsStyles as $placeholder => $originalContent) {
						$modifiedHtml = str_replace($placeholder, $originalContent, $modifiedHtml);
					}
				}
				$html = $modifiedHtml;
			} catch (Exception $e) {
				// Handle exceptions as needed
			}
		} elseif ($settings['serverside_translations_method'] == 'strireplace') {
			// Solution 3: simplest approach, unconditional str_ireplace that could cause unintentional replacements
			try {
				$translationsArray = gpt_sanitize_translation_values($row['translations']);
				$altTranslationsArray = gpt_sanitize_translation_values($row['alt_translations'] ?? '');

				// Do body page translations replacements
				uksort($translationsArray, function ($a, $b) {
					return strlen($b) - strlen($a);
				});
					
				$caseInsensitive = !empty($settings['serverside_translations_caseinsensitive']);
				$matchQuotes = !empty($settings['serverside_translations_matchquotes']);
				
				foreach ($translationsArray as $originalText => $translatedText) {
					$originalText = normalizeText($originalText);
					$html = normalizeText($html);
					
					if ($caseInsensitive) {
						$html = str_ireplace(trim($originalText), $translatedText, $html);
						
						// Check also if both single quotes or double quotes should be checked to replace
						if ($matchQuotes && strpos($originalText, "'") !== false) {
							$originalTextAlt = str_ireplace("'", '"', $originalText);
							$html = str_ireplace(trim($originalTextAlt), $translatedText, $html);
						}
					} else {
						$html = str_replace(trim($originalText), $translatedText, $html);
						
						if ($matchQuotes && strpos($originalText, "'") !== false) {
							$originalTextAlt = str_replace("'", '"', $originalText);
							$html = str_replace(trim($originalTextAlt), $translatedText, $html);
						}
					}
				}
				
				// Check if also images 'alt' are enabled to be translated
				if (!empty($settings['translate_altimages'])) {
					foreach ($altTranslationsArray as $originalAlt => $translatedAlt) {
						if ($matchQuotes) {
							$originalAlt = str_ireplace('"', "'", $originalAlt);
						}
						if ($caseInsensitive) {
							$html = str_ireplace('alt="' . trim($originalAlt) . '"', 'alt="' . esc_attr($translatedAlt) . '"', $html);
							$html = str_ireplace("alt='" . trim($originalAlt) . "'", "alt='" . esc_attr($translatedAlt) . "'", $html);
						} else {
							$html = str_replace('alt="' . trim($originalAlt) . '"', 'alt="' . esc_attr($translatedAlt) . '"', $html);
							$html = str_replace("alt='" . trim($originalAlt) . "'", "alt='" . esc_attr($translatedAlt) . "'", $html);
						}
					}
				}
				
				$html = str_ireplace('<body', '<body data-gptranslateskip="1" data-gptranslateoriginalalias="' . $row['pagelink'] . '"', $html);
					
			} catch (Exception $e) {
				// Handle exceptions as needed
			}
		}

		// Placeholders of the form controls, translated from the stored translations (option, after any of the methods)
		if (!empty($settings['translate_placeholders'])) {
			$html = gpt_apply_placeholder_translations($html, gpt_sanitize_translation_values($row['alt_translations'] ?? ''), !empty($settings['serverside_translations_caseinsensitive']));
		}

		return $html;
	} );
} );
