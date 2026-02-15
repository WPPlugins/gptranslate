<?php
/*
 Plugin Name: GPTranslate
 Plugin URI: https://gptranslate.storejextensions.org/
 Description: GPTranslate for Wordpress is the revolutionary multilanguage solution to automatically translate your Wordpress website thanks to the power of Artificial Intelligence like ChatGPT, Deepseek, Gemini and more. ⚠️GPTranslate FREE Mode active
 Author: JExtensions Store
 Version: 2.24
 Author URI: https://storejextensions.org
 License: GPLv2 or later
 License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

if (!defined('ABSPATH')) exit;

class GPTranslate {
    private static $instance = null;
    private $table_name;
    private $version;
    
    private function isSelected($current, $value) {
    	return selected($current, $value, false);
    }
    
    public static $pluginVersion = '2.24';
    
	/**
	 * Class constructor and settings inizializer with register_setting
	 *
	 * @access public
	 */
	public function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'gptranslate';

		$this->version = '2.24';
		
		$settings = get_option ( 'gptranslate_options', [ ] );

		// Server-side plugin exclusion check for frontend pages
		if (! is_admin ()) {
			$page_exclusions_raw = $settings ['page_exclusions'] ?? '';

			if (! empty ( $page_exclusions_raw )) {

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
		
		// Include various functions like multilanguage URLs, hreflang tag, HTML lang attribute rewriting
		require_once plugin_dir_path(__FILE__) . 'multilang-routing.php';
		
		if ( isset($settings ['serverside_translations']) && $settings ['serverside_translations'] == 1 ) {
			require_once plugin_dir_path(__FILE__) . 'serverside-translations.php';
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
			
			// Check for plugin update
			function check_for_gptranslate_update($currentVersion) {
				// Start the session if not already started
				if (session_status() === PHP_SESSION_NONE) {
					session_start();
				}
				
				// Reset session vars after update
				if (isset($_SESSION['gptranslate_update_version']) && version_compare($currentVersion, $_SESSION['gptranslate_update_version'], '>=')) {
					unset($_SESSION['gptranslate_update_version']);
					unset($_SESSION['gptranslate_update_checked']);
				}

				// Check if the update check has been done in this session
				if (!isset($_SESSION['gptranslate_update_checked']) || $_SESSION['gptranslate_update_checked'] !== true) {
					
					// Perform the remote XML check
					$remote_url = 'https://storejextensions.org/updates/gptranslatewp_updater.xml';
					$response = wp_remote_get($remote_url);
					
					if (!is_wp_error($response)) {
						$body = wp_remote_retrieve_body($response);
						if (!empty($body)) {
							$xml = simplexml_load_string($body);
							if ($xml && !empty($xml->update->version)) {
								$updateversion = (string)$xml->update->version;
								if (version_compare($updateversion, $currentVersion, '>')) {
									// Store the update info in session (version, and flag that update is available)
									$_SESSION['gptranslate_update_version'] = $updateversion;
								}
								$_SESSION['gptranslate_update_checked'] = true;
							}
						}
					}
				}
				
				// If update is available, show the notice
				if (isset($_SESSION['gptranslate_update_version']) && sanitize_text_field($_SESSION['gptranslate_update_version'])) {
					add_action('admin_notices', function () {
						echo '<div class="notice notice-warning is-dismissible">';
						echo '<p>An update for <strong><a href="https://storejextensions.org/extensions/gptranslate.html" target="_blank">GPTranslate</a></strong> is available. The new version <strong>' . esc_html(sanitize_text_field($_SESSION['gptranslate_update_version'])) . '</strong> can be downloaded from your reserved area if you have a valid subscription and license for the full version.</p>'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
						echo '</div>';
					});
				}
			}
			//check_for_gptranslate_update($this->version);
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

		// Add hook for admin menu links
		add_action ( 'admin_menu', [ 
				$this,
				'admin_menu'
		] );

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
	            PRIMARY KEY (id)
	        	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
        
        // Valori di default
        $default_options = [
        		'google_translate_engine' => '1',
        		'chatgpt_apikey' => '',
        		'chatgpt_model' => 'gpt-3.5-turbo',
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
        		'serverside_translations_urlencode_space' => '0',
        		'css_selector_serverside_leafnodes_excluded' => '',
        		'detect_current_language' => '0',
        		'detect_default_language' => '0',
        		'rewrite_language_url' => '0',
        		'rewrite_language_alias' => '0',
        		'rewrite_language_alias_original_language' => '0',
        		'rewrite_page_links' => '0',
        		'transliterate_urls' => '0',
        		'omit_prefix_original_language' => '0',
        		'excluded_alias_slugs' => '',
        		'rewrite_default_language_url' => '0',
        		'translate_metadata' => '0',
        		'set_html_lang' => '0',
        		'add_canonical' => '0',
        		'add_alternate' => '0',
        		'translate_placeholders' => '0',
        		'translate_altimages' => '0',
        		'css_selector_classes_translate_altimages_excluded' => '',
        		'translate_srcimages' => '0',
        		'translate_titles' => '0',
        		'translate_values' => '0',
        		'metadata_chosen_engine' => '0',
        		'metadata_words_leafnodes_excluded' => '',
        		'default_language_first' => '0',
        		'css_selector_leafnodes_excluded' => 'a.nturl,.gt-lang-code',
        		'words_leafnodes_excluded' => '',
        		'words_leafnodes_excluded_bylanguage_repeatable' => '[]',
        		'words_min_length' => '',
        		'flatten_inner_formatting_tags' => '0',
        		'flatten_inner_formatting_tags_to_remove' => 'span,b,strong,i,em,u,font',
        		'wrap_excluded_words' => '0',
        		'crawler_timeout' => '30',
        		'crawler_exclusions' => '',
        		'page_exclusions' => '',
        		'chatgpt_gtranslate_request_delay' => '0',
        		'initial_translation_delay' => '0',
        		'realtime_translations' => '0',
        		'css_selector_realtime_translations_retrigger' => '',
        		'realtime_translations_retrigger_events' => ['click'],
        		'realtime_translations_retrigger_events_delay' => '200',
        		'realtime_translations_retrigger_force_google' => '0',
        		'translations_export_format' => '.csv',
        		'ignore_querystring' => '0',
        		'enable_indexer' => '0',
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
        		'show_language_titles' => '1',
        		'enable_dropdown' => '1',
        		'enable_modal' => '0',
        		'equal_widths' => '0',
        		'reader_button_position' => 'top',
        		'widget_max_height' => '260',
        		'wrapper_selector' => '.gptranslate_wrapper',
        		'draggable_widget' => '0',
        		'disable_control' => '0',
        		'custom_css' => '',
        		'disable_bootstrap_css' => '0'
        ];
        
        // Se l'opzione non è ancora presente, la crea
        if (get_option('gptranslate_options') === false) {
        	add_option('gptranslate_options', $default_options);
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
				</script>';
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
			        '<tr><th scope="row"><label>' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_TRANSLATED')) . '</label></th><td>' . '<img src="' . esc_url($flagUrlTranslated) . '" alt="flag" style="width: 16px; vertical-align:middle; margin-right:5px;">' . ' ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper($record->languagetranslated))) . '</td></tr>' .  // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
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
			                                <button class="btn btn-primary btn-sm" data-role="search-translations" onclick="return false;">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_GO')) . '</button>
			                                <button class="btn btn-primary btn-sm" data-role="reset-search" onclick="return false;">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_RESET')) . '</button>
			                            </div>
			                        </div>
			                    </div>
			                    <div class="gptcard-body gptcard-block ps-3 accordion-body accordion-inner">
			                        <button type="button" class="btn btn-success btn-adder" data-addtype="translations">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ADD_TRANSLATION')) . '</button>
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
			                                <button class="btn btn-primary btn-sm" data-role="search-translations" onclick="return false;">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_GO')) . '</button>
			                                <button class="btn btn-primary btn-sm" data-role="reset-search" onclick="return false;">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_RESET')) . '</button>
			                            </div>
			                        </div>
			                    </div>
			                    <div class="gptcard-body gptcard-block ps-3 accordion-body accordion-inner">
			                        <button type="button" class="btn btn-success btn-adder" data-addtype="alt-translations">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_ADD_ALT_TRANSLATION')) . '</button>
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
				    const initialTranslations = ' . (json_encode($translationsArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') . ';
				    const initialAltTranslations = ' . (json_encode($altTranslationsArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') . ';
				    		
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
        	echo '<div class="notice notice-warning is-dismissible"><p>⚠️ GPTranslate runs in FREE Mode with usage limits. To unlock unlimited translations and advanced features, upgrade to the <a href="https://gptranslate.storejextensions.org/" target="_blank"><strong>PRO version</strong></a>. Current FREE Plan: translate up to <strong>2500 words</strong>, read aloud up to <strong>100 words</strong> per page and crawl up to <strong>10 pages</strong>. Don’t lose AI power – <a href="https://gptranslate.storejextensions.org/" target="_blank">Upgrade Now</a>.</p></div>';
        	
        	// List records
        	echo '<h1><img class="gptranslate-plugin-icon" src="data:image/png;base64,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"/> ' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_TRANSLATIONS_HEADER')) . '</h1><div class="wrap">'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
        	
        	// Filters section
        	$opts = get_option( 'gptranslate_options', [] );
        	$languageFilter = esc_attr( sanitize_text_field( wp_unslash( $_GET['language'] ?? '' ) ) );
        	$languages = $opts['languages'] ?? [];
        	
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
        		echo "<option value='" . esc_attr($lang) . "'" . esc_html($this->isSelected($languageFilter, $lang)) . ">" . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper($lang))) . "</option>";
        	}
        	
        	echo
	        		'</select>' .
					'<select name="engine">' .
						'<option value="">' . esc_html($this->loadTranslations('PLG_GPTRANSLATE_CHATGPT_TRANSLATION_ENGINE')) . '</option>' .
						'<option value="gtranslate" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'gtranslate')) . '>Google AI</option>' .
						'<option value="chatgpt" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'chatgpt')) . '>ChatGPT</option>' .
						'<option value="gemini" '   . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'gemini'))     . '>Gemini</option>' .
						'<option value="deepseek" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'deepseek'))   . '>DeepSeek</option>' .
						'<option value="googlecloud" ' . esc_html($this->isSelected(sanitize_key(wp_unslash($_GET['engine'] ?? '')), 'googlecloud'))   . '>Google Cloud</option>' .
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
						const PLG_GPTRANSLATE_CRAWLER_COMPLETED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_COMPLETED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_LOADING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_LOADING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_TRANSLATING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_TRANSLATING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_PAGE_COMPLETED = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_PAGE_COMPLETED')) . '";
						const PLG_GPTRANSLATE_CRAWLER_REFRESHING = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_REFRESHING')) . '";
						const PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_NOLANG_SELECTOR = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_CURRENT_STATUS_NOLANG_SELECTOR')) . '";
						const PLG_GPTRANSLATE_CRAWLER_EXPORT_XMLSITEMAP = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_EXPORT_XMLSITEMAP')) . '";
						const PLG_GPTRANSLATE_CRAWLER_SINGLE_URL_OPTION = "' . esc_js($this->loadTranslations('PLG_GPTRANSLATE_CRAWLER_SINGLE_URL_OPTION')) . '";
						var gptranslateBaseCrawlerHome = "' . esc_js( trailingslashit( get_site_url() ) ) . '";
						var gptranslateDefaultLanguage = "' . $opts['language'] . '";
						var gptranslateCrawlerTimeout = "' . (isset($opts['crawler_timeout']) ? $opts['crawler_timeout'] : '30') . '";
						var gptranslateCrawlerExclusions = "' . esc_js(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", (isset($opts['crawler_exclusions']) ? $opts['crawler_exclusions'] : ''))), ',')) . '";
						var gptranslateRewriteLanguageUrl = ' . (int)$opts['rewrite_language_url'] . ';
						var gptranslateOmitPrefixOriginalLanguage = ' . (isset($opts['omit_prefix_original_language']) ? (int)$opts['omit_prefix_original_language'] : 0) . ';
						var gptVersionNumeric = ' . 0 . ';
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
        		echo "<td>" . wp_kses_post($flagTranslated) . " " . esc_html($this->loadTranslations('PLG_GPTRANSLATE_LANGUAGE_NAME_' . strtoupper(esc_attr($r->languagetranslated)))) . "</td>";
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
    	
    	if(!$adminLanguageStrings) {
    		$adminLanguageFile = dirname(__FILE__) . "/language/en-GB/gptranslate.ini";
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
    	
    	if(!$adminLanguageStrings) {
    		$adminLanguageFile = dirname(__FILE__) . "/language/en-GB/gptranslate.ini";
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
				$raw_uri  = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
				$raw_host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';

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
			if ($country == 'usa' || $country == 'canada' || $country == 'ireland')
				$alt_flags ['en'] = $country;
			elseif ($country == 'brazil')
				$alt_flags ['pt'] = $country;
			elseif ($country == 'mexico' or $country == 'argentina' or $country == 'colombia')
				$alt_flags ['es'] = $country;
			elseif ($country == 'quebec')
				$alt_flags ['fr'] = $country;
			elseif ($country == 'taiwan')
				$alt_flags ['zh'] = $country;
			elseif ($country == 'hongkong')
				$alt_flags ['zt'] = $country;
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
		if(!isset ( $settings ['translate_srcimages'] )) {
			$settings ['translate_srcimages'] = 0;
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
		
		wp_register_script('gptranslate-main-inline', '', [], $this->version, true);
		wp_enqueue_script('gptranslate-main-inline');

		// Example: $settings is an array like in Joomla
		$base64Encode = 'base' . 64 . '_encode';
		$key = $settings['chatgpt_apikey'];
		$key = strrev($key);
		$secret = 'gptranslate';
		$out = '';
		for ($i = 0; $i < strlen($key); $i++) {
			$out .= chr(ord($key[$i]) ^ ord($secret[$i % strlen($secret)]));
		}
		$encoded = $base64Encode($out);
		
		$ajaxEndpoint = esc_url_raw(rest_url('gptranslate/v1/request'));
		
		$inlineScript = 'var gptServerSideLink = "' . esc_js($ajaxEndpoint) . '";
						 var gptApiKey = "' . esc_js(hash( 'sha256', get_site_url() )) . '";
					     var gptLiveSite = "' . esc_js(get_site_url()) . '";
					     var gptStorage = ' . ($settings['storage_type'] === 'session' ? 'window.sessionStorage' : 'window.localStorage') . ';
					     var gptMaxTranslationsPerRequest = ' . (int)$settings['max_translations_per_request'] . ';
					     var maxCharactersPerRequest = ' . (int)$settings['max_characters_per_request'] . ';
					     var gptRewriteLanguageUrl = ' . (int)$settings['rewrite_language_url'] . ';
						 var gptOmitPrefixOriginalLanguage = ' . (isset($settings['omit_prefix_original_language']) ? (int)$settings['omit_prefix_original_language'] : 0) . ';
						 var gptExcludedAliasSlugs = "' . esc_js(rtrim($settings['excluded_alias_slugs'], ', ')) . '";
						 var gptRewriteLanguageAlias = ' . (int)$settings['rewrite_language_alias'] . ';
						 var gptRewriteLanguageAliasOriginalLanguage = ' . (int)$settings['rewrite_language_alias_original_language'] . ';
					     var gptAutoSetLanguageDirection = ' . (int)$settings['auto_set_language_direction'] . ';
					     var gptServersideTranslations = ' . (int)$settings['serverside_translations'] . ';
						 var gptServersideTranslationsLanguageSwitchingMode = "' . $settings ['serverside_translations_language_switching_mode'] . '";
					     var gptRewritePageLinks = ' . (int)$settings['rewrite_page_links'] . ';
						 var gptTransliterateUrls = ' . (int)$settings ['transliterate_urls'] . ';
					     var gptTranslateMetadata = ' . (int)$settings['translate_metadata'] . ';
					     var gptTranslatePlaceholders = ' . (int)$settings['translate_placeholders'] . ';
					     var gptTranslateAltImages = ' . (int)$settings['translate_altimages'] . ';
					     var chatgptClassesAltimagesExcluded = "' . esc_js(str_ireplace('"', '', $settings['css_selector_classes_translate_altimages_excluded'])) . '";
						 var gptTranslateSrcImages = ' . (int)$settings['translate_srcimages'] . ';
					     var gptTranslateTitles = ' . (int)$settings['translate_titles'] . ';
					     var gptTranslateValues = ' . (int)$settings['translate_values'] . ';
						 var gptMetadataChosenEngine = ' . (isset($settings['metadata_chosen_engine']) ? (int)$settings['metadata_chosen_engine'] : 0) . ';
						 var chatgptMetadataWordsLeafnodesExcluded = "' . esc_js(rtrim($settings['metadata_words_leafnodes_excluded'], ', ')) . '";
					     var gptSetHtmlLang = ' . (int)$settings['set_html_lang'] . ';
					     var gptAddCanonical = ' . (int)$settings['add_canonical'] . ';
					     var gptAddAlternate = ' . (int)$settings['add_alternate'] . ';
					     var gptSubfolderInstallation = ' . (int)$settings['subfolder_installation'] . ';
					     var gptIgnoreQuerystring = ' . (int)$settings['ignore_querystring'] . ';
					     var gptChatgptGtranslateRequestDelay = ' . (int)$settings['chatgpt_gtranslate_request_delay'] . ';
					     var gptInitialTranslationDelay = ' . (int)$settings['initial_translation_delay'] . ';
						 var gptCssSelectorRealtimeTranslationsRetrigger = "' . trim(str_ireplace('"', '', $settings ['css_selector_realtime_translations_retrigger'])) . '";
					     var chatgptApiKey = "' . esc_js($encoded) . '";
					     var chatgptApiModel = "' . esc_js($settings['chatgpt_model']) . '";
					     var chatgptRequestMessage = "' . str_ireplace("\'", "'", esc_js(str_ireplace(['"' , "\r", "\n"], ['' , ' ', ' '], $settings['chatgpt_request_message']))) . '";
					     var chatgptRequestConversationMode = "' . esc_js($settings['chatgpt_request_conversation_mode']) . '";
					     var chatgptEnableReader = ' . (int)$settings['enable_reader'] . ';
					     var chatgptResponsivevoiceLanguageGender = "' . esc_js($settings['responsivevoice_language_gender']) . '";
					     var chatgptResponsivevoiceApiKey = "' . esc_js($settings['responsivevoice_apikey']) . '";
						 var chatgptResponsivevoiceReadingMode = "' . esc_js($settings['proxy_responsive_reading_mode']) . '";
					     var chatgptChunksize = "' . esc_js($settings['chunksize']) . '";
					     var chatgptCssSelectorLeafnodesExcluded = "' . esc_js(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", $settings['css_selector_leafnodes_excluded'])), ',')) . '";
					     var chatgptWordsLeafnodesExcluded = "' . esc_js(rtrim($settings['words_leafnodes_excluded'], ', ')) . '";
					     var chatgptWordsMinLength = "' . (int)$settings['words_min_length'] . '";
						 var chatgptFlattenInnerFormattingTags = ' . (int)($settings['flatten_inner_formatting_tags'] ?? 0) . ';
						 var chatgptFlattenInnerFormattingTagsToRemove = "' . esc_js(str_ireplace('"', '', trim(trim(preg_replace('/,+/', ',', str_ireplace(["\r", "\n"], ",", ($settings['flatten_inner_formatting_tags_to_remove'] ?? 'strong,em,u,b,i,span'))), ',')))) . '";
						 var chatgptWrapExcludedWords = ' . (int)$settings['wrap_excluded_words'] . ';
						 var chatgptMainpageSelector = "' . esc_js($settings['mainpage_selector']) . '";
					     var chatgptElementsToExcludeCustom = "' . esc_js(trim($settings['elements_toexclude_custom'])) . '";
					     var chatgptPopupFontsize = ' . (int)$settings['popup_fontsize'] . ';
					     var chatgptDraggableWidget = ' . (int)$settings['draggable_widget'] . ';
					     var gptAudioVolume = ' . (float)$settings['responsivevoice_volume_tts'] . ';
					     var gptVoiceSpeed = "' . esc_js($settings['responsivevoice_voice_speed']) . '";
					     var gTranslateEngine = ' . (($settings['google_translate_engine'] == 1 || !trim($settings['chatgpt_apikey'])) ? 1 : 0) . ';
						 var gptRealtimeTranslationsRetriggerForceGoogle = ' . (int)$settings['realtime_translations_retrigger_force_google'] . ';
					     var translateEngineValue = "' . esc_js($settings['google_translate_engine']) . '";
						 var gptPopupShadow = ' . (int)$settings ['popup_shadow'] . ';
						 var gptDisableControl = ' . (int)$settings['disable_control'] . ';
						 var gptThemeUri = "' . get_stylesheet_directory_uri() . '";
						 var gptVersionNumeric = ' . 0 . ';
					     var svgIconArrow = \'<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 285 285"><path d="M282 76.5l-14.2-14.3a9 9 0 0 0-13.1 0L142.5 174.4 30.3 62.2a9 9 0 0 0-13.2 0L3 76.5a9 9 0 0 0 0 13.1l133 133a9 9 0 0 0 13.1 0l133-133a9 9 0 0 0 0-13z" style="fill:%23' . ltrim($settings['widget_text_color'], '#') . '"/></svg>\';';
		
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
				  "custom_css": "' . addslashes(preg_replace('/\s+/', ' ', str_replace(["\r", "\n"], ' ', (string) $settings['custom_css']))) . '",
				  "alt_flags": ' . json_encode($alt_flags). ',
				  "realtime_translations_retrigger_events": ' . json_encode($settings['realtime_translations_retrigger_events']) . ',
				  "realtime_translations_retrigger_events_delay": ' . (int)$settings['realtime_translations_retrigger_events_delay'] . ',
				  "switcher_horizontal_position": "' . $switcher_horizontal_position . '",
				  "switcher_vertical_position": "' . $switcher_vertical_position . '",
				  "flags_location": "' . esc_js($flagsPath) . '",
				  "flag_loading": "' . $settings['flag_loading'] . '",
				  "flag_style": "' . $settings['flag_style'] . '",
				  "widget_max_height": ' . (int)$settings['widget_max_height'] . '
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
				'IS', 'IG', 'ID', 'GA', 'IT', 'JA', 'JW', 'KN', 'KK', 'KM', 'KO', 'KU', 'KY', 'LO',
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
						'words_leafnodes_excluded_bylanguage' => $row['word'] ?? '',
						'words_leafnodes_excluded_bylanguage_language_original' => $row['langOriginal'] ?? '*',
						'words_leafnodes_excluded_bylanguage_language_target' => $row['langTranslated'] ?? '*',
						'words_leafnodes_excluded_bylanguage_translation' => $row['optionalTranslation'] ?? ''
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
		wp_enqueue_script('gptranslate-main', plugin_dir_url(__FILE__) . 'assets/js/gptranslate.js', [], $this->version, true);
        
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
 * Global function to add links to WP
 *
 * @access public
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links) {
    $settings_link = '<a href="admin.php?page=gptranslate">' . esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_SETTINGS_MENU_TITLE')) . '</a>';
    array_unshift($links, $settings_link);
    return $links;
});

/**
 * Add main admin scripts for example to manage records add/delete functions
 *
 * @access public
 */
add_action('admin_enqueue_scripts', function() {
	if(isset($_GET['page']) && strpos(sanitize_key($_GET['page']), 'gptranslate') !== false) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// Enqueue JS
		wp_enqueue_script ( 'gptranslate-js', plugin_dir_url ( __FILE__ ) . 'assets/js/admin.js', [ ], GPTranslate::$pluginVersion, true );
		wp_enqueue_script ( 'gptranslate-js-select2', plugin_dir_url ( __FILE__ ) . 'assets/js/select2.min.js', [ 'jquery' ], GPTranslate::$pluginVersion, true );
		
		if(sanitize_key($_GET['page']) != 'gptranslate-settings' && !isset($_GET['action'])) {
			wp_enqueue_script ( 'crawler-js', plugin_dir_url ( __FILE__ ) . 'assets/js/crawler.js', [ ], GPTranslate::$pluginVersion, true );
		}

		// Enqueue CSS
		wp_enqueue_style ( 'gptranslate-css', plugin_dir_url ( __FILE__ ) . 'assets/css/admin.css', [ ], GPTranslate::$pluginVersion );
		wp_enqueue_style ( 'gptranslate-css-select2', plugin_dir_url ( __FILE__ ) . 'assets/css/select2.min.css', [ ], GPTranslate::$pluginVersion );
		
		if(sanitize_key($_GET['page']) != 'gptranslate-settings' && !isset($_GET['action'])) {
			wp_enqueue_style ( 'crawler-css', plugin_dir_url ( __FILE__ ) . 'assets/css/crawler.css', [ ], GPTranslate::$pluginVersion );
		}
		
		wp_localize_script('gptranslate-js', 'gptranslate_vars', [
			'ajaxurl' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('gptranslate_migrate_translations'),
			'deletenonce' => wp_create_nonce('gptranslate_delete_translations'),
			'gptranslateNonce' => wp_create_nonce('gptranslate_crawler_nonce'),
			'testApikeyNonce' => wp_create_nonce('gptranslate_test_apikey'),
			'gptApiKey' => hash( 'sha256', get_site_url() ),
			'i18n_test_apikey' => __('Test API Key', 'gptranslate'),
			'i18n_test_apikey_testing' => __('Testing...', 'gptranslate'),
			'i18n_test_apikey_success' => __('API Key Valid', 'gptranslate'),
			'i18n_test_apikey_error' => __('API Key Error', 'gptranslate'),
			'i18n_test_apikey_empty' => __('Please enter an API Key first', 'gptranslate')
		]);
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
	
	// Get the action: 'check' or 'restore'
	$toggle_action = isset($_POST['toggle_action']) ? sanitize_text_field($_POST['toggle_action']) : '';
	
	if ($toggle_action !== 'check' && $toggle_action !== 'restore') {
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
		}
		
	} catch (Exception $e) {
		wp_send_json_error(array('message' => 'Error: ' . $e->getMessage()));
	}
}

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
		if (strpos($model, 'gpt-') === 0) {
			// OpenAI / ChatGPT
			$url = 'https://api.openai.com/v1/chat/completions';
			$headers['Authorization'] = 'Bearer ' . $apiKey;
			$useNewTokenParam = (strpos($model, 'gpt-4.1') === 0 || strpos($model, 'gpt-5') === 0);
			$tokenParam = $useNewTokenParam ? 'max_completion_tokens' : 'max_tokens';
			$body = wp_json_encode(array(
				'model'    => $model,
				'messages' => array(array('role' => 'user', 'content' => 'Hi')),
				$tokenParam => 5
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
		} elseif ($model === 'google-cloud-translation-api') {
			// Google Cloud Translation
			$url = 'https://translation.googleapis.com/language/translate/v2?key=' . urlencode($apiKey);
			$body = wp_json_encode(array(
				'q'      => array('hello'),
				'source' => 'en',
				'target' => 'es',
				'format' => 'text'
			));
		} else {
			wp_send_json_error(array('message' => 'Unsupported model: ' . $model));
			return;
		}

		$response = wp_remote_post($url, array(
			'headers' => $headers,
			'body'    => $body,
			'timeout' => 15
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

	// Solo record con translated_alias non vuoto
	$records = $wpdb->get_results("
    	SELECT *
    	FROM $table
    	WHERE translated_alias IS NOT NULL
      	AND translated_alias != ''
    	ORDER BY translate_date DESC
	", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	$localDate = get_date_from_gmt(gmdate('Y-m-d'));
	$fileDate  = date_i18n('Y-m-d', strtotime($localDate));
	
	$dom = new DOMDocument('1.0', 'UTF-8');
	$dom->formatOutput = true;
	
	$urlset = $dom->createElement('urlset');
	$urlset->setAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
	$dom->appendChild($urlset);

	foreach ($records as $record) {
		$url = $dom->createElement('url');
		$loc = $dom->createElement('loc');
		$loc->appendChild($dom->createTextNode($record['translated_alias']));
		$url->appendChild($loc);
		
		if (!empty($record['translate_date'])) {
			$lastmod = $dom->createElement('lastmod', date('c', strtotime($record['translate_date'])));
			$url->appendChild($lastmod);
		}
		
		$urlset->appendChild($url);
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
		wp_die( esc_html($this->loadTranslations('PLG_GPTRANSLATE_INVALID_JSON_TRANSLATIONS') ) );
	}
	
	// Optional: sanitize known values, or just update if you're confident of source
	update_option( 'gptranslate_options', $decoded );
	
	wp_safe_redirect( admin_url( 'admin.php?page=gptranslate-settings&settingsimported=1' ) );
	exit;
}
add_action( 'admin_post_gptranslate_import_settings', 'gptranslate_import_settings' );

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

	return '<div class="' . esc_attr($wrapper_class) . '"></div>';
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
		echo '<div class="gptranslate_wrapper" id="gpt-wrapper"></div>';
	}
});

// POST API REST Translations storage
add_action('rest_api_init', function () {
	register_rest_route('gptranslate/v1', '/request', [
		'methods' => 'POST',
		'callback' => 'gpt_handle_request',
		'permission_callback' => 'gptranslate_public_permission'
	]);
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
	// Remove the default 'Settings' item
	unset($links[0]);
	
	$settings_link = '<a href="' . esc_url(admin_url('admin.php?page=gptranslate-settings')) . '">' . esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_SETTINGS_MENU_TITLE')) . '</a>';
	array_unshift($links, $settings_link);
	
	$translations_link = '<a href="' . esc_url(admin_url('admin.php?page=gptranslate')) . '">' . esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_TRANSLATIONS')) . '</a>';
	array_unshift($links, $translations_link);
	
	return $links;
});

/*
// Remove any WP update for the free version over the paid full one
add_filter('auto_update_plugin', function($update, $item) {
	if (isset($item->slug) && $item->slug === 'gptranslate') {
		return false;
	}
	return $update;
}, 10, 2);
	
	
add_filter('site_transient_update_plugins', function($transient) {
	if (isset($transient->response['gptranslate/gptranslate.php'])) {
		unset($transient->response['gptranslate/gptranslate.php']);
	}
	return $transient;
});
*/
		
/**
 * Permission callback public API
 * @param WP_REST_Request $request
 * @return bool|WP_Error
 */
function gptranslate_public_permission( WP_REST_Request $request ) {
	// 1) Controllo chiave API inviata via header
	$headerApiKey = $request->get_header('x-gptranslate-key');
	$restApiKey = hash( 'sha256', get_site_url() );
	if ( $headerApiKey != $restApiKey) {
		return new WP_Error( 'rest_forbidden', esc_html(GPTranslate::loadTranslation('PLG_GPTRANSLATE_FORBIDDEN_APIKEY')), [ 'status' => 403 ] );
	}
	return true;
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
	$languageOriginal   = sanitize_text_field( $params['language_original']   ?? '' );
	$languageTranslated = sanitize_text_field( $params['language_translated'] ?? '' );
	$translationEngine  = sanitize_text_field( $params['translation_engine']  ?? '' );
	$retriggerTranslation = (int) sanitize_text_field( $params['retrigger']  ?? false );
	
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
		
		// Verifica se esiste già
		$existing_id = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT id FROM {$table}" . // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic query built with placeholders, safely prepared
            "\n WHERE (pagelink = %s OR pagelink = %s)" .
            "\n AND languageoriginal = %s" .
            "\n AND languagetranslated = %s",
            rtrim($pageLink, '/'), rtrim($pageLink, '/') . '/', $languageOriginal, $languageTranslated
		) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic query built with placeholders, safely prepared
		
		// Only if it is a retrigger then ignore the db processing
		if($retriggerTranslation !== 1) {
			if ( $existing_id ) {
				// UPDATE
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
			} else {
				// INSERT
				$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$table,
						[
							'pagelink'           => $pageLink,
							'translations'       => $fullTranslations,
							'alt_translations'   => $altTranslations,
							'translated_alias'   => $translatedAlias,
							'languageoriginal'   => $languageOriginal,
							'languagetranslated' => $languageTranslated,
							'published'          => 1,
							'translate_date'     => $now,
							'translation_engine' => $translationEngine,
						],
						[ '%s','%s','%s','%s','%s','%s','%d','%s','%s' ]
					);
				$response['result'] = ( $inserted !== false );
			}
		} else {
			$response['result'] = true;
		}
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
		$translationType   = sanitize_text_field( $params['translation_type'] ?? 'translations' ); // default to 'translations'
		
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
			
			if ( is_array( $currentTranslations ) && array_key_exists( $original, $currentTranslations ) ) {
				// Aggiorna la traduzione e salva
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
			curl_close( $ch );
			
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
	}
		
	return rest_ensure_response( $response );
}

// Instantiate and run the app
GPTranslate::get_instance();