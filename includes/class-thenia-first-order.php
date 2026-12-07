<?php
/**
 * The welcome coupon is for a FIRST order only (PLUGIN_REQUIREMENTS §8).
 * Thenia marks it with the meta thenia_first_order = 1; here it is refused,
 * with a friendly message, when the e-mail, the phone or the shipping
 * address has already ordered in this store:
 *   - when the coupon is applied (with what WooCommerce already knows of the customer),
 *   - at checkout, classic and block, with what the customer just typed.
 * Every other coupon is left alone. All checks are local (no call to Thenia).
 */

defined( 'ABSPATH' ) || exit;

class Thenia_First_Order {

	const META = 'thenia_first_order';

	/** Orders that count as «already ordered». */
	const STATUSES = array( 'processing', 'completed', 'on-hold', 'refunded' );

	public static function init() {
		Thenia_Safe::add_filter( 'first_order', 'woocommerce_coupon_is_valid', array( __CLASS__, 'on_apply' ), 20, 2 );
		Thenia_Safe::add_action( 'first_order', 'woocommerce_after_checkout_validation', array( __CLASS__, 'on_classic_checkout' ), 20, 2 );
		Thenia_Safe::add_action( 'first_order', 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'on_block_checkout' ), 20, 1 );
	}

	public static function is_first_order_coupon( $coupon ) {
		if ( is_string( $coupon ) ) {
			$coupon = new WC_Coupon( $coupon );
		}
		return $coupon && is_a( $coupon, 'WC_Coupon' ) && '1' === (string) $coupon->get_meta( self::META );
	}

	public static function message() {
		return __( 'This welcome coupon is for your first order only — it looks like you have ordered from us before.', 'thenia-for-woocommerce' );
	}

	/** Pure: the phone forms worth looking up (as typed, digits only, the last 10 digits with and without +30). */
	public static function phone_variants( $phone ) {
		$phone  = trim( (string) $phone );
		$digits = preg_replace( '/\D+/', '', $phone );
		if ( strlen( $digits ) < 8 ) {
			return array();
		}
		$last10 = substr( $digits, -10 );
		return array_values( array_unique( array_filter( array( $phone, $digits, $last10, '+30' . $last10, '0030' . $last10 ) ) ) );
	}

	/** Has this e-mail, phone or shipping address ordered here before (excluding the order being placed)? */
	public static function ordered_before( $email, $phone, $address_1, $postcode, $exclude_id = 0 ) {
		$base = array(
			'limit'   => 1,
			'return'  => 'ids',
			'status'  => self::STATUSES,
			'exclude' => $exclude_id ? array( (int) $exclude_id ) : array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- wc_get_orders, at most one id, limit 1.
		);
		$email = strtolower( trim( (string) $email ) );
		if ( '' !== $email && wc_get_orders( array_merge( $base, array( 'billing_email' => $email ) ) ) ) {
			return true;
		}
		foreach ( self::phone_variants( $phone ) as $p ) {
			if ( wc_get_orders( array_merge( $base, array( 'billing_phone' => $p ) ) ) ) {
				return true;
			}
		}
		$address_1 = trim( (string) $address_1 );
		$postcode  = trim( (string) $postcode );
		if ( '' !== $address_1 && '' !== $postcode && wc_get_orders( array_merge( $base, array( 'shipping_address_1' => $address_1, 'shipping_postcode' => $postcode ) ) ) ) {
			return true;
		}
		return false;
	}

	/** When the coupon is applied (or the cart re-checks it): with what WooCommerce knows of the customer so far. */
	public static function on_apply( $valid, $coupon ) {
		if ( ! $valid || ! self::is_first_order_coupon( $coupon ) || ! function_exists( 'WC' ) || ! WC()->customer ) {
			return $valid;
		}
		$c = WC()->customer;
		if ( self::ordered_before( $c->get_billing_email(), $c->get_billing_phone(), $c->get_shipping_address_1(), $c->get_shipping_postcode() ) ) {
			// WooCommerce shows an exception's message to the customer.
			throw Thenia_Safe::intend( new Exception( esc_html( self::message() ), 100 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is escaped (esc_html) inside; the wrapper only marks the exception as intended.
		}
		return $valid;
	}

	private static function applied_first_order_codes() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array();
		}
		return array_values( array_filter( WC()->cart->get_applied_coupons(), array( __CLASS__, 'is_first_order_coupon' ) ) );
	}

	/** Classic checkout: with the details just typed. */
	public static function on_classic_checkout( $data, $errors ) {
		$codes = self::applied_first_order_codes();
		if ( empty( $codes ) ) {
			return;
		}
		$ship_elsewhere = ! empty( $data['ship_to_different_address'] );
		$addr = $ship_elsewhere ? ( isset( $data['shipping_address_1'] ) ? $data['shipping_address_1'] : '' ) : ( isset( $data['billing_address_1'] ) ? $data['billing_address_1'] : '' );
		$pc   = $ship_elsewhere ? ( isset( $data['shipping_postcode'] ) ? $data['shipping_postcode'] : '' ) : ( isset( $data['billing_postcode'] ) ? $data['billing_postcode'] : '' );
		if ( self::ordered_before( isset( $data['billing_email'] ) ? $data['billing_email'] : '', isset( $data['billing_phone'] ) ? $data['billing_phone'] : '', $addr, $pc ) ) {
			foreach ( $codes as $code ) {
				WC()->cart->remove_coupon( $code );
			}
			$errors->add( 'thenia_first_order', self::message() );
		}
	}

	/** Block checkout (Store API): the draft order already holds the details; it is excluded from the search. */
	public static function on_block_checkout( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$codes = array_values( array_filter( $order->get_coupon_codes(), array( __CLASS__, 'is_first_order_coupon' ) ) );
		if ( empty( $codes ) ) {
			return;
		}
		$addr = $order->get_shipping_address_1() ? $order->get_shipping_address_1() : $order->get_billing_address_1();
		$pc   = $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode();
		if ( self::ordered_before( $order->get_billing_email(), $order->get_billing_phone(), $addr, $pc, $order->get_id() ) ) {
			if ( WC()->cart ) {
				foreach ( $codes as $code ) {
					WC()->cart->remove_coupon( $code );
				}
			}
			if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				throw Thenia_Safe::intend( new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'thenia_first_order', esc_html( self::message() ), 400 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is escaped (esc_html) inside; the wrapper only marks the exception as intended.
			}
		}
	}
}
