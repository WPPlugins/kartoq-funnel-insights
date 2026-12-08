<?php
/**
 * Database schema and retention management for Kartoq Funnel Insights for WooCommerce.
 *
 * Stores only aggregated daily counts (no cookies, no IP addresses, no PII)
 * so database footprint stays tiny even on high-traffic WooCommerce stores.
 *
 * @package Kartoq
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kartoq_DB {

	/**
	 * Cron hook name for automated data retention pruning.
	 */
	const CLEANUP_HOOK = 'kartoq_daily_cleanup';

	/**
	 * Return full prefixed table names.
	 *
	 * @return array<string, string>
	 */
	public static function get_tables() {
		global $wpdb;

		return array(
			'daily'    => $wpdb->prefix . 'kartoq_daily_funnel',
			'products' => $wpdb->prefix . 'kartoq_product_funnel',
			'errors'   => $wpdb->prefix . 'kartoq_checkout_errors',
		);
	}

	/**
	 * Create or update custom aggregated tables via dbDelta.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$tables          = self::get_tables();

		$sql_daily = "CREATE TABLE {$tables['daily']} (
			event_date date NOT NULL,
			product_views bigint(20) unsigned NOT NULL DEFAULT 0,
			add_to_carts bigint(20) unsigned NOT NULL DEFAULT 0,
			checkouts_started bigint(20) unsigned NOT NULL DEFAULT 0,
			orders_completed bigint(20) unsigned NOT NULL DEFAULT 0,
			revenue decimal(14,2) NOT NULL DEFAULT 0.00,
			PRIMARY KEY  (event_date)
		) {$charset_collate};";

		$sql_products = "CREATE TABLE {$tables['products']} (
			event_date date NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			views bigint(20) unsigned NOT NULL DEFAULT 0,
			add_to_carts bigint(20) unsigned NOT NULL DEFAULT 0,
			orders bigint(20) unsigned NOT NULL DEFAULT 0,
			revenue decimal(14,2) NOT NULL DEFAULT 0.00,
			PRIMARY KEY  (event_date, product_id),
			KEY product_id (product_id)
		) {$charset_collate};";

		$sql_errors = "CREATE TABLE {$tables['errors']} (
			event_date date NOT NULL,
			error_hash char(32) NOT NULL,
			error_message varchar(255) NOT NULL,
			source varchar(32) NOT NULL DEFAULT 'checkout',
			occurrences bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (event_date, error_hash),
			KEY event_date (event_date)
		) {$charset_collate};";

		dbDelta( $sql_daily );
		dbDelta( $sql_products );
		dbDelta( $sql_errors );

		update_option( 'kartoq_db_version', KARTOQ_DB_VERSION );
	}

	/**
	 * Run schema upgrade if DB version changed.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'kartoq_db_version' ) !== KARTOQ_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Register cron action hooks.
	 *
	 * @return void
	 */
	public static function init_cron_hooks() {
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'prune_old_data' ) );
	}

	/**
	 * Schedule daily cleanup event.
	 *
	 * @return void
	 */
	public static function schedule_cleanup() {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	/**
	 * Clear scheduled cleanup event.
	 *
	 * @return void
	 */
	public static function unschedule_cleanup() {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/**
	 * Increment a daily funnel metric atomically.
	 *
	 * @param string $metric  Column name: product_views|add_to_carts|checkouts_started|orders_completed.
	 * @param int    $amount  Increment count.
	 * @param float  $revenue Optional revenue increment (for orders_completed).
	 * @return void
	 */
	public static function increment_daily_metric( $metric, $amount = 1, $revenue = 0.0 ) {
		global $wpdb;

		$allowed = array( 'product_views', 'add_to_carts', 'checkouts_started', 'orders_completed' );
		if ( ! in_array( $metric, $allowed, true ) ) {
			return;
		}

		$amount  = max( 1, absint( $amount ) );
		$revenue = max( 0.0, (float) $revenue );
		$today   = current_time( 'Y-m-d' );
		$table   = self::get_tables()['daily'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (event_date, %i, revenue)
				 VALUES (%s, %d, %f)
				 ON DUPLICATE KEY UPDATE
				 %i = %i + VALUES(%i),
				 revenue = revenue + VALUES(revenue)',
				$table,
				$metric,
				$today,
				$amount,
				$revenue,
				$metric,
				$metric,
				$metric
			)
		);
	}

	/**
	 * Increment a product-level daily metric atomically.
	 *
	 * @param int    $product_id WooCommerce product ID.
	 * @param string $metric     Column name: views|add_to_carts|orders.
	 * @param int    $amount     Increment count.
	 * @param float  $revenue    Optional revenue increment.
	 * @return void
	 */
	public static function increment_product_metric( $product_id, $metric, $amount = 1, $revenue = 0.0 ) {
		global $wpdb;

		$allowed = array( 'views', 'add_to_carts', 'orders' );
		if ( ! in_array( $metric, $allowed, true ) ) {
			return;
		}

		$product_id = absint( $product_id );
		if ( 0 === $product_id ) {
			return;
		}

		$amount  = max( 1, absint( $amount ) );
		$revenue = max( 0.0, (float) $revenue );
		$today   = current_time( 'Y-m-d' );
		$table   = self::get_tables()['products'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (event_date, product_id, %i, revenue)
				 VALUES (%s, %d, %d, %f)
				 ON DUPLICATE KEY UPDATE
				 %i = %i + VALUES(%i),
				 revenue = revenue + VALUES(revenue)',
				$table,
				$metric,
				$today,
				$product_id,
				$amount,
				$revenue,
				$metric,
				$metric,
				$metric
			)
		);
	}

	/**
	 * Record an aggregated checkout error without storing any customer PII.
	 *
	 * @param string $message Sanitized error message.
	 * @param string $source  Error source (classic_checkout|block_checkout|payment|coupon).
	 * @return void
	 */
	public static function record_checkout_error( $message, $source = 'checkout' ) {
		global $wpdb;

		$clean_message = self::redact_pii( wp_strip_all_tags( (string) $message ) );
		$clean_message = trim( preg_replace( '/\s+/', ' ', $clean_message ) );

		if ( '' === $clean_message ) {
			return;
		}

		$clean_message = mb_substr( $clean_message, 0, 240 );
		$source        = sanitize_key( $source );
		if ( '' === $source ) {
			$source = 'checkout';
		}

		$hash  = md5( strtolower( $source . '|' . $clean_message ) );
		$today = current_time( 'Y-m-d' );
		$table = self::get_tables()['errors'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (event_date, error_hash, error_message, source, occurrences)
				 VALUES (%s, %s, %s, %s, 1)
				 ON DUPLICATE KEY UPDATE
				 occurrences = occurrences + 1',
				$table,
				$today,
				$hash,
				$clean_message,
				$source
			)
		);
	}

	/**
	 * Strip emails, phone-like sequences, or long numeric tokens from error strings.
	 *
	 * @param string $text Raw message.
	 * @return string
	 */
	public static function redact_pii( $text ) {
		$text = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text );
		$text = preg_replace( '/\b\d{6,}\b/', '[number]', $text );
		return (string) $text;
	}

	/**
	 * Delete aggregated rows older than configured retention period.
	 *
	 * @param int|null $days Optional override for retention days.
	 * @return int Total deleted rows.
	 */
	public static function prune_old_data( $days = null ) {
		global $wpdb;

		if ( null === $days ) {
			$settings = kartoq_get_settings();
			$days     = isset( $settings['retention_days'] ) ? absint( $settings['retention_days'] ) : 90;
		}

		$days   = max( 7, min( 365, absint( $days ) ) );
		$cutoff = gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $days * DAY_IN_SECONDS ) );
		$tables = self::get_tables();
		$total  = 0;

		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE event_date < %s',
					$table,
					$cutoff
				)
			);
			if ( is_numeric( $deleted ) ) {
				$total += (int) $deleted;
			}
		}

		return $total;
	}

	/**
	 * Truncate all Kartoq analytics tables (admin-triggered reset).
	 *
	 * @return void
	 */
	public static function reset_all_data() {
		global $wpdb;

		foreach ( self::get_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare( 'TRUNCATE TABLE %i', $table )
			);
		}
	}

	/**
	 * Return estimated storage size (in KB) of Kartoq custom tables.
	 *
	 * @return float
	 */
	public static function get_storage_size_kb() {
		global $wpdb;

		$tables = self::get_tables();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bytes = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(data_length + index_length), 0)
				 FROM information_schema.TABLES
				 WHERE table_schema = %s
				 AND table_name IN (%s, %s, %s)',
				DB_NAME,
				$tables['daily'],
				$tables['products'],
				$tables['errors']
			)
		);

		return round( ( (float) $bytes ) / 1024, 2 );
	}
}
