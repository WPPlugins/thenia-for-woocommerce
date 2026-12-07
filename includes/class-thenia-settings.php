<?php
/**
 * The plugin's own small state (wp_options, autoload off): connection, the
 * shared secret (encrypted at rest — never stored in plain text), what Thenia
 * says it uses (features — decided in the Thenia app).
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Settings {

	const OPT = 'thenia_settings';

	public static function all() {
		$v = get_option( self::OPT, array() );
		return is_array( $v ) ? $v : array();
	}

	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	public static function set( array $values ) {
		update_option( self::OPT, array_merge( self::all(), $values ), false );
	}

	public static function forget( array $keys ) {
		$all = self::all();
		foreach ( $keys as $k ) {
			unset( $all[ $k ] );
		}
		update_option( self::OPT, $all, false );
	}

	public static function is_connected() {
		return (bool) self::get( 'store_id' ) && '' !== self::secret();
	}

	public static function store_id() {
		return (int) self::get( 'store_id', 0 );
	}

	/** Features Thenia uses for this store (sent back with every events answer); unknown = on, Thenia decides. */
	public static function feature( $name ) {
		$f = self::get( 'features', null );
		if ( ! is_array( $f ) || ! array_key_exists( $name, $f ) ) {
			return true;
		}
		return (bool) $f[ $name ];
	}

	// ---- The shared secret, encrypted with a key derived from this site's own salts.

	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|thenia-for-woocommerce', true );
	}

	public static function set_secret( $secret ) {
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$box   = sodium_crypto_secretbox( $secret, $nonce, self::key() );
			self::set( array( 'secret_enc' => 's1:' . base64_encode( $nonce . $box ) ) );
			return;
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $secret, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		self::set( array( 'secret_enc' => 'o1:' . base64_encode( $iv . $tag . $ct ) ) );
	}

	public static function secret() {
		$enc = (string) self::get( 'secret_enc', '' );
		if ( '' === $enc ) {
			return '';
		}
		$raw = base64_decode( substr( $enc, 3 ), true );
		if ( false === $raw ) {
			return '';
		}
		if ( 0 === strpos( $enc, 's1:' ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::key() );
			return false === $plain ? '' : $plain;
		}
		if ( 0 === strpos( $enc, 'o1:' ) ) {
			$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $plain ? '' : $plain;
		}
		return '';
	}

	/** «Σύνδεση με Thenia» → app; the app's own pages. */
	public static function app_url( $path = '' ) {
		return rtrim( THENIA_APP_URL, '/' ) . $path;
	}
}
