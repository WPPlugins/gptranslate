<?php
/**
 * GPTranslate Lightweight AJAX Handler
 *
 * This endpoint bypasses the full WordPress stack for read-only translation queries,
 * drastically reducing response times from ~1-2s to ~50-100ms.
 *
 * Handles: gettranslations, getaliastranslation
 * All write operations remain on the REST API endpoint.
 */

// Security: prevent direct browser access without proper headers
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	http_response_code(405);
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode(['result' => false, 'error' => 'Method not allowed']);
	exit;
}

// CORS headers
header('Content-Type: application/json; charset=utf-8');

// Load minimal WordPress (database + options only, no plugins/themes/hooks)
define('SHORTINIT', true);

// Resolve wp-load.php path dynamically
$wp_load = dirname(__FILE__);
for ($i = 0; $i < 10; $i++) {
	$wp_load = dirname($wp_load);
	if (file_exists($wp_load . '/wp-load.php')) {
		require_once $wp_load . '/wp-load.php';
		break;
	}
}

if (!defined('ABSPATH')) {
	http_response_code(500);
	echo json_encode(['result' => false, 'error' => 'WordPress not found']);
	exit;
}

// SHORTINIT does not load options API, so we query directly
global $wpdb;

// Validate API key
$headers = function_exists('getallheaders') ? getallheaders() : [];
$headerApiKey = '';
foreach ($headers as $name => $value) {
	if (strtolower($name) === 'x-gptranslate-key') {
		$headerApiKey = $value;
		break;
	}
}

// Validate API key - cryptographically random secret stored in wp_options.
// SHORTINIT does not load the options API, so query the option table directly.
$expected_key = $wpdb->get_var(
	$wpdb->prepare(
		"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
		'gptranslate_api_secret'
	)
);

if ($expected_key === null || $expected_key === '' || !is_string($headerApiKey) || !hash_equals((string) $expected_key, $headerApiKey)) {
	http_response_code(403);
	echo json_encode(['result' => false, 'error' => 'Forbidden']);
	exit;
}

// Parse input
$raw_input = file_get_contents('php://input');
$params = json_decode($raw_input, true);

if (!$params) {
	parse_str($raw_input, $params);
}

if (empty($params['task'])) {
	http_response_code(400);
	echo json_encode(['result' => false, 'error' => 'Missing task parameter']);
	exit;
}

$task               = preg_replace('/[^a-zA-Z]/', '', $params['task'] ?? '');
$pageLink           = filter_var($params['pagelink'] ?? '', FILTER_SANITIZE_URL);
// Parameters that never identify a page (tracking...) do not make another page
$pageLink           = gpt_remove_ignored_query_params($pageLink);
// A fragment ignored by the "Ignored URL fragments" setting is not part of the page link
$pageLink           = gpt_remove_ignored_url_fragment($pageLink);
$languageOriginal   = preg_replace('/[^a-zA-Z\-]/', '', $params['language_original'] ?? '');
$languageTranslated = preg_replace('/[^a-zA-Z\-]/', '', $params['language_translated'] ?? '');
$retriggerTranslation = (int)($params['retrigger'] ?? 0);

$table = $wpdb->prefix . 'gptranslate';
$response = ['result' => false];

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
		global $wpdb;
		$optionsRaw = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'gptranslate_options' LIMIT 1");
		$options = $optionsRaw ? @unserialize($optionsRaw) : array();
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
 * Remove from a URL the fragment (#...) ignored by the "Ignored URL fragments" setting: comma-separated names, case insensitive; a name ending
 * with * matches all the fragments starting with it and * alone matches every fragment. The other fragments are kept
 *
 * @param string $url
 * @return string
 */
function gpt_remove_ignored_url_fragment($url) {
	$url = (string) $url;
	$hashPos = strpos($url, '#');
	if ($hashPos === false) {
		return $url;
	}
	static $names = null;
	static $prefixes = array();
	static $all = false;
	if ($names === null) {
		$names = array();
		$list = gpt_ignored_url_fragments_option();
		foreach (explode(',', strtolower($list)) as $configuredName) {
			$configuredName = trim($configuredName);
			if ($configuredName === '') {
				continue;
			}
			if ($configuredName === '*') {
				$all = true;
			} elseif (substr($configuredName, -1) === '*') {
				$prefixes[] = substr($configuredName, 0, -1);
			} else {
				$names[] = $configuredName;
			}
		}
	}
	if (!$all && !$names && !$prefixes) {
		return $url;
	}
	$fragment = strtolower(urldecode(substr($url, $hashPos + 1)));
	if ($all || in_array($fragment, $names, true)) {
		return substr($url, 0, $hashPos);
	}
	foreach ($prefixes as $prefix) {
		if (strpos($fragment, $prefix) === 0) {
			return substr($url, 0, $hashPos);
		}
	}

	return $url;
}

/**
 * The "Ignored URL fragments" setting (the options API is not loaded here: the option is read from the database)
 *
 * @return string
 */
function gpt_ignored_url_fragments_option() {
	global $wpdb;
	$optionsRaw = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'gptranslate_options' LIMIT 1");
	$options = $optionsRaw ? @unserialize($optionsRaw) : array();

	return is_array($options) && isset($options['ignored_url_fragments']) ? (string) $options['ignored_url_fragments'] : '';
}

// Lightweight replacement for WP trailingslashit + untrailingslashit + wp_parse_url
function gpt_light_trailingslashit($url) {
	$parsed = parse_url($url);
	if (empty($parsed['path'])) {
		$parsed['path'] = '/';
	} else {
		$parsed['path'] = rtrim($parsed['path'], '/') . '/';
	}
	$rebuilt  = isset($parsed['scheme']) ? $parsed['scheme'] . '://' : '';
	$rebuilt .= $parsed['host'] ?? '';
	$rebuilt .= $parsed['path'];
	if (!empty($parsed['query'])) {
		$rebuilt .= '?' . $parsed['query'];
	}
	if (!empty($parsed['fragment'])) {
		$rebuilt .= '#' . $parsed['fragment'];
	}
	return $rebuilt;
}

// ============================================================================
// Task: gettranslations
// ============================================================================
if ($task === 'gettranslations') {
	// Get plugin options for realtime_translations and rewrite settings
	$opts_raw = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'gptranslate_options' LIMIT 1");
	$opts = $opts_raw ? unserialize($opts_raw) : [];

	if (!empty($opts['realtime_translations']) || $retriggerTranslation === 1) {
		$response['result'] = false;
	} else {
		$pageLinkDecoded = urldecode($pageLink);

		if (!empty($opts['rewrite_language_url']) && $opts['rewrite_language_url'] == 1
			&& !empty($opts['rewrite_language_alias']) && $opts['rewrite_language_alias'] == 1) {
			// Check 8 variants (with/without slash + encoded/decoded)
			$row = $wpdb->get_row($wpdb->prepare(
				"SELECT translations, alt_translations, translated_alias, pagelink FROM {$table}" .
				" WHERE (pagelink = %s OR pagelink = %s OR pagelink = %s OR pagelink = %s OR translated_alias = %s OR translated_alias = %s OR translated_alias = %s OR translated_alias = %s)" .
				" AND languageoriginal = %s" .
				" AND languagetranslated = %s" .
				" AND published = 1",
				rtrim($pageLink, '/'),
				rtrim($pageLink, '/') . '/',
				rtrim($pageLinkDecoded, '/'),
				rtrim($pageLinkDecoded, '/') . '/',
				rtrim($pageLink, '/'),
				rtrim($pageLink, '/') . '/',
				rtrim($pageLinkDecoded, '/'),
				rtrim($pageLinkDecoded, '/') . '/',
				$languageOriginal,
				$languageTranslated
			), ARRAY_A);
		} else {
			// Check 4 variants (with/without slash + encoded/decoded)
			$row = $wpdb->get_row($wpdb->prepare(
				"SELECT translations, alt_translations, translated_alias, pagelink FROM {$table}" .
				" WHERE (pagelink = %s OR pagelink = %s OR pagelink = %s OR pagelink = %s)" .
				" AND languageoriginal = %s" .
				" AND languagetranslated = %s" .
				" AND published = 1",
				rtrim($pageLink, '/'),
				rtrim($pageLink, '/') . '/',
				rtrim($pageLinkDecoded, '/'),
				rtrim($pageLinkDecoded, '/') . '/',
				$languageOriginal,
				$languageTranslated
			), ARRAY_A);
		}

		if ($row) {
			$response['result']           = true;
			$response['translations']     = json_decode($row['translations'], true) ?: [];
			$response['alt_translations'] = json_decode($row['alt_translations'], true) ?: [];
			$response['translated_alias'] = $row['translated_alias'];
			$response['pagelink_alias']   = $row['pagelink'];
		} else {
			$response['result'] = false;
		}
	}

// ============================================================================
// Task: getaliastranslation
// ============================================================================
} elseif ($task === 'getaliastranslation') {
	try {
		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT translated_alias FROM {$table}" .
			" WHERE (pagelink = %s OR pagelink = %s)" .
			" AND languageoriginal = %s" .
			" AND languagetranslated = %s" .
			" AND published = 1",
			rtrim($pageLink, '/'), rtrim($pageLink, '/') . '/', $languageOriginal, $languageTranslated
		), ARRAY_A);

		if ($row) {
			$response['result'] = true;
			$response['translated_alias'] = $row['translated_alias'] ?? '';
		} else {
			$response['result'] = false;
		}
	} catch (Exception $e) {
		$response['result'] = false;
		$response['exception'] = $e->getMessage();
	}

// ============================================================================
// Task: gettranslatedaliases
// ============================================================================
} elseif ($task === 'gettranslatedaliases') {
	try {
		if ($languageTranslated) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pagelink, translated_alias FROM {$table} WHERE languagetranslated = %s AND published = 1",
					$languageTranslated
				),
				ARRAY_A
			);
		} elseif ($languageOriginal) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT translated_alias AS pagelink, pagelink AS translated_alias FROM {$table} WHERE languageoriginal = %s AND published = 1",
					$languageOriginal
				),
				ARRAY_A
			);
		} else {
			$response['result'] = false;
			echo json_encode($response);
			exit;
		}

		if ($rows) {
			$encodedResult = [];

			foreach ($rows as $row) {
				// Normalize with trailing slash (replaces WP trailingslashit)
				$pagelink = gpt_light_trailingslashit($row['pagelink']);
				$translatedAlias = !empty($row['translated_alias']) ? gpt_light_trailingslashit($row['translated_alias']) : '';

				// Encode pagelink path
				$parsedUrl = parse_url($pagelink);
				$encodedPagelink = $pagelink;

				if (!empty($parsedUrl['path'])) {
					$pathParts = explode('/', $parsedUrl['path']);
					$encodedParts = array_map('rawurlencode', $pathParts);
					$encodedPath = implode('/', $encodedParts);

					$encodedPagelink  = ($parsedUrl['scheme'] ?? '') . '://' . ($parsedUrl['host'] ?? '');
					$encodedPagelink .= $encodedPath;
					if (!empty($parsedUrl['query'])) {
						$encodedPagelink .= '?' . $parsedUrl['query'];
					}
					if (!empty($parsedUrl['fragment'])) {
						$encodedPagelink .= '#' . $parsedUrl['fragment'];
					}
				}

				// Encode translated alias path
				$encodedAlias = $translatedAlias;
				if (!empty($translatedAlias)) {
					$parsedAlias = parse_url($translatedAlias);
					if (!empty($parsedAlias['path'])) {
						$pathParts = explode('/', $parsedAlias['path']);
						$encodedParts = array_map('rawurlencode', $pathParts);
						$encodedPath = implode('/', $encodedParts);

						$encodedAlias  = ($parsedAlias['scheme'] ?? '') . '://' . ($parsedAlias['host'] ?? '');
						$encodedAlias .= $encodedPath;
						if (!empty($parsedAlias['query'])) {
							$encodedAlias .= '?' . $parsedAlias['query'];
						}
						if (!empty($parsedAlias['fragment'])) {
							$encodedAlias .= '#' . $parsedAlias['fragment'];
						}
					}
				}

				// Skip malformed entries: if the pagelink (or, on the swapped
				// languageOriginal branch, the translated_alias standing in for it)
				// has no real host, the record's underlying DB column was empty and
				// this would otherwise surface as a bare "https://" key/value, which
				// the client could mistake for a valid translated URL and use it as
				// a broken link instead of leaving the original URL untouched.
				$encodedPagelinkHost = parse_url($encodedPagelink, PHP_URL_HOST);
				$encodedAliasHost = !empty($encodedAlias) ? parse_url($encodedAlias, PHP_URL_HOST) : null;
				if (empty($encodedPagelinkHost) || (!empty($encodedAlias) && empty($encodedAliasHost))) {
					continue;
				}

				$encodedResult[$encodedPagelink] = [
					'pagelink' => $encodedPagelink,
					'translated_alias' => $encodedAlias
				];
			}

			$response['result'] = true;
			$response['translated_aliases'] = $encodedResult;
		} else {
			$response['result'] = false;
		}
	} catch (Exception $e) {
		$response['result'] = false;
		$response['exception'] = $e->getMessage();
	}

// ============================================================================
// Unsupported task: fallback to REST API
// ============================================================================
} else {
	http_response_code(400);
	$response['error'] = 'Unsupported task for lightweight handler';
}

echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
