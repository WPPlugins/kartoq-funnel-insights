<?php
/**
 * Plugin Name:       Kartoq Funnel Insights for WooCommerce
 * Plugin URI:        https://kartoq.pages.dev
 * Description:       Cookie-free, ultra-lightweight local conversion funnel analytics, product leak detector, and checkout error tracker for WooCommerce.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Kartoq
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kartoq-funnel-insights
 *
 * @package Kartoq
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KARTOQ_VERSION', '1.0.0' );
define( 'KARTOQ_DB_VERSION', '1.0.0' );
define( 'KARTOQ_PLUGIN_FILE', __FILE__ );
define( 'KARTOQ_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'KARTOQ_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once KARTOQ_PLUGIN_DIR . 'includes/class-kartoq-db.php';
require_once KARTOQ_PLUGIN_DIR . 'includes/class-kartoq-tracker.php';
require_once KARTOQ_PLUGIN_DIR . 'includes/class-kartoq-rest.php';
require_once KARTOQ_PLUGIN_DIR . 'includes/class-kartoq-analytics.php';
require_once KARTOQ_PLUGIN_DIR . 'includes/class-kartoq-admin.php';

/**
 * Declare WooCommerce HPOS and Cart/Checkout Blocks compatibility.
 *
 * @return void
 */
function kartoq_declare_wc_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			KARTOQ_PLUGIN_FILE,
			true
		);
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'cart_checkout_blocks',
			KARTOQ_PLUGIN_FILE,
			true
		);
	}
}
add_action( 'before_woocommerce_init', 'kartoq_declare_wc_compatibility' );

/**
 * Plugin activation callback.
 *
 * @return void
 */
function kartoq_activate() {
	Kartoq_DB::install();
	Kartoq_DB::schedule_cleanup();

	if ( false === get_option( 'kartoq_settings' ) ) {
		add_option(
			'kartoq_settings',
			array(
				'retention_days'       => 90,
				'exclude_admins'       => 1,
				'track_checkout_error' => 1,
				'delete_on_uninstall'  => 0,
			)
		);
	}
}
register_activation_hook( KARTOQ_PLUGIN_FILE, 'kartoq_activate' );

/**
 * Plugin deactivation callback.
 *
 * @return void
 */
function kartoq_deactivate() {
	Kartoq_DB::unschedule_cleanup();
}
register_deactivation_hook( KARTOQ_PLUGIN_FILE, 'kartoq_deactivate' );

/**
 * Retrieve plugin settings merged with defaults.
 *
 * @return array<string, int>
 */
function kartoq_get_settings() {
	$defaults = array(
		'retention_days'       => 90,
		'exclude_admins'       => 1,
		'track_checkout_error' => 1,
		'delete_on_uninstall'  => 0,
	);
	$saved = get_option( 'kartoq_settings', array() );

	if ( ! is_array( $saved ) ) {
		$saved = array();
	}

	return wp_parse_args( $saved, $defaults );
}

/**
 * Bootstrap plugin components once all plugins are loaded.
 *
 * @return void
 */
function kartoq_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'kartoq_missing_woocommerce_notice' );
		return;
	}

	Kartoq_DB::maybe_upgrade();
	Kartoq_DB::init_cron_hooks();
	Kartoq_Tracker::init();
	Kartoq_REST::init();

	if ( is_admin() ) {
		Kartoq_Admin::init();
	}
}
add_action( 'plugins_loaded', 'kartoq_init', 20 );

/**
 * Render an admin notice if WooCommerce is inactive.
 *
 * @return void
 */
function kartoq_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>';
	echo esc_html__( 'Kartoq Funnel Insights for WooCommerce requires WooCommerce to be installed and active.', 'kartoq-funnel-insights' );
	echo '</p></div>';
}
