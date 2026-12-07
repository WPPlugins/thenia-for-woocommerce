<?php
/**
 * 1.3.1 (#203, product decision 2026-10-28 — «το Thenia δεν ρισκάρει ΠΟΤΕ τις πωλήσεις ενός καταστήματος»): every function of the
 * plugin runs through here. If it breaks, only that function of the plugin stops — never the site, the cart or the
 * checkout:
 *  - every hook, REST route and start-up step is wrapped: an error (any \Throwable) is caught, written down, and the
 *    hook answers as if the plugin were not there (a filter returns its value unchanged, an action does nothing, a
 *    route answers 500 / a permission check «no»);
 *  - the only exceptions let through are the ones the plugin throws on purpose (the first-order coupon message),
 *    marked with intend();
 *  - a function that breaks 5 times in 10 minutes rests for 1 hour on its own (then tries again);
 *  - Thenia can switch any function off at once (signed POST /wp-json/thenia/v1/switches, and every answer of the
 *    app), on one store or all, with no plugin update; «all» = every function except the ones Thenia needs to see the
 *    store and to switch it back on (ALWAYS);
 *  - the errors go to Thenia with the next heartbeat and at once (from WP-Cron, never during a customer's page),
 *    with no personal data: the function, the error's kind, the file and line, a short message with every email
 *    address and every long number removed.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Safe {

	const ERRORS   = 'thenia_errors';   // feature => { count, first, last, kind, where, message, recent: [timestamps] }
	const OFF      = 'thenia_off';      // the functions Thenia switched off (list); 'all' = every one that can be
	const TRIPPED  = 'thenia_tripped';  // feature => until (timestamp): resting after repeated errors
	const REPORTED = 'thenia_errors_reported_at';

	const TRIP_ERRORS  = 5;
	const TRIP_WINDOW  = 600;
	const TRIP_REST    = 3600;
	const REPORT_EVERY = 300;

	/** Every function of the plugin, with what it does (the app's switches use these names). */
	const FEATURES = array(
		'orders'       => 'orders sync',
		'products'     => 'catalog sync',
		'cart'         => 'abandoned carts',
		'cart_recover' => 'the «complete your order» link',
		'attribution'  => 'the email click cookie and the order stamp',
		'consent'      => 'cookie registration (WP Consent API)',
		'first_order'  => 'the first-order coupon check at the checkout',
		'sale_check'   => 'the coupons on offers / Flash Sales check at the checkout',
		'coupons'      => 'coupons made by Thenia inside the site',
		'store_names'  => 'the English names Thenia writes in WooCommerce on an English store, once approved (1.5.4)',
		'signup'       => 'the sign-up form',
		'browse'       => 'browse tracking',
		'preferences'  => 'the «Πες μας τι ψάχνεις συνήθως» page',
		'privacy'      => 'Thenia in WordPress\'s «Erase / Export Personal Data» tools',
		'backfill'     => 'the store\'s history sent to Thenia when Thenia asks (1.5.0)',
		'sync'         => 'sending to Thenia',
		'admin'        => 'the plugin page in wp-admin',
		'heartbeat'    => 'the «alive» signal',
		'switches'     => 'the emergency switches',
	);

	/** Never switched off from the app (nor by «all»): how Thenia sees the store and switches it back on. */
	const ALWAYS = array(
		'heartbeat',
		'switches',
		'admin',
	);

	/** The exception the plugin throws on purpose (the customer must see its message). */
	private static $intended = null;
	/** Errors of this request, written once at its end (a hot path never writes the database on every call). */
	private static $pending = array();
	private static $hooked  = false;


	// ---- Is it on?

	public static function on( $feature ) {
		if ( in_array( $feature, self::ALWAYS, true ) ) {
			return true;
		}
		$off = get_option( self::OFF, array() );
		if ( is_array( $off ) && ( in_array( 'all', $off, true ) || in_array( $feature, $off, true ) ) ) {
			return false;
		}
		$tripped = get_option( self::TRIPPED, array() );
		if ( is_array( $tripped ) && isset( $tripped[ $feature ] ) && (int) $tripped[ $feature ] > time() ) {
			return false;
		}
		return true;
	}

	/** Thenia's list of functions switched off (from the signed switch, or from an answer). Only known names. */
	public static function set_off( $list ) {
		$list = is_array( $list ) ? $list : array();
		$keep = array();
		foreach ( $list as $f ) {
			$f = (string) $f;
			if ( ( 'all' === $f || isset( self::FEATURES[ $f ] ) ) && ! in_array( $f, self::ALWAYS, true ) && ! in_array( $f, $keep, true ) ) {
				$keep[] = $f;
			}
		}
		sort( $keep );
		$now = get_option( self::OFF, array() );
		if ( $now !== $keep ) {
			update_option( self::OFF, $keep, true );
		}
		return $keep;
	}

	/** Thenia switched a resting function back on: it starts again now. */
	public static function clear_tripped( $list = null ) {
		if ( null === $list ) {
			delete_option( self::TRIPPED );
			return;
		}
		$tripped = get_option( self::TRIPPED, array() );
		if ( ! is_array( $tripped ) ) {
			return;
		}
		foreach ( (array) $list as $f ) {
			unset( $tripped[ $f ] );
		}
		update_option( self::TRIPPED, $tripped, true );
	}

	// ---- Wrapping.

	/** Marks an exception the plugin throws on purpose, so the wrapper lets it through: `throw Thenia_Safe::intend( … )`. */
	public static function intend( $e ) {
		self::$intended = $e;
		return $e;
	}

	/** A hook callback that can never break the page: off / broken → the hook's first value back, unchanged. */
	public static function hook( $feature, $callback ) {
		return function () use ( $feature, $callback ) {
			$args = func_get_args();
			$pass = $args ? $args[0] : null;
			if ( ! self::on( $feature ) ) {
				return $pass;
			}
			try {
				return call_user_func_array( $callback, $args );
			} catch ( \Throwable $e ) {
				if ( null !== self::$intended && $e === self::$intended ) {
					self::$intended = null;
					throw $e;
				}
				self::record( $feature, $e );
				return $pass;
			}
		};
	}

	public static function add_action( $feature, $hook, $callback, $priority = 10, $args = 1 ) {
		add_action( $hook, self::hook( $feature, $callback ), $priority, $args );
	}

	public static function add_filter( $feature, $hook, $callback, $priority = 10, $args = 1 ) {
		add_filter( $hook, self::hook( $feature, $callback ), $priority, $args );
	}

	/** A REST route's callback: off → 503, broken → 500 (the caller — Thenia or the site's own script — goes on without it). */
	public static function rest( $feature, $callback ) {
		return function ( $request ) use ( $feature, $callback ) {
			if ( ! self::on( $feature ) ) {
				return new WP_REST_Response( array( 'ok' => false, 'off' => true ), 503 );
			}
			try {
				return call_user_func( $callback, $request );
			} catch ( \Throwable $e ) {
				self::record( $feature, $e );
				return new WP_REST_Response( array( 'ok' => false, 'error' => 'internal' ), 500 );
			}
		};
	}

	/**
	 * 1.4.2 (product decision 2026-11-06) A WordPress tool's callback (the privacy eraser / exporter): off / broken → the
	 * fallback's answer (a plain message to the shop owner), never an error inside WordPress's tool. The fallback is pure.
	 */
	public static function tool( $feature, $callback, $fallback ) {
		return function () use ( $feature, $callback, $fallback ) {
			$args = func_get_args();
			if ( ! self::on( $feature ) ) {
				return call_user_func_array( $fallback, $args );
			}
			try {
				return call_user_func_array( $callback, $args );
			} catch ( \Throwable $e ) {
				self::record( $feature, $e );
				return call_user_func_array( $fallback, $args );
			}
		};
	}

	/** A REST route's permission check: broken → «no». */
	public static function permission( $feature, $callback ) {
		if ( '__return_true' === $callback ) {
			return $callback;
		}
		return function ( $request ) use ( $feature, $callback ) {
			try {
				return call_user_func( $callback, $request );
			} catch ( \Throwable $e ) {
				self::record( $feature, $e );
				return false;
			}
		};
	}

	/** One start-up step (a class's init): broken → that function is simply not there. */
	public static function run( $feature, $callback ) {
		if ( ! self::on( $feature ) ) {
			return null;
		}
		try {
			return call_user_func( $callback );
		} catch ( \Throwable $e ) {
			self::record( $feature, $e );
			return null;
		}
	}

	// ---- Errors: written down, never with personal data.

	/** Pure: the error's message without email addresses, long numbers or line breaks, at most 160 characters. */
	public static function clean_message( $message ) {
		$m = preg_replace( '/[^\s@<>"\']+@[^\s@<>"\']+/', '[email]', (string) $message );
		$m = preg_replace( '/\+?\d[\d\s().-]{5,}\d/', '[number]', $m );
		$m = trim( preg_replace( '/\s+/', ' ', $m ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $m, 0, 160 ) : substr( $m, 0, 160 );
	}

	/** Pure: where it broke, as «file.php:123» (no folder: the site's paths stay on the site). */
	public static function where( $e ) {
		return basename( (string) $e->getFile() ) . ':' . (int) $e->getLine();
	}

	public static function record( $feature, $e ) {
		try {
			$now = time();
			if ( ! isset( self::$pending[ $feature ] ) ) {
				self::$pending[ $feature ] = array( 'count' => 0, 'times' => array() );
			}
			self::$pending[ $feature ]['count']++;
			self::$pending[ $feature ]['times'][] = $now;
			self::$pending[ $feature ]['kind']    = get_class( $e );
			self::$pending[ $feature ]['where']   = self::where( $e );
			self::$pending[ $feature ]['message'] = self::clean_message( $e->getMessage() );
			if ( ! self::$hooked && function_exists( 'add_action' ) ) {
				self::$hooked = true;
				// Last of all: the sending at the end of the request (priorities 10 / 100) is written down too.
				add_action( 'shutdown', array( __CLASS__, 'save_pending' ), PHP_INT_MAX );
			}
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- never break while writing down a break.
		}
	}

	/** At the end of the request: the errors into the option (one write), the resting functions, and a report soon. */
	public static function save_pending() {
		try {
			if ( empty( self::$pending ) ) {
				return;
			}
			$now     = time();
			$all     = get_option( self::ERRORS, array() );
			$all     = is_array( $all ) ? $all : array();
			$tripped = get_option( self::TRIPPED, array() );
			$tripped = is_array( $tripped ) ? $tripped : array();
			foreach ( self::$pending as $feature => $p ) {
				$row  = isset( $all[ $feature ] ) && is_array( $all[ $feature ] ) ? $all[ $feature ] : array( 'count' => 0, 'first' => $now, 'recent' => array() );
				$keep = array();
				foreach ( array_merge( isset( $row['recent'] ) ? (array) $row['recent'] : array(), $p['times'] ) as $t ) {
					if ( (int) $t > $now - self::TRIP_WINDOW ) {
						$keep[] = (int) $t;
					}
				}
				$row['recent']  = array_slice( $keep, -20 );
				$row['count']   = (int) $row['count'] + (int) $p['count'];
				$row['last']    = $now;
				$row['kind']    = $p['kind'];
				$row['where']   = $p['where'];
				$row['message'] = $p['message'];
				$all[ $feature ] = $row;
				if ( count( $keep ) >= self::TRIP_ERRORS && ! in_array( $feature, self::ALWAYS, true ) ) {
					$tripped[ $feature ] = $now + self::TRIP_REST;
				}
			}
			self::$pending = array();
			update_option( self::ERRORS, $all, false );
			update_option( self::TRIPPED, $tripped, true );
			// The report: from WP-Cron, never inside this (maybe a customer's) request.
			if ( (int) get_option( self::REPORTED, 0 ) < $now - self::REPORT_EVERY && function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'thenia_report_errors' ) ) {
				wp_schedule_single_event( $now, 'thenia_report_errors' );
			}
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		}
	}

	/** What Thenia sees (with the heartbeat and the report): per function, its errors and whether it rests. No personal data. */
	public static function summary() {
		$all     = get_option( self::ERRORS, array() );
		$tripped = get_option( self::TRIPPED, array() );
		$out     = array();
		foreach ( is_array( $all ) ? $all : array() as $feature => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out[ $feature ] = array(
				'count'         => (int) ( isset( $row['count'] ) ? $row['count'] : 0 ),
				'first'         => gmdate( 'c', (int) ( isset( $row['first'] ) ? $row['first'] : 0 ) ),
				'last'          => gmdate( 'c', (int) ( isset( $row['last'] ) ? $row['last'] : 0 ) ),
				'kind'          => (string) ( isset( $row['kind'] ) ? $row['kind'] : '' ),
				'where'         => (string) ( isset( $row['where'] ) ? $row['where'] : '' ),
				'message'       => (string) ( isset( $row['message'] ) ? $row['message'] : '' ),
				'resting_until' => is_array( $tripped ) && isset( $tripped[ $feature ] ) && (int) $tripped[ $feature ] > time() ? gmdate( 'c', (int) $tripped[ $feature ] ) : null,
			);
		}
		return $out;
	}

	/** The state Thenia keeps per store: what's off, what rests, the errors. */
	public static function state() {
		$off = get_option( self::OFF, array() );
		return array(
			'off'    => is_array( $off ) ? array_values( $off ) : array(),
			'errors' => self::summary(),
		);
	}

	/** WP-Cron: the errors to Thenia (an event like every other — queued, sent, retried). */
	public static function report() {
		update_option( self::REPORTED, time(), false );
		if ( class_exists( 'Thenia_Client' ) && Thenia_Settings::is_connected() ) {
			// Sending switched off / resting: only the queue gets it — the heartbeat (every 5') carries the same state,
			// and nothing else of the queue is sent behind the switch's back.
			Thenia_Client::enqueue( 'plugin_error', self::state(), 'plugin-error-' . time() );
			if ( self::on( 'sync' ) ) {
				Thenia_Client::flush();
			}
		}
	}

	public static function init() {
		add_action( 'thenia_report_errors', self::hook( 'heartbeat', array( __CLASS__, 'report' ) ) );
	}

	// ---- The emergency switches: POST /wp-json/thenia/v1/switches {"off": [...], "clear_resting": true?, "backfill_kick": true?}.

	public static function routes() {
		register_rest_route(
			'thenia/v1',
			'/switches',
			array(
				'methods'             => 'POST',
				'permission_callback' => self::permission( 'switches', array( 'Thenia_Coupons', 'signed' ) ),
				'callback'            => self::rest( 'switches', array( __CLASS__, 'switch_now' ) ),
			)
		);
	}

	public static function switch_now( $request ) {
		$in = json_decode( $request->get_body(), true );
		if ( ! is_array( $in ) || ! array_key_exists( 'off', $in ) || ! is_array( $in['off'] ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'off' ), 400 );
		}
		$off = self::set_off( $in['off'] );
		if ( ! empty( $in['clear_resting'] ) ) {
			self::clear_tripped();
		}
		// 1.5.3 Thenia wakes a history that stopped (never from the start: the open request goes on from where it is)
		if ( ! empty( $in['backfill_kick'] ) && class_exists( 'Thenia_Backfill' ) ) {
			Thenia_Backfill::kick();
		}
		return new WP_REST_Response( array( 'ok' => true, 'version' => THENIA_VERSION, 'state' => self::state() ), 200 );
	}
}
