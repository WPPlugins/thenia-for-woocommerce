<?php
/**
 * «Φόρμα εγγραφής» (PLUGIN_REQUIREMENTS §8): the sign-up popup. Everything
 * it shows and when is decided in the Thenia app and arrives with Thenia's
 * answers (features.signup); nothing is configured here.
 *
 *  - Loaded only while Thenia says it's ON, never on cart/checkout/account
 *    pages; the small script is deferred and waits ~15 seconds (or the
 *    visitor about to leave) — the page itself is never slowed down.
 *  - Only for NEW visitors: never to logged-in customers, to visitors who
 *    came from a Thenia email, or to a browser that has ever completed an
 *    order, logged in or signed up — it then carries the lasting marker
 *    cookie thenia_customer (2 years, the value «1» only: no e-mail, no name,
 *    nothing personal). Checked in the browser, so it works behind page caches.
 *  - The visitor ticks the consent box; the address, the exact consent text
 *    and the page go to Thenia, which answers with what to say (new → «we
 *    sent you the code», known customer, already signed up). The coupon
 *    itself is sent by e-mail, never shown on screen.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Signup {

	const RATE_LIMIT = 5; // sign-ups per IP per hour

	/** «Known customer» marker: a plain flag, never personal data. */
	const KNOWN_COOKIE = 'thenia_customer';
	const KNOWN_YEARS  = 2;

	public static function init() {
		Thenia_Safe::add_action( 'signup', 'rest_api_init', array( __CLASS__, 'routes' ) );
		Thenia_Safe::add_action( 'signup', 'wp_enqueue_scripts', array( __CLASS__, 'scripts' ) );
		// Set whether or not the popup is ON today, so the browsers of past buyers are already marked when it's turned on.
		Thenia_Safe::add_action( 'signup', 'wp_login', array( __CLASS__, 'mark_known' ), 10, 0 );
		Thenia_Safe::add_action( 'signup', 'template_redirect', array( __CLASS__, 'mark_known_after_order' ) );
	}

	/** The marker cookie's settings (pure): the value «1», 2 years, readable by the popup script. */
	public static function known_cookie_args( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		return array(
			'expires'  => $now + self::KNOWN_YEARS * YEAR_IN_SECONDS,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => false,
			'samesite' => 'Lax',
		);
	}

	/** This browser belongs to a known customer — the popup never shows here again. */
	public static function mark_known() {
		if ( headers_sent() || ! Thenia_Consent::allows( 'preferences' ) ) {
			return;
		}
		setcookie( self::KNOWN_COOKIE, '1', self::known_cookie_args() );
		$_COOKIE[ self::KNOWN_COOKIE ] = '1';
	}

	/** The «Thank you» page of a completed order (classic and block checkout land on the same endpoint). */
	public static function mark_known_after_order() {
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			self::mark_known();
		}
	}

	/** The popup as Thenia set it up, or null while it's OFF (never assumed: unknown = off). */
	public static function popup() {
		$f = Thenia_Settings::get( 'features', null );
		return is_array( $f ) && ! empty( $f['signup'] ) && is_array( $f['signup'] ) ? $f['signup'] : null;
	}

	public static function scripts() {
		$popup = self::popup();
		if ( ! $popup || is_user_logged_in() ) {
			return;
		}
		if ( ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
			return;
		}
		wp_enqueue_script( 'thenia-signup', plugins_url( 'assets/thenia-signup.js', THENIA_FILE ), array(), THENIA_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script(
			'thenia-signup',
			'theniaSignup',
			array(
				'endpoint' => esc_url_raw( rest_url( 'thenia/v1/signup' ) ),
				// 1.2.3: «the form was shown» (a count per day and device in Thenia, nothing personal).
				'shown'    => esc_url_raw( rest_url( 'thenia/v1/signup-shown' ) ),
				'popup'    => $popup,
				'consent'  => Thenia_Consent::active(),
				'labels'   => array(
					'name'   => __( 'First name', 'thenia-for-woocommerce' ),
					'email'  => __( 'Email', 'thenia-for-woocommerce' ),
					'close'  => __( 'Close', 'thenia-for-woocommerce' ),
					'error'  => __( 'Something went wrong. Please try again.', 'thenia-for-woocommerce' ),
					'thanks' => __( 'Thank you! Check your inbox shortly for your discount code.', 'thenia-for-woocommerce' ),
					'done'   => __( 'Thank you!', 'thenia-for-woocommerce' ),
				),
			)
		);
	}

	public static function routes() {
		register_rest_route(
			'thenia/v1',
			'/signup',
			array(
				'methods'             => 'POST',
				// Public form (works on cached pages, where a nonce would be stale): a honeypot field and a per-IP limit instead.
				'permission_callback' => Thenia_Safe::permission( 'signup', '__return_true' ),
				'callback'            => Thenia_Safe::rest( 'signup', array( __CLASS__, 'submit' ) ),
			)
		);
		register_rest_route(
			'thenia/v1',
			'/signup-shown',
			array(
				'methods'             => 'POST',
				'permission_callback' => Thenia_Safe::permission( 'signup', '__return_true' ),
				'callback'            => Thenia_Safe::rest( 'signup', array( __CLASS__, 'shown' ) ),
			)
		);
	}

	/** 1.2.3: the popup was shown — counted in Thenia per day and device (mobile/desktop); no cookie, no personal data. */
	public static function shown( WP_REST_Request $request ) {
		if ( ! self::popup() || ! self::within_rate_limit( 'thenia_sh_', 30 ) ) {
			return new WP_REST_Response( null, 204 );
		}
		$device = 'mobile' === $request->get_param( 'device' ) ? 'mobile' : 'desktop';
		Thenia_Client::enqueue( 'signup_shown', array( 'device' => $device ) );
		return new WP_REST_Response( null, 204 );
	}

	public static function submit( WP_REST_Request $request ) {
		$popup = self::popup();
		if ( ! $popup ) {
			return new WP_REST_Response( array( 'outcome' => 'off' ), 403 );
		}
		if ( '' !== (string) $request->get_param( 'website' ) ) {
			return new WP_REST_Response( array( 'outcome' => 'new' ), 200 ); // a bot filled the hidden field — pretend, do nothing
		}
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return new WP_REST_Response( array( 'outcome' => 'invalid' ), 400 );
		}
		if ( true !== $request->get_param( 'consent' ) ) {
			return new WP_REST_Response( array( 'outcome' => 'invalid' ), 400 );
		}
		if ( ! self::within_rate_limit() ) {
			return new WP_REST_Response( array( 'outcome' => 'busy' ), 429 );
		}
		$page = esc_url_raw( (string) $request->get_param( 'page' ) );
		$data = array(
			'email'        => strtolower( $email ),
			'first_name'   => sanitize_text_field( (string) $request->get_param( 'first_name' ) ),
			'consent'      => true,
			// The exact text the visitor saw next to the box — Thenia's own, as sent to this site.
			'consent_text' => isset( $popup['consent_text'] ) ? (string) $popup['consent_text'] : '',
			'page_url'     => 0 === strpos( $page, home_url() ) ? $page : home_url( '/' ),
		);
		// 1.3.1 (#203) At most 4" for the visitor; no answer → kept and sent again (below).
		$answer = Thenia_Client::post( '/api/plugin/signup', $data, 4 );
		if ( is_array( $answer ) && isset( $answer['outcome'] ) && is_string( $answer['outcome'] ) ) {
			if ( 'invalid' !== $answer['outcome'] && 'off' !== $answer['outcome'] ) {
				self::mark_known();
			}
			return new WP_REST_Response( array( 'outcome' => $answer['outcome'] ), 200 );
		}
		// Thenia didn't answer: kept and sent again (the visitor still gets the e-mail, a little later).
		Thenia_Client::enqueue( 'signup', $data, 'signup-' . md5( $data['email'] ) );
		self::mark_known();
		return new WP_REST_Response( array( 'outcome' => 'pending' ), 200 );
	}

	private static function within_rate_limit( $prefix = 'thenia_su_', $limit = self::RATE_LIMIT ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = $prefix . md5( $ip . wp_salt( 'nonce' ) );
		$n   = (int) get_transient( $key );
		if ( $n >= $limit ) {
			return false;
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		return true;
	}
}
