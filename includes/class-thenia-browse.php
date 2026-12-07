<?php
/**
 * Εγκαταλελειμμένη περιήγηση (PLUGIN_REQUIREMENTS §9): product pages a KNOWN
 * visitor looked at for a while — a logged-in customer, or a visitor who came
 * from a Thenia email (the thenia_click cookie). Anonymous browsing is never
 * reported. Thenia decides whether and when an email goes out.
 *
 * On product pages a tiny deferred script counts the seconds the page is
 * actually visible; once the threshold Thenia set is reached it reports the
 * view once. Nothing runs for anonymous visitors (checked in the browser,
 * so cached pages work too).
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Browse {

	public static function init() {
		Thenia_Safe::add_action( 'browse', 'rest_api_init', array( __CLASS__, 'routes' ) );
		Thenia_Safe::add_action( 'browse', 'wp_enqueue_scripts', array( __CLASS__, 'scripts' ) );
	}

	/** Only while Thenia says so (unknown = off). */
	public static function enabled() {
		$f = Thenia_Settings::get( 'features', null );
		return is_array( $f ) && ! empty( $f['browse'] );
	}

	public static function min_seconds() {
		$f = Thenia_Settings::get( 'features', null );
		$n = is_array( $f ) && isset( $f['browse_min_seconds'] ) ? (int) $f['browse_min_seconds'] : 30;
		return max( 5, min( 600, $n ) );
	}

	public static function scripts() {
		if ( ! self::enabled() || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		wp_enqueue_script( 'thenia-browse', plugins_url( 'assets/thenia-browse.js', THENIA_FILE ), array(), THENIA_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script(
			'thenia-browse',
			'theniaBrowse',
			array(
				'endpoint'   => esc_url_raw( rest_url( 'thenia/v1/view' ) ),
				'product'    => (int) get_queried_object_id(),
				'minSeconds' => self::min_seconds(),
				'consent'    => Thenia_Consent::active(),
				// Logged-in visitors only: identifies them to the REST call (WordPress drops the login without it).
				'nonce'      => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			)
		);
	}

	public static function routes() {
		register_rest_route(
			'thenia/v1',
			'/view',
			array(
				'methods'             => 'POST',
				'permission_callback' => Thenia_Safe::permission( 'browse', '__return_true' ), // who the visitor is, is checked below
				'callback'            => Thenia_Safe::rest( 'browse', array( __CLASS__, 'view' ) ),
			)
		);
	}

	public static function view( WP_REST_Request $request ) {
		if ( ! self::enabled() ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}
		// A consent plugin and no «marketing» consent: the view is not recorded.
		if ( ! Thenia_Consent::allows( 'marketing' ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 200 );
		}
		$product_id = (int) $request->get_param( 'product' );
		$seconds    = (int) $request->get_param( 'seconds' );
		$product    = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product || $seconds < self::min_seconds() ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		$email = '';
		if ( is_user_logged_in() ) {
			$user  = wp_get_current_user();
			$email = $user && $user->user_email ? strtolower( $user->user_email ) : '';
		}
		$click = isset( $_COOKIE[ Thenia_Attribution::COOKIE ] ) ? Thenia_Attribution::clean( sanitize_text_field( wp_unslash( $_COOKIE[ Thenia_Attribution::COOKIE ] ) ) ) : '';
		if ( '' === $email && '' === $click ) {
			return new WP_REST_Response( array( 'ok' => false ), 200 ); // anonymous — never reported
		}
		// Already in the cart: that's the cart's business, not browsing.
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $line ) {
				if ( (int) $line['product_id'] === $product_id ) {
					return new WP_REST_Response( array( 'ok' => true ), 200 );
				}
			}
		}
		$who = '' !== $email ? $email : $click;
		Thenia_Client::enqueue(
			'product_view',
			array(
				'product_id'   => $product_id,
				'seconds'      => min( $seconds, 3600 ),
				'email'        => $email,
				'thenia_click' => $click,
			),
			// One report per visitor, product and hour.
			'view-' . md5( $who . '|' . $product_id . '|' . gmdate( 'YmdH' ) )
		);
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
