<?php
/**
 * Lightweight cookie-free REST endpoint for Kartoq Funnel Insights for WooCommerce.
 *
 * Accepts anonymous front-end beacons (product_view, checkout_start, checkout_error)
 * so tracking stays accurate even when full-page caching (Cloudflare, WP Rocket, LiteSpeed) is active.
 *
 * @package Kartoq
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kartoq_REST {

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register public, cookie-free ingestion endpoint.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			'kartoq/v1',
			'/event',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_event' ),
				'permission_callback' => array( __CLASS__, 'check_origin_permission' ),
				'args'                => array(
					'type'       => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => array( __CLASS__, 'validate_event_type' ),
					),
					'product_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'message'    => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'source'     => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/**
	 * Verify same-origin request and filter bots without requiring cookies.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public static function check_origin_permission( $request ) {
		if ( Kartoq_Tracker::is_known_bot() ) {
			return new WP_Error( 'kartoq_bot_ignored', __( 'Automated traffic ignored.', 'kartoq-funnel-insights' ), array( 'status' => 403 ) );
		}

		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$origin    = $request->get_header( 'origin' );
		$referer   = $request->get_header( 'referer' );
		$source    = ! empty( $origin ) ? $origin : $referer;

		if ( ! empty( $source ) && ! empty( $site_host ) ) {
			$req_host = wp_parse_url( $source, PHP_URL_HOST );
			if ( ! empty( $req_host ) && strtolower( (string) $req_host ) !== strtolower( (string) $site_host ) ) {
				return new WP_Error( 'kartoq_invalid_origin', __( 'Cross-origin events are not permitted.', 'kartoq-funnel-insights' ), array( 'status' => 403 ) );
			}
		}

		return true;
	}

	/**
	 * Validate supported event types.
	 *
	 * @param mixed $value Input event type.
	 * @return bool
	 */
	public static function validate_event_type( $value ) {
		return in_array( (string) $value, array( 'product_view', 'checkout_start', 'checkout_error' ), true );
	}

	/**
	 * Handle an incoming anonymous funnel beacon.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_event( WP_REST_Request $request ) {
		$settings = kartoq_get_settings();
		if ( ! empty( $settings['exclude_admins'] ) && current_user_can( 'manage_woocommerce' ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'skipped' => true ), 200 );
		}

		$type = sanitize_key( (string) $request->get_param( 'type' ) );

		if ( 'product_view' === $type ) {
			$product_id = absint( $request->get_param( 'product_id' ) );
			if ( $product_id > 0 && 'product' === get_post_type( $product_id ) ) {
				Kartoq_DB::increment_daily_metric( 'product_views', 1 );
				Kartoq_DB::increment_product_metric( $product_id, 'views', 1 );
			}
		} elseif ( 'checkout_start' === $type ) {
			Kartoq_DB::increment_daily_metric( 'checkouts_started', 1 );
		} elseif ( 'checkout_error' === $type ) {
			if ( ! empty( $settings['track_checkout_error'] ) ) {
				$message = sanitize_text_field( (string) $request->get_param( 'message' ) );
				$source  = sanitize_key( (string) $request->get_param( 'source' ) );
				if ( '' === $source ) {
					$source = 'block_checkout';
				}
				Kartoq_DB::record_checkout_error( $message, $source );
			}
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
