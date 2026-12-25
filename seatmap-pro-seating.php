<?php
/**
 * Plugin Name:          Seatmap Pro Seating
 * Plugin URI:           https://github.com/sentry-i-am/seatmap-pro-woocommerce
 * Description:          Sell numbered seats with WooCommerce. Buyers choose seats on a Seatmap Pro venue map.
 * Version:              0.1.0
 * Requires at least:    7.1
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Seatmap Pro
 * Author URI:           https://seatmap.pro
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          seatmap-pro-seating
 * WC requires at least: 11.0
 * WC tested up to:      11.4
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating;

defined( 'ABSPATH' ) || exit;

const VERSION          = '0.1.0';
const PLUGIN_FILE      = __FILE__;
const RENDERER_VERSION = '1.76.0';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PLUGIN_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PLUGIN_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		require_once __DIR__ . '/includes/class-api-error.php';
		require_once __DIR__ . '/includes/class-api.php';
		require_once __DIR__ . '/includes/class-settings.php';
		require_once __DIR__ . '/includes/class-product.php';
		require_once __DIR__ . '/includes/class-holds.php';
		require_once __DIR__ . '/includes/class-cart.php';
		require_once __DIR__ . '/includes/class-orders.php';

		add_filter(
			'woocommerce_integrations',
			static function ( $integrations ) {
				$integrations[] = Settings::class;
				return $integrations;
			}
		);
		Product::register();
		Cart::register();
		Orders::register();
	}
);
