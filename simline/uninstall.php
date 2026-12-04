<?php
/**
 * Uninstall: deletes the webhook in Simline, the plugin's options, table and scheduled work.
 * Order notes and the consent recorded on orders stay: they are part of the order history.
 *
 * @package Simline
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-simline-api-error.php';
require_once __DIR__ . '/includes/class-simline-api-client.php';
require_once __DIR__ . '/includes/class-simline-settings.php';
require_once __DIR__ . '/includes/class-simline-signature.php';
require_once __DIR__ . '/includes/class-simline-log.php';
require_once __DIR__ . '/includes/class-simline-queue.php';
require_once __DIR__ . '/includes/class-simline-webhook.php';

/**
 * Removes everything for the current site.
 *
 * @return void
 */
function simline_uninstall_site() {
	global $wpdb;

	Simline_Webhook::unregister_remote();
	Simline_Queue::unschedule_all();
	wp_clear_scheduled_hook( 'simline_daily' );

	foreach ( array( Simline_Settings::OPTION, Simline_Settings::SECRETS_OPTION, Simline_Settings::DEVICES_OPTION, Simline_Log::DB_VERSION_OPTION ) as $option ) {
		delete_option( $option );
	}

	$table = Simline_Log::table();
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Own table.

	// Transients: notices, connection tests, seen webhook events.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_simline\_%' OR option_name LIKE '\_transient\_timeout\_simline\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off clean-up.
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $simline_site_id ) {
		switch_to_blog( $simline_site_id );
		simline_uninstall_site();
		restore_current_blog();
	}
} else {
	simline_uninstall_site();
}
