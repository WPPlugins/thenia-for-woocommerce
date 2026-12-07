<?php
/**
 * Exact attribution (PLUGIN_REQUIREMENTS §5): a visitor who arrives from a
 * Thenia e-mail click carries ?thenia_c=<click token>; it's kept as the
 * thenia_click cookie (30 days, first-party, HttpOnly) and put on the order
 * they place, which is reported to Thenia with it.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Attribution {

	const COOKIE = 'thenia_click';
	const KNOWN  = 'thenia_known';
	const DAYS   = 30;

	public static function init() {
		Thenia_Safe::add_action( 'attribution', 'init', array( __CLASS__, 'capture' ), 1 );
		Thenia_Safe::add_action( 'attribution', 'woocommerce_checkout_create_order', array( __CLASS__, 'stamp' ), 20, 1 );
		Thenia_Safe::add_action( 'attribution', 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'stamp' ), 20, 1 );
	}

	/** Pure: the token if it looks like one of ours. */
	public static function clean( $raw ) {
		$raw = (string) $raw;
		return preg_match( '/^[A-Za-z0-9._-]{8,300}$/', $raw ) ? $raw : '';
	}

	public static function capture() {
		if ( empty( $_GET['thenia_c'] ) || is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification -- a landing parameter, not a form.
			return;
		}
		$token = self::clean( sanitize_text_field( wp_unslash( $_GET['thenia_c'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		// A consent plugin and no «marketing» consent: no cookie (WP Consent API — class-thenia-consent.php).
		if ( '' === $token || headers_sent() || ! Thenia_Consent::allows( 'marketing' ) ) {
			return;
		}
		setcookie( self::COOKIE, $token, array( 'expires' => time() + self::DAYS * DAY_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		$_COOKIE[ self::COOKIE ] = $token;
		// A marker the browser can read (no token in it): «came from a Thenia email» — the sign-up
		// popup stays away and product views are reported, even on cached pages.
		setcookie( self::KNOWN, '1', array( 'expires' => time() + self::DAYS * DAY_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => false, 'samesite' => 'Lax' ) );
	}

	public static function stamp( $order ) {
		$token = isset( $_COOKIE[ self::COOKIE ] ) ? self::clean( sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) ) : '';
		if ( '' !== $token && $order && is_a( $order, 'WC_Order' ) ) {
			$order->update_meta_data( '_thenia_click', $token );
		}
	}
}
