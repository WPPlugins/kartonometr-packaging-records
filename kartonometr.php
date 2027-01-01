<?php
/**
 * Plugin Name: Kartonometr — Packaging Records for WooCommerce
 * Description: Ewidencja opakowań dla WooCommerce (raport pod sprawozdanie BDO)
 * Version: 0.1.0
 * Author: dumbmoneycap67
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: kartonometr-packaging-records
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.2
 * WC tested up to: 11.4
 *
 * @package Kartonometr
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KARTONOMETR_VERSION', '0.1.0' );
define( 'KARTONOMETR_PLUGIN_FILE', __FILE__ );
define( 'KARTONOMETR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'KARTONOMETR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once KARTONOMETR_PLUGIN_DIR . 'includes/class-kartonometr-calculator.php';
require_once KARTONOMETR_PLUGIN_DIR . 'includes/class-kartonometr-admin.php';

/**
 * Declare WooCommerce HPOS compatibility.
 *
 * Kartonometr reads orders exclusively through the WooCommerce order API
 * (wc_get_orders() and order objects), never through wp_posts/postmeta,
 * so it works with both HPOS and legacy order storage.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', KARTONOMETR_PLUGIN_FILE, true );
			// Kartonometr has no cart/checkout/frontend integration at all.
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', KARTONOMETR_PLUGIN_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( is_admin() ) {
			( new Kartonometr_Admin() )->register_hooks();
		}
	}
);
