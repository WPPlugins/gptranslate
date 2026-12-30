<?php
/**
 * GPTranslate Optimizer Compatibility
 *
 * Behaviour
 * ──────────
 * • Detects active JS/CSS optimizer plugins at boot time.
 * • If NO optimizer is found  → nothing happens, zero impact on existing code.
 * • If one or more optimizers ARE found → exclusion rules are registered
 *   automatically so they leave GPTranslate scripts untouched.
 * • Protects BOTH external script files AND inline scripts (wp_add_inline_script).
 *
 * No settings, no admin notices, no user interaction required.
 * Full backwards-compatibility: sites without optimizers are completely unaffected.
 * Only runs on frontend, never in wp-admin.
 *
 * Supported optimizers
 * ─────────────────────
 * WP Rocket, LiteSpeed Cache, Autoptimize, W3 Total Cache, WP Fastest Cache,
 * SG Optimizer, Hummingbird, FlyingPress, NitroPack, perfmatters,
 * Swift Performance (lite), WP-Optimize, Breeze (Cloudways),
 * Powered Cache, WP Speed of Light, WPSpeed, FastCache.
 *
 * @package GPTranslate
 * @since   2.27.5
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GPTranslate_Optimizer_Compat {

	// -------------------------------------------------------------------------
	// Protected asset lists
	// -------------------------------------------------------------------------

	/**
	 * WordPress script handles for EXTERNAL files that must NOT be optimised.
	 * These are processed via the script_loader_tag filter.
	 * Filterable via `gptranslate_optimizer_protected_handles`.
	 *
	 * @var string[]
	 */
	private static $protected_handles = [
		'gptranslate-main',
		'gptranslate-jsonrepair',
		'gptranslate-bstoast',
		'gptranslate-responsivevoice',
		'gptranslate-toast-dismiss',
	];

	/**
	 * Parent handles that have INLINE scripts attached via wp_add_inline_script().
	 * The wp_inline_script_tag filter uses these handles to protect inline blocks.
	 * WordPress outputs them as <script id="{handle}-js-{position}">…</script>.
	 *
	 * @var string[]
	 */
	private static $protected_inline_handles = [
		'gptranslate-main-inline',
		'gptranslate-js-specs',
		'gptranslate-js-language-strings',
		'gptranslate-js-word-leafones-excluded-language',
		'gptranslate-toast-dismiss',
	];

	/**
	 * Original script info captured in init_late() before optimizers process them.
	 * Used by the output buffer to replace corrupted minified bundles.
	 * Each entry: [ 'src' => url, 'type' => 'module'|'', 'attrs' => extra attributes string ]
	 *
	 * @var array<string,array>
	 */
	private static $original_script_tags = [];

	/**
	 * Partial URL patterns for GPTranslate JS files.
	 * Filterable via `gptranslate_optimizer_protected_js_patterns`.
	 *
	 * @var string[]
	 */
	private static $protected_js_patterns = [
		'plugins/gptranslate',
		'gptranslate.js',
		'jsonrepair',
		'toast.min.js',
		'responsivevoice.js',
	];

	/**
	 * Partial URL patterns for GPTranslate CSS files.
	 * Filterable via `gptranslate_optimizer_protected_css_patterns`.
	 *
	 * @var string[]
	 */
	private static $protected_css_patterns = [
		'plugins/gptranslate',
	];

	/**
	 * Content markers used to identify GPTranslate inline scripts.
	 *
	 * Optimizers that scan inline script CONTENT to decide whether to skip them
	 * (e.g. WP Rocket's rocket_excluded_inline_js_content, LiteSpeed's
	 * litespeed_optimize_js_inline_excludes, Autoptimize's noptimize filter)
	 * will match against these strings.
	 *
	 * Strategy: we use TWO layers of markers so that at least one always matches.
	 *
	 * Layer 1 – sourceURL identifiers
	 * WordPress automatically appends  //# sourceURL=<id>  to every inline script
	 * for debugging. These are the most reliable markers because they are unique
	 * to GPTranslate and appear in EVERY inline block regardless of configuration.
	 *
	 * Layer 2 – JS variable names
	 * Fallback for environments that strip the sourceURL comment during output.
	 *
	 * @var string[]
	 */
	private static $protected_inline_js_markers = [
		// Layer 1: sourceURL comment identifiers (added by WordPress to inline scripts)
		'gptranslate-main-inline-js-after',
		'gptranslate-js-specs-js-after',
		'gptranslate-js-language-strings-js-after',
		'gptranslate-js-word-leafones-excluded-language-js-after',
		'gptranslate-toast-dismiss-js-after',
		// Layer 2: distinctive JS variable names present in the inline scripts
		'gptServerSideLink',
		'gptServerSideLightLink',
		'gptRestSecret',
		'gptAjaxSecret',
		'gptLiveSite',
		'gptStorage',
		'gptranslateSettings',
		'PLG_GPTRANSLATE_TRANSLATING',
		'chatgptApiKeyConfigured',
		'chatgptWordsLeafnodesExcludedByLanguage',
	];

	/**
	 * Known optimizer plugins  [plugin-basename => display-name].
	 *
	 * @var array<string,string>
	 */
	private static $known_optimizers = [
		'wp-rocket/wp-rocket.php'                             => 'WP Rocket',
		'litespeed-cache/litespeed-cache.php'                 => 'LiteSpeed Cache',
		'autoptimize/autoptimize.php'                         => 'Autoptimize',
		'w3-total-cache/w3-total-cache.php'                   => 'W3 Total Cache',
		'wp-fastest-cache/wpFastestCache.php'                 => 'WP Fastest Cache',
		'sg-cachepress/sg-cachepress.php'                     => 'SG Optimizer',
		'sg-optimizer/sg-optimizer.php'                       => 'SG Optimizer',
		'hummingbird-performance/wp-hummingbird.php'          => 'Hummingbird',
		'wp-hummingbird/wp-hummingbird.php'                   => 'Hummingbird',
		'flying-press/flying-press.php'                       => 'FlyingPress',
		'nitropack/main.php'                                  => 'NitroPack',
		'perfmatters/perfmatters.php'                         => 'perfmatters',
		'asset-cleanup/asset-cleanup.php'                     => 'Asset CleanUp',
		'wp-asset-clean-up/wpacu.php'                         => 'Asset CleanUp',
		'swift-performance/performance.php'                   => 'Swift Performance',
		'swift-performance-lite/performance.php'              => 'Swift Performance Lite',
		'cachify/cachify.php'                                 => 'Cachify',
		'comet-cache/comet-cache.php'                         => 'Comet Cache',
		'wp-optimize/wp-optimize.php'                         => 'WP-Optimize',
		'breeze/breeze.php'                                   => 'Breeze (Cloudways)',
		'powered-cache/powered-cache.php'                     => 'Powered Cache',
		'seraphinite-accelerator/seraphinite-accelerator.php' => 'Seraphinite Accelerator',
		'wp-speed-of-light/wp-speed-of-light.php'            => 'WP Speed of Light',
		'wpspeed/wpspeed.php'                                 => 'WPSpeed',
		'fastcache-by-host-it/fastcache.php'                  => 'FastCache',
	];

	/** @var array<string,string> Optimizer plugins currently active on this site. */
	private static $detected_optimizers = [];

	// -------------------------------------------------------------------------
	// Bootstrap
	// -------------------------------------------------------------------------

	/**
	 * PHASE 1 – Early init: detect optimizers, register PHP-side exclusion filters,
	 * and start output buffer for inline script backup duplication.
	 *
	 * Called DIRECTLY at plugin load time (plugins_loaded), not inside any hook,
	 * so that PHP-side exclusion filters (rocket_excluded_inline_js_content, etc.)
	 * are in place before optimizers read them during their own boot.
	 *
	 * Also activates an output buffer that will detect if an optimizer modifies
	 * GPTranslate inline scripts (e.g., WP Rocket changing type to "text/rocketlazyloadscript")
	 * and injects a backup copy into <head> just after the opening tag, ensuring
	 * at least one copy always executes correctly.
	 *
	 * Skips wp-admin, WP-CLI, AJAX, XMLRPC and cron contexts where no HTML
	 * page is being rendered.
	 */
	public static function init_early() {
		// Never run in admin, CLI, background or non-HTML contexts.
		if ( is_admin() ) {
			return;
		}
		if ( ( defined( 'WP_CLI' )         && WP_CLI ) ||
			 ( defined( 'DOING_AJAX' )      && DOING_AJAX ) ||
			 ( defined( 'DOING_CRON' )      && DOING_CRON ) ||
			 ( defined( 'XMLRPC_REQUEST' )  && XMLRPC_REQUEST ) ) {
			return;
		}

		// Allow external code to extend the protected lists.
		self::$protected_handles        = apply_filters( 'gptranslate_optimizer_protected_handles',        self::$protected_handles );
		self::$protected_inline_handles = apply_filters( 'gptranslate_optimizer_protected_inline_handles', self::$protected_inline_handles );
		self::$protected_js_patterns    = apply_filters( 'gptranslate_optimizer_protected_js_patterns',    self::$protected_js_patterns );
		self::$protected_css_patterns   = apply_filters( 'gptranslate_optimizer_protected_css_patterns',   self::$protected_css_patterns );

		// Detect active optimizers.
		self::$detected_optimizers = self::detect_active_optimizers();

		// No optimizer active → nothing to do, zero impact on the site.
		if ( empty( self::$detected_optimizers ) ) {
			return;
		}

		// Register all PHP-side optimizer exclusion filters.
		self::register_all_exclusions();

		// Start the outermost output buffer RIGHT NOW (plugins_loaded time).
		// All optimizer ob_start() calls happen later and are nested inside ours.
		// The callback fires at PHP termination with the fully-processed HTML.
		ob_start( [ __CLASS__, 'fix_inline_scripts_in_buffer' ] );
	}

	/**
	 * PHASE 2 – Late init: register HTML tag-manipulation filters.
	 *
	 * Hooked into wp_enqueue_scripts at priority 999 so it runs AFTER
	 * GPTranslate's own enqueue logic (page inclusions/exclusions, etc.).
	 * Bails immediately if gptranslate-main is not enqueued on this page,
	 * keeping zero overhead on pages where GPTranslate is inactive.
	 */
	public static function init_late() {
		if ( is_admin() ) {
			return;
		}

		// Scripts not enqueued on this page → no HTML to protect.
		if ( ! wp_script_is( 'gptranslate-main', 'enqueued' ) ) {
			return;
		}

		// No optimizer detected in Phase 1 → nothing to do.
		if ( empty( self::$detected_optimizers ) ) {
			return;
		}

		// Capture original script info BEFORE any optimizer can bundle/modify them.
		// These are used by the output buffer to replace corrupted optimizer bundles.
		// NOTE: type="module" and defer are added via script_loader_tag filter in
		// gptranslate.php, NOT via wp_script_add_data(), so we must hard-code them.
		$module_handles = [ 'gptranslate-main', 'gptranslate-jsonrepair', 'gptranslate-bstoast' ];
		$defer_handles  = [ 'gptranslate-responsivevoice' ];

		global $wp_scripts;
		foreach ( self::$protected_handles as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) && isset( $wp_scripts->registered[ $handle ] ) ) {
				$reg = $wp_scripts->registered[ $handle ];
				$src = $reg->src;
				if ( ! empty( $src ) ) {
					// Build the full URL with version query string
					$ver = $reg->ver ? $reg->ver : get_bloginfo( 'version' );
					$src_versioned = add_query_arg( 'ver', $ver, $src );
					// Determine type and loading strategy from known handle lists
					$type     = in_array( $handle, $module_handles, true ) ? 'module' : '';
					$strategy = in_array( $handle, $defer_handles, true ) ? 'defer' : '';
					// For gptranslate-main, capture data-gt-* attributes
					$extra_attrs = '';
					if ( 'gptranslate-main' === $handle ) {
						$raw_uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
						$raw_host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
						$orig_url   = esc_url_raw( wp_unslash( $raw_uri ) );
						$orig_domain = preg_replace( '/[^a-z0-9.-]/i', '', sanitize_text_field( wp_unslash( $raw_host ) ) );
						$extra_attrs = ' data-gt-orig-url="' . esc_attr( $orig_url ) . '"'
							. ' data-gt-orig-domain="' . esc_attr( $orig_domain ) . '"'
							. ' data-gt-widget-id="1"';
					}
					self::$original_script_tags[ $handle ] = [
						'src'        => $src_versioned,
						'type'       => $type,
						'strategy'   => $strategy,
						'extra_attrs' => $extra_attrs,
					];
				}
			}
		}

		// Protect EXTERNAL script file tags via script_loader_tag.
		add_filter( 'script_loader_tag', [ __CLASS__, 'add_protection_attributes' ], 20, 2 );

		// Protect INLINE script blocks via wp_inline_script_tag (WP 5.7+).
		// Safe to register unconditionally: silently ignored on older WP versions.
		add_filter( 'wp_inline_script_tag', [ __CLASS__, 'add_inline_protection_attributes' ], 20, 4 );
	}

	// -------------------------------------------------------------------------
	// Detection
	// -------------------------------------------------------------------------

	/**
	 * Return the subset of $known_optimizers that are currently active.
	 *
	 * @return array<string,string>
	 */
	private static function detect_active_optimizers() {
		$active = (array) get_option( 'active_plugins', [] );

		if ( is_multisite() ) {
			$network = array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) );
			$active  = array_merge( $active, $network );
		}

		$detected = [];
		foreach ( self::$known_optimizers as $basename => $name ) {
			if ( in_array( $basename, $active, true ) ) {
				$detected[ $basename ] = $name;
			}
		}

		return $detected;
	}

	// -------------------------------------------------------------------------
	// Exclusion registration – dispatcher
	// -------------------------------------------------------------------------

	private static function register_all_exclusions() {
		$active = array_keys( self::$detected_optimizers );

		$map = [
			'wp-rocket/wp-rocket.php'                    => 'register_wp_rocket',
			'litespeed-cache/litespeed-cache.php'        => 'register_litespeed',
			'autoptimize/autoptimize.php'                => 'register_autoptimize',
			'w3-total-cache/w3-total-cache.php'          => 'register_w3tc',
			'wp-fastest-cache/wpFastestCache.php'        => 'register_wp_fastest_cache',
			'sg-cachepress/sg-cachepress.php'            => 'register_sgo',
			'sg-optimizer/sg-optimizer.php'              => 'register_sgo',
			'hummingbird-performance/wp-hummingbird.php' => 'register_hummingbird',
			'wp-hummingbird/wp-hummingbird.php'          => 'register_hummingbird',
			'flying-press/flying-press.php'              => 'register_flyingpress',
			'nitropack/main.php'                         => 'register_nitropack',
			'perfmatters/perfmatters.php'                => 'register_perfmatters',
			'swift-performance/performance.php'          => 'register_swift',
			'swift-performance-lite/performance.php'     => 'register_swift',
			'wp-optimize/wp-optimize.php'                => 'register_wp_optimize',
			'breeze/breeze.php'                          => 'register_breeze',
			'powered-cache/powered-cache.php'            => 'register_powered_cache',
			'wp-speed-of-light/wp-speed-of-light.php'   => 'register_wpspeedoflight',
			'wpspeed/wpspeed.php'                        => 'register_wpspeed',
			'fastcache-by-host-it/fastcache.php'         => 'register_wpspeed',
		];

		$already_called = [];
		foreach ( $map as $basename => $method ) {
			if ( in_array( $basename, $active, true ) && ! in_array( $method, $already_called, true ) ) {
				self::$method();
				$already_called[] = $method;
			}
		}
	}

	// -------------------------------------------------------------------------
	// Per-optimizer exclusion methods
	// -------------------------------------------------------------------------

	private static function register_wp_rocket() {
		$js      = self::$protected_js_patterns;
		$css     = self::$protected_css_patterns;
		$markers = self::$protected_inline_js_markers;

		// Build the list of inline script tag IDs from the protected inline handles.
		// WP Rocket's Delay JS scanner processes the full HTML output and matches
		// patterns against the entire <script> tag, including the id="…" attribute.
		// Adding these IDs to rocket_delay_js_exclusions prevents the scanner from
		// converting inline GPTranslate scripts to type="text/rocketlazyloadscript".
		$inline_tag_ids = array_map(
			static fn( $h ) => $h . '-js-after',
			self::$protected_inline_handles
		);

		// External file exclusions.
		add_filter( 'rocket_exclude_js',          static fn( $l ) => array_unique( array_merge( (array) $l, $js ) ) );
		add_filter( 'rocket_exclude_defer_js',    static fn( $l ) => array_unique( array_merge( (array) $l, $js ) ) );
		add_filter( 'rocket_exclude_async_js',    static fn( $l ) => array_unique( array_merge( (array) $l, $js ) ) );
		add_filter( 'rocket_exclude_css',         static fn( $l ) => array_unique( array_merge( (array) $l, $css ) ) );

		// Delay JS exclusions: covers both external files (by src pattern) AND
		// inline script tags (by id attribute pattern, matched in full HTML).
		add_filter( 'rocket_delay_js_exclusions', static fn( $l ) => array_unique( array_merge( (array) $l, $js, $inline_tag_ids ) ) );

		// Content-based inline exclusions (combine/minify features).
		// rocket_excluded_inline_js_content matches against the CONTENT of inline
		// scripts. We supply both the //# sourceURL identifiers (Layer 1) and
		// the JS variable names (Layer 2) so at least one always matches.
		add_filter( 'rocket_excluded_inline_js_content', static fn( $l ) => array_unique( array_merge( (array) $l, $markers ) ) );
	}

	private static function register_litespeed() {
		$js      = self::$protected_js_patterns;
		$css     = self::$protected_css_patterns;
		$markers = self::$protected_inline_js_markers;

		// litespeed_optimize_js_excludes handles BOTH external JS files (matched against src URL)
		// AND inline scripts (matched against inline script content) - see optimize.cls.php line 908 vs 939.
		// litespeed_optimize_js_inline_excludes does NOT exist in LiteSpeed Cache.
		add_filter( 'litespeed_optimize_js_excludes',       static fn( $l ) => array_unique( array_merge( (array) $l, $js, $markers ) ) );
		add_filter( 'litespeed_optimize_js_defer_excludes', static fn( $l ) => array_unique( array_merge( (array) $l, $js, $markers ) ) );
		add_filter( 'litespeed_optimize_css_excludes',      static fn( $l ) => array_unique( array_merge( (array) $l, $css ) ) );
		add_filter( 'litespeed_localres_url_excludes',      static fn( $l ) => array_unique( array_merge( (array) $l, $js ) ) );
	}

	private static function register_autoptimize() {
		$js_str  = implode( ',', self::$protected_js_patterns );
		$css_str = implode( ',', self::$protected_css_patterns );

		add_filter( 'autoptimize_filter_js_exclude',  static fn( $x ) => $x . ',' . $js_str );
		add_filter( 'autoptimize_filter_css_exclude', static fn( $x ) => $x . ',' . $css_str );

		// For inline scripts: if the tag contains any known marker, skip optimisation.
		add_filter( 'autoptimize_filter_js_noptimize', static function ( $nopt, $tag ) {
			foreach ( self::$protected_inline_js_markers as $marker ) {
				if ( strpos( $tag, $marker ) !== false ) {
					return true;
				}
			}
			return $nopt;
		}, 10, 2 );
	}

	private static function register_w3tc() {
		add_filter( 'w3tc_minify_js_do_tag_minification', static function ( $do, $tag ) {
			foreach ( self::$protected_js_patterns as $p ) {
				if ( strpos( $tag, $p ) !== false ) {
					return false;
				}
			}
			// Also protect inline blocks by their content markers.
			foreach ( self::$protected_inline_js_markers as $marker ) {
				if ( strpos( $tag, $marker ) !== false ) {
					return false;
				}
			}
			return $do;
		}, 10, 3 );

		add_filter( 'w3tc_minify_css_do_tag_minification', static function ( $do, $tag ) {
			foreach ( self::$protected_css_patterns as $p ) {
				if ( strpos( $tag, $p ) !== false ) {
					return false;
				}
			}
			return $do;
		}, 10, 3 );
	}

	private static function register_wp_fastest_cache() {
		add_filter( 'wpfc_js_exclude', static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_js_patterns ) ) );
	}

	private static function register_sgo() {
		$handles     = self::$protected_handles;
		$css_handles = [ 'gptranslate-bootstrap-style', 'gptranslate-dynamic-css' ];
		$js_paths    = self::$protected_js_patterns;
		$markers     = self::$protected_inline_js_markers;
		
		// JS combination: sgo_javascript_combine_exclude takes WP script handles (converted
		// internally to relative URLs for exact-match exclusion). Belt-and-suspenders: also
		// add sgo_javascript_combine_excluded_internal_paths which does a strpos() match
		// against the full src URL, catching edge cases where the handle lookup may differ.
		add_filter( 'sgo_javascript_combine_exclude',                 static fn( $l ) => array_unique( array_merge( (array) $l, $handles ) ) );
		add_filter( 'sgo_javascript_combine_excluded_internal_paths', static fn( $l ) => array_unique( array_merge( (array) $l, $js_paths ) ) );
		add_filter( 'sgo_javascript_combine_excluded_inline_content', static fn( $l ) => array_unique( array_merge( (array) $l, $markers ) ) );
		
		// JS minification and async: both filters take WP script handles (in_array check).
		add_filter( 'sgo_js_minify_exclude', static fn( $l ) => array_unique( array_merge( (array) $l, $handles ) ) );
		add_filter( 'sgo_js_async_exclude',  static fn( $l ) => array_unique( array_merge( (array) $l, $handles ) ) );
		
		// CSS combination and minification: both filters take WP style handles.
		add_filter( 'sgo_css_combine_exclude', static fn( $l ) => array_unique( array_merge( (array) $l, $css_handles ) ) );
		add_filter( 'sgo_css_minify_exclude',  static fn( $l ) => array_unique( array_merge( (array) $l, $css_handles ) ) );
	}

	private static function register_hummingbird() {
		$handles = self::$protected_handles;
		add_filter( 'wphb_minify_resource', static function ( $minify, $handle, $type ) use ( $handles ) {
			if ( $type === 'scripts' && in_array( $handle, $handles, true ) ) {
				return false;
			}
			return $minify;
		}, 10, 3 );
	}

	private static function register_flyingpress() {
		$js  = self::$protected_js_patterns;
		$css = self::$protected_css_patterns;

		add_filter( 'flying_press_exclude_js_defer',   static fn( $l ) => array_unique( array_merge( (array) $l, $js ) ) );
		add_filter( 'flying_press_exclude_js_delay',   static fn( $l ) => array_unique( array_merge( (array) $l, $js ) ) );
		add_filter( 'flying_press_exclude_js_minify',  static fn( $l ) => array_unique( array_merge( (array) $l, $js ) ) );
		add_filter( 'flying_press_exclude_css_minify', static fn( $l ) => array_unique( array_merge( (array) $l, $css ) ) );
	}

	private static function register_nitropack() {
		// data-nitro-exclude attribute is added by add_protection_attributes()
		// and add_inline_protection_attributes().
		add_filter( 'nitropack_js_exclude_list',  static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_js_patterns ) ) );
		add_filter( 'nitropack_css_exclude_list', static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_css_patterns ) ) );
	}

	private static function register_perfmatters() {
		add_filter( 'perfmatters_delay_js_exclusions', static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_js_patterns ) ) );
	}

	private static function register_swift() {
		add_filter( 'swift_performance_exclude_js',  static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_js_patterns ) ) );
		add_filter( 'swift_performance_exclude_css', static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_css_patterns ) ) );
	}

	private static function register_wp_optimize() {
		// WP-Optimize reads exclusions from the 'exclude_js' and 'exclude_css' keys
		// inside the 'wpo_minify_config' option. Filters are unreliable because of
		// internal caching, so we write our patterns DIRECTLY into the saved config.
		// This runs once: subsequent loads skip because the patterns are already there.
		$option_name = is_multisite() ? 'wpo_minify_config' : 'wpo_minify_config';
		$getter      = is_multisite() ? 'get_site_option' : 'get_option';
		$setter      = is_multisite() ? 'update_site_option' : 'update_option';

		$config = call_user_func( $getter, $option_name, [] );
		if ( ! is_array( $config ) ) {
			$config = [];
		}

		$changed = false;

		// --- JS exclusions ---
		$exclude_js = isset( $config['exclude_js'] ) ? $config['exclude_js'] : '';
		foreach ( self::$protected_js_patterns as $pattern ) {
			if ( stripos( $exclude_js, $pattern ) === false ) {
				$exclude_js .= ( ! empty( $exclude_js ) ? "\n" : '' ) . $pattern;
				$changed = true;
			}
		}
		$config['exclude_js'] = $exclude_js;

		// --- CSS exclusions ---
		$exclude_css = isset( $config['exclude_css'] ) ? $config['exclude_css'] : '';
		foreach ( self::$protected_css_patterns as $pattern ) {
			if ( stripos( $exclude_css, $pattern ) === false ) {
				$exclude_css .= ( ! empty( $exclude_css ) ? "\n" : '' ) . $pattern;
				$changed = true;
			}
		}
		$config['exclude_css'] = $exclude_css;

		// Only write to DB if we actually added something new.
		if ( $changed ) {
			call_user_func( $setter, $option_name, $config );
			// Purge WP-Optimize minify cache so new exclusions take effect immediately.
			if ( class_exists( 'WP_Optimize_Minify_Cache_Functions' ) ) {
				WP_Optimize_Minify_Cache_Functions::reset();
			}
		}
	}

	private static function register_breeze() {
		add_filter( 'breeze_get_option', static function ( $value, $option_name ) {
			$js_opts  = [ 'breeze-js-excl', 'breeze-defer-js-excl' ];
			$css_opts = [ 'breeze-css-excl' ];

			if ( in_array( $option_name, $js_opts, true ) ) {
				if ( ! is_array( $value ) ) {
					$value = array_filter( array_map( 'trim', explode( ',', (string) $value ) ) );
				}
				return array_unique( array_merge( $value, self::$protected_js_patterns ) );
			}
			if ( in_array( $option_name, $css_opts, true ) ) {
				if ( ! is_array( $value ) ) {
					$value = array_filter( array_map( 'trim', explode( ',', (string) $value ) ) );
				}
				return array_unique( array_merge( $value, self::$protected_css_patterns ) );
			}
			return $value;
		}, 10, 2 );
	}

	private static function register_powered_cache() {
		add_filter( 'powered_cache_js_exclude_list',  static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_js_patterns ) ) );
		add_filter( 'powered_cache_css_exclude_list', static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_css_patterns ) ) );
	}

	private static function register_wpspeedoflight() {
		add_filter( 'wpsol_js_exclude', static fn( $l ) => array_unique( array_merge( (array) $l, self::$protected_js_patterns ) ) );
	}

	private static function register_wpspeed() {
		// WPSpeed / FastCache honour data-no-optimize / data-no-minify attributes
		// added by add_protection_attributes() and add_inline_protection_attributes().
		// No additional PHP filter needed.
	}

	// -------------------------------------------------------------------------
	// HTML attribute protection – EXTERNAL scripts (script_loader_tag)
	// -------------------------------------------------------------------------

	/**
	 * Inject protective data-attributes into every GPTranslate external <script> tag.
	 *
	 *  data-cfasync="false"        → Cloudflare Rocket Loader: skip this script
	 *  data-no-rocketlazyload="1"  → WP Rocket: do not delay this script
	 *  data-no-defer="1"           → generic: do not defer
	 *  data-no-minify="1"          → generic / WP Fastest Cache: do not minify
	 *  data-no-optimize="1"        → WPSpeed, FastCache, output-buffer parsers
	 *  data-nitro-exclude          → NitroPack: exclude from optimisation
	 *
	 * Only registered when at least one optimizer is detected (see init()).
	 * Runs at priority 20, after the existing GPTranslate filter at priority 10.
	 *
	 * @param string $tag    Full <script …></script> HTML.
	 * @param string $handle Registered script handle.
	 * @return string
	 */
	public static function add_protection_attributes( $tag, $handle ) {
		if ( ! in_array( $handle, self::$protected_handles, true ) ) {
			return $tag;
		}

		// Idempotent – skip if already marked.
		if ( strpos( $tag, 'data-cfasync' ) !== false ) {
			return $tag;
		}

		$attrs = 'data-cfasync="false" data-no-rocketlazyload="1" data-no-defer="1" data-no-minify="1" data-no-optimize="1" data-nitro-exclude';

		return preg_replace( '/<script\b/', '<script ' . $attrs, $tag, 1 );
	}

	// -------------------------------------------------------------------------
	// HTML attribute protection – INLINE scripts (wp_inline_script_tag)
	// -------------------------------------------------------------------------

	/**
	 * Inject protective data-attributes into GPTranslate inline <script> blocks.
	 *
	 * WordPress outputs inline scripts added via wp_add_inline_script() as
	 * separate <script id="{handle}-js-{position}">…</script> tags.
	 * This filter (available since WP 6.3) lets us add attributes to those tags.
	 *
	 * Optimizers like WP Rocket can change these to
	 *   <script type="text/rocketlazyloadscript">
	 * which delays execution and causes "variable is not defined" errors in the
	 * main GPTranslate JS. Adding the protective attributes prevents this.
	 *
	 *  data-cfasync="false"        → Cloudflare Rocket Loader
	 *  data-no-rocketlazyload="1"  → WP Rocket Delay JS: skip inline block
	 *  data-no-defer="1"           → generic
	 *  data-no-minify="1"          → generic / WP Fastest Cache
	 *  data-no-optimize="1"        → WPSpeed, FastCache, output-buffer parsers
	 *  data-nitro-exclude          → NitroPack
	 *
	 * @param string $tag      Full <script …>…</script> HTML for the inline block.
	 * @param string $handle   Parent script handle (e.g. 'gptranslate-main').
	 * @param string $code     The inline JavaScript code (unused here).
	 * @param string $position 'before' or 'after' (unused here).
	 * @return string
	 */
	public static function add_inline_protection_attributes( $tag, $handle, $code, $position ) {
		if ( ! in_array( $handle, self::$protected_inline_handles, true ) ) {
			return $tag;
		}

		// Idempotent – skip if already marked.
		if ( strpos( $tag, 'data-cfasync' ) !== false ) {
			return $tag;
		}

		$attrs = 'data-cfasync="false" data-no-rocketlazyload="1" data-no-defer="1" data-no-minify="1" data-no-optimize="1" data-nitro-exclude';

		return preg_replace( '/<script\b/', '<script ' . $attrs, $tag, 1 );
	}

	// -------------------------------------------------------------------------
	// Output-buffer fix for inline scripts: backup duplication in <head>
	// -------------------------------------------------------------------------

	/**
	 * Output-buffer callback: duplicates GPTranslate inline scripts in <head> for backup.
	 *
	 * Strategy: If any optimizer has modified inline script tags (e.g., WP Rocket
	 * converting type="text/javascript" to type="text/rocketlazyloadscript"), inject
	 * a backup copy of the original scripts just after the <head> tag opening.
	 *
	 * This ensures at least one copy always executes correctly, even if optimizers
	 * mangle the originals.
	 *
	 * Algorithm:
	 *   1. Fast-path: if "gptranslate" is not in the HTML, return immediately.
	 *   2. Extract all <script id="gptranslate-*-js-after">…</script> blocks.
	 *   3. If found, inject them just after <head> opening tag (wrapped in a comment).
	 *   4. Return the modified HTML.
	 *
	 * @param  string $html The full HTML of the page after all other processing.
	 * @return string       The HTML with backup inline scripts injected into <head>.
	 */
	public static function fix_inline_scripts_in_buffer( $html ) {
		// Fast-path: nothing to do if our scripts are not present.
		if ( empty( $html ) || strpos( $html, 'gptranslate' ) === false ) {
			return $html;
		}

		// Build the pattern from protected inline handles.
		// The tag ids WordPress generates are "{handle}-js-after".
		$ids = array_map(
			static fn( $h ) => $h . '-js-after',
			self::$protected_inline_handles
		);

		$ids_regex = implode(
			'|',
			array_map( static fn( $id ) => preg_quote( $id, '/' ), $ids )
		);

		// Extract all GPTranslate inline script blocks.
		// Pattern matches regardless of whether an optimizer has modified the type attribute.
		$inline_scripts = [];
		preg_match_all(
			'/<script\b[^>]*?\bid="(?:' . $ids_regex . ')"[^>]*?>(.*?)<\/script>/is',
			$html,
			$matches,
			PREG_OFFSET_CAPTURE
		);

		// Inline script backup: only if we found any inline scripts to copy
		if ( ! empty( $matches[0] ) ) {
			foreach ( $matches[0] as $key => $match ) {
				$full_tag       = $match[0];
				$script_content = $matches[1][ $key ][0];
				// Extract the id attribute to preserve it in backup
				if ( preg_match( '/\bid=["\']([^"\']*)["\']/', $full_tag, $id_match ) ) {
					$inline_scripts[] = '<script type="text/javascript" data-cfasync="false" data-no-rocketlazyload="1" data-no-defer="1" data-no-minify="1" data-no-optimize="1" data-nitro-exclude id="' . esc_attr( $id_match[1] ) . '-backup">' . $script_content . '</script>';
				}
			}

			if ( ! empty( $inline_scripts ) ) {
				$backup_html = implode( "\n", $inline_scripts );
				$injection   = "\n<!-- GPTranslate inline scripts optimizer compatibility -->\n" . $backup_html . "\n";
				$html        = preg_replace_callback(
					'/<head\b[^>]*>/i',
					static function ( $m ) use ( $injection ) {
						return $m[0] . $injection;
					},
					$html,
					1
				);
			}
		}

		// Fix WP Rocket lazyrender on GPTranslate wrapper: remove data-wpr-lazyrender attribute
		// WP Rocket adds data-wpr-lazyrender="1" which triggers content-visibility: auto via CSS,
		// deferring rendering until viewport entry. But GPTranslate float switcher must be
		// visible immediately (floating widget, not viewport-dependent).
		$html = preg_replace_callback(
			'/<div\b[^>]*\bid="gpt-wrapper"[^>]*>/i',
			static function ( $m ) {
				return preg_replace( '/\s*data-wpr-lazyrender="[^"]*"/', '', $m[0] );
			},
			$html,
			1
		);

		// WP-Optimize fix: REMOVE minified bundles that contain GPTranslate code and
		// RE-INJECT the original unmodified script files.
		// WP-Optimize bundles gptranslate.js (ES6 module) into its minified files,
		// breaking the import statements. We detect these corrupted bundles by name
		// pattern and replace them with the original script tags.
		$html = self::fix_wpo_bundles( $html );

		return $html;
	}

	/**
	 * Remove WP-Optimize minified bundles that contain GPTranslate code and
	 * re-inject the original GPTranslate script files.
	 *
	 * WP-Optimize creates files like "wpo-minify-gptranslate-jsonrepair-*.min.js"
	 * which break ES6 module imports. This method:
	 * 1. Finds all <script> tags pointing to wpo-minify files with "gptranslate" in the name
	 * 2. REMOVES them from the HTML
	 * 3. Injects the original GPTranslate script files (captured in init_late) before </body>
	 *
	 * @param string $html The HTML buffer.
	 * @return string Modified HTML.
	 */
	private static function fix_wpo_bundles( $html ) {
		// Quick check: skip if no WP-Optimize bundles or no captured URLs
		if ( strpos( $html, 'wpo-minify' ) === false ) {
			return $html;
		}

		// Find and REMOVE <script> tags pointing to WP-Optimize bundles that contain GPTranslate
		// Pattern: <script ... src="...wpo-minify...gptranslate...min.js..."></script>
		$removed = false;
		$html = preg_replace_callback(
			'/<script\b[^>]*\bsrc="[^"]*wpo-minify[^"]*"[^>]*>\s*<\/script>/i',
			static function ( $m ) use ( &$removed ) {
				// Only remove bundles that contain "gptranslate" in the filename
				if ( stripos( $m[0], 'gptranslate' ) !== false ) {
					$removed = true;
					return '<!-- GPTranslate: removed corrupted WP-Optimize bundle -->';
				}
				return $m[0]; // Leave non-GPTranslate bundles untouched
			},
			$html
		);

		// If we removed any bundles, re-inject the original GPTranslate script files
		if ( $removed && ! empty( self::$original_script_tags ) ) {
			$injection = "\n<!-- GPTranslate: original scripts re-injected (WP-Optimize compatibility) -->\n";
			foreach ( self::$original_script_tags as $handle => $info ) {
				$src         = $info['src'];
				$type        = $info['type'];
				$strategy    = $info['strategy'];
				$extra_attrs = isset( $info['extra_attrs'] ) ? $info['extra_attrs'] : '';
				// Build the script tag with all original attributes
				$tag = '<script';
				if ( ! empty( $type ) ) {
					$tag .= ' type="' . esc_attr( $type ) . '"';
				}
				$tag .= ' src="' . esc_attr( $src ) . '"';
				$tag .= ' id="' . esc_attr( $handle ) . '-js"';
				if ( 'defer' === $strategy ) {
					$tag .= ' defer';
				} elseif ( 'async' === $strategy ) {
					$tag .= ' async';
				}
				$tag .= $extra_attrs;
				$tag .= '></script>';
				$injection .= $tag . "\n";
			}

			// Inject before </body>
			if ( preg_match( '/<\/body\s*>/i', $html ) ) {
				$html = preg_replace( '/(<\/body\s*>)/i', $injection . '$1', $html, 1 );
			}
		}

		return $html;
	}

	// -------------------------------------------------------------------------
	// Public accessors (useful for debugging / third-party code)
	// -------------------------------------------------------------------------

	/** @return array<string,string> */
	public static function get_detected_optimizers() {
		return self::$detected_optimizers;
	}

	/** @return string[] */
	public static function get_protected_handles() {
		return self::$protected_handles;
	}

	/** @return string[] */
	public static function get_protected_inline_handles() {
		return self::$protected_inline_handles;
	}

	/** @return string[] */
	public static function get_protected_js_patterns() {
		return self::$protected_js_patterns;
	}

	/** @return string[] */
	public static function get_protected_inline_js_markers() {
		return self::$protected_inline_js_markers;
	}
}
