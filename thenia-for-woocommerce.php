<?php
/**
 * Plugin Name:       Thenia for WooCommerce
 * Plugin URI:        https://app.thenia.io
 * Description:       Connects your WooCommerce store to Thenia: orders, catalog, coupons, abandoned carts, the sign-up form and browse abandonment, in real time. Every setting lives in the Thenia app.
 * Version:           1.6.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Thenia
 * Text Domain:       thenia-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 7.0
 * WC tested up to:   11.3
 * Requires Plugins:  woocommerce
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * A connector only: it sends the store's data to Thenia and runs the few
 * actions Thenia asks for (coupons). Nothing about sending, texts or
 * discounts is configured here.
 */

defined( 'ABSPATH' ) || exit;

define( 'THENIA_VERSION', '1.6.0' );
define( 'THENIA_FILE', __FILE__ );
define( 'THENIA_DIR', plugin_dir_path( __FILE__ ) );
if ( ! defined( 'THENIA_APP_URL' ) ) {
	define( 'THENIA_APP_URL', 'https://app.thenia.io' );
}

// 1.3.1 (#203) First: every function of the plugin runs through it — if one breaks, only that one stops, never the site.
require_once THENIA_DIR . 'includes/class-thenia-safe.php';
require_once THENIA_DIR . 'includes/class-thenia-settings.php';
require_once THENIA_DIR . 'includes/class-thenia-client.php';
require_once THENIA_DIR . 'includes/class-thenia-logo.php';
require_once THENIA_DIR . 'includes/class-thenia-connect.php';
require_once THENIA_DIR . 'includes/class-thenia-admin.php';
require_once THENIA_DIR . 'includes/class-thenia-orders.php';
require_once THENIA_DIR . 'includes/class-thenia-products.php';
require_once THENIA_DIR . 'includes/class-thenia-cart.php';
require_once THENIA_DIR . 'includes/class-thenia-coupons.php';
// 1.5.4 The names Thenia writes in WooCommerce in the store's language (English only once approved).
require_once THENIA_DIR . 'includes/class-thenia-store-names.php';
require_once THENIA_DIR . 'includes/class-thenia-consent.php';
require_once THENIA_DIR . 'includes/class-thenia-attribution.php';
require_once THENIA_DIR . 'includes/class-thenia-signup.php';
require_once THENIA_DIR . 'includes/class-thenia-browse.php';
require_once THENIA_DIR . 'includes/class-thenia-first-order.php';
// 1.5.0 (product decision 2026-11-22) The store's history, sent by the store itself when Thenia asks.
require_once THENIA_DIR . 'includes/class-thenia-backfill.php';
require_once THENIA_DIR . 'includes/class-thenia-sale-coupons.php';
// 1.4.2 (product decision 2026-11-06) Thenia in WordPress's «Erase / Export Personal Data» tools (wp-admin only).
require_once THENIA_DIR . 'includes/class-thenia-privacy.php';
// 1.3.0 «Οι προτιμήσεις του πελάτη»: loaded ONLY on a request with ?thenia-preferences= — every other page, the
// checkout, the orders and the sync never load it.
if ( isset( $_GET['thenia-preferences'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- a signed key, checked in the class.
	require_once THENIA_DIR . 'includes/class-thenia-preferences.php';
}

// 1.4.0 (#221) Activation: the tables as before, and the one-time welcome to WooCommerce → Thenia while not connected.
register_activation_hook( __FILE__, array( 'Thenia_Connect', 'activated' ) );
register_deactivation_hook( __FILE__, array( 'Thenia_Client', 'deactivate' ) );

add_action( 'before_woocommerce_init', function () {
	try {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', THENIA_FILE, true );
			// 1.5.0 The block-based Cart and Checkout: the checkout e-mail (assets/thenia-checkout.js reads the block's
			// e-mail field too) and the completed order (woocommerce_store_api_checkout_order_processed) both work there.
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', THENIA_FILE, true );
		}
	} catch ( \Throwable $e ) {
		Thenia_Safe::record( 'admin', $e );
	}
} );

// 1.3.1 (#203) Every start-up step through Thenia_Safe::run: a broken one is simply not there; the others and the site go on.
add_action( 'plugins_loaded', function () {
	try {
		load_plugin_textdomain( 'thenia-for-woocommerce', false, dirname( plugin_basename( THENIA_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- the plugin bundles its own Greek translation in /languages.
	} catch ( \Throwable $e ) {
		Thenia_Safe::record( 'admin', $e );
	}
	Thenia_Safe::init();
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Thenia for WooCommerce needs WooCommerce to be active.', 'thenia-for-woocommerce' ) . '</p></div>';
		} );
		return;
	}
	// The client's start-up holds the heartbeat (never switched off); sending itself is the «sync» function, inside it.
	Thenia_Safe::run( 'heartbeat', array( 'Thenia_Client', 'init' ) );
	Thenia_Safe::add_action( 'switches', 'rest_api_init', array( 'Thenia_Safe', 'routes' ) );
	Thenia_Safe::run( 'admin', array( 'Thenia_Connect', 'init' ) );
	Thenia_Safe::run( 'admin', array( 'Thenia_Admin', 'init' ) );
	Thenia_Safe::run( 'coupons', array( 'Thenia_Coupons', 'init' ) );
	Thenia_Safe::run( 'store_names', array( 'Thenia_Store_Names', 'init' ) );
	Thenia_Safe::run( 'consent', array( 'Thenia_Consent', 'init' ) );
	Thenia_Safe::run( 'attribution', array( 'Thenia_Attribution', 'init' ) );
	// Welcome coupons stay first-order-only even if the site is later disconnected.
	Thenia_Safe::run( 'first_order', array( 'Thenia_First_Order', 'init' ) );
	// 1.2.5 The store's «κουπόνια στις προσφορές / στα Flash Sale», at the checkout (the last choices Thenia sent).
	// Its init also holds its own switch's route, so it runs even while the check is off.
	Thenia_Safe::run( 'switches', array( 'Thenia_Sale_Coupons', 'init' ) );
	if ( Thenia_Settings::is_connected() ) {
		Thenia_Safe::run( 'orders', array( 'Thenia_Orders', 'init' ) );
		Thenia_Safe::run( 'products', array( 'Thenia_Products', 'init' ) );
		Thenia_Safe::run( 'cart', array( 'Thenia_Cart', 'init' ) );
		Thenia_Safe::run( 'signup', array( 'Thenia_Signup', 'init' ) );
		Thenia_Safe::run( 'browse', array( 'Thenia_Browse', 'init' ) );
		Thenia_Safe::run( 'privacy', array( 'Thenia_Privacy', 'init' ) );
		Thenia_Safe::run( 'backfill', array( 'Thenia_Backfill', 'init' ) );
		if ( class_exists( 'Thenia_Preferences' ) ) {
			Thenia_Safe::run( 'preferences', array( 'Thenia_Preferences', 'init' ) );
		}
	}
} );
