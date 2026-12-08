<?php
/**
 * Admin dashboard and settings UI for Kartoq Funnel Insights for WooCommerce.
 *
 * @package Kartoq
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kartoq_Admin {

	/**
	 * Admin page slug.
	 */
	const PAGE_SLUG = 'kartoq-analytics';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_kartoq_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_kartoq_export_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'admin_post_kartoq_prune_now', array( __CLASS__, 'handle_prune_now' ) );
		add_action( 'admin_post_kartoq_reset_data', array( __CLASS__, 'handle_reset_data' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( KARTOQ_PLUGIN_FILE ), array( __CLASS__, 'add_plugin_action_links' ) );
	}

	/**
	 * Add submenu under WooCommerce.
	 *
	 * @return void
	 */
	public static function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Kartoq Funnel Insights', 'kartoq-funnel-insights' ),
			__( 'Kartoq Funnel', 'kartoq-funnel-insights' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Add quick link on the Plugins list screen.
	 *
	 * @param array<int, string> $links Existing plugin action links.
	 * @return array<int, string>
	 */
	public static function add_plugin_action_links( $links ) {
		$dashboard_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		array_unshift(
			$links,
			'<a href="' . esc_url( $dashboard_url ) . '">' . esc_html__( 'Funnel Dashboard', 'kartoq-funnel-insights' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Enqueue admin CSS & JS strictly on the Kartoq screen.
	 *
	 * @param string $hook Current admin hook suffix.
	 * @return void
	 */
	public static function enqueue_assets( $hook ) {
		if ( 'woocommerce_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'kartoq-admin',
			KARTOQ_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			KARTOQ_VERSION
		);

		wp_enqueue_script(
			'kartoq-admin',
			KARTOQ_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			KARTOQ_VERSION,
			true
		);
	}

	/**
	 * Format currency safely via WooCommerce helper or fallback.
	 *
	 * @param float $amount Monetary value.
	 * @return string Escaped display string.
	 */
	private static function format_money( $amount ) {
		if ( function_exists( 'wc_price' ) ) {
			return wp_strip_all_tags( wc_price( (float) $amount ) );
		}
		return number_format_i18n( (float) $amount, 2 );
	}

	/**
	 * Save plugin settings safely.
	 *
	 * @return void
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage Kartoq settings.', 'kartoq-funnel-insights' ) );
		}

		check_admin_referer( 'kartoq_save_settings', 'kartoq_nonce' );

		$retention = isset( $_POST['retention_days'] ) ? absint( wp_unslash( $_POST['retention_days'] ) ) : 90;
		$retention = max( 7, min( 365, $retention ) );

		$settings = array(
			'retention_days'       => $retention,
			'exclude_admins'       => ! empty( $_POST['exclude_admins'] ) ? 1 : 0,
			'track_checkout_error' => ! empty( $_POST['track_checkout_error'] ) ? 1 : 0,
			'delete_on_uninstall'  => ! empty( $_POST['delete_on_uninstall'] ) ? 1 : 0,
		);

		update_option( 'kartoq_settings', $settings );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::PAGE_SLUG,
					'tab'     => 'settings',
					'notice'  => 'settings_saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Manually trigger old-data pruning.
	 *
	 * @return void
	 */
	public static function handle_prune_now() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'kartoq-funnel-insights' ) );
		}

		check_admin_referer( 'kartoq_prune_now', 'kartoq_nonce' );

		$deleted = Kartoq_DB::prune_old_data();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::PAGE_SLUG,
					'tab'     => 'settings',
					'notice'  => 'pruned',
					'deleted' => absint( $deleted ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Reset all analytics tables.
	 *
	 * @return void
	 */
	public static function handle_reset_data() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'kartoq-funnel-insights' ) );
		}

		check_admin_referer( 'kartoq_reset_data', 'kartoq_nonce' );

		Kartoq_DB::reset_all_data();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE_SLUG,
					'tab'    => 'settings',
					'notice' => 'reset_done',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Export daily funnel data as CSV.
	 *
	 * @return void
	 */
	public static function handle_export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'kartoq-funnel-insights' ) );
		}

		check_admin_referer( 'kartoq_export_csv', 'kartoq_nonce' );

		$days   = isset( $_GET['days'] ) ? Kartoq_Analytics::sanitize_days( absint( wp_unslash( $_GET['days'] ) ) ) : 30;
		$series = Kartoq_Analytics::get_daily_series( $days );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="kartoq-funnel-' . $days . 'd.csv"' );

		$output = fopen( 'php://output', 'w' );
		if ( $output ) {
			fputcsv( $output, array( 'Date', 'Product Views', 'Add to Carts', 'Checkouts Started', 'Orders Completed', 'Revenue' ) );
			foreach ( $series as $row ) {
				fputcsv(
					$output,
					array(
						$row['date'],
						$row['product_views'],
						$row['add_to_carts'],
						$row['checkouts_started'],
						$row['orders_completed'],
						$row['revenue'],
					)
				);
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $output );
		}
		exit;
	}

	/**
	 * Render the main Kartoq dashboard screen.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$days = isset( $_GET['days'] ) ? Kartoq_Analytics::sanitize_days( absint( wp_unslash( $_GET['days'] ) ) ) : 30;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';

		$valid_tabs = array( 'overview', 'leaks', 'errors', 'settings', 'pro' );
		if ( ! in_array( $tab, $valid_tabs, true ) ) {
			$tab = 'overview';
		}

		$base_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		?>
		<div class="wrap kartoq-wrap">
			<div class="kartoq-header">
				<div>
					<h1><?php esc_html_e( 'Kartoq Funnel Insights for WooCommerce', 'kartoq-funnel-insights' ); ?></h1>
					<p class="kartoq-subtitle">
						<?php esc_html_e( 'Cookie-free, privacy-first local conversion funnel, product leak detector, and checkout error analytics.', 'kartoq-funnel-insights' ); ?>
					</p>
				</div>
				<div class="kartoq-header-actions">
					<?php if ( in_array( $tab, array( 'overview', 'leaks', 'errors' ), true ) ) : ?>
						<div class="kartoq-range-switcher" role="group" aria-label="<?php esc_attr_e( 'Date range', 'kartoq-funnel-insights' ); ?>">
							<?php foreach ( array( 7, 30, 90 ) as $opt_days ) : ?>
								<a href="<?php echo esc_url( add_query_arg( array( 'tab' => $tab, 'days' => $opt_days ), $base_url ) ); ?>"
								   class="button <?php echo $days === $opt_days ? 'button-primary' : ''; ?>">
									<?php
									/* translators: %d: number of days */
									echo esc_html( sprintf( __( 'Last %d days', 'kartoq-funnel-insights' ), $opt_days ) );
									?>
								</a>
							<?php endforeach; ?>
						</div>
						<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'kartoq_export_csv', 'days' => $days ), admin_url( 'admin-post.php' ) ), 'kartoq_export_csv', 'kartoq_nonce' ) ); ?>" class="button">
							<?php esc_html_e( 'Export CSV', 'kartoq-funnel-insights' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>

			<?php self::render_notice( $notice ); ?>

			<nav class="nav-tab-wrapper kartoq-tabs">
				<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'overview', 'days' => $days ), $base_url ) ); ?>" class="nav-tab <?php echo 'overview' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Funnel Overview', 'kartoq-funnel-insights' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'leaks', 'days' => $days ), $base_url ) ); ?>" class="nav-tab <?php echo 'leaks' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Product Leaks', 'kartoq-funnel-insights' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'errors', 'days' => $days ), $base_url ) ); ?>" class="nav-tab <?php echo 'errors' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Checkout Friction', 'kartoq-funnel-insights' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'settings' ), $base_url ) ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Settings & Privacy', 'kartoq-funnel-insights' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'pro' ), $base_url ) ); ?>" class="nav-tab kartoq-tab-pro <?php echo 'pro' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Kartoq Pro', 'kartoq-funnel-insights' ); ?>
				</a>
			</nav>

			<div class="kartoq-content">
				<?php
				if ( 'overview' === $tab ) {
					self::render_overview_tab( $days );
				} elseif ( 'leaks' === $tab ) {
					self::render_leaks_tab( $days );
				} elseif ( 'errors' === $tab ) {
					self::render_errors_tab( $days );
				} elseif ( 'settings' === $tab ) {
					self::render_settings_tab();
				} elseif ( 'pro' === $tab ) {
					self::render_pro_tab();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render status banners for admin actions.
	 *
	 * @param string $notice Notice slug.
	 * @return void
	 */
	private static function render_notice( $notice ) {
		if ( 'settings_saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Kartoq settings saved.', 'kartoq-funnel-insights' ) . '</p></div>';
		} elseif ( 'pruned' === $notice ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$deleted = isset( $_GET['deleted'] ) ? absint( wp_unslash( $_GET['deleted'] ) ) : 0;
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(
				sprintf(
					/* translators: %d: rows removed */
					__( 'Database retention cleanup completed. Removed %d expired aggregate rows.', 'kartoq-funnel-insights' ),
					$deleted
				)
			) . '</p></div>';
		} elseif ( 'reset_done' === $notice ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'All local Kartoq analytics data has been cleared.', 'kartoq-funnel-insights' ) . '</p></div>';
		}
	}

	/**
	 * Render Funnel Overview tab.
	 *
	 * @param int $days Selected day window.
	 * @return void
	 */
	private static function render_overview_tab( $days ) {
		$summary = Kartoq_Analytics::get_funnel_summary( $days );
		$series  = Kartoq_Analytics::get_daily_series( $days );
		$max_val = max( 1, $summary['product_views'], $summary['add_to_carts'], $summary['checkouts_started'], $summary['orders_completed'] );

		$steps = array(
			array(
				'label' => __( '1. Product Views', 'kartoq-funnel-insights' ),
				'count' => $summary['product_views'],
				'rate'  => '100%',
				'pct'   => min( 100, round( ( $summary['product_views'] / $max_val ) * 100 ) ),
				'color' => '#2563eb',
			),
			array(
				'label' => __( '2. Add to Cart', 'kartoq-funnel-insights' ),
				'count' => $summary['add_to_carts'],
				'rate'  => $summary['view_to_cart'] . '% ' . __( 'of views', 'kartoq-funnel-insights' ),
				'pct'   => min( 100, round( ( $summary['add_to_carts'] / $max_val ) * 100 ) ),
				'color' => '#7c3aed',
			),
			array(
				'label' => __( '3. Checkout Started', 'kartoq-funnel-insights' ),
				'count' => $summary['checkouts_started'],
				'rate'  => $summary['cart_to_checkout'] . '% ' . __( 'of carts', 'kartoq-funnel-insights' ),
				'pct'   => min( 100, round( ( $summary['checkouts_started'] / $max_val ) * 100 ) ),
				'color' => '#d97706',
			),
			array(
				'label' => __( '4. Orders Completed', 'kartoq-funnel-insights' ),
				'count' => $summary['orders_completed'],
				'rate'  => $summary['checkout_to_order'] . '% ' . __( 'of checkouts', 'kartoq-funnel-insights' ),
				'pct'   => min( 100, round( ( $summary['orders_completed'] / $max_val ) * 100 ) ),
				'color' => '#059669',
			),
		);
		?>
		<div class="kartoq-kpi-grid">
			<div class="kartoq-card">
				<span class="kartoq-kpi-label"><?php esc_html_e( 'Overall Conversion Rate', 'kartoq-funnel-insights' ); ?></span>
				<strong class="kartoq-kpi-value"><?php echo esc_html( $summary['overall_cr'] . '%' ); ?></strong>
				<span class="kartoq-kpi-meta"><?php esc_html_e( 'Product view to completed order', 'kartoq-funnel-insights' ); ?></span>
			</div>
			<div class="kartoq-card">
				<span class="kartoq-kpi-label"><?php esc_html_e( 'Tracked Revenue', 'kartoq-funnel-insights' ); ?></span>
				<strong class="kartoq-kpi-value"><?php echo esc_html( self::format_money( $summary['revenue'] ) ); ?></strong>
				<span class="kartoq-kpi-meta">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: average order value */
							__( 'AOV: %s', 'kartoq-funnel-insights' ),
							self::format_money( $summary['aov'] )
						)
					);
					?>
				</span>
			</div>
			<div class="kartoq-card">
				<span class="kartoq-kpi-label"><?php esc_html_e( 'Checkout Abandonment', 'kartoq-funnel-insights' ); ?></span>
				<strong class="kartoq-kpi-value kartoq-kpi-warn"><?php echo esc_html( number_format_i18n( $summary['abandoned_check'] ) ); ?></strong>
				<span class="kartoq-kpi-meta"><?php esc_html_e( 'Checkouts started without purchase', 'kartoq-funnel-insights' ); ?></span>
			</div>
			<div class="kartoq-card">
				<span class="kartoq-kpi-label"><?php esc_html_e( 'Estimated Leak at Checkout', 'kartoq-funnel-insights' ); ?></span>
				<strong class="kartoq-kpi-value kartoq-kpi-danger"><?php echo esc_html( self::format_money( $summary['est_lost_revenue'] ) ); ?></strong>
				<span class="kartoq-kpi-meta"><?php esc_html_e( 'Abandoned checkouts x store AOV', 'kartoq-funnel-insights' ); ?></span>
			</div>
		</div>

		<div class="kartoq-panel">
			<h2><?php esc_html_e( 'Store Conversion Funnel', 'kartoq-funnel-insights' ); ?></h2>
			<div class="kartoq-funnel-bars">
				<?php foreach ( $steps as $step ) : ?>
					<div class="kartoq-funnel-row">
						<div class="kartoq-funnel-meta">
							<strong><?php echo esc_html( $step['label'] ); ?></strong>
							<span><?php echo esc_html( number_format_i18n( $step['count'] ) ); ?> <em>(<?php echo esc_html( $step['rate'] ); ?>)</em></span>
						</div>
						<div class="kartoq-bar-track">
							<div class="kartoq-bar-fill" style="width: <?php echo esc_attr( max( 2, (int) $step['pct'] ) . '%' ); ?>; background-color: <?php echo esc_attr( $step['color'] ); ?>;"></div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="kartoq-panel">
			<h2><?php esc_html_e( 'Daily Activity Trend (Views vs. Orders)', 'kartoq-funnel-insights' ); ?></h2>
			<div id="kartoq-trend-chart" class="kartoq-chart-box" data-series="<?php echo esc_attr( wp_json_encode( $series ) ); ?>"></div>
			<p class="description">
				<?php esc_html_e( 'Zero external scripts or cookies are loaded on your storefront. All counts are stored locally in aggregated daily tables.', 'kartoq-funnel-insights' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Render Product Leaks tab.
	 *
	 * @param int $days Selected day window.
	 * @return void
	 */
	private static function render_leaks_tab( $days ) {
		$leaks = Kartoq_Analytics::get_product_leaks( $days, 20 );
		?>
		<div class="kartoq-panel">
			<h2><?php esc_html_e( 'Top Product Conversion Leaks', 'kartoq-funnel-insights' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Ranked by products with the most unpurchased Add-to-Carts. Fixing pricing, shipping surprises, or descriptions on these products yields the fastest revenue lift.', 'kartoq-funnel-insights' ); ?>
			</p>

			<?php if ( empty( $leaks ) ) : ?>
				<div class="kartoq-empty">
					<p><?php esc_html_e( 'No product funnel events recorded yet for this period. Visit a product page in a private browser window (non-admin) to verify live tracking.', 'kartoq-funnel-insights' ); ?></p>
				</div>
			<?php else : ?>
				<table class="widefat striped kartoq-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Product', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Views', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Add to Cart', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Orders', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'ATC Rate', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Buy Rate', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Est. Uncaptured Value', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Leak Risk', 'kartoq-funnel-insights' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $leaks as $item ) : ?>
							<tr>
								<td>
									<?php if ( ! empty( $item['edit_url'] ) ) : ?>
										<a href="<?php echo esc_url( $item['edit_url'] ); ?>"><strong><?php echo esc_html( $item['name'] ); ?></strong></a>
									<?php else : ?>
										<strong><?php echo esc_html( $item['name'] ); ?></strong>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( number_format_i18n( $item['views'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $item['add_to_carts'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $item['orders'] ) ); ?></td>
								<td><?php echo esc_html( $item['atc_rate'] . '%' ); ?></td>
								<td><?php echo esc_html( $item['buy_rate'] . '%' ); ?></td>
								<td><?php echo esc_html( self::format_money( $item['est_leak_val'] ) ); ?></td>
								<td>
									<span class="kartoq-badge kartoq-badge-<?php echo esc_attr( $item['severity'] ); ?>">
										<?php echo esc_html( ucfirst( $item['severity'] ) ); ?>
									</span>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render Checkout Friction / Errors tab.
	 *
	 * @param int $days Selected day window.
	 * @return void
	 */
	private static function render_errors_tab( $days ) {
		$errors = Kartoq_Analytics::get_checkout_errors( $days, 25 );
		?>
		<div class="kartoq-panel">
			<h2><?php esc_html_e( 'Checkout & Coupon Friction Log', 'kartoq-funnel-insights' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Shows the exact validation errors, payment failures, and coupon rejections stopping shoppers at checkout. All emails and long numeric strings are automatically redacted for privacy.', 'kartoq-funnel-insights' ); ?>
			</p>

			<?php if ( empty( $errors ) ) : ?>
				<div class="kartoq-empty">
					<p><?php esc_html_e( 'No checkout or coupon errors captured during this window. Good news—or ensure checkout error tracking is enabled in Settings.', 'kartoq-funnel-insights' ); ?></p>
				</div>
			<?php else : ?>
				<table class="widefat striped kartoq-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Error Message (PII Redacted)', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Source', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Occurrences', 'kartoq-funnel-insights' ); ?></th>
							<th><?php esc_html_e( 'Last Seen', 'kartoq-funnel-insights' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $errors as $err ) : ?>
							<tr>
								<td><code><?php echo esc_html( $err['error_message'] ); ?></code></td>
								<td><span class="kartoq-badge kartoq-badge-low"><?php echo esc_html( $err['source'] ); ?></span></td>
								<td><strong><?php echo esc_html( number_format_i18n( (int) $err['total_hits'] ) ); ?></strong></td>
								<td><?php echo esc_html( $err['last_seen'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render Settings & Privacy tab.
	 *
	 * @return void
	 */
	private static function render_settings_tab() {
		$settings   = kartoq_get_settings();
		$storage_kb = Kartoq_DB::get_storage_size_kb();
		?>
		<div class="kartoq-panel">
			<h2><?php esc_html_e( 'Privacy, Tracking & Database Retention', 'kartoq-funnel-insights' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kartoq_save_settings" />
				<?php wp_nonce_field( 'kartoq_save_settings', 'kartoq_nonce' ); ?>

				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="kartoq-retention"><?php esc_html_e( 'Auto-Prune Retention (Days)', 'kartoq-funnel-insights' ); ?></label>
						</th>
						<td>
							<input id="kartoq-retention" type="number" name="retention_days" min="7" max="365" value="<?php echo esc_attr( (string) $settings['retention_days'] ); ?>" class="small-text" />
							<p class="description">
								<?php esc_html_e( 'Automatically delete aggregated daily rows older than this limit via daily WP-Cron so your database never bloats.', 'kartoq-funnel-insights' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Exclude Store Managers', 'kartoq-funnel-insights' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="exclude_admins" value="1" <?php checked( 1, (int) $settings['exclude_admins'] ); ?> />
								<?php esc_html_e( 'Do not count logged-in administrators / shop managers in funnel stats.', 'kartoq-funnel-insights' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Checkout & Coupon Error Capture', 'kartoq-funnel-insights' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="track_checkout_error" value="1" <?php checked( 1, (int) $settings['track_checkout_error'] ); ?> />
								<?php esc_html_e( 'Record anonymized checkout validation and coupon rejection messages.', 'kartoq-funnel-insights' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Delete Data on Uninstall', 'kartoq-funnel-insights' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="delete_on_uninstall" value="1" <?php checked( 1, (int) $settings['delete_on_uninstall'] ); ?> />
								<?php esc_html_e( 'Remove all Kartoq tables and settings if the plugin is uninstalled.', 'kartoq-funnel-insights' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save Settings', 'kartoq-funnel-insights' ) ); ?>
			</form>
		</div>

		<div class="kartoq-panel">
			<h2><?php esc_html_e( 'Database Health & Maintenance', 'kartoq-funnel-insights' ); ?></h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: table size in KB */
						__( 'Current Kartoq database footprint: %s KB (aggregated daily rows only; zero cookies, zero IP addresses stored).', 'kartoq-funnel-insights' ),
						number_format_i18n( $storage_kb, 2 )
					)
				);
				?>
			</p>
			<div class="kartoq-maintenance-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:10px;">
					<input type="hidden" name="action" value="kartoq_prune_now" />
					<?php wp_nonce_field( 'kartoq_prune_now', 'kartoq_nonce' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Run Retention Cleanup Now', 'kartoq-funnel-insights' ); ?></button>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;" onsubmit="return confirm('<?php echo esc_js( __( 'Erase all recorded Kartoq funnel analytics? This cannot be undone.', 'kartoq-funnel-insights' ) ); ?>');">
					<input type="hidden" name="action" value="kartoq_reset_data" />
					<?php wp_nonce_field( 'kartoq_reset_data', 'kartoq_nonce' ); ?>
					<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Reset All Analytics Data', 'kartoq-funnel-insights' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Render transparent Kartoq Pro overview tab (compliant with WordPress.org guidelines).
	 *
	 * @return void
	 */
	private static function render_pro_tab() {
		?>
		<div class="kartoq-panel kartoq-pro-box">
			<h2><?php esc_html_e( 'Upgrade to Kartoq Pro', 'kartoq-funnel-insights' ); ?></h2>
			<p class="kartoq-subtitle">
				<?php esc_html_e( 'Kartoq Free gives you complete, unlimited local funnel analytics forever. Upgrade to Pro when you want automated drop-off alerts and deeper revenue attribution.', 'kartoq-funnel-insights' ); ?>
			</p>
			<ul class="kartoq-pro-list">
				<li><strong><?php esc_html_e( 'Real-Time Checkout Failure Alerts:', 'kartoq-funnel-insights' ); ?></strong> <?php esc_html_e( 'Instant Email, Slack, or Webhook alert when checkout errors spike or conversion drops suddenly.', 'kartoq-funnel-insights' ); ?></li>
				<li><strong><?php esc_html_e( 'Shipping & Payment Method Friction Breakdown:', 'kartoq-funnel-insights' ); ?></strong> <?php esc_html_e( 'See which payment gateway or shipping rate causes buyers to abandon checkout.', 'kartoq-funnel-insights' ); ?></li>
				<li><strong><?php esc_html_e( 'UTM & Referrer Revenue Attribution:', 'kartoq-funnel-insights' ); ?></strong> <?php esc_html_e( 'Cookie-free campaign funnel breakdown for Google Ads, Meta, Email, and Organic traffic.', 'kartoq-funnel-insights' ); ?></li>
				<li><strong><?php esc_html_e( 'Weekly Executive Digest & Period Comparisons:', 'kartoq-funnel-insights' ); ?></strong> <?php esc_html_e( 'Automated Monday morning summary delivered to your inbox with week-over-week deltas.', 'kartoq-funnel-insights' ); ?></li>
			</ul>
			<p>
				<a href="<?php echo esc_url( 'https://kartoq.pages.dev/#pricing' ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary button-hero">
					<?php esc_html_e( 'View Kartoq Pro Plans', 'kartoq-funnel-insights' ); ?>
				</a>
			</p>
		</div>
		<?php
	}
}
