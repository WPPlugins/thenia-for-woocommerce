<?php
/**
 * «Σύνδεση με Thenia» (1.4.0, #221 — the Omnisend way, DECISIONS §15):
 *   0. right after activation the owner lands on WooCommerce → Thenia (never
 *      after a bulk activation, never when already connected); until connected,
 *      a notice on every admin page for whoever manages WooCommerce;
 *   1. WP admin → app.thenia.io/connect/wordpress (the owner, logged in to
 *      Thenia, confirms this site is their store — an existing store is
 *      joined, never a new one created);
 *   2. back here with a one-time code, traded server to server for the
 *      store's shared secret;
 *   3. a store without REST keys (a new store): WooCommerce's own approval
 *      screen («Έγκριση», /wc-auth/v1/authorize) — WooCommerce makes the keys
 *      and posts them to Thenia (user_id signed with the secret); then
 *      WooCommerce sends the owner back to the Thenia app, connected. A store
 *      that already has keys goes straight back to the app.
 * «Αποσύνδεση» stops sending and revokes only what this plugin created;
 * nothing is deleted in Thenia.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Connect {

	public static function init() {
		Thenia_Safe::add_action( 'admin', 'admin_post_thenia_connect', array( __CLASS__, 'start' ) );
		Thenia_Safe::add_action( 'admin', 'admin_post_thenia_disconnect', array( __CLASS__, 'disconnect' ) );
		Thenia_Safe::add_action( 'admin', 'admin_init', array( __CLASS__, 'maybe_callback' ) );
		Thenia_Safe::add_action( 'admin', 'admin_init', array( __CLASS__, 'maybe_welcome' ) );
		Thenia_Safe::add_action( 'admin', 'admin_notices', array( __CLASS__, 'connect_notice' ) );
		// 1.4.3 A replacement / update of this plugin, and the Thenia page itself, check a connection left from before.
		Thenia_Safe::add_action( 'admin', 'upgrader_process_complete', array( __CLASS__, 'after_upgrade' ), 10, 2 );
		Thenia_Safe::add_action( 'admin', 'admin_init', array( __CLASS__, 'check_on_page' ) );
	}

	/**
	 * 1.4.3 On the Thenia page, a connection with no answer from Thenia for 10 minutes is asked once (wp-admin only, never
	 * a shop page): a store deleted in Thenia shows «Σύνδεση με Thenia» at once, not «connected».
	 */
	public static function check_on_page() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only admin page check, no state change.
		if ( 'thenia' !== $page || ! self::can() || ! Thenia_Settings::is_connected() ) {
			return;
		}
		if ( time() - (int) Thenia_Settings::get( 'last_heartbeat', 0 ) > 10 * MINUTE_IN_SECONDS ) {
			Thenia_Client::heartbeat();
		}
	}

	const WELCOME_OPTION = 'thenia_activation_welcome';

	/** Activation hook: the tables as before, and — only when not connected — the one-time welcome to the Thenia page. */
	public static function activated() {
		try {
			Thenia_Client::install();
			self::welcome_unless_connected();
		} catch ( \Throwable $e ) {
			Thenia_Safe::record( 'admin', $e );
		}
	}

	/**
	 * 1.4.3 (like Klaviyo / Mailchimp) After an activation or a replacement of this plugin: a connection left from before
	 * is checked with Thenia first (a deleted store answers «store_gone» and is forgotten), then — not connected — the
	 * Thenia page with «Σύνδεση με Thenia» opens by itself.
	 */
	public static function welcome_unless_connected() {
		if ( Thenia_Settings::is_connected() ) {
			Thenia_Client::heartbeat();
		}
		if ( ! Thenia_Settings::is_connected() ) {
			update_option( self::WELCOME_OPTION, 1, false );
		}
	}

	/**
	 * 1.4.3 A replacement («Replace current with uploaded») or an update of THIS plugin runs no activation hook: a
	 * connection left from before is checked with Thenia. 1.5.5 (WordPress.org review) No redirect after an update: the
	 * Thenia page opens by itself only after an activation (activated()).
	 */
	public static function after_upgrade( $upgrader, $options ) {
		try {
			if ( ! is_array( $options ) || 'update' !== ( $options['action'] ?? '' ) && 'install' !== ( $options['action'] ?? '' ) || 'plugin' !== ( $options['type'] ?? '' ) ) {
				return;
			}
			$mine    = plugin_basename( THENIA_FILE );
			$plugins = isset( $options['plugins'] ) ? (array) $options['plugins'] : array();
			$single  = isset( $upgrader->result['destination_name'] ) ? (string) $upgrader->result['destination_name'] : '';
			if ( ( in_array( $mine, $plugins, true ) || dirname( $mine ) === $single ) && Thenia_Settings::is_connected() ) {
				Thenia_Client::heartbeat();
			}
		} catch ( \Throwable $e ) {
			Thenia_Safe::record( 'admin', $e );
		}
	}

	/** Pure: whether the welcome redirect happens now (never on a bulk or network activation, AJAX, or when connected). */
	public static function welcome_now( $pending, $bulk, $network, $ajax, $can, $connected ) {
		return $pending && ! $bulk && ! $network && ! $ajax && $can && ! $connected;
	}

	/** Once, right after a single activation: to WooCommerce → Thenia. */
	public static function maybe_welcome() {
		if ( ! get_option( self::WELCOME_OPTION ) ) {
			return;
		}
		$bulk = isset( $_GET['activate-multi'] ); // phpcs:ignore WordPress.Security.NonceVerification -- WordPress's own flag after a bulk activation.
		$go   = self::welcome_now( true, $bulk, is_network_admin(), wp_doing_ajax(), self::can(), Thenia_Settings::is_connected() );
		if ( ! $go && ! $bulk && ( wp_doing_ajax() || ! self::can() ) ) {
			return; // Wait for the owner's own next admin page.
		}
		delete_option( self::WELCOME_OPTION );
		if ( $go ) {
			wp_safe_redirect( self::admin_page_url() );
			exit;
		}
	}

	/**
	 * Not connected — or connected but WooCommerce's approval did not bring the keys yet (declined, or the keys failed
	 * Thenia's check): the owner still needs «Σύνδεση με Thenia». Thenia says with every answer whether it has the keys.
	 */
	public static function needs_connect() {
		if ( ! Thenia_Settings::is_connected() ) {
			return true;
		}
		if ( ! Thenia_Settings::get( 'awaiting_keys', 0 ) ) {
			return false;
		}
		$features = Thenia_Settings::get( 'features', null );
		if ( is_array( $features ) && ! empty( $features['keys'] ) ) {
			Thenia_Settings::forget( array( 'awaiting_keys' ) );
			return false;
		}
		return true;
	}

	/**
	 * Until connected: one notice for whoever manages WooCommerce — 1.5.5 (WordPress.org review) only on the Dashboard,
	 * the Plugins screen and WooCommerce's own screens, never on the Thenia page itself.
	 */
	public static function connect_notice() {
		if ( ! self::can() || ! self::needs_connect() ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only admin page check, no state change.
		if ( 'thenia' === $page || ! self::notice_screen( function_exists( 'get_current_screen' ) ? get_current_screen() : null ) ) {
			return;
		}
		// 1.5.1 Connected and back from WooCommerce's approval: Thenia is asked whether the keys arrived (at most once a
		// minute, wp-admin only) — the notice goes away at once, never left on screen until the hourly signal.
		if ( Thenia_Settings::is_connected() && Thenia_Settings::get( 'awaiting_keys', 0 ) && ! get_transient( 'thenia_keys_asked' ) ) {
			set_transient( 'thenia_keys_asked', 1, MINUTE_IN_SECONDS );
			Thenia_Client::heartbeat();
			if ( ! self::needs_connect() ) {
				return;
			}
		}
		printf(
			'<div class="notice notice-info"><p><strong>Thenia</strong> &mdash; %1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a></p></div>',
			esc_html__( 'One more step: connect your store to Thenia.', 'thenia-for-woocommerce' ),
			esc_url( self::admin_page_url() ),
			esc_html__( 'Connect to Thenia', 'thenia-for-woocommerce' )
		);
	}

	/** Pure: the screens where the connect notice may show (the Dashboard, Plugins, WooCommerce's screens). */
	public static function notice_screen( $screen ) {
		if ( ! $screen || ! isset( $screen->id ) ) {
			return false;
		}
		$id = (string) $screen->id;
		return in_array( $id, array( 'dashboard', 'plugins' ), true ) || 0 === strpos( $id, 'woocommerce_page_' ) || in_array( $id, array( 'edit-shop_order', 'shop_order', 'edit-product', 'product', 'edit-shop_coupon', 'shop_coupon' ), true ) || ( isset( $screen->post_type ) && in_array( $screen->post_type, array( 'product', 'shop_order', 'shop_coupon' ), true ) );
	}

	private static function can() {
		return current_user_can( 'manage_woocommerce' );
	}

	public static function admin_page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'thenia' ), $args ), admin_url( 'admin.php' ) );
	}

	/** Step 1: to the app, with a fresh state tied to this user. */
	public static function start() {
		if ( ! self::can() ) {
			wp_die( esc_html__( 'Not allowed.', 'thenia-for-woocommerce' ) );
		}
		check_admin_referer( 'thenia_connect' );
		$state = wp_generate_password( 40, false, false );
		set_transient( 'thenia_state_' . get_current_user_id(), $state, 20 * MINUTE_IN_SECONDS );
		$url = add_query_arg(
			array(
				'site'   => rawurlencode( home_url( '/' ) ),
				'state'  => rawurlencode( $state ),
				'return' => rawurlencode( self::admin_page_url( array( 'thenia_callback' => 1 ) ) ),
				'v'      => rawurlencode( THENIA_VERSION ),
			),
			Thenia_Settings::app_url( '/connect/wordpress' )
		);
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the Thenia app, by design.
		exit;
	}

	/** Step 2: back from the app with the one-time code. */
	public static function maybe_callback() {
		if ( empty( $_GET['thenia_callback'] ) || empty( $_GET['thenia_code'] ) || empty( $_GET['state'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- the state below is the CSRF check.
			return;
		}
		if ( ! self::can() ) {
			return;
		}
		$state    = sanitize_text_field( wp_unslash( $_GET['state'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$code     = sanitize_text_field( wp_unslash( $_GET['thenia_code'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$expected = get_transient( 'thenia_state_' . get_current_user_id() );
		delete_transient( 'thenia_state_' . get_current_user_id() );
		if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
			self::back( 'state' );
		}
		global $wp_version;
		$res = wp_remote_post(
			Thenia_Settings::app_url( '/api/plugin/connect/exchange' ),
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'     => $code,
						'site_url' => home_url( '/' ),
						'info'     => array(
							'plugin_version' => THENIA_VERSION,
							'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
							'wp_version'     => $wp_version,
						),
					)
				),
			)
		);
		$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) || empty( $data['secret'] ) || empty( $data['store_id'] ) ) {
			self::back( 'exchange' );
		}
		Thenia_Settings::set_secret( (string) $data['secret'] );
		Thenia_Settings::set(
			array(
				'store_id'       => (int) $data['store_id'],
				'connected_at'   => time(),
				'connected_user' => get_current_user_id(),
				'features'       => null,
			)
		);
		Thenia_Client::install();
		Thenia_Client::heartbeat();

		// Step 3, a new store only: WooCommerce's own approval screen makes the keys and posts them to Thenia.
		if ( ! empty( $data['needs_rest_keys'] ) ) {
			Thenia_Settings::set( array( 'awaiting_keys' => 1 ) );
			wp_redirect( self::wc_auth_url( (int) $data['store_id'], (string) $data['secret'], time() ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- this site's own WooCommerce screen.
			exit;
		}
		// A store that already has its keys (e.g. one connected before): straight back to the Thenia app.
		Thenia_Settings::forget( array( 'awaiting_keys' ) );
		wp_redirect( Thenia_Settings::app_url( '/connect/wordpress/done?success=1' ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the Thenia app, by design.
		exit;
	}

	/** Pure: the user_id Thenia checks (lib/plugin/wc-auth.ts): s<store>-<ts>-<hex HMAC-SHA256(secret, "wcauth.<store>.<ts>")>. */
	public static function wc_auth_user_id( $store_id, $secret, $ts ) {
		return 's' . (int) $store_id . '-' . (int) $ts . '-' . hash_hmac( 'sha256', 'wcauth.' . (int) $store_id . '.' . (int) $ts, $secret );
	}

	/**
	 * WooCommerce's approval screen on this site. The query-variable form (?wc-auth-version=1&wc-auth-route=authorize)
	 * works with and without pretty permalinks.
	 */
	public static function wc_auth_url( $store_id, $secret, $ts ) {
		return add_query_arg(
			array(
				'wc-auth-version' => 1,
				'wc-auth-route'   => 'authorize',
				'app_name'        => 'Thenia',
				'scope'           => 'read',
				'user_id'         => self::wc_auth_user_id( $store_id, $secret, $ts ),
				'return_url'      => rawurlencode( Thenia_Settings::app_url( '/connect/wordpress/done' ) ),
				'callback_url'    => rawurlencode( Thenia_Settings::app_url( '/api/plugin/connect/wc-keys' ) ),
			),
			home_url( '/' )
		);
	}

	/** Stops sending. Nothing is deleted in Thenia; only what this plugin created here is removed. */
	public static function disconnect() {
		if ( ! self::can() ) {
			wp_die( esc_html__( 'Not allowed.', 'thenia-for-woocommerce' ) );
		}
		check_admin_referer( 'thenia_disconnect' );
		self::disconnect_quietly();
		self::back( 'disconnected' );
	}

	public static function disconnect_quietly() {
		if ( Thenia_Settings::is_connected() ) {
			Thenia_Client::post( '/api/plugin/disconnect', array( 'reason' => 'disconnect' ) );
		}
		$key_id = (int) Thenia_Settings::get( 'rest_key_id', 0 );
		if ( $key_id ) {
			global $wpdb;
			$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => $key_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no API to revoke one REST key: its own admin screen deletes the row the same way.
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Thenia_Client::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
		Thenia_Settings::forget( array( 'secret_enc', 'store_id', 'connected_at', 'connected_user', 'features', 'rest_key_id', 'last_heartbeat', 'awaiting_keys' ) );
	}

	/**
	 * 1.4.3 Thenia answered that this site's store no longer exists: the connection is forgotten here only (no call back —
	 * there is nothing left there to disconnect), the WooCommerce key Thenia used goes, and «Σύνδεση με Thenia» shows again.
	 */
	public static function forget_gone_store() {
		$key_id = (int) Thenia_Settings::get( 'rest_key_id', 0 );
		global $wpdb;
		if ( $key_id ) {
			$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => $key_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no API to revoke one REST key: its own admin screen deletes the row the same way.
		}
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Thenia_Client::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
		Thenia_Settings::forget( array( 'secret_enc', 'store_id', 'connected_at', 'connected_user', 'features', 'rest_key_id', 'last_heartbeat', 'awaiting_keys' ) );
	}

	private static function back( $result ) {
		wp_safe_redirect( self::admin_page_url( array( 'thenia_result' => $result ) ) );
		exit;
	}
}
