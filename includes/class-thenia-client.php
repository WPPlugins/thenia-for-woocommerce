<?php
/**
 * Talking to Thenia. Every event is first written to a small local queue
 * table, then sent at the end of the same request — after the visitor's page
 * has been delivered (fastcgi_finish_request), with a short timeout — so the
 * site is never slowed down and nothing waits on WP-Cron or Action Scheduler.
 * Whatever Thenia doesn't acknowledge stays queued and is sent again (on the
 * next event, or by the hourly heartbeat), with growing pauses.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Client {

	const TABLE_VERSION = 1;
	const BATCH         = 50;
	const TIMEOUT       = 4;
	const MAX_ATTEMPTS  = 30;
	/**
	 * 1.5.2 At most this many bytes of events in one request (Thenia accepts up to 4.5 MB): a history page of orders is
	 * large, so a send takes fewer rows rather than ever going over (always at least one row).
	 */
	const MAX_REQUEST_BYTES = 2000000;
	/** 1.5.2 How long a send that carries history packets waits for Thenia (it writes a whole packet), and the send lock. */
	const HISTORY_TIMEOUT = 20;
	const SEND_LOCK       = 'thenia_send_lock';

	private static $flush_registered = false;

	/** 1.3.1 (#203) The «alive» signal every 5 minutes (was hourly). */
	const HEARTBEAT_EVERY = 300;

	public static function init() {
		Thenia_Safe::add_filter( 'heartbeat', 'cron_schedules', array( __CLASS__, 'schedules' ) );
		Thenia_Safe::add_action( 'heartbeat', 'thenia_heartbeat', array( __CLASS__, 'heartbeat' ) );
		// 1.3.1 What a visitor's request left for later (block checkout, AJAX, a host that can't answer first).
		Thenia_Safe::add_action( 'sync', 'thenia_flush', array( __CLASS__, 'flush' ) );
		// 1.5.6 (WordPress.org review) WP-Cron reads every plugin's schedules (their names are translated), so whatever
		// touches it waits for «init»: no translation is ever loaded before it (no notice with WP_DEBUG). Priority 1:
		// the tables are there before anything at «init» can queue an event.
		Thenia_Safe::add_action( 'heartbeat', 'init', array( __CLASS__, 'on_init' ), 1 );
	}

	/** 1.5.6 What used to run at plugins_loaded and touches WP-Cron: the tables, the 5-minute heartbeat, the overdue send. */
	public static function on_init() {
		if ( (int) get_option( 'thenia_table_version' ) !== self::TABLE_VERSION ) {
			self::install();
		}
		Thenia_Safe::run( 'heartbeat', array( __CLASS__, 'every_five_minutes' ) );
		// Something left for later and WP-Cron didn't run it (a host that blocks it): the next normal page sends it.
		if ( self::overdue() && ! self::visitor_waiting() ) {
			self::flush_at_shutdown();
		}
	}

	public static function schedules( $schedules ) {
		if ( is_array( $schedules ) && ! isset( $schedules['thenia_5min'] ) ) {
			$schedules['thenia_5min'] = array( 'interval' => self::HEARTBEAT_EVERY, 'display' => did_action( 'init' ) && function_exists( '__' ) ? __( 'Thenia: every 5 minutes', 'thenia-for-woocommerce' ) : 'Thenia: every 5 minutes' );
		}
		return $schedules;
	}

	/** An hourly heartbeat (before 1.3.1, or from the activation) becomes every 5 minutes. */
	public static function every_five_minutes() {
		if ( 'thenia_5min' === wp_get_schedule( 'thenia_heartbeat' ) ) {
			return;
		}
		wp_clear_scheduled_hook( 'thenia_heartbeat' );
		wp_schedule_event( time() + 60, 'thenia_5min', 'thenia_heartbeat' );
	}

	/**
	 * Pure-ish: is a visitor still waiting for this request's answer (the block checkout, «add to cart», the classic
	 * checkout — all AJAX / REST)? Then nothing here calls Thenia or builds anything heavy (#203: no customer page
	 * waits on Thenia). WP-Cron and WP-CLI have no visitor.
	 */
	public static function visitor_waiting() {
		if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		return wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/** Pure-ish: can this host hand the page to the visitor first (PHP-FPM / LiteSpeed)? */
	public static function can_answer_first() {
		return function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' );
	}

	/** When WP-Cron hasn't sent what was left for later after this long, a normal page sends it (as 1.3.0 did). */
	const DUE_FALLBACK = 120;

	/** Later: WP-Cron right after (its own request, the visitor doesn't wait for it). */
	public static function flush_later() {
		if ( ! get_transient( 'thenia_due' ) ) {
			set_transient( 'thenia_due', time(), 15 * MINUTE_IN_SECONDS );
		}
		if ( ! wp_next_scheduled( 'thenia_flush' ) ) {
			wp_schedule_single_event( time(), 'thenia_flush' );
		}
	}

	/** Pure-ish: was something left for later that WP-Cron hasn't sent (a host where WP-Cron doesn't run)? */
	public static function overdue() {
		$due = (int) get_transient( 'thenia_due' );
		return $due > 0 && time() - $due >= self::DUE_FALLBACK;
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'thenia_queue';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id varchar(64) NOT NULL,
			type varchar(32) NOT NULL,
			payload longtext NOT NULL,
			attempts int(11) NOT NULL DEFAULT 0,
			next_try_at datetime NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY next_try_at (next_try_at)
		) $charset;" );
		dbDelta( 'CREATE TABLE ' . $wpdb->prefix . "thenia_carts (
			token varchar(64) NOT NULL,
			email varchar(190) NOT NULL DEFAULT '',
			items longtext NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (token)
		) $charset;" );
		update_option( 'thenia_table_version', self::TABLE_VERSION, false );
		if ( ! wp_next_scheduled( 'thenia_heartbeat' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'thenia_heartbeat' );
		}
	}

	public static function deactivate() {
		// Stops sending; nothing is deleted here or in Thenia.
		wp_clear_scheduled_hook( 'thenia_heartbeat' );
		// 1.5.0 the history's runs stop too (the request stays: a reactivation goes on from where it was)
		wp_clear_scheduled_hook( 'thenia_backfill' );
	}

	/** 1.3.1 A job for this site only (build_order / build_product): done by the next flush, never sent as it is. */
	public static function enqueue_local( $type, array $data ) {
		self::enqueue( $type, $data, $type . '-' . ( isset( $data['id'] ) ? (int) $data['id'] : 0 ) . '-' . wp_generate_uuid4() );
	}

	/** Queue an event and make sure it's sent at the end of this request. */
	public static function enqueue( $type, array $data, $event_id = null ) {
		if ( ! Thenia_Settings::is_connected() ) {
			return;
		}
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
			self::table(),
			array(
				// At most 64 characters (the column): a longer id is shortened to a stable hash of itself.
				'event_id'    => $event_id ? ( strlen( $event_id ) > 64 ? 'h-' . md5( $event_id ) : $event_id ) : wp_generate_uuid4(),
				'type'        => $type,
				'payload'     => wp_json_encode( $data ),
				'attempts'    => 0,
				'next_try_at' => $now,
				'created_at'  => $now,
			)
		);
		self::flush_at_shutdown();
	}

	public static function flush_at_shutdown() {
		if ( self::$flush_registered ) {
			return;
		}
		self::$flush_registered = true;
		Thenia_Safe::add_action( 'sync', 'shutdown', array( __CLASS__, 'flush_after_response' ), 100 );
	}

	public static function flush_after_response() {
		// 1.3.1 (#203) A visitor still waiting: never call Thenia here — WP-Cron does, right after, in its own request.
		if ( self::visitor_waiting() ) {
			self::flush_later();
			return;
		}
		$cron = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
		// A host that can't hand the page over first (mod_php): WP-Cron sends it — unless WP-Cron doesn't run there,
		// then this normal page does, after its HTML, as 1.3.0 did (never a checkout / AJAX request).
		if ( ! $cron && ! self::can_answer_first() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! self::overdue() ) {
			self::flush_later();
			return;
		}
		// Collectors (orders/products) add their events at shutdown priority 10; the visitor already has the page.
		if ( ! $cron ) {
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			} elseif ( function_exists( 'litespeed_finish_request' ) ) {
				litespeed_finish_request();
			}
		}
		self::flush();
	}

	/**
	 * 1.3.1 The local jobs (orders / products a visitor's request left): built now, then sent like any event. A job is
	 * removed ONLY once built; while its function is off / resting, or its build breaks, it stays and is tried again
	 * (with the same growing pauses as every event) — an order is never lost.
	 */
	private static function build_local() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE type IN ('build_order', 'build_product') AND next_try_at <= %s ORDER BY id ASC LIMIT %d", self::table(), current_time( 'mysql', true ), self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
		foreach ( (array) $rows as $r ) {
			$data    = json_decode( $r->payload, true );
			$id      = is_array( $data ) && isset( $data['id'] ) ? absint( $data['id'] ) : 0;
			$feature = 'build_order' === $r->type ? 'orders' : 'products';
			if ( ! $id ) {
				$wpdb->delete( self::table(), array( 'id' => $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
				continue;
			}
			if ( ! Thenia_Safe::on( $feature ) ) {
				continue;
			}
			$built = Thenia_Safe::run( $feature, function () use ( $id, $feature ) {
				if ( 'orders' === $feature ) {
					Thenia_Orders::queue_payload( $id );
				} else {
					Thenia_Products::queue_products( array( $id ) );
				}
				return true;
			} );
			if ( true === $built ) {
				$wpdb->delete( self::table(), array( 'id' => $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
				continue;
			}
			self::retry_later( $r );
		}
	}

	/** Not done this time: again later, with growing pauses; dropped after MAX_ATTEMPTS. */
	private static function retry_later( $r ) {
		global $wpdb;
		$attempts = (int) $r->attempts + 1;
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$wpdb->delete( self::table(), array( 'id' => $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
			return;
		}
		$wait = min( 6 * HOUR_IN_SECONDS, 60 * pow( 2, $attempts ) );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
			self::table(),
			array( 'attempts' => $attempts, 'next_try_at' => gmdate( 'Y-m-d H:i:s', time() + $wait ) ),
			array( 'id' => $r->id )
		);
	}

	/**
	 * Sends what's due, oldest first. Returns how many were acknowledged. `$timeout`: 1.5.2 the history's own runs (WP-Cron
	 * or the site's request to itself, never a visitor's) wait longer for Thenia to write a whole page; WordPress calls it
	 * from WP-Cron with an empty argument → the usual timeout.
	 */
	public static function flush( $timeout = self::TIMEOUT ) {
		if ( ! Thenia_Settings::is_connected() ) {
			return 0;
		}
		$timeout = is_numeric( $timeout ) && $timeout > 0 ? min( 30, (float) $timeout ) : self::TIMEOUT;
		// 1.5.2 (review) one send at a time on this site: two sends of the same rows at once could have one answered
		// «duplicate» (its row deleted) while the other failed — a whole packet lost. The lock is an option (its INSERT is
		// atomic); one left by a request that died is taken over after a minute. Locked → nothing now, the rows wait.
		if ( ! self::take_send_lock() ) {
			return 0;
		}
		try {
			return self::flush_locked( $timeout );
		} finally {
			delete_option( self::SEND_LOCK );
		}
	}

	/** 1.5.2 The send lock (an option: add_option fails when it exists). A lock older than a minute is taken over. */
	private static function take_send_lock() {
		if ( add_option( self::SEND_LOCK, time(), '', 'no' ) ) {
			return true;
		}
		$since = (int) get_option( self::SEND_LOCK, 0 );
		if ( $since > 0 && time() - $since < 60 ) {
			return false;
		}
		delete_option( self::SEND_LOCK );
		return (bool) add_option( self::SEND_LOCK, time(), '', 'no' );
	}

	/** 1.5.2 Is another send of this site going on now (its lock taken less than a minute ago)? */
	public static function send_locked() {
		$since = (int) get_option( self::SEND_LOCK, 0 );
		return $since > 0 && time() - $since < 60;
	}

	/** One send, under the lock. */
	private static function flush_locked( $timeout ) {
		global $wpdb;
		delete_transient( 'thenia_due' );
		self::build_local();
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
			$wpdb->prepare( "SELECT * FROM %i WHERE next_try_at <= %s AND type NOT IN ('build_order', 'build_product') ORDER BY id ASC LIMIT %d", self::table(), current_time( 'mysql', true ), self::BATCH )
		);
		if ( empty( $rows ) ) {
			return 0;
		}
		$events = array();
		$sent   = array();
		$bytes  = 0;
		foreach ( $rows as $r ) {
			// 1.5.2 never over the request's size: the rest goes with the next send (in the same order)
			$size = strlen( (string) $r->payload ) + 200;
			if ( ! empty( $events ) && $bytes + $size > self::MAX_REQUEST_BYTES ) {
				break;
			}
			$bytes   += $size;
			$sent[]   = $r;
			$events[] = array(
				'id'          => $r->event_id,
				'type'        => $r->type,
				'occurred_at' => gmdate( 'c', strtotime( $r->created_at . ' UTC' ) ),
				'data'        => json_decode( $r->payload, true ),
			);
		}
		// 1.5.2 (review) history packets wait as long whichever send carries them — never in a visitor's wait (a flush
		// never runs then), and never on a host that cannot hand the page over first (there only WP-Cron / WP-CLI)
		$history = false;
		foreach ( $sent as $r ) {
			$history = $history || 0 === strpos( (string) $r->type, 'backfill_' );
		}
		$own = ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || self::can_answer_first() || ( defined( 'WP_CLI' ) && WP_CLI );
		if ( $history && $own ) {
			$timeout = max( $timeout, (float) self::HISTORY_TIMEOUT );
		}
		$answer = self::post( '/api/plugin/events', array( 'events' => $events ), $timeout );
		$done   = 0;
		foreach ( $sent as $r ) {
			$outcome = is_array( $answer ) && isset( $answer['results'][ $r->event_id ] ) ? $answer['results'][ $r->event_id ] : null;
			if ( in_array( $outcome, array( 'applied', 'duplicate', 'ignored', 'off' ), true ) ) {
				$wpdb->delete( self::table(), array( 'id' => $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
				++$done;
				continue;
			}
			self::retry_later( $r );
		}
		self::apply_answer( $answer );
		return $done;
	}

	/** What Thenia's answer says this site should do: the features, and (1.3.1, #203) the functions switched off. */
	public static function apply_answer( $answer ) {
		// 1.4.3 «Last signal» is the last time Thenia ANSWERED, never the last time this site tried (it looked fresh while
		// Thenia refused every request of a deleted store).
		if ( is_array( $answer ) ) {
			Thenia_Settings::set( array( 'last_heartbeat' => time() ) );
		}
		if ( is_array( $answer ) && isset( $answer['features'] ) && is_array( $answer['features'] ) ) {
			Thenia_Settings::set( array( 'features' => $answer['features'] ) );
			// Only when the answer carries the list (an answer without it never switches anything back on).
			if ( array_key_exists( 'off', $answer['features'] ) ) {
				Thenia_Safe::set_off( $answer['features']['off'] );
			}
			if ( ! empty( $answer['features']['clear_resting'] ) ) {
				Thenia_Safe::clear_tripped();
			}
		}
		// 1.5.0 «Send your history / what changed since X» (class-thenia-backfill.php), through its own safe function.
		// 1.5.1 also «stop» (a history Thenia no longer needs) and the restart of a chain that broke.
		if ( is_array( $answer ) && ( isset( $answer['backfill'] ) || isset( $answer['backfill_stop'] ) ) && class_exists( 'Thenia_Backfill' ) ) {
			Thenia_Safe::run( 'backfill', function () use ( $answer ) {
				Thenia_Backfill::from_answer( $answer );
			} );
		}
	}

	/** «Είμαι ζωντανό»: versions, time zone, currency, other cart tools; then anything still queued. */
	public static function heartbeat() {
		if ( ! Thenia_Settings::is_connected() ) {
			return;
		}
		global $wp_version;
		self::enqueue(
			'heartbeat',
			array(
				'plugin_version' => THENIA_VERSION,
				'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'wp_version'     => $wp_version,
				'php_version'    => PHP_VERSION,
				'timezone'       => wp_timezone_string(),
				'currency'       => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
				'cart_tools'     => Thenia_Cart::other_cart_tools(),
				'queued'         => self::queued_count(),
				// 1.5.3 the store's totals (Thenia's expected time for the history); cheap counts, never a query per row
				'history_totals' => class_exists( 'Thenia_Backfill' ) ? Thenia_Backfill::totals() : null,
				// 1.5.3 what may slow a history (Thenia's note to itself when one is late): PHP's memory, WP-Cron switched off
				'env'            => array(
					'memory_limit'     => (string) ini_get( 'memory_limit' ),
					'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				),
				// The footer of every customer email: the store's postal address (WooCommerce → Settings → General) and its privacy page.
				'store_address'      => self::store_address(),
				'store_address_parts' => self::store_address_parts(),
				// The site admin's email — only to pre-fill «Το email σου» before payment.
				'admin_email'        => (string) get_option( 'admin_email', '' ),
				'privacy_policy_url' => function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '',
				// 1.2.7 (#145) How the store looks in its emails, pre-filled: the site's name, logo, email and phone.
				'site_name'          => wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ),
				'logo_url'           => self::logo_url(),
				// 1.5.3 the site icon apart: Thenia looks for the logo in the site's own header first, the icon only last
				'site_icon_url'      => class_exists( 'Thenia_Logo' ) ? Thenia_Logo::site_icon() : '',
				'home_url'           => function_exists( 'home_url' ) ? (string) home_url( '/' ) : '',
				'store_email'        => (string) get_option( 'woocommerce_email_from_address', '' ),
				'store_phone'        => trim( (string) get_option( 'woocommerce_store_phone', '' ) ),
				// 1.3.1 (#203) How often it comes, and the plugin's own safety state: what's off, what rests, its errors (no personal data).
				'heartbeat_every'    => self::HEARTBEAT_EVERY,
				'safe'               => Thenia_Safe::state(),
				// The pages the watch opens (the store's own cart / checkout addresses, whatever their slug).
				'cart_url'           => function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : '',
				'checkout_url'       => function_exists( 'wc_get_checkout_url' ) ? (string) wc_get_checkout_url() : '',
			)
		);
		if ( Thenia_Safe::on( 'sync' ) ) {
			self::flush();
			return;
		}
		// 1.3.1 (#203) Sending switched off («all» / «sync») or resting: the signal still goes, alone — Thenia keeps
		// seeing the store, and its answer is how a switched-off function is switched back on.
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE type = %s ORDER BY id DESC LIMIT 1', self::table(), 'heartbeat' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
		if ( ! $row ) {
			return;
		}
		$answer = self::post( '/api/plugin/events', array( 'events' => array( array( 'id' => $row->event_id, 'type' => 'heartbeat', 'occurred_at' => gmdate( 'c' ), 'data' => json_decode( $row->payload, true ) ) ) ) );
		if ( is_array( $answer ) ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE type = %s', self::table(), 'heartbeat' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
			self::apply_answer( $answer );
		}
	}

	/** The store's postal address from WooCommerce → Settings → General, on one line (empty without street or city). */
	public static function store_address() {
		$street = trim( get_option( 'woocommerce_store_address', '' ) . ' ' . get_option( 'woocommerce_store_address_2', '' ) );
		$city   = trim( get_option( 'woocommerce_store_postcode', '' ) . ' ' . get_option( 'woocommerce_store_city', '' ) );
		if ( '' === $street || '' === $city ) {
			return '';
		}
		$code    = strtoupper( (string) strtok( (string) get_option( 'woocommerce_default_country', '' ), ':' ) );
		$country = '';
		if ( $code && function_exists( 'WC' ) && WC()->countries ) {
			$all     = WC()->countries->get_countries();
			$country = isset( $all[ $code ] ) ? html_entity_decode( $all[ $code ] ) : '';
		}
		return implode( ', ', array_filter( array( $street, $city, $country ) ) );
	}

	/**
	 * The site's logo as its theme keeps it (1.5.3, class-thenia-logo.php: WordPress's own logo, then the popular themes'
	 * and builders' settings) — never the site icon any more (sent apart, Thenia's last resort). '' when none.
	 */
	public static function logo_url() {
		if ( class_exists( 'Thenia_Logo' ) ) {
			return Thenia_Logo::theme_logo();
		}
		$id  = (int) get_theme_mod( 'custom_logo' );
		$url = $id ? wp_get_attachment_image_url( $id, 'full' ) : '';
		return $url ? esc_url_raw( (string) $url ) : '';
	}

	/** The same address as separate fields (street, postcode, city, ISO country) — the form before payment pre-fills each. */
	public static function store_address_parts() {
		return array(
			'street'   => trim( get_option( 'woocommerce_store_address', '' ) . ' ' . get_option( 'woocommerce_store_address_2', '' ) ),
			'postcode' => trim( (string) get_option( 'woocommerce_store_postcode', '' ) ),
			'city'     => trim( (string) get_option( 'woocommerce_store_city', '' ) ),
			'country'  => strtoupper( (string) strtok( (string) get_option( 'woocommerce_default_country', '' ), ':' ) ),
		);
	}

	public static function queued_count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table: always read fresh, never cached.
	}

	/** 1.5.0 How many rows of these types are still in the queue (the history's «done» waits for none). */
	public static function queued_of( array $types ) {
		global $wpdb;
		$types = array_values( array_filter( $types, 'is_string' ) );
		if ( empty( $types ) ) {
			return 0;
		}
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own queue table; $in is only «%s, %s, …» placeholders built above.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE type IN ($in)", array_merge( array( self::table() ), $types ) ) );
	}

	// ---- Signed requests (HMAC-SHA256 over "<timestamp>.<body>", the store's shared secret).

	public static function sign( $secret, $timestamp, $body ) {
		return base64_encode( hash_hmac( 'sha256', $timestamp . '.' . $body, $secret, true ) );
	}

	public static function verify( $secret, $timestamp, $signature, $body ) {
		if ( '' === $secret || ! is_numeric( $timestamp ) || abs( time() - (int) $timestamp ) > 300 ) {
			return false;
		}
		return hash_equals( self::sign( $secret, (int) $timestamp, $body ), (string) $signature );
	}

	/** POST to Thenia, signed. Returns the decoded JSON answer, or null on any failure. */
	public static function post( $path, array $body, $timeout = self::TIMEOUT ) {
		$secret = Thenia_Settings::secret();
		if ( '' === $secret ) {
			return null;
		}
		$json = wp_json_encode( $body );
		$ts   = time();
		$res  = wp_remote_post(
			Thenia_Settings::app_url( $path ),
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Content-Type'       => 'application/json',
					'X-Thenia-Store'     => (string) Thenia_Settings::store_id(),
					'X-Thenia-Timestamp' => (string) $ts,
					'X-Thenia-Signature' => self::sign( $secret, $ts, $json ),
				),
				'body'    => $json,
			)
		);
		if ( is_wp_error( $res ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		// 1.4.3 The store no longer exists in Thenia (deleted, or disconnected from the app): forget the connection here, so
		// the page shows «Σύνδεση με Thenia» again. Only this exact answer — never any other refusal (a wrong clock, a
		// network error) — so a live store is never disconnected by mistake.
		if ( 410 === $code ) {
			$gone = json_decode( wp_remote_retrieve_body( $res ), true );
			// (uninstall.php loads only the client and the settings: there the options go anyway)
			if ( is_array( $gone ) && isset( $gone['error'] ) && 'store_gone' === $gone['error'] && class_exists( 'Thenia_Connect' ) ) {
				Thenia_Connect::forget_gone_store();
			}
			return null;
		}
		if ( 200 !== $code ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : null;
	}
}
