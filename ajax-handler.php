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
$languageOriginal   = preg_replace('/[^a-zA-Z\-]/', '', $params['language_original'] ?? '');
$languageTranslated = preg_replace('/[^a-zA-Z\-]/', '', $params['language_translated'] ?? '');
$retriggerTranslation = (int)($params['retrigger'] ?? 0);

$table = $wpdb->prefix . 'gptranslate';
$response = ['result' => false];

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
