<?php
/**
 * GPTranslate Yoast SEO Integration
 *
 * Hooks into Yoast SEO's own filters (not just output-buffer regex) to
 * translate title, meta description, og:url, og:description, Twitter
 * description, and the JSON-LD schema graph for translated pages.
 *
 * Bails out immediately and with zero overhead when Yoast SEO is not
 * active, or when the current page is in the site's default/source
 * language (nothing to translate).
 *
 * @package GPTranslate
 * @since   2.34.16
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GPTranslate_Yoast_Integration {

	/** @var array GPTranslate plugin settings (gptranslate_options). */
	private static $settings = [];

	// -------------------------------------------------------------------------
	// Bootstrap
	// -------------------------------------------------------------------------

	/**
	 * Register the template_redirect hook that does all the work.
	 *
	 * Called directly at plugin load time (from multilang-routing.php),
	 * same as the rest of GPTranslate's frontend bootstrap.
	 *
	 * @param array $settings GPTranslate plugin settings.
	 */
	public static function init( $settings ) {
		self::$settings = $settings;
		add_action( 'template_redirect', [ __CLASS__, 'run' ], 1 );
	}

	/**
	 * Main entry point, hooked on template_redirect priority 1.
	 *
	 * Registered here rather than on wp_head: Yoast's Indexable_Presentation
	 * can already have resolved values (e.g. open_graph_url from the
	 * indexable's stored permalink) by the time wp_head priority 1 fires,
	 * so the filters below must be in place before that happens.
	 */
	public static function run() {
		// Checked here, not at file-load time: GPTranslate's main file loads and
		// requires this file before Yoast SEO's plugin file has necessarily run
		// (plugin load order is alphabetical), so WPSEO_VERSION may not exist yet.
		if ( ! defined( 'WPSEO_VERSION' ) ) {
			return;
		}

		if ( ! defined( 'GPTRANSLATE_CURRENT_LANG' ) ) {
			return;
		}

		$current_lang = GPTRANSLATE_CURRENT_LANG;
		$default_lang = self::$settings['language'];

		if ( $current_lang === $default_lang ) {
			return;
		}

		$translated_url = self::get_translated_url();

		list( $db_translations, $db_alt_translations ) = self::get_db_translations( $translated_url, $current_lang );

		$bcp47_lang = self::get_bcp47_lang( $current_lang );

		self::register_og_url_filters( $translated_url );
		self::register_canonical_filter( $translated_url );
		self::register_title_filter( $db_translations, $db_alt_translations );
		self::register_description_filters( $db_alt_translations );
		self::register_schema_filter( $translated_url, $bcp47_lang, $db_translations, $db_alt_translations );
	}

	// -------------------------------------------------------------------------
	// Shared data helpers
	// -------------------------------------------------------------------------

	/**
	 * Build the translated page URL for the current request.
	 *
	 * Uses the GPTranslate canonical global if available (set when
	 * add_canonical is enabled), otherwise builds it from the preserved
	 * public request URI.
	 *
	 * @return string Absolute translated URL, or '' if it cannot be determined.
	 */
	private static function get_translated_url() {
		$translated_url = $GLOBALS['gptranslate_canonical_url'] ?? '';

		if ( ! empty( $translated_url ) ) {
			return $translated_url;
		}

		if ( empty( $GLOBALS['gptranslate_public_request_uri'] ) ) {
			return '';
		}

		$home_parts = wp_parse_url( home_url() );
		$origin     = ( $home_parts['scheme'] ?? 'http' ) . '://' . ( $home_parts['host'] ?? '' );
		if ( ! empty( $home_parts['port'] ) ) {
			$origin .= ':' . $home_parts['port'];
		}

		$translated_url = $origin . $GLOBALS['gptranslate_public_request_uri'];

		if ( function_exists( 'gpt_trailingslashit_url' ) ) {
			$translated_url = gpt_trailingslashit_url( $translated_url );
		}

		return $translated_url;
	}

	/**
	 * Load the stored translations and alt_translations dictionaries for the
	 * current page/language from the GPTranslate DB table.
	 *
	 * pagelink is stored keyed by the ORIGINAL (pre-alias) slug, not the
	 * translated alias URL, so a page reached through its translated alias
	 * (e.g. /en/sample-page/) must also be matched via translated_alias, not
	 * just pagelink. Both are also matched with and without a trailing slash
	 * (the homepage keeps one, other pages may not, depending on
	 * gpt_trailingslashit_url).
	 *
	 * @param string $translated_url Current translated page URL.
	 * @param string $current_lang   Current GPTranslate language code.
	 * @return array{0: array, 1: array} [translations, alt_translations]
	 */
	private static function get_db_translations( $translated_url, $current_lang ) {
		if ( empty( $translated_url ) ) {
			return [ [], [] ];
		}

		global $wpdb;

		$url_no_slash = rtrim( $translated_url, '/' );
		$url_slash    = $url_no_slash . '/';

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT translations, alt_translations FROM {$wpdb->prefix}gptranslate
				 WHERE (pagelink = %s OR pagelink = %s OR translated_alias = %s OR translated_alias = %s)
				 AND languagetranslated = %s AND published = 1 LIMIT 1",
				$url_no_slash,
				$url_slash,
				$url_no_slash,
				$url_slash,
				$current_lang
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return [ [], [] ];
		}

		$translations     = json_decode( $row['translations'], true ) ?? [];
		$alt_translations = json_decode( $row['alt_translations'], true ) ?? [];

		return [ $translations, $alt_translations ];
	}

	/**
	 * Map a GPTranslate 2-char internal language code to a full BCP47 locale
	 * tag, for use in schema.org inLanguage. Mirrors the logic already used
	 * for og:locale in multilang-routing.php.
	 *
	 * @param string $current_lang GPTranslate internal language code.
	 * @return string BCP47 locale tag.
	 */
	private static function get_bcp47_lang( $current_lang ) {
		$altflags = get_option( 'gptranslate_options' )['alt_flags'] ?? [];

		$map = [
			'en' => ( in_array( 'usa', $altflags, true ) || in_array( 'canada', $altflags, true ) ) ? 'en-US' : 'en-GB',
			'fr' => in_array( 'quebec', $altflags, true ) ? 'fr-CA' : 'fr-FR',
			'pt' => in_array( 'brazil', $altflags, true ) ? 'pt-BR' : 'pt-PT',
			'es' => in_array( 'mexico', $altflags, true ) ? 'es-MX' : ( in_array( 'argentina', $altflags, true ) ? 'es-AR' : ( in_array( 'colombia', $altflags, true ) ? 'es-CO' : 'es-ES' ) ),
			'af' => 'af-ZA', 'sq' => 'sq-AL', 'am' => 'am-ET', 'ar' => 'ar-SA', 'hy' => 'hy-AM',
			'az' => 'az-AZ', 'eu' => 'eu-ES', 'be' => 'be-BY', 'bn' => 'bn-BD', 'bs' => 'bs-BA',
			'bg' => 'bg-BG', 'ca' => 'ca-ES', 'ceb' => 'ceb-PH', 'ny' => 'ny-MW', 'zh' => 'zh-CN',
			'zt' => 'zh-Hant', 'co' => 'co-FR', 'hr' => 'hr-HR', 'cs' => 'cs-CZ', 'da' => 'da-DK',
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
			'cy' => 'cy-GB', 'xh' => 'xh-ZA', 'yi' => 'yi-US', 'yo' => 'yo-NG', 'zu' => 'zu-ZA',
		];

		return $map[ $current_lang ] ?? $current_lang;
	}

	/**
	 * Apply a longest-key-first dictionary substitution to a free-text
	 * string (page title, schema name, breadcrumb labels), stopping at the
	 * first key that actually changes the string.
	 *
	 * @param string $text              Text to translate.
	 * @param array  $dictionary        Longest-first [original => translated] map.
	 * @param bool   $case_insensitive  Whether to match case-insensitively.
	 * @return string
	 */
	private static function translate_string( $text, $dictionary, $case_insensitive ) {
		if ( empty( $text ) ) {
			return $text;
		}

		$result = $text;
		foreach ( $dictionary as $orig => $trans ) {
			$prev   = $result;
			$result = $case_insensitive
				? str_ireplace( trim( $orig ), $trans, $result )
				: str_replace( trim( $orig ), $trans, $result );
			if ( $result !== $prev ) {
				break;
			}
		}

		return $result;
	}

	/**
	 * Merge translations + alt_translations into a single longest-key-first
	 * dictionary, for use with translate_string().
	 *
	 * @param array $translations     Regular content translations.
	 * @param array $alt_translations Metadata/alt translations.
	 * @return array
	 */
	private static function build_dictionary( $translations, $alt_translations ) {
		$all = array_merge( $translations, $alt_translations );
		uksort( $all, static function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		} );

		return $all;
	}

	// -------------------------------------------------------------------------
	// Filter registration
	// -------------------------------------------------------------------------

	/**
	 * og:url: GPTranslate always wins.
	 *
	 * The wpseo_opengraph_url filter is kept for normal pages, but on the
	 * front page Yoast's Indexable_Presentation can already have
	 * open_graph_url resolved (from the indexable's stored permalink)
	 * regardless of this filter, so an output-buffer safety net guarantees
	 * the tag is always corrected.
	 *
	 * @param string $translated_url Current translated page URL.
	 */
	private static function register_og_url_filters( $translated_url ) {
		add_filter( 'wpseo_opengraph_url', static function ( $url ) use ( $translated_url ) {
			return ! empty( $translated_url ) ? $translated_url : $url;
		}, 20 );

		if ( empty( $translated_url ) ) {
			return;
		}

		ob_start( static function ( $html ) use ( $translated_url ) {
			// [^>]* (not just an optional self-closing slash) because modern Yoast
			// appends extra attributes like class="yoast-seo-meta-tag" before the closing >.
			return preg_replace(
				'/<meta\s+property=["\']og:url["\']\s+content=["\'][^"\']*["\'][^>]*>/i',
				'<meta property="og:url" content="' . esc_attr( $translated_url ) . '" />',
				$html
			);
		} );
	}

	/**
	 * Canonical: GPTranslate always wins.
	 *
	 * @param string $translated_url Current translated page URL.
	 */
	private static function register_canonical_filter( $translated_url ) {
		add_filter( 'wpseo_canonical', static function ( $url ) use ( $translated_url ) {
			return ! empty( $translated_url ) ? $translated_url : $url;
		}, 20 );
	}

	/**
	 * Yoast page title.
	 *
	 * @param array $db_translations     Content translations dictionary.
	 * @param array $db_alt_translations Metadata translations dictionary.
	 */
	private static function register_title_filter( $db_translations, $db_alt_translations ) {
		$dictionary       = self::build_dictionary( $db_translations, $db_alt_translations );
		$case_insensitive = ! empty( self::$settings['serverside_translations_caseinsensitive'] );

		add_filter( 'wpseo_title', static function ( $title ) use ( $dictionary, $case_insensitive ) {
			if ( empty( $title ) ) {
				return $title;
			}
			return GPTranslate_Yoast_Integration::translate_string_public( $title, $dictionary, $case_insensitive );
		}, 20 );
	}

	/**
	 * Yoast meta description, Open Graph description and Twitter description.
	 *
	 * These are three separate, independent Yoast filters: when no SEO
	 * description is manually set, Yoast still generates an og:description
	 * (and a Twitter description) from the content excerpt via its own
	 * fallback, so each must be translated here too, not only through
	 * wpseo_metadesc.
	 *
	 * @param array $db_alt_translations Metadata translations dictionary (exact-key lookup).
	 */
	private static function register_description_filters( $db_alt_translations ) {
		$translate_desc = static function ( $desc ) use ( $db_alt_translations ) {
			if ( empty( $desc ) ) {
				return $desc;
			}
			return $db_alt_translations[ $desc ] ?? $desc;
		};

		add_filter( 'wpseo_metadesc', $translate_desc, 20 );
		add_filter( 'wpseo_opengraph_desc', $translate_desc, 20 );
		add_filter( 'wpseo_twitter_description', $translate_desc, 20 );
	}

	/**
	 * Yoast JSON-LD schema graph: url, @id, inLanguage, description, name,
	 * ReadAction targets, and the breadcrumb node (both its own @id and the
	 * page's cross-reference to it, plus its item labels).
	 *
	 * @param string $translated_url      Current translated page URL.
	 * @param string $bcp47_lang          BCP47 locale tag for inLanguage.
	 * @param array  $db_translations     Content translations dictionary.
	 * @param array  $db_alt_translations Metadata translations dictionary.
	 */
	private static function register_schema_filter( $translated_url, $bcp47_lang, $db_translations, $db_alt_translations ) {
		$page_piece_types = [
			'WebPage', 'CollectionPage', 'ItemPage', 'AboutPage', 'ContactPage',
			'ProfilePage', 'SearchResultsPage', 'Article', 'NewsArticle',
			'BlogPosting', 'TechArticle', 'FAQPage', 'QAPage',
		];

		// Longest-first dictionary reused for free-text fields (name, breadcrumb
		// labels) that aren't covered by the exact-match alt_translations lookup
		// used for description.
		$dictionary       = self::build_dictionary( $db_translations, $db_alt_translations );
		$case_insensitive = ! empty( self::$settings['serverside_translations_caseinsensitive'] );

		add_filter( 'wpseo_schema_graph', static function ( $pieces ) use ( $translated_url, $bcp47_lang, $db_alt_translations, $dictionary, $case_insensitive, $page_piece_types ) {
			foreach ( $pieces as &$piece ) {
				// @type can be a string or an array in some Yoast versions.
				$type = is_array( $piece['@type'] ?? null )
					? ( $piece['@type'][0] ?? '' )
					: ( $piece['@type'] ?? '' );

				if ( in_array( $type, $page_piece_types, true ) ) {
					// Fix url.
					if ( ! empty( $translated_url ) && array_key_exists( 'url', $piece ) ) {
						$piece['url'] = $translated_url;
					}

					// Fix @id only when it is the bare page URL (not a fragment reference like #website).
					if ( ! empty( $translated_url ) && ! empty( $piece['@id'] ) && strpos( $piece['@id'], '#' ) === false ) {
						$piece['@id'] = $translated_url;
					}

					// Fix the page's own reference to its breadcrumb node (a separate field from
					// the piece's own @id above), so it matches the BreadcrumbList's updated @id.
					if ( ! empty( $translated_url ) && ! empty( $piece['breadcrumb']['@id'] ) ) {
						$piece['breadcrumb']['@id'] = rtrim( $translated_url, '/' ) . '/#breadcrumb';
					}

					// Fix inLanguage.
					$piece['inLanguage'] = $bcp47_lang;

					// Fix description from alt_translations (exact key match).
					if ( isset( $piece['description'] ) && isset( $db_alt_translations[ $piece['description'] ] ) ) {
						$piece['description'] = $db_alt_translations[ $piece['description'] ];
					}

					// Fix name (e.g. "Pagina di esempio - Sito" used for the page's schema title).
					if ( isset( $piece['name'] ) ) {
						$piece['name'] = GPTranslate_Yoast_Integration::translate_string_public( $piece['name'], $dictionary, $case_insensitive );
					}

					// Fix ReadAction/potentialAction targets pointing at the untranslated URL.
					if ( ! empty( $translated_url ) && ! empty( $piece['potentialAction'] ) && is_array( $piece['potentialAction'] ) ) {
						foreach ( $piece['potentialAction'] as &$action ) {
							if ( isset( $action['target'] ) && is_array( $action['target'] ) ) {
								$action['target'] = array_fill( 0, count( $action['target'] ), $translated_url );
							}
						}
						unset( $action );
					}
				} elseif ( 'BreadcrumbList' === $type ) {
					// The breadcrumb @id is page-specific (unlike WebSite's #website), so it must
					// follow the translated page URL, not stay on the original-language one.
					if ( ! empty( $translated_url ) && ! empty( $piece['@id'] ) ) {
						$piece['@id'] = rtrim( $translated_url, '/' ) . '/#breadcrumb';
					}

					// Fix breadcrumb item labels (e.g. "Pagina di esempio" in the trail).
					if ( ! empty( $piece['itemListElement'] ) && is_array( $piece['itemListElement'] ) ) {
						foreach ( $piece['itemListElement'] as &$item ) {
							if ( isset( $item['name'] ) ) {
								$item['name'] = GPTranslate_Yoast_Integration::translate_string_public( $item['name'], $dictionary, $case_insensitive );
							}
						}
						unset( $item );
					}
				}
			}
			unset( $piece );

			return $pieces;
		}, 20 );
	}

	/**
	 * Public wrapper around translate_string(), needed because the schema
	 * and title filter closures above are static closures without access
	 * to private instance context across the class boundary once passed
	 * to add_filter().
	 *
	 * @param string $text             Text to translate.
	 * @param array  $dictionary       Longest-first [original => translated] map.
	 * @param bool   $case_insensitive Whether to match case-insensitively.
	 * @return string
	 */
	public static function translate_string_public( $text, $dictionary, $case_insensitive ) {
		return self::translate_string( $text, $dictionary, $case_insensitive );
	}
}
