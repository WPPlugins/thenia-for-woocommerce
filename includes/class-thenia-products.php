<?php
/**
 * Catalog & prices (PLUGIN_REQUIREMENTS §2): product created / updated /
 * trashed / restored, stock changes (variations count for their parent), and
 * the start/end of WooCommerce scheduled sales (applied by its own cron with
 * no product.updated webhook). Sent in WooCommerce's REST shape with the
 * store's price-display settings, so Thenia computes final prices the same
 * way as its sync. Only when Thenia uses it for this store (features.catalog).
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Products {

	private static $pending = array();
	private static $hooked  = false;

	public static function init() {
		Thenia_Safe::add_action( 'products', 'woocommerce_new_product', array( __CLASS__, 'queue' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'woocommerce_update_product', array( __CLASS__, 'queue' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'woocommerce_product_set_stock_status', array( __CLASS__, 'queue' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'woocommerce_variation_set_stock_status', array( __CLASS__, 'queue_variation' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'woocommerce_update_product_variation', array( __CLASS__, 'queue_variation' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'woocommerce_new_product_variation', array( __CLASS__, 'queue_variation' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'wc_after_products_starting_sales', array( __CLASS__, 'queue_many' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'wc_after_products_ending_sales', array( __CLASS__, 'queue_many' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'trashed_post', array( __CLASS__, 'maybe_post' ), 20, 1 );
		Thenia_Safe::add_action( 'products', 'untrashed_post', array( __CLASS__, 'maybe_post' ), 20, 1 );
	}

	public static function queue( $product_id ) {
		if ( ! Thenia_Settings::feature( 'catalog' ) ) {
			return;
		}
		$product_id = absint( $product_id );
		if ( $product_id ) {
			self::$pending[ $product_id ] = true;
			if ( ! self::$hooked ) {
				self::$hooked = true;
				Thenia_Safe::add_action( 'products', 'shutdown', array( __CLASS__, 'send_pending' ), 10 );
			}
		}
	}

	public static function queue_variation( $variation_id ) {
		$parent = wp_get_post_parent_id( $variation_id );
		self::queue( $parent ? $parent : $variation_id );
	}

	public static function queue_many( $ids ) {
		foreach ( (array) $ids as $id ) {
			$parent = wp_get_post_parent_id( $id );
			self::queue( $parent ? $parent : $id );
		}
	}

	public static function maybe_post( $post_id ) {
		if ( 'product' === get_post_type( $post_id ) ) {
			self::queue( $post_id );
		}
	}

	public static function send_pending() {
		// 1.3.1 (#203) A visitor still waiting (a stock change at the checkout): only the ids now; built by WP-Cron.
		if ( Thenia_Client::visitor_waiting() ) {
			foreach ( array_keys( self::$pending ) as $id ) {
				Thenia_Client::enqueue_local( 'build_product', array( 'id' => $id ) );
			}
			self::$pending = array();
			return;
		}
		self::queue_products( array_keys( self::$pending ) );
		self::$pending = array();
	}

	/** The products in WooCommerce's REST shape, queued for Thenia (20 per event). */
	/**
	 * 1.5.0 `$type` «backfill_products» for the history (class-thenia-backfill.php), with its request id (`$request`):
	 * a page of the import is never «new» in Thenia.
	 */
	public static function queue_products( array $ids, $type = 'products', $request = null ) {
		$products = array();
		foreach ( $ids as $id ) {
			$p = self::rest_shape( $id );
			if ( $p ) {
				$products[] = $p;
			}
		}
		if ( empty( $products ) ) {
			return;
		}
		foreach ( array_chunk( $products, 20 ) as $chunk ) {
			$data = array( 'products' => $chunk, 'price_settings' => self::price_settings() );
			if ( 'backfill_products' === $type && is_string( $request ) ) {
				$data['request'] = $request;
			}
			Thenia_Client::enqueue( 'backfill_products' === $type ? 'backfill_products' : 'products', $data );
		}
	}

	private static function rest_shape( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || ! class_exists( 'WC_REST_Products_Controller' ) ) {
			return null;
		}
		$controller = new WC_REST_Products_Controller();
		$request    = new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() );
		$request->set_param( 'context', 'view' );
		$response = $controller->prepare_object_for_response( $product, $request );
		$data     = is_a( $response, 'WP_REST_Response' ) ? $response->get_data() : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		unset( $data['_links'], $data['meta_data'] );
		// A trashed product is no longer visible to anyone.
		if ( 'trash' === get_post_status( $product_id ) ) {
			$data['status'] = 'trash';
		}
		return $data;
	}

	/** The same three settings Thenia's sync reads over REST (tax entry/display, standard rate). */
	public static function price_settings() {
		$rate = null;
		if ( class_exists( 'WC_Tax' ) ) {
			$rates = WC_Tax::get_rates_for_tax_class( '' );
			if ( ! empty( $rates ) ) {
				$first = reset( $rates );
				$rate  = isset( $first->tax_rate ) ? (float) $first->tax_rate : null;
			}
		}
		return array(
			'prices_include_tax'    => 'yes' === get_option( 'woocommerce_prices_include_tax' ),
			'tax_display_incl'      => 'incl' === get_option( 'woocommerce_tax_display_shop' ),
			'standard_rate_percent' => $rate,
		);
	}
}
