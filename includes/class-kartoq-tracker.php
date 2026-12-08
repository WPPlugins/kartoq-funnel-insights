<?php
/**
 * Cookie-free event tracker for Kartoq Funnel Insights for WooCommerce.
 *
 * Combines lightweight front-end beacon events (compatible with full-page caching)
 * with authoritative server-side WooCommerce hooks (HPOS & Block Checkout safe).
 *
 * @package Kartoq
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kartoq_Tracker {

	/**
	 * Register WooCommerce and WordPress tracking hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_tracker_script' ) );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 10, 6 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'on_checkout_validation' ), 10, 2 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_order_completed' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_order_completed' ), 10, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_order_completed' ), 10, 1 );
		add_action( 'woocommerce_coupon_error', array( __CLASS__, 'on_coupon_error' ), 10, 3 );
	}

	/**
	 * Determine whether the current request should be excluded from tracking.
	 *
	 * @return bool
	 */
	public static function should_skip_tracking() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return true;
		}

		$settings = kartoq_get_settings();
		if ( ! empty( $settings['exclude_admins'] ) && current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}

		if ( self::is_known_bot() ) {
			return true;
		}

		return false;
	}

	/**
	 * Basic user-agent bot filter to keep funnel metrics clean.
	 *
	 * @return bool
	 */
	public static function is_known_bot() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $ua ) {
			return true;
		}

		$pattern = '/bot|crawl|spider|slurp|mediapartners|facebookexternalhit|lighthouse|headlesschrome|pingdom|uptimerobot|gtmetrix|ahrefs|semrush|mj12bot|bytespider|gptbot/i';
		return 1 === preg_match( $pattern, $ua );
	}

	/**
	 * Enqueue ultra-lightweight (~1.5KB) cookie-free script ONLY on product and checkout pages.
	 *
	 * @return void
	 */
	public static function enqueue_tracker_script() {
		if ( self::should_skip_tracking() ) {
			return;
		}

		$is_product  = function_exists( 'is_product' ) && is_product();
		$is_checkout = function_exists( 'is_checkout' ) && is_checkout() && ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() );

		if ( ! $is_product && ! $is_checkout ) {
			return;
		}

		wp_enqueue_script(
			'kartoq-tracker',
			KARTOQ_PLUGIN_URL . 'assets/js/tracker.js',
			array(),
			KARTOQ_VERSION,
			true
		);

		$product_id = $is_product ? absint( get_queried_object_id() ) : 0;
		$settings   = kartoq_get_settings();

		wp_localize_script(
			'kartoq-tracker',
			'kartoqConfig',
			array(
				'endpoint'           => esc_url_raw( rest_url( 'kartoq/v1/event' ) ),
				'pageType'           => $is_checkout ? 'checkout' : 'product',
				'productId'          => $product_id,
				'trackCheckoutError' => ! empty( $settings['track_checkout_error'] ),
			)
		);
	}

	/**
	 * Track WooCommerce add-to-cart server-side (supports classic, AJAX, and Store API).
	 *
	 * @param string $cart_item_key  Cart item key.
	 * @param int    $product_id     Product ID.
	 * @param int    $quantity       Quantity added.
	 * @param int    $variation_id   Variation ID.
	 * @param array  $variation      Variation attributes.
	 * @param array  $cart_item_data Custom item data.
	 * @return void
	 */
	public static function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		if ( self::should_skip_tracking() ) {
			return;
		}

		$product_id = absint( $product_id );
		if ( 0 === $product_id ) {
			return;
		}

		Kartoq_DB::increment_daily_metric( 'add_to_carts', 1 );
		Kartoq_DB::increment_product_metric( $product_id, 'add_to_carts', 1 );
	}

	/**
	 * Track classic checkout validation errors server-side.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Validation errors object.
	 * @return void
	 */
	public static function on_checkout_validation( $data, $errors ) {
		$settings = kartoq_get_settings();
		if ( empty( $settings['track_checkout_error'] ) || ! is_wp_error( $errors ) ) {
			return;
		}

		foreach ( $errors->get_error_messages() as $message ) {
			Kartoq_DB::record_checkout_error( $message, 'classic_checkout' );
		}
	}

	/**
	 * Track failed coupon code attempts (major cause of checkout drop-offs).
	 *
	 * @param string      $err      Error message.
	 * @param int         $err_code WooCommerce coupon error code.
	 * @param object|null $coupon   Coupon object.
	 * @return string Original unmodified error string.
	 */
	public static function on_coupon_error( $err, $err_code, $coupon ) {
		$settings = kartoq_get_settings();
		if ( ! empty( $settings['track_checkout_error'] ) && ! self::should_skip_tracking() ) {
			Kartoq_DB::record_checkout_error( (string) $err, 'coupon' );
		}

		return $err;
	}

	/**
	 * Track completed/paid WooCommerce orders once using HPOS-compatible CRUD meta.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return void
	 */
	public static function on_order_completed( $order_id ) {
		$order_id = absint( $order_id );
		if ( 0 === $order_id || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		// Prevent double-counting across payment_complete / processing / completed transitions.
		if ( '1' === (string) $order->get_meta( '_kartoq_tracked', true ) ) {
			return;
		}

		$order_total = (float) $order->get_total();

		Kartoq_DB::increment_daily_metric( 'orders_completed', 1, $order_total );

		foreach ( $order->get_items() as $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				continue;
			}
			$product_id = absint( $item->get_product_id() );
			$line_total = (float) $item->get_total();
			if ( $product_id > 0 ) {
				Kartoq_DB::increment_product_metric( $product_id, 'orders', 1, $line_total );
			}
		}

		$order->update_meta_data( '_kartoq_tracked', '1' );
		$order->save_meta_data();
	}
}
