<?php
/**
 * Uninstall handler for Kartoq Funnel Insights for WooCommerce.
 *
 * @package Kartoq
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$kartoq_settings = get_option( 'kartoq_settings', array() );

if ( is_array( $kartoq_settings ) && ! empty( $kartoq_settings['delete_on_uninstall'] ) ) {
	global $wpdb;

	$kartoq_tables = array(
		$wpdb->prefix . 'kartoq_daily_funnel',
		$wpdb->prefix . 'kartoq_product_funnel',
		$wpdb->prefix . 'kartoq_checkout_errors',
	);

	foreach ( $kartoq_tables as $kartoq_table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS `{$kartoq_table}`" );
	}

	delete_option( 'kartoq_settings' );
	delete_option( 'kartoq_db_version' );
}

wp_clear_scheduled_hook( 'kartoq_daily_cleanup' );
