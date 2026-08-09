<?php
if (!defined('ABSPATH')) exit;

// Hook to apply server-side translations before output is sent to the browser
add_action ( 'template_redirect', function () {
	if (is_admin ()) {
		return;
	}

	$raw_request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
	$uri = esc_url_raw( $raw_request_uri );
		
	$settings = get_option ( 'gptranslate_options', [ ] );

	if (empty ( $settings ['serverside_translations'] ) || $settings ['serverside_translations'] != 1)
		return;

	// Skip static assets and admin/API routes
	if (preg_match ( '#\.(ico|png|jpe?g|gif|svg|css|js|woff2?|ttf|eot|mp4|webm)$#i', $uri ) || strpos ( $uri, '/wp-' ) === 0 || strpos ( $uri, '/wp-json/' ) === 0) {
		return;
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

		// Carica il dictionary come array (è una stringa JSON)
		$dictionary = isset($settings['words_leafnodes_excluded_bylanguage_repeatable'])
			? $settings['words_leafnodes_excluded_bylanguage_repeatable']
			: [];

		// Decodifica la stringa JSON se necessario
		if (is_string($dictionary)) {
			$dictionary = json_decode($dictionary, true);
		}

		if (!is_array($dictionary)) {
			return $text;
		}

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

			// Applica sostituzioni per indice (word[0] → translation[0], ecc.)
			foreach ($words as $i => $word) {
				if (empty($word)) continue;

				$replacement = isset($translations[$i]) ? $translations[$i] : '';
				if (empty($replacement)) continue;

				// Word-boundary matching: sostituisce solo le parole intere, non substring
				// Esempio: 'di' non sostituisce 'di' dentro 'modify' o 'indifferenziato'
				$pattern = '/\b' . preg_quote($word, '/') . '\b/ui';
				$text = preg_replace($pattern, $replacement, $text);
			}
		}

		return $text;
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
		if (!empty($settings['serverside_translations_strip_querystring_params']) && strpos($pageLink, '?') !== false) {
			$stripParams = array_map('trim', explode(',', strtolower($settings['serverside_translations_strip_querystring_params'])));
			$pageLinkQs = parse_url($pageLink, PHP_URL_QUERY);
			if ($pageLinkQs) {
				parse_str($pageLinkQs, $qsArgs);
				foreach ($stripParams as $param) {
					if (isset($qsArgs[$param])) {
						$pageLink = strtok($pageLink, '?');
						break;
					}
				}
			}
		}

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
		$flattenInnerFormattingTags = isset($settings['flatten_inner_formatting_tags']) ? $settings['flatten_inner_formatting_tags'] : 0;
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

		// Process replacement method
		if ($settings ['serverside_translations_method'] == 'regex') {
			$translations = json_decode ( $row ['translations'], true ) ?? [ ];
			$altTranslations = json_decode ( $row ['alt_translations'], true ) ?? [ ];
			uksort ( $translations, fn ($a, $b) => strlen ( $b ) - strlen ( $a ) );
			uksort ( $altTranslations, fn ($a, $b) => strlen ( $b ) - strlen ( $a ) );

			// Flatten formatting tags in the body to improve matching if enabled
			if ($flattenInnerFormattingTags) {
				$regexTagsToRemove = implode('|', array_map('preg_quote', $flattenInnerFormattingTagsToRemove));
				function gp_flatten_formatting_tags_regex($html, $regexTagsToRemove) {
					$pattern = '~<(' . $regexTagsToRemove . ')(\s[^>]*)?>(.*?)</\1>~is';
					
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
			}
			
			$caseInsensitive = ! empty ( $settings ['serverside_translations_caseinsensitive'] );
			$matchQuotes = ! empty ( $settings ['serverside_translations_matchquotes'] );
			$excludedPatterns = [ ];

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
					if (empty ( $skipStack )) {
						if ($matchQuotes) {
							$segment = str_ireplace ( '"', "'", $segment );
						}
						// Normalize once without trimming to preserve spaces between nodes
						$segment = normalizeTextNoTrim($segment);

						// INCREMENTAL FIX: Use exact match only if incremental preserve new texts is enabled
						if ($incrementalEnabledPreserveNewTexts) {
							// Extract leading/trailing whitespace from original segment
							preg_match('/^(\s*)(.*?)(\s*)$/s', $segment, $wsMatches);
							$leadingWhitespace = $wsMatches[1] ?? '';
							$trailingWhitespace = $wsMatches[3] ?? '';

							// Apply dictionary replacement for incremental matching (matches client-side behavior)
							$normalizedSegment = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($segment, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($segment, $settings, $originalLang, $translatedLang);
							$found = false;

							// Step 1: Exact match
							foreach ($translations as $originalText => $translatedText) {
								$normalizedOrig = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang);
								if (trim($normalizedSegment) === trim($normalizedOrig)) {
									$segment = $leadingWhitespace . $translatedText . $trailingWhitespace;
									$found = true;
									break;
								}
							}

							// Step 2: Excluded-words-aware fragment matching
							// Mirrors client-side wrap_excluded_words behavior: client creates SEPARATE text nodes
							// around excluded words, so DB stores fragments separately, NOT the full text.
							// Example: "Now i add a new text and modify the page" with 'text' excluded
							//   Client creates 3 nodes: "Now i add a new ", "text" (preserved), " and modify the page"
							//   DB stores: "Now i add a new " → "Ora aggiungo un nuovo ", " and modify the page" → " e modificare la pagina"
							// We split the segment by excluded words, translate each fragment, preserve excluded words.
							if (!$found && !empty($excludedWordsList)) {
								$excludedPattern = '';
								foreach ($excludedWordsList as $excludedWord) {
									$excludedWord = trim($excludedWord);
									if (!empty($excludedWord)) {
										$excludedPattern .= ($excludedPattern ? '|' : '') . preg_quote($excludedWord, '/');
									}
								}

								if (!empty($excludedPattern)) {
									// Split keeping excluded words as delimiters (PREG_SPLIT_DELIM_CAPTURE)
									$parts = preg_split(
										'/((?<!\w)(?:' . $excludedPattern . ')(?!\w))/' . ($caseInsensitive ? 'ui' : 'u'),
										$segment,
										-1,
										PREG_SPLIT_DELIM_CAPTURE
									);

									if (is_array($parts) && count($parts) > 1) {
										$rebuiltSegment = '';
										$anyTranslated = false;

										foreach ($parts as $part) {
											if ($part === '') {
												continue;
											}
											// Check if this part is an excluded word - preserve as-is
											$isExcluded = false;
											$matchedExcludedWord = '';
											foreach ($excludedWordsList as $excludedWord) {
												if (strcasecmp(trim($part), trim($excludedWord)) === 0) {
													$isExcluded = true;
													$matchedExcludedWord = mb_strtolower(trim($excludedWord), 'UTF-8');
													break;
												}
											}
											
											if ($isExcluded) {
												$replacement = $excludedWordsReplacementMap[$matchedExcludedWord] ?? '';
												if ($replacement !== '') {
													$rebuiltSegment .= $replacement;
													$anyTranslated = true;
												} else {
													$rebuiltSegment .= $part;
												}
											} else {
												// Try to find an exact match for this fragment in DB
												$normalizedPart = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($part, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($part, $settings, $originalLang, $translatedLang);
												$fragTranslated = false;
												foreach ($translations as $originalText => $translatedText) {
													$normalizedOrig = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang);
													if (trim($normalizedPart) !== '' && trim($normalizedPart) === trim($normalizedOrig)) {
														$rebuiltSegment .= $translatedText;
														$fragTranslated = true;
														$anyTranslated = true;
														break;
													}
												}
												if (!$fragTranslated) {
													// Fragment not found in DB - keep original
													$rebuiltSegment .= $part;
												}
											}
										}

										if ($anyTranslated) {
											$segment = $rebuiltSegment;
											$found = true;
										}
									}
								}
							}
						} else {
							// Normal pattern matching (standard behavior)
							foreach ( $translations as $originalText => $translatedText ) {
								$originalText = normalizeText($originalText);

								$prevSegment = $segment;
								if ($wrapExcludedWords) {
									// Use word boundaries to avoid sub-replacing inside already translated words
									$pattern = '/' . (preg_match('/^\w/u', trim($originalText)) ? '(?<!\w)' : '') . preg_quote(trim($originalText), '/') . '(?!\w)/' . ($caseInsensitive ? 'ui' : 'u');
									$segment = preg_replace($pattern, $translatedText, $segment);
								} else {
									// Use word boundaries to avoid sub-replacing inside already translated words
									$pattern = '/' . (preg_match('/^\w/u', trim($originalText)) ? '(?<!\w)' : '') . preg_quote(trim($originalText), '/') . '(?!\w)/' . ($caseInsensitive ? 'ui' : 'u');
									$segment = preg_replace($pattern, $translatedText, $segment);
									if ($segment !== $prevSegment) {
										break;
									}
								}
							}
						}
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

			// Replace alt and title in images
			if (! empty ( $settings ['translate_altimages'] )) {
				$html = preg_replace_callback ( '/<img[^>]*\b(alt|title)\s*=\s*([\"\'])(.*?)\2[^>]*>/i', function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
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
					return preg_replace ( '/\b' . $attr . '\s*=\s*["\'].*?["\']/', "$attr=$quote$value$quote", $matches [0] );
				}, $html );
				
				// Check if also images 'src' are enabled to be translated
				if (! empty ( $settings ['translate_srcimages'] )) {
					$html = preg_replace_callback('/<img\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1[^>]*>/i', function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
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
							$modifiedTag = preg_replace('/\bsrc\s*=\s*["\'].*?["\']/i', 'src=' . $quote . $translatedSrcValue . $quote, $originalTag);
							
							// Check if srcset exists and replace it with the translated src value
							if (preg_match('/\bsrcset\s*=\s*(["\'])(.*?)\1/i', $modifiedTag, $srcsetMatch)) {
								$srcsetQuote = $srcsetMatch[1];
								$modifiedTag = preg_replace('/\bsrcset\s*=\s*["\'].*?["\']/i', 'srcset=' . $srcsetQuote . $translatedSrcValue . $srcsetQuote, $modifiedTag);
							}
							
							return $modifiedTag;
						}
						
						return $originalTag;
					}, $html);
				}

				// Check if also iframes 'src' are enabled to be translated
				if (! empty ( $settings ['translate_srciframes'] )) {
					$html = preg_replace_callback('/<iframe\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1[^>]*>/i', function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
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
							return preg_replace('/\bsrc\s*=\s*["\'].*?["\']/i', 'src=' . $quote . $translatedSrcValue . $quote, $originalTag);
						}
						
						return $originalTag;
					}, $html);
				}
				
				// Check if also videos 'src' are enabled to be translated
				if (! empty ( $settings ['translate_srcvideos'] )) {
					$html = preg_replace_callback('/<(video|source)\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\2[^>]*>/i', function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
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
							return preg_replace('/\bsrc\s*=\s*["\'].*?["\']/i', 'src=' . $quote . $translatedSrcValue . $quote, $originalTag);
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
				'~<meta\s+(?:name|property)=["\'](?:description|og:description|twitter:description|dc\.description)["\']\s+content=["\'](.*?)["\'][^>]*>~i',
				function ($matches) use ($altTranslations, $caseInsensitive, $matchQuotes) {
					$originalTag = $matches[0];
					$contentValue = $matches[1];
					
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
					
					return preg_replace(
						'/content=["\'].*?["\']/i',
						'content="' . $contentValue . '"',
						$originalTag
					);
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
			
			// Add skip marker
			$html = preg_replace ( '/<body/i', '<body data-gptranslateskip="1" data-gptranslateoriginalalias="' . $row['pagelink'] . '"', $html, 1 );
			
			// Replace page links in <a href="..."> tags based on translated aliases
			if (!empty($translatedAliasesMap) || !empty($translatedAliasesRelativeMap)) {
				$exclusions = $settings['rewrite_page_links_exclusions'] ?? '';
				$page_exclusions = $settings['page_exclusions'] ?? '';
				$html = preg_replace_callback(
						'/<a\s+([^>]*\s)?href\s*=\s*(["\'])(.*?)\2([^>]*)>/i',
						function($matches) use ($translatedAliasesMap, $translatedAliasesRelativeMap, $settings, $exclusions, $page_exclusions) {
							$fullTag = $matches[0];
							$quote = $matches[2];
							$href = $matches[3];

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
				$translationsArray = json_decode ( $row['translations'], true ) ?? [ ];
				$altTranslationsArray = json_decode ( $row['alt_translations'] ?? '', true ) ?: [ ];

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
						// Extract leading/trailing whitespace from original text
						preg_match('/^(\s*)(.*?)(\s*)$/s', $textContent, $wsMatches);
						$leadingWhitespace = $wsMatches[1] ?? '';
						$trailingWhitespace = $wsMatches[3] ?? '';

						// Apply dictionary replacement for incremental matching (matches client-side behavior)
						$normalizedNodeText = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($textContent, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($textContent, $settings, $originalLang, $translatedLang);
						$found = false;

						// Step 1: Exact match
						foreach ($translationsArray as $originalText => $translatedText) {
							$normalizedOrig = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang);
							if (trim($normalizedNodeText) === trim($normalizedOrig)) {
								$textContent = $leadingWhitespace . $translatedText . $trailingWhitespace;
								$found = true;
								break;
							}
						}

						// Step 2: Excluded-words-aware fragment matching
						// Mirrors client-side wrap_excluded_words behavior: client creates SEPARATE text nodes
						// around excluded words, so DB stores fragments separately, NOT the full text.
						// Example: "Now i add a new text and modify the page" with 'text' excluded
						//   Client creates 3 nodes: "Now i add a new ", "text" (preserved), " and modify the page"
						//   DB stores: "Now i add a new " → "Ora aggiungo un nuovo ", " and modify the page" → " e modificare la pagina"
						// We split the text by excluded words, translate each fragment, preserve excluded words.
						if (!$found && !empty($excludedWordsList)) {
							$excludedPattern = '';
							foreach ($excludedWordsList as $excludedWord) {
								$excludedWord = trim($excludedWord);
								if (!empty($excludedWord)) {
									$excludedPattern .= ($excludedPattern ? '|' : '') . preg_quote($excludedWord, '/');
								}
							}

							if (!empty($excludedPattern)) {
								// Split keeping excluded words as delimiters (PREG_SPLIT_DELIM_CAPTURE)
								$parts = preg_split(
									'/((?<!\w)(?:' . $excludedPattern . ')(?!\w))/' . ($caseInsensitive ? 'ui' : 'u'),
									$textContent,
									-1,
									PREG_SPLIT_DELIM_CAPTURE
								);

								if (is_array($parts) && count($parts) > 1) {
									$rebuiltText = '';
									$anyTranslated = false;

									foreach ($parts as $part) {
										if ($part === '') {
											continue;
										}
										// Check if this part is an excluded word - preserve as-is
										$isExcluded = false;
										$matchedExcludedWord = '';
										foreach ($excludedWordsList as $excludedWord) {
											if (strcasecmp(trim($part), trim($excludedWord)) === 0) {
												$isExcluded = true;
												$matchedExcludedWord = mb_strtolower(trim($excludedWord), 'UTF-8');
												break;
											}
										}
										
										if ($isExcluded) {
											$replacement = $excludedWordsReplacementMap[$matchedExcludedWord] ?? '';
											if ($replacement !== '') {
												$rebuiltText .= $replacement;
												$anyTranslated = true;
											} else {
												$rebuiltText .= $part;
											}
										} else {
											// Try to find an exact match for this fragment in DB
											$normalizedPart = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($part, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($part, $settings, $originalLang, $translatedLang);
											$fragTranslated = false;
											foreach ($translationsArray as $originalText => $translatedText) {
												$normalizedOrig = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang);
												if (trim($normalizedPart) !== '' && trim($normalizedPart) === trim($normalizedOrig)) {
													$rebuiltText .= $translatedText;
													$fragTranslated = true;
													$anyTranslated = true;
													break;
												}
											}
											if (!$fragTranslated) {
												// Fragment not found in DB - keep original
												$rebuiltText .= $part;
											}
										}
									}

									if ($anyTranslated) {
										$textContent = $rebuiltText;
										$found = true;
									}
								}
							}
						}
					} else {
						// Normal pattern matching (standard behavior)
						foreach ( $translationsArray as $originalText => $translatedText ) {
							$originalText = normalizeText($originalText);

							$prevTextContent = $textContent; // Save the current state
							if ($wrapExcludedWords) {
								// Use word boundaries to avoid sub-replacing inside already translated words
								$pattern = '/' . (preg_match('/^\w/u', trim($originalText)) ? '(?<!\w)' : '') . preg_quote(trim($originalText), '/') . '(?!\w)/' . ($caseInsensitive ? 'ui' : 'u');
								$textContent = preg_replace($pattern, $translatedText, $textContent);
							} else {
								// Use word boundaries to avoid sub-replacing inside already translated words
								$pattern = '/' . (preg_match('/^\w/u', trim($originalText)) ? '(?<!\w)' : '') . preg_quote(trim($originalText), '/') . '(?!\w)/' . ($caseInsensitive ? 'ui' : 'u');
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
						$imgNode->setAttribute ( 'alt', $altText );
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
						$imgNode->setAttribute ( 'title', $titleText );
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
								$imgNode->setAttribute ( 'src', $translatedSrcValue );
								
								// Check if srcset exists and replace it with the translated src value
								if ($imgNode->hasAttribute ( 'srcset' )) {
									$imgNode->setAttribute ( 'srcset', $translatedSrcValue );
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
								$iframeNode->setAttribute ( 'src', $translatedSrcValue );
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
								$videoNode->setAttribute ( 'src', $translatedSrcValue );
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
					
					$meta->setAttribute('content', $contentValue);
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
				
				// Decode HTML entities back into UTF-8 characters.
				$html = html_entity_decode ( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	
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
			function processTextNodes($node, $excludedNodes, $translationsArray, $caseInsensitive, $matchQuotes, $incrementalEnabledPreserveNewTexts, $excludedWordsList, $excludedWordsReplacementMap, $settings, $originalLang, $translatedLang) {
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
							// Extract leading/trailing whitespace from original text
							preg_match('/^(\s*)(.*?)(\s*)$/s', $text, $wsMatches);
							$leadingWhitespace = $wsMatches[1] ?? '';
							$trailingWhitespace = $wsMatches[3] ?? '';

							// Apply dictionary replacement for incremental matching (matches client-side behavior)
							$normalizedNodeText = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($text, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($text, $settings, $originalLang, $translatedLang);
							$found = false;

							// Step 1: Exact match
							foreach ($translationsArray as $originalText => $translatedText) {
								$normalizedOrig = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang);
								if (trim($normalizedNodeText) === trim($normalizedOrig)) {
									$text = $leadingWhitespace . $translatedText . $trailingWhitespace;
									$found = true;
									break;
								}
							}

							// Step 2: Excluded-words-aware fragment matching
							// Mirrors client-side wrap_excluded_words behavior: client creates SEPARATE text nodes
							// around excluded words, so DB stores fragments separately, NOT the full text.
							// Example: "Now i add a new text and modify the page" with 'text' excluded
							//   Client creates 3 nodes: "Now i add a new ", "text" (preserved), " and modify the page"
							//   DB stores: "Now i add a new " → "Ora aggiungo un nuovo ", " and modify the page" → " e modificare la pagina"
							// We split the text by excluded words, translate each fragment, preserve excluded words.
							if (!$found && !empty($excludedWordsList)) {
								$excludedPattern = '';
								foreach ($excludedWordsList as $excludedWord) {
									$excludedWord = trim($excludedWord);
									if (!empty($excludedWord)) {
										$excludedPattern .= ($excludedPattern ? '|' : '') . preg_quote($excludedWord, '/');
									}
								}

								if (!empty($excludedPattern)) {
									// Split keeping excluded words as delimiters (PREG_SPLIT_DELIM_CAPTURE)
									$parts = preg_split(
										'/((?<!\w)(?:' . $excludedPattern . ')(?!\w))/' . ($caseInsensitive ? 'ui' : 'u'),
										$text,
										-1,
										PREG_SPLIT_DELIM_CAPTURE
									);

									if (is_array($parts) && count($parts) > 1) {
										$rebuiltText = '';
										$anyTranslated = false;

										foreach ($parts as $part) {
											if ($part === '') {
												continue;
											}
											// Check if this part is an excluded word - preserve as-is
											$isExcluded = false;
											$matchedExcludedWord = '';
											foreach ($excludedWordsList as $excludedWord) {
												if (strcasecmp(trim($part), trim($excludedWord)) === 0) {
													$isExcluded = true;
													$matchedExcludedWord = mb_strtolower(trim($excludedWord), 'UTF-8');
													break;
												}
											}
											
											if ($isExcluded) {
												$replacement = $excludedWordsReplacementMap[$matchedExcludedWord] ?? '';
												if ($replacement !== '') {
													$rebuiltText .= $replacement;
													$anyTranslated = true;
												} else {
													$rebuiltText .= $part;
												}
											} else {
												// Try to find an exact match for this fragment in DB
												$normalizedPart = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($part, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($part, $settings, $originalLang, $translatedLang);
												$fragTranslated = false;
												foreach ($translationsArray as $originalText => $translatedText) {
													$normalizedOrig = $caseInsensitive ? mb_strtolower(normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang), 'UTF-8') : normalizeTextForIncremental($originalText, $settings, $originalLang, $translatedLang);
													if (trim($normalizedPart) !== '' && trim($normalizedPart) === trim($normalizedOrig)) {
														$rebuiltText .= $translatedText;
														$fragTranslated = true;
														$anyTranslated = true;
														break;
													}
												}
												if (!$fragTranslated) {
													// Fragment not found in DB - keep original
													$rebuiltText .= $part;
												}
											}
										}

										if ($anyTranslated) {
											$text = $rebuiltText;
											$found = true;
										}
									}
								}
							}
						} else {
							// Normal pattern matching (standard behavior)
							// Apply translations without overriding longer translations
							$processedParts = [];
							foreach ($translationsArray as $originalText => $translatedText) {
								$originalText = normalizeText($originalText);

								if ($caseInsensitive) {
									$text = preg_replace_callback(
											'/' . (preg_match('/^\w/u', trim($originalText)) ? '(?<!\w)' : '') . preg_quote(trim($originalText), '/') . '(?!\w)/ui',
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
											'/' . (preg_match('/^\w/u', trim($originalText)) ? '(?<!\w)' : '') . preg_quote(trim($originalText), '/') . '(?!\w)/',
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
							processTextNodes($child, $excludedNodes, $translationsArray, $caseInsensitive, $matchQuotes, $incrementalEnabledPreserveNewTexts, $excludedWordsList, $excludedWordsReplacementMap, $settings, $originalLang, $translatedLang);
						}
					}
				}
			}
			
			// Main processing code.
			try {
				$translationsArray = json_decode($row['translations'], true) ?? [];
				$altTranslationsArray = json_decode($row['alt_translations'] ?? '', true) ?: [];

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

				processTextNodes($htmlObj, $excludedNodes, $translationsArray, $caseInsensitive, $matchQuotes, $incrementalEnabledPreserveNewTexts, $excludedWordsList, $excludedWordsReplacementMap, $settings, $originalLang, $translatedLang);
				
				// Replace page links in <a href="..."> tags based on translated aliases
				if (!empty($translatedAliasesMap) || !empty($translatedAliasesRelativeMap)) {
					$exclusions = $settings['rewrite_page_links_exclusions'] ?? '';
					$page_exclusions = $settings['page_exclusions'] ?? '';
					foreach ($htmlObj->find('a[href]') as $linkNode) {
						$href = $linkNode->href;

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
						$imgNode->alt = $altText;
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
						$imgNode->title = $titleText;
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
								$imgNode->src = $translatedSrcValue;
								
								// Check if srcset exists and replace it with the translated src value
								if (isset($imgNode->srcset)) {
									$imgNode->srcset = $translatedSrcValue;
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
								$iframeNode->src = $translatedSrcValue;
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
								$videoNode->src = $translatedSrcValue;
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
						$metaOgTitleNode->content = trim($translatedTitle);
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
						$metaTwitterTitleNode->content = trim($translatedTitle);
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
						$metaDcTitleNode->content = trim($translatedTitle);
					}
				}
				
				if ($bodyElement = $htmlObj->find('body', 0)) {
					$bodyElement->setAttribute('data-gptranslateskip', '1');
					$bodyElement->setAttribute ( 'data-gptranslateoriginalalias', htmlspecialchars($row['pagelink'], ENT_QUOTES, 'UTF-8') );
				}
				
				$modifiedHtml = $htmlObj->save();
				$modifiedHtml = html_entity_decode($modifiedHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8');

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
				$translationsArray = json_decode($row['translations'], true) ?? [];
				$altTranslationsArray = json_decode($row['alt_translations'] ?? '', true) ?: [];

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
							$html = str_ireplace('alt="' . trim($originalAlt) . '"', 'alt="' . $translatedAlt . '"', $html);
							$html = str_ireplace("alt='" . trim($originalAlt) . "'", "alt='" . $translatedAlt . "'", $html);
						} else {
							$html = str_replace('alt="' . trim($originalAlt) . '"', 'alt="' . $translatedAlt . '"', $html);
							$html = str_replace("alt='" . trim($originalAlt) . "'", "alt='" . $translatedAlt . "'", $html);
						}
					}
				}
				
				$html = str_ireplace('<body', '<body data-gptranslateskip="1" data-gptranslateoriginalalias="' . $row['pagelink'] . '"', $html);
					
			} catch (Exception $e) {
				// Handle exceptions as needed
			}
		}

		return $html;
	} );
} );
