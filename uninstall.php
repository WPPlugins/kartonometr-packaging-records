<?php
/**
 * Kartonometr uninstall: remove plugin settings and packaging profiles.
 *
 * @package Kartonometr
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'kartonometr_settings' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off uninstall cleanup.
$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_kartonometr_components' ), array( '%s' ) );
