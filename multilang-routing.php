<?php
/**
 * GPTranslate - Multilang Routing System for WordPress
 * Handles language prefixes in URLs like /it/, /fr/, /en/, etc.
 * and maps them to internal pages, similar to Joomla LanguageFilter plugin.
 */

if (!defined('ABSPATH')) exit;

// Load only in frontend
if (! is_admin ()) {
	$settings = get_option("gptranslate_options");
	
	if ( ! function_exists( 'is_plugin_active' ) ) {
		include_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$polylangActive = is_plugin_active( 'polylang/polylang.php' );
	
	$enabledLanguages = $settings['languages'] ?? [];
	
	// Define supported languages (lowercase)
	$gpt_supported_languages = array_map ( 'strtolower', [ 
			'AF',
			'SQ',
			'AM',
			'AR',
			'HY',
			'AZ',
			'EU',
			'BE',
			'BN',
			'BS',
			'BG',
			'CA',
			'CEB',
			'NY',
			'ZH',
			'CO',
			'HR',
			'CS',
			'DA',
			'NL',
			'EN',
			'EO',
			'ET',
			'TL',
			'FI',
			'FR',
			'FY',
			'GL',
			'KA',
			'DE',
			'EL',
			'GU',
			'HT',
			'HA',
			'HAW',
			'IW',
			'HI',
			'HMN',
			'HU',
			'IS',
			'IG',
			'ID',
			'GA',
			'IT',
			'JA',
			'JW',
			'KN',
			'KK',
			'KM',
			'KO',
			'KU',
			'KY',
			'LO',
			'LA',
			'LV',
			'LT',
			'LB',
			'MK',
			'MG',
			'MS',
			'ML',
			'MT',
			'MI',
			'MR',
			'MN',
			'MY',
			'NE',
			'NO',
			'PS',
			'FA',
			'PL',
			'PT',
			'PA',
			'RO',
			'RU',
			'SM',
			'GD',
			'SR',
			'ST',
			'SN',
			'SD',
			'SI',
			'SK',
			'SL',
			'SO',
			'ES',
			'SU',
			'SW',
			'SV',
			'TG',
			'TA',
			'TE',
			'TH',
			'TR',
			'UK',
			'UR',
			'UZ',
			'VI',
			'CY',
			'XH',
			'YI',
			'YO',
			'ZU',
			'ZT'
	] );

	// iso => custom slug, built once and reused both to remap the full reference list below
	// (still used elsewhere for outbound link rewriting) and to remap the routable subset.
	$gpt_custom_prefix_map = [];
	foreach (explode(',', $settings['custom_url_prefixes'] ?? '') as $mapping) {
		$parts = explode(':', trim($mapping));
		if (count($parts) === 2) {
			$from = strtolower(trim($parts[0]));
			$to   = strtolower(trim($parts[1]));
			if ($from && $to) {
				$gpt_custom_prefix_map[$from] = $to;
			}
		}
	}
	foreach ($gpt_custom_prefix_map as $from => $to) {
		$key = array_search($from, $gpt_supported_languages);
		if ($key !== false) $gpt_supported_languages[$key] = $to;
	}

	// The routable set used for inbound URL matching (language-prefix detection, WP rewrite
	// rules): unlike $gpt_supported_languages above (every language the plugin can ever
	// translate to, used only for rewriting outbound links), this must be restricted to the
	// languages actually enabled on this site. Otherwise WordPress recognizes and serves
	// content under ANY of the ~100 supported prefixes (e.g. /hu/, /ro/, /no/) even when the
	// admin only enabled a subset, returning 200 with duplicate content instead of a 404 -
	// generating "duplicate page, Google chose a different canonical" issues in Search Console.
	$enabledLanguagesLower = array_map('strtolower', $enabledLanguages);
	$sourceLangLower = strtolower($settings['language'] ?? 'en');
	if ($sourceLangLower && !in_array($sourceLangLower, $enabledLanguagesLower, true)) {
		$enabledLanguagesLower[] = $sourceLangLower;
	}
	$gpt_routable_languages = array_map(function ($code) use ($gpt_custom_prefix_map) {
		return $gpt_custom_prefix_map[$code] ?? $code;
	}, $enabledLanguagesLower);
	// Fallback to the full list only if somehow no language is configured, for safety/back-compat
	if (empty($gpt_routable_languages)) {
		$gpt_routable_languages = $gpt_supported_languages;
	}

	/**
	 * GPTranslate - Alias Translation Routing for WordPress
	 * This section augments the language prefix routing by checking translated aliases
	 * and routing them to the original page link.
	 */
	
	add_action('init', function () use ($gpt_routable_languages, $polylangActive, $settings) {
		if (is_admin()) return;

		global $wpdb;

		$subfolder = $settings['subfolder_installation'] ?? 0;
		$rewriteAlias = $settings['rewrite_language_alias'] ?? 0;
		$rewriteUrl = $settings['rewrite_language_url'] ?? 0;
		$originalLang = $settings['language'] ?? 'en';

		if (! $rewriteAlias || ! $rewriteUrl) return;

		$requestUri = urldecode($_SERVER['REQUEST_URI']) ?? '';
		$requestUri = sanitize_text_field(wp_unslash($requestUri));

		// Remove subfolder if present
		if ($subfolder) {
			$homePath = wp_parse_url(home_url(), PHP_URL_PATH) ?? '';
			if ($homePath && strpos($requestUri, $homePath) === 0) {
				$requestUri = substr($requestUri, strlen($homePath));
			}
		}

		// Normalize path
		$rawUri = rtrim(home_url() . $requestUri, '/');
		$rawUriWithSlash = $rawUri . '/';

		// The same URL without its query string: a translated alias is matched with its query string first (a variant of a page with its own
		// translation), then by its path only, so that the parameters of a visit (tracking, filters) do not turn the alias into a 404
		$requestQueryString = '';
		$requestPath = $requestUri;
		if (($requestQueryPos = strpos($requestUri, '?')) !== false) {
			$requestQueryString = substr($requestUri, $requestQueryPos + 1);
			$requestPath = substr($requestUri, 0, $requestQueryPos);
		}
		$rawUriPath = rtrim(home_url() . $requestPath, '/');
		$rawUriPathWithSlash = $rawUriPath . '/';
		// The query string as the browser sent it (encoded), for the redirect and for the rewritten request
		$requestQueryRaw = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_QUERY) : '';

		$uri  = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
		// Only languages actually enabled on this site are recognized as a routable prefix -
		// see $gpt_routable_languages definition above.
		$pattern = '#^/(' . implode ( '|', array_map ( 'preg_quote', $gpt_routable_languages ) ) . ')(/.*)?$#i';
		
		// Optional: remove subfolder if set
		$subfolder_prefix = ''; // To hold subfolder if any
		if ($settings['subfolder_installation']) {
			$uri_parts = explode('/', ltrim($uri, '/'));
			
			// Remove the first part (subfolder name)
			$subfolder_prefix = '/' . array_shift($uri_parts);
			
			// Rebuild URI without subfolder
			$uri_to_match = '/' . implode('/', $uri_parts);
		} else {
			$uri_to_match = $uri;
		}
		
		if (preg_match ( $pattern, $uri_to_match, $matches )) {
			$currentLang = strtolower ( $matches [1] );
		} else {
			return;
		}
			
		// Check translated alias
		$table = $wpdb->prefix . 'gptranslate';
		$query = $wpdb->prepare(
						"SELECT pagelink FROM $table WHERE published = 1 AND languagetranslated = %s AND (
						translated_alias = %s OR translated_alias = %s)",
						$currentLang, $rawUri, $rawUriWithSlash );
		
		$originalPageLink = $wpdb->get_var($query);

		// Not found with the query string: the alias with the query string without the parameters that never identify a page (tracking...), then
		// by its path only
		if (! $originalPageLink && $requestQueryString !== '') {
			$rawUriCleaned = function_exists('gpt_clean_url_to_store') ? rtrim(gpt_clean_url_to_store($rawUri, true), '/') : $rawUriPath;
			foreach (array_unique(array($rawUriCleaned, $rawUriPath)) as $aliasCandidate) {
				$originalPageLink = $wpdb->get_var($wpdb->prepare(
					"SELECT pagelink FROM $table WHERE published = 1 AND languagetranslated = %s AND (
					translated_alias = %s OR translated_alias = %s)",
					$currentLang, $aliasCandidate, $aliasCandidate . '/' ));
				if ($originalPageLink) {
					break;
				}
			}
		}

		if (! $originalPageLink) {
			// The request didn't match a translated alias, so it may be the original-language
			// slug accessed directly under a translated language prefix (e.g. /hu/original-slug
			// instead of /hu/translated-slug). Both would otherwise serve identical content with
			// a 200 OK, causing duplicate indexing, so redirect to the canonical translated alias.
			if (! empty($settings['redirect_alias_to_translated'])) {
				$redirectQuery = $wpdb->prepare(
					"SELECT translated_alias FROM $table WHERE published = 1 AND languagetranslated = %s AND (
					pagelink = %s OR pagelink = %s) AND translated_alias IS NOT NULL AND translated_alias != ''",
					$currentLang, $rawUri, $rawUriWithSlash );

				$translatedAlias = $wpdb->get_var($redirectQuery);
				$redirectKeepsQuery = false;

				// The original slug requested with parameters: its translated alias by the path only, with the same parameters
				if (! $translatedAlias && $requestQueryString !== '') {
					$translatedAlias = $wpdb->get_var($wpdb->prepare(
						"SELECT translated_alias FROM $table WHERE published = 1 AND languagetranslated = %s AND (
						pagelink = %s OR pagelink = %s) AND translated_alias IS NOT NULL AND translated_alias != ''",
						$currentLang, $rawUriPath, $rawUriPathWithSlash ));
					$redirectKeepsQuery = true;
				}

				if ($translatedAlias) {
					if ($redirectKeepsQuery) {
						$translatedAlias .= (strpos($translatedAlias, '?') === false ? '?' : '&') . $requestQueryRaw;
					}
					wp_safe_redirect($translatedAlias, 301);
					exit;
				}
			}
			return;
		}

		// Extract path from URL
		$parsed = wp_parse_url($originalPageLink);
		$originalPath = $parsed['path'] ?? '';
		
		// Remove subfolder prefix again from final path
		if ($subfolder && !empty($homePath) && strpos($originalPath, $homePath) === 0) {
			$originalPath = substr($originalPath, strlen($homePath));
			define('GPTRANSLATE_SUBFOLDER_REPLACED', true);
		}
		
		// Clean path
		$originalPath = preg_replace('#^/?index\.php/?#i', '', $originalPath);
		$originalPath = '/' . ltrim($originalPath, '/');
		
		// Preserve the public URL (as requested by the user) before rewriting to original WP path
		if (empty($GLOBALS['gptranslate_public_request_uri'])) {
			$GLOBALS['gptranslate_public_request_uri'] = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
		}
		
		// Rewrite the request
		$_SERVER['REQUEST_URI'] = $originalPath . ($requestQueryRaw !== '' ? '?' . $requestQueryRaw : '');
	}, 1);
	
	/**
	 * Detect language from URI and rewrite $_SERVER['REQUEST_URI'] accordingly defining a GPTRANSLATE_CURRENT_LANG constant
	 */
	add_action ( 'init', function () use ($gpt_routable_languages, $polylangActive, $settings) {
		if (is_admin()) return;

		$uri  = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
		// Only languages actually enabled on this site are recognized as a routable prefix -
		// see $gpt_routable_languages definition above.
		$pattern = '#^/(' . implode ( '|', array_map ( 'preg_quote', $gpt_routable_languages ) ) . ')(/.*)?$#i';

		// Optional: remove subfolder if set
		$subfolder_prefix = ''; // To hold subfolder if any, avoid double removal
		if ($settings['subfolder_installation'] && !defined('GPTRANSLATE_SUBFOLDER_REPLACED')) {
			$uri_parts = explode('/', ltrim($uri, '/'));
			
			// Remove the first part (subfolder name)
			$subfolder_prefix = '/' . array_shift($uri_parts);
			
			// Rebuild URI without subfolder
			$uri_to_match = '/' . implode('/', $uri_parts);
		} else {
			$uri_to_match = $uri;
		}

		if (preg_match ( $pattern, $uri_to_match, $matches )) {
			$lang = strtolower ( $matches [1] );
			$new_uri = isset ( $matches [2] ) ? $matches [2] : '/';
			if ($settings ['rewrite_language_url'] == 1 && !$polylangActive) {
				// Preserve the public URL as requested by the browser before stripping the language prefix.
				// Covers the case where the alias-lookup hook (priority 1) found no matching translated_alias
				// and returned early without capturing it, which otherwise makes canonical/hreflang fall back
				// incorrectly to the default language URL.
				if (empty($GLOBALS['gptranslate_public_request_uri'])) {
					$GLOBALS['gptranslate_public_request_uri'] = $uri;
				}
				$_SERVER ['REQUEST_URI'] = $subfolder_prefix . $new_uri;
			}

			if (! defined ( 'GPTRANSLATE_CURRENT_LANG' )) {
				define ( 'GPTRANSLATE_CURRENT_LANG', $lang );
			}
		}
	}, 2);

	/**
	 * Pages excluded from translation by the "Exclude links from rewriting" patterns are only served in the original language: no server
	 * side or client side translation, no hreflang tags, and /fr/excluded-page/ is redirected to /excluded-page/. The path matched is the
	 * one without the language code (already stripped at priority 2), with the query string, as for the links. The home page is never excluded
	 */
	add_action('init', function () use ($settings, $polylangActive) {
		if (is_admin() || $polylangActive || empty($settings['rewrite_language_url'])) return;
		$exclusions = trim((string) ($settings['rewrite_page_links_exclusions'] ?? ''));
		if ($exclusions === '') return;

		$uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
		$homePath = rtrim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');
		// The request path without the subfolder of the installation (the alias lookup may already have removed it)
		$restUri = ($homePath !== '' && strpos($uri, $homePath . '/') === 0) ? substr($uri, strlen($homePath)) : $uri;
		$parts = explode('?', $restUri, 2);
		$restPath = '/' . ltrim($parts[0], '/');
		if (trim($restPath, '/') === '' || $restPath === '/index.php') return;
		$suffix = isset($parts[1]) && $parts[1] !== '' ? '?' . $parts[1] : '';

		if (!gptranslate_should_exclude_link($restPath . $suffix, $exclusions) && !gptranslate_should_exclude_link(rtrim($restPath, '/') . '/' . $suffix, $exclusions)) return;

		$GLOBALS['gptranslate_page_excluded'] = true;

		// A language code other than the original one: back to the same page without it
		$originalLang = strtolower((string) ($settings['language'] ?? 'en'));
		$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
		if (defined('GPTRANSLATE_CURRENT_LANG') && strtolower(GPTRANSLATE_CURRENT_LANG) !== $originalLang && in_array($method, ['GET', 'HEAD'], true)) {
			wp_safe_redirect($homePath . $restPath . $suffix, 301);
			exit;
		}
	}, 3);

	/**
	 * Replace and manage the lang attribute of the html tag
	 */
	add_filter ( 'language_attributes', function ($output) use ($settings, $polylangActive) {
		if (! defined ( 'GPTRANSLATE_CURRENT_LANG' ) || (!$settings['set_html_lang'] && !$settings ['rewrite_language_url']) || $polylangActive)
			return $output;
		
		$altflags_array = get_option ( 'gptranslate_options' ) ['alt_flags'] ?? [ ];

		$lang_map = [ 
				// Variazioni per EN
				'en' => (in_array ( 'usa', $altflags_array ) || in_array ( 'canada', $altflags_array )) ? 'en-US' : 'en-GB',

				// Variazioni per FR
				'fr' => in_array ( 'quebec', $altflags_array ) ? 'fr-CA' : 'fr-FR',

				// Variazioni per PT
				'pt' => in_array ( 'brazil', $altflags_array ) ? 'pt-BR' : 'pt-PT',

				// Variazioni per ES
				'es' => in_array ( 'mexico', $altflags_array ) ? 'es-MX' : (in_array ( 'argentina', $altflags_array ) ? 'es-AR' : (in_array ( 'colombia', $altflags_array ) ? 'es-CO' : 'es-ES')),

				// Tutte le altre senza variazioni
				'af' => 'af-ZA',
				'sq' => 'sq-AL',
				'am' => 'am-ET',
				'ar' => 'ar-SA',
				'hy' => 'hy-AM',
				'az' => 'az-AZ',
				'eu' => 'eu-ES',
				'be' => 'be-BY',
				'bn' => 'bn-BD',
				'bs' => 'bs-BA',
				'bg' => 'bg-BG',
				'ca' => 'ca-ES',
				'ceb' => 'ceb-PH',
				'ny' => 'ny-MW',
				'zh' => 'zh-CN',
				'zt' => 'zh-TW',
				'co' => 'co-FR',
				'hr' => 'hr-HR',
				'cs' => 'cs-CZ',
				'da' => 'da-DK',
				'nl' => 'nl-NL',
				'eo' => 'eo-EO',
				'et' => 'et-EE',
				'tl' => 'tl-PH',
				'fi' => 'fi-FI',
				'fy' => 'fy-NL',
				'gl' => 'gl-ES',
				'ka' => 'ka-GE',
				'de' => 'de-DE',
				'el' => 'el-GR',
				'gu' => 'gu-IN',
				'ht' => 'ht-HT',
				'ha' => 'ha-NG',
				'haw' => 'haw-US',
				'iw' => 'iw-IL',
				'hi' => 'hi-IN',
				'hmn' => 'hmn-US',
				'hu' => 'hu-HU',
				'is' => 'is-IS',
				'ig' => 'ig-NG',
				'id' => 'id-ID',
				'ga' => 'ga-IE',
				'it' => 'it-IT',
				'ja' => 'ja-JP',
				'jw' => 'jw-ID',
				'kn' => 'kn-IN',
				'kk' => 'kk-KZ',
				'km' => 'km-KH',
				'ko' => 'ko-KR',
				'ku' => 'ku-TR',
				'ky' => 'ky-KG',
				'lo' => 'lo-LA',
				'la' => 'la-VA',
				'lv' => 'lv-LV',
				'lt' => 'lt-LT',
				'lb' => 'lb-LU',
				'mk' => 'mk-MK',
				'mg' => 'mg-MG',
				'ms' => 'ms-MY',
				'ml' => 'ml-IN',
				'mt' => 'mt-MT',
				'mi' => 'mi-NZ',
				'mr' => 'mr-IN',
				'mn' => 'mn-MN',
				'my' => 'my-MM',
				'ne' => 'ne-NP',
				'no' => 'no-NO',
				'ps' => 'ps-AF',
				'fa' => 'fa-IR',
				'pl' => 'pl-PL',
				'pa' => 'pa-IN',
				'ro' => 'ro-RO',
				'ru' => 'ru-RU',
				'sm' => 'sm-WS',
				'gd' => 'gd-GB',
				'sr' => 'sr-RS',
				'st' => 'st-LS',
				'sn' => 'sn-ZW',
				'sd' => 'sd-PK',
				'si' => 'si-LK',
				'sk' => 'sk-SK',
				'sl' => 'sl-SI',
				'so' => 'so-SO',
				'su' => 'su-ID',
				'sw' => 'sw-TZ',
				'sv' => 'sv-SE',
				'tg' => 'tg-TJ',
				'ta' => 'ta-IN',
				'te' => 'te-IN',
				'th' => 'th-TH',
				'tr' => 'tr-TR',
				'uk' => 'uk-UA',
				'ur' => 'ur-PK',
				'uz' => 'uz-UZ',
				'vi' => 'vi-VN',
				'cy' => 'cy-GB',
				'xh' => 'xh-ZA',
				'yi' => 'yi-US',
				'yo' => 'yo-NG',
				'zu' => 'zu-ZA'
		];

		$gpt_lang = strtolower ( GPTRANSLATE_CURRENT_LANG );
		$full_lang = $lang_map [$gpt_lang] ?? $gpt_lang;

		$output = 'lang="' . esc_attr ( $full_lang ) . '"';

		// --- RTL support: set WP_Locale direction dynamically ---
		global $wp_locale;
		$rtl_languages = array("ar", "fa", "iw", "ps", "sd", "ur", "yi"); // Arabic, Hebrew, Persian, Urdu
		if ( (int)$settings['auto_set_language_direction'] && in_array( $gpt_lang, $rtl_languages, true ) ) {
			$wp_locale->text_direction = 'rtl';
			// ensure HTML dir="rtl"
			if ( strpos( $output, 'dir=' ) === false ) {
				$output .= ' dir="rtl"';
			} else {
				$output = preg_replace( '/dir="ltr"/', 'dir="rtl"', $output );
			}
			return $output;
		}
		
		return $output;
	} );

	/**
	 * Replace og:locale meta tag to match current language
	 */
	add_filter('wpseo_og_locale', function($locale) use ($settings, $polylangActive) {
		if (!defined('GPTRANSLATE_CURRENT_LANG') || (!$settings['set_html_lang'] && !$settings['rewrite_language_url']) || $polylangActive) {
			return $locale;
		}
		
		$altflags_array = get_option('gptranslate_options')['alt_flags'] ?? [];
		
		$lang_map = [
				'en' => (in_array('usa', $altflags_array) || in_array('canada', $altflags_array)) ? 'en-US' : 'en-GB',
				'fr' => in_array('quebec', $altflags_array) ? 'fr-CA' : 'fr-FR',
				'pt' => in_array('brazil', $altflags_array) ? 'pt-BR' : 'pt-PT',
				'es' => in_array('mexico', $altflags_array) ? 'es-MX' : (in_array('argentina', $altflags_array) ? 'es-AR' : (in_array('colombia', $altflags_array) ? 'es-CO' : 'es-ES')),
				'af' => 'af-ZA', 'sq' => 'sq-AL', 'am' => 'am-ET', 'ar' => 'ar-SA', 'hy' => 'hy-AM',
				'az' => 'az-AZ', 'eu' => 'eu-ES', 'be' => 'be-BY', 'bn' => 'bn-BD', 'bs' => 'bs-BA',
				'bg' => 'bg-BG', 'ca' => 'ca-ES', 'ceb' => 'ceb-PH', 'ny' => 'ny-MW', 'zh' => 'zh-CN',
				'zt' => 'zh-TW', 'co' => 'co-FR', 'hr' => 'hr-HR', 'cs' => 'cs-CZ', 'da' => 'da-DK',
				'nl' => 'nl-NL', 'eo' => 'eo-EO', 'et' => 'et-EE', 'tl' => 'tl-PH', 'fi' => 'fi-FI',
				'fy' => 'fy-NL', 'gl' => 'gl-ES', 'ka' => 'ka-GE', 'de' => 'de-DE', 'el' => 'el-GR',
				'gu' => 'gu-IN', 'ht' => 'ht-HT', 'ha' => 'ha-NG', 'haw' => 'haw-US', 'iw' => 'iw-IL',
				'hi' => 'hi-IN', 'hmn' => 'hmn-US', 'hu' => 'hu-HU', 'is' => 'is-IS', 'ig' => 'ig-NG',
				'id' => 'id-ID', 'ga' => 'ga-IE', 'it' => 'it-IT', 'ja' => 'ja-JP', 'jw' => 'jw-ID',
				'kn' => 'kn-IN', 'kk' => 'kk-KZ', 'km' => 'km-KH', 'ko' => 'ko-KR', 'ku' => 'ku-TR',
				'ky' => 'ky-KG', 'lo' => 'lo-LA', 'la' => 'la-VA', 'lv' => 'lv-LV', 'lt' => 'lt-LT',
				'lb' => 'lb-LU', 'mk' => 'mk-MK', 'mg' => 'mg-MG', 'ms' => 'ms-MY', 'ml' => 'ml-IN',
				'mt' => 'mt-MT', 'mi' => 'mi-NZ', 'mr' => 'mr-IN', 'mn' => 'mn-MN', 'my' => 'my-MM',
				'ne' => 'ne-NP', 'no' => 'no-NO', 'ps' => 'ps-AF', 'fa' => 'fa-IR', 'pl' => 'pl-PL',
				'pa' => 'pa-IN', 'ro' => 'ro-RO', 'ru' => 'ru-RU', 'sm' => 'sm-WS', 'gd' => 'gd-GB',
				'sr' => 'sr-RS', 'st' => 'st-LS', 'sn' => 'sn-ZW', 'sd' => 'sd-PK', 'si' => 'si-LK',
				'sk' => 'sk-SK', 'sl' => 'sl-SI', 'so' => 'so-SO', 'su' => 'su-ID', 'sw' => 'sw-TZ',
				'sv' => 'sv-SE', 'tg' => 'tg-TJ', 'ta' => 'ta-IN', 'te' => 'te-IN', 'th' => 'th-TH',
				'tr' => 'tr-TR', 'uk' => 'uk-UA', 'ur' => 'ur-PK', 'uz' => 'uz-UZ', 'vi' => 'vi-VN',
				'cy' => 'cy-GB', 'xh' => 'xh-ZA', 'yi' => 'yi-US', 'yo' => 'yo-NG', 'zu' => 'zu-ZA'
		];
		
		$gpt_lang = strtolower(GPTRANSLATE_CURRENT_LANG);
		$full_lang = $lang_map[$gpt_lang] ?? $gpt_lang;
		
		// Convert format from xx-YY to xx_YY for og:locale (underscore instead of dash)
		return str_replace('-', '_', $full_lang);
	}, 99);
		
	// Support for RankMath SEO
	add_filter('rank_math/opengraph/locale', function($locale) use ($settings, $polylangActive) {
		if (!defined('GPTRANSLATE_CURRENT_LANG') || (!$settings['set_html_lang'] && !$settings['rewrite_language_url']) || $polylangActive) {
			return $locale;
		}
		
		$altflags_array = get_option('gptranslate_options')['alt_flags'] ?? [];
		
		$lang_map = [
				'en' => (in_array('usa', $altflags_array) || in_array('canada', $altflags_array)) ? 'en-US' : 'en-GB',
				'fr' => in_array('quebec', $altflags_array) ? 'fr-CA' : 'fr-FR',
				'pt' => in_array('brazil', $altflags_array) ? 'pt-BR' : 'pt-PT',
				'es' => in_array('mexico', $altflags_array) ? 'es-MX' : (in_array('argentina', $altflags_array) ? 'es-AR' : (in_array('colombia', $altflags_array) ? 'es-CO' : 'es-ES')),
				'af' => 'af-ZA', 'sq' => 'sq-AL', 'am' => 'am-ET', 'ar' => 'ar-SA', 'hy' => 'hy-AM',
				'az' => 'az-AZ', 'eu' => 'eu-ES', 'be' => 'be-BY', 'bn' => 'bn-BD', 'bs' => 'bs-BA',
				'bg' => 'bg-BG', 'ca' => 'ca-ES', 'ceb' => 'ceb-PH', 'ny' => 'ny-MW', 'zh' => 'zh-CN',
				'zt' => 'zh-TW', 'co' => 'co-FR', 'hr' => 'hr-HR', 'cs' => 'cs-CZ', 'da' => 'da-DK',
				'nl' => 'nl-NL', 'eo' => 'eo-EO', 'et' => 'et-EE', 'tl' => 'tl-PH', 'fi' => 'fi-FI',
				'fy' => 'fy-NL', 'gl' => 'gl-ES', 'ka' => 'ka-GE', 'de' => 'de-DE', 'el' => 'el-GR',
				'gu' => 'gu-IN', 'ht' => 'ht-HT', 'ha' => 'ha-NG', 'haw' => 'haw-US', 'iw' => 'iw-IL',
				'hi' => 'hi-IN', 'hmn' => 'hmn-US', 'hu' => 'hu-HU', 'is' => 'is-IS', 'ig' => 'ig-NG',
				'id' => 'id-ID', 'ga' => 'ga-IE', 'it' => 'it-IT', 'ja' => 'ja-JP', 'jw' => 'jw-ID',
				'kn' => 'kn-IN', 'kk' => 'kk-KZ', 'km' => 'km-KH', 'ko' => 'ko-KR', 'ku' => 'ku-TR',
				'ky' => 'ky-KG', 'lo' => 'lo-LA', 'la' => 'la-VA', 'lv' => 'lv-LV', 'lt' => 'lt-LT',
				'lb' => 'lb-LU', 'mk' => 'mk-MK', 'mg' => 'mg-MG', 'ms' => 'ms-MY', 'ml' => 'ml-IN',
				'mt' => 'mt-MT', 'mi' => 'mi-NZ', 'mr' => 'mr-IN', 'mn' => 'mn-MN', 'my' => 'my-MM',
				'ne' => 'ne-NP', 'no' => 'no-NO', 'ps' => 'ps-AF', 'fa' => 'fa-IR', 'pl' => 'pl-PL',
				'pa' => 'pa-IN', 'ro' => 'ro-RO', 'ru' => 'ru-RU', 'sm' => 'sm-WS', 'gd' => 'gd-GB',
				'sr' => 'sr-RS', 'st' => 'st-LS', 'sn' => 'sn-ZW', 'sd' => 'sd-PK', 'si' => 'si-LK',
				'sk' => 'sk-SK', 'sl' => 'sl-SI', 'so' => 'so-SO', 'su' => 'su-ID', 'sw' => 'sw-TZ',
				'sv' => 'sv-SE', 'tg' => 'tg-TJ', 'ta' => 'ta-IN', 'te' => 'te-IN', 'th' => 'th-TH',
				'tr' => 'tr-TR', 'uk' => 'uk-UA', 'ur' => 'ur-PK', 'uz' => 'uz-UZ', 'vi' => 'vi-VN',
				'cy' => 'cy-GB', 'xh' => 'xh-ZA', 'yi' => 'yi-US', 'yo' => 'yo-NG', 'zu' => 'zu-ZA'
		];
		
		$gpt_lang = strtolower(GPTRANSLATE_CURRENT_LANG);
		$full_lang = $lang_map[$gpt_lang] ?? $gpt_lang;
		
		// Convert format from xx-YY to xx_YY for og:locale
		return str_replace('-', '_', $full_lang);
	}, 99);

	/**
	 * URL of the current page in each language (the original language and the enabled ones), as advertised by the hreflang tags:
	 * the translated alias when a published translation exists, otherwise the URL with the language code.
	 * Computed once per request, in the order of the enabled languages
	 *
	 * @param array $settings GPTranslate options
	 * @param array $enabledLanguages
	 * @return array Language code => URL
	 */
	function gpt_get_alternate_language_urls($settings, $enabledLanguages) {
		static $urls = null;
		if ($urls !== null) {
			return $urls;
		}
		$urls = array();

		// Error pages (404, 500, ...) have no URLs in the other languages
		if (is_404() || (function_exists('http_response_code') && (int) http_response_code() >= 400)) {
			return $urls;
		}

		global $wpdb;
		
		// Se GPTRANSLATE_CURRENT_LANG non e' definita, usa la lingua originale
		// Questo succede quando omit_prefix_original_language e' attivo e visiti /sample-page/ senza /en/
		if (!defined('GPTRANSLATE_CURRENT_LANG')) {
			$current_lang = $settings['language']; // Usa lingua originale come fallback
		} else {
			$current_lang = GPTRANSLATE_CURRENT_LANG;
		}
		
		$original_lang = $settings['language']; // x-default language
		$omit_prefix = !empty($settings['omit_prefix_original_language']); // Check if prefix should be omitted
		$request_uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
		$request_path = sanitize_text_field(wp_unslash($request_uri));

		// Remove query string
		$request_path = strtok($request_path, '?');

		// Optional subfolder cleanup
		if (!empty($settings['subfolder_installation'])) {
			$home_path = wp_parse_url(home_url(), PHP_URL_PATH) ?? '';
			if ($home_path && strpos($request_path, $home_path) === 0) {
				$request_path = substr($request_path, strlen($home_path));
			}
		}

		// Build current full URL
		$site_url = home_url();
		$current_full_url = rtrim($site_url, '/') . $request_path;
		
		// Normalize URL with trailing slash
		$current_full_url_normalized = gpt_trailingslashit_url($current_full_url);
		
		// STEP 1: Determina URL originale (senza slug lingua)
		$original_url_no_lang = null;
		
		if ($current_lang === $original_lang && $omit_prefix) {
			// Siamo sulla lingua originale e prefix omesso
			$original_url_no_lang = $current_full_url_normalized;
		} else {
			// Rimuovi lo slug lingua dall'URL corrente per ottenere URL base
			$current_path_no_lang = preg_replace('#^/' . preg_quote($current_lang, '#') . '(/|$)#', '/', $request_path);
			$original_url_no_lang = gpt_trailingslashit_url(rtrim($site_url, '/') . $current_path_no_lang);
		}
		
		$table_name = $wpdb->prefix . 'gptranslate';

		foreach ($enabledLanguages as $lang) {
			$hreflang_url = null;
			
			if ($lang === $original_lang) {
				// Lingua originale
				if ($omit_prefix) {
					// Prefix omesso: URL senza slug lingua
					$hreflang_url = $original_url_no_lang;
				} else {
					// Prefix NON omesso: URL con slug lingua
					$original_path_only = parse_url($original_url_no_lang, PHP_URL_PATH);
					
					// Remove subfolder from path if needed
					if (!empty($settings['subfolder_installation'])) {
						$home_path = wp_parse_url(home_url(), PHP_URL_PATH) ?? '';
						if ($home_path && strpos($original_path_only, $home_path) === 0) {
							$original_path_only = substr($original_path_only, strlen($home_path));
						}
					}
					
					$pagelink_with_lang = rtrim($site_url, '/') . '/' . $lang . rtrim($original_path_only, '/') . '/';
					
					// Prepare decoded version for URL matching
					$pagelink_decoded = urldecode($pagelink_with_lang);
					
					// Query per trovare translated_alias con varianti (con/senza trailing slash + encoded/decoded)
					$result = $wpdb->get_row($wpdb->prepare(
						"SELECT translated_alias FROM {$table_name}
				         WHERE (pagelink = %s OR pagelink = %s OR pagelink = %s OR pagelink = %s)
				         AND languageoriginal = %s
				         AND languagetranslated = %s
				         AND published = 1
				         LIMIT 1",
				         rtrim($pagelink_with_lang, '/'),           // senza trailing slash (encoded)
				         rtrim($pagelink_with_lang, '/') . '/',     // con trailing slash (encoded)
				         rtrim($pagelink_decoded, '/'),             // senza trailing slash (decoded)
				         rtrim($pagelink_decoded, '/') . '/',       // con trailing slash (decoded)
				         $original_lang,
				         $lang
					));
					
					if ($result && !empty($result->translated_alias)) {
						// Usa translated_alias dal DB
						$hreflang_url = $result->translated_alias;
					} else {
						// Fallback: usa pagelink con slug lingua
						$hreflang_url = $pagelink_with_lang;
					}
				}
			} else {
				// Lingue tradotte
				// Costruisci pagelink con slug lingua per la query
				$original_path_only = parse_url($original_url_no_lang, PHP_URL_PATH);
				
				// Remove subfolder from path if needed
				if (!empty($settings['subfolder_installation'])) {
					$home_path = wp_parse_url(home_url(), PHP_URL_PATH) ?? '';
					if ($home_path && strpos($original_path_only, $home_path) === 0) {
						$original_path_only = substr($original_path_only, strlen($home_path));
					}
				}
				
				$pagelink_with_lang = rtrim($site_url, '/') . '/' . $lang . rtrim($original_path_only, '/') . '/';
				
				// Prepare decoded version for URL matching
				$pagelink_decoded = urldecode($pagelink_with_lang);
				
				// Query per trovare translated_alias con varianti (con/senza trailing slash + encoded/decoded)
				$result = $wpdb->get_row($wpdb->prepare(
						"SELECT translated_alias FROM {$table_name}
						 WHERE (pagelink = %s OR pagelink = %s OR pagelink = %s OR pagelink = %s)
						 AND languageoriginal = %s
						 AND languagetranslated = %s
						 AND published = 1
						 LIMIT 1",
						 rtrim($pagelink_with_lang, '/'),           // senza trailing slash (encoded)
						 rtrim($pagelink_with_lang, '/') . '/',     // con trailing slash (encoded)
						 rtrim($pagelink_decoded, '/'),             // senza trailing slash (decoded)
						 rtrim($pagelink_decoded, '/') . '/',       // con trailing slash (decoded)
						 $original_lang,
						 $lang
				));
				
				if ($result && !empty($result->translated_alias)) {
					// Usa translated_alias dal DB
					$hreflang_url = $result->translated_alias;
				} else {
					// Fallback: usa pagelink con slug lingua
					$hreflang_url = $pagelink_with_lang;
				}
			}
			$urls[$lang] = $hreflang_url;
		}

		// Optional: the query string of the page, without the ignored parameters, in the URLs of the other languages (hreflang and
		// links of the switcher). Only for pages that are indexable pages of their own, see the description of the option
		if (!empty($settings['hreflang_keep_query']) && empty($settings['serverside_translations_ignore_querystring']) && empty($settings['ignore_querystring']) && function_exists('gpt_clean_url_to_store')) {
			$request_query = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_QUERY) : '';
			if ($request_query !== '') {
				foreach ($urls as $lang => $alternate_url) {
					if ($alternate_url && strpos($alternate_url, '?') === false) {
						$urls[$lang] = gpt_clean_url_to_store($alternate_url . '?' . $request_query, true);
					}
				}
			}
		}

		return $urls;
	}

	/**
	 * Inject alternate hreflang links in <head>
	 */
	add_action('wp_head', function () use ($enabledLanguages, $polylangActive, $settings) {
		if (!$settings['add_alternate'] || $polylangActive) {
			return;
		}
		
		// Error pages (404, 500, ...) are not indexable: no hreflang/canonical pointing to URLs that do not exist
		if (is_404() || (function_exists('http_response_code') && (int) http_response_code() >= 400)) {
			return;
		}

		// Pages excluded from translation exist in the original language only
		if (!empty($GLOBALS['gptranslate_page_excluded'])) {
			return;
		}

		$original_lang = $settings['language']; // x-default language

		$altflags_array = get_option('gptranslate_options')['alt_flags'] ?? [];
		$altflags_array = is_array($altflags_array) ? array_map('strtolower', $altflags_array) : [];
		$emitted_localized_hreflangs = [];
		$get_localized_hreflang = static function($lang) use ($altflags_array) {
			$lang = strtolower((string) $lang);
			if ($lang === 'en') {
				if (in_array('usa', $altflags_array, true)) return 'en-US';
				if (in_array('canada', $altflags_array, true)) return 'en-CA';
				if (in_array('ireland', $altflags_array, true)) return 'en-IE';
			} elseif ($lang === 'pt') {
				if (in_array('brazil', $altflags_array, true)) return 'pt-BR';
			} elseif ($lang === 'es') {
				if (in_array('mexico', $altflags_array, true)) return 'es-MX';
				if (in_array('argentina', $altflags_array, true)) return 'es-AR';
				if (in_array('colombia', $altflags_array, true)) return 'es-CO';
			} elseif ($lang === 'fr') {
				if (in_array('quebec', $altflags_array, true)) return 'fr-CA';
			} elseif ($lang === 'de') {
				if (in_array('austria', $altflags_array, true)) return 'de-AT';
			} elseif ($lang === 'zh') {
				if (in_array('taiwan', $altflags_array, true)) return 'zh-TW';
				if (in_array('hongkong', $altflags_array, true)) return 'zh-HK';
			} elseif ($lang === 'zt') {
				if (in_array('hongkong', $altflags_array, true)) return 'zh-HK';
				if (in_array('taiwan', $altflags_array, true)) return 'zh-TW';
			}

			return null;
		};
		
		$alternate_urls = gpt_get_alternate_language_urls($settings, $enabledLanguages);

		// x-default = lingua originale, per primo
		if (isset($alternate_urls[$original_lang])) {
			echo '<link rel="alternate" hreflang="x-default" data-gpthreflang="1" href="' . esc_url($alternate_urls[$original_lang]) . "\" />\n";
		}

		foreach ($alternate_urls as $lang => $hreflang_url) {
			// Output hreflang - map internal codes to valid BCP47 (zt = Traditional Chinese = zh-Hant per Google hreflang spec)
			$hreflang_bcp47_map = [ 'zt' => 'zh-Hant' ];
			$hreflang_code = $hreflang_bcp47_map[ $lang ] ?? $lang;
			echo '<link rel="alternate" hreflang="' . esc_attr($hreflang_code) . '" href="' . esc_url($hreflang_url) . "\" />\n";
			
			// If alternative flags are configured for this language, also emit the localized hreflang
			// (e.g. es + es-MX, en + en-US) using the same translated URL.
			$localized_hreflang = $get_localized_hreflang($lang);
			if (!empty($localized_hreflang) && strcasecmp($localized_hreflang, $hreflang_code) !== 0) {
				$localized_hreflang_key = strtolower($localized_hreflang);
				if (!isset($emitted_localized_hreflangs[$localized_hreflang_key])) {
					echo '<link rel="alternate" hreflang="' . esc_attr($localized_hreflang) . '" href="' . esc_url($hreflang_url) . "\" />\n";
					$emitted_localized_hreflangs[$localized_hreflang_key] = true;
				}
			}
		}
	});

	/**
	 * Handle the multilanguage URLs
	 */
	if ($settings ['rewrite_language_url'] == 1 && !$polylangActive) {
		// Prevent WP to redirect
		add_filter ( 'redirect_canonical', function ($redirect_url, $requested_url) use ($gpt_supported_languages) {
			if (defined ( 'GPTRANSLATE_CURRENT_LANG' )) {
				return false;
			}
		}, 10, 2 );

		/**
		 * Add rewrite rules to allow /lang/ URLs
		 */
		add_filter ( 'rewrite_rules_array', function ($rules) use ($gpt_routable_languages) {
			// Only enabled languages get a rewrite rule - registering one for every language
			// the plugin can theoretically translate to (the full $gpt_supported_languages list)
			// is what let WordPress resolve /hu/, /ro/, /no/, etc. as real pages even when those
			// languages were never enabled, serving 200 duplicate content instead of a 404.
			$new_rules = [ ];
			foreach ( $gpt_routable_languages as $lang ) {
				$new_rules ["{$lang}/(.*)$"] = 'index.php?pagename=$matches[1]&gptlang=' . $lang;
				$new_rules ["{$lang}$"] = 'index.php?gptlang=' . $lang;
			}
			return $new_rules + $rules;
		} );

		/**
		 * Redirect URLs without language prefix to default language
		 */
		add_action ( 'template_redirect', function () use ($gpt_supported_languages, $settings) {
			$defaultOriginalLanguage = get_option ( 'gptranslate_options' ) ['language'] ?? 'en';

			$default_lang = $defaultOriginalLanguage;
			$uri  = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';

			// Exceptions and management for subfolder installations
			if($settings['subfolder_installation']) {
				// Explode URI into parts
				$uri_parts = explode('/', ltrim($uri, '/'));
				
				// Remove the first part (subfolder)
				array_shift($uri_parts);
				
				// Rebuild the URI
				$uri = '/' . implode('/', $uri_parts);
			}

			// Skip static assets and admin/API routes
			if (preg_match ( '#\.(ico|png|jpe?g|gif|svg|css|js|woff2?|ttf|eot|mp4|webm)$#i', $uri ) || strpos ( $uri, '/wp-' ) === 0 || strpos ( $uri, '/wp-json/' ) === 0) {
				return;
			}

			// If a language has already been detected and defined, skip redirect
			if (defined ( 'GPTRANSLATE_CURRENT_LANG' )) {
				return;
			}

			// Skip the default language if enabled
			if(isset($settings ['omit_prefix_original_language']) && $settings ['omit_prefix_original_language'] == 1) {
				return;
			}

			// No PHP session here: it would send a cookie and no-cache headers on every public page, so that the page caches (LiteSpeed Cache and
			// others) could not store them. The redirect depends only on the requested URL; the guards against a redirect loop are stateless

			// The URL already has the prefix of the default language (e.g. a prefix that is not routable): redirecting would only add it again
			if (preg_match ( '#^/' . preg_quote ( $default_lang, '#' ) . '(/|\?|$)#i', $uri )) {
				return;
			}

			// Redirect to default language
			$redirectTarget = home_url ( "/{$default_lang}{$uri}" );

			// The target is the URL requested: no redirect to itself
			$redirectTargetPath = rtrim ( (string) wp_parse_url ( $redirectTarget, PHP_URL_PATH ), '/' );
			$requestedPath = rtrim ( (string) wp_parse_url ( isset ( $_SERVER ['REQUEST_URI'] ) ? wp_unslash ( $_SERVER ['REQUEST_URI'] ) : '', PHP_URL_PATH ), '/' );
			if ($redirectTargetPath === $requestedPath) {
				return;
			}

			wp_redirect ( $redirectTarget, 301 );
			exit ();
		} );

		/**
		 * Add gptlang as a recognized query var
		 */
		add_filter ( 'query_vars', function ($vars) {
			$vars [] = 'gptlang';
			return $vars;
		} );

		/**
		 * Helper function to get current language
		 */
		function gpt_get_current_lang() {
			if (defined ( 'GPTRANSLATE_CURRENT_LANG' ))
				return GPTRANSLATE_CURRENT_LANG;
			$lang = get_query_var ( 'gptlang' );
			return $lang ?: 'en';
		}
		
		/**
		 * Rewrite internal links to include language prefix
		 */
		if ($settings ['rewrite_page_links'] == 1 && !$polylangActive) {
			add_action('template_redirect', function () use ($gpt_supported_languages, $settings) {
				ob_start(function ($html) use ($gpt_supported_languages, $settings) {
					$current_lang = defined('GPTRANSLATE_CURRENT_LANG') ? GPTRANSLATE_CURRENT_LANG : ($settings['language'] ?? 'en');
					
					$site_url = home_url();
					$parsed_site_url = wp_parse_url($site_url);
					$base_path = rtrim($parsed_site_url['path'] ?? '', '');
					$exclusions = $settings['rewrite_page_links_exclusions'] ?? '';
					$page_exclusions = $settings['page_exclusions'] ?? '';

					return preg_replace_callback('#<a\s[^>]*href=["\']([^"\']+)["\']#i', function ($matches) use ($current_lang, $gpt_supported_languages, $parsed_site_url, $base_path, $site_url, $settings, $exclusions, $page_exclusions) {
						// The links to the other languages printed by the module (hidden nav) are never rewritten
						if (strpos($matches[0], 'data-gpt-ssr-link') !== false) {
							return $matches[0];
						}
						$original_url = $matches[1];
						$url = $original_url;

						// Check if link should be excluded from rewriting
						if (gptranslate_should_exclude_link($url, $exclusions, $page_exclusions)) {
							return $matches[0];
						}

						// Skip image links (lightbox etc.)
						$allowed_extensions  = [
								'jpg', 'jpeg', 'png', 'gif', 'webp', 'webm', 'svg', 'mp4', 'mp3',
								'bmp', 'tiff', 'css', 'js', 'pdf', 'zip',
								'rar', 'woff', 'woff2', 'ttf', 'eot', 'ico'
						];
						$lower_url = strtolower(parse_url($url, PHP_URL_PATH) ?: '');
						foreach ($allowed_extensions as $ext) {
							if (str_ends_with($lower_url, '.' . $ext)) {
								return $matches[0];
							}
						}
						
						// Skip external URLs
						if (preg_match('#^https?://#', $url) && strpos($url, $parsed_site_url['host']) === false) {
							return $matches[0];
						}
						
						// Skip admin-related URLs
						if (strpos($url, 'wp-admin') !== false || strpos($url, 'wp-login.php') !== false || strpos($url, 'wp-json') !== false) {
							return $matches[0];
						}
						
						// Skip adding prefix for default language if enabled
						$defaultOriginalLanguage = get_option ( 'gptranslate_options' ) ['language'] ?? 'en';
						if (isset($settings['omit_prefix_original_language']) && $settings['omit_prefix_original_language'] == 1 && $current_lang == $defaultOriginalLanguage) {
							return $matches[0];
						}

						// Convert absolute local URL to relative
						if (strpos($url, $parsed_site_url['scheme'] . '://' . $parsed_site_url['host']) === 0) {
							$url = substr($url, strlen($parsed_site_url['scheme'] . '://' . $parsed_site_url['host']));
							if ($url === '' || $url === false) { $url = '/'; }
						}
						
						// Remove base path if present
						if (!empty($base_path) && strpos($url, $base_path) === 0) {
							$url = substr($url, strlen($base_path));
						}
						
						// Ensure it starts with /
						if (strpos($url, '/') !== 0) {
							return $matches[0]; // ignore non-relative, non-local URLs
						}
						
						// Verifica se lo slug della lingua è presente, e se sì, sostituiscilo con la lingua corrente
						foreach ($gpt_supported_languages as $lang) {
							if (preg_match("#^/{$lang}(/|\$)#i", $url)) {
								// Se la lingua trovata è diversa dalla lingua corrente, sostituire lo slug della lingua
								if ($lang !== $current_lang) {
									// Sostituisci lo slug con la lingua corrente
									$url = preg_replace("#^/{$lang}#", "/{$current_lang}", $url);
								}
								return str_replace($original_url, $url, $matches[0]);
							}
						}
						
						// Build new full absolute URL
						$new_url = rtrim($site_url, '/') . '/' . $current_lang . $url;
						
						return str_replace($original_url, $new_url, $matches[0]);
						
					}, $html);
				});
			}, 15);
		}
	}
	
	/**
	 * Add canonical link tag to the head
	 */
	add_action('wp_head', function() use ($settings) {
		
		// Check if canonical is enabled
		if (empty($settings['add_canonical'])) {
			return;
		}
		
		// Error pages (404, 500, ...) are not indexable: no hreflang/canonical pointing to URLs that do not exist
		if (is_404() || (function_exists('http_response_code') && (int) http_response_code() >= 400)) {
			return;
		}

		// Only apply to HTML pages (not feeds, REST API, etc.)
		if (is_feed() || is_robots() || is_trackback()) {
			return;
		}
		
		// ------------------------------------------------------------------
		// Get CURRENT PUBLIC URL (translated), not the rewritten WP one
		// ------------------------------------------------------------------
		$pageLink = '';
		
		$publicRequestUri = $GLOBALS['gptranslate_public_request_uri'] ?? '';
		
		if (!empty($publicRequestUri)) {
			
			// Build absolute URL from home_url() origin + original REQUEST_URI
			$homeParts = wp_parse_url(home_url());
			
			$origin  = ($homeParts['scheme'] ?? 'http') . '://' . ($homeParts['host'] ?? '');
			if (!empty($homeParts['port'])) {
				$origin .= ':' . $homeParts['port'];
			}
			
			$pageLink = $origin . $publicRequestUri;
			
			// Canonical should not include query string or fragment
			$parsed = wp_parse_url($pageLink);
			if (!empty($parsed['scheme']) && !empty($parsed['host'])) {
				$rebuilt  = $parsed['scheme'] . '://' . $parsed['host'];
				if (!empty($parsed['port'])) {
					$rebuilt .= ':' . $parsed['port'];
				}
				$rebuilt .= $parsed['path'] ?? '/';
				$pageLink = $rebuilt;
			}
			
			// WordPress-style trailing slash consistency
			if (function_exists('gpt_trailingslashit_url')) {
				$pageLink = gpt_trailingslashit_url($pageLink);
			}
			
		} else {
			// Fallback: costruiamo l'URL con la lingua corrente
			$current_lang = defined('GPTRANSLATE_CURRENT_LANG') ? GPTRANSLATE_CURRENT_LANG : '';
			$default_lang = $settings['language'];
			
			if ((empty($current_lang) || $current_lang === $default_lang) && $settings ['omit_prefix_original_language'] == 1) {
				// Se siamo sulla lingua di default, URL normale
				$pageLink = home_url(add_query_arg(null, null));
			} else {
				// Aggiungiamo il prefisso lingua all'URL corrente
				global $wp;
				$current_path = $wp->request;
				
				// Rimuoviamo eventuali prefissi di lingua già presenti
				$current_path = preg_replace('#^[a-z]{2}/#', '', $current_path);
				
				$pageLink = home_url('/' . $current_lang . '/' . ltrim($current_path, '/'));
			}
		}
		
		// Optional urldecode (user setting)
		if (!empty($settings['serverside_translations_urldecode'])) {
			$pageLink = urldecode($pageLink);
		}
		
		// ------------------------------------------------------------------
		// Remove existing canonical tags (Yoast, Rank Math, Core, etc.)
		// ------------------------------------------------------------------
		remove_action('wp_head', 'rel_canonical');
		remove_action('wp_head', 'wp_shortlink_wp_head');
		
		// ------------------------------------------------------------------
		// Remove canonical from Yoast SEO
		// ------------------------------------------------------------------
		if (defined('WPSEO_VERSION')) {
			remove_action('wpseo_head', ['WPSEO_Frontend', 'canonical'], 20);
			// Alternative methods for different Yoast versions
			if (class_exists('WPSEO_Frontend')) {
				$instance = WPSEO_Frontend::get_instance();
				remove_action('wp_head', [$instance, 'canonical'], 20);
			}
		}
		
		// ------------------------------------------------------------------
		// Remove canonical from Rank Math SEO
		// ------------------------------------------------------------------
		if (class_exists('RankMath')) {
			remove_action('rank_math/head', 'rank_math_canonical');
			remove_action('rank_math/head', ['RankMath\Frontend\Head', 'canonical'], 20);
			if (function_exists('rank_math')) {
				remove_action('wp_head', [rank_math()->frontend, 'canonical'], 1);
			}
		}
		
		// ------------------------------------------------------------------
		// Remove canonical from SureRank
		// ------------------------------------------------------------------
		if (class_exists('SureRank\Inc\Frontend\Canonical')) {
			remove_action('surerank_print_meta', [SureRank\Inc\Frontend\Canonical::get_instance(), 'print_canonical_url'], 1);
		}
		
		// ------------------------------------------------------------------
		// Remove canonical from All in One SEO (AIOSEO)
		// ------------------------------------------------------------------
		if (function_exists('aioseo')) {
			remove_action('wp_head', 'aioseo_canonical_tag', 1);
			if (class_exists('AIOSEO\Plugin\Common\Models\Post')) {
				add_filter('aioseo_canonical_url', '__return_false');
			}
		}
		
		// ------------------------------------------------------------------
		// Remove canonical from SEOPress
		// ------------------------------------------------------------------
		if (function_exists('seopress_init')) {
			remove_action('wp_head', 'seopress_canonical', 1);
			add_filter('seopress_titles_canonical', '__return_false');

			// ------------------------------------------------------------------
			// Translate SEOPress title and description for translated pages
			// ------------------------------------------------------------------
			add_filter('seopress_titles_title', function($title) use ($settings) {
				if (!defined('GPTRANSLATE_CURRENT_LANG')) {
					return $title;
				}

				$current_lang = GPTRANSLATE_CURRENT_LANG;
				$default_lang = $settings['language'];

				// Only translate if current language is different from default
				if ($current_lang === $default_lang) {
					return $title;
				}

				global $wpdb;

				// Build the current page URL for translation lookup
				$publicRequestUri = $GLOBALS['gptranslate_public_request_uri'] ?? '';

				if (!empty($publicRequestUri)) {
					$homeParts = wp_parse_url(home_url());
					$origin = ($homeParts['scheme'] ?? 'http') . '://' . ($homeParts['host'] ?? '');
					if (!empty($homeParts['port'])) {
						$origin .= ':' . $homeParts['port'];
					}
					$pageLink = $origin . $publicRequestUri;
				} else {
					global $wp;
					$current_path = $wp->request ?? '';
					$current_path = preg_replace('#^[a-z]{2}/#', '', $current_path);
					$pageLink = home_url('/' . $current_lang . '/' . ltrim($current_path, '/'));
				}

				// Look up translations from GPTranslate DB
				$row = $wpdb->get_row($wpdb->prepare(
					"SELECT translations, alt_translations FROM {$wpdb->prefix}gptranslate WHERE pagelink = %s AND languagetranslated = %s AND published = 1 LIMIT 1",
					rtrim($pageLink, '/'),
					$current_lang
				), ARRAY_A);

				if (!$row) {
					return $title;
				}

				// Merge translations and alt_translations
				$translations = json_decode($row['translations'], true) ?? [];
				$alt_translations = json_decode($row['alt_translations'], true) ?? [];
				$all_translations = array_merge($translations, $alt_translations);

				// Sort by key length (longest first) for better matching
				uksort($all_translations, fn($a, $b) => strlen($b) - strlen($a));

				// Apply translations to title (case-insensitive, partial match)
				$translated_title = $title;
				$case_insensitive = !empty($settings['serverside_translations_caseinsensitive']);

				foreach ($all_translations as $original => $translated) {
					$prev = $translated_title;
					if ($case_insensitive) {
						$translated_title = str_ireplace(trim($original), $translated, $translated_title);
					} else {
						$translated_title = str_replace(trim($original), $translated, $translated_title);
					}
					// Stop after first match (same logic as server-side translation)
					if ($translated_title !== $prev) {
						break;
					}
				}

				return $translated_title;
			});

			// Translate SEOPress meta description
			add_filter('seopress_titles_desc', function($description) use ($settings) {
				if (!defined('GPTRANSLATE_CURRENT_LANG')) {
					return $description;
				}

				$current_lang = GPTRANSLATE_CURRENT_LANG;
				$default_lang = $settings['language'];

				// Only translate if current language is different from default
				if ($current_lang === $default_lang) {
					return $description;
				}

				global $wpdb;

				// Build the current page URL for translation lookup
				$publicRequestUri = $GLOBALS['gptranslate_public_request_uri'] ?? '';

				if (!empty($publicRequestUri)) {
					$homeParts = wp_parse_url(home_url());
					$origin = ($homeParts['scheme'] ?? 'http') . '://' . ($homeParts['host'] ?? '');
					if (!empty($homeParts['port'])) {
						$origin .= ':' . $homeParts['port'];
					}
					$pageLink = $origin . $publicRequestUri;
				} else {
					global $wp;
					$current_path = $wp->request ?? '';
					$current_path = preg_replace('#^[a-z]{2}/#', '', $current_path);
					$pageLink = home_url('/' . $current_lang . '/' . ltrim($current_path, '/'));
				}

				// Look up translations from GPTranslate DB
				$row = $wpdb->get_row($wpdb->prepare(
					"SELECT translations, alt_translations FROM {$wpdb->prefix}gptranslate WHERE pagelink = %s AND languagetranslated = %s AND published = 1 LIMIT 1",
					rtrim($pageLink, '/'),
					$current_lang
				), ARRAY_A);

				if (!$row) {
					return $description;
				}

				// Merge translations and alt_translations
				$translations = json_decode($row['translations'], true) ?? [];
				$alt_translations = json_decode($row['alt_translations'], true) ?? [];
				$all_translations = array_merge($translations, $alt_translations);

				// Sort by key length (longest first) for better matching
				uksort($all_translations, fn($a, $b) => strlen($b) - strlen($a));

				// Apply translations to description (case-insensitive, partial match)
				$translated_desc = $description;
				$case_insensitive = !empty($settings['serverside_translations_caseinsensitive']);

				foreach ($all_translations as $original => $translated) {
					$prev = $translated_desc;
					if ($case_insensitive) {
						$translated_desc = str_ireplace(trim($original), $translated, $translated_desc);
					} else {
						$translated_desc = str_replace(trim($original), $translated, $translated_desc);
					}
					// Stop after first match
					if ($translated_desc !== $prev) {
						break;
					}
				}

				return $translated_desc;
			});
		}

		// ------------------------------------------------------------------
		// Remove canonical from The SEO Framework
		// ------------------------------------------------------------------
		if (function_exists('the_seo_framework')) {
			remove_action('wp_head', [the_seo_framework(), 'canonical_url'], 1);
			add_filter('the_seo_framework_rel_canonical_output', '__return_false');
		}
		
		// ------------------------------------------------------------------
		// Remove canonical from Slim SEO
		// ------------------------------------------------------------------
		if (class_exists('SlimSEO\MetaTags\Canonical')) {
			add_filter('slim_seo_canonical_url', '__return_false');
		}
		
		// ------------------------------------------------------------------
		// Remove canonical from Jetpack
		// ------------------------------------------------------------------
		if (class_exists('Jetpack')) {
			add_filter('jetpack_enable_canonical', '__return_false');
		}
		
		// ------------------------------------------------------------------
		// Remove canonical from WP Meta SEO
		// ------------------------------------------------------------------
		if (class_exists('WpMetaSeo')) {
			add_filter('wpms_canonical_url', '__return_false');
		}
		
		// ------------------------------------------------------------------
		// Generic filter to override any other canonical
		// ------------------------------------------------------------------
		add_filter('get_canonical_url', '__return_false', 999);
		add_filter('wpseo_canonical', '__return_false', 999);
		add_filter('aioseop_canonical_url', '__return_false', 999);
		
		// Store canonical for output buffering (add this line before the echo)
		$GLOBALS['gptranslate_canonical_url'] = $pageLink;
	}, 1);
		
	/**
	 * Final safety layer: use output buffering to remove ALL canonical tags and add only GPTranslate's
	 * This runs early in template_redirect to capture all HTML output
	 * Same robust approach used for og:locale replacement
	 */
	add_action('template_redirect', function() use ($settings) {
		
		if (empty($settings['add_canonical'])) {
			return;
		}
		
		// Skip admin pages
		if (is_admin()) {
			return;
		}
		
		// First layer: attempt to block canonicals via filters (defense in depth)
		// Core
		remove_action('wp_head', 'rel_canonical');
		
		// Yoast SEO
		add_filter('wpseo_canonical', '__return_false');
		
		// Rank Math
		add_filter('rank_math/frontend/canonical', '__return_false');
		
		// All in One SEO
		add_filter('aioseop_canonical_url', '__return_false');
		
		// Second layer: output buffering to ensure clean canonical output
		ob_start(function($html) {
			
			// Only proceed if we have a GPTranslate canonical URL
			if (empty($GLOBALS['gptranslate_canonical_url'])) {
				return $html;
			}
			
			$gptCanonical = $GLOBALS['gptranslate_canonical_url'];
			
			// Step 1: Remove ALL existing canonical tags (from any plugin or WordPress core)
			// This ensures no duplicate or conflicting canonicals
			$html = preg_replace(
				'/<link\s+rel=["\']canonical["\']\s+href=["\'][^"\']*["\']\s*\/?>/i',
				'',
				$html
			);
			
			// Step 2: Add GPTranslate canonical after charset/viewport meta tags for optimal SEO placement
			// Fallback: if no meta tags found, place before closing </head>
			$gptCanonicalTag = '<link rel="canonical" href="' . esc_url($gptCanonical) . '" />' . "\n";
			
			// Try to insert after viewport meta tag (most common modern pattern)
			$html = preg_replace(
				'/(<meta\s+name=["\']viewport["\']\s+content=["\'][^"\']*["\']\s*\/?>)/i',
				'$1' . "\n" . $gptCanonicalTag,
				$html,
				1,
				$count
			);
			
			// If no viewport found, try after charset meta tag
			if ($count === 0) {
				$html = preg_replace(
					'/(<meta\s+charset=["\'][^"\']*["\']\s*\/?>)/i',
					'$1' . "\n" . $gptCanonicalTag,
					$html,
					1,
					$count
				);
			}
			
			// Fallback: if no meta tags found, place before closing </head> tag
			if ($count === 0) {
				$html = preg_replace(
					'/(<\/head>)/i',
					$gptCanonicalTag . '$1',
					$html,
					1
				);
			}
			
			return $html;
		});
			
	}, 1);

	/**
	 * Force replace og:locale in final HTML output via output buffering
	 * This ensures og:locale is correctly replaced even when SEO plugins override it
	 */
	add_action('template_redirect', function() use ($settings, $polylangActive) {
		// Skip if GPTranslate current language is not defined
		if (!defined('GPTRANSLATE_CURRENT_LANG')) {
			return;
		}
		
		// Skip if conditions are not met
		if ((!$settings['set_html_lang'] && !$settings['rewrite_language_url']) || $polylangActive) {
			return;
		}
		
		// Skip admin pages
		if (is_admin()) {
			return;
		}
		
		// Start output buffering to capture and modify HTML
		ob_start(function($html) use ($settings) {
			// Double-check GPTRANSLATE_CURRENT_LANG is still defined
			if (!defined('GPTRANSLATE_CURRENT_LANG')) {
				return $html;
			}
			
			$altflags_array = get_option('gptranslate_options')['alt_flags'] ?? [];
			
			// Same language mapping as language_attributes filter
			$lang_map = [
					'en' => (in_array('usa', $altflags_array) || in_array('canada', $altflags_array)) ? 'en-US' : 'en-GB',
					'fr' => in_array('quebec', $altflags_array) ? 'fr-CA' : 'fr-FR',
					'pt' => in_array('brazil', $altflags_array) ? 'pt-BR' : 'pt-PT',
					'es' => in_array('mexico', $altflags_array) ? 'es-MX' : (in_array('argentina', $altflags_array) ? 'es-AR' : (in_array('colombia', $altflags_array) ? 'es-CO' : 'es-ES')),
					'af' => 'af-ZA', 'sq' => 'sq-AL', 'am' => 'am-ET', 'ar' => 'ar-SA', 'hy' => 'hy-AM',
					'az' => 'az-AZ', 'eu' => 'eu-ES', 'be' => 'be-BY', 'bn' => 'bn-BD', 'bs' => 'bs-BA',
					'bg' => 'bg-BG', 'ca' => 'ca-ES', 'ceb' => 'ceb-PH', 'ny' => 'ny-MW', 'zh' => 'zh-CN',
					'zt' => 'zh-TW', 'co' => 'co-FR', 'hr' => 'hr-HR', 'cs' => 'cs-CZ', 'da' => 'da-DK',
					'nl' => 'nl-NL', 'eo' => 'eo-EO', 'et' => 'et-EE', 'tl' => 'tl-PH', 'fi' => 'fi-FI',
					'fy' => 'fy-NL', 'gl' => 'gl-ES', 'ka' => 'ka-GE', 'de' => 'de-DE', 'el' => 'el-GR',
					'gu' => 'gu-IN', 'ht' => 'ht-HT', 'ha' => 'ha-NG', 'haw' => 'haw-US', 'iw' => 'iw-IL',
					'hi' => 'hi-IN', 'hmn' => 'hmn-US', 'hu' => 'hu-HU', 'is' => 'is-IS', 'ig' => 'ig-NG',
					'id' => 'id-ID', 'ga' => 'ga-IE', 'it' => 'it-IT', 'ja' => 'ja-JP', 'jw' => 'jw-ID',
					'kn' => 'kn-IN', 'kk' => 'kk-KZ', 'km' => 'km-KH', 'ko' => 'ko-KR', 'ku' => 'ku-TR',
					'ky' => 'ky-KG', 'lo' => 'lo-LA', 'la' => 'la-VA', 'lv' => 'lv-LV', 'lt' => 'lt-LT',
					'lb' => 'lb-LU', 'mk' => 'mk-MK', 'mg' => 'mg-MG', 'ms' => 'ms-MY', 'ml' => 'ml-IN',
					'mt' => 'mt-MT', 'mi' => 'mi-NZ', 'mr' => 'mr-IN', 'mn' => 'mn-MN', 'my' => 'my-MM',
					'ne' => 'ne-NP', 'no' => 'no-NO', 'ps' => 'ps-AF', 'fa' => 'fa-IR', 'pl' => 'pl-PL',
					'pa' => 'pa-IN', 'ro' => 'ro-RO', 'ru' => 'ru-RU', 'sm' => 'sm-WS', 'gd' => 'gd-GB',
					'sr' => 'sr-RS', 'st' => 'st-LS', 'sn' => 'sn-ZW', 'sd' => 'sd-PK', 'si' => 'si-LK',
					'sk' => 'sk-SK', 'sl' => 'sl-SI', 'so' => 'so-SO', 'su' => 'su-ID', 'sw' => 'sw-TZ',
					'sv' => 'sv-SE', 'tg' => 'tg-TJ', 'ta' => 'ta-IN', 'te' => 'te-IN', 'th' => 'th-TH',
					'tr' => 'tr-TR', 'uk' => 'uk-UA', 'ur' => 'ur-PK', 'uz' => 'uz-UZ', 'vi' => 'vi-VN',
					'cy' => 'cy-GB', 'xh' => 'xh-ZA', 'yi' => 'yi-US', 'yo' => 'yo-NG', 'zu' => 'zu-ZA'
			];
			
			$gpt_lang = strtolower(GPTRANSLATE_CURRENT_LANG);
			$full_lang = $lang_map[$gpt_lang] ?? $gpt_lang;
			
			// Convert format from xx-YY to xx_YY for og:locale (underscore instead of dash)
			$og_locale = str_replace('-', '_', $full_lang);
			
			// Replace og:locale in HTML (handles various formats)
			$html = preg_replace(
				'/<meta\s+property=["\']og:locale["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
				'<meta property="og:locale" content="' . esc_attr($og_locale) . '" />',
				$html
			);
			
			// Replace dc.language (Dublin Core) with the same locale format as og:locale
			$html = preg_replace(
				'/<meta\s+name=["\']dc\.language["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
				'<meta name="dc.language" content="' . esc_attr($og_locale) . '" />',
				$html
			);

			// Replace og:url with the translated canonical URL (use the same URL as canonical)
			if (!empty($GLOBALS['gptranslate_canonical_url'])) {
				$translatedUrl = $GLOBALS['gptranslate_canonical_url'];
				$html = preg_replace(
					'/<meta\s+property=["\']og:url["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
					'<meta property="og:url" content="' . esc_attr($translatedUrl) . '" />',
					$html
				);
			}
			
			return $html;
		});
	}, 1); // Priority 1 to run early

	require_once __DIR__ . '/includes/class-gptranslate-yoast-integration.php';
	GPTranslate_Yoast_Integration::init($settings);
} // end is_admin check
