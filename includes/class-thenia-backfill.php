<?php
/**
 * 1.5.0 (product decision 2026-11-22, as Klaviyo: the store SENDS) The store's history, sent by the store itself.
 *
 * Thenia's answer to any batch the plugin sends may carry `backfill`: { id, kinds: ["products", "orders"], since }.
 *  - since null → everything (a new store's onboarding); since an ISO time → only what changed since then (a gap: e.g.
 *    while a host's firewall blocked Thenia's own asking).
 * The plugin then pages through its own database in WP-Cron (never while a visitor waits), queues each page as normal
 * events — orders as the very same «order» events as live ones (the same event id: never twice), products as
 * «backfill_products» — and sends them through the one queue (its retries and pauses), a few pages per run, each run
 * time-limited, with a «backfill_progress» each run. «backfill_done» { id, counts } goes only once nothing of the
 * history is left in the queue (never before the pages themselves). A request already done is never run again; a new
 * id starts over.
 *
 * 1.5.1 (product decision 2026-11-22 21:08, «a sign-up never waits for a visit to the site»): WP-Cron runs only when
 * someone visits the site, and a new store with little traffic waited with its history half sent. Now each run starts
 * the next one AT ONCE through a request of the site to itself (a «loopback», as WooCommerce's own Action Scheduler
 * does), signed with a key of this request only; WP-Cron stays as the fallback. A request Thenia no longer needs (the
 * import completed by Thenia's own asking first) is stopped by Thenia's answer («backfill_stop»).
 *
 * 1.5.2 (product decision 2026-11-23, as Klaviyo and the big tools): the orders of the history go in PACKETS — a page of
 * orders as a few «backfill_orders» events (each a packet of orders, its id from the request and the orders' own
 * fingerprints: a packet sent again is never written twice, and Thenia's upsert is keyed by the order's id anyway), which
 * Thenia writes in one go. Live orders keep their own «order» event. A send never goes over MAX_REQUEST_BYTES
 * (Thenia_Client), a history send waits longer for Thenia's answer (its own run, never a visitor), and a run asks PHP for
 * time like WooCommerce's own exports (shared hosting's 30 s default).
 *
 * 1.5.3 (product decision 2026-11-23: from the connection to the analysis never more than 45 minutes, whatever the store's
 * size; the onboarding as painless as possible, nothing new for the owner): the orders newest first (as Klaviyo), and
 * once every order of the last RECENT_DAYS is in, a «backfill_recent» at once — Thenia starts the analysis then, the older
 * history goes on quietly (the same packets, never twice). Pages by offset, their size following the site: a page that
 * took long → half the size and a short pause; a quick one → larger (never past what Thenia asks, «backfill_tune»);
 * a run ends early when PHP's memory is getting full (the next run starts fresh). The next run is started with a
 * loopback that waits up to a second (a 10 ms one is dropped by some hosts before it is even sent — the likely pause of
 * the 23/11 test), any answer of Thenia restarts a chain that stopped, and Thenia can wake the history itself (the signed
 * switches, «backfill_kick»). The heartbeat carries the store's totals (products, orders): Thenia's expected time.
 *
 * Safe by construction (#203): every callback through Thenia_Safe (the function «backfill»); switched off or resting →
 * nothing runs, the site never notices; one order that cannot be built is skipped (counted), never the whole history.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Backfill {

	const OPTION   = 'thenia_backfill';
	const HOOK     = 'thenia_backfill';
	const PAGE     = 50;
	/** 1.5.2 Orders read per page, and orders per packet (≈ 25 × a few KB: far under any request limit, PHP 7.4's memory). */
	const ORDER_PAGE  = 100;
	const ORDER_CHUNK = 25;
	/** 1.5.2 (review) …and at most about this many bytes per packet (orders with very long lines: smaller packets). */
	const PACKET_BYTES = 1000000;
	/** 1.5.2 Seconds a history send waits for Thenia to write its packets (the usual send: 4). */
	const SEND_TIMEOUT = 20;
	/** Seconds of work per run (WP-Cron runs in its own request, never a visitor's). */
	const RUN_SECONDS = 40;
	/** 1.5.3 The analysis can start once every order of this many days is in (newest first). */
	const RECENT_DAYS = 730;
	/** 1.5.3 A page that took longer than this (seconds) → half the size and a short pause; quicker than FAST → larger. */
	const SLOW_PAGE = 8;
	const FAST_PAGE = 2;
	const MIN_PAGE  = 20;
	const MAX_ORDER_PAGE   = 200;
	const MAX_PRODUCT_PAGE = 100;
	/** 1.5.3 A run ends early past this share of PHP's memory limit (the next run starts fresh). */
	const MEMORY_SHARE = 0.7;
	/** At most this many events waiting in the queue before more history is read (the queue drains first). */
	const QUEUE_CAP = 150;
	/** A safety stop: never more pages than this for one kind (500 000 rows), whatever WooCommerce answers. */
	const MAX_PAGES = 10000;
	const KINDS = array( 'products', 'orders' );
	/** The queue rows that are history (the «done» waits until none is left). */
	const HISTORY_TYPES = array( 'order', 'backfill_orders', 'backfill_products', 'build_order' );
	/** 1.5.1 The loopback's action (admin-ajax.php), and the lock that keeps one run at a time. */
	const KICK_ACTION = 'thenia_backfill_kick';
	const LOCK        = 'thenia_backfill_lock';
	/** An open request whose last run is older than this is started again by any answer of Thenia (a broken chain). */
	const RESTART_AFTER = 20;

	public static function init() {
		Thenia_Safe::add_action( 'backfill', self::HOOK, array( __CLASS__, 'run' ) );
		// 1.5.1 the next run at once, never waiting for a visit (a request of the site to itself, signed by this request's key)
		Thenia_Safe::add_action( 'backfill', 'wp_ajax_nopriv_' . self::KICK_ACTION, array( __CLASS__, 'on_kick' ) );
		Thenia_Safe::add_action( 'backfill', 'wp_ajax_' . self::KICK_ACTION, array( __CLASS__, 'on_kick' ) );
		// A request still open and no run scheduled (a host where WP-Cron lags): schedule one.
		$s = self::state();
		if ( $s && empty( $s['done'] ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
		}
	}

	/** The open request (or null). */
	public static function state() {
		$s = get_option( self::OPTION );
		return is_array( $s ) ? $s : null;
	}

	/**
	 * Pure: whether an answer's request is a new one to start (a valid id, not the one already open or done). Kinds are
	 * kept only if known, in the fixed order (products first: an order's lines then find their products).
	 */
	public static function new_request( $req, $current ) {
		if ( ! is_array( $req ) || empty( $req['id'] ) || ! is_string( $req['id'] ) || strlen( $req['id'] ) > 100 ) {
			return null;
		}
		if ( is_array( $current ) && isset( $current['id'] ) && $current['id'] === $req['id'] ) {
			return null;
		}
		$asked = isset( $req['kinds'] ) && is_array( $req['kinds'] ) ? $req['kinds'] : self::KINDS;
		$kinds = array_values( array_intersect( self::KINDS, $asked ) );
		if ( empty( $kinds ) ) {
			return null;
		}
		$since = isset( $req['since'] ) && is_string( $req['since'] ) && strtotime( $req['since'] ) ? gmdate( 'c', strtotime( $req['since'] ) ) : null;
		return array(
			'id'       => $req['id'],
			'kinds'    => $kinds,
			'since'    => $since,
			'kind'     => 0,
			'offset'   => 0,
			'page'     => 1,
			'first'    => 0,
			'counts'   => array(),
			'failed'   => 0,
			'finished' => false,
			'done'     => false,
			'started'  => time(),
		);
	}

	/** From Thenia's answer (Thenia_Client::apply_answer). */
	public static function from_answer( $answer ) {
		if ( ! is_array( $answer ) ) {
			return;
		}
		// 1.5.1 Thenia no longer needs this request (its own asking completed the import first): done, nothing more is read.
		if ( isset( $answer['backfill_stop'] ) && is_string( $answer['backfill_stop'] ) ) {
			$open = self::state();
			if ( $open && empty( $open['done'] ) && $open['id'] === $answer['backfill_stop'] ) {
				$open['done']    = true;
				$open['stopped'] = true;
				update_option( self::OPTION, $open, true );
				return;
			}
		}
		if ( ! isset( $answer['backfill'] ) ) {
			return;
		}
		$next = self::new_request( $answer['backfill'], self::state() );
		if ( ! $next ) {
			// the same request still open: a chain that broke (a loopback the host refused) starts again — 1.5.3: counted
			// from the END of the last run (a run going on holds the lock, so a kick then does nothing)
			$open = self::state();
			if ( $open && empty( $open['done'] ) ) {
				self::tune( $open, $answer );
				$since = ! empty( $open['ended'] ) ? (int) $open['ended'] : ( empty( $open['ran'] ) ? 0 : (int) $open['ran'] );
				if ( ! $since || time() - $since > self::RESTART_AFTER ) {
					self::kick();
				}
			}
			return;
		}
		self::tune( $next, $answer );
		$next['kick'] = wp_generate_password( 32, false );
		update_option( self::OPTION, $next, true );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
		self::kick();
	}

	/** 1.5.3 What Thenia asks of the page size («backfill_tune»: {max_page}), kept in the request (only a smaller maximum). */
	private static function tune( array &$s, $answer ) {
		$t = isset( $answer['backfill_tune'] ) && is_array( $answer['backfill_tune'] ) ? $answer['backfill_tune'] : null;
		if ( ! $t || ! isset( $t['max_page'] ) ) {
			return;
		}
		$max = max( self::MIN_PAGE, min( self::MAX_ORDER_PAGE, (int) $t['max_page'] ) );
		if ( empty( $s['max_page'] ) || (int) $s['max_page'] !== $max ) {
			$s['max_page'] = $max;
			$now = self::state();
			if ( $now && $now['id'] === $s['id'] ) {
				$now['max_page'] = $max;
				update_option( self::OPTION, $now, true );
			}
		}
	}

	/**
	 * 1.5.1 Starts a run now, in a request of the site to itself (never waits for it: the visitor's or Thenia's request
	 * goes on at once). Nothing when a run is going on (it starts the next one itself) or the request is done.
	 */
	public static function kick() {
		$s = self::state();
		if ( ! $s || ! empty( $s['done'] ) || empty( $s['kick'] ) || get_transient( self::LOCK ) ) {
			return;
		}
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				// 1.5.3 waits up to a second (the run itself goes on: ignore_user_abort) — a 10 ms non-blocking request is
				// dropped by some hosts before it is even sent, and the history then waited for a visit
				'timeout'   => 1,
				'blocking'  => true,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter, as wp-cron does.
				'body'      => array(
					'action' => self::KICK_ACTION,
					'token'  => $s['kick'],
				),
			)
		);
	}

	/** 1.5.1 The loopback: only with the open request's own key; runs like the WP-Cron run. */
	public static function on_kick() {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- a server-to-itself loopback with no user session: authorised by the run's one-time secret (hash_equals below), as wp-cron's doing_wp_cron key.
		$s     = self::state();
		if ( ! $s || empty( $s['kick'] ) || '' === $token || ! hash_equals( (string) $s['kick'], $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		ignore_user_abort( true );
		self::run();
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/** Saves the request only if it is still the open one (a newer request from an answer in between always wins). */
	private static function save( array $s ) {
		$now = self::state();
		if ( ! $now || $now['id'] !== $s['id'] ) {
			return false;
		}
		// 1.5.1 (review) a request done or stopped meanwhile (another request of the site) is never opened again
		if ( ! empty( $now['done'] ) && empty( $s['done'] ) ) {
			return false;
		}
		update_option( self::OPTION, $s, true );
		return true;
	}

	/** One run: a few pages of the current kind, then the queue is sent; the next run is scheduled while not done. */
	public static function run() {
		$s = self::state();
		if ( ! $s || ! empty( $s['done'] ) || ! Thenia_Settings::is_connected() ) {
			return;
		}
		// 1.5.1 one run at a time (WP-Cron and the loopback may both start one)
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		// (review) longer than a run can last (PHP's 120 s below, a last page and its send)
		set_transient( self::LOCK, 1, 180 );
		// 1.5.2 a page and its send may take longer than shared hosting's 30 s default (as WooCommerce's own exports do)
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 120 );
		}
		// (review) a request opened by 1.5.2 (pages, no offset): its orders go on from the top, newest first (duplicates harmless)
		if ( ! isset( $s['offset'] ) ) {
			$s['offset'] = 0;
		}
		$s['ran'] = time();
		if ( ! self::save( $s ) ) {
			delete_transient( self::LOCK );
			return;
		}
		// (review) where PHP's time limit could not be raised (a hard 30 s), the run ends in time for its last send
		$max    = (int) ini_get( 'max_execution_time' );
		$budget = $max > 0 && $max < self::RUN_SECONDS + self::SEND_TIMEOUT + 5 ? max( 5, $max - self::SEND_TIMEOUT - 5 ) : self::RUN_SECONDS;
		$until  = time() + $budget;
		$limit = self::memory_limit();
		// (review) progress is reported only when this run really moved (pages queued, or history left the queue)
		$moved   = false;
		$history = Thenia_Client::queued_of( self::HISTORY_TYPES );
		while ( time() < $until && empty( $s['done'] ) ) {
			if ( ! empty( $s['finished'] ) ) {
				// Every page is queued: «done» only once none of the history is left in the queue (sent, or given up).
				if ( Thenia_Client::queued_of( self::HISTORY_TYPES ) > 0 ) {
					Thenia_Client::flush( self::SEND_TIMEOUT );
					if ( Thenia_Client::queued_of( self::HISTORY_TYPES ) > 0 ) {
						break;
					}
				}
				$s['done'] = true;
				Thenia_Client::enqueue( 'backfill_done', array( 'id' => $s['id'], 'since' => $s['since'], 'counts' => $s['counts'], 'failed' => (int) $s['failed'], 'truncated' => ! empty( $s['truncated'] ) ), 'backfill-done-' . md5( $s['id'] ) );
				self::save( $s );
				// 1.5.2 (test 2026-11-23) «done» goes NOW: 1.5.1 left it queued — the run ends here with no next run and no
				// kick, and the loopback's own request never sends (WP-Cron does, i.e. a visit) — so the analysis waited
				self::send_now();
				break;
			}
			if ( Thenia_Client::queued_count() > self::QUEUE_CAP ) {
				// The queue drains first (its own retries and pauses) — never piled up.
				Thenia_Client::flush( self::SEND_TIMEOUT );
				if ( Thenia_Client::queued_count() > self::QUEUE_CAP ) {
					break;
				}
				continue;
			}
			$kind = $s['kinds'][ $s['kind'] ];
			// The live switches count here too: orders / products switched off or resting → wait (nothing skipped).
			if ( ! Thenia_Safe::on( 'orders' === $kind ? 'orders' : 'products' ) ) {
				break;
			}
			$size  = self::size_of( $s, $kind );
			$t0    = microtime( true );
			$items = 'orders' === $kind ? self::order_page( $s, $size ) : self::product_ids( $s, $size );
			$ids   = array_map( array( __CLASS__, 'id_of' ), $items );
			$first = empty( $ids ) ? 0 : (int) $ids[0];
			// A page answered again: (review) newest first, new orders between two pages shift it — it is sent as it is (it may
			// hold orders not sent yet; one sent twice is written once, by its id). Three in a row (a query that ignores the
			// offset) end this kind — never an endless loop.
			$same         = $first && $first === (int) $s['first'] && (int) $s['offset'] > 0;
			$s['repeats'] = $same ? ( isset( $s['repeats'] ) ? (int) $s['repeats'] : 0 ) + 1 : 0;
			$repeat       = $s['repeats'] >= 3;
			$newest       = null;
			if ( ! $repeat ) {
				$recent_n      = 0;
				$recent_fail_n = 0;
				// (review 3) the same cutoff as the count it is compared with (read once), never a moving one
				if ( 'orders' === $kind && empty( $s['since'] ) && ! isset( $s['recent_total'] ) ) {
					$s['recent_cutoff'] = time() - self::RECENT_DAYS * DAY_IN_SECONDS;
					$s['recent_total']  = self::recent_total( (int) $s['recent_cutoff'] );
				}
				$cutoff        = isset( $s['recent_cutoff'] ) ? (int) $s['recent_cutoff'] : time() - self::RECENT_DAYS * DAY_IN_SECONDS;
				$page_failed   = 'orders' === $kind ? self::queue_orders( $items, $s['id'], $newest, $recent_n, $cutoff, $recent_fail_n ) : self::queue_products_page( $ids, $s['id'] );
				$s['failed'] += $page_failed;
				$s['recent_sent'] = ( isset( $s['recent_sent'] ) ? (int) $s['recent_sent'] : 0 ) + $recent_n;
				// (review 5) only orders of the window that could not be built — each by its own date (never products, never an
				// order whose date cannot be read: the 35' rule then)
				if ( $recent_fail_n ) {
					$s['recent_failed'] = ( isset( $s['recent_failed'] ) ? (int) $s['recent_failed'] : 0 ) + $recent_fail_n;
				}
				$s['counts'][ $kind ] = ( isset( $s['counts'][ $kind ] ) ? (int) $s['counts'][ $kind ] : 0 ) + count( $ids );
				$moved = $moved || count( $ids ) > 0;
			} else {
				// a query that ignored the offset: said in «done» (the history may be cut), never silently
				$s['truncated'] = true;
			}
			// 1.5.3 the next page's size follows how long this one took (a slow site: smaller pages and a short pause)
			$took = microtime( true ) - $t0;
			$slow = self::next_size( $s, $kind, $size, $took );
			if ( $repeat || count( $ids ) < $size || $s['page'] >= self::MAX_PAGES ) {
				++$s['kind'];
				$s['page']   = 1;
				$s['offset'] = 0;
				$s['first']  = 0;
				$s['repeats'] = 0;
				if ( $s['kind'] >= count( $s['kinds'] ) ) {
					$s['finished'] = true;
				}
			} else {
				++$s['page'];
				$s['offset'] = (int) $s['offset'] + count( $ids );
				$s['first']  = $first;
			}
			// 1.5.3 every order of the last RECENT_DAYS is in (newest first, an import): Thenia may start the analysis now
			// (review) when as many orders of the last RECENT_DAYS are sent as the store has (WooCommerce's own count, read
			// once) — old orders imported with high ids never fire it early; the count unreadable: once a whole page is older
			$recent = false;
			if ( 'orders' === $kind && empty( $s['since'] ) && empty( $s['recent'] ) && ! $same ) {
				if ( ! isset( $s['recent_total'] ) ) {
					$s['recent_cutoff'] = time() - self::RECENT_DAYS * DAY_IN_SECONDS;
					$s['recent_total']  = self::recent_total( (int) $s['recent_cutoff'] );
				}
				// (an order that cannot be built is never sent: counted as done, so the signal never waits for it)
				$recent = $s['recent_total'] >= 0
					? (int) $s['recent_sent'] + ( isset( $s['recent_failed'] ) ? (int) $s['recent_failed'] : 0 ) >= (int) $s['recent_total'] && ( (int) $s['recent_total'] > 0 || null !== $newest )
					: null !== $newest && $newest < time() - self::RECENT_DAYS * DAY_IN_SECONDS;
			}
			if ( $recent ) {
				$s['recent'] = true;
				Thenia_Client::enqueue( 'backfill_recent', array( 'id' => $s['id'], 'days' => self::RECENT_DAYS, 'counts' => $s['counts'] ), 'backfill-recent-' . md5( $s['id'] ) );
			}
			if ( ! self::save( $s ) ) {
				delete_transient( self::LOCK );
				self::kick();
				return; // a newer request arrived: it runs next (at once)
			}
			if ( $recent ) {
				self::send_now();
			} else {
				Thenia_Client::flush( self::SEND_TIMEOUT );
			}
			$latest = self::state();
			if ( ! $latest || $latest['id'] !== $s['id'] || ! empty( $latest['done'] ) ) {
				delete_transient( self::LOCK );
				self::kick();
				return; // a newer request, or Thenia said «stop»
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
			// 1.5.3 PHP's memory getting full: this run ends here, the next one starts fresh (at once)
			if ( $limit > 0 && memory_get_usage( true ) > self::MEMORY_SHARE * $limit ) {
				$moved = true;
				break;
			}
			if ( $slow ) {
				sleep( 1 );
			}
		}
		if ( Thenia_Client::queued_of( self::HISTORY_TYPES ) < $history ) {
			$moved = true;
		}
		if ( empty( $s['done'] ) && $moved ) {
			Thenia_Client::enqueue( 'backfill_progress', array( 'id' => $s['id'], 'kind' => $s['kinds'][ min( $s['kind'], count( $s['kinds'] ) - 1 ) ], 'page' => (int) $s['page'], 'counts' => $s['counts'], 'size' => self::size_of( $s, $s['kinds'][ min( $s['kind'], count( $s['kinds'] ) - 1 ) ] ) ), 'backfill-progress-' . md5( $s['id'] . '|' . time() ) );
		}
		// 1.5.2 every run ends with a send: nothing of the history (progress, «done», a last packet) waits in the queue
		// for a visit to the site
		self::send_now();
		if ( empty( $s['done'] ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::HOOK );
		}
		// 1.5.3 when this run ended (any answer of Thenia restarts a chain that stopped, counted from here)
		$end = self::state();
		if ( $end && $end['id'] === $s['id'] ) {
			$end['ended'] = time();
			update_option( self::OPTION, $end, true );
		}
		delete_transient( self::LOCK );
		// 1.5.1 a run that moved starts the next one at once (one that did not — Thenia unreachable, the queue full, a
		// switch off — waits for WP-Cron's minute: never a fast loop)
		if ( empty( $s['done'] ) && $moved ) {
			self::kick();
		}
	}

	/**
	 * 1.5.2 Sends the queue now, from this run's own request (a loopback's or WP-Cron's — never a visitor's). Another send
	 * of the site holding the lock: a short wait and again (a few times), so «done» never stays behind it.
	 */
	private static function send_now() {
		for ( $i = 0; $i < 3; $i++ ) {
			Thenia_Client::flush( self::SEND_TIMEOUT );
			if ( ! Thenia_Client::send_locked() ) {
				return;
			}
			sleep( 2 );
		}
	}

	/** 1.5.3 The store's totals — products and orders — from WordPress's / WooCommerce's own cached counts. Never throws. */
	public static function totals() {
		$out = array( 'products' => null, 'orders' => null );
		try {
			if ( function_exists( 'wp_count_posts' ) ) {
				$c = wp_count_posts( 'product' );
				$n = 0;
				foreach ( array( 'publish', 'private', 'draft', 'pending', 'future' ) as $st ) {
					$n += isset( $c->$st ) ? (int) $c->$st : 0;
				}
				$out['products'] = $n;
			}
			if ( function_exists( 'wc_orders_count' ) && function_exists( 'wc_get_order_statuses' ) ) {
				$n = 0;
				foreach ( array_keys( wc_get_order_statuses() ) as $st ) {
					if ( 'wc-checkout-draft' !== $st ) {
						$n += (int) wc_orders_count( substr( $st, 3 ) );
					}
				}
				$out['orders'] = $n;
			}
		} catch ( \Throwable $e ) {
			return $out;
		}
		return $out;
	}

	/** 1.5.2 How many ids one page of this kind reads at first. Pure. */
	public static function page_size( $kind ) {
		return 'orders' === $kind ? self::ORDER_PAGE : self::PAGE;
	}

	/** 1.5.3 This kind's page size now (it follows the site; never past Thenia's maximum). Pure. */
	public static function size_of( array $s, $kind ) {
		$size = isset( $s['size'][ $kind ] ) ? (int) $s['size'][ $kind ] : self::page_size( $kind );
		$max  = 'orders' === $kind ? self::MAX_ORDER_PAGE : self::MAX_PRODUCT_PAGE;
		if ( ! empty( $s['max_page'] ) ) {
			$max = min( $max, (int) $s['max_page'] );
		}
		return max( self::MIN_PAGE, min( $max, $size ) );
	}

	/** 1.5.3 Pure-ish: the next page's size from how long this one took (seconds); true = slow (a short pause first). */
	public static function next_size( array &$s, $kind, $size, $took ) {
		if ( $took > self::SLOW_PAGE ) {
			$s['size'][ $kind ] = max( self::MIN_PAGE, (int) floor( $size / 2 ) );
			return true;
		}
		if ( $took < self::FAST_PAGE ) {
			$s['size'][ $kind ] = (int) ceil( $size * 1.5 );
		}
		return false;
	}

	/** 1.5.3 PHP's memory limit in bytes (0 = none). */
	private static function memory_limit() {
		$v = (string) ini_get( 'memory_limit' );
		if ( '' === $v || '-1' === $v ) {
			return 0;
		}
		return function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( $v ) : (int) $v;
	}

	/** An order object's (or an id's) id. */
	public static function id_of( $item ) {
		return is_object( $item ) && method_exists( $item, 'get_id' ) ? (int) $item->get_id() : (int) $item;
	}

	/**
	 * 1.5.3 One page of orders, NEWEST first, as objects (WooCommerce loads a page in one go: fewer calls per order),
	 * by offset (the size changes with the site).
	 */
	private static function order_page( array $s, $size ) {
		$args = array(
			'limit'   => (int) $size,
			'offset'  => (int) $s['offset'],
			'orderby' => 'ID',
			'order'   => 'DESC',
			'return'  => 'objects',
			'type'    => 'shop_order',
			'status'  => array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) ),
		);
		if ( $s['since'] ) {
			$args['date_modified'] = '>=' . strtotime( $s['since'] );
		}
		return array_values( (array) wc_get_orders( $args ) );
	}

	/** (review 5) An order's creation time, or 0 when it cannot be read (never throws). */
	private static function created_at( $order ) {
		try {
			$d = is_object( $order ) && method_exists( $order, 'get_date_created' ) ? $order->get_date_created() : null;
			return $d && method_exists( $d, 'getTimestamp' ) ? (int) $d->getTimestamp() : 0;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * (review 2026-11-23) How many orders of the last RECENT_DAYS the store has (the same statuses as the pages), or -1 when
	 * it cannot be read (never a stop: the page rule then).
	 */
	private static function recent_total( $cutoff ) {
		try {
			$r = wc_get_orders(
				array(
					'limit'        => 1,
					'paginate'     => true,
					'return'       => 'ids',
					'type'         => 'shop_order',
					'status'       => array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) ),
					'date_created' => '>=' . (int) $cutoff,
				)
			);
			return is_object( $r ) && isset( $r->total ) ? (int) $r->total : -1;
		} catch ( \Throwable $e ) {
			return -1;
		}
	}

	/** One page of product ids (oldest first), by offset. */
	private static function product_ids( array $s, $size ) {
		$args = array(
			'limit'   => (int) $size,
			'offset'  => (int) $s['offset'],
			'orderby' => 'ID',
			'order'   => 'ASC',
			'return'  => 'ids',
			'status'  => array( 'publish', 'private', 'draft', 'pending', 'future' ),
		);
		if ( $s['since'] ) {
			$args['date_modified'] = '>=' . strtotime( $s['since'] );
		}
		return array_map( 'intval', (array) wc_get_products( $args ) );
	}

	/**
	 * 1.5.2 A page of orders in packets («backfill_orders», ORDER_CHUNK orders each, with the request id); each order in
	 * the same shape a live change sends. One that cannot be built is skipped (counted). Returns the failed.
	 */
	private static function queue_orders( array $orders, $request, &$newest = null, &$recent_n = 0, $cutoff = 0, &$recent_fail_n = 0 ) {
		$failed = 0;
		$items  = array();
		$keys   = array();
		foreach ( $orders as $order ) {
			try {
				$payload = Thenia_Orders::payload( $order );
				if ( $payload ) {
					$keys[]  = self::id_of( $order ) . ':' . Thenia_Orders::fingerprint( $payload );
					$items[] = $payload;
					// 1.5.3 the page's NEWEST order date, for the «last RECENT_DAYS are in» signal (the whole page older than that)
					$at = isset( $payload['order']['date_created_gmt'] ) ? strtotime( (string) $payload['order']['date_created_gmt'] . ' UTC' ) : false;
					if ( $at && ( null === $newest || $at > $newest ) ) {
						$newest = $at;
					}
					if ( $at && $cutoff && $at >= $cutoff ) {
						++$recent_n;
					}
				}
			} catch ( \Throwable $e ) {
				++$failed;
				if ( $cutoff && self::created_at( $order ) >= $cutoff ) {
					++$recent_fail_n;
				}
			}
		}
		foreach ( self::packets( $items, $keys, $request ) as $packet ) {
			Thenia_Client::enqueue( 'backfill_orders', $packet['data'], $packet['id'] );
		}
		return $failed;
	}

	/**
	 * 1.5.2 Pure: the packets of a page — ORDER_CHUNK orders each, in order; the id is the request and the orders' own
	 * fingerprints (the same packet unchanged → the same id: Thenia applies it once; an order changed → a new id).
	 */
	public static function packets( array $items, array $keys, $request ) {
		$groups = array();
		$chunk  = array();
		$ks     = array();
		$bytes  = 0;
		foreach ( array_values( $items ) as $i => $item ) {
			$size = strlen( (string) wp_json_encode( $item ) );
			if ( ! empty( $chunk ) && ( count( $chunk ) >= self::ORDER_CHUNK || $bytes + $size > self::PACKET_BYTES ) ) {
				$groups[] = array( $chunk, $ks );
				$chunk    = array();
				$ks       = array();
				$bytes    = 0;
			}
			$chunk[] = $item;
			$ks[]    = isset( $keys[ $i ] ) ? $keys[ $i ] : (string) $i;
			$bytes  += $size;
		}
		if ( ! empty( $chunk ) ) {
			$groups[] = array( $chunk, $ks );
		}
		$out = array();
		foreach ( $groups as $g ) {
			$out[] = array(
				'id'   => 'backfill-orders-' . md5( (string) $request . '|' . implode( ',', $g[1] ) ),
				'data' => array( 'request' => (string) $request, 'orders' => $g[0] ),
			);
		}
		return $out;
	}

	/** A page of products as «backfill_products» (with the request id: an import page is never «new»). */
	private static function queue_products_page( array $ids, $request ) {
		try {
			Thenia_Products::queue_products( $ids, 'backfill_products', $request );
			return 0;
		} catch ( \Throwable $e ) {
			return count( $ids );
		}
	}
}
