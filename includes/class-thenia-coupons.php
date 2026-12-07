<?php
/**
 * 1.6.0 The only changes Thenia makes inside the store, made here by the plugin itself (WordPress.org review,
 * 2026-12-03): the WooCommerce key Thenia gets is read-only, so Thenia cannot change anything in the store through
 * WooCommerce's REST API. Everything Thenia needs to write goes through ONE signed route, POST /wp-json/thenia/v1/actions,
 * which runs a short, closed list of actions with WooCommerce's own objects (no REST replay, no user switching):
 *
 *  - coupon_create        a new coupon of Thenia's (it must carry Thenia's thenia_send_id meta; always «individual use»);
 *  - coupon_multi_use     one of Thenia's coupons made usable by any email, any number of times (a season's code);
 *  - coupon_delete        one of Thenia's coupons deleted;
 *  - coupon_delete_many   up to 100 of Thenia's coupons deleted;
 *  - shipping_add         a «Free shipping — requires a coupon» method added to one shipping zone (remembered here);
 *  - shipping_delete      one such method removed — only one this plugin added.
 *
 * A coupon that is not Thenia's (no thenia_send_id meta), any other shipping method, any zone itself, and anything else
 * (settings, users, plugins, orders, products, code) is never touched: there is no action for it. Every call must be
 * signed with this store's secret within 5 minutes (Thenia_Client::verify).
 *
 * Until 1.5.6: the signed /thenia/v1/wc route replayed WooCommerce REST calls for coupons and shipping zones as the
 * admin who connected the store. Removed in 1.6.0.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Coupons {

	/** At most this many coupons in one coupon_delete_many (WooCommerce's own batch limit). */
	const BATCH_LIMIT = 100;

	/** Thenia's coupons carry this meta (the app's lib/coupons/woo.ts isTheniaCoupon). */
	const OWN_META = 'thenia_send_id';

	/** Thenia_Settings key: the instance ids of the shipping methods this plugin added. */
	const OWN_SHIPPING = 'own_shipping';

	public static function init() {
		Thenia_Safe::add_action( 'coupons', 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'thenia/v1',
			'/actions',
			array(
				'methods'             => 'POST',
				'permission_callback' => Thenia_Safe::permission( 'coupons', array( __CLASS__, 'signed' ) ),
				'callback'            => Thenia_Safe::rest( 'coupons', array( __CLASS__, 'run' ) ),
			)
		);
	}

	/** Only Thenia, with this store's secret, within 5 minutes. */
	public static function signed( WP_REST_Request $request ) {
		if ( ! Thenia_Settings::is_connected() || (int) $request->get_header( 'x_thenia_store' ) !== Thenia_Settings::store_id() ) {
			return false;
		}
		return Thenia_Client::verify( Thenia_Settings::secret(), $request->get_header( 'x_thenia_timestamp' ), $request->get_header( 'x_thenia_signature' ), $request->get_body() );
	}

	/** Pure: the closed list of actions. */
	public static function actions() {
		return array( 'coupon_create', 'coupon_multi_use', 'coupon_delete', 'coupon_delete_many', 'shipping_add', 'shipping_delete' );
	}

	/** The answer: always HTTP 200 with the action's own status and body (the app reads them as WooCommerce's). */
	private static function out( $status, $body ) {
		return new WP_REST_Response( array( 'status' => (int) $status, 'body' => $body ), 200 );
	}

	private static function fail( $status, $code ) {
		return self::out( $status, array( 'code' => $code ) );
	}

	public static function run( WP_REST_Request $request ) {
		$in     = json_decode( $request->get_body(), true );
		$action = is_array( $in ) && isset( $in['action'] ) ? (string) $in['action'] : '';
		if ( ! in_array( $action, self::actions(), true ) ) {
			return self::fail( 400, 'thenia_bad_call' );
		}
		$args = isset( $in['args'] ) && is_array( $in['args'] ) ? $in['args'] : array();
		switch ( $action ) {
			case 'coupon_create':
				return self::coupon_create( isset( $args['coupon'] ) && is_array( $args['coupon'] ) ? $args['coupon'] : array() );
			case 'coupon_multi_use':
				return self::coupon_multi_use( isset( $args['id'] ) ? (int) $args['id'] : 0 );
			case 'coupon_delete':
				return self::coupon_delete( isset( $args['id'] ) ? (int) $args['id'] : 0 );
			case 'coupon_delete_many':
				return self::coupon_delete_many( isset( $args['ids'] ) && is_array( $args['ids'] ) ? $args['ids'] : array() );
			case 'shipping_add':
				return self::shipping_add( isset( $args['zone_id'] ) ? (int) $args['zone_id'] : -1, isset( $args['title'] ) ? (string) $args['title'] : '' );
			default:
				return self::shipping_delete( isset( $args['zone_id'] ) ? (int) $args['zone_id'] : -1, isset( $args['instance_id'] ) ? (int) $args['instance_id'] : 0 );
		}
	}

	// ---- Coupons.

	/** Pure: the value of one meta in a REST-shaped meta_data list, '' when absent. */
	public static function meta_value( $meta, $key ) {
		if ( ! is_array( $meta ) ) {
			return '';
		}
		foreach ( $meta as $m ) {
			if ( is_array( $m ) && isset( $m['key'], $m['value'] ) && $key === $m['key'] && is_scalar( $m['value'] ) ) {
				return (string) $m['value'];
			}
		}
		return '';
	}

	/** Pure: integer ids, positive only. */
	private static function ids( $list ) {
		return is_array( $list ) ? array_values( array_filter( array_map( 'intval', $list ), function ( $id ) {
			return $id > 0;
		} ) ) : array();
	}

	/** One of Thenia's coupons, or null (not a coupon, or not Thenia's). */
	private static function own_coupon( $id ) {
		if ( $id <= 0 || 'shop_coupon' !== get_post_type( $id ) ) {
			return null;
		}
		$coupon = new WC_Coupon( $id );
		if ( ! $coupon->get_id() || '' === (string) $coupon->get_meta( self::OWN_META ) ) {
			return null;
		}
		return $coupon;
	}

	/** The coupon in WooCommerce's REST shape — only the fields Thenia reads. */
	private static function coupon_data( WC_Coupon $coupon ) {
		$meta = array();
		foreach ( $coupon->get_meta_data() as $m ) {
			$d = $m->get_data();
			if ( 0 === strpos( (string) $d['key'], 'thenia_' ) ) {
				$meta[] = array( 'key' => $d['key'], 'value' => $d['value'] );
			}
		}
		$expires = $coupon->get_date_expires();
		return array(
			'id'                   => $coupon->get_id(),
			'code'                 => $coupon->get_code(),
			'usage_count'          => $coupon->get_usage_count(),
			'usage_limit'          => $coupon->get_usage_limit() ? $coupon->get_usage_limit() : null,
			'usage_limit_per_user' => $coupon->get_usage_limit_per_user() ? $coupon->get_usage_limit_per_user() : null,
			'email_restrictions'   => $coupon->get_email_restrictions(),
			'individual_use'       => $coupon->get_individual_use(),
			'date_expires'         => $expires ? $expires->date( 'Y-m-d\TH:i:s' ) : null,
			'date_expires_gmt'     => $expires ? gmdate( 'Y-m-d\TH:i:s', $expires->getTimestamp() ) : null,
			'meta_data'            => $meta,
		);
	}

	/** A new coupon of Thenia's. Only the fields below are read; every other field of the request is ignored. */
	public static function coupon_create( $c ) {
		$send_id = self::meta_value( isset( $c['meta_data'] ) ? $c['meta_data'] : null, self::OWN_META );
		$code    = isset( $c['code'] ) ? wc_format_coupon_code( (string) $c['code'] ) : '';
		$type    = isset( $c['discount_type'] ) ? (string) $c['discount_type'] : '';
		if ( '' === $send_id || '' === $code || ! in_array( $type, array( 'percent', 'fixed_cart' ), true ) || ! isset( $c['amount'] ) || ! is_scalar( $c['amount'] ) ) {
			return self::fail( 400, 'thenia_bad_call' );
		}
		if ( wc_get_coupon_id_by_code( $code ) ) {
			return self::fail( 400, 'woocommerce_rest_coupon_code_already_exists' );
		}
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( wc_format_decimal( (string) $c['amount'] ) );
		$coupon->set_individual_use( true );
		if ( isset( $c['usage_limit'] ) ) {
			$coupon->set_usage_limit( absint( $c['usage_limit'] ) );
		}
		if ( isset( $c['usage_limit_per_user'] ) ) {
			$coupon->set_usage_limit_per_user( absint( $c['usage_limit_per_user'] ) );
		}
		if ( isset( $c['email_restrictions'] ) && is_array( $c['email_restrictions'] ) ) {
			$coupon->set_email_restrictions( array_values( array_filter( array_map( 'sanitize_email', array_map( 'strval', $c['email_restrictions'] ) ) ) ) );
		}
		if ( ! empty( $c['date_expires'] ) && is_string( $c['date_expires'] ) ) {
			$coupon->set_date_expires( $c['date_expires'] );
		}
		if ( isset( $c['description'] ) && is_string( $c['description'] ) ) {
			$description = sanitize_textarea_field( $c['description'] );
			$coupon->set_description( Thenia_Store_Names::english_now() ? Thenia_Store_Names::coupon_description( $description ) : $description );
		}
		if ( isset( $c['free_shipping'] ) ) {
			$coupon->set_free_shipping( (bool) $c['free_shipping'] );
		}
		if ( isset( $c['product_ids'] ) ) {
			$coupon->set_product_ids( self::ids( $c['product_ids'] ) );
		}
		if ( isset( $c['excluded_product_ids'] ) ) {
			$coupon->set_excluded_product_ids( self::ids( $c['excluded_product_ids'] ) );
		}
		if ( isset( $c['minimum_amount'] ) && is_scalar( $c['minimum_amount'] ) ) {
			$coupon->set_minimum_amount( wc_format_decimal( (string) $c['minimum_amount'] ) );
		}
		if ( isset( $c['exclude_sale_items'] ) ) {
			$coupon->set_exclude_sale_items( (bool) $c['exclude_sale_items'] );
		}
		foreach ( (array) $c['meta_data'] as $m ) {
			if ( is_array( $m ) && isset( $m['key'], $m['value'] ) && is_string( $m['key'] ) && 0 === strpos( $m['key'], 'thenia_' ) && is_scalar( $m['value'] ) ) {
				$coupon->update_meta_data( sanitize_key( $m['key'] ), sanitize_text_field( (string) $m['value'] ) );
			}
		}
		$coupon->save();
		if ( ! $coupon->get_id() ) {
			return self::fail( 500, 'thenia_not_saved' );
		}
		return self::out( 201, self::coupon_data( $coupon ) );
	}

	/** One of Thenia's coupons: any email, no usage limit (WooCommerce reads 0 as «no limit»). */
	public static function coupon_multi_use( $id ) {
		$coupon = self::own_coupon( $id );
		if ( ! $coupon ) {
			return self::fail( 404, 'thenia_not_found' );
		}
		$coupon->set_usage_limit( 0 );
		$coupon->set_usage_limit_per_user( 0 );
		$coupon->set_email_restrictions( array() );
		$coupon->save();
		// Read back from the store (the saved object can still answer the old email list).
		return self::out( 200, self::coupon_data( new WC_Coupon( $coupon->get_id() ) ) );
	}

	/** One of Thenia's coupons, deleted for good. */
	public static function coupon_delete( $id ) {
		$coupon = self::own_coupon( $id );
		if ( ! $coupon ) {
			return self::fail( 404, 'thenia_not_found' );
		}
		$data = self::coupon_data( $coupon );
		$coupon->delete( true );
		return self::out( 200, $data );
	}

	/** Up to 100 of Thenia's coupons, deleted for good — answered in WooCommerce's batch shape ({ delete: [...] }). */
	public static function coupon_delete_many( $ids ) {
		$ids = self::ids( $ids );
		if ( count( $ids ) > self::BATCH_LIMIT ) {
			return self::fail( 400, 'thenia_bad_call' );
		}
		$out = array();
		foreach ( $ids as $id ) {
			$coupon = self::own_coupon( $id );
			if ( ! $coupon ) {
				$out[] = array( 'id' => $id, 'error' => array( 'code' => 'thenia_not_found' ) );
				continue;
			}
			$coupon->delete( true );
			$out[] = array( 'id' => $id );
		}
		return self::out( 200, array( 'delete' => $out ) );
	}

	// ---- Free shipping with a coupon («Δωρεάν μεταφορικά μαζί με την έκπτωση»).

	/** The instance ids of the shipping methods this plugin added. */
	public static function own_shipping() {
		$own = Thenia_Settings::get( self::OWN_SHIPPING, array() );
		return is_array( $own ) ? array_values( array_map( 'intval', $own ) ) : array();
	}

	/** A «Free shipping — requires a valid free shipping coupon» method added to one zone; the zone itself is not changed. */
	public static function shipping_add( $zone_id, $title ) {
		$title = sanitize_text_field( $title );
		if ( $zone_id < 0 || '' === $title || strlen( $title ) > 100 ) {
			return self::fail( 400, 'thenia_bad_call' );
		}
		$zone = WC_Shipping_Zones::get_zone( $zone_id );
		if ( ! $zone ) {
			return self::fail( 404, 'thenia_not_found' );
		}
		$instance_id = (int) $zone->add_shipping_method( 'free_shipping' );
		$method      = $instance_id ? WC_Shipping_Zones::get_shipping_method( $instance_id ) : false;
		if ( ! $method ) {
			return self::fail( 500, 'thenia_not_saved' );
		}
		$method->init_instance_settings();
		$settings             = $method->instance_settings;
		$settings['title']    = Thenia_Store_Names::english_now() ? Thenia_Store_Names::shipping_title( $title ) : $title;
		$settings['requires'] = 'coupon';
		update_option( $method->get_instance_option_key(), $settings, 'yes' );
		$own   = self::own_shipping();
		$own[] = $instance_id;
		Thenia_Settings::set( array( self::OWN_SHIPPING => array_values( array_unique( $own ) ) ) );
		return self::out(
			201,
			array(
				'instance_id' => $instance_id,
				'method_id'   => 'free_shipping',
				'enabled'     => true,
				'settings'    => array(
					'title'    => array( 'value' => $settings['title'] ),
					'requires' => array( 'value' => 'coupon' ),
				),
			)
		);
	}

	/** One method this plugin added, removed from its zone. Any other method is never touched. */
	public static function shipping_delete( $zone_id, $instance_id ) {
		if ( $zone_id < 0 || $instance_id <= 0 || ! in_array( $instance_id, self::own_shipping(), true ) ) {
			return self::fail( 404, 'thenia_not_found' );
		}
		$zone = WC_Shipping_Zones::get_zone( $zone_id );
		if ( ! $zone ) {
			return self::fail( 404, 'thenia_not_found' );
		}
		$in_zone = false;
		foreach ( $zone->get_shipping_methods( false ) as $method ) {
			if ( (int) $method->instance_id === $instance_id ) {
				$in_zone = true;
			}
		}
		if ( ! $in_zone ) {
			return self::fail( 404, 'thenia_not_found' );
		}
		$zone->delete_shipping_method( $instance_id );
		Thenia_Settings::set( array( self::OWN_SHIPPING => array_values( array_diff( self::own_shipping(), array( $instance_id ) ) ) ) );
		return self::out( 200, array( 'instance_id' => $instance_id ) );
	}
}
