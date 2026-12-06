<?php

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

/*
|--------------------------------------------------------------------------
| Remove plugin settings
|--------------------------------------------------------------------------
*/

delete_option(
    'velocipix_settings'
);

/*
|--------------------------------------------------------------------------
| Remove plugin transients
|--------------------------------------------------------------------------
*/

delete_transient(
    'velocipix_frontend_analysis'
);

global $wpdb;

$velocipix_table_name = $wpdb->prefix . 'velocipix_frontend_analysis';

// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress database prefix and a fixed plugin-owned suffix.
$wpdb->query(
    "DROP TABLE IF EXISTS `{$velocipix_table_name}`"
);

delete_option(
    'velocipix_frontend_analysis_db_version'
);

wp_clear_scheduled_hook(
    'velocipix_frontend_analysis_cleanup'
);

delete_transient(
    'velocipix_bulk_running'
);
