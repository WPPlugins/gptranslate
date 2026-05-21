<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('gptranslate_options');
delete_option('gptranslate_wizard_completed');
delete_option('gptranslate_wizard_first_redirect_done');

global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}gptranslate"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Deliberate table removal on uninstall
