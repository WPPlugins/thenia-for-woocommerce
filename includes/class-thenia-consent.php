<?php
/**
 * Cookie consent through the WP Consent API (used by Complianz, CookieYes,
 * Cookiebot, GDPR Cookie Consent and others). When the store has such a
 * plugin and the visitor hasn't accepted the category, Thenia sets none of
 * its cookies in it and records no product views. Without a consent plugin
 * everything works as before. The checkout email capture for abandoned
 * carts is not cookie-based and stays as it is (owner decision 9/10).
 *
 * Categories:
 *   thenia_click, thenia_known      → marketing   (email-click attribution, product views)
 *   thenia_customer, thenia_signup_at → preferences (when to show the sign-up form)
 *   product views                   → marketing
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Consent {

	const COOKIES = array(
		'thenia_click'     => array( 'marketing', '30 days', 'Which Thenia email a visit came from, so a later order is credited to it.' ),
		'thenia_known'     => array( 'marketing', '30 days', 'The visitor came from a Thenia email: the sign-up form stays away and product views are reported.' ),
		'thenia_customer'  => array( 'preferences', '2 years', 'A past customer or subscriber: the sign-up form is never shown again.' ),
		'thenia_signup_at' => array( 'preferences', '1 year', 'When the sign-up form was last shown, so it is not shown again too soon.' ),
	);

	public static function init() {
		// Tells the WP Consent API that this plugin follows the visitor's choices.
		Thenia_Safe::add_filter( 'consent', 'wp_consent_api_registered_' . plugin_basename( THENIA_FILE ), '__return_true' );
		Thenia_Safe::add_action( 'consent', 'init', array( __CLASS__, 'register_cookies' ) );
	}

	/** A consent plugin (WP Consent API) is on this site. */
	public static function active() {
		return function_exists( 'wp_has_consent' );
	}

	/** May Thenia use this category for this visitor? Always yes without a consent plugin. */
	public static function allows( $category ) {
		return ! self::active() || (bool) wp_has_consent( $category );
	}

	/** Lists Thenia's cookies in the consent plugin's cookie policy. */
	public static function register_cookies() {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		foreach ( self::COOKIES as $name => $info ) {
			wp_add_cookie_info( $name, 'Thenia for WooCommerce', $info[0], $info[1], $info[2], false, false, false );
		}
	}

	/** For the browser scripts: whether to ask the consent plugin before using a cookie. */
	public static function js_config() {
		return array( 'consent' => self::active() );
	}
}
