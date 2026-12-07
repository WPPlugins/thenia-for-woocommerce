<?php
/**
 * Abandoned carts before checkout (PLUGIN_REQUIREMENTS §3):
 *  1. the checkout e-mail is kept as soon as it's typed (classic and block
 *     checkout alike) — no box, no notice; a customer who doesn't want the
 *     reminder unsubscribes from the e-mail itself;
 *  2. the cart's contents on every change, with a stable cart token;
 *  3. a signed, expiring recovery link that refills the cart on any device;
 *  4. the «completed» signal (cart token + order id) at checkout;
 *  5. pending/failed orders keep arriving as orders — Thenia joins the two.
 * Everything is decided in the Thenia app: capture runs only while the
 * store's Εγκαταλελειμμένο καλάθι automation is ON there (features.carts,
 * learnt from Thenia's answers); this only reports.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Cart {

	const RECOVERY_DAYS = 7;

	private static $dirty = false;

	public static function init() {
		Thenia_Safe::add_action( 'cart', 'rest_api_init', array( __CLASS__, 'routes' ) );
		Thenia_Safe::add_action( 'cart', 'wp_enqueue_scripts', array( __CLASS__, 'scripts' ) );
		Thenia_Safe::add_action( 'cart_recover', 'template_redirect', array( __CLASS__, 'maybe_recover' ), 5 );
		foreach ( array( 'woocommerce_add_to_cart', 'woocommerce_cart_item_removed', 'woocommerce_after_cart_item_quantity_update', 'woocommerce_cart_item_restored' ) as $hook ) {
			Thenia_Safe::add_action( 'cart', $hook, array( __CLASS__, 'mark_dirty' ), 20 );
		}
		Thenia_Safe::add_action( 'cart', 'woocommerce_checkout_order_processed', array( __CLASS__, 'completed_classic' ), 20, 1 );
		Thenia_Safe::add_action( 'cart', 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'completed' ), 20, 1 );
	}

	/** Only when Thenia says the store's abandoned-cart automation is ON (never assumed: unknown = off). */
	public static function enabled() {
		$f = Thenia_Settings::get( 'features', null );
		return is_array( $f ) && ! empty( $f['carts'] );
	}

	/** Known abandoned-cart plugins that would send a second reminder. */
	/**
	 * Other abandoned-cart tools active on this site — by the plugin's folder,
	 * so a renamed main file still counts; network-activated plugins too.
	 * Sent with the heartbeat: Thenia then names them before its own cart
	 * emails go on, and asks the owner to switch theirs off.
	 */
	public static function other_cart_tools() {
		$known = array(
			'cartflows'                                   => 'CartFlows',
			'cartflows-pro'                               => 'CartFlows',
			'woo-cart-abandonment-recovery'               => 'WooCommerce Cart Abandonment Recovery',
			'woocommerce-abandoned-cart'                  => 'Abandoned Cart Lite',
			'woocommerce-abandon-cart-pro'                => 'Abandoned Cart Pro',
			'retainful-next-order-coupon-for-woocommerce' => 'Retainful',
			'klaviyo'                                     => 'Klaviyo',
			'omnisend-connect'                            => 'Omnisend',
			'omnisend'                                    => 'Omnisend',
			'mailchimp-for-woocommerce'                   => 'Mailchimp for WooCommerce',
			'mailpoet'                                    => 'MailPoet',
			'yith-woocommerce-recover-abandoned-cart'     => 'YITH Recover Abandoned Cart',
			'yith-woocommerce-recover-abandoned-cart-premium' => 'YITH Recover Abandoned Cart',
			'abandoned-cart-for-woocommerce'              => 'Abandoned Cart for WooCommerce',
			'wp-marketing-automations'                    => 'FunnelKit Automations',
			'automatewoo'                                 => 'AutomateWoo',
			'mailin'                                      => 'Brevo',
			'woocommerce-sendinblue-newsletter-subscription' => 'Brevo for WooCommerce',
			'activecampaign-for-woocommerce'              => 'ActiveCampaign for WooCommerce',
		);
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$found = array();
		foreach ( $active as $file ) {
			$folder = strtolower( (string) strtok( (string) $file, '/' ) );
			if ( isset( $known[ $folder ] ) && ! in_array( $known[ $folder ], $found, true ) ) {
				$found[] = $known[ $folder ];
			}
		}
		return $found;
	}

	public static function scripts() {
		if ( ! self::enabled() || ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		// 1.5.6 (WordPress.org review) Only with the shopper's own WooCommerce session: the key below is that session's.
		$key = self::session_key();
		if ( '' === $key ) {
			return;
		}
		wp_enqueue_script( 'thenia-checkout', plugins_url( 'assets/thenia-checkout.js', THENIA_FILE ), array(), THENIA_VERSION, true );
		wp_localize_script(
			'thenia-checkout',
			'theniaCheckout',
			array(
				'endpoint' => esc_url_raw( rest_url( 'thenia/v1/cart-email' ) ),
				'nonce'    => $key,
				// A signed-in customer: WordPress's own REST nonce, so the call keeps their login (guests have none).
				'restNonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			)
		);
	}

	const SESSION_KEY = 'thenia_cart_key';

	/**
	 * 1.5.6 (WordPress.org review) A random key kept in this shopper's WooCommerce session and printed only on their own
	 * checkout page: /cart-email accepts a call only with it, from the same session. A guest's WordPress nonce is the
	 * same for every visitor without a session, so another site could have used it; this key belongs to one session
	 * and is never shown anywhere else. '' when there is no session (nothing to remember then: the cart is empty).
	 */
	public static function session_key() {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->session->has_session() ) {
			return '';
		}
		$key = (string) WC()->session->get( self::SESSION_KEY );
		if ( strlen( $key ) < 32 ) {
			$key = wp_generate_password( 40, false, false );
			WC()->session->set( self::SESSION_KEY, $key );
		}
		return $key;
	}

	/** Pure: is the key the call sent the one kept in this session (both non-empty, compared in constant time)? */
	public static function key_matches( $kept, $sent ) {
		$kept = (string) $kept;
		$sent = (string) $sent;
		return strlen( $kept ) >= 32 && '' !== $sent && hash_equals( $kept, $sent );
	}

	/** Pure: a browser call from another site (its Origin header names another host) — refused. No Origin: allowed. */
	public static function foreign_origin( $origin, $home ) {
		$origin = (string) $origin;
		if ( '' === $origin ) {
			return false;
		}
		$a = wp_parse_url( $origin, PHP_URL_HOST );
		$b = wp_parse_url( (string) $home, PHP_URL_HOST );
		return ! $a || ! $b || strtolower( (string) $a ) !== strtolower( (string) $b );
	}

	public static function routes() {
		register_rest_route(
			'thenia/v1',
			'/cart-email',
			array(
				'methods'             => 'POST',
				'permission_callback' => Thenia_Safe::permission( 'cart', array( __CLASS__, 'allowed' ) ),
				'callback'            => Thenia_Safe::rest( 'cart', array( __CLASS__, 'capture' ) ),
			)
		);
	}

	/**
	 * 1.5.6 (WordPress.org review) The route's permission: the call carries this session's key. The cart and session are
	 * loaded first (REST requests don't load them), and capture() checks the same again.
	 */
	public static function allowed( WP_REST_Request $request ) {
		if ( ! self::enabled() ) {
			return false;
		}
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! WC()->session || ! WC()->session->has_session() ) {
			return false;
		}
		return self::key_matches( WC()->session->get( self::SESSION_KEY ), $request->get_param( 'nonce' ) )
			&& ! self::foreign_origin( $request->get_header( 'origin' ), home_url( '/' ) );
	}

	/** The customer typed their checkout e-mail. */
	public static function capture( WP_REST_Request $request ) {
		if ( ! self::enabled() ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}
		// The shopper's own session (and cart) first: for guests WooCommerce ties nonces to it.
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! WC()->session || ! WC()->cart ) {
			return new WP_REST_Response( array( 'ok' => false ), 500 );
		}
		// 1.5.6 Only this shopper's own session, with the key printed on their own checkout page, from this site.
		if ( ! WC()->session->has_session()
			|| ! self::key_matches( WC()->session->get( self::SESSION_KEY ), $request->get_param( 'nonce' ) )
			|| self::foreign_origin( $request->get_header( 'origin' ), home_url( '/' ) ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		WC()->session->set( 'thenia_email', strtolower( $email ) );
		WC()->session->set( 'thenia_first_name', sanitize_text_field( (string) $request->get_param( 'first_name' ) ) );
		self::send_cart();
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	public static function mark_dirty() {
		if ( self::$dirty || ! self::enabled() ) {
			return;
		}
		self::$dirty = true;
		Thenia_Safe::add_action( 'cart', 'shutdown', array( __CLASS__, 'send_cart' ), 10 );
	}

	private static function token() {
		$token = WC()->session ? (string) WC()->session->get( 'thenia_cart_token' ) : '';
		if ( '' === $token && WC()->session ) {
			$token = wp_generate_password( 32, false, false );
			WC()->session->set( 'thenia_cart_token', $token );
		}
		return $token;
	}

	/** The cart as it is now, once the customer's e-mail is known — kept locally (for recovery) and sent. */
	public static function send_cart() {
		if ( ! self::enabled() || ! WC()->session || ! WC()->cart ) {
			return;
		}
		$email = (string) WC()->session->get( 'thenia_email' );
		if ( '' === $email ) {
			return;
		}
		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$product = isset( $line['data'] ) ? $line['data'] : null;
			if ( ! $product ) {
				continue;
			}
			$items[] = array(
				'product_id'   => (int) $line['product_id'],
				'variation_id' => (int) $line['variation_id'],
				'variation'    => isset( $line['variation'] ) ? (array) $line['variation'] : array(),
				'name'         => $product->get_name(),
				'quantity'     => (int) $line['quantity'],
				'price'        => (float) wc_get_price_to_display( $product ),
			);
		}
		if ( empty( $items ) ) {
			return;
		}
		$token = self::token();
		global $wpdb;
		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own carts table: always read fresh, never cached.
			$wpdb->prefix . 'thenia_carts',
			array( 'token' => $token, 'email' => $email, 'items' => wp_json_encode( $items ), 'updated_at' => current_time( 'mysql', true ) )
		);
		Thenia_Client::enqueue(
			'cart',
			array(
				'cart_token'   => $token,
				'email'        => $email,
				'first_name'   => (string) WC()->session->get( 'thenia_first_name' ),
				'items'        => $items,
				'currency'     => get_woocommerce_currency(),
				'recovery_url' => self::recovery_url( $token ),
			),
			'cart-' . md5( $token . '|' . wp_json_encode( $items ) )
		);
	}

	public static function recovery_url( $token ) {
		$exp = time() + self::RECOVERY_DAYS * DAY_IN_SECONDS;
		$sig = substr( hash_hmac( 'sha256', $token . '.' . $exp, Thenia_Settings::secret() ), 0, 32 );
		return add_query_arg( 'thenia_cart', $token . '.' . $exp . '.' . $sig, home_url( '/' ) );
	}

	/** /?thenia_cart=<token>.<expiry>.<signature> → the same cart, on any device, then checkout. */
	public static function maybe_recover() {
		if ( empty( $_GET['thenia_cart'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- signed link
			return;
		}
		$parts = explode( '.', sanitize_text_field( wp_unslash( $_GET['thenia_cart'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 3 !== count( $parts ) || (int) $parts[1] < time() ) {
			return;
		}
		$expected = substr( hash_hmac( 'sha256', $parts[0] . '.' . $parts[1], Thenia_Settings::secret() ), 0, 32 );
		if ( ! hash_equals( $expected, $parts[2] ) ) {
			return;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', $wpdb->prefix . 'thenia_carts', $parts[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own carts table: always read fresh, never cached.
		if ( ! $row ) {
			return;
		}
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		foreach ( (array) json_decode( $row->items, true ) as $item ) {
			WC()->cart->add_to_cart( (int) $item['product_id'], max( 1, (int) $item['quantity'] ), (int) $item['variation_id'], (array) $item['variation'] );
		}
		WC()->session->set( 'thenia_cart_token', $row->token );
		WC()->session->set( 'thenia_email', $row->email );
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	public static function completed_classic( $order_id ) {
		self::completed( wc_get_order( $order_id ) );
	}

	/** The order was placed: the cart closes now (and a recovery is credited exactly). */
	public static function completed( $order ) {
		if ( ! $order || ! WC()->session ) {
			return;
		}
		$token = (string) WC()->session->get( 'thenia_cart_token' );
		if ( '' === $token ) {
			return;
		}
		$order->update_meta_data( '_thenia_cart_token', $token );
		$order->save_meta_data();
		Thenia_Client::enqueue( 'cart_completed', array( 'cart_token' => $token, 'order_id' => $order->get_id() ), 'cart-done-' . md5( $token . '|' . $order->get_id() ) );
		WC()->session->set( 'thenia_cart_token', '' );
	}
}
