<?php
/**
 * Analytics query engine and product leak detector for Kartoq Funnel Insights for WooCommerce.
 *
 * @package Kartoq
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kartoq_Analytics {

	/**
	 * Normalize date range days (7, 30, or 90).
	 *
	 * @param int $days Requested days.
	 * @return int
	 */
	public static function sanitize_days( $days ) {
		$days = absint( $days );
		if ( in_array( $days, array( 7, 30, 90 ), true ) ) {
			return $days;
		}
		return 30;
	}

	/**
	 * Compute start date string (Y-m-d) for a given day window.
	 *
	 * @param int $days Number of days.
	 * @return string
	 */
	public static function get_start_date( $days ) {
		$days = self::sanitize_days( $days );
		return gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( ( $days - 1 ) * DAY_IN_SECONDS ) );
	}

	/**
	 * Return funnel totals, step conversion rates, and estimated leak revenue.
	 *
	 * @param int $days Window in days (7|30|90).
	 * @return array<string, mixed>
	 */
	public static function get_funnel_summary( $days = 30 ) {
		global $wpdb;

		$days       = self::sanitize_days( $days );
		$start_date = self::get_start_date( $days );
		$table      = Kartoq_DB::get_tables()['daily'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT
					COALESCE(SUM(product_views), 0) AS product_views,
					COALESCE(SUM(add_to_carts), 0) AS add_to_carts,
					COALESCE(SUM(checkouts_started), 0) AS checkouts_started,
					COALESCE(SUM(orders_completed), 0) AS orders_completed,
					COALESCE(SUM(revenue), 0) AS revenue
				 FROM %i
				 WHERE event_date >= %s',
				$table,
				$start_date
			),
			ARRAY_A
		);

		$views     = isset( $row['product_views'] ) ? (int) $row['product_views'] : 0;
		$carts     = isset( $row['add_to_carts'] ) ? (int) $row['add_to_carts'] : 0;
		$checkouts = isset( $row['checkouts_started'] ) ? (int) $row['checkouts_started'] : 0;
		$orders    = isset( $row['orders_completed'] ) ? (int) $row['orders_completed'] : 0;
		$revenue   = isset( $row['revenue'] ) ? (float) $row['revenue'] : 0.0;

		$view_to_cart      = $views > 0 ? round( ( $carts / $views ) * 100, 1 ) : 0.0;
		$cart_to_checkout  = $carts > 0 ? round( ( $checkouts / $carts ) * 100, 1 ) : 0.0;
		$checkout_to_order = $checkouts > 0 ? round( ( $orders / $checkouts ) * 100, 1 ) : 0.0;
		$overall_cr        = $views > 0 ? round( ( $orders / $views ) * 100, 2 ) : 0.0;
		$aov               = $orders > 0 ? round( $revenue / $orders, 2 ) : 0.0;
		$abandoned_check   = max( 0, $checkouts - $orders );
		$est_lost_revenue  = round( $abandoned_check * $aov, 2 );

		return array(
			'days'              => $days,
			'start_date'        => $start_date,
			'product_views'     => $views,
			'add_to_carts'      => $carts,
			'checkouts_started' => $checkouts,
			'orders_completed'  => $orders,
			'revenue'           => $revenue,
			'aov'               => $aov,
			'view_to_cart'      => $view_to_cart,
			'cart_to_checkout'  => $cart_to_checkout,
			'checkout_to_order' => $checkout_to_order,
			'overall_cr'        => $overall_cr,
			'abandoned_check'   => $abandoned_check,
			'est_lost_revenue'  => $est_lost_revenue,
		);
	}

	/**
	 * Return daily funnel series for trend charts.
	 *
	 * @param int $days Window in days.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_daily_series( $days = 30 ) {
		global $wpdb;

		$days       = self::sanitize_days( $days );
		$start_date = self::get_start_date( $days );
		$table      = Kartoq_DB::get_tables()['daily'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT event_date, product_views, add_to_carts, checkouts_started, orders_completed, revenue
				 FROM %i
				 WHERE event_date >= %s
				 ORDER BY event_date ASC',
				$table,
				$start_date
			),
			ARRAY_A
		);

		$by_date = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$by_date[ $r['event_date'] ] = $r;
			}
		}

		$series = array();
		$now_ts = current_time( 'timestamp' );
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$date = gmdate( 'Y-m-d', $now_ts - ( $i * DAY_IN_SECONDS ) );
			if ( isset( $by_date[ $date ] ) ) {
				$series[] = array(
					'date'              => $date,
					'product_views'     => (int) $by_date[ $date ]['product_views'],
					'add_to_carts'      => (int) $by_date[ $date ]['add_to_carts'],
					'checkouts_started' => (int) $by_date[ $date ]['checkouts_started'],
					'orders_completed'  => (int) $by_date[ $date ]['orders_completed'],
					'revenue'           => (float) $by_date[ $date ]['revenue'],
				);
			} else {
				$series[] = array(
					'date'              => $date,
					'product_views'     => 0,
					'add_to_carts'      => 0,
					'checkouts_started' => 0,
					'orders_completed'  => 0,
					'revenue'           => 0.0,
				);
			}
		}

		return $series;
	}

	/**
	 * Detect products leaking the most potential conversions (high views / add-to-carts, low orders).
	 *
	 * @param int $days  Window in days.
	 * @param int $limit Max products to return.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_product_leaks( $days = 30, $limit = 20 ) {
		global $wpdb;

		$days       = self::sanitize_days( $days );
		$limit      = max( 1, min( 50, absint( $limit ) ) );
		$start_date = self::get_start_date( $days );
		$table      = Kartoq_DB::get_tables()['products'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
					product_id,
					SUM(views) AS views,
					SUM(add_to_carts) AS add_to_carts,
					SUM(orders) AS orders,
					SUM(revenue) AS revenue
				 FROM %i
				 WHERE event_date >= %s
				 GROUP BY product_id
				 ORDER BY (SUM(add_to_carts) - SUM(orders)) DESC, SUM(views) DESC
				 LIMIT %d',
				$table,
				$start_date,
				$limit
			),
			ARRAY_A
		);

		$results = array();
		if ( ! is_array( $rows ) ) {
			return $results;
		}

		foreach ( $rows as $row ) {
			$product_id = absint( $row['product_id'] );
			$views      = (int) $row['views'];
			$carts      = (int) $row['add_to_carts'];
			$orders     = (int) $row['orders'];
			$revenue    = (float) $row['revenue'];

			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
			$name    = $product ? $product->get_name() : sprintf( /* translators: %d: product ID */ __( 'Product #%d', 'kartoq-funnel-insights' ), $product_id );
			$price   = $product ? (float) $product->get_price() : 0.0;
			$edit    = get_edit_post_link( $product_id, 'raw' );

			$atc_rate = $views > 0 ? round( ( $carts / $views ) * 100, 1 ) : 0.0;
			$buy_rate = $views > 0 ? round( ( $orders / $views ) * 100, 2 ) : 0.0;
			$drop_cnt = max( 0, $carts - $orders );
			$severity = 'low';

			if ( $drop_cnt >= 10 && $buy_rate < 1.5 ) {
				$severity = 'high';
			} elseif ( $drop_cnt >= 3 && $buy_rate < 3.0 ) {
				$severity = 'medium';
			}

			$results[] = array(
				'product_id'    => $product_id,
				'name'          => $name,
				'edit_url'      => $edit ? $edit : '',
				'views'         => $views,
				'add_to_carts'  => $carts,
				'orders'        => $orders,
				'revenue'       => $revenue,
				'atc_rate'      => $atc_rate,
				'buy_rate'      => $buy_rate,
				'dropped_carts' => $drop_cnt,
				'est_leak_val'  => round( $drop_cnt * $price, 2 ),
				'severity'      => $severity,
			);
		}

		return $results;
	}

	/**
	 * Return most frequent checkout & coupon friction errors.
	 *
	 * @param int $days  Window in days.
	 * @param int $limit Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_checkout_errors( $days = 30, $limit = 25 ) {
		global $wpdb;

		$days       = self::sanitize_days( $days );
		$limit      = max( 1, min( 50, absint( $limit ) ) );
		$start_date = self::get_start_date( $days );
		$table      = Kartoq_DB::get_tables()['errors'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT error_message, source, SUM(occurrences) AS total_hits, MAX(event_date) AS last_seen
				 FROM %i
				 WHERE event_date >= %s
				 GROUP BY error_hash, error_message, source
				 ORDER BY total_hits DESC
				 LIMIT %d',
				$table,
				$start_date,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}
}
