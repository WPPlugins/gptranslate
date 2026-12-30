<?php
/*
 Plugin Name: GPTranslate
 Plugin URI: https://gptranslate.storejextensions.org/
 Description: GPTranslate for Wordpress is the revolutionary multilanguage solution to automatically translate your Wordpress website thanks to the power of Artificial Intelligence like ChatGPT, Deepseek, Gemini,  Claude, DeepL and more. GPTranslate FREE installed. GPTranslate Free: ready to translate.
 Author: JExtensions Store
 Version: 2.36.2
 Author URI: https://storejextensions.org
 License: GPLv2 or later
 License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

if (!defined('ABSPATH')) exit;

require_once plugin_dir_path(__FILE__) . 'includes/class-gptranslate-optimizer-compat.php';

class GPTranslate {
    private static $instance = null;
    private $table_name;
    private $version;

    /**
     * How long (in seconds) server-side translation can stay disabled by a crawl
     * before it is considered stuck (crawl interrupted/tab closed) and self-heals.
     */
    const SERVERSIDE_TRANSLATIONS_SELFHEAL_SECONDS = 900;

    /**
     * Re-enables serverside_translations directly in the plugin options when a crawl
     * (manual or auto-crawl-on-publish) has left it disabled for longer than
     * SERVERSIDE_TRANSLATIONS_SELFHEAL_SECONDS without ever calling the restore step.
     *
     * @param array $settings Current plugin options (already loaded for this request)
     * @return array Updated settings, reflecting the re-enabled state
     */
    private function reenable_serverside_translations_after_stale_crawl($settings) {
    	$option_name = 'gptranslate_options';
    	$options = get_option($option_name, array());
    	if (!is_array($options)) {
    		$options = array();
    	}
    	
    	$options['serverside_translations'] = '1';
    	update_option($option_name, $options);
    	
    	// The crawl-disabled timestamp lives in its own dedicated option (not inside
    	// gptranslate_options), so it can't be wiped out if the admin saves the settings
    	// form while a crawl is running.
    	delete_option('gptranslate_serverside_disabled_at');
    	
    	// Update the in-memory copy too, so the current page load already benefits from the self-heal
    	$settings['serverside_translations'] = '1';
    	
    	return $settings;
    }

    private function isSelected($current, $value) {
    	return selected($current, $value, false);
    }

    private function getCustomUrlPrefixReverseMap() {
    	$opts = get_option('gptranslate_options', []);
    	$reverse = [];
    	foreach (explode(',', $opts['custom_url_prefixes'] ?? '') as $mapping) {
    		$parts = explode(':', trim($mapping));
    		if (count($parts) === 2) {
    			$from = strtolower(trim($parts[0]));
    			$to   = strtolower(trim($parts[1]));
    			if ($from && $to) $reverse[$to] = $from;
    		}
    	}
    	return $reverse;
    }

    public static $pluginVersion = '2.36.2';
    
	/**
	 * Class constructor and settings inizializer with register_setting it's the main entry point
	 *
	 * @access public
	 */
	public function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'gptranslate';

		$this->version = '2.36.2';
		
		$settings = get_option ( 'gptranslate_options', [ ] );

		// Server-side plugin exclusion/inclusion check for frontend pages
		if (! is_admin ()) {
			$page_inclusions_raw = $settings ['page_inclusions'] ?? '';
			$page_exclusions_raw = $settings ['page_exclusions'] ?? '';

			// If page_inclusions is set, it takes priority over page_exclusions
			if (! empty ( $page_inclusions_raw )) {

				// Normalize input: newlines -> commas, collapse multiple commas
				$inclusion_patterns = explode ( ',', trim ( preg_replace ( '/,+/', ',', str_ireplace ( [
						"\r",
						"\n"
				], ',', $page_inclusions_raw ) ), ',' ) );

				// Normalize current request URI (PATH ONLY)
				$request_uri = $_SERVER ['REQUEST_URI'] ?? '/';
				$request_path = parse_url ( $request_uri, PHP_URL_PATH ) ?: '/';
				$request_path = '/' . trim ( $request_path, '/' );

				// Split path into segments
				$path_segments = array_values ( array_filter ( explode ( '/', trim ( $request_path, '/' ) ) ) );

				// Remove subfolder installation segment if configured
				if (! empty ( $settings ['subfolder_installation'] ) && ! empty ( $path_segments )) {
					array_shift ( $path_segments );
				}

				// Remove language slug if present (use configured languages)
				$languages = (isset ( $settings ['languages'] ) && is_array ( $settings ['languages'] )) ? array_map ( 'strtolower', $settings ['languages'] ) : [ ];

				if (! empty ( $path_segments ) && in_array ( strtolower ( $path_segments [0] ), $languages, true )) {
					array_shift ( $path_segments );
				}

				// HOME detection:
				// After removing subfolder + language, nothing left = HOME
				$is_home_request = empty ( $path_segments );

				// Check if current page is explicitly INCLUDED
				$page_is_included = false;

				// 1) Explicit HOME inclusion via "home" or "/"
				if ($is_home_request) {
					foreach ( $inclusion_patterns as $pattern ) {
						$pattern = strtolower ( trim ( $pattern ) );
						if ($pattern === 'home' || $pattern === '/') {
							$page_is_included = true;
							break;
						}
					}
				}

				// 2) Normal URL-based inclusion (full URL substring match)
				if (! $page_is_included) {
					$current_url = esc_url_raw ( ((! empty ( $_SERVER ['HTTPS'] ) && $_SERVER ['HTTPS'] !== 'off') ? 'https://' : 'http://') . ($_SERVER ['HTTP_HOST'] ?? '') . $request_uri );

					foreach ( $inclusion_patterns as $pattern ) {
						$pattern = trim ( $pattern );

						// Skip empty and home patterns (already handled)
						if ($pattern === '' || $pattern === '/' || strtolower ( $pattern ) === 'home') {
							continue;
						}

						// Case-insensitive substring match
						if (stripos ( $current_url, $pattern ) !== false) {
							$page_is_included = true;
							break;
						}
					}
				}

				// If page is not included, skip plugin execution
				if (! $page_is_included) {
					return;
				}

			} else if (! empty ( $page_exclusions_raw )) {
				// If page_inclusions is empty, use page_exclusions logic

				// Normalize input: newlines -> commas, collapse multiple commas
				$patterns = explode ( ',', trim ( preg_replace ( '/,+/', ',', str_ireplace ( [
						"\r",
						"\n"
				], ',', $page_exclusions_raw ) ), ',' ) );

				// Normalize current request URI (PATH ONLY)
				$request_uri = $_SERVER ['REQUEST_URI'] ?? '/';
				$request_path = parse_url ( $request_uri, PHP_URL_PATH ) ?: '/';
				$request_path = '/' . trim ( $request_path, '/' );

				// Split path into segments
				$path_segments = array_values ( array_filter ( explode ( '/', trim ( $request_path, '/' ) ) ) );

				// Remove subfolder installation segment if configured
				if (! empty ( $settings ['subfolder_installation'] ) && ! empty ( $path_segments )) {
					array_shift ( $path_segments );
				}

				// Remove language slug if present (use configured languages)
				$languages = (isset ( $settings ['languages'] ) && is_array ( $settings ['languages'] )) ? array_map ( 'strtolower', $settings ['languages'] ) : [ ];

				if (! empty ( $path_segments ) && in_array ( strtolower ( $path_segments [0] ), $languages, true )) {
					array_shift ( $path_segments );
				}

				// HOME detection:
				// After removing subfolder + language, nothing left = HOME
				$is_home_request = empty ( $path_segments );

				// 1) Explicit HOME exclusion via "home" or "/"
				if ($is_home_request) {
					foreach ( $patterns as $pattern ) {
						$pattern = strtolower ( trim ( $pattern ) );
						if ($pattern === 'home' || $pattern === '/') {
							return; // Skip plugin execution
						}
					}
				}

				// 2) Normal URL-based exclusion (full URL substring match)
				$current_url = esc_url_raw ( ((! empty ( $_SERVER ['HTTPS'] ) && $_SERVER ['HTTPS'] !== 'off') ? 'https://' : 'http://') . ($_SERVER ['HTTP_HOST'] ?? '') . $request_uri );

				foreach ( $patterns as $pattern ) {
					$pattern = trim ( $pattern );

					// Skip empty and home patterns (already handled)
					if ($pattern === '' || $pattern === '/' || strtolower ( $pattern ) === 'home') {
						continue;
					}

					// Case-insensitive substring match
					if (stripos ( $current_url, $pattern ) !== false) {
						return; // Skip plugin execution
					}
				}
			}
		}

		/**
		 * Global helper function to check if a link should be excluded from rewriting
		 */
		if (!function_exists('gptranslate_should_exclude_link')) {
			function gptranslate_should_exclude_link($href, $exclusions_raw, $page_exclusions_raw = '') {
				if (empty($exclusions_raw) && empty($page_exclusions_raw)) {
					return false;
				}

				// Decode href for comparison
				$decoded_href = rawurldecode(html_entity_decode($href, ENT_QUOTES, 'UTF-8'));

				// Parse exclusion patterns: split by comma and newline, trim whitespace
				if (!empty($exclusions_raw)) {
					$exclusion_patterns = explode(',', trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ',', $exclusions_raw)), ','));

					// Check each pattern using case-insensitive substring matching
					foreach ($exclusion_patterns as $pattern) {
						$pattern = trim($pattern);
						if (empty($pattern)) {
							continue;
						}
						// Case-insensitive substring match
						if (stripos($decoded_href, $pattern) !== false) {
							return true;
						}
					}
				}

				// Check page_exclusions: home/slash = exact homepage match, others = substring match
				if (!empty($page_exclusions_raw)) {
					$page_patterns = explode(',', trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ',', $page_exclusions_raw)), ','));
					$home_url = rtrim(home_url(), '/');
					$home_path = rtrim(wp_parse_url(home_url(), PHP_URL_PATH) ?? '/', '/') ?: '/';
					$href_without_fragment = preg_replace('/#.*$/', '', $decoded_href);
					$decoded_clean = rtrim($href_without_fragment, '/');
					foreach ($page_patterns as $pattern) {
						$pattern = trim($pattern);
						if (empty($pattern)) {
							continue;
						}
						if (strtolower($pattern) === 'home' || $pattern === '/') {
							if ($decoded_clean === $home_url || $href_without_fragment === '/' || $href_without_fragment === $home_path || $href_without_fragment === $home_path . '/') {
								return true;
							}
						} else {
							if (stripos($decoded_href, $pattern) !== false) {
								return true;
							}
						}
					}
				}

				return false;
			}
		}

		// Include various functions like multilanguage URLs, hreflang tag, HTML lang attribute rewriting
		require_once plugin_dir_path(__FILE__) . 'multilang-routing.php';
		
		if ( isset($settings ['serverside_translations']) && $settings ['serverside_translations'] == 1 ) {
			require_once plugin_dir_path(__FILE__) . 'serverside-translations.php';
		} else {
			// Self-heal: if the crawler (manual or auto-crawl-on-publish) left server-side
			// translation disabled and never got to restore it (tab closed, JS error,
			// navigation interrupted), don't leave the site serving untranslated content forever.
			$disabled_at = (int) get_option('gptranslate_serverside_disabled_at', 0);
			$selfheal_seconds = isset($settings['serverside_translations_selfheal_seconds']) && $settings['serverside_translations_selfheal_seconds'] !== ''
					? (int) $settings['serverside_translations_selfheal_seconds']
					: self::SERVERSIDE_TRANSLATIONS_SELFHEAL_SECONDS;
					if ($disabled_at > 0 && (time() - $disabled_at) > $selfheal_seconds) {
						$settings = $this->reenable_serverside_translations_after_stale_crawl($settings);
						if ( isset($settings ['serverside_translations']) && $settings ['serverside_translations'] == 1 ) {
							require_once plugin_dir_path(__FILE__) . 'serverside-translations.php';
						}
					}
		}
		
		register_activation_hook ( __FILE__, [
				$this,
				'activate_plugin'
		] );

		add_action ( 'admin_init', function () {
			// Disable WordPress emoji script and styles
			remove_action('wp_head', 'print_emoji_detection_script', 7);
			remove_action('admin_print_scripts', 'print_emoji_detection_script');
			remove_action('wp_print_styles', 'print_emoji_styles');
			remove_action('admin_print_styles', 'print_emoji_styles');
			remove_filter('the_content_feed', 'wp_staticize_emoji');
			remove_filter('comment_text_rss', 'wp_staticize_emoji');
			remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
			
			function gptranslate_sanitize_options( $options ) {
				$clean = [];
				$clean = $options;

				// Ensure original language is always included in enabled languages
				if ( isset( $clean['language'] ) && ! empty( $clean['language'] ) ) {
					$originalLang = strtolower( sanitize_text_field( $clean['language'] ) );
					if ( ! isset( $clean['languages'] ) || ! is_array( $clean['languages'] ) ) {
						$clean['languages'] = [];
					}
					$cleanedLangs = array_map( 'strtolower', $clean['languages'] );
					if ( ! in_array( $originalLang, $cleanedLangs, true ) ) {
						array_unshift( $clean['languages'], $originalLang );
					}
				}

				return $clean;
			}
			register_setting ( 'gptranslate_settings', 'gptranslate_options', [
					'sanitize_callback' => 'gptranslate_sanitize_options'
			]);
			
			// Register record deletion
			$page = sanitize_key($_GET['page'] ?? '');
			$action = sanitize_key($_GET['action'] ?? '');
			$nonce = isset($_GET['_gptranslate_nonce']) ? wp_unslash($_GET['_gptranslate_nonce']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$translation_id = isset($_GET['translation_id']) ? (int) $_GET['translation_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			
			if ($page === 'gptranslate' &&
				$action === 'delete_translation' &&
				$translation_id &&
				wp_verify_nonce($nonce, 'gptranslate_delete_' . $translation_id)
				) {
					$this->gptranslate_handle_deletion($translation_id);
					exit;
			}
			
			if (isset($_GET['action']) && sanitize_key($_GET['action']) == 'toggle_published') {
				// Toggle published state
				$id = isset($_GET['translation_id']) ? (int) $_GET['translation_id'] : 0;

				if (!$id || !isset($_GET['_gptranslate_nonce']) || !wp_verify_nonce(wp_unslash($_GET['_gptranslate_nonce']), 'gptranslate_toggle_' . $id)) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					wp_die('Invalid nonce.');
				}

				global $wpdb;
				$table = $wpdb->prefix . 'gptranslate';

				// Toggle published flag
				$current = $wpdb->get_var($wpdb->prepare("SELECT published FROM $table WHERE id = %d", $id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$new = ($current == 1) ? 0 : 1;

				$wpdb->update($table, ['published' => $new], ['id' => $id]); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				wp_redirect(admin_url('admin.php?page=gptranslate&action=state_toggled'));
				exit;
			}

		} );
		
		// Post admin notices after actions
		add_action( 'admin_notices', function() {
			if ( isset( $_GET['page'], $_GET['deleted'] ) && sanitize_key($_GET['page']) === 'gptranslate' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( (int) $_GET['deleted'] === 1 ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATION_DELETED')) . '</p></div>'; 
				} elseif ( (int) $_GET['deleted'] === 0 ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATION_DELETED_ERROR')) . '</p></div>';
				}
			}
			
			if ( isset( $_GET['page'], $_GET['action'] ) && sanitize_key($_GET['page']) === 'gptranslate' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( $_GET['action'] === 'state_toggled' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_STATE_UPDATED_SUCCESSFULLY')) . '</p></div>';
				}
			}
			
			if (isset($_GET['imported']) && $_GET['imported'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATION_IMPORTED_SUCCESSFULLY')) . '</p></div>';
			}
			
			if (isset($_GET['settingsimported']) && $_GET['settingsimported'] == '1') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SETTINGS_IMPORTED_SUCCESSFULLY')) . '</p></div>';
			}
		});

		// Handle review notice dismiss/remind actions
		add_action('admin_post_gptranslate_review_dismiss', function() {
			check_admin_referer('gptranslate_review_dismiss');
			$type = isset($_GET['type']) ? sanitize_key($_GET['type']) : 'forever';
			if ($type === 'later') {
				update_option('gptranslate_review_remind_later', time() + 14 * DAY_IN_SECONDS);
			} else {
				update_option('gptranslate_review_dismissed', true);
			}
			$redirect = wp_get_referer();
			wp_safe_redirect($redirect ? $redirect : admin_url('admin.php?page=gptranslate-settings'));
			exit;
		});

		// Add hook for admin menu links
		add_action ( 'admin_menu', [ 
				$this,
				'admin_menu'
		] );

		// Review button on all GPTranslate admin pages
		add_action('admin_footer', function() {
			$screen = get_current_screen();
			if (!$screen || strpos($screen->id, 'gptranslate') === false) return;
			$dismissed = get_option('gptranslate_review_dismissed');
			$remind    = get_option('gptranslate_review_remind_later');
			if ($dismissed || ($remind && time() < (int)$remind)) return;
			$url_review  = 'https://wordpress.org/plugins/gptranslate/';
			$url_later   = esc_url(wp_nonce_url(admin_url('admin-post.php?action=gptranslate_review_dismiss&type=later'),   'gptranslate_review_dismiss'));
			$url_forever = esc_url(wp_nonce_url(admin_url('admin-post.php?action=gptranslate_review_dismiss&type=forever'), 'gptranslate_review_dismiss'));
			?>
<button type="button" id="gpt-rate-btn" onclick="document.getElementById('gpt-review-overlay').classList.add('open')">
    <span class="gpt-heart">&#10084;</span> Rate us <span class="gpt-stars">&#9733;&#9733;&#9733;&#9733;&#9733;</span>
</button>
<div id="gpt-review-overlay" onclick="if(event.target===this)this.classList.remove('open')">
    <div id="gpt-review-box">
        <button type="button" id="gpt-review-close" onclick="document.getElementById('gpt-review-overlay').classList.remove('open')" title="Close">&times;</button>
        <div class="gpt-review-stars">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
        <h3 class="gpt-review-title">Enjoying GPTranslate?</h3>
        <p class="gpt-review-desc">If GPTranslate has been helpful for your site, please take a moment to leave a 5-star review on WordPress.org — your feedback really helps the plugin grow and improve!</p>
        <a href="<?php echo esc_url($url_review); ?>" target="_blank" rel="noopener" class="gpt-review-cta">&#11088; Leave a 5-star review</a>
        <div class="gpt-review-links">
            <a href="<?php echo $url_later; ?>">&#128337; Remind me later</a>
            <a href="<?php echo $url_forever; ?>">&#10003; Already did</a>
        </div>
        <div class="gpt-review-footer">Made with <span style="color:#e03e3e;">&#10084;</span> by <a href="https://storejextensions.org" target="_blank" rel="noopener">JExtensions Store</a></div>
    </div>
</div>
			<?php
		});

		// Add hook for record saving/deleting
		add_action ( 'admin_post_save_gptranslate_record', [ 
				$this,
				'save_record'
		] );
		
		add_action( 'admin_post_save_gptranslate_record_and_close', [
				$this,
				'save_record'
		]);
		
		add_action('admin_post_cancel_gptranslate_record', [
				$this,
				'save_record'
		]);

		// Add hook for adding main frontend app scripts
		add_action ( 'wp_enqueue_scripts', [ 
				$this,
				'enqueue_frontend_scripts'
		] );
	}

    /**
     * Singleton class instance
     *
     * @access public
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new static();
        }
        return self::$instance;
    }

    /**
     * Activation plugin hook with db table creation
     *
     * @access public
     */
    public function activate_plugin() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE " . $this->table_name . " (
	            id int UNSIGNED NOT NULL AUTO_INCREMENT,
	            pagelink varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
				translated_alias varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
	            translations mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
	            alt_translations mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
	            languageoriginal char(20) NOT NULL,
	            languagetranslated char(20) NOT NULL,
	            published tinyint NOT NULL DEFAULT '1',
	            translate_date datetime DEFAULT NULL,
	            translation_engine varchar(20) NOT NULL,
	            PRIMARY KEY (id),
	            INDEX idx_lookup (languageoriginal, languagetranslated, published, pagelink),
	            INDEX idx_alias_lookup (languageoriginal, languagetranslated, published, translated_alias)
	        	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // Valori di default
        $default_options = [
        		'google_translate_engine' => '1',
        		'google_translate_method' => '0',
        		'chatgpt_apikey' => '',
        		'chatgpt_model' => 'gpt-5.6-sol',
        		'chatgpt_request_message' => "Compile this JSON object key-value pairs adding the translation into '{{target}}' language to the empty value from the original '{{source}}' language of the key and return me only a parsable JSON object without any surrounding characters, preserve and return in the JSON object the key in the original '{{source}}' language within double quotes: '{{translations}}'. Pay attention to not skip any key and translate all keys. Return only a parsable JSON object with no surrounding text, explanations, or markdown formatting. Ensure the response is valid JSON and can be parsed directly.",
        		'chatgpt_request_conversation_mode' => 'user',
        		'language' => 'en',
        		'max_translations_per_request' => '100',
        		'max_characters_per_request' => '2048',
        		'detect_browser_language' => '0',
        		'autotranslate_detected_language' => '0',
        		'always_detect_autotranslated_language' => '0',
        		'auto_set_language_direction' => '0',
        		'serverside_translations' => '0',
        		'serverside_translations_method' => 'regex',
        		'serverside_translations_caseinsensitive' => '1',
        		'serverside_translations_matchquotes' => '1',
        		'serverside_translations_urldecode' => '1',
        		'serverside_translations_language_switching_mode' => 'url',
        		'serverside_translations_ignore_querystring' => '0',
        		'serverside_translations_strip_querystring_params' => '',
        		'ignored_query_params' => '',
        		'ignored_url_fragments' => '',
        		'hreflang_keep_query' => '0',
        		'serverside_translations_urlencode_space' => '0',
        		'serverside_translations_selfheal_seconds' => '900',
        		'css_selector_serverside_leafnodes_excluded' => '',
        		'detect_current_language' => '0',
        		'detect_default_language' => '0',
        		'rewrite_language_url' => '0',
        		'rewrite_language_alias' => '0',
        		'rewrite_language_alias_original_language' => '0',
        		'redirect_alias_to_translated' => '0',
        		'rewrite_page_links' => '0',
        		'rewrite_page_links_exclusions' => '',
        		'rewrite_form_actions' => '0',
        		'transliterate_urls' => '0',
        		'force_ascii_url_aliases' => '0',
        		'omit_prefix_original_language' => '0',
        		'language_switch_redirect' => '0',
        		'excluded_alias_slugs' => '',
        		'custom_url_prefixes' => '',
        		'rewrite_default_language_url' => '0',
        		'translate_metadata' => '0',
        		'set_html_lang' => '0',
        		'add_canonical' => '0',
        		'add_alternate' => '0',
        		'translate_placeholders' => '0',
        		'translate_altimages' => '0',
        		'css_selector_classes_translate_altimages_excluded' => '',
        		'translate_srcimages' => '0',
        		'translate_srciframes' => '0',
        		'translate_srcvideos' => '0',
        		'translate_iframe_locale' => '0',
        		'translate_titles' => '0',
        		'translate_values' => '0',
        		'metadata_chosen_engine' => '0',
        		'disable_google_ai' => '0',
        		'disable_browser_translation' => '0',
        		'metadata_words_leafnodes_excluded' => '',
        		'default_language_first' => '0',
        		'css_selector_leafnodes_excluded' => 'a.nturl,.gt-lang-code',
        		'words_leafnodes_excluded' => '',
        		'words_leafnodes_excluded_bylanguage_repeatable' => '[]',
        		'words_min_length' => '',
        		'flatten_inner_formatting_tags' => '0',
        		'flatten_inner_formatting_tags_to_remove' => 'span,b,strong,i,em,u,font',
        		'wrap_excluded_words' => '0',
        		'apply_dictionary_to_aliases' => '0',
        		'crawler_timeout' => '60',
        		'crawler_exclusions' => '',
        		'crawler_skip_translated' => '0',
        		'crawler_no_switcher_autostop' => '1',
        		'page_exclusions' => '',
        		'page_inclusions' => '',
        		'translate_404_pages' => '0',
        		'sitemap_include_untranslated_alias' => '0',
        		'chatgpt_gtranslate_request_delay' => '0',
        		'initial_translation_delay' => '0',
        		'realtime_translations' => '0',
        		'css_selector_realtime_translations_retrigger' => '',
        		'realtime_translations_retrigger_events' => ['click'],
        		'realtime_translations_retrigger_events_delay' => '200',
        		'realtime_translations_retrigger_force_google' => '0',
        		'realtime_translations_retrigger_do_not_revert' => '0',
        		'realtime_translations_retrigger_scope_selector' => '',
        		'translations_export_format' => '.csv',
        		'ignore_querystring' => '0',
        		'page_cache_compat' => '0',
        		'enable_indexer' => '0',
        		'lightweight_ajax_endpoint' => '0',
        		'storage_type' => 'session',
        		'subfolder_installation' => '0',
        		'alt_flags' => [],
        		'languages' => ['en', 'es', 'de', 'it', 'fr'],
        		'excluded_languages' => [],
        		'enable_reader' => '0',
        		'responsivevoice_apikey' => 'PEVOFBma',
        		'responsivevoice_language_gender' => 'auto',
        		'responsivevoice_volume_tts' => '100',
        		'responsivevoice_voice_speed' => 'normal',
        		'mainpage_selector' => '*[name*=main], *[class*=main], *[id*=main], *[id*=container], *[class*=container]',
        		'elements_toexclude_custom' => '',
        		'proxy_responsive_loading_script' => '1',
        		'proxy_responsive_reading_mode' => 'native',
        		'chunksize' => '200',
        		'widget_text_color' => '#000000',
        		'widget_background_color' => '#FFFFFF',
        		'popup_border_radius' => '0',
        		'popup_fontsize' => '20',
        		'popup_iconsize' => '32',
        		'popup_shadow' => '1',
        		'disable_toast_popups' => '0',
        		'widget_opacity' => '1.0',
        		'float_position' => 'bottom-left',
        		'float_switcher_open_direction' => 'top',
        		'flag_style' => '2d',
        		'flag_loading' => 'local',
        		'hide_flags' => '0',
        		'show_language_titles' => '1',
        		'enable_dropdown' => '1',
        		'enable_modal' => '0',
        		'equal_widths' => '0',
        		'reader_button_position' => 'top',
        		'reader_widget_position' => 'same',
        		'reader_show_label' => '1',
        		'widget_max_height' => '260',
        		'wrapper_selector' => '.gptranslate_wrapper',
        		'draggable_widget' => '0',
        		'disable_control' => '0',
        		'custom_css' => '',
        		'disable_bootstrap_css' => '0',
        		'main_script_integrity_check' => '1',
        		'lock_translations' => '1',
        		'incremental_enabled' => '0',
        		'incremental_show_progress_popup' => '0',
        		'incremental_excluded_css_selectors' => '#wpadminbar,.post-views-count,.post-meta-views,.entry-views,.views-count,.comment-count,.comments-link,.entry-date,.post-date,.publish-date,.updated,.modified,.wp-calendar,.calendar,.widget_recent_posts,.widget_recent_comments,.elementor-counter,.elementor-number-counter,.jet-counter,.counter-box,.rank-math-breadcrumb,.breadcrumb-trail,.wp-pagenumbers,.pagination,.rss-date,.post-meta-date,.social-count,.share-count,.read-more,.more-link,.author-name',
        		'incremental_excluded_text_patterns' => '',
        		'incremental_preserve_new_texts' => '1',
        		'incremental_caseinsensitive' => '0',
        		'incremental_filter_excluded_words' => '0',
        		'incremental_filter_dictionary_keys' => '0',
        ];

        // Se l'opzione non è ancora presente, la crea
        if (get_option('gptranslate_options') === false) {
        	add_option('gptranslate_options', $default_options);
        	// New clean install: show guided wizard once (no forced redirect).
        	add_option('gptranslate_wizard_completed', 0, '', false);
        	add_option('gptranslate_wizard_first_redirect_done', 0, '', false);
        }

    }

    /**
     * Function to add admin menu for both settings and translations management
     *
     * @access public
     */
    public function admin_menu() {
    	add_menu_page('GPTranslate', 'GPTranslate', 'manage_options', 'gptranslate', [$this, 'records_page'], 'dashicons-translation');
    	
    	// Add a submenu that matches the main menu to prevent duplication and allow renaming
    	add_submenu_page('gptranslate', esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATIONS')), esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATIONS')), 'manage_options', 'gptranslate', [$this, 'records_page']);
    	
    	// Now you can safely add a differently named submenu
    	add_submenu_page('gptranslate', esc_html($this->loadTranslations('PLG_GPTRANSLATE_SETTINGS_MENU_TITLE')), esc_html($this->loadTranslations('PLG_GPTRANSLATE_SETTINGS_MENU_TITLE')), 'manage_options', 'gptranslate-settings', [$this, 'settings_page']);
    	add_submenu_page('gptranslate', 'Wizard', 'Wizard', 'manage_options', 'gptranslate-wizard', [$this, 'wizard_page']);
    }

    /**
     * Load the configuration settings page held in the settings.php file
     *
     * @access public
     */
    public function settings_page() {
    	require_once 'settings.php';
    	
    	echo '<script>
				    const PLG_GPTRANSLATE_MOVE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_MOVE')) . '";
				    const PLG_GPTRANSLATE_REMOVE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_REMOVE')) . '";
					const PLG_GPTRANSLATE_ALL_LANGUAGES = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_ALL_LANGUAGES')) . '";
					const PLG_GPTRANSLATE_DICTIONARY_FILTER_ORIGINAL_LANGUAGE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_DICTIONARY_FILTER_ORIGINAL_LANGUAGE')) . '";
					const PLG_GPTRANSLATE_DICTIONARY_FILTER_TARGET_LANGUAGE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_DICTIONARY_FILTER_TARGET_LANGUAGE')) . '";
				</script>';
    }
    
    public function wizard_page() {
    	$options = get_option('gptranslate_options', []);
    	$currentLanguage = isset($options['language']) ? (string)$options['language'] : 'en';
    	$currentEngine = isset($options['google_translate_engine']) ? (string)$options['google_translate_engine'] : '1';
    	$currentModel = isset($options['chatgpt_model']) ? (string)$options['chatgpt_model'] : 'gpt-5.6-sol';
    	$currentApiKey = isset($options['chatgpt_apikey']) ? (string)$options['chatgpt_apikey'] : '';
    	$currentServerside = isset($options['serverside_translations']) ? (string)$options['serverside_translations'] : '0';
    	$currentServersideMethod = isset($options['serverside_translations_method']) ? (string)$options['serverside_translations_method'] : 'regex';
    	$currentMetadata = isset($options['translate_metadata']) ? (string)$options['translate_metadata'] : '0';
    	$currentSetHtmlLang = isset($options['set_html_lang']) ? (string)$options['set_html_lang'] : '0';
    	$currentAddCanonical = isset($options['add_canonical']) ? (string)$options['add_canonical'] : '0';
    	$currentAddAlternate = isset($options['add_alternate']) ? (string)$options['add_alternate'] : '0';
    	$currentRewriteLanguageUrl = isset($options['rewrite_language_url']) ? (string)$options['rewrite_language_url'] : '0';
    	$currentRewriteLanguageAlias = isset($options['rewrite_language_alias']) ? (string)$options['rewrite_language_alias'] : '0';
    	$currentRewritePageLinks = isset($options['rewrite_page_links']) ? (string)$options['rewrite_page_links'] : '0';
    	$currentPosition = isset($options['float_position']) ? (string)$options['float_position'] : 'bottom-left';
    	$currentEnabledLanguages = isset($options['languages']) && is_array($options['languages']) ? array_map('strtolower', $options['languages']) : ['en', 'it', 'de', 'fr', 'es', 'pt'];
    	$wizardLanguages = [];
    	$baseLanguageFile = plugin_dir_path(__FILE__) . 'language/en-GB/gptranslate.ini';
    	$baseLanguageStrings = file_exists($baseLanguageFile) ? parse_ini_file($baseLanguageFile, false, INI_SCANNER_NORMAL) : [];
    	if (is_array($baseLanguageStrings)) {
    		foreach ($baseLanguageStrings as $k => $v) {
    			if (strpos($k, 'PLG_GPTRANSLATE_LANGUAGE_NAME_') === 0) {
    				$suffix = substr($k, strlen('PLG_GPTRANSLATE_LANGUAGE_NAME_'));
    				$langCode = strtolower(str_replace('_', '-', $suffix));
    				if ($langCode !== '') {
    					$wizardLanguages[$langCode] = $this->loadTranslations($k);
    				}
    			}
    		}
    	}
    	if (empty($wizardLanguages)) {
    		$wizardLanguages = ['en' => 'English', 'it' => 'Italian', 'de' => 'German', 'fr' => 'French', 'es' => 'Spanish'];
    	}
    	asort($wizardLanguages, SORT_NATURAL | SORT_FLAG_CASE);
    	?>
		<div class="gpw-wrap">
			<div class="gpw-shell">
				<div class="gpw-breadcrumb">WordPress Admin &rsaquo; GPTranslate &rsaquo; Wizard</div>
				<div class="gpw-card">
						<div class="gpw-fun-layer" aria-hidden="true">
						<div class="gpw-orb gpw-orb-a"></div>
						<div class="gpw-orb gpw-orb-b"></div>
						<div class="gpw-orb gpw-orb-c"></div>
						<div class="gpw-filament gpw-filament-a"></div>
						<div class="gpw-filament gpw-filament-b"></div>
					</div>
					<div class="gpw-burst-layer" id="gpw-burst-layer" aria-hidden="true"></div>
					<canvas id="gpw-particles" class="gpw-particles" aria-hidden="true"></canvas>
					<div class="gpw-progress">
						<div class="gpw-step-slot"><div class="gpw-step is-active" data-stepdot="1">1</div><span class="gpw-step-label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_STEP_WELCOME')); ?></span></div><div class="gpw-line"></div>
						<div class="gpw-step-slot"><div class="gpw-step" data-stepdot="2">2</div><span class="gpw-step-label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_STEP_LANGUAGE')); ?></span></div><div class="gpw-line"></div>
						<div class="gpw-step-slot"><div class="gpw-step" data-stepdot="3">3</div><span class="gpw-step-label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_STEP_ENGINE')); ?></span></div><div class="gpw-line"></div>
						<div class="gpw-step-slot"><div class="gpw-step" data-stepdot="4">4</div><span class="gpw-step-label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_STEP_SERVERSIDE')); ?></span></div><div class="gpw-line"></div>
						<div class="gpw-step-slot"><div class="gpw-step" data-stepdot="5">5</div><span class="gpw-step-label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_STEP_METADATA')); ?></span></div><div class="gpw-line"></div>
						<div class="gpw-step-slot"><div class="gpw-step" data-stepdot="6">6</div><span class="gpw-step-label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_STEP_REWRITE')); ?></span></div><div class="gpw-line"></div>
						<div class="gpw-step-slot"><div class="gpw-step" data-stepdot="7">7</div><span class="gpw-step-label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_STEP_DONE')); ?></span></div>
					</div>
					<div class="gpw-content">
						<section class="gpw-panel" data-step="1">
							<h2><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_WELCOME_TITLE')); ?></h2>
							<p><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_WELCOME_DESC')); ?></p>
							<div class="gpw-switchbox gpw-switchbox-row">
								<div class="gpw-choice-card gpw-choice-card-single gpw-info-card">
									<span class="gpw-info-icon dashicons dashicons-superhero-alt" aria-hidden="true"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_WELCOME_CARD1_TITLE')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_WELCOME_CARD1_DESC')); ?></span>
								</div>
								<div class="gpw-choice-card gpw-choice-card-single gpw-info-card">
									<span class="gpw-info-icon dashicons dashicons-chart-line" aria-hidden="true"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_WELCOME_CARD2_TITLE')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_WELCOME_CARD2_DESC')); ?></span>
								</div>
								<div class="gpw-choice-card gpw-choice-card-single gpw-info-card">
									<span class="gpw-info-icon dashicons dashicons-controls-repeat" aria-hidden="true"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_WELCOME_CARD3_TITLE')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_WELCOME_CARD3_DESC')); ?></span>
								</div>
							</div>
						</section>
						<section class="gpw-panel" data-step="2" style="display:none;">
							<h2><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_LANGUAGES_TITLE')); ?></h2>
							<p><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_LANGUAGES_DESC')); ?></p>
							<div class="gpw-lang-grid">
								<div class="gpw-lang-col">
									<label for="gpw_language" class="gpw-field-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_ORIGINAL_LANGUAGE')); ?></label>
									<select id="gpw_language">
										<?php foreach ($wizardLanguages as $lCode => $lLabel) : ?>
											<option value="<?php echo esc_attr($lCode); ?>" <?php selected($currentLanguage, $lCode); ?>><?php echo esc_html($lLabel); ?></option>
										<?php endforeach; ?>
									</select>
									<p class="gpw-field-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_ORIGINAL_LANGUAGE_DESC')); ?></p>
								</div>
								<div class="gpw-lang-col">
									<label class="gpw-field-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ENABLED_LANGUAGES')); ?></label>
									<select id="gpw_languages_enabled" class="select2-dropdown" multiple>
										<?php foreach ($wizardLanguages as $lCode => $lLabel) : ?>
											<option value="<?php echo esc_attr($lCode); ?>" <?php selected(in_array($lCode, $currentEnabledLanguages, true)); ?>><?php echo esc_html($lLabel); ?></option>
										<?php endforeach; ?>
									</select>
									<p class="gpw-field-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ENABLED_LANGUAGES_DESC')); ?></p>
								</div>
							</div>
						</section>
						<section class="gpw-panel" data-step="3" style="display:none;">
							<h2><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_AI_PROVIDER_TITLE')); ?></h2>
							<p><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_AI_PROVIDER_DESC')); ?></p>
							<select id="gpw_engine" style="display:none;">
								<option value="1" <?php selected($currentEngine, '1'); ?>><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_TRANSLATION_ENGINE_GTRANSLATE')); ?></option>
								<option value="0" <?php selected($currentEngine, '0'); ?>><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_TRANSLATION_ENGINE_CHATGPT')); ?></option>
							</select>
							<div class="gpw-provider-grid" id="gpw_provider_grid">
								<button type="button" class="gpw-provider-card" data-provider="googleai">
									<span class="gpw-provider-dot"></span>
									<strong>Google AI</strong>
									<small><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_TRANSLATION_ENGINE_GTRANSLATE')); ?></small>
								</button>
								<button type="button" class="gpw-provider-card" data-provider="openai">
									<span class="gpw-provider-dot"></span>
									<strong>OpenAI</strong>
									<small>ChatGPT models</small>
								</button>
								<button type="button" class="gpw-provider-card" data-provider="claude">
									<span class="gpw-provider-dot"></span>
									<strong>Claude</strong>
									<small>Anthropic models</small>
								</button>
								<button type="button" class="gpw-provider-card" data-provider="gemini">
									<span class="gpw-provider-dot"></span>
									<strong>Gemini</strong>
									<small>Google Gemini models</small>
								</button>
								<button type="button" class="gpw-provider-card" data-provider="deepseek">
									<span class="gpw-provider-dot"></span>
									<strong>DeepSeek</strong>
									<small>DeepSeek models</small>
								</button>
								<button type="button" class="gpw-provider-card" data-provider="grok">
									<span class="gpw-provider-dot"></span>
									<strong>Grok</strong>
									<small>xAI models</small>
								</button>
								<button type="button" class="gpw-provider-card" data-provider="deepl">
									<span class="gpw-provider-dot"></span>
									<strong>DeepL</strong>
									<small>DeepL API</small>
								</button>
								<button type="button" class="gpw-provider-card" data-provider="googlecloud">
									<span class="gpw-provider-dot"></span>
									<strong>Google Cloud</strong>
									<small>Cloud Translation API</small>
								</button>
							</div>
							<div id="gpw_model_wrap">
								<label for="gpw_model" id="gpw_model_label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_CHOOSE_MODEL')); ?></label>
								<select id="gpw_model">
									<option value="gpt-3.5-turbo" <?php selected($currentModel, 'gpt-3.5-turbo'); ?>>GPT-3.5-Turbo</option>
									<option value="gpt-4" <?php selected($currentModel, 'gpt-4'); ?>>GPT-4</option>
									<option value="gpt-4o" <?php selected($currentModel, 'gpt-4o'); ?>>GPT-4o</option>
									<option value="gpt-4o-mini" <?php selected($currentModel, 'gpt-4o-mini'); ?>>GPT-4o Mini</option>
									<option value="gpt-4.1" <?php selected($currentModel, 'gpt-4.1'); ?>>GPT-4.1</option>
									<option value="gpt-4.1-mini" <?php selected($currentModel, 'gpt-4.1-mini'); ?>>GPT-4.1 Mini</option>
									<option value="gpt-4.1-nano" <?php selected($currentModel, 'gpt-4.1-nano'); ?>>GPT-4.1 Nano</option>
									<option value="gpt-5" <?php selected($currentModel, 'gpt-5'); ?>>GPT-5</option>
									<option value="gpt-5-mini" <?php selected($currentModel, 'gpt-5-mini'); ?>>GPT-5 Mini</option>
									<option value="gpt-5-nano" <?php selected($currentModel, 'gpt-5-nano'); ?>>GPT-5 Nano</option>
									<option value="gpt-5.1" <?php selected($currentModel, 'gpt-5.1'); ?>>GPT-5.1</option>
									<option value="gpt-5.2" <?php selected($currentModel, 'gpt-5.2'); ?>>GPT-5.2</option>
									<option value="gpt-5.4-mini" <?php selected($currentModel, 'gpt-5.4-mini'); ?>>GPT-5.4 Mini</option>
									<option value="gpt-5.4-nano" <?php selected($currentModel, 'gpt-5.4-nano'); ?>>GPT-5.4 Nano</option>
									<option value="gpt-5.4" <?php selected($currentModel, 'gpt-5.4'); ?>>GPT-5.4</option>
									<option value="gpt-5.5" <?php selected($currentModel, 'gpt-5.5'); ?>>GPT-5.5</option>
									<option value="gpt-5.6-sol" <?php selected($currentModel, 'gpt-5.6-sol'); ?>>GPT-5.6 Sol</option>
									<option value="gpt-5.6-terra" <?php selected($currentModel, 'gpt-5.6-terra'); ?>>GPT-5.6 Terra</option>
									<option value="gpt-5.6-luna" <?php selected($currentModel, 'gpt-5.6-luna'); ?>>GPT-5.6 Luna</option>
									<option value="gpt-6-astra" <?php selected($currentModel, 'gpt-6-astra'); ?>>GPT-6 Astra</option>
									<option value="gpt-6-luna" <?php selected($currentModel, 'gpt-6-luna'); ?>>GPT-6 Luna</option>
									<option value="gpt-6.1-sol" <?php selected($currentModel, 'gpt-6.1-sol'); ?>>GPT-6.1 Sol</option>
									<option value="gpt-6.1-terra" <?php selected($currentModel, 'gpt-6.1-terra'); ?>>GPT-6.1 Terra</option>
									<option value="gpt-6.2-astra" <?php selected($currentModel, 'gpt-6.2-astra'); ?>>GPT-6.2 Astra</option>
									<option value="gpt-6.2-sol" <?php selected($currentModel, 'gpt-6.2-sol'); ?>>GPT-6.2 Sol</option>
									<option value="gpt-6.3-astra" <?php selected($currentModel, 'gpt-6.3-astra'); ?>>GPT-6.3 Astra</option>
									<option value="deepseek-chat" <?php selected($currentModel, 'deepseek-chat'); ?>>DeepSeek Chat</option>
									<option value="deepseek-flash" <?php selected($currentModel, 'deepseek-flash'); ?>>DeepSeek Flash</option>
									<option value="deepseek-v4-pro" <?php selected($currentModel, 'deepseek-v4-pro'); ?>>DeepSeek V4 Pro</option>
									<option value="gemini-3-flash-preview" <?php selected($currentModel, 'gemini-3-flash-preview'); ?>>Gemini 3.1 Flash Preview</option>
									<option value="gemini-3.1-flash-lite" <?php selected($currentModel, 'gemini-3.1-flash-lite'); ?>>Gemini 3.1 Flash Lite</option>
									<option value="gemini-3.1-pro-preview" <?php selected($currentModel, 'gemini-3.1-pro-preview'); ?>>Gemini 3.1 Pro Preview</option>
									<option value="gemini-3.5-flash" <?php selected($currentModel, 'gemini-3.5-flash'); ?>>Gemini 3.5 Flash</option>
									<option value="gemini-3.5-flash-lite" <?php selected($currentModel, 'gemini-3.5-flash-lite'); ?>>Gemini 3.5 Flash Lite</option>
									<option value="gemini-3.6-flash" <?php selected($currentModel, 'gemini-3.6-flash'); ?>>Gemini 3.6 Flash</option>
									<option value="gemini-3.7-flash" <?php selected($currentModel, 'gemini-3.7-flash'); ?>>Gemini 3.7 Flash</option>
									<option value="gemini-3.8-flash" <?php selected($currentModel, 'gemini-3.8-flash'); ?>>Gemini 3.8 Flash</option>
									<option value="gemini-4-hydrogen" <?php selected($currentModel, 'gemini-4-hydrogen'); ?>>Gemini 4 Hydrogen</option>
									<option value="gemini-4-neon" <?php selected($currentModel, 'gemini-4-neon'); ?>>Gemini 4 Neon</option>
									<option value="gemini-4-carbon" <?php selected($currentModel, 'gemini-4-carbon'); ?>>Gemini 4 Carbon</option>
									<option value="gemini-helium" <?php selected($currentModel, 'gemini-helium'); ?>>Gemini Helium</option>
									<option value="claude-sonnet-4-5" <?php selected($currentModel, 'claude-sonnet-4-5'); ?>>Claude Sonnet 4.5</option>
									<option value="claude-sonnet-4-6" <?php selected($currentModel, 'claude-sonnet-4-6'); ?>>Claude Sonnet 4.6</option>
									<option value="claude-sonnet-5" <?php selected($currentModel, 'claude-sonnet-5'); ?>>Claude Sonnet 5</option>
									<option value="claude-sonnet-5-5" <?php selected($currentModel, 'claude-sonnet-5-5'); ?>>Claude Sonnet 5.5</option>
									<option value="claude-sonnet-5-6" <?php selected($currentModel, 'claude-sonnet-5-6'); ?>>Claude Sonnet 5.6</option>
									<option value="claude-haiku-4-5" <?php selected($currentModel, 'claude-haiku-4-5'); ?>>Claude Haiku 4.5</option>
									<option value="claude-haiku-5-5" <?php selected($currentModel, 'claude-haiku-5-5'); ?>>Claude Haiku 5.5</option>
									<option value="claude-opus-4-6" <?php selected($currentModel, 'claude-opus-4-6'); ?>>Claude Opus 4.6</option>
									<option value="claude-opus-4-7" <?php selected($currentModel, 'claude-opus-4-7'); ?>>Claude Opus 4.7</option>
									<option value="claude-opus-4-8" <?php selected($currentModel, 'claude-opus-4-8'); ?>>Claude Opus 4.8</option>
									<option value="claude-opus-5" <?php selected($currentModel, 'claude-opus-5'); ?>>Claude Opus 5</option>
									<option value="claude-opus-5-5" <?php selected($currentModel, 'claude-opus-5-5'); ?>>Claude Opus 5.5</option>
									<option value="claude-opus-5-6" <?php selected($currentModel, 'claude-opus-5-6'); ?>>Claude Opus 5.6</option>
									<option value="claude-fable-5" <?php selected($currentModel, 'claude-fable-5'); ?>>Claude Fable 5</option>
									<option value="claude-fable-5-1" <?php selected($currentModel, 'claude-fable-5-1'); ?>>Claude Fable 5.1</option>
									<option value="claude-fable-5-2" <?php selected($currentModel, 'claude-fable-5-2'); ?>>Claude Fable 5.2</option>
									<option value="grok-3" <?php selected($currentModel, 'grok-3'); ?>>Grok 3</option>
									<option value="grok-3-mini" <?php selected($currentModel, 'grok-3-mini'); ?>>Grok 3 Mini</option>
									<option value="grok-4.5" <?php selected($currentModel, 'grok-4.5'); ?>>Grok 4.5</option>
									<option value="grok-4.6" <?php selected($currentModel, 'grok-4.6'); ?>>Grok 4.6</option>
									<option value="grok-4.7" <?php selected($currentModel, 'grok-4.7'); ?>>Grok 4.7</option>
									<option value="google-cloud-translation-api" <?php selected($currentModel, 'google-cloud-translation-api'); ?>>Google Cloud Translation API</option>
									<option value="deepl-api" <?php selected($currentModel, 'deepl-api'); ?>>DeepL API</option>
								</select>
								<div class="gpw-apikey-wrap">
									<label for="gpw_apikey" id="gpw_apikey_label" data-template="<?php echo esc_attr($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_APIKEY')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_APIKEY')); ?></label>
									<div class="gpw-apikey-inputrow">
										<input type="password" id="gpw_apikey" value="<?php echo esc_attr($currentApiKey); ?>" autocomplete="off">
										<button type="button" class="button gpw-apikey-toggle" id="gpw_apikey_toggle" title="<?php echo esc_attr($this->loadTranslations('PLG_GPTRANSLATE_APIKEY_SHOW')); ?>">
											<span class="dashicons dashicons-visibility"></span>
										</button>
										<button type="button" class="button" id="gpw_apikey_test"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_TEST_APIKEY')); ?></button>
									</div>
									<div id="gpw_apikey_test_result" class="gpw-apikey-test-result" style="display:none;"></div>
								</div>
							</div>
							<div id="gpw_google_method_wrap" class="gpw-method-card" style="display:none;">
								<label for="gpw_google_method" class="gpw-method-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_GOOGLE_TRANSLATE_METHOD')); ?></label>
								<select id="gpw_google_method">
									<option value="0" <?php selected((string)($options['google_translate_method'] ?? '0'), '0'); ?>><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_GOOGLE_TRANSLATE_METHOD_STANDARD')); ?></option>
									<option value="1" <?php selected((string)($options['google_translate_method'] ?? '0'), '1'); ?>><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_GOOGLE_TRANSLATE_METHOD_TRANSLATEHTML')); ?></option>
								</select>
								<p class="gpw-method-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_GOOGLE_TRANSLATE_METHOD_DESC')); ?></p>
							</div>
						</section>
						<section class="gpw-panel" data-step="4" style="display:none;">
							<h2><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS')); ?></h2>
							<p><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS_DESC')); ?></p>
							<div class="gpw-switchbox">
								<label class="gpw-choice-card gpw-choice-card-single<?php echo ($currentServerside === '1') ? ' is-selected' : ''; ?>">
									<input type="checkbox" id="gpw_serverside_toggle" <?php checked($currentServerside, '1'); ?>>
									<span class="gpw-choice-toggle"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS')); ?></span>
									<span class="gpw-choice-desc">Enable server-side HTML output translation.</span>
								</label>
							</div>
							<div id="gpw_serverside_method_wrap" class="gpw-method-card">
								<label for="gpw_serverside_method" class="gpw-method-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS_METHOD')); ?></label>
								<select id="gpw_serverside_method">
									<option value="regex" <?php selected($currentServersideMethod, 'regex'); ?>><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS_METHOD_REGEX')); ?></option>
									<option value="domdocument" <?php selected($currentServersideMethod, 'domdocument'); ?>><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS_METHOD_DOMDOCUMENT')); ?></option>
									<option value="simplehtmldom" <?php selected($currentServersideMethod, 'simplehtmldom'); ?>><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS_METHOD_SIMPLEHTMLDOM')); ?></option>
								</select>
								<p class="gpw-method-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS_METHOD_DESC_WIZARD')); ?></p>
							</div>
						</section>
						<section class="gpw-panel" data-step="5" style="display:none;">
							<h2><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATE_METADATA')); ?></h2>
							<p><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATE_METADATA_DESC')); ?></p>
							<div class="gpw-switchbox">
								<label class="gpw-choice-card gpw-choice-card-single<?php echo ($currentMetadata === '1') ? ' is-selected' : ''; ?>">
									<input type="checkbox" id="gpw_metadata_toggle" <?php checked($currentMetadata, '1'); ?>>
									<span class="gpw-choice-toggle"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATE_METADATA')); ?></span>
									<span class="gpw-choice-desc">Translate title, description and metadata.</span>
								</label>
							</div>
							<div id="gpw_metadata_extras_wrap" class="gpw-switchbox gpw-switchbox-row" style="display:none;">
								<label class="gpw-choice-card gpw-choice-card-single<?php echo ($currentAddCanonical === '1') ? ' is-selected' : ''; ?>">
									<input type="checkbox" id="gpw_add_canonical" <?php checked($currentAddCanonical, '1'); ?>>
									<span class="gpw-choice-toggle"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ADD_CANONICAL')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ADD_CANONICAL_DESC_WIZARD')); ?></span>
								</label>
								<label class="gpw-choice-card gpw-choice-card-single<?php echo ($currentAddAlternate === '1') ? ' is-selected' : ''; ?>">
									<input type="checkbox" id="gpw_add_alternate" <?php checked($currentAddAlternate, '1'); ?>>
									<span class="gpw-choice-toggle"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ADD_ALTERNATE')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ADD_ALTERNATE_DESC_WIZARD')); ?></span>
								</label>
								<label class="gpw-choice-card gpw-choice-card-single<?php echo ($currentSetHtmlLang === '1') ? ' is-selected' : ''; ?>">
									<input type="checkbox" id="gpw_set_html_lang" <?php checked($currentSetHtmlLang, '1'); ?>>
									<span class="gpw-choice-toggle"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SET_HTML_LANG')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SET_HTML_LANG_DESC_WIZARD')); ?></span>
								</label>
							</div>
						</section>
						<section class="gpw-panel" data-step="6" style="display:none;">
							<h2><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_URL_REWRITING_TITLE')); ?></h2>
							<p><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_URL_REWRITING_DESC')); ?></p>
							<div class="gpw-switchbox gpw-switchbox-row gpw-rewrite-primary-row">
								<label class="gpw-choice-card gpw-choice-card-single<?php echo ($currentRewriteLanguageUrl === '1') ? ' is-selected' : ''; ?>">
									<input type="checkbox" id="gpw_rewrite_language_url" <?php checked($currentRewriteLanguageUrl, '1'); ?>>
									<span class="gpw-choice-toggle"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_REWRITE_LANGUAGE_URL')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_REWRITE_LANGUAGE_URL_DESC_WIZARD')); ?></span>
								</label>
							</div>
							<div id="gpw_rewrite_children_wrap" class="gpw-switchbox gpw-switchbox-row gpw-rewrite-children-row">
								<label id="gpw_rewrite_language_alias_wrap" class="gpw-choice-card gpw-choice-card-single<?php echo ($currentRewriteLanguageAlias === '1') ? ' is-selected' : ''; ?>">
									<input type="checkbox" id="gpw_rewrite_language_alias" <?php checked($currentRewriteLanguageAlias, '1'); ?>>
									<span class="gpw-choice-toggle"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_REWRITE_LANGUAGE_ALIAS')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_REWRITE_LANGUAGE_ALIAS_DESC_WIZARD')); ?></span>
								</label>
								<label id="gpw_rewrite_page_links_wrap" class="gpw-choice-card gpw-choice-card-single<?php echo ($currentRewritePageLinks === '1') ? ' is-selected' : ''; ?>">
									<input type="checkbox" id="gpw_rewrite_page_links" <?php checked($currentRewritePageLinks, '1'); ?>>
									<span class="gpw-choice-toggle"></span>
									<span class="gpw-choice-title"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_REWRITE_PAGE_LINKS')); ?></span>
									<span class="gpw-choice-desc"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_REWRITE_PAGE_LINKS_DESC_WIZARD')); ?></span>
								</label>
							</div>
						</section>
						<section class="gpw-panel" data-step="7" style="display:none;">
							<h2><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_POSITION')); ?></h2>
							<p><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_POSITION_DESC')); ?></p>
							<select id="gpw_position">
								<option value="bottom-left" <?php selected($currentPosition, 'bottom-left'); ?>>Bottom left</option>
								<option value="bottom-right" <?php selected($currentPosition, 'bottom-right'); ?>>Bottom right</option>
								<option value="top-left" <?php selected($currentPosition, 'top-left'); ?>>Top left</option>
								<option value="top-right" <?php selected($currentPosition, 'top-right'); ?>>Top right</option>
								<option value="inline" <?php selected($currentPosition, 'inline'); ?>>Inline</option>
							</select>
							<p id="gpw-inline-hint" class="gpw-inline-hint" style="display:none;">Use shortcode <code>[gptranslate]</code> when position is inline.</p>
							<div id="gpw_completion_panel" class="gpw-completion" style="display:none;">
								<h2><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_TITLE')); ?></h2>
								<p><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_DESC')); ?></p>
								<div class="gpw-completion-table">
									<div class="gpw-completion-row"><strong><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_PROVIDER')); ?></strong><span id="gpw_done_provider"></span><a href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT')); ?></a></div>
									<div class="gpw-completion-row"><strong id="gpw_done_model_label"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_MODEL')); ?></strong><span id="gpw_done_model"></span><a href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT')); ?></a></div>
									<div class="gpw-completion-row"><strong><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_ORIGINAL_LANGUAGE')); ?></strong><span id="gpw_done_original_language"></span><a href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT')); ?></a></div>
									<div class="gpw-completion-row"><strong><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ENABLED_LANGUAGES')); ?></strong><span id="gpw_done_enabled_languages"></span><a href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT')); ?></a></div>
									<div class="gpw-completion-row"><strong><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SERVERSIDE_TRANSLATIONS')); ?></strong><span id="gpw_done_serverside"></span><a href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT')); ?></a></div>
									<div class="gpw-completion-row"><strong><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_URL_REWRITING_TITLE')); ?></strong><span id="gpw_done_rewrite"></span><a href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT')); ?></a></div>
									<div class="gpw-completion-row"><strong><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_METADATA')); ?></strong><span id="gpw_done_metadata"></span><a href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT')); ?></a></div>
									<div class="gpw-completion-row"><strong><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_POSITION')); ?></strong><span id="gpw_done_position"></span><a href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT')); ?></a></div>
								</div>
								<div class="gpw-completion-actions">
									<a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=gptranslate')); ?>"><span class="dashicons dashicons-translation gpw-start-icon"></span><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_START_TRANSLATING')); ?></a>
									<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=gptranslate-settings')); ?>"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_DONE_EDIT_SETTINGS')); ?></a>
								</div>
							</div>
						</section>
					</div>
					<div class="gpw-actions">
						<button type="button" class="button" id="gpw_prev" disabled><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_PREVIOUS')); ?></button>
						<button type="button" class="button button-primary" id="gpw_next"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_NEXT')); ?></button>
						<button type="button" class="button button-primary" id="gpw_save" style="display:none;"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_SAVECONFIG')); ?></button>
					</div>
				</div>
				<div class="gpw-footer"><?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_WIZARD_FOOTER')); ?></div>
			</div>
		</div>
		<div class="gpw-hoppy-assistant" id="gpw_hoppy_assistant" aria-live="polite">
			<button type="button" class="gpw-hoppy-close" id="gpw_hoppy_close" aria-label="Close">×</button>
			<div class="gpw-hoppy-bubble" id="gpw_hoppy_bubble"></div>
			<div class="gpw-hoppy-avatar"><img
				id="gpw_hoppy_avatar_img"
				src="<?php echo esc_url(plugins_url('assets/images/wizard-hoppy-wave.svg', __FILE__)); ?>"
				data-step1-src="<?php echo esc_url(plugins_url('assets/images/wizard-hoppy-wave.svg', __FILE__)); ?>"
				data-step2-src="<?php echo esc_url(plugins_url('assets/images/wizard-hoppy-focus.svg', __FILE__)); ?>"
				data-step3-src="<?php echo esc_url(plugins_url('assets/images/wizard-hoppy-think.svg', __FILE__)); ?>"
				data-step4-src="<?php echo esc_url(plugins_url('assets/images/wizard-hoppy-alert.svg', __FILE__)); ?>"
				data-step5-src="<?php echo esc_url(plugins_url('assets/images/wizard-hoppy-eager.svg', __FILE__)); ?>"
				data-step6-src="<?php echo esc_url(plugins_url('assets/images/wizard-hoppy-focus.svg', __FILE__)); ?>"
				data-step7-src="<?php echo esc_url(plugins_url('assets/images/wizard-hoppy-cheer.svg', __FILE__)); ?>"
				alt="Hoppy"></div>
		</div>
		<?php
	}
    
    /**
     * Translation records pages, list and edit
     *
     * @access public
     */
    public function records_page() {
        global $wpdb;

        // Edit record
        if (isset($_GET['action']) && sanitize_key($_GET['action']) == 'edit') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        	$id = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
        	$nonce = isset($_GET['_gptranslate_nonce']) ? wp_unslash($_GET['_gptranslate_nonce']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        	$opts = get_option( 'gptranslate_options', [] );
        	
        	if ( ! wp_verify_nonce( $nonce, 'gptranslate_edit_' . $id ) ) {
        		wp_die( esc_html($this->loadTranslations('PLG_GPTRANSLATE_GENERIC_SECURITY_ERROR')), 'Error', [ 'response' => 403 ] );
        	}
        	
        	$record = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            
            $translationsArray = json_decode($record->translations, true) ?? [];
            $altTranslationsArray = json_decode($record->alt_translations, true) ?? [];
            
            uksort($translationsArray, function($a, $b) {
            	return strlen($b) - strlen($a);
            });
			uksort($altTranslationsArray, function($a, $b) {
				return strlen($b) - strlen($a);
			});
            		
            // Path relativo o assoluto all'immagine della bandiera
			$flagUrlOriginal = plugins_url('flags/svg/' . esc_attr($record->languageoriginal) . '.svg', __FILE__);
            $flagUrlTranslated = plugins_url('flags/svg/' . esc_attr($record->languagetranslated) . '.svg', __FILE__);
            $urlPrefixReverseMap = $this->getCustomUrlPrefixReverseMap();
            if (!empty($urlPrefixReverseMap)) {
            	if (isset($urlPrefixReverseMap[$record->languageoriginal]))
            		$flagUrlOriginal = plugins_url('flags/svg/' . esc_attr($urlPrefixReverseMap[$record->languageoriginal]) . '.svg', __FILE__);
            	if (isset($urlPrefixReverseMap[$record->languagetranslated]))
            		$flagUrlTranslated = plugins_url('flags/svg/' . esc_attr($urlPrefixReverseMap[$record->languagetranslated]) . '.svg', __FILE__);
            }

            // Alternative flags check for edit view
            $altFlagsOpts = isset($opts['alt_flags']) && is_array($opts['alt_flags']) ? $opts['alt_flags'] : [];
            $altFlagMap = [
            		'en' => ['usa' => 'en-us', 'canada' => 'en-ca', 'ireland' => 'en-ie', 'usa_uk' => 'en-us-gb'],
            		'pt' => ['brazil' => 'pt-br'],
            		'es' => ['mexico' => 'es-mx', 'argentina' => 'es-ar', 'colombia' => 'es-co', 'spain_mexico' => 'es-es-mx'],
            		'fr' => ['quebec' => 'fr-qc'],
            		'zh' => ['taiwan' => 'zh-TW'],
            		'zt' => ['hongkong' => 'zh-HK'],
            		'de' => ['austria' => 'de-at'],
            ];
            foreach ($altFlagMap as $langCode => $variants) {
            	foreach ($variants as $country => $flagFile) {
            		if (in_array($country, $altFlagsOpts)) {
            			if ($record->languageoriginal === $langCode) {
            				$flagUrlOriginal = plugins_url('flags/svg/' . $flagFile . '.svg', __FILE__);
            			}
            			if ($record->languagetranslated === $langCode) {
            				$flagUrlTranslated = plugins_url('flags/svg/' . $flagFile . '.svg', __FILE__);
            			}
            			break;
            		}
            	}
            }
            
            $pubIcon = $record->published ? '<img src="' . plugins_url('assets/images/published.png', __FILE__) . '" alt="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_PUBLISHED_GENERIC')) . '" title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_UNPUBLISH')) . '">' // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
            						 	  : '<img src="' . plugins_url('assets/images/unpublished.png', __FILE__) . '" alt="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_UTRANSLATIONS_SHORT_CHART')) . '" title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_PUBLISH')) . '">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
			$rewriteAliasRow = '';
			if ($opts ['rewrite_language_alias'] == 1) {
				$rewriteAliasRow = '<tr>
							            <th scope="row"><label for="translated_alias" title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATED_ALIAS_DESC')) . '">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATED_ALIAS')) . '</label></th>
							            <td><input type="text" id="translated_alias" name="translated_alias" value="' . esc_attr($record->translated_alias) . '" class="regular-text code"></td>
							        </tr>';
			}
            
			echo '<h1><img class="gptranslate-plugin-icon" src="data:image/png;base64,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"/> ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_EDIT_TRANSLATION_HEADER')) . '</h1><div class="wrap">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
			echo '<form method="post" id="edit-translations" action="admin-post.php">
			    <p>
			        <input type="submit" value="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_SAVE')) . '" class="button button-primary" data-action="save_gptranslate_record">
			        <input type="submit" value="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_SAVEANDECLOSE')) . '" class="button button-primary" data-action="save_gptranslate_record_and_close">
			        <input type="submit" value="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_CANCEL')) . '" class="button button-primary" data-action="cancel_gptranslate_record">
			    </p>
			    <input type="hidden" name="languagetranslated" id="languagetranslated" value="' . esc_attr($record->languagetranslated) . '">
			    <input type="hidden" name="action" id="form_action" value="save_gptranslate_record">
			    <input type="hidden" name="id" value="' . (int) $record->id . '">
			    		
			    <table class="form-table">
			        <tr>
			            <th scope="row"><label for="pagelink" title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_LINK_PAGE_DESC')) . '">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LINK_PAGE')) . '</label></th>
			            <td><input type="text" id="pagelink" name="pagelink" value="' . esc_attr($record->pagelink) . '" class="regular-text code"></td>
			        </tr>' .
			        $rewriteAliasRow .
			        '<tr><th scope="row"><label>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_ORIGINAL')) . '</label></th><td>' . '<img src="' . esc_url($flagUrlOriginal) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:5px;">' . ' ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper($record->languageoriginal))) . '</td></tr>' .  // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
					'<tr><th scope="row"><label>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_TRANSLATED')) . '</label></th><td>' . '<img src="' . esc_url($flagUrlTranslated) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:5px;">' . ' ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper((!empty($urlPrefixReverseMap) && isset($urlPrefixReverseMap[$record->languagetranslated])) ? $urlPrefixReverseMap[$record->languagetranslated] : $record->languagetranslated))) . '</td></tr>' .  // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
			        '<tr><th scope="row"><label>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_PUBLISHED')) . '</label></th><td>' . wp_kses_post($pubIcon) . '</td></tr>' .
			        '<tr><th scope="row"><label>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_DATE')) . '</label></th><td>' . esc_html( date_i18n('l, d F Y \a\t H:i', strtotime( get_date_from_gmt($record->translate_date) ) ) ) . '</td></tr>' .
			        '<tr><th scope="row"><label>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_TRANSLATION_ENGINE')) . '</label></th><td><span class="gpt-label">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_TRANSLATION_ENGINE_' . strtoupper(esc_attr($record->translation_engine)) . '_ENGINE')) . '</span></td></tr>
			        		
			        <tr>
			            <th scope="row"><label title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATIONS_DESC')) . '">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATIONS')) . '</label></th>
			            <td>
			                <div class="gptcard gptcard-default">
			                    <div class="gptcard-header">
			                        <div class="accordion-toggle">
			                            <div class="input-group">
			                                <span class="gpt-label" aria-label="Filter">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_FILTER')) . '</span>
			                                <input type="text" name="search" value="" class="text_area">
			                                <button class="btn btn-primary" data-role="search-translations" onclick="return false;">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_GO')) . '</button>
			                                <button class="btn btn-primary" data-role="reset-search" onclick="return false;">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_RESET')) . '</button>
											<button type="button" class="btn btn-primary gpt-expand-btn" data-role="toggle-expand" title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_EXPAND_ALL_DESC')) . '">&#8597; ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_EXPAND_ALL')) . '</button>
			                                <select class="gpt-sort-select" data-role="sort-translations">
			                                    <option value="length-desc">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SORT_LENGTH_DESC')) . '</option>
			                                    <option value="alpha-asc">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SORT_ALPHA_ASC')) . '</option>
			                                    <option value="alpha-desc">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SORT_ALPHA_DESC')) . '</option>
			                                    <option value="length-asc">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SORT_LENGTH_ASC')) . '</option>
			                                </select>
			                            </div>
			                        </div>
			                    </div>
			                    <div class="gptcard-body gptcard-block ps-3 accordion-body accordion-inner gpt-translations-body">
			                        <div class="gpt-translation-header">
			                            <div class="gpt-th">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ORIGINAL_TEXT')) . '</div>
			                            <div class="gpt-th">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATED_TEXT')) . '</div>
			                            <div class="gpt-th gpt-th-actions">
			                                <button type="button" class="btn btn-success btn-adder" data-addtype="translations">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ADD_TRANSLATION')) . '</button>
			                            </div>
			                        </div>
			                        <textarea name="translations_json" id="translations_json" hidden>' . esc_textarea(json_encode($translationsArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</textarea>
			                        <div id="translations-container"></div>
			                    </div>
			                </div>
			            </td>
			        </tr>
			                        		
			        <tr class="alt_translations_' . (int)$opts['translate_altimages'] . '">
			            <th scope="row"><label title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_ALT_TRANSLATIONS_DESC')) . '">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ALT_TRANSLATIONS')) . '</label></th>
			            <td>
			                <div class="gptcard gptcard-default">
			                    <div class="gptcard-header">
			                        <div class="accordion-toggle">
			                            <div class="input-group">
			                                <span class="gpt-label" aria-label="Filter">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_FILTER')) . '</span>
			                                <input type="text" name="search" value="" class="text_area">
			                                <button class="btn btn-primary" data-role="search-translations" onclick="return false;">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_GO')) . '</button>
			                                <button class="btn btn-primary" data-role="reset-search" onclick="return false;">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_RESET')) . '</button>
			                                <button type="button" class="btn btn-primary gpt-expand-btn" data-role="toggle-expand" title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_EXPAND_ALL_DESC')) . '">&#8597; ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_EXPAND_ALL')) . '</button>
			                                <select class="gpt-sort-select" data-role="sort-translations">
			                                    <option value="length-desc">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SORT_LENGTH_DESC')) . '</option>
			                                    <option value="alpha-asc">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SORT_ALPHA_ASC')) . '</option>
			                                    <option value="alpha-desc">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SORT_ALPHA_DESC')) . '</option>
			                                    <option value="length-asc">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_SORT_LENGTH_ASC')) . '</option>
			                                </select>
			                            </div>
			                        </div>
			                    </div>
			                    <div class="gptcard-body gptcard-block ps-3 accordion-body accordion-inner gpt-translations-body">
			                        <div class="gpt-translation-header">
			                            <div class="gpt-th">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ORIGINAL_TEXT')) . '</div>
			                            <div class="gpt-th">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATED_TEXT')) . '</div>
			                            <div class="gpt-th gpt-th-actions">
			                                <button type="button" class="btn btn-success btn-adder" data-addtype="alt-translations">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ADD_ALT_TRANSLATION')) . '</button>
			                            </div>
			                        </div>
			                        <textarea name="alt_translations_json" id="alt_translations_json" hidden>' . esc_textarea(json_encode($altTranslationsArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</textarea>
			                        <div id="alt-translations-container"></div>
			                    </div>
			                </div>
			            </td>
			        </tr>
			    </table>' .
			    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce field is safe
			    wp_nonce_field('gptranslate_save_record_action', '_gptranslate_nonce') .
			'</form>';
			
			echo '<script>
				    const initialTranslations = ' . (json_encode($translationsArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}') . ';
				    const initialAltTranslations = ' . (json_encode($altTranslationsArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}') . ';

				    const PLG_GPTRANSLATE_ORIGINAL_TEXT = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_ORIGINAL_TEXT')) . '";
				    const PLG_GPTRANSLATE_TRANSLATED_TEXT = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATED_TEXT')) . '";
				    const PLG_GPTRANSLATE_DELETE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_DELETE')) . '";
				    const PLG_GPTRANSLATE_MOVE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_MOVE')) . '";
				    const PLG_GPTRANSLATE_REMOVE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_REMOVE')) . '";
				    const PLG_GPTRANSLATE_SYNC = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_SYNC')) . '";
				    const PLG_GPTRANSLATE_SYNC_TITLE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_SYNC_TITLE')) . '";
				    const PLG_GPTRANSLATE_SYNC_DESC = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_SYNC_DESC')) . '";
				    const PLG_GPTRANSLATE_SYNC_COMPLETED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_SYNC_COMPLETED')) . '";
				    const PLG_GPTRANSLATE_SYNC_ERROR = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_SYNC_ERROR')) . '";
				    const gptServerSideLink = "' . esc_url_raw(rest_url('gptranslate/v1/request')) . '";
				</script>';
        } else {
        	// FREE period
        	// echo '<div class="notice notice-info is-dismissible"><p>You’re currently using the full version of GPTranslate – completely FREE during the initial launch period! Enjoy unlimited AI-powered translations and all PRO features at no cost. 🚀</p></div>';
        	
        	// UPGRADE period
        	echo '<div class="notice notice-info is-dismissible">
			    <p>
			        <strong>GPTranslate Free is active.</strong>
			        Translate unlimited pages with up to <strong>2,500 words per page</strong>.
			        The automatic crawler processes up to <strong>10 pages per run</strong>.
			        Unlock continuous crawling, higher limits, and advanced features with
			        <a href="https://gptranslate.storejextensions.org/" target="_blank" rel="noopener noreferrer">
			            <strong>GPTranslate PRO</strong>
			        </a>.
			    </p>
			</div>';

        	// List records
        	echo '<h1><img class="gptranslate-plugin-icon" src="data:image/png;base64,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"/> ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATIONS_HEADER')) . '</h1><div class="wrap">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        	
        	// Filters section
        	$opts = get_option( 'gptranslate_options', [] );
        	$languageFilter = esc_attr( sanitize_text_field( wp_unslash( $_GET['language'] ?? '' ) ) );
        	$languages = $opts['languages'] ?? [];
        	$adminLangSwaps = array_flip($this->getCustomUrlPrefixReverseMap());

        	// Paginate records
        	$records_per_page = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
        	$valid_per_page_options = [5, 10, 25, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 9999999];
        	if (!in_array($records_per_page, $valid_per_page_options)) {
        		$records_per_page = 10;
        	}
        	
        	$searchFilter = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
        	$engineFilter = sanitize_key( wp_unslash( $_GET['engine'] ?? '' ) );
        	$publishedFilter = sanitize_key( wp_unslash( $_GET['published'] ?? '' ) );
        	$exactMatchFilter = isset($_GET['exactmatch']) && $_GET['exactmatch'] == '1' ? true : false;
        	
        	echo
        	'<form method="get" class="form-filter-container">' .
	        	'<div class="left-filter-container">' .
	        		'<input type="text" name="s" id="search-input" value="' . (isset($_GET['s']) ? esc_attr(sanitize_text_field( wp_unslash($_GET['s']))) : '') . '" placeholder="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_SEARCH')) . '" />' .
	        		'<button type="button" class="button" onclick="this.form.submit();">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_GO')) . '</button>' .
	        		'<button type="button" class="button" onclick="document.getElementById(\'search-input\').value=\'\'; this.form.submit();">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_RESET')) . '</button>' .
					'<label class="button"><input type="checkbox" name="exactmatch" value="1" ' . checked($exactMatchFilter, true, false) . ' title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_EXACT_MATCH')) . '"> ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_EXACT_MATCH_LABEL')) . '</label>' .
	        	'</div>' .
	        	'<div class="right-filter-container">' .
		        	'<input type="hidden" name="_gptranslate_nonce" value="' . esc_attr(wp_create_nonce('gptranslate_filter_action')) . '" />' .
		        	'<select name="published">' .
		        		'<option value="">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATION_ALL')) . '</option>' .
		        		'<option value="1" ' . esc_html($this->isSelected(esc_attr((isset($_GET['published']) ? esc_attr(sanitize_key( wp_unslash($_GET['published']))) : '')), '1')) . '>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_PUBLISHED_GENERIC')) . '</option>' .
		        		'<option value="0" ' . esc_html($this->isSelected(esc_attr((isset($_GET['published']) ? esc_attr(sanitize_key( wp_unslash($_GET['published']))) : '')), '0')) . '>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_UTRANSLATIONS_SHORT_CHART')) . '</option>' .
		        	'</select>' .
		        	'<select name="language">' .
		        		'<option value="">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_TRANSLATED')) . '</option>';
        	
        	
        	// Loop languages
        	foreach ($languages as $lang) {
        		if (!empty($adminLangSwaps) && isset($adminLangSwaps[$lang])) {
        			$dispLang = $adminLangSwaps[$lang];
        			echo "<option value='" . esc_attr($dispLang) . "'" . esc_html($this->isSelected($languageFilter, $dispLang)) . ">" . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper($lang))) . "</option>";
        		} else {
        			echo "<option value='" . esc_attr($lang) . "'" . esc_html($this->isSelected($languageFilter, $lang)) . ">" . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper($lang))) . "</option>";
        		}
        	}
        	
        	echo
	        		'</select>' .
					'<select name="engine">' .
						'<option value="">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_TRANSLATION_ENGINE')) . '</option>' .
						'<option value="gtranslate" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'gtranslate')) . '>Google AI</option>' .
						'<option value="chatgpt" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'chatgpt')) . '>ChatGPT</option>' .
						'<option value="gemini" '   . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'gemini'))     . '>Gemini</option>' .
						'<option value="deepseek" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'deepseek'))   . '>DeepSeek</option>' .
						'<option value="grok" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'grok'))   . '>Grok</option>' .
						'<option value="googlecloud" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'googlecloud'))   . '>Google Cloud</option>' .
						'<option value="claude" '      . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'claude'))       . '>Claude</option>' .
						'<option value="deepl" '       . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'deepl'))        . '>DeepL</option>' .
					'</select>' .
		        	'<select name="per_page">' .
						'<option value="5" ' . esc_html($this->isSelected($records_per_page, 5)) . '>5</option>' .
						'<option value="10" ' . esc_html($this->isSelected($records_per_page, 10)) . '>10</option>' .
						'<option value="25" ' . esc_html($this->isSelected($records_per_page, 25)) . '>25</option>' .
						'<option value="50" ' . esc_html($this->isSelected($records_per_page, 50)) . '>50</option>' .
						'<option value="100" ' . esc_html($this->isSelected($records_per_page, 100)) . '>100</option>' .
						'<option value="200" ' . esc_html($this->isSelected($records_per_page, 200)) . '>200</option>' .
						'<option value="500" ' . esc_html($this->isSelected($records_per_page, 500)) . '>500</option>' .
						'<option value="1000" ' . esc_html($this->isSelected($records_per_page, 1000)) . '>1000</option>' .
						'<option value="2000" ' . esc_html($this->isSelected($records_per_page, 2000)) . '>2000</option>' .
						'<option value="5000" ' . esc_html($this->isSelected($records_per_page, 5000)) . '>5000</option>' .
						'<option value="10000" ' . esc_html($this->isSelected($records_per_page, 10000)) . '>10000</option>' .
						'<option value="9999999" ' . esc_html($this->isSelected($records_per_page, 9999999)) . '>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ALL')) . '</option>' .
		        	'</select>' .
		        	'<input type="submit" class="button" value="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_FILTER')) . '" />' .
				'</div>' .
	        	'<input type="hidden" name="page" value="gptranslate" />' .
        	'</form>';
        	
        	// Bottoni Import/Export
        	echo '<div class="action-buttons-toolbar">';
        	echo '<button class="button button-primary" id="bulk-delete-btn">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_DELETE')) . '</button>';
        	echo '<button class="button button-primary" id="toggle-migration">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_MIGRATE_BTNS')) . '</button>';
        	
        	// Export CSV/XLIFF
        	$exportFormat = (isset($opts['translations_export_format']) && $opts['translations_export_format'] == '.xliff') ? 'gptranslate_export_translations_xliff' : 'gptranslate_export_translations_csv';
        	echo '<form method="post" action="' . esc_attr(admin_url('admin-post.php')) . '" style="display:inline;margin-right:10px;">';
        	if($exportFormat == 'gptranslate_export_translations_csv') {
        		wp_nonce_field('gptranslate_export_csv', 'gptranslate_export_csv_nonce');
        	} else {
        		wp_nonce_field('gptranslate_export_xliff', 'gptranslate_export_xliff_nonce');
        	}
        	echo '<input type="hidden" name="action" value="' . $exportFormat . '">';
        	echo '<input type="submit" class="button button-primary" value="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_EXPORT_TRANSLATIONS')) . '">';
        	echo '</form>';
        	
        	// Import CSV/XLIFF
        	$importFormat = (isset($opts['translations_export_format']) && $opts['translations_export_format'] == '.xliff') ? 'gptranslate_import_translations_xliff' : 'gptranslate_import_translations_csv';
        	echo '<input type="button" class="button button-primary button-import" value="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_IMPORT_TRANSLATIONS')) . '">';
        	echo '<form method="post" action="' . esc_attr(admin_url('admin-post.php')) . '" enctype="multipart/form-data" style="display:inline;">';
        	if($importFormat == 'gptranslate_import_translations_csv') {
				wp_nonce_field('gptranslate_import_csv', 'gptranslate_import_csv_nonce');
				$acceptFormat = '.csv';
        	} else {
        		wp_nonce_field('gptranslate_import_xliff', 'gptranslate_import_xliff_nonce');
        		$acceptFormat = '.xliff';
        	}
        	echo '<input type="hidden" name="action" value="' . $importFormat . '">';
        	echo '<input type="file" name="import_file" class="toggle-import hidden" accept="' . $acceptFormat . '" required>';
        	echo '<input type="submit" class="button button-primary toggle-import hidden" value="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_MIGRATE_META_CONFIRM')) . '">';
        	echo '</form>';
        	
        	echo '</div>';
        	
        	echo '<div id="migraterow" class="hidden">
					    <span class="input-group">
					        <label for="migratetranslations_currentdomain"><strong>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_MIGRATE_META_PREVIOUS_DOMAIN')) . '</strong></label>
					        <input type="text" class="form-control" id="migratetranslations_currentdomain" name="migratetranslations_currentdomain" value="">
					    </span>
					    <span class="input-group">
					        <label for="migratetranslations_newdomain"><strong>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_MIGRATE_META_NEW_DOMAIN')) . '</strong></label>
					        <input type="text" class="form-control" id="migratetranslations_newdomain" name="migratetranslations_newdomain" value="">
					    </span>
					    <button class="button button-primary" id="migrationconfirm">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_MIGRATE_META_CONFIRM')) . '</button>
					    <button class="button" id="migrationcancel">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_RESET')) . '</button>
				   </div>
				   <input type="button" class="button button-warning button-crawler" value="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER')) . '">

				   <script>
					    const PLG_GPTRANSLATE_MIGRATION_SUCCESS = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_MIGRATION_SUCCESS')) . '";
					    const PLG_GPTRANSLATE_MIGRATION_FAILED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_MIGRATION_FAILED')) . '";
					    const PLG_GPTRANSLATE_UNKNOWN_ERROR = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_UNKNOWN_ERROR')) . '";
					    const PLG_GPTRANSLATE_NETWORK_ERROR = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_NETWORK_ERROR')) . '";
						const PLG_GPTRANSLATE_BULK_DELETE_CONFIRM = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_BULK_DELETE_CONFIRM')) . '";
					    const PLG_GPTRANSLATE_BULK_DELETE_SELECT_ONE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_BULK_DELETE_SELECT_ONE')) . '";
					    const PLG_GPTRANSLATE_BULK_DELETE_SUCCESS = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_BULK_DELETE_SUCCESS')) . '";
					    const PLG_GPTRANSLATE_BULK_DELETE_ERROR = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_BULK_DELETE_ERROR')) . '";
					    const PLG_GPTRANSLATE_BULK_DELETE_NETWORK = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_BULK_DELETE_NETWORK')) . '";
						const PLG_GPTRANSLATE_CRAWLER = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER')) . '";
						const PLG_GPTRANSLATE_CRAWLER_DIALOG_TITLE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_DIALOG_TITLE')) . '";
						const PLG_GPTRANSLATE_CRAWLER_TARGET_LINK = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_TARGET_LINK')) . '";
						const PLG_GPTRANSLATE_CRAWLER_CHOOSE_TARGET_LINK = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_CHOOSE_TARGET_LINK')) . '";
						const PLG_GPTRANSLATE_CRAWLER_START = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_START')) . '";
						const PLG_GPTRANSLATE_CRAWLER_START_DESC = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_START_DESC')) . '";
						const PLG_GPTRANSLATE_CRAWLER_STARTED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_STARTED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_RUNNING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_RUNNING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_FOOTER = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_FOOTER')) . '";
						const PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_IDLE = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_IDLE')) . '";
						const PLG_GPTRANSLATE_CRAWLER_NO_URLS_PROCESSED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_NO_URLS_PROCESSED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_STOP = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_STOP')) . '";
						const PLG_GPTRANSLATE_CRAWLER_STOP_DESC = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_STOP_DESC')) . '";
						const PLG_GPTRANSLATE_CRAWLER_STARTING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_STARTING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_STOPPING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_STOPPING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_STOPPED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_STOPPED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_NO_SWITCHER_DETECTED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_NO_SWITCHER_DETECTED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_TRANSLATION_FAILURES_DETECTED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_TRANSLATION_FAILURES_DETECTED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_COMPLETED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_COMPLETED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_LOADING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_LOADING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_TRANSLATING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_TRANSLATING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_PAGE_COMPLETED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_PAGE_COMPLETED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_REFRESHING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_REFRESHING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_NOLANG_SELECTOR = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_NOLANG_SELECTOR')) . '";
						const PLG_GPTRANSLATE_CRAWLER_EXPORT_XMLSITEMAP = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_EXPORT_XMLSITEMAP')) . '";
						const PLG_GPTRANSLATE_CRAWLER_SINGLE_URL_OPTION = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_SINGLE_URL_OPTION')) . '";
						const PLG_GPTRANSLATE_CRAWLER_SITEMAP_URL_LABEL = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_SITEMAP_URL_LABEL')) . '";
						const PLG_GPTRANSLATE_CRAWLER_SITEMAP_LANGUAGE_LABEL = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_SITEMAP_LANGUAGE_LABEL')) . '";
						const PLG_GPTRANSLATE_CRAWLER_SITEMAP_ALL_LANGUAGES = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_SITEMAP_ALL_LANGUAGES')) . '";
						const PLG_GPTRANSLATE_CRAWLER_SITEMAP_COPIED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_SITEMAP_COPIED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_URL_SKIPPED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_URL_SKIPPED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_BATCH_URLS_OPTION = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_BATCH_URLS_OPTION')) . '";
						const PLG_GPTRANSLATE_CRAWLER_BATCH_URLS_PLACEHOLDER = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_BATCH_URLS_PLACEHOLDER')) . '";
						var gptranslateBaseCrawlerHome = "' . esc_js( trailingslashit( get_site_url() ) ) . '";
						var gptranslateSitemapUrl = "' . esc_js( rest_url( 'gptranslate/v1/sitemap.xml' ) ) . '";
						var gptranslateDefaultLanguage = "' . $opts['language'] . '";
						var gptranslateCrawlerTimeout = "' . (isset($opts['crawler_timeout']) ? $opts['crawler_timeout'] : '60') . '";
						var gptranslateCrawlerExclusions = "' . esc_js(gpt_crawler_exclusions_list($opts)) . '";
						var gptranslateCrawlerSkipTranslated = ' . (int)($opts['crawler_skip_translated'] ?? 0) . ';
						var gptranslateCrawlerNoSwitcherAutostop = ' . (int)($opts['crawler_no_switcher_autostop'] ?? 1) . ';
						var gptSubfolderInstallation = ' . (int)($opts['subfolder_installation'] ?? 0) . ';
						var gptranslateRewriteLanguageUrl = ' . (int)$opts['rewrite_language_url'] . ';
						var gptranslateOmitPrefixOriginalLanguage = ' . (isset($opts['omit_prefix_original_language']) ? (int)$opts['omit_prefix_original_language'] : 0) . ';
						var gptVersionNumeric = ' . 0 . ';
						var gptranslateSitemapAvailableLanguages = ' . wp_json_encode(gptranslate_get_available_languages()) . ';
				   </script>';
				        	
        	
        	echo '<table class="widefat fixed striped">';
        	echo '<thead><tr>';
        	echo '<th style="width: 1%"><input class="form-check-input" autocomplete="off" type="checkbox" id="checkall"></th>';
        	echo '<th style="width: 2%;;white-space:nowrap">ID</th>';
        	if($opts['rewrite_language_alias'] == 1) {
	        	echo '<th style="width: 18%">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LINK_PAGE')) . '</th>';
        		echo '<th style="width: 18%">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATED_ALIAS')) . '</th>';
	        	echo '<th style="width: 18%">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_ORIGINAL_TRANSLATED')) . '</th>';
        	} else {
        		echo '<th style="width: 25%">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LINK_PAGE')) . '</th>';
        		echo '<th style="width: 20%">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_ORIGINAL_TRANSLATED')) . '</th>';
        	}
        	echo '<th>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_ORIGINAL')) . '</th>';
        	echo '<th>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_TRANSLATED')) . '</th>';
        	echo '<th>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_PUBLISHED_GENERIC')) . '</th>';
        	echo '<th style="width:5%">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATIONS_ENGINE')) . '</th>';
        	echo '<th>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATIONS_DATE')) . '</th>';
        	echo '<th>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ACTIONS')) . '</th>';
        	echo '</tr></thead>';
        	
        	echo '<tbody>';
        	
        	$current_page = isset($_GET['paged']) && is_numeric($_GET['paged']) ? (int)$_GET['paged'] : 1;
        	$offset = ($current_page - 1) * $records_per_page;
        	$sql_count = "SELECT COUNT(*) FROM {$this->table_name} WHERE 1=1";
        	
        	// Add dynamic filters
        	if (!empty($searchFilter)) {
        		if ($exactMatchFilter) {
        			// Ricerca esatta
        			$sql_count .= " AND (pagelink = '" . esc_sql($searchFilter) . "' OR translated_alias = '" . esc_sql($searchFilter) . "')";
        		} else {
        			// Ricerca LIKE (comportamento attuale)
        			$sql_count .= " AND (pagelink LIKE '%" . esc_sql($searchFilter) . "%' OR translated_alias LIKE '%" . esc_sql($searchFilter) . "%' OR translations LIKE '%" . esc_sql($searchFilter) . "%'" . " OR alt_translations LIKE '%" . esc_sql($searchFilter) . "%'" . ")";
        		}
        	}
        	if ($publishedFilter !== '') {
        		$sql_count .= " AND published = '" . esc_sql($publishedFilter) . "'";
        	}
        	if (!empty($languageFilter)) {
        		$sql_count .= " AND languagetranslated = '" . esc_sql($languageFilter) . "'";
        	}
        	if (!empty($engineFilter)) {
        		$sql_count .= " AND translation_engine = '" . esc_sql($engineFilter) . "'";
        	}
        	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic query built with placeholders, safely prepared
        	$total_records = $wpdb->get_var($sql_count); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        	$total_pages = ceil($total_records / $records_per_page);
        	
        	// Load records count with filtering
        	$sql_data = "SELECT * FROM {$this->table_name} WHERE 1=1";
        	
        	// Add dynamic filters
        	if (!empty($searchFilter)) {
        		if ($exactMatchFilter) {
        			// Ricerca esatta
        			$sql_data .= " AND (pagelink = '" . esc_sql($searchFilter) . "' OR translated_alias = '" . esc_sql($searchFilter) . "')";
        		} else {
        			// Ricerca LIKE (comportamento attuale)
        			$sql_data .= " AND (pagelink LIKE '%" . esc_sql($searchFilter) . "%' OR translated_alias LIKE '%" . esc_sql($searchFilter) . "%' OR translations LIKE '%" . esc_sql($searchFilter) . "%'" . " OR alt_translations LIKE '%" . esc_sql($searchFilter) . "%'" . ")";
        		}
        	}
        	if ($publishedFilter !== '') {
        		$sql_data .= " AND published = '" . esc_sql($publishedFilter) . "'";
        	}
        	if (!empty($languageFilter)) {
        		$sql_data .= " AND languagetranslated = '" . esc_sql($languageFilter) . "'";
        	}
        	if (!empty($engineFilter)) {
        		$sql_data .= " AND translation_engine = '" . esc_sql($engineFilter) . "'";
        	}
        	$sql_data .= " ORDER BY translate_date DESC LIMIT $records_per_page OFFSET $offset";
        	
        	// Load records with filtering and pagination
        	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic query built with placeholders, safely prepared
        	$records = $wpdb->get_results($sql_data); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        	
        	// Message for no translations
        	if (!count($records) && stripos($sql_data, "AND") === false) {
        		echo '<div class="notice notice-success is-dismissible" id="notranslations-notice">';
        		echo '<p>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_NO_TRANSLATIONS')) . '</p>';
        		echo '</div>';
        		?>
				<div id="gptranslate-zero-state" class="gptranslate-zero-state">
					<div class="gptranslate-zero-icon">
						<svg fill="#222222" height="96px" width="96px" version="1.1" id="XMLID_275_" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 24 24" xml:space="preserve">
							<g id="language">
								<g>
									<path d="M12,24C5.4,24,0,18.6,0,12S5.4,0,12,0s12,5.4,12,12S18.6,24,12,24z M9.5,17c0.6,3.1,1.7,5,2.5,5s1.9-1.9,2.5-5H9.5z
										 M16.6,17c-0.3,1.7-0.8,3.3-1.4,4.5c2.3-0.8,4.3-2.4,5.5-4.5H16.6z M3.3,17c1.2,2.1,3.2,3.7,5.5,4.5c-0.6-1.2-1.1-2.8-1.4-4.5H3.3
										z M16.9,15h4.7c0.2-0.9,0.4-2,0.4-3s-0.2-2.1-0.5-3h-4.7c0.2,1,0.2,2,0.2,3S17,14,16.9,15z M9.2,15h5.7c0.1-0.9,0.2-1.9,0.2-3
										S15,9.9,14.9,9H9.2C9.1,9.9,9,10.9,9,12C9,13.1,9.1,14.1,9.2,15z M2.5,15h4.7c-0.1-1-0.1-2-0.1-3s0-2,0.1-3H2.5C2.2,9.9,2,11,2,12
										S2.2,14.1,2.5,15z M16.6,7h4.1c-1.2-2.1-3.2-3.7-5.5-4.5C15.8,3.7,16.3,5.3,16.6,7z M9.5,7h5.1c-0.6-3.1-1.7-5-2.5-5
										C11.3,2,10.1,3.9,9.5,7z M3.3,7h4.1c0.3-1.7,0.8-3.3,1.4-4.5C6.5,3.3,4.6,4.9,3.3,7z"/>
								</g>
							</g>
						</svg>
					</div>
			
					<div class="gptranslate-zero-title">
						<?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ZERO_TITLE')); ?>
					</div>
			
					<p class="gptranslate-zero-desc">
						<?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ZERO_DESC')); ?>
					</p>
			
					<button id="gptranslate-start-crawler" class="button button-primary button-hero">
						<span class="dashicons-before dashicons-translation" aria-hidden="true"></span>
						<?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ZERO_BUTTON')); ?>
					</button>
			
					<p class="gptranslate-zero-hint">
						<?php echo esc_html($this->loadTranslations('PLG_GPTRANSLATE_ZERO_HINT')); ?>
					</p>
				</div>
				<?php
			}
        	
			$urlPrefixReverseMap = $this->getCustomUrlPrefixReverseMap();
        	foreach ( $records as $r ) {
        		// Build a short summary of the translations
        		$tr = json_decode( $r->translations, true );
        		if ( is_array( $tr ) ) {
        			$pairs = array_map(
        					function( $k, $v ) {
        						return esc_html( $k ) . ' → ' . esc_html( $v );
        					},
        					array_keys( $tr ),
        					array_values( $tr )
        					);
        			$short = implode( ', ', $pairs );
        			$short = mb_substr( $short, 0, 80 ) . ( mb_strlen( $short ) > 80 ? '…' : '' );
        		} else {
        			$short = '';
        		}
        		
        		// Escape all output
        		$id       = (int) $r->id;
        		$link = wp_nonce_url( admin_url( "admin.php?page=gptranslate&action=edit&edit={$id}" ), 'gptranslate_edit_' . $id, '_gptranslate_nonce' );
        		$deleteLink = wp_nonce_url( admin_url( "admin.php?page=gptranslate&action=delete_translation&translation_id={$id}" ), 'gptranslate_delete_' . $id, '_gptranslate_nonce' );
        		$origLang = esc_html( strtoupper( $r->languageoriginal ) );
        		$transLang = esc_html( strtoupper( $r->languagetranslated ) );
        		$pub      = $r->published ? esc_html($this->loadTranslations('PLG_GPTRANSLATE_YES')) : esc_html($this->loadTranslations('PLG_GPTRANSLATE_NO'));
        		$engine   = esc_html( $r->translation_engine );
        		$date     = esc_html( $r->translate_date );
        		
        		$langOriginal      = esc_attr($r->languageoriginal);
        		
        		// Path relativo o assoluto all'immagine della bandiera
        		$flagUrlOriginal = plugins_url('flags/svg/' . $r->languageoriginal . '.svg', __FILE__);
        		$flagOriginal = '<img src="' . esc_url($flagUrlOriginal) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:4px;">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        		$flagUrlTranslated = plugins_url('flags/svg/' . $r->languagetranslated . '.svg', __FILE__);
        		$flagTranslated = '<img src="' . esc_url($flagUrlTranslated) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:4px;">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        		if (!empty($urlPrefixReverseMap)) {
        			if (isset($urlPrefixReverseMap[$r->languageoriginal])) {
        				$flagUrlOriginal = plugins_url('flags/svg/' . $urlPrefixReverseMap[$r->languageoriginal] . '.svg', __FILE__);
        				$flagOriginal = '<img src="' . esc_url($flagUrlOriginal) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:4px;">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        			}
        			if (isset($urlPrefixReverseMap[$r->languagetranslated])) {
        				$flagUrlTranslated = plugins_url('flags/svg/' . $urlPrefixReverseMap[$r->languagetranslated] . '.svg', __FILE__);
        				$flagTranslated = '<img src="' . esc_url($flagUrlTranslated) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:4px;">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        			}
        		}

        		// Alternative flags check for list view
        		$altFlagsOpts = isset($opts['alt_flags']) && is_array($opts['alt_flags']) ? $opts['alt_flags'] : [];
        		$altFlagMap = [
        				'en' => ['usa' => 'en-us', 'canada' => 'en-ca', 'ireland' => 'en-ie', 'usa_uk' => 'en-us-gb'],
        				'pt' => ['brazil' => 'pt-br'],
        				'es' => ['mexico' => 'es-mx', 'argentina' => 'es-ar', 'colombia' => 'es-co', 'spain_mexico' => 'es-es-mx'],
        				'fr' => ['quebec' => 'fr-qc'],
        				'zh' => ['taiwan' => 'zh-TW'],
        				'zt' => ['hongkong' => 'zh-HK'],
        				'de' => ['austria' => 'de-at'],
        		];
        		foreach ($altFlagMap as $langCode => $variants) {
        			foreach ($variants as $country => $flagFile) {
        				if (in_array($country, $altFlagsOpts)) {
        					if ($r->languageoriginal === $langCode) {
        						$flagUrlOriginal = plugins_url('flags/svg/' . $flagFile . '.svg', __FILE__);
        						$flagOriginal = '<img src="' . esc_url($flagUrlOriginal) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:4px;">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        					}
        					if ($r->languagetranslated === $langCode) {
        						$flagUrlTranslated = plugins_url('flags/svg/' . $flagFile . '.svg', __FILE__);
        						$flagTranslated = '<img src="' . esc_url($flagUrlTranslated) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:4px;">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        					}
        					break;
        				}
        			}
        		}

        		$togglePublishedUrl = wp_nonce_url(
					admin_url("admin.php?page=gptranslate&action=toggle_published&translation_id={$id}"),
					'gptranslate_toggle_' . $id,
					'_gptranslate_nonce'
				);
        		
        		$pubIcon = $r->published ? '<img src="' . plugins_url('assets/images/published.png', __FILE__) . '" alt="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_PUBLISHED_GENERIC')) . '" title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_UNPUBLISH')) . '">' // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        								 : '<img src="' . plugins_url('assets/images/unpublished.png', __FILE__) . '" alt="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_UTRANSLATIONS_SHORT_CHART')) . '" title="' . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_PUBLISH')) . '">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        				
        				
        		$pub = $r->published ? "<a href='{$togglePublishedUrl}' class='gpt-toggle gpt-published' title='" . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_UNPUBLISH')) . "'>" . $pubIcon . "</a>"
		        					 : "<a href='{$togglePublishedUrl}' class='gpt-toggle gpt-unpublished' title='" . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_PUBLISH')) . "'>" . $pubIcon . "</a>";

				$local_date = get_date_from_gmt($date);
		        					 
        		echo '<tr>';
        		echo "<td style='width: 1%'><input class='form-check-input' autocomplete='off' type='checkbox' id='cb0' name='gptid[]' value='" . esc_attr($r->id) . "'></td>";
        		echo "<td style='width: 2%;white-space:nowrap'>". esc_html($r->id) . "</td>";
        		echo "<td><a href='" . esc_attr( $link ) . "'><span class='icon-style' aria-hidden='true'>📝</span>" . esc_html( $r->pagelink ) . "</a><a class='doublesize-icon' href='" . esc_attr( $r->pagelink ) . "' target='_blank'>↗</a></td>";
        		if($opts['rewrite_language_alias'] == 1) {
        			echo $r->translated_alias ? "<td><a href='" . esc_attr( $r->translated_alias ) . "'>" . esc_html( $r->translated_alias ) . "</a><a class='doublesize-icon' href='" . esc_attr( $r->translated_alias ) . "' target='_blank'>↗</a></td>" : '<td>-</td>';
        		}
        		echo "<td>" . esc_html($short) . "</td>";
        		echo "<td>" . wp_kses_post($flagOriginal) . " " . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper($langOriginal))) . "</td>";
        		echo "<td>" . wp_kses_post($flagTranslated) . " " . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper((!empty($urlPrefixReverseMap) && isset($urlPrefixReverseMap[$r->languagetranslated])) ? $urlPrefixReverseMap[$r->languagetranslated] : esc_attr($r->languagetranslated)))) . "</td>";
        		echo "<td>" . wp_kses_post($pub) . "</td>";
        		echo "<td><span class='gpt-label'>" . esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_TRANSLATION_ENGINE_' . strtoupper($engine) . '_ENGINE')) . "</span></td>";
        		echo "<td>" . esc_html( date_i18n('l, d F Y \a\t H:i', strtotime($local_date)) ) . "</td>";
        		echo "<td><a href='" . esc_attr($link) . "'>" . esc_html($this->loadTranslations('PLG_GPTRANSLATE_EDIT')) . "</a> | <a href='" . esc_attr($deleteLink) . "' onclick=\"return confirm('" . esc_attr($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATION_DELETE_CONFIRM')) . "');\">" . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATION_DELETE')) . "</a></td>";
        		echo '</tr>';
        	}
        	echo '</tbody>';
        	echo '</table>';
        	
	        if ($total_pages > 1) {
	        	echo '<div class="tablenav"><div class="tablenav-pages">';
	        	for ($i = 1; $i <= $total_pages; $i++) {
	        		$url = add_query_arg(array_merge($_GET, ['paged' => $i]), admin_url('admin.php'));
	        		$class = ($i == $current_page) ? "class='current-page button'" : "class='button'";
	        		echo "<a " . wp_kses_post($class) . " href='" . esc_url($url) . "'>" . esc_html($i) . "</a> ";
	        	}
	        	echo '</div></div>';
	        }
        }
        
        echo '</div>';
        echo '</div>';
    }

    /**
     * Load language file and translations
     * @return array
     */
    public function loadTranslations($key) {
    	// Text translations
    	static $adminLanguageStrings = null;

    	if($adminLanguageStrings === null) {
    		// Use GPTRANSLATE_CURRENT_LANG if defined (server-side language), fallback to blog language
    		$langTag = defined('GPTRANSLATE_CURRENT_LANG') ? GPTRANSLATE_CURRENT_LANG : get_bloginfo('language');

    		// Normalize language tag: "it" -> "it-IT"
    		if(strlen($langTag) == 2) {
    			$langTag = $langTag . '-' . strtoupper($langTag);
    		}

    		// Try to load the specific language file
    		$adminLanguageFile = dirname(__FILE__) . "/language/" . $langTag . "/gptranslate.ini";
    		if(!file_exists($adminLanguageFile)) {
    			// Fallback to English if specific language file doesn't exist
    			$adminLanguageFile = dirname(__FILE__) . "/language/en-GB/gptranslate.ini";
    		}

    		$adminLanguageStrings = array();
    		if(file_exists($adminLanguageFile)) {
    			$adminLanguageStrings = parse_ini_file($adminLanguageFile, false, INI_SCANNER_NORMAL);
    		}
    	}

    	if(array_key_exists($key, $adminLanguageStrings)) {
    		return $adminLanguageStrings[$key];
    	}

    	return $key;
    }
    
    /**
     * Load language file and translations
     * @return array
     */
    public static function loadTranslation($key) {
    	// Text translations
    	static $adminLanguageStrings = null;

    	if($adminLanguageStrings === null) {
    		// Use GPTRANSLATE_CURRENT_LANG if defined (server-side language), fallback to blog language
    		$langTag = defined('GPTRANSLATE_CURRENT_LANG') ? GPTRANSLATE_CURRENT_LANG : get_bloginfo('language');

    		// Normalize language tag: "it" -> "it-IT"
    		if(strlen($langTag) == 2) {
    			$langTag = $langTag . '-' . strtoupper($langTag);
    		}

    		// Try to load the specific language file
    		$adminLanguageFile = dirname(__FILE__) . "/language/" . $langTag . "/gptranslate.ini";
    		if(!file_exists($adminLanguageFile)) {
    			// Fallback to English if specific language file doesn't exist
    			$adminLanguageFile = dirname(__FILE__) . "/language/en-GB/gptranslate.ini";
    		}

    		$adminLanguageStrings = array();
    		if(file_exists($adminLanguageFile)) {
    			$adminLanguageStrings = parse_ini_file($adminLanguageFile, false, INI_SCANNER_NORMAL);
    		}
    	}

    	if(array_key_exists($key, $adminLanguageStrings)) {
    		return $adminLanguageStrings[$key];
    	}

    	return $key;
    }
    
    /**
     * Save translation record
     *
     * @access public
     */
    public function save_record() {
		global $wpdb;

		// Retrieve and sanitize basic inputs
		$id = isset ( $_POST ['id'] ) ? intval ( $_POST ['id'] ) : 0;
		$formAction = isset ( $_POST ['action'] ) ? sanitize_key ( $_POST ['action'] ) : '';

		if ( !isset($_POST['_gptranslate_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_gptranslate_nonce'])), 'gptranslate_save_record_action') ) { 
			wp_die(esc_html($this->loadTranslations('PLG_GPTRANSLATE_GENERIC_SECURITY_ERROR')), 'gptranslate');
		}
				
		// Handle cancel action
		if ($formAction === 'cancel_gptranslate_record') {
			wp_redirect ( admin_url ( 'admin.php?page=gptranslate' ) );
			exit ();
		}

		// Sanitize pagelink
		$pagelink = isset ( $_POST ['pagelink'] ) ? sanitize_text_field ( wp_unslash ( $_POST ['pagelink'] ) ) : '';
		
		// Sanitize translated_alias
		$translatedAlias = isset ( $_POST ['translated_alias'] ) ? sanitize_text_field ( wp_unslash ( $_POST ['translated_alias'] ) ) : '';

		// Process and sanitize translations JSON
		$raw_translations = filter_input( INPUT_POST, 'translations_json', FILTER_UNSAFE_RAW );
		$raw_translations = is_string($raw_translations) ? $raw_translations : '[]';
		
		$decoded_translations = json_decode ( $raw_translations, true );
		if (! is_array ( $decoded_translations )) {
			wp_die ( esc_html($this->loadTranslations('PLG_GPTRANSLATE_INVALID_JSON_TRANSLATIONS')), esc_html($this->loadTranslations('PLG_GPTRANSLATE_GENERIC_ERROR')), [ 
					'response' => 400
			] );
		}
		$clean_translations = $decoded_translations;
		$sanitized_translations_json = wp_json_encode ( $clean_translations );

		// Process and sanitize alternative translations JSON
		$raw_alt = filter_input( INPUT_POST, 'alt_translations_json', FILTER_UNSAFE_RAW );
		$raw_alt = is_string($raw_translations) ? $raw_alt : '[]';
		
		$decoded_alt = json_decode ( $raw_alt, true );
		if (! is_array ( $decoded_alt )) {
			wp_die ( esc_html($this->loadTranslations('PLG_GPTRANSLATE_INVALID_JSON_ALTTRANSLATIONS')), esc_html($this->loadTranslations('PLG_GPTRANSLATE_GENERIC_ERROR')), [ 
					'response' => 400
			] );
		}
		$clean_alt = $decoded_alt;
		$sanitized_alt_json = wp_json_encode ( $clean_alt );

		// Update database record
		$wpdb->update ( $this->table_name, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				'pagelink' => $pagelink,
				'translated_alias' => $translatedAlias,
				'translations' => $sanitized_translations_json,
				'alt_translations' => $sanitized_alt_json
		], [ 
				'id' => $id
		], [ 
				'%s',
				'%s',
				'%s'
		], [ 
				'%d'
		] );

		// Redirect based on action
		if ($formAction === 'save_gptranslate_record_and_close') {
			wp_redirect ( admin_url ( 'admin.php?page=gptranslate' ) );
		} else {
			$url = admin_url( 'admin.php?page=gptranslate&action=edit&edit=' . $id );
			$url = wp_nonce_url( $url, 'gptranslate_edit_' . $id, '_gptranslate_nonce' );
			wp_redirect( html_entity_decode( $url ) );
		}
		exit ();
	}
    
    public function gptranslate_handle_deletion() {
    	// 1) Verify nonce
    	$id    = isset( $_GET['translation_id'] ) ? intval( $_GET['translation_id'] ) : 0;
    	$nonce = isset( $_GET['_gptranslate_nonce'] ) ? wp_unslash( $_GET['_gptranslate_nonce'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    	
    	if ( ! wp_verify_nonce( $nonce, 'gptranslate_delete_' . $id ) ) {
    		wp_die( esc_html($this->loadTranslations('PLG_GPTRANSLATE_GENERIC_SECURITY_ERROR')), 'Error', [ 'response' => 403 ] );
    	}
    	
    	// 2) Delete the row
    	global $wpdb;
    	$table = $wpdb->prefix . 'gptranslate';
    	$deleted = $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    	
    	// 3) Redirect back with a message
    	$redirect_url = add_query_arg(
    			[
    					'page'    => 'gptranslate',
    					'deleted' => $deleted ? '1' : '0',
    			],
    			admin_url( 'admin.php' )
    			);
    	wp_redirect( $redirect_url );
    	exit;
    }
    

    /**
     * Add main app frontend script
     *
     * @access public
     */
    public function enqueue_frontend_scripts() {
    	// Pages excluded from translation ("Exclude links from rewriting" patterns) get no language switcher and no translation script
    	if ( ! empty( $GLOBALS['gptranslate_page_excluded'] ) ) {
    		return;
    	}

    	// Skip loading the translation script entirely on 404 pages, unless the admin
    	// explicitly opted in to also translate them via the "Translate 404 pages" setting.
    	if ( is_404() ) {
    		$skipSettings = get_option( 'gptranslate_options', [] );
    		if ( empty( $skipSettings['translate_404_pages'] ) ) {
    			return;
    		}
    	}

    	// Ask the browser not to translate the page: its translated texts would be read and stored as translations
    	$browserSettings = get_option( 'gptranslate_options', [] );
    	if ( ! empty( $browserSettings['disable_browser_translation'] ) ) {
    		add_action( 'wp_head', function() {
    			echo '<meta name="google" content="notranslate">' . "\n";
    		}, 2 );
    	}

    	add_filter('script_loader_tag', function($tag, $handle) {
    		if ($handle === 'gptranslate-responsivevoice') {
    			return str_replace('<script ', '<script defer ', $tag);
    		}
    		
    		if ($handle === 'gptranslate-jsonrepair') {
    			return str_replace('<script ', '<script type="module" ', $tag);
    		}
    		
    		if ($handle === 'gptranslate-bstoast') {
    			return str_replace('<script ', '<script type="module" ', $tag);
    		}
			if ($handle === 'gptranslate-main') {
				// 1) prendi i valori raw
				$raw_uri  = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
				$raw_host = isset($_SERVER['HTTP_HOST']) ? wp_unslash($_SERVER['HTTP_HOST']) : '';

				// 2) unslash WP
				$unslashed_uri = wp_unslash ( $raw_uri );
				$unslashed_host = wp_unslash ( $raw_host );

				// 3) sanitizza URI come URL
				$orig_url = esc_url_raw ( $unslashed_uri );
				// - accetta path e query, rimuove caratteri pericolosi

				// 4) sanitizza host
				// a) rimuovi tag e control chars
				$host_clean = sanitize_text_field ( $unslashed_host );
				// b) mantieni solo [a-z0-9.-] per sicurezza
				$orig_domain = preg_replace ( '/[^a-z0-9.-]/i', '', $host_clean );

				// 5) infine escape per attributo HTML
				return str_replace ( '<script ', sprintf ( '<script type="module" data-gt-orig-url="%s" data-gt-orig-domain="%s" data-gt-widget-id="1" ', esc_attr ( $orig_url ), esc_attr ( $orig_domain ) ), $tag );
			}
    		
    		return $tag;
    	}, 10, 2);
    	
		$settings = get_option("gptranslate_options");

		// Excluded languages check
		$excludedLangs = isset($settings['excluded_languages']) ? (array) $settings['excluded_languages'] : [];
		if (!empty($excludedLangs) && defined ( 'GPTRANSLATE_CURRENT_LANG' )) {
			if (in_array(GPTRANSLATE_CURRENT_LANG, $excludedLangs, true)) {
				return;
			}
		}

		// Move default language to the first one in the list
		if($settings ['default_language_first']) {
			if(!isset($settings ['languages'])) {
				$settings ['languages'] = array_map ( 'strtolower', [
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
			}
			$defaultLanguageKeyIndex = array_search($settings ['language'], $settings ['languages']);
			if ($defaultLanguageKeyIndex !== false) {
				// Remove the 'de' element from its current position
				$defaultLanguage = $settings ['languages'][$defaultLanguageKeyIndex];
				unset($settings ['languages'][$defaultLanguageKeyIndex]);
				
				// Re-index the array to maintain numerical indexes
				$settings ['languages'] = array_values($settings ['languages']);
				
				// Add 'de' to the beginning of the array
				array_unshift($settings ['languages'], $defaultLanguage);
			}
		}
		
		// build alt_flags array
		$alt_flags = array ();
		$raw_alt_flags = isset($settings ['alt_flags']) ? $settings ['alt_flags'] : [];
		foreach ( $raw_alt_flags as $country ) {
			if ($country == 'usa' || $country == 'canada' || $country == 'ireland' || $country == 'usa_uk')
				$alt_flags ['en'] = $country;
				elseif ($country == 'brazil')
				$alt_flags ['pt'] = $country;
				elseif ($country == 'mexico' or $country == 'argentina' or $country == 'colombia' or $country == 'spain_mexico')
				$alt_flags ['es'] = $country;
				elseif ($country == 'quebec')
				$alt_flags ['fr'] = $country;
				elseif ($country == 'taiwan')
				$alt_flags ['zh'] = $country;
				elseif ($country == 'hongkong')
				$alt_flags ['zt'] = $country;
				elseif ($country == 'austria')
				$alt_flags ['de'] = $country;
		}

		// Build float position variables
		$float_position = $settings ['float_position'];
		if($float_position != 'inline'){
			list ( $switcher_vertical_position, $switcher_horizontal_position ) = explode ( '-', $float_position );
		} else {
			list ( $switcher_vertical_position, $switcher_horizontal_position ) = ['inline', 'inline'];
		}
		
		// Set local flags path
		$flagsPath = trailingslashit(plugins_url('flags', __FILE__));
		
		// Ensure a default array value
		if(!isset($settings['realtime_translations_retrigger_events'])) {
			$settings['realtime_translations_retrigger_events'] = ['click'];
			$settings['realtime_translations_retrigger_events_delay'] = 200;
		}
		if(!isset ( $settings ['realtime_translations_retrigger_force_google'] )) {
			$settings ['realtime_translations_retrigger_force_google'] = 0;
		}
		if(!isset ( $settings ['realtime_translations_retrigger_do_not_revert'] )) {
			$settings ['realtime_translations_retrigger_do_not_revert'] = 0;
		}
		if(!isset ( $settings ['realtime_translations_retrigger_scope_selector'] )) {
			$settings ['realtime_translations_retrigger_scope_selector'] = '';
		}
		if(!isset ( $settings ['translate_srcimages'] )) {
			$settings ['translate_srcimages'] = 0;
		}
		if(!isset ( $settings ['translate_srciframes'] )) {
			$settings ['translate_srciframes'] = 0;
		}
		if(!isset ( $settings ['translate_srcvideos'] )) {
			$settings ['translate_srcvideos'] = 0;
		}
		if(!isset ( $settings ['css_selector_realtime_translations_retrigger'] )) {
			$settings ['css_selector_realtime_translations_retrigger'] = '';
		}
		if(!isset($settings ['serverside_translations_language_switching_mode'])) {
			$settings ['serverside_translations_language_switching_mode'] = 'url';
		}
		if(!isset($settings ['excluded_alias_slugs'])) {
			$settings ['excluded_alias_slugs'] = '';
		}
		if(!isset($settings ['popup_shadow'])) {
			$settings ['popup_shadow'] = 1;
		}
		if(!isset($settings ['wrap_excluded_words'])) {
			$settings ['wrap_excluded_words'] = 1;
		}
		if(!isset($settings ['transliterate_urls'])) {
			$settings ['transliterate_urls'] = 0;
		}
		if(!isset($settings ['force_ascii_url_aliases'])) {
			$settings ['force_ascii_url_aliases'] = 0;
		}
		if(!isset($settings ['rewrite_form_actions'])) {
			$settings ['rewrite_form_actions'] = 0;
		}
		if(!isset($settings ['translate_iframe_locale'])) {
			$settings ['translate_iframe_locale'] = 0;
		}
		if(!isset($settings ['metadata_words_leafnodes_excluded'])) {
			$settings ['metadata_words_leafnodes_excluded'] = 0;
		}
		
		wp_register_script('gptranslate-main-inline', '', [], $this->version, true);
		wp_enqueue_script('gptranslate-main-inline');

		// SECURITY: the configured AI provider API key must never be sent to
		// the browser. Every supported engine (ChatGPT/gpt-*, DeepSeek, Grok, Gemini, Claude,
		// DeepL, Google Cloud Translation) is now proxied server-side - see the
		// 'chatgpttranslations' / 'deepseektranslations' / 'groktranslations' /
		// 'geministranslations' / 'claudetranslations' / 'deepltranslations' /
		// 'googlecloudtranslations' REST tasks below - so the client-side translation code
		// never needs the real key for any engine, and it is never emitted here in any form
		// (not even reversibly obfuscated, which is not a security control anyway). Some
		// client code paths (the Google Cloud Translation guards in translateMetaData) still
		// need to know WHETHER a key is configured at all, without ever seeing its value, so a
		// plain boolean is emitted instead of the key itself.
		$chatgptApiKeyConfigured = !empty($settings['chatgpt_apikey']) ? 'true' : 'false';

		$ajaxEndpoint = esc_url_raw(rest_url('gptranslate/v1/request'));

		// Language URL rewriting: URLs of the page in each language (the ones of the hreflang tags, translated aliases included),
		// used as real links by the language switcher
		$gptLanguageUrls = array();
		if (!empty($settings['rewrite_language_url']) && !defined('POLYLANG_VERSION') && function_exists('gpt_get_alternate_language_urls')) {
			$gptLanguageUrls = (array) gpt_get_alternate_language_urls($settings, (array) (isset($settings['languages']) ? $settings['languages'] : array()));
		}

		$inlineScript = 'var gptServerSideLink = "' . esc_js($ajaxEndpoint) . '";';
		$inlineScript .= 'var gptLanguageUrls = ' . wp_json_encode((object) $gptLanguageUrls, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';
		if (!empty($settings['lightweight_ajax_endpoint'])) {
			$lightweightEndpoint = esc_url_raw(plugin_dir_url(__FILE__) . 'ajax-handler.php');
			$inlineScript .= '
						 var gptServerSideLightLink = "' . esc_js($lightweightEndpoint) . '";';
		}
		$inlineScript .= '
						 var gptRestSecret = "' . esc_js(gptranslate_get_api_secret()) . '";
						 var gptAjaxSecret = "' . esc_js(gptranslate_get_api_secret()) . '";
						 var gptRestNonce = "' . esc_js(wp_create_nonce('wp_rest')) . '";
						 var gptPageCacheCompat = ' . (int)($settings['page_cache_compat'] ?? 0) . ';
					     var gptLiveSite = "' . esc_js(get_site_url()) . '";
					     var gptStorage = ' . ($settings['storage_type'] === 'session' ? 'window.sessionStorage' : 'window.localStorage') . ';
					     var gptMaxTranslationsPerRequest = ' . (int)$settings['max_translations_per_request'] . ';
					     var maxCharactersPerRequest = ' . (int)$settings['max_characters_per_request'] . ';
					     var gptRewriteLanguageUrl = ' . (int)$settings['rewrite_language_url'] . ';
						 var gptLanguageSwitchRedirect = ' . (isset($settings['language_switch_redirect']) ? (int)$settings['language_switch_redirect'] : 0) . ';
						 var gptOmitPrefixOriginalLanguage = ' . (isset($settings['omit_prefix_original_language']) ? (int)$settings['omit_prefix_original_language'] : 0) . ';
						 var gptExcludedAliasSlugs = "' . esc_js(rtrim($settings['excluded_alias_slugs'], ', ')) . '";
						 var gptRewriteLanguageAlias = ' . (int)$settings['rewrite_language_alias'] . ';
						 var gptRewriteLanguageAliasOriginalLanguage = ' . (int)$settings['rewrite_language_alias_original_language'] . ';
					     var gptAutoSetLanguageDirection = ' . (int)$settings['auto_set_language_direction'] . ';
					     var gptServersideTranslations = ' . (int)$settings['serverside_translations'] . ';
						 var gptServersideTranslationsLanguageSwitchingMode = "' . $settings ['serverside_translations_language_switching_mode'] . '";
						 var gptServersideTranslationsMatchquotes = ' . (int)$settings['serverside_translations_matchquotes'] . ';
					     var gptRewritePageLinks = ' . (int)$settings['rewrite_page_links'] . ';
						 var gptRewritePageLinksExclusions = "' . esc_js(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", (isset($settings['rewrite_page_links_exclusions']) ? $settings['rewrite_page_links_exclusions'] : ''))), ',')) . '";
						 var gptPageExclusions = "' . esc_js(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", ($settings['page_exclusions'] ?? ''))), ',')) . '";
						 var gptRewriteFormActions = ' . (int)$settings['rewrite_form_actions'] . ';
						 var gptTransliterateUrls = ' . (int)$settings ['transliterate_urls'] . ';
						 var gptForceAsciiUrlAliases = ' . (int)$settings ['force_ascii_url_aliases'] . ';
					     var gptTranslateMetadata = ' . (int)$settings['translate_metadata'] . ';
					     var gptTranslatePlaceholders = ' . (int)$settings['translate_placeholders'] . ';
					     var gptTranslateAltImages = ' . (int)$settings['translate_altimages'] . ';
					     var chatgptClassesAltimagesExcluded = "' . esc_js(str_ireplace('"', '', $settings['css_selector_classes_translate_altimages_excluded'])) . '";
						 var gptTranslateSrcImages = ' . (int)$settings['translate_srcimages'] . ';
						 var gptTranslateSrcIframes = ' . (int)$settings['translate_srciframes'] . ';
						 var gptTranslateSrcVideos = ' . (int)$settings['translate_srcvideos'] . ';
						 var gptTranslateIframeLocale = ' . (int)$settings['translate_iframe_locale'] . ';
					     var gptTranslateTitles = ' . (int)$settings['translate_titles'] . ';
					     var gptTranslateValues = ' . (int)$settings['translate_values'] . ';
						 var gptMetadataChosenEngine = ' . (isset($settings['metadata_chosen_engine']) ? (int)$settings['metadata_chosen_engine'] : 0) . ';
						 var gptDisableGoogleAI = ' . (isset($settings['disable_google_ai']) ? (int)$settings['disable_google_ai'] : 0) . ';
						 var chatgptMetadataWordsLeafnodesExcluded = "' . esc_js(rtrim($settings['metadata_words_leafnodes_excluded'], ', ')) . '";
					     var gptSetHtmlLang = ' . (int)$settings['set_html_lang'] . ';
					     var gptAddCanonical = ' . (int)$settings['add_canonical'] . ';
					     var gptAddAlternate = ' . (int)$settings['add_alternate'] . ';
					     var gptSubfolderInstallation = ' . (int)$settings['subfolder_installation'] . ';
					     var gptIgnoreQuerystring = ' . (int)$settings['ignore_querystring'] . ';
					     var gptChatgptGtranslateRequestDelay = ' . (int)$settings['chatgpt_gtranslate_request_delay'] . ';
					     var gptInitialTranslationDelay = ' . (int)$settings['initial_translation_delay'] . ';
						 var gptCssSelectorRealtimeTranslationsRetrigger = "' . trim(str_ireplace('"', '', $settings ['css_selector_realtime_translations_retrigger'])) . '";
					     var chatgptApiKeyConfigured = ' . $chatgptApiKeyConfigured . ';
					     var chatgptApiModel = "' . esc_js($settings['chatgpt_model']) . '";
					     var chatgptRequestMessage = "' . str_ireplace("\'", "'", esc_js(str_ireplace(['"' , "\r", "\n"], ['' , ' ', ' '], $settings['chatgpt_request_message']))) . '";
					     var chatgptRequestConversationMode = "' . esc_js($settings['chatgpt_request_conversation_mode']) . '";
					     var chatgptEnableReader = ' . (int)$settings['enable_reader'] . ';
					     var chatgptResponsivevoiceLanguageGender = "' . esc_js($settings['responsivevoice_language_gender']) . '";
					     var chatgptResponsivevoiceApiKey = "' . esc_js($settings['responsivevoice_apikey']) . '";
						 var chatgptResponsivevoiceReadingMode = "' . esc_js($settings['proxy_responsive_reading_mode']) . '";
					     var chatgptChunksize = "' . esc_js($settings['chunksize']) . '";
					     var chatgptCssSelectorLeafnodesExcluded = "' . esc_js(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", $settings['css_selector_leafnodes_excluded'])), ',')) . '";
					     var chatgptWordsLeafnodesExcluded = "' . esc_js(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", $settings['words_leafnodes_excluded'])), ', ')) . '";
					     var chatgptWordsMinLength = "' . (int)$settings['words_min_length'] . '";
						 var chatgptFlattenInnerFormattingTags = ' . ((int)($settings['flatten_inner_formatting_tags'] ?? 0) === 1 ? 1 : 0) . ';
						 var gptInlinePlaceholdersEnabled = ' . (gpt_inline_placeholders_mode($settings) ? 1 : 0) . ';
						 var chatgptFlattenInnerFormattingTagsToRemove = "' . esc_js(str_ireplace('"', '', trim(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", ($settings['flatten_inner_formatting_tags_to_remove'] ?? 'strong,em,u,b,i'))), ',')))) . '";
						 var chatgptWrapExcludedWords = ' . (int)$settings['wrap_excluded_words'] . ';
						 var gptApplyDictionaryToAliases = ' . (int)($settings['apply_dictionary_to_aliases'] ?? 0) . ';
						 var chatgptMainpageSelector = "' . esc_js($settings['mainpage_selector']) . '";
					     var chatgptElementsToExcludeCustom = "' . esc_js(trim($settings['elements_toexclude_custom'])) . '";
					     var chatgptPopupFontsize = ' . (int)$settings['popup_fontsize'] . ';
					     var chatgptDraggableWidget = ' . (int)$settings['draggable_widget'] . ';
					     var gptAudioVolume = ' . (float)$settings['responsivevoice_volume_tts'] . ';
					     var gptVoiceSpeed = "' . esc_js($settings['responsivevoice_voice_speed']) . '";
					     var gTranslateEngine = ' . (($settings['google_translate_engine'] == 1 || !trim($settings['chatgpt_apikey'])) ? 1 : 0) . ';
						 var gTranslateMethod = ' . (int)($settings['google_translate_method'] ?? 0) . ';
						 var gptRealtimeTranslationsRetriggerForceGoogle = ' . (int)$settings['realtime_translations_retrigger_force_google'] . ';
						 var gptRealtimeTranslationsRetriggerDoNotRevert = ' . (int)$settings['realtime_translations_retrigger_do_not_revert'] . ';
						 var gptRealtimeTranslationsRetriggerScopeSelector = "' . esc_js($settings['realtime_translations_retrigger_scope_selector'] ?? '') . '";
					     var translateEngineValue = "' . esc_js($settings['google_translate_engine']) . '";
						 var gptPopupShadow = ' . (int)$settings ['popup_shadow'] . ';
						 var gptDisableControl = ' . (int)$settings['disable_control'] . ';
						 var gptThemeUri = "' . get_stylesheet_directory_uri() . '";
						 var gptVersionNumeric = ' . 0 . ';
					     var svgIconArrow = \'<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 285 285"><path d="M282 76.5l-14.2-14.3a9 9 0 0 0-13.1 0L142.5 174.4 30.3 62.2a9 9 0 0 0-13.2 0L3 76.5a9 9 0 0 0 0 13.1l133 133a9 9 0 0 0 13.1 0l133-133a9 9 0 0 0 0-13z" style="fill:%23' . ltrim($settings['widget_text_color'], '#') . '"/></svg>\';';

		$customUrlPrefixSwaps = [];
		foreach (explode(',', $settings['custom_url_prefixes'] ?? '') as $mapping) {
			$parts = explode(':', trim($mapping));
			if (count($parts) === 2) {
				$from = strtolower(trim($parts[0]));
				$to   = strtolower(trim($parts[1]));
				if ($from && $to) $customUrlPrefixSwaps[$from] = $to;
			}
		}
		if (!empty($customUrlPrefixSwaps)) {
			$settings['languages'] = array_map(
				function($lang) use ($customUrlPrefixSwaps) {
					return $customUrlPrefixSwaps[$lang] ?? $lang;
				},
				$settings['languages'] ?? []
			);
		}
		$inlineScript .= 'var gptCustomUrlPrefixSwaps = ' . wp_json_encode($customUrlPrefixSwaps) . ';';

		// Inject it AFTER gptranslate-main-inline
		wp_add_inline_script('gptranslate-main-inline', $inlineScript);

		wp_register_script('gptranslate-js-specs', '', [], $this->version, true);
		wp_enqueue_script('gptranslate-js-specs');
		wp_add_inline_script('gptranslate-js-specs', 'window.gptranslateSettings = window.gptranslateSettings || {};
				window.gptranslateSettings["1"] = {
				  "default_language": "' . $settings['language'] . '",
				  "languages": ' . json_encode($settings['languages']) . ',
				  "wrapper_selector": "' . $settings['wrapper_selector'] . '",
				  "float_switcher_open_direction": "' . $settings['float_switcher_open_direction'] . '",
				  "detect_browser_language": ' . (int)$settings['detect_browser_language'] . ',
				  "detect_current_language": ' . (int)$settings['detect_current_language'] . ',
				  "detect_default_language": ' . (int)$settings['detect_default_language'] . ',
				  "autotranslate_detected_language": ' . (int)$settings['autotranslate_detected_language'] . ',
				  "always_detect_autotranslated_language": ' . (int)$settings['always_detect_autotranslated_language'] . ',
				  "widget_text_color": "' . $settings['widget_text_color'] . '",
				  "show_language_titles": ' . (int)$settings['show_language_titles'] . ',
				  "enable_dropdown": ' . (int)$settings['enable_dropdown'] . ',
				  "enable_modal": ' . (int)($settings['enable_modal'] ?? 0) . ',
				  "equal_widths": ' . (int)$settings['equal_widths'] . ',
				  "reader_button_position": "' . $settings['reader_button_position'] . '",
				  "float_position": "' . esc_js($settings['float_position']) . '",
				  "reader_widget_position": "' . esc_js($settings['reader_widget_position'] ?? 'same') . '",
				  "reader_show_label": ' . (int)($settings['reader_show_label'] ?? 1) . ',
				  "reader_labels": ' . wp_json_encode(array('listen' => $this->loadTranslations('PLG_GPTRANSLATE_READER_LISTEN'), 'stop' => $this->loadTranslations('PLG_GPTRANSLATE_READER_STOP'))) . ',
				  "widget_background_color": "' . esc_js($settings['widget_background_color']) . '",
				  "popup_border_radius": ' . (int)$settings['popup_border_radius'] . ',
				  "popup_fontsize": ' . (int)$settings['popup_fontsize'] . ',
				  "popup_iconsize": ' . (int)$settings['popup_iconsize'] . ',
				  "custom_css": "' . addslashes(preg_replace('/\s+/', ' ', str_replace(["\r", "\n"], ' ', (string) $settings['custom_css']))) . '",
				  "alt_flags": ' . json_encode($alt_flags). ',
				  "realtime_translations_retrigger_events": ' . json_encode($settings['realtime_translations_retrigger_events']) . ',
				  "realtime_translations_retrigger_events_delay": ' . (int)$settings['realtime_translations_retrigger_events_delay'] . ',
				  "switcher_horizontal_position": "' . $switcher_horizontal_position . '",
				  "switcher_vertical_position": "' . $switcher_vertical_position . '",
				  "flags_location": "' . esc_js($flagsPath) . '",
				  "flag_loading": "' . $settings['flag_loading'] . '",
				  "flag_style": "' . $settings['flag_style'] . '",
				  "hide_flags": ' . (int)($settings['hide_flags'] ?? 0) . ',
				  "widget_max_height": ' . (int)$settings['widget_max_height'] . ',
				  "incremental_enabled": ' . (int)($settings['incremental_enabled'] ?? 0) . ',
				  "incremental_show_progress_popup": ' . (int)($settings['incremental_show_progress_popup'] ?? 0) . ',
				  "incremental_caseinsensitive": ' . (int)($settings['incremental_caseinsensitive'] ?? 0) . ',
				  "incremental_filter_excluded_words": ' . (int)($settings['incremental_filter_excluded_words'] ?? 0) . ',
				  "incremental_filter_dictionary_keys": ' . (int)($settings['incremental_filter_dictionary_keys'] ?? 0) . ',
				  "incremental_excluded_css_selectors": "' . esc_js($settings['incremental_excluded_css_selectors'] ?? '#wpadminbar,.post-views-count,.post-meta-views,.entry-views,.views-count,.comment-count,.comments-link,.entry-date,.post-date,.publish-date,.updated,.modified,.wp-calendar,.calendar,.widget_recent_posts,.widget_recent_comments,.elementor-counter,.elementor-number-counter,.jet-counter,.counter-box,.rank-math-breadcrumb,.breadcrumb-trail,.wp-pagenumbers,.pagination,.rss-date,.post-meta-date,.social-count,.share-count,.read-more,.more-link,.author-name') . '",
				  "incremental_excluded_text_patterns": "' . esc_js($settings['incremental_excluded_text_patterns'] ?? '') . '",
				  "incremental_preserve_new_texts": ' . (int)($settings['incremental_preserve_new_texts'] ?? 1) . '
		};');

		$languageStringsScript = '';

		// Generic translations
		$labels = [
			'TRANSLATING',
			'TRANSLATING_WAIT',
			'TRANSLATING_COMPLETE',
			'READING_INPROGRESS',
			'READING_END',
			'READING_EMPTY',
			'CHOOSE_LANGUAGE'
		];

		foreach ($labels as $label) {
			$languageStringsScript .= 'var PLG_GPTRANSLATE_' . $label . '="' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_' . $label)) . '";' . PHP_EOL;
		}

		$languages = [
				'AF', 'SQ', 'AM', 'AR', 'HY', 'AZ', 'EU', 'BE', 'BN', 'BS', 'BG', 'CA', 'CEB', 'NY',
				'ZH', 'CO', 'HR', 'CS', 'DA', 'NL', 'EN', 'EO', 'ET', 'TL', 'FI', 'FR',
				'FY', 'GL', 'KA', 'DE', 'EL', 'GU', 'HT', 'HA', 'HAW', 'IW', 'HI', 'HMN', 'HU',
				'IS', 'IG', 'ID', 'GA', 'IT', 'JA', 'JW', 'KN', 'KK', 'KL', 'KM', 'KO', 'KU', 'KY', 'LO',
				'LA', 'LV', 'LT', 'LB', 'MK', 'MG', 'MS', 'ML', 'MT', 'MI', 'MR', 'MN', 'MY', 'NE',
				'NO', 'PS', 'FA', 'PL', 'PT', 'PA', 'RO', 'RU', 'SM', 'GD', 'SR', 'ST', 'SN', 'SD',
				'SI', 'SK', 'SL', 'SO', 'ES', 'SU', 'SW', 'SV', 'TG', 'TA', 'TE', 'TH', 'TR', 'UK',
				'UR', 'UZ', 'VI', 'CY', 'XH', 'YI', 'YO', 'ZU', 'ZT'
		];
		

		foreach ($languages as $lang) {
			$languageStringsScript .= 'var PLG_GPTRANSLATE_LANGUAGE_NAME_' . $lang . '="' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . $lang)) . '";' . PHP_EOL;
		}

		wp_register_script('gptranslate-js-language-strings', '', [], $this->version, true);
		wp_enqueue_script('gptranslate-js-language-strings');
		wp_add_inline_script('gptranslate-js-language-strings', $languageStringsScript);


		// Dictionary
		$words_leafnodes_excluded_bylanguage_repeatable = $settings['words_leafnodes_excluded_bylanguage_repeatable'];
		if ($words_leafnodes_excluded_bylanguage_repeatable) {
			if (is_string($words_leafnodes_excluded_bylanguage_repeatable)) {
				$words_leafnodes_excluded_bylanguage_repeatable = json_decode($words_leafnodes_excluded_bylanguage_repeatable, true);
			}
			
			// Ora convertiamo l'array normale nel formato con chiavi tipo words_leafnodes_excluded_bylanguage_repeatable0, 1, 2...
			$formatted = [];
			foreach ($words_leafnodes_excluded_bylanguage_repeatable as $index => $row) {
				$formatted["words_leafnodes_excluded_bylanguage_repeatable{$index}"] = [
						'words_leafnodes_excluded_bylanguage' => rtrim($row['word'] ?? '', ', '),
						'words_leafnodes_excluded_bylanguage_language_original' => $row['langOriginal'] ?? '*',
						'words_leafnodes_excluded_bylanguage_language_target' => $row['langTranslated'] ?? '*',
						'words_leafnodes_excluded_bylanguage_translation' => rtrim($row['optionalTranslation'] ?? '', ', ')
				];
			}
			
			// Correctly formatted JSON encode
			$formatted_json = json_encode($formatted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			
			// Inietto i dati PRIMA che venga eseguito gptranslate.js
			wp_register_script('gptranslate-js-word-leafones-excluded-language', '', [], $this->version, true);
			wp_enqueue_script('gptranslate-js-word-leafones-excluded-language');
			wp_add_inline_script(
				'gptranslate-js-word-leafones-excluded-language',
					'var chatgptWordsLeafnodesExcludedByLanguage = ' . $formatted_json . ';'
			);
		}
		
		// Local or remote script
		if($settings['proxy_responsive_loading_script'] == 1) {
			wp_enqueue_script('gptranslate-responsivevoice', plugin_dir_url(__FILE__) . 'assets/js/responsivevoice.js', [], $this->version, true);
		} else {
			wp_enqueue_script('gptranslate-responsivevoice', 'https://code.responsivevoice.org/responsivevoice.js?key=' . $settings ['responsivevoice_apikey'], [], $this->version, true);
		}
		
		wp_enqueue_script('gptranslate-jsonrepair', plugin_dir_url(__FILE__) . 'assets/js/jsonrepair/index.js', [], $this->version, true);
		$gptranslateMainScriptMode = 1;
		if (isset($settings['main_script_integrity_check'])) {
			$gptranslateMainScriptMode = (int) $settings['main_script_integrity_check'];
		}
		$gptranslateMainScriptLocalFile = plugin_dir_path(__FILE__) . 'assets/js/gptranslate.js';
		$gptranslateMainScriptUrl = plugin_dir_url(__FILE__) . 'assets/js/gptranslate.js';
		$gptranslateMainScriptRemoteUrl = 'https://storejextensions.org/cdn/gptranslate/wordpress/gptranslate.js';
		$gptranslateMainScriptEmpty = file_exists($gptranslateMainScriptLocalFile) && (int) @filesize($gptranslateMainScriptLocalFile) === 0;
		if ($gptranslateMainScriptEmpty && $gptranslateMainScriptMode == 1) {
			$response = wp_remote_get($gptranslateMainScriptRemoteUrl, [
					'timeout' => 8,
					'redirection' => 2,
			]);
			if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
				$body = wp_remote_retrieve_body($response);
				if (is_string($body) && strlen($body) > 1024 && is_writable(dirname($gptranslateMainScriptLocalFile))) {
					file_put_contents($gptranslateMainScriptLocalFile, $body, LOCK_EX);
				}
			}
		} elseif ($gptranslateMainScriptEmpty && $gptranslateMainScriptMode == 2) {
			$gptranslateMainScriptUrl = $gptranslateMainScriptRemoteUrl;
		}
		wp_enqueue_script('gptranslate-main', $gptranslateMainScriptUrl, [], $this->version, true);

        // Enqueue Bootstrap component
        if(!$settings['disable_bootstrap_css']) {
        	wp_enqueue_script('gptranslate-bstoast', plugin_dir_url(__FILE__) . 'assets/js/toast.min.js', [], $this->version, true);
	        wp_enqueue_style(
				'bootstrap-css',
				plugin_dir_url(__FILE__) . 'assets/css/bootstrap.min.css',
				[],
				'5.3.2'
			);
        } else {
        	// Add custom CSS only to replicate the toast and progress styles of Bootstrap
        	wp_register_style('gptranslate-bootstrap-style', false, [], $this->version);
        	wp_enqueue_style('gptranslate-bootstrap-style');
        	wp_add_inline_style('gptranslate-bootstrap-style', '
		        .progress-gptranslate,.progress-gptranslate-reading{display:flex;height:1rem;overflow:hidden;font-size:.75rem;background-color:#e9ecef;border-radius:0.25rem}
		        .progress-gptranslate .toast,.progress-gptranslate-reading .toast{width:350px;max-width:100%;font-size:0.875rem;pointer-events:auto;background-color:rgba(255,255,255,0.85);background-clip:padding-box;border:1px solid rgba(0,0,0,0.1);box-shadow:0 0.5rem 1rem rgba(0,0,0,0.15);border-radius:0.25rem}
		        .progress-gptranslate .toast.show,.progress-gptranslate-reading .toast.show{display:block}
		        .progress-gptranslate .toast-header,.progress-gptranslate-reading .toast-header{display:flex;align-items:center;padding:0.5rem 0.75rem;color:#6c757d;background-color:rgba(255,255,255,0.85);background-clip:padding-box;border-bottom:1px solid rgba(0,0,0,0.05);border-top-left-radius:calc(0.25rem - 1px);border-top-right-radius:calc(0.25rem - 1px)}
		        .progress-gptranslate .toast-body,.progress-gptranslate-reading .toast-body{padding:0.75rem}
		        .progress-gptranslate .progress-bar,.progress-gptranslate-reading .progress-bar{display:flex;flex-direction:column;justify-content:center;overflow:hidden;color:#fff;text-align:center;white-space:nowrap;background-color:#0d6efd;transition:width 0.6s ease}
		        .progress-gptranslate .progress-bar-striped,.progress-gptranslate-reading .progress-bar-striped{background-image:linear-gradient(45deg,rgba(255,255,255,0.15) 25%,transparent 25%,transparent 50%,rgba(255,255,255,0.15) 50%,rgba(255,255,255,0.15) 75%,transparent 75%,transparent);background-size:1rem 1rem}
		        .progress-gptranslate .progress-bar-animated,.progress-gptranslate-reading .progress-bar-animated{animation:progress-bar-stripes-gptranslate 1s linear infinite}
		        @keyframes progress-bar-stripes-gptranslate{0%{background-position-x:1rem}}
		        .progress-gptranslate .btn-close,.progress-gptranslate-reading .btn-close{box-sizing:content-box;width:1em;height:1em;padding:0.25em 0.25em;color:#000;background:transparent url("data:image/svg+xml,%3csvg xmlns=\'http://www.w3.org/2000/svg\' viewBox=\'0 0 16 16\' fill=\'%23000\'%3e%3cpath d=\'M.293.293a1 1 0 011.414 0L8 6.586 14.293.293a1 1 0 111.414 1.414L9.414 8l6.293 6.293a1 1 0 01-1.414 1.414L8 9.414l-6.293 6.293a1 1 0 01-1.414-1.414L6.586 8 .293 1.707a1 1 0 010-1.414z\'/%3e%3c/svg%3e") center/1em auto no-repeat;border:0;border-radius:0.25rem;opacity:0.5;cursor:pointer}
		        .progress-gptranslate .btn-close:hover,.progress-gptranslate-reading .btn-close:hover{color:#000;text-decoration:none;opacity:0.75}
		        .progress-gptranslate .me-auto,.progress-gptranslate-reading .me-auto{margin-right:auto!important}
				html[dir="rtl"] .progress-gptranslate .me-auto,html[dir="rtl"] .progress-gptranslate-reading .me-auto{margin-right:unset !important;margin-left:auto!important}
		        .progress-gptranslate .text-muted,.progress-gptranslate-reading .text-muted{color:#6c757d!important}
		        .progress-gptranslate .bg-primary,.progress-gptranslate-reading .bg-primary{background-color:#0d6efd!important}
		        .progress-gptranslate .bg-secondary,.progress-gptranslate-reading .bg-secondary{background-color:#6c757d!important}
		        .progress-gptranslate .bg-success,.progress-gptranslate-reading .bg-success{background-color:#198754!important}
		        .progress-gptranslate .bg-danger,.progress-gptranslate-reading .bg-danger{background-color:#dc3545!important}
		        .progress-gptranslate .bg-warning,.progress-gptranslate-reading .bg-warning{background-color:#ffc107!important;color:#000!important}
		        .progress-gptranslate .bg-info,.progress-gptranslate-reading .bg-info{background-color:#0dcaf0!important;color:#000!important}
		        .progress-gptranslate .bg-light,.progress-gptranslate-reading .bg-light{background-color:#f8f9fa!important;color:#000!important}
		        .progress-gptranslate .bg-dark,.progress-gptranslate-reading .bg-dark{background-color:#212529!important}
		    ');
        	
        	// Closer for the toast element
        	wp_register_script('gptranslate-toast-dismiss', false, [], $this->version, true);
        	wp_enqueue_script('gptranslate-toast-dismiss');
        	wp_add_inline_script('gptranslate-toast-dismiss', '
		        document.addEventListener("DOMContentLoaded", function() {
		            document.addEventListener("click", function(e) {
		                if (e.target.matches(".btn-close[data-bs-dismiss=\"toast\"]") ||
		                    e.target.closest(".btn-close[data-bs-dismiss=\"toast\"]")) {
		                    const btnClose = e.target.matches(".btn-close") ? e.target : e.target.closest(".btn-close");
		                    const toast = btnClose.closest(".toast");
		                    if (toast) {
		                        toast.classList.remove("show");
		                        const progressContainer = toast.closest(".progress-gptranslate, .progress-gptranslate-reading");
		                        if (progressContainer) {
		                            progressContainer.remove();
		                        }
		                    }
		                }
		            });
		        });
		    ');
        }
        
        // Registra un handle CSS vuoto se necessario
		wp_register_style('gptranslate-dynamic-css', false, [], $this->version);
        wp_enqueue_style('gptranslate-dynamic-css');
        
        // Prepara lo stile dinamico
        $dynamic_css = 'div.gpt_float_switcher .gt-selected, div.gpt_float_switcher, div.gpt_options { background-color: ' . (!empty($settings['widget_background_color']) ? esc_attr($settings['widget_background_color']) : '#FFFFFF') . '; }' .
			           'div.gpt_float_switcher, div.gpt_float_switcher div.gt-selected div.gpt-current-lang, div.gpt_float_switcher div.gpt_options a { color: ' . (!empty($settings['widget_text_color']) ? esc_attr($settings['widget_text_color']) : '#000000') . '; font-size: ' . intval($settings['popup_fontsize']) . 'px; }' .
			           'div.gpt_float_switcher { border-radius: ' . intval($settings['popup_border_radius']) . 'px; }' .
			           'div.gpt_float_switcher img, svg.svg-inline--fa { box-sizing: border-box; width: ' . intval($settings['popup_iconsize']) . 'px; }';

        if (!empty($settings['disable_toast_popups']) && $settings['disable_toast_popups'] == 1) {
        	$dynamic_css .= '.progress.progress-gptranslate,.progress.progress-gptranslate-reading{ display: none !important; }';
        }

        if (!empty($settings['hide_flags']) && $settings['hide_flags'] == 1) {
        	$dynamic_css .= '.gptranslate-flag{display:none!important}';
        }
        
        // Opacity del background widget (solo se diverso da 1.0)
        if (!empty($settings['widget_opacity']) && floatval($settings['widget_opacity']) != 1.0) {
        	$bgColor = !empty($settings['widget_background_color']) ? esc_attr($settings['widget_background_color']) : '#FFFFFF';
        	$opacity = floatval($settings['widget_opacity']);
        	$alphaHex = str_pad(dechex(round($opacity * 255)), 2, '0', STR_PAD_LEFT);
        	$bgColorWithAlpha = $bgColor . strtoupper($alphaHex);
        	
        	$dynamic_css .= 'div.gpt_float_switcher .gt-selected, div.gpt_float_switcher, div.gpt_options { background-color: ' . $bgColorWithAlpha . ' !important; }';
        }
        
        // Inietta il CSS inline
        wp_add_inline_style('gptranslate-dynamic-css', $dynamic_css);
        
        // --- Load theme RTL stylesheet if available ---
        if ( ! empty( $settings['auto_set_language_direction'] ) && is_rtl() ) {
        	// Common file names
        	$rtl_candidates = array(
        			get_stylesheet_directory() . '/style-rtl.css',
        			get_stylesheet_directory() . '/rtl.css'
        	);
        	
        	$rtl_file = '';
        	foreach ( $rtl_candidates as $candidate ) {
        		if ( file_exists( $candidate ) ) {
        			$rtl_file = $candidate;
        			break;
        		}
        	}
        	
        	if ( $rtl_file ) {
        		$rtl_uri = str_replace(
        				get_stylesheet_directory(),
        				get_stylesheet_directory_uri(),
        				$rtl_file
        				);
        		
        		wp_enqueue_style(
        				'theme-rtl',
        				$rtl_uri,
        				array(),
        				filemtime( $rtl_file )
        				);
        	}
        }
    }
}

/**
 * Redirect to Wizard only once on fresh install:
 * first click on GPTranslate Translations/Settings opens Wizard, then never forced again.
 */
add_action('admin_init', function() {
	if (!is_admin() || !current_user_can('manage_options')) {
		return;
	}
	if (wp_doing_ajax()) {
		return;
	}
	$page = isset($_GET['page']) ? sanitize_key($_GET['page']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ($page !== 'gptranslate' && $page !== 'gptranslate-settings') {
		return;
	}
	// Fresh install only (option explicitly set to 0 at first install)
	if ((int)get_option('gptranslate_wizard_completed', -1) !== 0) {
		return;
	}
	// Force only once
	if ((int)get_option('gptranslate_wizard_first_redirect_done', 0) === 1) {
		return;
	}
	update_option('gptranslate_wizard_first_redirect_done', 1, false);
	wp_safe_redirect(admin_url('admin.php?page=gptranslate-wizard'));
	exit;
});

// Force WordPress.org update check on plugin activation
register_activation_hook( __FILE__, function() {
	if ( function_exists('wp_update_plugins') ) {
		wp_update_plugins();
	}
});
	
// Schedule a daily update check
add_action( 'gptranslate_daily_update_check', function() {
	if ( function_exists('wp_update_plugins') ) {
		wp_update_plugins();
	}
});

if ( ! wp_next_scheduled( 'gptranslate_daily_update_check' ) ) {
	wp_schedule_event( time(), 'daily', 'gptranslate_daily_update_check' );
}

// 🧹 Cleanup scheduled event on deactivation
register_deactivation_hook( __FILE__, function() {
	wp_clear_scheduled_hook( 'gptranslate_daily_update_check' );
});

/**
 * Add main admin scripts for example to manage records add/delete functions
 *
 * @access public
 */
add_action('admin_enqueue_scripts', function() {
	if(isset($_GET['page']) && strpos(sanitize_key($_GET['page']), 'gptranslate') !== false) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$currentPage = sanitize_key($_GET['page']);
		// The crawler assets must load on the records list view whatever action parameter is
		// present - e.g. 'state_toggled' (the redirect target after toggling a single record's
		// published state) still renders the list, with the Crawler button. The ONLY view under
		// page=gptranslate that has no Crawler button is the record edit form (action=edit), so
		// that is the single case to exclude - never a broad "any action" check.
		$currentAction = isset($_GET['action']) ? sanitize_key($_GET['action']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// Enqueue JS
		wp_enqueue_script ( 'gptranslate-js', plugin_dir_url ( __FILE__ ) . 'assets/js/admin.js', [ ], GPTranslate::$pluginVersion, true );
		wp_enqueue_script ( 'gptranslate-js-select2', plugin_dir_url ( __FILE__ ) . 'assets/js/select2.min.js', [ 'jquery' ], GPTranslate::$pluginVersion, true );
		
		if ($currentPage === 'gptranslate-wizard') {
			wp_enqueue_script('gptranslate-wizard-js', plugin_dir_url(__FILE__) . 'assets/js/wizard.js', [], GPTranslate::$pluginVersion, true);
			wp_enqueue_style('gptranslate-wizard-css', plugin_dir_url(__FILE__) . 'assets/css/wizard.css', [], GPTranslate::$pluginVersion);
			wp_add_inline_script('gptranslate-wizard-js', '
				const PLG_GPTRANSLATE_WIZARD_SAVE_ERROR = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_SAVE_ERROR')) . '";
				const PLG_GPTRANSLATE_WIZARD_NETWORK_ERROR = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_NETWORK_ERROR')) . '";
				const PLG_GPTRANSLATE_WIZARD_HOPPY_STEP1 = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_HOPPY_STEP1')) . '";
				const PLG_GPTRANSLATE_WIZARD_HOPPY_STEP2 = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_HOPPY_STEP2')) . '";
				const PLG_GPTRANSLATE_WIZARD_HOPPY_STEP3 = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_HOPPY_STEP3')) . '";
				const PLG_GPTRANSLATE_WIZARD_HOPPY_STEP4 = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_HOPPY_STEP4')) . '";
				const PLG_GPTRANSLATE_WIZARD_HOPPY_STEP5 = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_HOPPY_STEP5')) . '";
				const PLG_GPTRANSLATE_WIZARD_HOPPY_STEP6 = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_HOPPY_STEP6')) . '";
				const PLG_GPTRANSLATE_WIZARD_HOPPY_STEP7 = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_HOPPY_STEP7')) . '";
				const PLG_GPTRANSLATE_WIZARD_DONE_MODEL = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_DONE_MODEL')) . '";
				const PLG_GPTRANSLATE_WIZARD_DONE_TRANSLATION_METHOD = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_WIZARD_DONE_TRANSLATION_METHOD')) . '";
			', 'before');
		}
		
		if($currentPage != 'gptranslate-settings' && $currentPage != 'gptranslate-wizard' && $currentAction !== 'edit') {
			wp_enqueue_script ( 'crawler-js', plugin_dir_url ( __FILE__ ) . 'assets/js/crawler.js', [ ], GPTranslate::$pluginVersion, true );
		}

		// Enqueue CSS
		wp_enqueue_style ( 'gptranslate-css', plugin_dir_url ( __FILE__ ) . 'assets/css/admin.css', [ ], GPTranslate::$pluginVersion );
		wp_enqueue_style ( 'gptranslate-css-select2', plugin_dir_url ( __FILE__ ) . 'assets/css/select2.min.css', [ ], GPTranslate::$pluginVersion );

		if($currentPage != 'gptranslate-settings' && $currentPage != 'gptranslate-wizard' && $currentAction !== 'edit') {
			wp_enqueue_style ( 'crawler-css', plugin_dir_url ( __FILE__ ) . 'assets/css/crawler.css', [ ], GPTranslate::$pluginVersion );
		}

		wp_localize_script('gptranslate-js', 'gptranslate_vars', [
				'ajaxurl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('gptranslate_migrate_translations'),
				'deletenonce' => wp_create_nonce('gptranslate_delete_translations'),
				'gptranslateNonce' => wp_create_nonce('gptranslate_crawler_nonce'),
				'testApikeyNonce' => wp_create_nonce('gptranslate_test_apikey'),
				'wizardNonce' => wp_create_nonce('gptranslate_wizard_nonce'),
				'wizardFirstRun' => (get_option('gptranslate_wizard_completed', null) === 0) ? 1 : 0,
				'gptApiKey' => gptranslate_get_api_secret(),
				'restNonce' => wp_create_nonce('wp_rest'),
				'i18n_test_apikey' => GPTranslate::loadTranslation('PLG_GPTRANSLATE_TEST_APIKEY'),
				'i18n_test_apikey_testing' => GPTranslate::loadTranslation('PLG_GPTRANSLATE_TEST_APIKEY_TESTING'),
				'i18n_test_apikey_success' => GPTranslate::loadTranslation('PLG_GPTRANSLATE_TEST_APIKEY_SUCCESS'),
				'i18n_test_apikey_error' => GPTranslate::loadTranslation('PLG_GPTRANSLATE_TEST_APIKEY_ERROR'),
				'i18n_test_apikey_empty' => GPTranslate::loadTranslation('PLG_GPTRANSLATE_TEST_APIKEY_EMPTY'),
				'i18n_apikey_required' => GPTranslate::loadTranslation('PLG_GPTRANSLATE_APIKEY_REQUIRED')
		]);
	} else {
		// Not on a GPTranslate page - check if there's an auto-crawl queue for this user
		$auto_crawl_queue = get_transient('gpt_auto_crawl_queue_' . get_current_user_id());
		if ($auto_crawl_queue && !empty($auto_crawl_queue['url'])) {
			// Get settings needed for crawler globals
			$settings = get_option('gptranslate_options', []);

			// Verify that auto_crawl_on_publish is still enabled
			$auto_crawl_enabled = isset($settings['auto_crawl_on_publish']) && ($settings['auto_crawl_on_publish'] == 1 || $settings['auto_crawl_on_publish'] === '1');
			if (!$auto_crawl_enabled) {
				// Setting has been disabled, clear the queue and exit
				delete_transient('gpt_auto_crawl_queue_' . get_current_user_id());
				return;
			}

			// Enqueue crawler.js if not already enqueued
			if (!wp_script_is('crawler-js', 'enqueued')) {
				// Add inline script with ALL global variables and constants that crawler.js needs
				wp_add_inline_script('jquery', '
					const PLG_GPTRANSLATE_CRAWLER_TARGET_LINK = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_TARGET_LINK')) . '";
					const PLG_GPTRANSLATE_CRAWLER_CHOOSE_TARGET_LINK = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_CHOOSE_TARGET_LINK')) . '";
					const PLG_GPTRANSLATE_CRAWLER_START = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_START')) . '";
					const PLG_GPTRANSLATE_CRAWLER_START_DESC = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_START_DESC')) . '";
					const PLG_GPTRANSLATE_CRAWLER_STARTED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_STARTED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_RUNNING = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_RUNNING')) . '";
					const PLG_GPTRANSLATE_CRAWLER_FOOTER = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_FOOTER')) . '";
					const PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_IDLE = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_IDLE')) . '";
					const PLG_GPTRANSLATE_CRAWLER_NO_URLS_PROCESSED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_NO_URLS_PROCESSED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_STOP = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_STOP')) . '";
					const PLG_GPTRANSLATE_CRAWLER_STOP_DESC = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_STOP_DESC')) . '";
					const PLG_GPTRANSLATE_CRAWLER_STARTING = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_STARTING')) . '";
					const PLG_GPTRANSLATE_CRAWLER_STOPPING = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_STOPPING')) . '";
					const PLG_GPTRANSLATE_CRAWLER_STOPPED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_STOPPED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_NO_SWITCHER_DETECTED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_NO_SWITCHER_DETECTED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_TRANSLATION_FAILURES_DETECTED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_TRANSLATION_FAILURES_DETECTED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_COMPLETED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_COMPLETED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_LOADING = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_LOADING')) . '";
					const PLG_GPTRANSLATE_CRAWLER_TRANSLATING = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_TRANSLATING')) . '";
					const PLG_GPTRANSLATE_CRAWLER_PAGE_COMPLETED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_PAGE_COMPLETED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_REFRESHING = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_REFRESHING')) . '";
					const PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_NOLANG_SELECTOR = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_NOLANG_SELECTOR')) . '";
					const PLG_GPTRANSLATE_CRAWLER_EXPORT_XMLSITEMAP = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_EXPORT_XMLSITEMAP')) . '";
					const PLG_GPTRANSLATE_CRAWLER_SINGLE_URL_OPTION = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_SINGLE_URL_OPTION')) . '";
					const PLG_GPTRANSLATE_CRAWLER_SITEMAP_URL_LABEL = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_SITEMAP_URL_LABEL')) . '";
					const PLG_GPTRANSLATE_CRAWLER_SITEMAP_LANGUAGE_LABEL = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_SITEMAP_LANGUAGE_LABEL')) . '";
					const PLG_GPTRANSLATE_CRAWLER_SITEMAP_ALL_LANGUAGES = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_SITEMAP_ALL_LANGUAGES')) . '";
					const PLG_GPTRANSLATE_CRAWLER_SITEMAP_COPIED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_SITEMAP_COPIED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_URL_SKIPPED = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_URL_SKIPPED')) . '";
					const PLG_GPTRANSLATE_CRAWLER_BATCH_URLS_OPTION = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_BATCH_URLS_OPTION')) . '";
					const PLG_GPTRANSLATE_CRAWLER_BATCH_URLS_PLACEHOLDER = "' . esc_js(GPTranslate::loadTranslation('PLG_GPTRANSLATE_CRAWLER_BATCH_URLS_PLACEHOLDER')) . '";
					var gptranslateBaseCrawlerHome = "' . esc_js(trailingslashit(get_site_url())) . '";
					var gptranslateSitemapUrl = "' . esc_js(rest_url('gptranslate/v1/sitemap.xml')) . '";
					var gptranslateDefaultLanguage = "' . esc_js($settings['language'] ?? 'en') . '";
					var gptranslateCrawlerTimeout = "' . (isset($settings['crawler_timeout']) ? (int)$settings['crawler_timeout'] : '60') . '";
					var gptranslateCrawlerExclusions = "' . esc_js(gpt_crawler_exclusions_list($settings)) . '";
					var gptranslateCrawlerSkipTranslated = ' . (int)($settings['crawler_skip_translated'] ?? 0) . ';
					var gptranslateCrawlerNoSwitcherAutostop = ' . (int)($settings['crawler_no_switcher_autostop'] ?? 1) . ';
					var gptSubfolderInstallation = ' . (int)($settings['subfolder_installation'] ?? 0) . ';
					var gptranslateRewriteLanguageUrl = ' . (int)($settings['rewrite_language_url'] ?? 0) . ';
					var gptranslateOmitPrefixOriginalLanguage = ' . (isset($settings['omit_prefix_original_language']) ? (int)$settings['omit_prefix_original_language'] : 0) . ';
					var gptVersionNumeric = 0;
					var gptranslateSitemapAvailableLanguages = ' . wp_json_encode(gptranslate_get_available_languages()) . ';
				', 'before');

				wp_enqueue_script('crawler-js', plugin_dir_url(__FILE__) . 'assets/js/crawler.js', ['jquery'], GPTranslate::$pluginVersion, true);

				// Localize gptranslate_vars for crawler.js
				wp_localize_script('crawler-js', 'gptranslate_vars', [
					'ajaxurl' => admin_url('admin-ajax.php'),
					'gptranslateNonce' => wp_create_nonce('gptranslate_crawler_nonce'),
					'gptApiKey' => gptranslate_get_api_secret(),
					'restNonce' => wp_create_nonce('wp_rest'),
				]);
			}

			// Enqueue auto-crawler.js
			wp_enqueue_script('auto-crawler-js', plugin_dir_url(__FILE__) . 'assets/js/auto-crawler.js', ['crawler-js'], GPTranslate::$pluginVersion, true);

			// Pass the post URL and nonce to auto-crawler.js
			wp_localize_script('auto-crawler-js', 'gptAutoCrawlerData', [
				'url' => $auto_crawl_queue['url'],
				'nonce' => wp_create_nonce('gpt_auto_crawl_nonce')
			]);
		}
	}
});

// ============================================================================
// AJAX handler for toggling server-side translations during crawler execution
// This prevents conflicts between crawler and server-side translation system
// ============================================================================
add_action('wp_ajax_gptranslate_toggle_serverside', 'gptranslate_toggle_serverside_handler');

/**
 * AJAX handler to disable/restore server-side translations during crawler
 *
 * Actions:
 * - 'check': Check current state and disable if enabled
 * - 'restore': Restore previous state if it was enabled
 *
 * This ensures crawler operates without interference from server-side translations
 * and automatically restores the original state when crawler stops.
 */
function gptranslate_toggle_serverside_handler() {
	// Verify nonce for security
	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'gptranslate_crawler_nonce')) {
		wp_send_json_error(array('message' => 'Invalid security token'));
		return;
	}
	
	// Verify admin permissions
	if (!current_user_can('manage_options')) {
		wp_send_json_error(array('message' => 'Unauthorized access'));
		return;
	}
	
	// Get the action: 'check', 'restore' or 'heartbeat'
	$toggle_action = isset($_POST['toggle_action']) ? sanitize_text_field($_POST['toggle_action']) : '';

	if ($toggle_action !== 'check' && $toggle_action !== 'restore' && $toggle_action !== 'heartbeat') {
		wp_send_json_error(array('message' => 'Invalid action parameter'));
		return;
	}
	
	// Get plugin options from database
	// NOTE: Verify this option name matches your actual plugin option name
	$option_name = 'gptranslate_options';
	$options = get_option($option_name, array());
	
	if (!is_array($options)) {
		$options = array();
	}
	
	try {
		if ($toggle_action === 'check') {
			// ACTION CHECK: Check if server-side translations are enabled and disable if necessary
			
			// Get current value
			$current_value = isset($options['serverside_translations']) ? $options['serverside_translations'] : '0';
			
			if ($current_value === '1') {
				// Server-side translations are enabled, disable them temporarily
				$options['serverside_translations'] = '0';

				// Update options in database
				update_option($option_name, $options);

				// Track when they were disabled, to allow self-heal if the crawler gets
				// interrupted (tab closed, JS error, etc.) before it can restore them.
				// Stored as its own dedicated option (not inside gptranslate_options) so
				// it survives even if the admin saves the settings form in the meantime.
				update_option('gptranslate_serverside_disabled_at', time());

				$message = 'Server-side translations were enabled and have been disabled for crawler';
				$action_taken = 'disabled';
			} else {
				// Already disabled, no action needed
				$message = 'Server-side translations were already disabled, no action needed';
				$action_taken = 'none';
			}
			
			// Return response with original state
			wp_send_json_success(array(
			'message' => $message,
			'were_enabled' => $current_value,
			'action_taken' => $action_taken
			));
			
		} else if ($toggle_action === 'restore') {
			// ACTION RESTORE: Re-enable only if client tells us they were enabled before
			
			$were_enabled = isset($_POST['were_enabled']) ? sanitize_text_field($_POST['were_enabled']) : '0';
			
			if ($were_enabled === '1') {
				// They were enabled before crawler, restore them
				$options['serverside_translations'] = '1';

				// Update options in database
				update_option($option_name, $options);

				delete_option('gptranslate_serverside_disabled_at');

				$message = 'Server-side translations have been restored to enabled';
				$action_taken = 'restored';
			} else {
				// They were not enabled, no action needed
				$message = 'Server-side translations were not enabled before, no action needed';
				$action_taken = 'none';
			}
			
			// Return response
			wp_send_json_success(array(
			'message' => $message,
			'action_taken' => $action_taken
			));
		} else if ($toggle_action === 'heartbeat') {
			// ACTION HEARTBEAT: the crawler is still alive and still working. Refresh the
			// disabled-at timestamp so the self-heal guard doesn't re-enable server-side
			// translation while a legitimate crawl is still running, even if it takes hours.
			$current_value = isset($options['serverside_translations']) ? $options['serverside_translations'] : '0';
			if ($current_value === '0' && get_option('gptranslate_serverside_disabled_at', false) !== false) {
				update_option('gptranslate_serverside_disabled_at', time());
			}

			wp_send_json_success(array(
				'message' => 'Heartbeat received',
				'action_taken' => 'heartbeat'
			));
		}

	} catch (Exception $e) {
		wp_send_json_error(array('message' => 'Error: ' . $e->getMessage()));
	}
}

// ============================================================================
// AJAX handler for wizard management
// ============================================================================
add_action('wp_ajax_gptranslate_complete_wizard', function () {
	check_ajax_referer('gptranslate_wizard_nonce', 'nonce');
	if (!current_user_can('manage_options')) {
		wp_send_json_error('Unauthorized');
	}
	update_option('gptranslate_wizard_completed', 1, false);
	wp_send_json_success(['completed' => 1]);
});
	
add_action('wp_ajax_gptranslate_save_wizard', function () {
	check_ajax_referer('gptranslate_wizard_nonce', 'nonce');
	if (!current_user_can('manage_options')) {
		wp_send_json_error('Unauthorized');
	}
	$opts = get_option('gptranslate_options', []);
	$opts['language'] = isset($_POST['language']) ? sanitize_text_field(wp_unslash($_POST['language'])) : ($opts['language'] ?? 'en');
	$sourceLang = strtolower((string) $opts['language']);
	$rawEnabled = isset($_POST['enabled_languages']) ? wp_unslash($_POST['enabled_languages']) : '[]';
	$decodedEnabled = json_decode((string) $rawEnabled, true);
	$enabledLangs = [];
	if (is_array($decodedEnabled)) {
		foreach ($decodedEnabled as $lang) {
			$lang = strtolower(sanitize_text_field((string) $lang));
			if ($lang !== '') {
				$enabledLangs[] = $lang;
			}
		}
	}
	$opts['languages'] = array_values(array_unique(array_merge([$sourceLang], $enabledLangs)));
	$opts['google_translate_engine'] = isset($_POST['engine']) ? sanitize_text_field(wp_unslash($_POST['engine'])) : ($opts['google_translate_engine'] ?? '1');
	$opts['chatgpt_model'] = isset($_POST['model']) ? sanitize_text_field(wp_unslash($_POST['model'])) : ($opts['chatgpt_model'] ?? 'gpt-5.6-sol');
	$opts['google_translate_method'] = isset($_POST['google_method']) ? sanitize_text_field(wp_unslash($_POST['google_method'])) : ($opts['google_translate_method'] ?? '0');
	$opts['chatgpt_apikey'] = isset($_POST['apikey']) ? sanitize_text_field(wp_unslash($_POST['apikey'])) : ($opts['chatgpt_apikey'] ?? '');
	$opts['serverside_translations'] = isset($_POST['serverside']) ? sanitize_text_field(wp_unslash($_POST['serverside'])) : ($opts['serverside_translations'] ?? '1');
	$opts['serverside_translations_method'] = isset($_POST['serverside_method']) ? sanitize_text_field(wp_unslash($_POST['serverside_method'])) : ($opts['serverside_translations_method'] ?? 'regex');
	// Keep wizard behavior aligned with main settings: enabling server-side translations
	// also enables language detection + autotranslate detected language.
	if ((string) $opts['serverside_translations'] === '1') {
		$opts['detect_current_language'] = '1';
		$opts['autotranslate_detected_language'] = '1';
	}
	$opts['translate_metadata'] = isset($_POST['metadata']) ? sanitize_text_field(wp_unslash($_POST['metadata'])) : ($opts['translate_metadata'] ?? '0');
	$opts['add_canonical'] = isset($_POST['add_canonical']) ? sanitize_text_field(wp_unslash($_POST['add_canonical'])) : ($opts['add_canonical'] ?? '0');
	$opts['add_alternate'] = isset($_POST['add_alternate']) ? sanitize_text_field(wp_unslash($_POST['add_alternate'])) : ($opts['add_alternate'] ?? '0');
	$opts['set_html_lang'] = isset($_POST['set_html_lang']) ? sanitize_text_field(wp_unslash($_POST['set_html_lang'])) : ($opts['set_html_lang'] ?? '0');
	$opts['rewrite_language_url'] = isset($_POST['rewrite_language_url']) ? sanitize_text_field(wp_unslash($_POST['rewrite_language_url'])) : ($opts['rewrite_language_url'] ?? '0');
	$opts['rewrite_language_alias'] = isset($_POST['rewrite_language_alias']) ? sanitize_text_field(wp_unslash($_POST['rewrite_language_alias'])) : ($opts['rewrite_language_alias'] ?? '0');
	$opts['rewrite_page_links'] = isset($_POST['rewrite_page_links']) ? sanitize_text_field(wp_unslash($_POST['rewrite_page_links'])) : ($opts['rewrite_page_links'] ?? '0');
	$opts['float_position'] = isset($_POST['position']) ? sanitize_text_field(wp_unslash($_POST['position'])) : ($opts['float_position'] ?? 'bottom-left');
	update_option('gptranslate_options', $opts);
	update_option('gptranslate_wizard_completed', 1, false);
	wp_send_json_success(['saved' => 1]);
});

// ============================================================================
// AJAX handler for getting already-translated URLs (crawler fast skip)
// ============================================================================
add_action('wp_ajax_gptranslate_get_translated_urls', function () {
	check_ajax_referer('gptranslate_crawler_nonce', 'nonce');
	if (!current_user_can('manage_options')) {
		wp_send_json_error(array('message' => 'Unauthorized'));
		return;
	}
	global $wpdb;
	$table = $wpdb->prefix . 'gptranslate';

	// Get enabled target languages (excluding the default/source language)
	$opts = get_option('gptranslate_options', array());
	$defaultLanguage = strtolower($opts['language'] ?? 'en');
	$enabledLanguages = array_map('strtolower', $opts['languages'] ?? array());
	$targetLanguages = array_values(array_filter($enabledLanguages, function($lang) use ($defaultLanguage) {
		return $lang !== $defaultLanguage;
	}));
	$numTargetLanguages = count($targetLanguages);

	if ($numTargetLanguages === 0) {
		wp_send_json_success(array('urls' => array()));
		return;
	}

	// Fetch all published rows: pagelink + languagetranslated
	// pagelink already contains the language prefix (e.g. http://site/fr/page/)
	// so we normalize it in PHP to group by the original URL
	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		"SELECT pagelink, languagetranslated FROM {$table} WHERE published = 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		ARRAY_A
	);

	// Helper: strip language prefix from URL path
	$stripLangPrefix = function($url) {
		$cleaned = rtrim($url, '/');
		$parsedUrl = parse_url($cleaned);
		if ($parsedUrl === false) {
			return $cleaned;
		}
		$pathname = isset($parsedUrl['path']) ? $parsedUrl['path'] : '/';
		if (preg_match('#^/([a-z]{2}(-[a-z]{2})?)(?=/|$)#i', $pathname)) {
			$pathname = preg_replace('#^/[a-z]{2}(-[a-z]{2})?#i', '', $pathname);
			if (empty($pathname)) {
				$pathname = '/';
			}
		}
		$scheme = isset($parsedUrl['scheme']) ? $parsedUrl['scheme'] . '://' : '';
		$host   = isset($parsedUrl['host'])   ? $parsedUrl['host']   : '';
		$port   = isset($parsedUrl['port'])   ? ':' . $parsedUrl['port'] : '';
		return $scheme . $host . $port . $pathname;
	};

	// Group by normalized URL → collect translated languages
	$urlLangMap = array();
	foreach ($rows as $row) {
		$normalizedUrl = $stripLangPrefix($row['pagelink']);
		$lang = strtolower($row['languagetranslated']);
		if (!isset($urlLangMap[$normalizedUrl])) {
			$urlLangMap[$normalizedUrl] = array();
		}
		if (!in_array($lang, $urlLangMap[$normalizedUrl])) {
			$urlLangMap[$normalizedUrl][] = $lang;
		}
	}

	// Keep only URLs where ALL target languages are present
	$fullyTranslatedUrls = array();
	foreach ($urlLangMap as $normalizedUrl => $translatedLangs) {
		$missing = array_diff($targetLanguages, $translatedLangs);
		if (empty($missing)) {
			$fullyTranslatedUrls[] = $normalizedUrl;
		}
	}

	wp_send_json_success(array('urls' => $fullyTranslatedUrls));
});

// ============================================================================
// AJAX handler for testing API key validity
// ============================================================================
add_action('wp_ajax_gptranslate_test_apikey', function () {
	// Verify nonce
	if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'gptranslate_test_apikey')) {
		wp_send_json_error(array('message' => 'Invalid security token'));
		return;
	}

	// Verify admin permissions
	if (!current_user_can('manage_options')) {
		wp_send_json_error(array('message' => 'Unauthorized access'));
		return;
	}

	$apiKey = isset($_POST['apikey']) ? sanitize_text_field(wp_unslash($_POST['apikey'])) : '';
	$model  = isset($_POST['model']) ? sanitize_text_field(wp_unslash($_POST['model'])) : '';

	if (empty($apiKey)) {
		wp_send_json_error(array('message' => 'API key is empty'));
		return;
	}

	$url     = '';
	$headers = array('Content-Type' => 'application/json');
	$body    = '';

	try {
		if (strpos($model, 'gpt-') === 0 || strpos($model, 'grok-') === 0) {
			// OpenAI / ChatGPT / Grok
			$url = (strpos($model, 'grok-') === 0) ? 'https://api.x.ai/v1/chat/completions' : 'https://api.openai.com/v1/chat/completions';
			$headers['Authorization'] = 'Bearer ' . $apiKey;
			// Match the major version number (gpt-5, gpt-5.5, gpt-6-astra, a future gpt-7, ...) so a
			// new model generation is recognized automatically instead of needing this check updated
			// again every time (e.g. gpt-6-astra was wrongly treated as an old model before this fix).
			$gptMajorMatch = array();
			$isGpt5Plus = (preg_match('/^gpt-(\d+)/', $model, $gptMajorMatch) === 1) && ((int) $gptMajorMatch[1] >= 5);
			$useNewTokenParam = (strpos($model, 'gpt-4.1') === 0 || $isGpt5Plus);
			$tokenParam = $useNewTokenParam ? 'max_completion_tokens' : 'max_tokens';
			// gpt-5.1 specifically has been observed consuming the entire tiny test budget on
			// hidden reasoning tokens before producing any visible output, causing a false-negative
			// "output limit reached" test failure. Other models tested fine with the default of 5.
			$testTokenBudget = ($model === 'gpt-5.1') ? 20 : 5;
			$body = wp_json_encode(array(
				'model'    => $model,
				'messages' => array(array('role' => 'user', 'content' => 'Hi')),
				$tokenParam => $testTokenBudget
			));
		} elseif (strpos($model, 'deepseek-') === 0) {
			// DeepSeek
			$url = 'https://api.deepseek.com/v1/chat/completions';
			$headers['Authorization'] = 'Bearer ' . $apiKey;
			$body = wp_json_encode(array(
				'model'      => $model,
				'messages'   => array(array('role' => 'user', 'content' => 'Hi')),
				'max_tokens' => 5
			));
		} elseif (strpos($model, 'gemini-') === 0) {
			// Google Gemini
			$apiVersion = (strpos($model, '-preview') !== false) ? 'v1beta' : 'v1';
			$url = "https://generativelanguage.googleapis.com/{$apiVersion}/models/{$model}:generateContent";
			$headers['x-goog-api-key'] = $apiKey;
			$body = wp_json_encode(array(
				'contents'         => array(array('parts' => array(array('text' => 'Hi')))),
				'generationConfig' => array('maxOutputTokens' => 5)
			));
		} elseif (strpos($model, 'claude-') === 0) {
			// Claude / Anthropic
			$url = 'https://api.anthropic.com/v1/messages';
			$headers['x-api-key'] = $apiKey;
			$headers['anthropic-version'] = '2023-06-01';
			unset($headers['Authorization']);
			$body = wp_json_encode(array(
				'model'      => $model,
				'messages'   => array(array('role' => 'user', 'content' => 'Hi')),
				'max_tokens' => 5
			));
		} elseif ($model === 'google-cloud-translation-api') {
			// Google Cloud Translation
			$url = 'https://translation.googleapis.com/language/translate/v2?key=' . urlencode($apiKey);
			$body = wp_json_encode(array(
				'q'      => array('hello'),
				'source' => 'en',
				'target' => 'es',
				'format' => 'text'
			));
		} elseif ($model === 'deepl-api') {
			// DeepL - Auto-detect endpoint based on API key type
			// Free API keys end with ':fx', paid keys don't have this suffix
			$deeplEndpoint = (strpos ( $apiKey, ':fx' ) !== false) ? 'https://api-free.deepl.com' : 'https://api.deepl.com';
			$url = $deeplEndpoint . '/v2/translate';
			$headers ['Authorization'] = 'DeepL-Auth-Key ' . $apiKey;
			$headers ['Content-Type'] = 'application/x-www-form-urlencoded';
			// DeepL requires repeated "text" params (not text[0])
			$body = 'text=' . urlencode ( 'hello' ) . '&source_lang=EN&target_lang=ES';
		} else {
			wp_send_json_error(array('message' => 'Unsupported model: ' . $model));
			return;
		}

		$response = wp_remote_post($url, array(
			'headers' => $headers,
			'body'    => $body,
			'timeout' => 60
		));

		if (is_wp_error($response)) {
			wp_send_json_error(array(
				'message'   => $response->get_error_message(),
				'error_code' => 0,
				'http_code' => 0
			));
			return;
		}

		$httpCode     = wp_remote_retrieve_response_code($response);
		$responseBody = wp_remote_retrieve_body($response);

		if ($httpCode >= 200 && $httpCode < 300) {
			wp_send_json_success(array(
				'result'    => true,
				'http_code' => $httpCode
			));
		} else {
			$errorMessage = 'HTTP ' . $httpCode;
			$decoded = json_decode($responseBody, true);
			if ($decoded) {
				if (isset($decoded['error']['message'])) {
					$errorMessage = $decoded['error']['message'];
				} elseif (isset($decoded['error']['status'])) {
					$errorMessage = $decoded['error']['status'];
				}
				// Claude/Anthropic error format: {type: "error", error: {type, message}}
				if (isset($decoded['type']) && $decoded['type'] === 'error' && isset($decoded['error']['message'])) {
					$errorMessage = $decoded['error']['message'];
				}
			}
			wp_send_json_error(array(
				'message'    => $errorMessage,
				'error_code' => $httpCode,
				'http_code'  => $httpCode
			));
		}
	} catch (Exception $e) {
		wp_send_json_error(array(
			'message'    => $e->getMessage(),
			'error_code' => 0,
			'http_code'  => 0
		));
	}
});

add_action('wp_ajax_gptranslate_bulk_delete', function () {
	if (!current_user_can('manage_options') || !check_ajax_referer('gptranslate_delete_translations', '_wpnonce', false)) {
		wp_send_json_error(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')));
	}
	
	global $wpdb;
	$ids = isset($_POST['gptid']) ? array_map('intval', (array) $_POST['gptid']) : [];
	
	if (empty($ids)) {
		wp_send_json_error('No records selected');
	}
	
	$table = $wpdb->prefix . 'gptranslate';
	$in = implode(',', array_fill(0, count($ids), '%d'));
	$sql = "DELETE FROM {$table} WHERE id IN ($in)";
	$result = $wpdb->query($wpdb->prepare($sql, ...$ids)); // phpcs:ignore
	
	if ($result === false) {
		wp_send_json_error('Database error');
	}
	
	wp_send_json_success();
});

// Handle Export CSV
add_action('admin_post_gptranslate_export_translations_csv', function () {
	if (!current_user_can('manage_options') || !check_admin_referer('gptranslate_export_csv', 'gptranslate_export_csv_nonce')) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')));
	}
	
	global $wpdb;
	$table = $wpdb->prefix . 'gptranslate';
	
	$records = $wpdb->get_results("SELECT * FROM $table ORDER BY translate_date DESC", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	
	if (!$records) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_NOTRANSLATIONS')));
	}
	
	$localDate = get_date_from_gmt(gmdate('Y-m-d'));
	$fileDate = ( date_i18n('Y-m-d', strtotime($localDate)) );
	
	header('Content-Type: text/csv');
	header('Content-Disposition: attachment; filename="gptranslate-translations-' . $fileDate . '.csv"');
	
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$output = fopen('php://output', 'w');
	
	// Intestazioni CSV
	fputcsv($output, array_keys($records[0]), ",", '"', "\\");
	
	foreach ($records as $record) {
		fputcsv($output, $record, ",", '"', "\\");
	}
	
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose($output);
	exit;
});
		
// Handle Import CSV
add_action('admin_post_gptranslate_import_translations_csv', function () {
	if (!current_user_can('manage_options') || !check_admin_referer('gptranslate_import_csv', 'gptranslate_import_csv_nonce')) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')));
	}
	
	if (!isset($_FILES['import_file'], $_FILES['import_file']['error'], $_FILES['import_file']['tmp_name']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UPLOAD_FAILED')));
	}
	
	$tmp_name = $_FILES['import_file']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if (!is_uploaded_file($tmp_name)) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_FAILED_UPLOADED_FILE')));
	}
	
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$file = fopen($tmp_name, 'r');
	if (!$file) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_FAILED_UPLOADED_FILE')));
	}
	
	$headers = fgetcsv($file);
	if (!$headers) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_INVALID_CSV_FORMAT')));
	}
	
	global $wpdb;
	$table = $wpdb->prefix . 'gptranslate';
	
	while (($row = fgetcsv($file)) !== false) {
		$countHeaders = count($headers);
		$countRow = count($row);
		// Invalid combine
		if($countHeaders != $countRow) {
			continue;
		}
		$record = array_combine($headers, $row);
		if (empty($record['pagelink'])) {
			continue; // skip if no primary key
		}
		
		$pagelink = sanitize_text_field($record['pagelink']);
		$exists = $wpdb->get_var($wpdb->prepare(
				"SELECT id FROM $table WHERE pagelink = %s AND languageoriginal = %s AND languagetranslated = %s",
				$pagelink, $record['languageoriginal'], $record['languagetranslated']
				));// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$data = [
				'translated_alias' => $record['translated_alias'],
				'translations' => $record['translations'],
				'alt_translations' => $record['alt_translations'],
				'languageoriginal' => sanitize_text_field($record['languageoriginal']),
				'languagetranslated' => sanitize_text_field($record['languagetranslated']),
				'published' => isset($record['published']) ? (int)$record['published'] : 1,
				'translate_date' => $record['translate_date'],
				'translation_engine' => sanitize_text_field($record['translation_engine']),
		];
		
		if ($exists) {
			$wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$table,
					$data,
					['pagelink' => $pagelink, 'languageoriginal' => sanitize_text_field($record['languageoriginal']), 'languagetranslated' => sanitize_text_field($record['languagetranslated'])],
					['%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s'],
					['%s','%s','%s']
					);
		} else {
			$data['pagelink'] = $pagelink;
			$wpdb->insert( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$table,
					$data,
					['%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
					);
		}
	}
	
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose($file);
	
	wp_redirect(admin_url('admin.php?page=gptranslate&imported=1'));
	exit;
});

// Handle Export XLIFF
add_action('admin_post_gptranslate_export_translations_xliff', function () {
	if (!current_user_can('manage_options') || !check_admin_referer('gptranslate_export_xliff', 'gptranslate_export_xliff_nonce')) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')));
	}
	
	global $wpdb;
	$table = $wpdb->prefix . 'gptranslate';
	
	$records = $wpdb->get_results("SELECT * FROM $table ORDER BY translate_date DESC", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	
	if (!$records) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_NOTRANSLATIONS')));
	}
	
	$localDate = get_date_from_gmt(gmdate('Y-m-d'));
	$fileDate  = (date_i18n('Y-m-d', strtotime($localDate)));
	
	header('Content-Type: application/xml; charset=utf-8');
	header('Content-Disposition: attachment; filename="gptranslate-translations-' . $fileDate . '.xliff"');
	
	$xml = new SimpleXMLElement('<xliff/>');
	$xml->addAttribute('version', '1.2');
	
	foreach ($records as $record) {
		$file = $xml->addChild('file');
		$file->addAttribute('source-language', $record['languageoriginal']);
		$file->addAttribute('target-language', $record['languagetranslated']);
		$file->addAttribute('datatype', 'html');
		$file->addAttribute('original', $record['pagelink']);
		
		$body = $file->addChild('body');
		
		$translations = json_decode($record['translations'], true) ?: [];
		foreach ($translations as $source => $target) {
			$unit = $body->addChild('trans-unit');
			$unit->addAttribute('id', md5($source));
			$unit->addChild('source', htmlspecialchars($source));
			$unit->addChild('target', htmlspecialchars($target));
		}
	}
	
	echo $xml->asXML();
	exit;
});

// Handle Import XLIFF
add_action('admin_post_gptranslate_import_translations_xliff', function () {
	if (!current_user_can('manage_options') || !check_admin_referer('gptranslate_import_xliff', 'gptranslate_import_xliff_nonce')) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')));
	}
	
	if (!isset($_FILES['import_file'], $_FILES['import_file']['error'], $_FILES['import_file']['tmp_name']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UPLOAD_FAILED')));
	}
	
	$tmp_name = $_FILES['import_file']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if (!is_uploaded_file($tmp_name)) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_FAILED_UPLOADED_FILE')));
	}
	
	$xml = simplexml_load_file($tmp_name);
	if (!$xml) {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_INVALID_XLIFF_FORMAT')));
	}
	
	global $wpdb;
	$table = $wpdb->prefix . 'gptranslate';
	
	foreach ($xml->file as $file) {
		$sourceLang = (string)$file['source-language'];
		$targetLang = (string)$file['target-language'];
		$pagelink   = (string)$file['original'];
		
		$translations = [];
		foreach ($file->body->{'trans-unit'} as $unit) {
			$src = (string)$unit->source;
			$tgt = (string)$unit->target;
			$translations[$src] = $tgt;
		}
		
		$json_translations = wp_json_encode($translations);
		
		$exists = $wpdb->get_var($wpdb->prepare(
				"SELECT id FROM $table WHERE pagelink = %s AND languageoriginal = %s AND languagetranslated = %s",
				$pagelink, $sourceLang, $targetLang
				)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				
				if ($exists) {
					// ✅ Update only the translations and date, keep everything else intact
					$wpdb->update(
							$table,
							[
									'translations'   => $json_translations,
									'translate_date' => current_time('mysql'),
							],
							['id' => $exists]
							); // phpcs:ignore
				} else {
					// ✅ Insert full record only if it doesn't exist
					$data = [
							'pagelink'          => $pagelink,
							'translated_alias'  => '',
							'translations'      => $json_translations,
							'alt_translations'  => '[]',
							'languageoriginal'  => $sourceLang,
							'languagetranslated'=> $targetLang,
							'published'         => 1,
							'translate_date'    => current_time('mysql'),
							'translation_engine'=> 'chatgpt',
					];
					$wpdb->insert($table, $data); // phpcs:ignore
				}
	}
	
	wp_redirect(admin_url('admin.php?page=gptranslate&imported=1'));
	exit;
});

// Handle Export XML Sitemap
add_action('admin_post_gptranslate_export_xml_sitemap', function () {
	if (!current_user_can('manage_options') || !isset($_POST['gptranslate_export_xml_sitemap']) || $_POST['gptranslate_export_xml_sitemap'] !== 'b62d18a19b') {
		wp_die(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')));
	}

	global $wpdb;
	$table = $wpdb->prefix . 'gptranslate';

	$settings = get_option('gptranslate_options', []);
	$includeUntranslatedAlias = !empty($settings['sitemap_include_untranslated_alias']);

	// Get language filter from POST parameter
	$language_filter = isset($_POST['sitemap_language']) ? sanitize_text_field(wp_unslash($_POST['sitemap_language'])) : '';

	if ($includeUntranslatedAlias) {
		$query = "SELECT * FROM $table";
	} else {
		// Solo record con translated_alias non vuoto
		$query = "
			SELECT *
			FROM $table
			WHERE translated_alias IS NOT NULL
			AND translated_alias != ''";
	}

	// Add language filter if specified and not "all"
	if (!empty($language_filter) && $language_filter !== 'all') {
		$query .= ($includeUntranslatedAlias ? ' WHERE ' : ' AND ') . "languagetranslated = '" . esc_sql($language_filter) . "'";
	}

	$query .= " ORDER BY translate_date DESC";

	$records = $wpdb->get_results($query, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	$localDate = get_date_from_gmt(gmdate('Y-m-d'));
	$fileDate  = date_i18n('Y-m-d', strtotime($localDate));

	// Add language suffix to filename if specific language is selected
	if (!empty($language_filter) && $language_filter !== 'all') {
		$fileDate .= '-' . sanitize_file_name($language_filter);
	}

	$dom = new DOMDocument('1.0', 'UTF-8');
	$dom->preserveWhiteSpace = false;
	$dom->formatOutput = true;

	$urlset = $dom->createElement('urlset');
	$urlset->setAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
	$dom->appendChild($urlset);

	if (empty($records)) {
		$urlset->appendChild($dom->createTextNode(''));
	}

	$appendSitemapUrl = function ($locUrl, $lastmodDate) use ($dom, $urlset) {
		$url = $dom->createElement('url');
		$loc = $dom->createElement('loc');
		$loc->appendChild($dom->createTextNode($locUrl));
		$url->appendChild($loc);

		if (!empty($lastmodDate)) {
			$lastmod = $dom->createElement('lastmod', date('c', strtotime($lastmodDate)));
			$url->appendChild($lastmod);
		}

		$urlset->appendChild($url);
	};

	// The original-language URL is only included in the unfiltered sitemap (all
	// languages): a single-language sitemap must stay a pure list of that one
	// language's pages. Deduplicated by the COMPUTED original URL, not by the raw
	// pagelink: pagelink is stored with THAT ROW's own target-language prefix
	// already in it (e.g. .../it/... vs .../es/...), so the raw value differs
	// per language row for the very same original page and never matches itself.
	$includeOriginalUrls = empty($language_filter) || $language_filter === 'all';
	$seenOriginalUrls = [];

	foreach ($records as $record) {
		$locUrl = !empty($record['translated_alias'])
			? $record['translated_alias']
			: ($includeUntranslatedAlias ? gpt_build_fallback_translated_url($record['pagelink'], $record['languagetranslated'], $settings) : '');

		if ($locUrl !== '') {
			$appendSitemapUrl($locUrl, $record['translate_date']);
		}

		if ($includeOriginalUrls && !empty($record['pagelink'])) {
			$originalUrl = gpt_build_original_language_url($record['pagelink'], $settings);
			if (!isset($seenOriginalUrls[$originalUrl])) {
				$seenOriginalUrls[$originalUrl] = true;
				$appendSitemapUrl($originalUrl, $record['translate_date']);
			}
		}
	}

	header('Content-Type: application/xml; charset=UTF-8');
	header('Content-Disposition: attachment; filename="gptranslate-sitemap-' . $fileDate . '.xml"');
	echo $dom->saveXML();
	exit;
});

// Register Ajax handler
add_action('wp_ajax_gptranslate_migrate_translations', function() {
	if (!current_user_can('manage_options')) {
		wp_send_json_error(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')));
	}
	
	check_ajax_referer('gptranslate_migrate_translations');
	
	global $wpdb;
	$table = $wpdb->prefix . 'gptranslate';
	$old = isset($_POST['old_domain']) ? sanitize_text_field(wp_unslash($_POST['old_domain'])) : '';
	$new = isset($_POST['new_domain']) ? sanitize_text_field(wp_unslash($_POST['new_domain'])) : '';
	
	if (empty($old) || empty($new)) {
		wp_send_json_error(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_MISSING_DOMAIN_VALUES')));
	}
	
	$query = $wpdb->prepare(
			"UPDATE $table SET pagelink = REPLACE(pagelink, %s, %s), translated_alias = REPLACE(translated_alias, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic query built with placeholders, safely prepared
			$old, $new, $old, $new
			);
	
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic query built with placeholders, safely prepared
	$result = $wpdb->query($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	
	if ($result === false) {
		wp_send_json_error(esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_DATABASE_ERROR')));
	} else {
		wp_send_json_success();
	}
});
			
function gptranslate_export_settings() {
	if ( ! current_user_can( 'manage_options' ) || !check_admin_referer('gptranslate_export_settings', 'gptranslate_export_settings_nonce')) {
		wp_die( esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')) );
	}
	
	$options = get_option( 'gptranslate_options', [] );
	
	$localDate = get_date_from_gmt(gmdate('Y-m-d'));
	$fileDate = ( date_i18n('Y-m-d', strtotime($localDate)) );
	
	header( 'Content-Type: application/json' );
	header( 'Content-Disposition: attachment; filename="gptranslate-settings-' . $fileDate . '.json"' );
	echo wp_json_encode( $options );
	exit;
}
add_action( 'admin_post_gptranslate_export_settings', 'gptranslate_export_settings' );

function gptranslate_import_settings() {
	if ( ! current_user_can( 'manage_options' ) || !check_admin_referer('gptranslate_import_settings', 'gptranslate_import_settings_nonce')) {
		wp_die( esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UNAUTHORIZED_REQUEST')) );
	}
	
	if ( empty( $_FILES['gptranslate_settings_file']['tmp_name'] ) ) {
		wp_die( esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_UPLOAD_FAILED')) );
	}
	
	$content = file_get_contents( $_FILES['gptranslate_settings_file']['tmp_name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$decoded = json_decode( $content, true );
	
	if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $decoded ) ) {
		wp_die( esc_html(GPTranslate::loadTranslations('PLG_GPTRANSLATE_INVALID_JSON_TRANSLATIONS') ) );
	}
	
	// Optional: sanitize known values, or just update if you're confident of source
	update_option( 'gptranslate_options', $decoded );
	
	wp_safe_redirect( admin_url( 'admin.php?page=gptranslate-settings&settingsimported=1' ) );
	exit;
}
add_action( 'admin_post_gptranslate_import_settings', 'gptranslate_import_settings' );

/**
 * The exclusion patterns of the crawler: "Crawler exclusions" plus the pages that are never translated: the "Exclude links from rewriting"
 * patterns (when the language URL rewriting is on) and the "Page exclusions" patterns. The "home" and "/" entries of "Page exclusions" are
 * left out: the crawler matches a substring of the URL, so they would exclude every page
 *
 * @param array $settings Options of the plugin
 * @return string Patterns separated by commas
 */
function gpt_crawler_exclusions_list( $settings ) {
	$raw = (string) ( $settings['crawler_exclusions'] ?? '' );
	if ( ! empty( $settings['rewrite_language_url'] ) ) {
		$raw .= "\n" . (string) ( $settings['rewrite_page_links_exclusions'] ?? '' );
	}
	foreach ( preg_split( '/[\r\n,]+/', (string) ( $settings['page_exclusions'] ?? '' ) ) as $pattern ) {
		$pattern = trim( $pattern );
		if ( $pattern !== '' && $pattern !== '/' && strtolower( $pattern ) !== 'home' ) {
			$raw .= "\n" . $pattern;
		}
	}
	return trim( preg_replace( '/,+/', ',', str_ireplace( array( "\r", "\n" ), ',', $raw ) ), ',' );
}

/**
 * Links to the page in the other languages (the URLs of the hreflang tags), printed hidden inside the wrapper of the language
 * switcher so that they can be followed without running the script. The script removes them when it builds the switcher.
 * The data-gpt-ssr-link attribute keeps them out of the rewriting of the links of the page
 *
 * @return string
 */
function gpt_language_links_html() {
	$settings = get_option( 'gptranslate_options', array() );
	if ( empty( $settings['rewrite_language_url'] ) || defined( 'POLYLANG_VERSION' ) || ! function_exists( 'gpt_get_alternate_language_urls' ) ) {
		return '';
	}
	// Pages excluded from translation ("Exclude links from rewriting" patterns) have no other language
	if ( ! empty( $GLOBALS['gptranslate_page_excluded'] ) ) {
		return '';
	}
	$urls = gpt_get_alternate_language_urls( $settings, (array) ( isset( $settings['languages'] ) ? $settings['languages'] : array() ) );
	if ( empty( $urls ) ) {
		return '';
	}

	static $names = null;
	if ( $names === null ) {
		$names = array();
		$language_file = plugin_dir_path( __FILE__ ) . 'language/en-GB/gptranslate.ini';
		if ( file_exists( $language_file ) ) {
			$parsed = parse_ini_file( $language_file, false, INI_SCANNER_NORMAL );
			$names = is_array( $parsed ) ? $parsed : array();
		}
	}

	$items = '';
	foreach ( $urls as $lang => $url ) {
		$lang = (string) $lang;
		// A URL with the language code before index.php (site without URL rewriting) is not a valid URL of the page
		if ( preg_match( '#/([a-z]{2,3}(?:-[a-z0-9]{2,8})?)/index\.php(?:/|$)#i', (string) wp_parse_url( $url, PHP_URL_PATH ), $match ) && isset( $urls[ strtolower( $match[1] ) ] ) ) {
			continue;
		}
		$name_key = 'PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper( str_replace( '-', '_', $lang ) );
		$name = isset( $names[ $name_key ] ) ? $names[ $name_key ] : strtoupper( $lang );
		// zt (Traditional Chinese) is zh-Hant for the hreflang attribute, as in the hreflang tags
		$hreflang = ( $lang === 'zt' ) ? 'zh-Hant' : $lang;
		$items .= '<a data-gpt-ssr-link="1" href="' . esc_url( $url ) . '" hreflang="' . esc_attr( $hreflang ) . '" lang="' . esc_attr( $hreflang ) . '">' . esc_html( $name ) . '</a>';
	}
	if ( $items === '' ) {
		return '';
	}

	$title = isset( $names['PLG_GPTRANSLATE_CHOOSE_LANGUAGE'] ) ? $names['PLG_GPTRANSLATE_CHOOSE_LANGUAGE'] : 'Choose your language';
	$html = '<nav class="gpt-ssr-links notranslate" aria-label="' . esc_attr( $title ) . '" style="display:none">' . $items . '</nav>';

	return wp_kses(
		$html,
		array(
			'nav' => array( 'class' => true, 'aria-label' => true, 'style' => true ),
			'a'   => array( 'href' => true, 'hreflang' => true, 'lang' => true, 'data-gpt-ssr-link' => true ),
		)
	);
}

// ============================================================================
// Shortcode [gptranslate] - Renders the language switcher at the shortcode position
// ============================================================================
add_shortcode('gptranslate', function ($atts) {
	$settings = get_option("gptranslate_options");

	// Disable interface
	if (!empty($settings['disable_control'])) {
		return '';
	}

	$wrapper_class = 'gptranslate_wrapper';
	$custom_selector = $settings['wrapper_selector'] ?? '.gptranslate_wrapper';

	// If the user has set a custom wrapper selector (not the default), use that class
	if ($custom_selector !== '.gptranslate_wrapper' && strpos($custom_selector, '.') === 0) {
		$wrapper_class = substr($custom_selector, 1);
	}

	// Flag that the shortcode was used, to prevent duplicate wrapper in footer
	if (!defined('GPTRANSLATE_SHORTCODE_RENDERED')) {
		define('GPTRANSLATE_SHORTCODE_RENDERED', true);
	}

	return '<div class="' . esc_attr($wrapper_class) . '">' . gpt_language_links_html() . '</div>';
});

add_action('wp_footer', function () {
	// Add the default target container if default CSS selector
	$settings = get_option("gptranslate_options");

	// Disable interface
	if($settings ['disable_control']) {
		$settings ['wrapper_selector'] = '';
	}

	// Skip the automatic footer wrapper if shortcode was already used
	if (defined('GPTRANSLATE_SHORTCODE_RENDERED')) {
		return;
	}

	if ($settings ['wrapper_selector'] == '.gptranslate_wrapper') {
		// The links to the other languages are already escaped and filtered in gpt_language_links_html()
		echo '<div class="gptranslate_wrapper" id="gpt-wrapper">' . gpt_language_links_html() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
});

// Labels of the separate reader widget (Listen / Stop) as text of the page, out of the screen: the texts of the page are translated by
// GPTranslate (server side with the stored translations, client side at the first translation), so the labels follow the language of the
// page also when the plugin has no language file for it. The script reads them and prefers the language file when it has a translation
add_action('wp_footer', function () {
	$settings = get_option('gptranslate_options');
	if (empty($settings['enable_reader']) || empty($settings['reader_widget_position']) || $settings['reader_widget_position'] === 'same' || !empty($settings['disable_control'])) {
		return;
	}
	$style = 'position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden';
	echo '<span class="gpt-reader-label-source" data-gpt-label="listen" style="' . esc_attr($style) . '">Listen</span>';
	echo '<span class="gpt-reader-label-source" data-gpt-label="stop" style="' . esc_attr($style) . '">Stop</span>';
}, 20);

// Get available (enabled) languages for sitemap filtering (excluding original language)
function gptranslate_get_available_languages() {
	$opts = get_option('gptranslate_options', array());

	// Get enabled target languages from settings
	$enabled_languages = isset($opts['languages']) ? array_map('strtolower', (array)$opts['languages']) : array();

	// Exclude the original/source language
	$original_language = isset($opts['language']) ? strtolower($opts['language']) : '';
	$enabled_languages = array_filter($enabled_languages, function($lang) use ($original_language) {
		return $lang !== $original_language;
	});

	return $enabled_languages ? array_values($enabled_languages) : array();
}

// ============================================================================
// AUTO-CRAWL ON POST PUBLISH
// Automatically crawl new/updated posts when they are published
// ============================================================================

/**
 * Hook triggered when a post is published/saved.
 * Saves the post URL to a transient queue if auto-crawl is enabled.
 */
add_action('wp_after_insert_post', function($post_id, $post, $update, $post_before) {
	// Check if auto-crawl is enabled in settings
	$settings = get_option('gptranslate_options', []);
	// Handle both string '1' and integer 1 for the setting value
	$auto_crawl_enabled = isset($settings['auto_crawl_on_publish']) && ($settings['auto_crawl_on_publish'] == 1 || $settings['auto_crawl_on_publish'] === '1');

	if (!$auto_crawl_enabled) {
		return;
	}

	// Only trigger auto-crawl when post transitions TO published status (first publish only)
	$was_published = $post_before && $post_before->post_status === 'publish';
	$is_now_published = $post->post_status === 'publish';

	// Must be newly published (not already published before)
	if (!($is_now_published && !$was_published)) {
		return;
	}

	// Skip post types that shouldn't be translated (attachments, revisions, etc.)
	$exclude_types = ['attachment', 'revision', 'nav_menu_item'];
	if (in_array($post->post_type, $exclude_types, true)) {
		return;
	}

	// Skip if this is an auto-draft
	if ($post->post_type === 'post' || $post->post_type === 'page') {
		// Get the post URL
		$post_url = get_permalink($post_id);
		if (empty($post_url)) {
			return;
		}

		// Add language prefix to URL if needed (prevents 301 redirect that strips UTF-8 chars)
		$settings = get_option('gptranslate_options', []);
		if (!empty($settings['rewrite_language_url']) && empty($settings['omit_prefix_original_language'])) {
			$default_lang = $settings['language'] ?? 'en';

			if (!empty($settings['subfolder_installation'])) {
				// Subfolder installation: add language prefix after subfolder
				// e.g., http://site.com/subfolder/page → http://site.com/subfolder/en/page
				$site_url = trailingslashit(get_site_url());
				$relative_path = str_replace($site_url, '', $post_url);
				$post_url = $site_url . $default_lang . '/' . ltrim($relative_path, '/');
			} else {
				// Root installation: add language prefix after domain
				// e.g., http://site.com/page → http://site.com/en/page
				$post_url = preg_replace(
					'#^(https?://[^/]+)/#',
					'$1/' . $default_lang . '/',
					$post_url
				);
			}
		}

		// Save the URL to transient queue (per-user, 5 minute TTL)
		$queue_key = 'gpt_auto_crawl_queue_' . get_current_user_id();
		set_transient($queue_key, [
			'url' => $post_url,
			'post_id' => $post_id,
			'timestamp' => time()
		], 5 * MINUTE_IN_SECONDS);
	}
}, 10, 4);

/**
 * AJAX handler to clear the auto-crawl queue.
 * Called by auto-crawler.js after the post is published and user navigates to admin.
 * This prevents re-triggering the crawl on page reload.
 */
add_action('wp_ajax_gpt_clear_auto_crawl_queue', function() {
	// Verify nonce for security
	if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'gpt_auto_crawl_nonce')) {
		wp_send_json_error(['message' => 'Invalid nonce']);
		wp_die();
	}

	// Delete the transient queue for current user
	$queue_key = 'gpt_auto_crawl_queue_' . get_current_user_id();
	delete_transient($queue_key);

	wp_send_json_success();
	wp_die();
});

// POST API REST Translations storage
add_action('rest_api_init', function () {
	register_rest_route('gptranslate/v1', '/request', [
		'methods' => 'POST',
		'callback' => 'gpt_handle_request',
		'permission_callback' => 'gptranslate_public_permission'
	]);
});

// Real-time XML Sitemap endpoint - public, generates sitemap on-the-fly
add_action('rest_api_init', function () {
	register_rest_route('gptranslate/v1', '/sitemap.xml', [
		'methods' => 'GET',
		'callback' => 'gptranslate_realtime_sitemap',
		'permission_callback' => '__return_true'
	]);
});

function gptranslate_realtime_sitemap() {
	global $wpdb;
	$table = $wpdb->prefix . 'gptranslate';

	$settings = get_option('gptranslate_options', []);
	$includeUntranslatedAlias = !empty($settings['sitemap_include_untranslated_alias']);

	// Get language filter from query parameter
	$language_filter = isset($_GET['language']) ? sanitize_text_field(wp_unslash($_GET['language'])) : '';

	if ($includeUntranslatedAlias) {
		// Also include pages that have no translated URL alias yet: their sitemap
		// entry is built on the fly from pagelink + language prefix instead of being skipped.
		$query = "
			SELECT pagelink, translated_alias, languagetranslated, translate_date
			FROM $table";
	} else {
		// pagelink is still needed even here, to build the original-language URL
		// alongside the translated one in the unfiltered ("all languages") sitemap.
		$query = "
			SELECT pagelink, translated_alias, translate_date
			FROM $table
			WHERE translated_alias IS NOT NULL
			AND translated_alias != ''";
	}

	// Add language filter if specified and not "all"
	if (!empty($language_filter) && $language_filter !== 'all') {
		$query .= ($includeUntranslatedAlias ? ' WHERE ' : ' AND ') . "languagetranslated = '" . esc_sql($language_filter) . "'";
	}

	$query .= " ORDER BY translate_date DESC";

	$records = $wpdb->get_results($query, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	$dom = new DOMDocument('1.0', 'UTF-8');
	$dom->preserveWhiteSpace = false;
	$dom->formatOutput = true;

	$urlset = $dom->createElement('urlset');
	$urlset->setAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
	$dom->appendChild($urlset);

	if (empty($records)) {
		$urlset->appendChild($dom->createTextNode(''));
	}

	$appendSitemapUrl = function ($locUrl, $lastmodDate) use ($dom, $urlset) {
		$url = $dom->createElement('url');
		$loc = $dom->createElement('loc');
		$loc->appendChild($dom->createTextNode($locUrl));
		$url->appendChild($loc);

		if (!empty($lastmodDate)) {
			$lastmod = $dom->createElement('lastmod', gmdate('c', strtotime($lastmodDate)));
			$url->appendChild($lastmod);
		}

		$urlset->appendChild($url);
	};

	// The original-language URL is only included in the unfiltered sitemap (all
	// languages): a single-language sitemap must stay a pure list of that one
	// language's pages. Deduplicated by the COMPUTED original URL, not by the raw
	// pagelink: pagelink is stored with THAT ROW's own target-language prefix
	// already in it (e.g. .../it/... vs .../es/...), so the raw value differs
	// per language row for the very same original page and never matches itself.
	$includeOriginalUrls = empty($language_filter) || $language_filter === 'all';
	$seenOriginalUrls = [];

	foreach ($records as $record) {
		$locUrl = !empty($record['translated_alias'])
			? $record['translated_alias']
			: ($includeUntranslatedAlias ? gpt_build_fallback_translated_url($record['pagelink'], $record['languagetranslated'], $settings) : '');

		if ($locUrl !== '') {
			$appendSitemapUrl($locUrl, $record['translate_date']);
		}

		if ($includeOriginalUrls && !empty($record['pagelink'])) {
			$originalUrl = gpt_build_original_language_url($record['pagelink'], $settings);
			if (!isset($seenOriginalUrls[$originalUrl])) {
				$seenOriginalUrls[$originalUrl] = true;
				$appendSitemapUrl($originalUrl, $record['translate_date']);
			}
		}
	}

	header('Content-Type: application/xml; charset=UTF-8');
	echo $dom->saveXML();
	exit;
}

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
	// Remove the default 'Settings' item
	unset($links[0]);
	
	$wizard_link = '<a href="' . esc_url(admin_url('admin.php?page=gptranslate-wizard')) . '">Wizard</a>';
	array_unshift($links, $wizard_link);
	
	$settings_link = '<a href="' . esc_url(admin_url('admin.php?page=gptranslate-settings')) . '">' . esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_SETTINGS_MENU_TITLE')) . '</a>';
	array_unshift($links, $settings_link);
	
	$translations_link = '<a href="' . esc_url(admin_url('admin.php?page=gptranslate')) . '">' . esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_TRANSLATIONS')) . '</a>';
	array_unshift($links, $translations_link);
	
	return $links;
});

/**
 * Get (or lazily create) the cryptographically random API secret.
 *
 * Replaces the predictable hash('sha256', get_site_url()) shared secret.
 * The value is generated once with wp_generate_password() (which uses
 * a cryptographically secure RNG) and persisted in wp_options.
 *
 * @return string
 */
function gptranslate_get_api_secret() {
	$secret = get_option( 'gptranslate_api_secret' );
	if ( empty( $secret ) || ! is_string( $secret ) || strlen( $secret ) < 32 ) {
		$secret = wp_generate_password( 64, false, false );
		update_option( 'gptranslate_api_secret', $secret, false );
	}
	return $secret;
}

/**
 * LiteSpeed Cache: purge the URL of a page in a language at its original path (the page link, e.g. /fr/page/) when its translated alias
 * (e.g. /fr/translated-page/) is stored, so that the page is not served from the cache anymore and the next request is redirected to the
 * translated alias. Only with the translation of the aliases enabled and on a LiteSpeed server: the X-LiteSpeed-Purge response header is
 * processed by the server; the action of the LiteSpeed Cache plugin is also called when it is active
 *
 * @param string $pageLink
 * @param string $translatedAlias
 * @param array  $opts Options of the plugin
 * @return void
 */
function gpt_purge_litespeed_original_url( $pageLink, $translatedAlias, $opts ) {
	if ( empty( $opts['rewrite_language_url'] ) || empty( $opts['rewrite_language_alias'] ) || (string) $translatedAlias === '' || (string) $pageLink === '' ) {
		return;
	}
	$serverSoftware = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
	if ( stripos( $serverSoftware, 'litespeed' ) === false && empty( $_SERVER['X-LSCACHE'] ) && empty( $_SERVER['HTTP_X_LSCACHE'] ) ) {
		return;
	}
	$pagePath  = (string) wp_parse_url( urldecode( $pageLink ), PHP_URL_PATH );
	$aliasPath = (string) wp_parse_url( urldecode( $translatedAlias ), PHP_URL_PATH );
	if ( $pagePath === '' || rtrim( $pagePath, '/' ) === rtrim( $aliasPath, '/' ) ) {
		return;
	}
	$paths = array();
	foreach ( array( rtrim( $pagePath, '/' ), rtrim( $pagePath, '/' ) . '/' ) as $path ) {
		// Encoded as the requested URLs (e.g. accented characters), without commas (the header separator)
		$path = str_replace( array( '%2F', ',' ), array( '/', '%2C' ), rawurlencode( $path ) );
		if ( $path !== '' && $path !== '/' ) {
			$paths[] = $path;
		}
	}
	if ( $paths && ! headers_sent() ) {
		header( 'X-LiteSpeed-Purge: ' . implode( ', ', array_unique( $paths ) ), false );
	}
	if ( has_action( 'litespeed_purge_url' ) ) {
		do_action( 'litespeed_purge_url', rtrim( $pageLink, '/' ) );
		do_action( 'litespeed_purge_url', rtrim( $pageLink, '/' ) . '/' );
	}
}

/**
 * Permission callback public API
 * @param WP_REST_Request $request
 * @return bool|WP_Error
 */
function gptranslate_public_permission( WP_REST_Request $request ) {
	// 1) Random API secret sent via header (constant-time comparison)
	$headerApiKey = (string) $request->get_header('x-gptranslate-key');
	$restApiKey   = gptranslate_get_api_secret();
	if ( ! hash_equals( $restApiKey, $headerApiKey ) ) {
		return new WP_Error( 'rest_forbidden', esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_FORBIDDEN_APIKEY')), [ 'status' => 403 ] );
	}

	// 2) Nonce verification for write operations (CSRF protection)
	$params = $request->get_json_params();
	if ( empty( $params ) ) {
		$params = $request->get_body_params();
	}
	$task       = isset( $params['task'] ) ? sanitize_text_field( $params['task'] ) : '';
	$writeTasks = array( 'storetranslations', 'syncTranslation' );
	if ( in_array( $task, $writeTasks, true ) ) {
		$nonce = $request->get_header('X-WP-Nonce');
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error( 'rest_forbidden_nonce', 'Invalid or expired security token (nonce).', [ 'status' => 403 ] );
		}
	}
	
	// 3) Admin-only tasks: require manage_options capability
	$adminTasks = array( 'syncTranslation' );
	if ( in_array( $task, $adminTasks, true ) && ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'rest_forbidden_admin', 'Admin access required.', [ 'status' => 403 ] );
	}
	
	return true;
}

/**
 * Whether a text is blank: only whitespace, including &nbsp;, non-breaking and zero-width spaces.
 * A blank translation key would match everywhere in the page (an empty pattern matches at every position),
 * so it is never stored nor used.
 *
 * @param string $text
 * @return bool
 */
if ( ! function_exists( 'gpt_is_blank_translation_text' ) ) {
	function gpt_is_blank_translation_text( $text ) {
		return preg_match( '/^(?:[\s\x{00A0}\x{1680}\x{2000}-\x{200D}\x{2028}\x{2029}\x{202F}\x{205F}\x{2060}\x{3000}\x{FEFF}]|&nbsp;|&#160;|&#xa0;)*$/iu', (string) $text ) === 1;
	}
}

/**
 * Remove from a list of translations (original text => translated text) the entries with a blank key
 *
 * @param array $translations
 * @return array
 */
if ( ! function_exists( 'gpt_remove_blank_translation_keys' ) ) {
	function gpt_remove_blank_translation_keys( $translations ) {
		if ( ! is_array( $translations ) ) {
			return $translations;
		}
		foreach ( $translations as $key => $value ) {
			if ( gpt_is_blank_translation_text( (string) $key ) ) {
				unset( $translations[ $key ] );
			}
		}
		return $translations;
	}
}

/**
 * Clean a translated text before it is stored or rendered: the HTML entities are decoded (also when encoded more than once)
 * and only then the tags are stripped, so an entity-encoded tag such as &lt;img onerror=...&gt; can never become live markup
 *
 * @param mixed $value
 * @return string
 */
if ( ! function_exists( 'gpt_clean_translation_value' ) ) {
	function gpt_clean_translation_value( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		for ( $i = 0; $i < 3 && strpos( $value, '&' ) !== false; $i++ ) {
			$decoded = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( $decoded === $value ) {
				break;
			}
			$value = $decoded;
		}
		return wp_strip_all_tags( $value );
	}
}

/**
 * Whether the "Remove inner formatting tags" option uses the "placeholders" mode (value 2): the inline formatting tags are kept and represented by
 * numbered markers ([[1]]...[[/1]]) in the translation keys. Only with the regex method of the server side translations (or without it).
 *
 * @param array $settings
 *
 * @return boolean
 */
if ( ! function_exists( 'gpt_inline_placeholders_mode' ) ) {
	function gpt_inline_placeholders_mode( $settings ) {
		if ( ! is_array( $settings ) || (int) ( isset( $settings['flatten_inner_formatting_tags'] ) ? $settings['flatten_inner_formatting_tags'] : 0 ) !== 2 ) {
			return false;
		}
		return empty( $settings['serverside_translations'] ) || ( isset( $settings['serverside_translations_method'] ) ? $settings['serverside_translations_method'] : 'regex' ) === 'regex';
	}
}

if ( ! function_exists( 'gpt_inline_lower' ) ) {
	function gpt_inline_lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
	}
}

/**
 * Whether the markers of a translation are valid for its original text: every marker of the original appears exactly once in the
 * translation, opened and closed, never nested, and no other marker is present. A translation that is not valid is never applied or
 * stored: applying it would drop a link or a formatting tag of the page.
 *
 * @param string $original
 * @param mixed $value
 *
 * @return boolean
 */
if ( ! function_exists( 'gpt_inline_markers_valid' ) ) {
	function gpt_inline_markers_valid($original, $value) {
		if (!is_string($original) || !is_string($value)) {
			return true;
		}
		$expected = array();
		if (preg_match_all('~\[\[(\d+)\]\]~', $original, $found)) {
			$expected = array_map('intval', $found[1]);
		}
		sort($expected);
		$opened = array();
		$stripped = preg_replace_callback('~\[\[(\d+)\]\]((?:(?!\[\[/?\d+\]\]).)*)\[\[/\1\]\]~su', function ($matches) use (&$opened) {
			$opened[] = (int) $matches[1];
			return $matches[2];
		}, $value);
		if ($stripped === null || preg_match('~\[\[/?\d+\]\]~', $stripped)) {
			return false;
		}
		sort($opened);

		return $opened === $expected;
	}
}

/**
 * Translations of the placeholders mode, before they are stored: the entries with markers that are not valid are removed and the
 * edges of the others are repaired. A list without markers is returned as it is.
 *
 * @param string $rawJson
 *
 * @return string
 */
if ( ! function_exists( 'gpt_inline_prepare_translations_json' ) ) {
	function gpt_inline_prepare_translations_json($rawJson) {
		if (!is_string($rawJson) || strpos($rawJson, '[[') === false) {
			return $rawJson;
		}
		$translations = json_decode($rawJson, true);
		if (!is_array($translations)) {
			return $rawJson;
		}
		foreach ($translations as $original => $translation) {
			if (strpos((string) $original, '[[') === false && (!is_string($translation) || strpos($translation, '[[') === false)) {
				continue;
			}
			if (!gpt_inline_markers_valid((string) $original, $translation)) {
				unset($translations[$original]);
			}
		}
		$translations = gpt_fix_translations_edges($translations);

		return json_encode($translations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}
}

/**
 * Placeholders mode: convert the markers of a translated text segment back to the tokens of the tags, see localizeInlineTokens().
 * The markers have already been checked with areInlineMarkersValid(), so every marker has its token.
 *
 * @param string $text
 * @param array $localMap Marker number => token number
 *
 * @return string
 */
if ( ! function_exists( 'gpt_inline_globalize_markers' ) ) {
	function gpt_inline_globalize_markers($text, array $localMap) {
		if (!$localMap) {
			return $text;
		}
		$result = preg_replace_callback('~\[\[(/?)(\d+)\]\]~', function ($matches) use ($localMap) {
			$number = (int) $matches[2];
			if (!isset($localMap[$number])) {
				return '';
			}
			return ($matches[1] === '/' ? "\xEE\x80\x82" : "\xEE\x80\x80") . $localMap[$number] . "\xEE\x80\x81";
		}, $text);

		return $result === null ? $text : $result;
	}
}

/**
 * Repair what the translation engines often drop at the edges of a translation, comparing it with its original
 * text (same rules of gptInlinePlaceholders.fixEdges() on the client side):
 * - the space at the start or at the end INSIDE a marker ("like[[1]] Farewell" => "come[[1]] Addio");
 * - the punctuation right after a closing marker ("[[/1]]. It" => "[[/1]]. È"), when the marker is followed
 *   directly by a word, or by a space and a capital letter after a period, ! or ?;
 * - the punctuation at the start of a text followed by a space (". It's" => ". È"), when the translation starts
 *   with a letter or a digit;
 * - the punctuation at the end of a text ("Read more:"), when the translation ends with a letter or a digit.
 *
 * @param string $original
 * @param mixed $value
 *
 * @return mixed
 */
if ( ! function_exists( 'gpt_fix_translation_edges' ) ) {
	function gpt_fix_translation_edges($original, $value) {
		if (!is_string($original) || !is_string($value) || $value === '' || $original === $value || strpos($original, '[[') === false) {
			return $value;
		}
		if (preg_match_all('~\[\[(\d+)\]\](.*?)\[\[/\1\]\]~su', $original, $markers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			foreach ($markers as $marker) {
				$open = '[[' . $marker[1][0] . ']]';
				$close = '[[/' . $marker[1][0] . ']]';
				$inner = $marker[2][0];
				$afterMarker = substr($original, $marker[0][1] + strlen($marker[0][0]));
				if (preg_match('~^\s~u', $inner) && ($at = strpos($value, $open)) !== false) {
					$after = substr($value, $at + strlen($open), 1);
					$before = $at > 0 ? substr($value, $at - 1, 1) : '';
					if ($after !== '' && !ctype_space($after) && $before !== '' && !ctype_space($before)) {
						$value = substr($value, 0, $at + strlen($open)) . ' ' . substr($value, $at + strlen($open));
					}
				}
				if (preg_match('~^([.,;:!?\x{2026}]+)(\s+)~u', $afterMarker, $punctuation) && ($at = strpos($value, $close)) !== false) {
					$rest = substr($value, $at + strlen($close));
					if (preg_match('~^[\p{L}\p{N}]~u', $rest) || (preg_match('~[.!?\x{2026}]~u', $punctuation[1]) && preg_match('~^\s+\p{Lu}~u', $rest))) {
						$value = substr($value, 0, $at + strlen($close)) . $punctuation[1] . ' ' . ltrim($rest);
					}
				}
				if (preg_match('~\s$~u', $inner) && ($at = strpos($value, $close)) !== false) {
					$prev = $at > 0 ? substr($value, $at - 1, 1) : '';
					$next = substr($value, $at + strlen($close), 1);
					if ($prev !== '' && !ctype_space($prev) && $next !== '' && !ctype_space($next)) {
						$value = substr($value, 0, $at) . ' ' . substr($value, $at);
					}
				}
			}
		}
		$plainOriginal = preg_replace('~\[\[/?\d+\]\]~', '', $original);
		$plainValue = preg_replace('~\[\[/?\d+\]\]~', '', $value);
		if (preg_match('~^(\s*)([.,;:!?\x{2026})\]}\x{00bb}]+)(\s+)~u', $plainOriginal, $lead) && preg_match('~^\s*[\p{L}\p{N}]~u', $plainValue)) {
			preg_match('~^\s*~u', $value, $ws);
			$value = $ws[0] . $lead[2] . ' ' . substr($value, strlen($ws[0]));
		}
		if (preg_match('~([^\s.,;:!?\x{2026}(\[{\x{00ab}])([.,;:!?\x{2026}]+|\s[(\[{\x{00ab}]+)(\s*)$~u', $plainOriginal, $trail) && preg_match('~[\p{L}\p{N}]\s*$~u', $plainValue)) {
			preg_match('~\s*$~u', $value, $tws);
			$value = substr($value, 0, strlen($value) - strlen($tws[0])) . $trail[2] . $tws[0];
		}

		return $value;
	}
}

/**
 * fixTranslationEdges() on every translation of a list (original text => translation)
 *
 * @param mixed $translations
 *
 * @return mixed
 */
if ( ! function_exists( 'gpt_fix_translations_edges' ) ) {
	function gpt_fix_translations_edges($translations) {
		if (!is_array($translations)) {
			return $translations;
		}
		foreach ($translations as $original => $translation) {
			$translations[$original] = gpt_fix_translation_edges((string) $original, $translation);
		}

		return $translations;
	}
}

/**
 * Placeholders mode: replace the inline formatting elements of the HTML with tokens that are plain text,
 * so that the sentence becomes a single text segment, storing the original tags to restore them later.
 * Same rules of the client side: a tag of the list, containing only text (no nested tags), not empty,
 * without the nogptranslate class. Single pass, so an element containing a tokenized one is not tokenized.
 * Tokens: U+E000 n U+E001 (opening tag n) and U+E002 n U+E001 (closing tag n), UTF-8 private use characters.
 *
 * @param string $html
 * @param array $tags
 * @param array $store Original tags, by token number
 *
 * @return string
 */
if ( ! function_exists( 'gpt_inline_tokenize_tags' ) ) {
	function gpt_inline_tokenize_tags($html, array $tags, array &$store) {
		$tags = array_values(array_filter(array_map(function ($tag) {
			return strtolower(trim($tag));
		}, $tags), 'strlen'));
		if (!$tags) {
			return $html;
		}

		$alternation = implode('|', array_map(function ($tag) {
			return preg_quote($tag, '~');
		}, $tags));
		// A tag containing only text, or containing only another tag of the list containing only text (e.g.
		// <a href="..."><strong>text</strong></a>): the marker wraps both, only the text is translated
		$result = preg_replace_callback('~<(' . $alternation . ')(\s[^>]*)?>(?:<(' . $alternation . ')(\s[^>]*)?>([^<]*)</\3\s*>|([^<]*))</\1\s*>~i', function ($matches) use (&$store) {
			$nested = isset($matches[3]) && $matches[3] !== '';
			$text = $nested ? $matches[5] : (isset($matches[6]) ? $matches[6] : '');
			// Empty elements (e.g. icon fonts <i class="fa ..."></i>) are kept as they are
			if (trim(str_replace(['&nbsp;', "\xc2\xa0"], '', $text)) === '') {
				return $matches[0];
			}
			foreach (array(2, 4) as $attributesGroup) {
				if (!empty($matches[$attributesGroup]) && preg_match('~\bclass\s*=\s*(["\'])[^"\']*\bnogptranslate\b~i', $matches[$attributesGroup])) {
					return $matches[0];
				}
			}
			$number = count($store);
			$store[$number] = [
				'open' => '<' . $matches[1] . (isset($matches[2]) ? $matches[2] : '') . '>' . ($nested ? '<' . $matches[3] . $matches[4] . '>' : ''),
				'close' => ($nested ? '</' . $matches[3] . '>' : '') . '</' . $matches[1] . '>'
			];
			return "\xEE\x80\x80" . $number . "\xEE\x80\x81" . $text . "\xEE\x80\x82" . $number . "\xEE\x80\x81";
		}, $html);

		return $result === null ? $html : $result;
	}
}

/**
 * Placeholders mode: convert the tokens of a text segment to the markers numbered from 1 in the segment,
 * as the client side builds the translation keys: "Read the [[1]]full guide[[/1]] first"
 *
 * @param string $text
 * @param array $localMap Marker number => token number
 *
 * @return string
 */
if ( ! function_exists( 'gpt_inline_localize_tokens' ) ) {
	function gpt_inline_localize_tokens($text, array &$localMap) {
		$localMap = [];
		if (strpos($text, "\xEE\x80") === false) {
			return $text;
		}

		$result = preg_replace_callback('~\xEE\x80\x80(\d+)\xEE\x80\x81|\xEE\x80\x82(\d+)\xEE\x80\x81~', function ($matches) use (&$localMap) {
			if (isset($matches[2]) && $matches[2] !== '') {
				$number = array_search((int) $matches[2], $localMap, true);
				return '[[/' . ($number === false ? 0 : $number) . ']]';
			}
			$number = count($localMap) + 1;
			$localMap[$number] = (int) $matches[1];
			return '[[' . $number . ']]';
		}, $text);

		return $result === null ? $text : $result;
	}
}

/**
 * Placeholders mode: restore the original tags in place of the tokens
 *
 * @param string $html
 * @param array $store Original tags, by token number
 *
 * @return string
 */
if ( ! function_exists( 'gpt_inline_restore_tokens' ) ) {
	function gpt_inline_restore_tokens($html, array $store) {
		if (!$store) {
			return $html;
		}

		$result = preg_replace_callback('~\xEE\x80\x80(\d+)\xEE\x80\x81|\xEE\x80\x82(\d+)\xEE\x80\x81~', function ($matches) use ($store) {
			if (isset($matches[2]) && $matches[2] !== '') {
				return isset($store[(int) $matches[2]]) ? $store[(int) $matches[2]]['close'] : '';
			}
			return isset($store[(int) $matches[1]]) ? $store[(int) $matches[1]]['open'] : '';
		}, $html);

		return $result === null ? $html : $result;
	}
}

/**
 * Placeholders mode: normalized form of a text with markers, to find its translation as a whole
 * (same normalization of the client side keys: collapsed whitespace, trimmed)
 *
 * @param string $text
 * @param boolean $caseInsensitive
 *
 * @return string
 */
if ( ! function_exists( 'gpt_inline_normalize_key' ) ) {
	function gpt_inline_normalize_key($text, $caseInsensitive, $matchQuotes = true) {
		// The client side keys come from textContent: HTML entities decoded (&rsquo; &ndash; &quot; &#39;...)
		$text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = trim(preg_replace('~(?:\s|\xC2\xA0)+~', ' ', $text));
		if ($matchQuotes) {
			$text = str_replace('"', "'", $text);
		}
		return $caseInsensitive ? gpt_inline_lower($text) : $text;
	}
}

/**
 * URL to store as page link or as translated alias (rotta REST di salvataggio). The parameters that never identify a page (campaign, click and
 * referral tracking, cache busting: same rules of gpt_is_ignored_query_param() of the server side translations, plus the names set in the
 * "Ignored query string parameters" option) are removed, the other parameters are kept. A page link keeps the fragment unless the "Ignored URL
 * fragments" option ignores it; a translated alias never has the fragment, and with "Ignore query string" it has no query string at all.
 *
 * @param string $url
 * @param boolean $isAlias
 *
 * @return string
 */
if ( ! function_exists( 'gpt_clean_url_to_store' ) ) {
	function gpt_clean_url_to_store( $url, $isAlias ) {
		$url = (string) $url;
		if ( $url === '' ) {
			return $url;
		}
		$options = (array) get_option( 'gptranslate_options', array() );
		$names = array( 'highlight', 'gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'fbclid', 'yclid', 'ttclid', 'twclid', 'igshid',
				'li_fat_id', 'mc_cid', 'mc_eid', '_ga', '_gl', '_hsenc', '_hsmi', 'srsltid', 'gad_source', 'gad_campaignid' );
		$prefixes = array( 'utm_', 'fb_', 'x-wblr-', '__cf_chl_' );
		foreach ( explode( ',', strtolower( (string) ( isset( $options['ignored_query_params'] ) ? $options['ignored_query_params'] : '' ) ) ) as $configured ) {
			$configured = trim( $configured );
			if ( $configured === '' ) {
				continue;
			}
			if ( substr( $configured, -1 ) === '*' ) {
				if ( strlen( $configured ) > 1 ) {
					$prefixes[] = substr( $configured, 0, -1 );
				}
			} else {
				$names[] = $configured;
			}
		}
		$fragment = '';
		$hashPos = strpos( $url, '#' );
		if ( $hashPos !== false ) {
			$fragment = substr( $url, $hashPos );
			$url = substr( $url, 0, $hashPos );
		}
		$queryPos = strpos( $url, '?' );
		if ( $queryPos !== false ) {
			$base = substr( $url, 0, $queryPos );
			$kept = array();
			foreach ( explode( '&', substr( $url, $queryPos + 1 ) ) as $pair ) {
				$name = strtolower( preg_replace( '~\[.*$~', '', urldecode( (string) strtok( $pair, '=' ) ) ) );
				$ignored = in_array( $name, $names, true );
				foreach ( $prefixes as $prefix ) {
					if ( $ignored ) {
						break;
					}
					$ignored = strpos( $name, $prefix ) === 0;
				}
				if ( $pair !== '' && ! $ignored ) {
					$kept[] = $pair;
				}
			}
			$url = $base . ( $kept ? '?' . implode( '&', $kept ) : '' );
		}
		if ( $isAlias ) {
			if ( ! empty( $options['ignore_querystring'] ) && ( $queryPos = strpos( $url, '?' ) ) !== false ) {
				$url = substr( $url, 0, $queryPos );
			}
			return $url;
		}
		if ( $fragment !== '' ) {
			$ignoredFragments = array_filter( array_map( 'trim', explode( ',', strtolower( (string) ( isset( $options['ignored_url_fragments'] ) ? $options['ignored_url_fragments'] : '' ) ) ) ), 'strlen' );
			$fragmentName = strtolower( urldecode( substr( $fragment, 1 ) ) );
			foreach ( $ignoredFragments as $ignoredFragment ) {
				if ( $ignoredFragment === '*' || $ignoredFragment === $fragmentName || ( substr( $ignoredFragment, -1 ) === '*' && strpos( $fragmentName, substr( $ignoredFragment, 0, -1 ) ) === 0 ) ) {
					$fragment = '';
					break;
				}
			}
		}

		return $url . $fragment;
	}
}

/**
 * Normalize WP URL
 * @param string $url
 * @return string
 */
function gpt_trailingslashit_url($url) {
	$parsed = wp_parse_url($url);
	if (empty($parsed['path'])) {
		$parsed['path'] = '/';
	} else {
		$parsed['path'] = trailingslashit(untrailingslashit($parsed['path']));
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

/**
 * Build a best-effort language-prefixed URL for a page that has no translated
 * URL alias yet (e.g. "Rewrite URL alias for translated pages" is disabled).
 * Used only by the sitemap when "sitemap_include_untranslated_alias" is enabled.
 *
 * @param string $pagelink The original-language page URL/path stored in the DB.
 * @param string $languagetranslated The target language code.
 * @param array $settings Plugin options.
 * @return string
 */
function gpt_build_fallback_translated_url($pagelink, $languagetranslated, $settings) {
	// Resolve a custom URL prefix for this language, if configured (e.g. uk:ua)
	$langSegment = $languagetranslated;
	$customPrefixSegments = [];
	foreach (explode(',', $settings['custom_url_prefixes'] ?? '') as $mapping) {
		$parts = explode(':', trim($mapping));
		if (count($parts) === 2) {
			if (strtolower(trim($parts[0])) === strtolower($languagetranslated)) {
				$langSegment = trim($parts[1]);
			}
			if (trim($parts[1]) !== '') {
				$customPrefixSegments[] = strtolower(trim($parts[1]));
			}
		}
	}

	$parsed = wp_parse_url($pagelink);
	$path = isset($parsed['path']) ? $parsed['path'] : $pagelink;
	$query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
	$path = '/' . ltrim($path, '/');

	$homePath = '';
	if (!empty($settings['subfolder_installation'])) {
		$homePath = wp_parse_url(home_url(), PHP_URL_PATH);
		$homePath = $homePath ? '/' . trim($homePath, '/') : '';
		if ($homePath && strpos($path, $homePath) === 0) {
			$path = substr($path, strlen($homePath));
		}
	}

	// $pagelink is the CURRENT browser URL, which already carries a language prefix
	// (e.g. /it/...) whenever URL-based language switching is active - even without
	// alias rewriting, which only concerns the content slug, not this prefix. So the
	// existing prefix must be REPLACED, not blindly prepended, or it doubles up into
	// e.g. /it/it/. Recognize it the same way the client-side JS does: any enabled
	// target language, the source language, or a configured custom prefix segment.
	$knownLanguageCodes = array_unique(array_filter(array_merge(
		gptranslate_get_available_languages(),
		[ strtolower($settings['language'] ?? '') ],
		$customPrefixSegments
	)));

	$pathParts = explode('/', ltrim($path, '/'));
	if (isset($pathParts[0]) && in_array(strtolower($pathParts[0]), $knownLanguageCodes, true)) {
		$pathParts[0] = $langSegment;
	} else {
		array_unshift($pathParts, $langSegment);
	}
	$newPath = '/' . implode('/', $pathParts);

	return home_url($newPath . $query);
}

/**
 * Build the canonical original-language URL for a translated page, for inclusion
 * in the unfiltered ("all languages") sitemap alongside its translations.
 * With "Omit prefix for original language" enabled, any language prefix already
 * present in $pagelink is stripped instead of replaced, since the original
 * language is never served under a prefix in that mode.
 */
function gpt_build_original_language_url($pagelink, $settings) {
	$sourceLanguage = strtolower($settings['language'] ?? 'en');

	if (empty($settings['omit_prefix_original_language'])) {
		return gpt_build_fallback_translated_url($pagelink, $sourceLanguage, $settings);
	}

	$parsed = wp_parse_url($pagelink);
	$path = isset($parsed['path']) ? $parsed['path'] : $pagelink;
	$query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
	$path = '/' . ltrim($path, '/');

	$homePath = '';
	if (!empty($settings['subfolder_installation'])) {
		$homePath = wp_parse_url(home_url(), PHP_URL_PATH);
		$homePath = $homePath ? '/' . trim($homePath, '/') : '';
		if ($homePath && strpos($path, $homePath) === 0) {
			$path = substr($path, strlen($homePath));
		}
	}

	$customPrefixSegments = [];
	foreach (explode(',', $settings['custom_url_prefixes'] ?? '') as $mapping) {
		$parts = explode(':', trim($mapping));
		if (count($parts) === 2 && trim($parts[1]) !== '') {
			$customPrefixSegments[] = strtolower(trim($parts[1]));
		}
	}
	$knownLanguageCodes = array_unique(array_filter(array_merge(
		gptranslate_get_available_languages(),
		[ $sourceLanguage ],
		$customPrefixSegments
	)));

	$pathParts = explode('/', ltrim($path, '/'));
	if (isset($pathParts[0]) && in_array(strtolower($pathParts[0]), $knownLanguageCodes, true)) {
		array_shift($pathParts);
	}
	$newPath = '/' . implode('/', $pathParts);

	return home_url($newPath . $query);
}

/**
 * Callback per GET/STORE translations via REST.
 * Frontend API
 *
 * @param WP_REST_Request $request
 * @return WP_REST_Response
 */
function gpt_handle_request( WP_REST_Request $request ) {
	global $wpdb;
	
	$table = $wpdb->prefix . 'gptranslate';
	
	$params = $request->get_json_params();
	
	if(!$params) {
		$params = $request->get_body_params();
	}
	
	// Sanitize input params
	$task               = sanitize_text_field( $params['task']                ?? '' );
	$pageLink           = esc_url_raw( $params['pagelink']            ?? '' );
	$translatedAlias    = esc_url_raw( $params['translated_alias']    ?? '' );
	// Parameters that never identify a page (tracking...) and the fragment are not part of the stored URLs
	$pageLink           = gpt_clean_url_to_store( $pageLink, false );
	$translatedAlias    = gpt_clean_url_to_store( $translatedAlias, true );
	$languageOriginal   = sanitize_text_field( $params['language_original']   ?? '' );
	$languageTranslated = sanitize_text_field( $params['language_translated'] ?? '' );
	$translationEngine  = sanitize_text_field( $params['translation_engine']  ?? '' );
	$retriggerTranslation = (int) sanitize_text_field( $params['retrigger']  ?? false );
	$isIncremental      = (int) sanitize_text_field( $params['incremental']  ?? 0 );

	$now = current_time( 'mysql' );

	$response = [ 'result' => false ];
		
	if ( $task === 'storetranslations' ) {
		// Ensure there is not a mismatching insert with the same languages
		if($languageOriginal == $languageTranslated) {
			$response['result'] = true;
			return rest_ensure_response( $response );
		}
		
		// Fetch raw param (could be array or JSON string)
		$rawFull = $params['translations']     ?? '[]';
		$rawAlt  = $params['alt_translations'] ?? '[]';
		
		// If it’s already a string (JSON), use it directly.
		// If it’s an array (unlikely with FormData), JSON encode it.
		if ( is_string( $rawFull ) && json_decode( $rawFull ) !== null ) {
			$fullTranslations = $rawFull;
		} else {
			$fullTranslations = wp_json_encode( (array) $rawFull );
		}

		if ( is_string( $rawAlt ) && json_decode( $rawAlt ) !== null ) {
			$altTranslations = $rawAlt;
		} else {
			$altTranslations = wp_json_encode( (array) $rawAlt );
		}

		// Strip HTML tags from translation values before storing to prevent stored XSS
		// Entries with a blank key (only whitespace, nbsp, zero-width) are dropped: they would match everywhere in the page
		$_decodedFull = json_decode( $fullTranslations, true );
		if ( is_array( $_decodedFull ) ) {
			$fullTranslations = wp_json_encode( array_map( 'gpt_clean_translation_value', gpt_remove_blank_translation_keys( $_decodedFull ) ) );
		}
		$_decodedAlt = json_decode( $altTranslations, true );
		if ( is_array( $_decodedAlt ) ) {
			$altTranslations = wp_json_encode( array_map( 'gpt_clean_translation_value', gpt_remove_blank_translation_keys( $_decodedAlt ) ) );
		}
		unset( $_decodedFull, $_decodedAlt );
		// Placeholders mode: translations with invalid markers are never stored, the edges of the others are repaired
		if ( gpt_inline_placeholders_mode( (array) get_option( 'gptranslate_options', array() ) ) ) {
			$fullTranslations = gpt_inline_prepare_translations_json( $fullTranslations );
		}

		// If the translation service failed, timed out or was rate-limited, the client can end up
		// calling storetranslations with an effectively empty payload. Saving that as a real record
		// would permanently mark the page as "already translated" (an empty row still matches on
		// gettranslations), so it would never be retried again. Detect this and skip the write,
		// leaving the page untranslated so a future visit/crawl attempts it again.
		$decodedFullForEmptyCheck = json_decode( $fullTranslations, true );
		$isEmptyTranslationsPayload = empty( $decodedFullForEmptyCheck ) || ! is_array( $decodedFullForEmptyCheck );

		// Check if record already exists
		$existing = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT id FROM {$table}" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic query built with placeholders, safely prepared
			"\n WHERE (pagelink = %s OR pagelink = %s)" .
			"\n AND languageoriginal = %s" .
			"\n AND languagetranslated = %s",
			rtrim($pageLink, '/'), rtrim($pageLink, '/') . '/', $languageOriginal, $languageTranslated
		) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic query built with placeholders, safely prepared
		
		$existing_id = $existing ? (int)$existing : null;
		$opts = get_option('gptranslate_options', []);
		
		// Only if it is a retrigger then ignore the db processing
		if($retriggerTranslation !== 1) {
			if ( $existing_id ) {
				if ( $isIncremental ) {
					// Incremental update: ALWAYS merge only new/modified translations (safe - never touch alt_translations or translated_alias)
					$existing_record = $wpdb->get_row( $wpdb->prepare(
						"SELECT translations FROM {$table}" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						" WHERE id = %d",
						(int) $existing_id
					), ARRAY_A );

					if ( $existing_record ) {
						// Merge translations: respect lock_translations setting
						$existing_trans = json_decode( $existing_record['translations'], true ) ?: [];
						$new_trans = json_decode( $fullTranslations, true ) ?: [];

						// If lock_translations enabled: preserve existing (even more conservative on incremental)
						// If lock_translations disabled: allow updates to existing translations
						// IMPORTANT: array_replace, never array_merge. json_decode turns a numeric-looking
						// key such as "1" into the integer key 1, and array_merge RENUMBERS integer keys:
						// the entry is detached from its text and a new one is appended on every merge, so
						// the record grows by one junk row per page view until the page times out.
						if ( !empty($opts['lock_translations']) ) {
							$merged_trans = array_replace( $new_trans, $existing_trans );  // existing wins
						} else {
							$merged_trans = array_replace( $existing_trans, $new_trans );  // new wins (updates)
						}

						$update_data = [
							'translations'     => wp_json_encode( $merged_trans ),
							'translate_date'   => $now,
							'translation_engine' => $translationEngine,
							// Never touch alt_translations or translated_alias on incremental updates
						];

						$updated = $wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
								$table,
								$update_data,
								[ 'id' => (int) $existing_id ],
								[ '%s', '%s', '%s' ],
								[ '%d' ]
								);
						$response['result'] = ( $updated !== false );
					} else {
						$response['result'] = false;
					}
				} elseif ( $isEmptyTranslationsPayload ) {
					// Full (non-incremental) update with an empty payload: never overwrite existing,
					// possibly good, translations with nothing - leave the record untouched.
					$response['result'] = false;
				} else {
					// Full (non-incremental) update: protected by lock_translations setting
					if ( !empty($opts['lock_translations']) ) {
						// lock_translations enabled: skip full UPDATE
						$response['result'] = false;
					} else {
						// lock_translations disabled: overwrite everything (2.29 behavior)
						$updated = $wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
								$table,
								[
									'translations'     => $fullTranslations,
									'alt_translations' => $altTranslations,
									'translated_alias' => $translatedAlias,
									'translate_date'   => $now,
									'translation_engine' => $translationEngine,
								],
								[ 'id' => (int) $existing_id ],
								[ '%s', '%s', '%s', '%s', '%s' ],
								[ '%d' ]
								);
						$response['result'] = ( $updated !== false );
					}
				}
			} elseif ( $isEmptyTranslationsPayload ) {
				// INSERT with an empty payload (translation failed/timed out/rate-limited): don't
				// create a record at all, so the page stays untranslated and gets retried later
				// instead of being permanently "stuck" on an empty translation.
				$response['result'] = false;
			} else {
				// INSERT
				$insert_data = [
					'pagelink'           => $pageLink,
					'translations'       => $fullTranslations,
					'alt_translations'   => $altTranslations,
					'translated_alias'   => $translatedAlias,
					'languageoriginal'   => $languageOriginal,
					'languagetranslated' => $languageTranslated,
					'published'          => 1,
					'translate_date'     => $now,
					'translation_engine' => $translationEngine,
				];

				$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$table,
						$insert_data,
						[ '%s','%s','%s','%s','%s','%s','%d','%s','%s' ]
					);
				$response['result'] = ( $inserted !== false );

				// New translation with a translated alias: the page in this language at its original URL (e.g. /fr/page/) may be stored by
				// LiteSpeed Cache from before, so that it keeps being served instead of redirecting to the translated alias: purge it
				if ( $inserted !== false && $retriggerTranslation !== 1 ) {
					gpt_purge_litespeed_original_url( $pageLink, $translatedAlias, $opts );
				}
			}
		} else {
			$response['result'] = true;
		}
	} elseif ($task === 'gettoken') {
		// Fresh nonce for storetranslations: the one printed in the page is wrong when the page is served by a page cache (LiteSpeed...)
		// for longer than the life of the nonce. Used with the "Page cache compatibility" option, never cached
		$response['result'] = true;
		$response['token']  = wp_create_nonce( 'wp_rest' );
		nocache_headers();
	} elseif ($task === 'gettranslations') {
		$opts = get_option('gptranslate_options', []);
		if (!empty($opts['realtime_translations']) || $retriggerTranslation === 1) {
			$response['result'] = false;
		} else {
			// Prepare decoded version for URL matching
			$pageLinkDecoded = urldecode($pageLink);
			
			if ($opts['rewrite_language_url'] == 1 && $opts['rewrite_language_alias'] == 1) {
				// Check 8 variants (with/without slash + encoded/decoded)
				$row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						"SELECT translations, alt_translations, translated_alias, pagelink FROM {$table}" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic query built with placeholders, safely prepared
						"\n WHERE (pagelink = %s OR pagelink = %s OR pagelink = %s OR pagelink = %s OR translated_alias = %s OR translated_alias = %s OR translated_alias = %s OR translated_alias = %s)" .
						"\n AND languageoriginal = %s" .
						"\n AND languagetranslated = %s" .
						"\n AND published = 1",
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
				$row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						"SELECT translations, alt_translations, translated_alias, pagelink FROM {$table}" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic query built with placeholders, safely prepared
						"\n WHERE (pagelink = %s OR pagelink = %s OR pagelink = %s OR pagelink = %s)" .
						"\n AND languageoriginal = %s" .
						"\n AND languagetranslated = %s" .
						"\n AND published = 1",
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
	} elseif ($task == 'getaliastranslation') {
		// Always perform a new realtime translation if the option is enabled
		try {
			$row = $wpdb->get_row( $wpdb->prepare(
					"SELECT translated_alias FROM {$table}" .
	                "\n WHERE (pagelink = %s OR pagelink = %s)" .
	                "\n AND languageoriginal = %s" .
	                "\n AND languagetranslated = %s" .
	                "\n AND published = 1",
	                rtrim($pageLink, '/'), rtrim($pageLink, '/') . '/', $languageOriginal, $languageTranslated
			), ARRAY_A );
			
			if ( $row ) {
				$response['result'] = true;
				$response['translated_alias'] = $row['translated_alias'] ?? '';
			} else {
				$response['result'] = false;
			}
		} catch ( Exception $e ) {
			$response['result'] = false;
			$response['exception'] = $e->getMessage();
		}
	} elseif ( $task === 'syncTranslation' ) {
		$original          = wp_unslash( $params['original'] ?? '' );
		$translated        = wp_unslash( $params['translated'] ?? '' );
		$languageTranslated = sanitize_text_field( $params['language_translated'] ?? '' );
		$requestedType     = sanitize_text_field( $params['translation_type'] ?? 'translations' );
		$translationType   = in_array( $requestedType, array( 'translations', 'alt_translations' ), true ) ? $requestedType : 'translations';
		
		// Recupera tutti i record nella lingua target
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				"SELECT id, {$translationType}, languagetranslated" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic query built with placeholders, safely prepared
				"\n FROM {$table}" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic query built with placeholders, safely prepared
         		"\n WHERE languagetranslated = %s",
         		$languageTranslated
		) );
		
		$updatedCount = 0;
		
		foreach ( $rows as $row ) {
			$currentTranslations = json_decode( $row->$translationType, true );

			// No array_key_exists gate: this also ADDS the pair to records that never had this
			// key, not just updates records that already had it - lets one Sync click propagate
			// a brand-new original/translation pair (e.g. a site-wide menu label) to every page,
			// instead of only correcting existing occurrences.
			if ( is_array( $currentTranslations ) ) {
				$currentTranslations[ $original ] = $translated;
				$jsonUpdated = wp_json_encode( $currentTranslations );
				
				$success = $wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$table,
						[ $translationType => $jsonUpdated, 'translate_date' => $now ],
						[ 'id' => $row->id ],
						[ '%s', '%s' ],
						[ '%d' ]
						);
				
				if ( $success !== false ) {
					$updatedCount++;
				}
			}
		}
		
		$response['result'] = $updatedCount > 0;
	} elseif ($task == 'gettranslatedaliases') {
		try {
			if ($languageTranslated) {
				$rows = $wpdb->get_results(
						$wpdb->prepare(
								"SELECT pagelink, translated_alias
			                     FROM {$table}
			                     WHERE languagetranslated = %s
			                     AND published = 1",
			                     $languageTranslated
							),
						ARRAY_A
						);
			} elseif ($languageOriginal) {
				$rows = $wpdb->get_results(
						$wpdb->prepare(
								"SELECT translated_alias AS pagelink, pagelink AS translated_alias
			                     FROM {$table}
			                     WHERE languageoriginal = %s
			                     AND published = 1",
			                     $languageOriginal
							),
						ARRAY_A
						);
			} else {
				$response['result'] = false;
				echo wp_json_encode($response);
				exit;
			}
			
			if ($rows) {
				$encodedResult = [];
				
				foreach ($rows as $row) {
					
					// Normalizza WordPress-style (CON trailing slash)
					$pagelink = gpt_trailingslashit_url($row['pagelink']);
					$translatedAlias = !empty($row['translated_alias']) ? gpt_trailingslashit_url($row['translated_alias']) : '';
					
					// Encode pagelink (solo path)
					$parsedUrl = wp_parse_url($pagelink);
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
					
					// Encode translated alias
					$encodedAlias = $translatedAlias;
					if (!empty($translatedAlias)) {
						$parsedAlias = wp_parse_url($translatedAlias);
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
					$encodedPagelinkHost = wp_parse_url($encodedPagelink, PHP_URL_HOST);
					$encodedAliasHost = !empty($encodedAlias) ? wp_parse_url($encodedAlias, PHP_URL_HOST) : null;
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
	} elseif ( $task === 'deepseektranslations' ) {
		try {
			// Read raw JSON payload sent from JS
			$rawInput = file_get_contents( 'php://input' );
			$requestData = json_decode( $rawInput, true );
			
			if ( ! $requestData || empty( $requestData['messages'] ) ) {
				throw new Exception( 'Invalid DeepSeek request payload' );
			}
			
			// Get plugin options
			$opts = get_option( 'gptranslate_options', [] );
			
			$deepseekApiKey = $opts['chatgpt_apikey'] ?? '';
			$deepseekModel  = $opts['chatgpt_model']  ?? 'deepseek-chat';
			
			if ( empty( $deepseekApiKey ) ) {
				throw new Exception( 'DeepSeek API key not configured' );
			}
			
			// Fixed DeepSeek parameters (server controlled)
			$payload = [
					'model'       => $deepseekModel,
					'messages'    => $requestData['messages'],
					'max_tokens'  => 4096,
					'temperature' => 0.5,
			];
			
			// Call DeepSeek API
			$ch = curl_init( 'https://api.deepseek.com/v1/chat/completions' );
			curl_setopt_array( $ch, [
					CURLOPT_POST           => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER     => [
							'Content-Type: application/json',
							'Authorization: Bearer ' . $deepseekApiKey,
					],
					CURLOPT_POSTFIELDS     => wp_json_encode( $payload ),
					CURLOPT_TIMEOUT        => 60,
			] );
			
			$apiResponse = curl_exec( $ch );
			
			if ( $apiResponse === false ) {
				throw new Exception( 'DeepSeek cURL error: ' . curl_error( $ch ) );
			}
			
			$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			
			if ( $httpCode >= 400 ) {
				throw new Exception( 'DeepSeek API HTTP error: ' . $httpCode );
			}
			
			// IMPORTANT:
			// Return DeepSeek response EXACTLY as the API returns it
			header( 'Content-Type: application/json; charset=utf-8' );
			echo $apiResponse;
			exit;
			
		} catch ( Exception $e ) {
			// FALLBACK SAFE RESPONSE (OpenAI-compatible)
			header('Content-Type: application/json; charset=utf-8');
			echo wp_json_encode([
				'choices' => [[
					'finish_reason' => 'error',
					'message' => [
						'role'    => 'assistant',
						'content' => ''
					]
				]]
			]);
			exit;
		}
	} elseif ( $task === 'chatgpttranslations' ) {
		// Server-side proxy for ChatGPT - always used, keeps the
		// OpenAI API key on the server instead of exposing it to the browser, same approach
		// already used for DeepSeek/Grok/Gemini/Claude/DeepL/Google Cloud Translation below.
		try {
			// Read raw JSON payload sent from JS
			$rawInput = file_get_contents( 'php://input' );
			$requestData = json_decode( $rawInput, true );

			if ( ! $requestData || empty( $requestData['messages'] ) ) {
				throw new Exception( 'Invalid ChatGPT request payload' );
			}

			// Get plugin options
			$opts = get_option( 'gptranslate_options', [] );

			$chatgptApiKeyServer = $opts['chatgpt_apikey'] ?? '';
			$chatgptModelServer  = $opts['chatgpt_model']  ?? 'gpt-5.6-sol';

			if ( empty( $chatgptApiKeyServer ) ) {
				throw new Exception( 'ChatGPT API key not configured' );
			}

			// Same per-model token budget as the client-side request builder in
			// assets/js/gptranslate.js, so switching to server-side mode doesn't change
			// translation quality/limits - only where the request originates from.
			switch ( $chatgptModelServer ) {
				case 'gpt-3.5-turbo':
					$maxTokens = 3000;
					break;
				case 'gpt-4':
					$maxTokens = 7500;
					break;
				case 'gpt-4o':
					$maxTokens = 15000;
					break;
				case 'gpt-4o-mini':
					$maxTokens = 7500;
					break;
				case 'gpt-4.1':
					$maxTokens = 30000;
					break;
				case 'gpt-4.1-mini':
					$maxTokens = 15000;
					break;
				case 'gpt-5':
					$maxTokens = 30000;
					break;
				case 'gpt-5-mini':
					$maxTokens = 16000;
					break;
				case 'gpt-5-nano':
					$maxTokens = 16000;
					break;
				case 'gpt-5.6-sol':
				case 'gpt-5.6-terra':
				case 'gpt-5.6-luna':
					$maxTokens = 16000;
					break;
				default:
					// Valore di fallback
					$maxTokens = 3000;
			}

			// Match the major version number (gpt-5, gpt-5.5, gpt-6-astra, a future gpt-7, ...) -
			// same detection already used for the Test API Key request above.
			$gptMajorMatch = array();
			$isGpt5Plus = (preg_match('/^gpt-(\d+)/', $chatgptModelServer, $gptMajorMatch) === 1) && ((int) $gptMajorMatch[1] >= 5);
			$isGpt41 = (strpos($chatgptModelServer, 'gpt-4.1') === 0);
			$tokenParam = ($isGpt41 || $isGpt5Plus) ? 'max_completion_tokens' : 'max_tokens';

			$payload = [
					'model'     => $chatgptModelServer,
					'messages'  => $requestData['messages'],
					$tokenParam => $maxTokens,
			];

			if ( ! $isGpt41 && ! $isGpt5Plus ) {
				// Reasoning models (gpt-4.1+/gpt-5+) don't accept a custom temperature
				$payload['temperature'] = 0.5;
			}

			// Call OpenAI API
			$ch = curl_init( 'https://api.openai.com/v1/chat/completions' );
			curl_setopt_array( $ch, [
					CURLOPT_POST           => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER     => [
							'Content-Type: application/json',
							'Authorization: Bearer ' . $chatgptApiKeyServer,
					],
					CURLOPT_POSTFIELDS     => wp_json_encode( $payload ),
					CURLOPT_TIMEOUT        => 60,
			] );

			$apiResponse = curl_exec( $ch );

			if ( $apiResponse === false ) {
				throw new Exception( 'ChatGPT cURL error: ' . curl_error( $ch ) );
			}

			$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );

			if ( $httpCode >= 400 ) {
				throw new Exception( 'ChatGPT API HTTP error: ' . $httpCode );
			}

			// IMPORTANT:
			// Return the ChatGPT response EXACTLY as the API returns it
			header( 'Content-Type: application/json; charset=utf-8' );
			echo $apiResponse;
			exit;

		} catch ( Exception $e ) {
			// FALLBACK SAFE RESPONSE (OpenAI-compatible)
			header('Content-Type: application/json; charset=utf-8');
			echo wp_json_encode([
				'choices' => [[
					'finish_reason' => 'error',
					'message' => [
						'role'    => 'assistant',
						'content' => ''
					]
				]]
			]);
			exit;
		}
	} elseif ($task === 'deepltranslations') {
		try {
			// Use $params already parsed by WordPress REST API (php://input is consumed)
			if (empty ( $params ['texts'] )) {
				throw new Exception ( 'Invalid DeepL request payload' );
			}
			
			// Get plugin options
			$opts = get_option ( 'gptranslate_options', [ ] );
			
			$deeplApiKey = $opts ['chatgpt_apikey'] ?? '';
			
			if (empty ( $deeplApiKey )) {
				throw new Exception ( 'DeepL API key not configured' );
			}
			
			$sourceLanguage = sanitize_text_field ( $params ['source_lang'] ?? 'auto');
			$targetLanguage = sanitize_text_field ( $params ['target_lang'] ?? 'EN');

			// Map GPTranslate internal codes to DeepL API codes (zt = Traditional Chinese = ZH-HANT)
			$deeplLangMap = [ 'zt' => 'ZH-HANT', 'zh' => 'ZH' ];
			$deeplSourceLang = $deeplLangMap[ strtolower( $sourceLanguage ) ] ?? strtoupper( $sourceLanguage );
			$deeplTargetLang = $deeplLangMap[ strtolower( $targetLanguage ) ] ?? strtoupper( $targetLanguage );
			// DeepL does not accept ZH-HANT/ZH-HANS as source_lang; use ZH instead
			if ( in_array( $deeplSourceLang, [ 'ZH-HANT', 'ZH-HANS' ] ) ) {
				$deeplSourceLang = 'ZH';
			}

			// Build query string manually - DeepL requires repeated "text" params (not text[0], text[1])
			$queryParts = [ ];
			$queryParts [] = 'source_lang=' . urlencode ( $deeplSourceLang );
			$queryParts [] = 'target_lang=' . urlencode ( $deeplTargetLang );
			
			foreach ( $params ['texts'] as $text ) {
				$queryParts [] = 'text=' . urlencode ( $text );
			}
			
			$queryString = implode ( '&', $queryParts );
			
			// Call DeepL API - Auto-detect endpoint based on API key type
			// Free API keys end with ':fx', paid keys don't have this suffix
			$deeplEndpoint = (strpos ( $deeplApiKey, ':fx' ) !== false) ? 'https://api-free.deepl.com' : 'https://api.deepl.com';
			$ch = curl_init ( $deeplEndpoint . '/v2/translate' );
			curl_setopt_array ( $ch, [
					CURLOPT_POST => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER => [
							'Authorization: DeepL-Auth-Key ' . $deeplApiKey,
							'Content-Type: application/x-www-form-urlencoded'
					],
					CURLOPT_POSTFIELDS => $queryString,
					CURLOPT_TIMEOUT => 60
			] );
			
			$apiResponse = curl_exec ( $ch );
			
			if ($apiResponse === false) {
				throw new Exception ( 'DeepL cURL error: ' . curl_error ( $ch ) );
			}
			
			$httpCode = curl_getinfo ( $ch, CURLINFO_HTTP_CODE );
			
			if ($httpCode >= 400) {
				throw new Exception ( 'DeepL API HTTP error: ' . $httpCode . ' - ' . $apiResponse );
			}
			
			// Return DeepL response EXACTLY as the API returns it
			header ( 'Content-Type: application/json; charset=utf-8' );
			echo $apiResponse;
			exit ();
		} catch ( Exception $e ) {
			wp_send_json_error ( [
					'message' => $e->getMessage ()
			] );
		}
	} elseif ( $task === 'groktranslations' ) {
		// Server-side proxy for xAI Grok (CVE-2026-89278 fix), same OpenAI-compatible chat
		// completions shape as ChatGPT/DeepSeek above, so the key never reaches the browser.
		try {
			$rawInput = file_get_contents( 'php://input' );
			$requestData = json_decode( $rawInput, true );

			if ( ! $requestData || empty( $requestData['messages'] ) ) {
				throw new Exception( 'Invalid Grok request payload' );
			}

			$opts = get_option( 'gptranslate_options', [] );

			$grokApiKey = $opts['chatgpt_apikey'] ?? '';
			$grokModel  = $opts['chatgpt_model']  ?? 'grok-2';

			if ( empty( $grokApiKey ) ) {
				throw new Exception( 'Grok API key not configured' );
			}

			// max_tokens is forwarded from the client's own per-model computation (same switch
			// table used for gpt-*; grok-* isn't explicitly mapped there, so it was always 3000
			// in the pre-fix direct-call code - matched here via a 3000 fallback for parity).
			$grokMaxTokens = isset( $requestData['max_tokens'] ) ? (int) $requestData['max_tokens'] : 3000;

			$payload = [
					'model'       => $grokModel,
					'messages'    => $requestData['messages'],
					'max_tokens'  => $grokMaxTokens,
					'temperature' => 0.5,
			];

			$ch = curl_init( 'https://api.x.ai/v1/chat/completions' );
			curl_setopt_array( $ch, [
					CURLOPT_POST           => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER     => [
							'Content-Type: application/json',
							'Authorization: Bearer ' . $grokApiKey,
					],
					CURLOPT_POSTFIELDS     => wp_json_encode( $payload ),
					CURLOPT_TIMEOUT        => 60,
			] );

			$apiResponse = curl_exec( $ch );

			if ( $apiResponse === false ) {
				throw new Exception( 'Grok cURL error: ' . curl_error( $ch ) );
			}

			$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );

			if ( $httpCode >= 400 ) {
				throw new Exception( 'Grok API HTTP error: ' . $httpCode );
			}

			// Return the Grok response EXACTLY as the API returns it
			header( 'Content-Type: application/json; charset=utf-8' );
			echo $apiResponse;
			exit;

		} catch ( Exception $e ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( [
				'choices' => [ [
					'finish_reason' => 'error',
					'message' => [
						'role'    => 'assistant',
						'content' => ''
					]
				] ]
			] );
			exit;
		}
	} elseif ( $task === 'geministranslations' ) {
		// Server-side proxy for Gemini (CVE-2026-89278 fix). The response is returned exactly
		// as Gemini sends it, so the client's existing facade code
		// (aiResponse.candidates[0].content.parts[0].text) works unchanged whether the
		// response came via the old direct browser call or this proxy.
		try {
			$rawInput = file_get_contents( 'php://input' );
			$requestData = json_decode( $rawInput, true );

			if ( ! $requestData || empty( $requestData['contents'] ) ) {
				throw new Exception( 'Invalid Gemini request payload' );
			}

			$opts = get_option( 'gptranslate_options', [] );

			$geminiApiKey = $opts['chatgpt_apikey'] ?? '';
			$geminiModel  = $opts['chatgpt_model']  ?? 'gemini-1.5-flash';

			if ( empty( $geminiApiKey ) ) {
				throw new Exception( 'Gemini API key not configured' );
			}

			// Same preview/stable version selection already used client-side.
			$apiVersion = ( strpos( $geminiModel, '-preview' ) !== false ) ? 'v1beta' : 'v1';
			$geminiUrl  = 'https://generativelanguage.googleapis.com/' . $apiVersion . '/models/' . rawurlencode( $geminiModel ) . ':generateContent';

			$ch = curl_init( $geminiUrl );
			curl_setopt_array( $ch, [
					CURLOPT_POST           => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER     => [
							'Content-Type: application/json',
							'x-goog-api-key: ' . $geminiApiKey,
					],
					CURLOPT_POSTFIELDS     => wp_json_encode( [ 'contents' => $requestData['contents'] ] ),
					CURLOPT_TIMEOUT        => 60,
			] );

			$apiResponse = curl_exec( $ch );

			if ( $apiResponse === false ) {
				throw new Exception( 'Gemini cURL error: ' . curl_error( $ch ) );
			}

			$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );

			if ( $httpCode >= 400 ) {
				throw new Exception( 'Gemini API HTTP error: ' . $httpCode );
			}

			header( 'Content-Type: application/json; charset=utf-8' );
			echo $apiResponse;
			exit;

		} catch ( Exception $e ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( [ 'candidates' => [] ] );
			exit;
		}
	} elseif ( $task === 'claudetranslations' ) {
		// Server-side proxy for Claude (CVE-2026-89278 fix), keeps the Anthropic API key on
		// the server instead of the browser.
		try {
			$rawInput = file_get_contents( 'php://input' );
			$requestData = json_decode( $rawInput, true );

			if ( ! $requestData || empty( $requestData['messages'] ) ) {
				throw new Exception( 'Invalid Claude request payload' );
			}

			$opts = get_option( 'gptranslate_options', [] );

			$claudeApiKey = $opts['chatgpt_apikey'] ?? '';
			$claudeModel  = $opts['chatgpt_model']  ?? 'claude-3-5-sonnet-latest';

			if ( empty( $claudeApiKey ) ) {
				throw new Exception( 'Claude API key not configured' );
			}

			// Fallback token budget if the client didn't send one - kept in line with the
			// client's own Claude-specific floor (see gptranslate.js), not the generic
			// 3000 used for unmapped models, since Claude needs more headroom (see below).
			$maxTokens = isset( $requestData['max_tokens'] ) ? (int) $requestData['max_tokens'] : 8000;

			$payload = [
					'model'      => $claudeModel,
					'messages'   => $requestData['messages'],
					'max_tokens' => $maxTokens,
					// Extended thinking is enabled by default on some Claude models (e.g.
					// Claude Sonnet 5) even without opting in, and its tokens are spent from
					// the same max_tokens budget as the actual answer. For a structured JSON
					// translation task, thinking adds cost and truncation risk with no
					// benefit, so it's explicitly turned off here.
					'thinking'   => [ 'type' => 'disabled' ],
			];

			$ch = curl_init( 'https://api.anthropic.com/v1/messages' );
			curl_setopt_array( $ch, [
					CURLOPT_POST           => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER     => [
							'Content-Type: application/json',
							'x-api-key: ' . $claudeApiKey,
							'anthropic-version: 2023-06-01',
					],
					CURLOPT_POSTFIELDS     => wp_json_encode( $payload ),
					CURLOPT_TIMEOUT        => 60,
			] );

			$apiResponse = curl_exec( $ch );

			if ( $apiResponse === false ) {
				throw new Exception( 'Claude cURL error: ' . curl_error( $ch ) );
			}

			$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );

			if ( $httpCode >= 400 ) {
				throw new Exception( 'Claude API HTTP error: ' . $httpCode );
			}

			header( 'Content-Type: application/json; charset=utf-8' );
			echo $apiResponse;
			exit;

		} catch ( Exception $e ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( [ 'content' => [] ] );
			exit;
		}
	} elseif ( $task === 'googlecloudtranslations' ) {
		// Server-side proxy for Google Cloud Translation API (CVE-2026-89278 fix), keeps the
		// key on the server instead of the browser.
		try {
			if ( empty( $params['texts'] ) || ! is_array( $params['texts'] ) ) {
				throw new Exception( 'Invalid Google Cloud Translation request payload' );
			}

			$opts = get_option( 'gptranslate_options', [] );
			$gcloudApiKey = $opts['chatgpt_apikey'] ?? '';

			if ( empty( $gcloudApiKey ) ) {
				throw new Exception( 'Google Cloud Translation API key not configured' );
			}

			// The texts are relayed to Google's API as-is (no sanitize_text_field), matching the
			// original unsanitized client-side call - this endpoint translates arbitrary page
			// content, and stripping tags/whitespace here would silently alter what gets
			// translated compared to the pre-fix direct browser call (same approach already
			// used for the DeepL proxy above, which never sanitizes its texts either).
			$body = [
					'q'      => array_values( array_map( 'strval', $params['texts'] ) ),
					'source' => sanitize_text_field( $params['source_lang'] ?? '' ),
					'target' => sanitize_text_field( $params['target_lang'] ?? '' ),
					'format' => 'text',
			];

			$ch = curl_init( 'https://translation.googleapis.com/language/translate/v2?key=' . rawurlencode( $gcloudApiKey ) );
			curl_setopt_array( $ch, [
					CURLOPT_POST           => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER     => [
							'Content-Type: application/json',
					],
					CURLOPT_POSTFIELDS     => wp_json_encode( $body ),
					CURLOPT_TIMEOUT        => 60,
			] );

			$apiResponse = curl_exec( $ch );

			if ( $apiResponse === false ) {
				throw new Exception( 'Google Cloud Translation cURL error: ' . curl_error( $ch ) );
			}

			$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );

			if ( $httpCode >= 400 ) {
				throw new Exception( 'Google Cloud Translation API HTTP error: ' . $httpCode );
			}

			header( 'Content-Type: application/json; charset=utf-8' );
			echo $apiResponse;
			exit;

		} catch ( Exception $e ) {
			wp_send_json_error( [
					'message' => $e->getMessage()
			] );
		}
	}

	return rest_ensure_response( $response );
}

// Instantiate and run the app
GPTranslate::get_instance();

// Optimizer compatibility – Phase 1 (early).
// PHP-side exclusion filters must be registered at plugin load time so they
// are in place before any optimizer (e.g. WP Rocket) reads them during its
// own initialisation. Never runs in wp-admin (handled inside init_early).
GPTranslate_Optimizer_Compat::init_early();

// Optimizer compatibility – Phase 2 (late).
// HTML tag-manipulation filters (script_loader_tag, wp_inline_script_tag)
// are registered here, after GPTranslate has decided whether to enqueue
// scripts on this page. Bails immediately if gptranslate-main is not queued.
add_action( 'wp_enqueue_scripts', [ 'GPTranslate_Optimizer_Compat', 'init_late' ], 999 );