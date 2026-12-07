<?php
/**
 * 1.5.4 (English-speaking stores, prepared 2026-11-24/25) The names Thenia writes inside a store's WooCommerce follow the
 * store's own language: the coupon descriptions («Thenia – {type} – {customer}»), the two order webhooks' names, the
 * connection-check coupon and the free shipping method's title (the one name a customer sees, at the checkout).
 *
 * Thenia (the app) still sends today's Greek names. On an English store (the site's locale en_*), and ONLY once the
 * English names are approved (Thenia sends features.store_names_en = true; it does not today), this function puts the
 * English name in place of the Greek one, in WooCommerce's own REST request, before WooCommerce saves it, when the
 * request comes straight to WooCommerce's REST API (a store whose key is still the older read/write one). From 1.6.0 the
 * plugin's own actions (class-thenia-coupons.php) use the same names.
 *
 *  - A Greek store, a store in any other language, an unknown locale, or no approval: nothing is touched — every name is
 *    byte for byte what Thenia sent, as before 1.5.4.
 *  - Only an exact name of the list below is ever replaced; anything else (an owner's own coupon, webhook or shipping
 *    method, a name not in the list) is left as it is.
 *  - Only POST / PUT / PATCH on WooCommerce's coupons, webhooks and shipping zone methods. Every other REST request goes
 *    on untouched after one string comparison of its route.
 *  - Wrapped in Thenia_Safe like every function: if it breaks, the request goes on with Thenia's Greek name, never an
 *    error; Thenia can switch it off at once («store_names»).
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Store_Names {

	/** The approval: Thenia sends features.store_names_en = true only once the English names are approved. */
	const FEATURE_FLAG = 'store_names_en';

	/**
	 * The type in a coupon's description «Thenia – {type} – {customer}» (the app's lib/coupons/labels.ts): today's Greek
	 * => the English proposal (docs/en-us-2411/texts-for-approval.md, Ε4.1–Ε4.17).
	 */
	const COUPON_TYPES = array(
		'Επαναφορά τακτικών πελατών'                                         => 'Win-back: regular customers',
		'Υπενθύμιση επαναληπτικής αγοράς'                                    => 'Reorder reminder',
		'Επιστροφή VIP πελατών'                                              => 'VIP win-back',
		'Προτάσεις μετά την αγορά'                                           => 'Post-purchase recommendations',
		'Νέες Αφίξεις'                                                       => 'New arrivals',
		'Ξανά διαθέσιμο'                                                     => 'Back in stock',
		'Εγκαταλελειμμένο καλάθι'                                            => 'Abandoned cart',
		'Πτώση τιμής'                                                        => 'Price drop',
		'Flash Sale'                                                         => 'Flash Sale',
		'Flash Sale · υπενθύμιση'                                            => 'Flash Sale · reminder',
		'Υπενθύμιση λήξης κουπονιού'                                         => 'Coupon expiry reminder',
		'Τακτικοί πελάτες που σταμάτησαν να αγοράζουν · Τελευταία ευκαιρία' => 'Win-back: regular customers · last chance',
		'Πελάτες με μία μόνο αγορά'                                          => 'One-time buyers',
		'Καλωσόρισμα'                                                        => 'Welcome',
		'Περιήγηση χωρίς αγορά'                                              => 'Browse abandonment',
		'Αυτόματη καμπάνια'                                                  => 'Automated campaign',
		'Καμπάνια'                                                           => 'Campaign',
	);

	/** The end of a test coupon's description (no customer): «Thenia – {type} – δοκιμή» (Ε4.21). */
	const COUPON_TEST_TAIL = array( 'δοκιμή' => 'test' );

	/** Whole names (Ε4.19, Ε4.20 the webhooks; Ε4.22 the connection-check coupon, deleted at once). */
	const WHOLE_NAMES = array(
		'Thenia – νέα παραγγελία'                         => 'Thenia – Order created',
		'Thenia – ενημέρωση παραγγελίας'                  => 'Thenia – Order updated',
		'Thenia – έλεγχος σύνδεσης (διαγράφεται αμέσως)' => 'Thenia – connection check (deleted right away)',
	);

	/** The free shipping method's title at the checkout (Ε4.18 — the customer sees it). */
	const SHIPPING_TITLES = array( 'Δωρεάν αποστολή' => 'Free shipping' );

	const PREFIX = 'Thenia – ';
	const SEP    = ' – ';

	public static function init() {
		Thenia_Safe::add_filter( 'store_names', 'rest_request_before_callbacks', array( __CLASS__, 'before_callbacks' ), 10, 3 );
	}

	// ---- Pure.

	/** Pure: is this locale English (en, en_US, en_GB, en-US …)? Anything else, or nothing, is not. */
	public static function is_english_locale( $locale ) {
		$l = strtolower( (string) $locale );
		return 'en' === $l || 0 === strpos( $l, 'en_' ) || 0 === strpos( $l, 'en-' );
	}

	/** Pure: a coupon's description in English, or unchanged when it is not one of Thenia's names. */
	public static function coupon_description( $description ) {
		$d = (string) $description;
		if ( isset( self::WHOLE_NAMES[ $d ] ) ) {
			return self::WHOLE_NAMES[ $d ];
		}
		if ( 0 !== strpos( $d, self::PREFIX ) ) {
			return $d;
		}
		$rest = substr( $d, strlen( self::PREFIX ) );
		$at   = strpos( $rest, self::SEP );
		if ( false === $at ) {
			return $d;
		}
		$type = substr( $rest, 0, $at );
		$tail = substr( $rest, $at + strlen( self::SEP ) );
		if ( ! isset( self::COUPON_TYPES[ $type ] ) ) {
			return $d;
		}
		if ( isset( self::COUPON_TEST_TAIL[ $tail ] ) ) {
			$tail = self::COUPON_TEST_TAIL[ $tail ];
		}
		return self::PREFIX . self::COUPON_TYPES[ $type ] . self::SEP . $tail;
	}

	/** Pure: a webhook's name in English, or unchanged. */
	public static function webhook_name( $name ) {
		$n = (string) $name;
		return isset( self::WHOLE_NAMES[ $n ] ) ? self::WHOLE_NAMES[ $n ] : $n;
	}

	/** Pure: a shipping method's title in English, or unchanged. */
	public static function shipping_title( $title ) {
		$t = (string) $title;
		return isset( self::SHIPPING_TITLES[ $t ] ) ? self::SHIPPING_TITLES[ $t ] : $t;
	}

	/** Pure: which WooCommerce REST write this is ('coupons', 'webhooks', 'shipping') or null. */
	public static function kind( $method, $route ) {
		if ( ! in_array( strtoupper( (string) $method ), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			return null;
		}
		if ( ! preg_match( '#^/wc/v\d+/(coupons|webhooks|shipping/zones/\d+/methods)(?:/\d+)?/?$#', (string) $route, $m ) ) {
			return null;
		}
		return 0 === strpos( $m[1], 'shipping' ) ? 'shipping' : $m[1];
	}

	// ---- The store.

	/** The approval from Thenia (features.store_names_en === true). Default: not approved. */
	public static function approved() {
		$f = Thenia_Settings::get( 'features', array() );
		return is_array( $f ) && isset( $f[ self::FEATURE_FLAG ] ) && true === $f[ self::FEATURE_FLAG ];
	}

	/** The site's language (WordPress's, which WooCommerce follows); unknown → ''. */
	public static function store_locale() {
		return function_exists( 'get_locale' ) ? (string) get_locale() : '';
	}

	/** English names now: approved AND an English store. */
	public static function english_now() {
		return self::approved() && self::is_english_locale( self::store_locale() );
	}

	/** WordPress: before a REST request's callback — the Greek name in the request becomes the English one. */
	public static function before_callbacks( $response, $handler, $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $response;
		}
		$kind = self::kind( $request->get_method(), $request->get_route() );
		if ( null === $kind || ! self::english_now() ) {
			return $response;
		}
		if ( 'coupons' === $kind ) {
			$d = $request->get_param( 'description' );
			if ( is_string( $d ) && $d !== self::coupon_description( $d ) ) {
				$request->set_param( 'description', self::coupon_description( $d ) );
			}
		} elseif ( 'webhooks' === $kind ) {
			$n = $request->get_param( 'name' );
			if ( is_string( $n ) && $n !== self::webhook_name( $n ) ) {
				$request->set_param( 'name', self::webhook_name( $n ) );
			}
		} else {
			$s = $request->get_param( 'settings' );
			if ( is_array( $s ) && isset( $s['title'] ) && is_string( $s['title'] ) && $s['title'] !== self::shipping_title( $s['title'] ) ) {
				$s['title'] = self::shipping_title( $s['title'] );
				$request->set_param( 'settings', $s );
			}
		}
		return $response;
	}
}
