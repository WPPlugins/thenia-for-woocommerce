<?php
/**
 * Orders, the moment they happen: created, every status change, refunds,
 * trashed / deleted / restored. Each order is sent once per request (several
 * saves collapse into one), at the end of it, in WooCommerce's own REST
 * shape (built by its REST controller) — exactly what the webhook sends, so
 * Thenia treats it the same way. No WP-Cron / Action Scheduler involved.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Orders {

	private static $pending = array();
	private static $deleted = array();
	private static $hooked  = false;

	public static function init() {
		foreach ( array( 'woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_order_status_changed', 'woocommerce_order_refunded', 'woocommerce_untrash_order' ) as $hook ) {
			Thenia_Safe::add_action( 'orders', $hook, array( __CLASS__, 'queue_order' ), 20, 1 );
		}
		Thenia_Safe::add_action( 'orders', 'woocommerce_trash_order', array( __CLASS__, 'queue_deleted' ), 20, 1 );
		Thenia_Safe::add_action( 'orders', 'woocommerce_delete_order', array( __CLASS__, 'queue_deleted' ), 20, 1 );
		// Orders stored as posts (no HPOS).
		Thenia_Safe::add_action( 'orders', 'wp_trash_post', array( __CLASS__, 'maybe_post_deleted' ), 20, 1 );
		Thenia_Safe::add_action( 'orders', 'before_delete_post', array( __CLASS__, 'maybe_post_deleted' ), 20, 1 );
		Thenia_Safe::add_action( 'orders', 'untrashed_post', array( __CLASS__, 'maybe_post_restored' ), 20, 1 );
	}

	public static function queue_order( $order_id ) {
		$order_id = absint( $order_id );
		if ( $order_id ) {
			self::$pending[ $order_id ] = true;
			unset( self::$deleted[ $order_id ] );
			self::hook();
		}
	}

	public static function queue_deleted( $order_id ) {
		$order_id = absint( $order_id );
		if ( $order_id ) {
			self::$deleted[ $order_id ] = true;
			unset( self::$pending[ $order_id ] );
			self::hook();
		}
	}

	public static function maybe_post_deleted( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::queue_deleted( $post_id );
		}
	}

	public static function maybe_post_restored( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::queue_order( $post_id );
		}
	}

	private static function hook() {
		if ( ! self::$hooked ) {
			self::$hooked = true;
			Thenia_Safe::add_action( 'orders', 'shutdown', array( __CLASS__, 'send_pending' ), 10 );
		}
	}

	/** Builds and queues the collected orders (Thenia_Client sends them right after). */
	public static function send_pending() {
		// 1.3.1 (#203) A visitor still waiting (block checkout, AJAX): only the order's id now; built and sent by WP-Cron.
		$later = Thenia_Client::visitor_waiting();
		foreach ( array_keys( self::$pending ) as $id ) {
			if ( $later ) {
				Thenia_Client::enqueue_local( 'build_order', array( 'id' => $id ) );
				continue;
			}
			self::queue_payload( $id );
		}
		foreach ( array_keys( self::$deleted ) as $id ) {
			Thenia_Client::enqueue( 'order_deleted', array( 'order_id' => $id ), 'order-deleted-' . $id . '-' . time() );
		}
		self::$pending = array();
		self::$deleted = array();
	}

	/** The order in WooCommerce's REST shape, queued for Thenia. */
	public static function queue_payload( $id ) {
		$payload = self::payload( $id );
		if ( $payload ) {
			Thenia_Client::enqueue( 'order', $payload, 'order-' . $id . '-' . self::fingerprint( $payload ) );
		}
	}

	/** What makes an order «changed» (status, last change, total, coupons): the same order unchanged → the same id. Pure. */
	public static function fingerprint( array $payload ) {
		return md5( wp_json_encode( array( $payload['order']['status'], $payload['order']['date_modified'], $payload['order']['total'], $payload['order']['coupon_lines'] ) ) );
	}

	/**
	 * 1.2.8 Of the payment, only its type leaves the site: cod / bank_transfer / cheque / online (any other method).
	 * Never the method's id, its title or the transaction id. Pure.
	 */
	public static function without_payment_details( $data ) {
		$method = isset( $data['payment_method'] ) ? strtolower( trim( (string) $data['payment_method'] ) ) : '';
		$types  = array(
			'cod'    => 'cod',
			'bacs'   => 'bank_transfer',
			'cheque' => 'cheque',
		);
		unset( $data['payment_method'], $data['payment_method_title'], $data['transaction_id'] );
		$data['payment_type'] = isset( $types[ $method ] ) ? $types[ $method ] : 'online';
		return $data;
	}

	/**
	 * 1.2.9 Of the order's meta_data only the keys Thenia reads leave the site: the checkout's invoice field and VAT
	 * number (the same two patterns as the app's lib/audience/customer-state/order-signals.ts). Every other key — e.g.
	 * what a payment gateway writes there — never does. The line items' own meta is not touched. Pure.
	 */
	public static function only_used_meta( $data ) {
		if ( ! isset( $data['meta_data'] ) || ! is_array( $data['meta_data'] ) ) {
			return $data;
		}
		$kept = array();
		foreach ( $data['meta_data'] as $meta ) {
			$key = is_array( $meta ) && isset( $meta['key'] ) ? $meta['key'] : ( is_object( $meta ) && isset( $meta->key ) ? $meta->key : null );
			if ( is_string( $key ) && self::is_kept_meta_key( $key ) ) {
				$kept[] = $meta;
			}
		}
		$data['meta_data'] = $kept;
		return $data;
	}

	/** 1.2.9 The invoice field or the VAT number of the checkout. Pure. */
	public static function is_kept_meta_key( $key ) {
		return 1 === preg_match( '/^_?billing_(invoice|needs_timologio|timologio|is_invoice|wants_invoice|document_type)$/i', $key )
			|| 1 === preg_match( '/^_?billing_(afm|vat|vat_id|vat_number|tax_id)$/i', $key );
	}

	/** WooCommerce's REST representation of the order + what only the plugin knows (click cookie, cart). */
	public static function payload( $order_id ) {
		// 1.5.3 an order object (the history's pages come loaded in one go) or an id
		$order = is_object( $order_id ) && is_a( $order_id, 'WC_Order' ) ? $order_id : wc_get_order( $order_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || 'shop_order' !== $order->get_type() ) {
			return null;
		}
		if ( ! class_exists( 'WC_REST_Orders_Controller' ) ) {
			return null;
		}
		$controller = new WC_REST_Orders_Controller();
		$request    = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'context', 'view' );
		$response = $controller->prepare_object_for_response( $order, $request );
		$data     = is_a( $response, 'WP_REST_Response' ) ? $response->get_data() : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		unset( $data['_links'] );
		$data = self::without_payment_details( $data );
		$data = self::only_used_meta( $data );
		return array(
			'order'        => $data,
			'thenia_click' => (string) $order->get_meta( '_thenia_click' ),
			'cart_token'   => (string) $order->get_meta( '_thenia_cart_token' ),
		);
	}
}
