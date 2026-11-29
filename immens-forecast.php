<?php
/**
 * Plugin Name:       Immens Forecast â€“ Sales & Time Series Forecasting
 * Plugin URI:        https://studioimmens.com/plugins/immens-forecast
 * Description:       Forecast sales and time series (WooCommerce or custom datasets) with an offline baseline model or any external forecasting endpoint you connect.
 * Version:           0.1.3
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Studio Immens
 * Author URI:        https://studioimmens.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       immens-forecast
 * Domain Path:       /languages
 * WC requires at least: 7.0
 * WC tested up to:   10.9
 *
 * @package ImmensForecast
 */

defined( 'ABSPATH' ) || exit;

define( 'IMMENS_FORECAST_VERSION', '0.1.3' );
define( 'IMMENS_FORECAST_FILE', __FILE__ );
define( 'IMMENS_FORECAST_PATH', plugin_dir_path( __FILE__ ) );
define( 'IMMENS_FORECAST_URL', plugin_dir_url( __FILE__ ) );

require_once IMMENS_FORECAST_PATH . 'includes/Autoloader.php';
ImmensForecast\Autoloader::register( 'ImmensForecast\\', IMMENS_FORECAST_PATH . 'includes' );

add_action(
	'admin_enqueue_scripts',
	static function () {
		$page = isset( $_GET['page'] ) ? (string) $_GET['page'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page slug check.
		if ( 0 !== strpos( $page, 'immens-forecast' ) ) {
			return;
		}
		wp_enqueue_style( 'immens-forecast-admin', IMMENS_FORECAST_URL . 'assets/admin.css', array(), IMMENS_FORECAST_VERSION );
	}
);

add_filter(
	'immens_forecast_admin_menu',
	static function ( $items ) {
		$items[] = array(
			'title'    => __( 'Google Analytics 4', 'immens-forecast' ),
			'slug'     => 'immens-forecast-ga4',
			'callback' => array( 'ImmensForecast\\Admin\\Ga4Settings', 'render' ),
		);
		$items[] = array(
			'title'    => __( 'Dettaglio tecnico', 'immens-forecast' ),
			'slug'     => 'immens-forecast-advanced',
			'callback' => array( 'ImmensForecast\\Admin\\Page', 'render_forecast' ),
		);
		return $items;
	}
);

add_action( 'admin_menu', array( 'ImmensForecast\\Admin\\Ga4Settings', 'register' ) );

register_activation_hook( __FILE__, array( 'ImmensForecast\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ImmensForecast\\Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		ImmensForecast\Plugin::instance()->boot();
	}
);

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', IMMENS_FORECAST_FILE, true );
		}
	}
);
