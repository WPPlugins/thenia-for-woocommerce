<?php
/**
 * Removing the plugin: tells Thenia to stop expecting it (nothing is deleted
 * in Thenia — REST/webhooks keep working), revokes the REST keys this plugin
 * made, and removes the plugin's own tables and options.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'THENIA_APP_URL' ) ) {
	define( 'THENIA_APP_URL', 'https://app.thenia.io' );
}
require_once __DIR__ . '/includes/class-thenia-settings.php';
require_once __DIR__ . '/includes/class-thenia-client.php';

if ( Thenia_Settings::is_connected() ) {
	Thenia_Client::post( '/api/plugin/disconnect', array( 'reason' => 'uninstall' ) );
}

global $wpdb;
$thenia_key = (int) Thenia_Settings::get( 'rest_key_id', 0 );
if ( $thenia_key ) {
	$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => $thenia_key ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no API to revoke one REST key: its own admin screen deletes the row the same way.
}
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own tables.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'thenia_queue' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own tables.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'thenia_carts' ) );
delete_option( 'thenia_settings' );
delete_option( 'thenia_table_version' );
delete_option( 'thenia_sale_check_off' ); // 1.2.5 the checkout check's off switch
// 1.4.3 Nothing of the plugin is left behind: the welcome mark and its own safety state too.
foreach ( array( 'thenia_activation_welcome', 'thenia_errors', 'thenia_off', 'thenia_tripped', 'thenia_errors_reported_at' ) as $thenia_option ) {
	delete_option( $thenia_option );
}
wp_clear_scheduled_hook( 'thenia_heartbeat' );
// 1.5.0 the history request and its runs
delete_option( 'thenia_backfill' );
wp_clear_scheduled_hook( 'thenia_backfill' );
