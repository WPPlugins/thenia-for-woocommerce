<?php
/**
 * 1.3.0 (#200, 193-β) «Οι προτιμήσεις του πελάτη»: the store's own page of the question «what do you usually look for»,
 * with the store's theme (get_header() / get_footer(): its menu, logo, fonts, colours, footer).
 *
 * ZERO RISK for everything else: this file is loaded ONLY on a request that carries ?thenia-preferences=<key>
 * (thenia-for-woocommerce.php); no other page, the checkout, the orders or the sync ever run any of it.
 *
 *  - The key is signed by Thenia with this site's shared secret; it is checked here first (signature, store, expiry), so
 *    a wrong key never reaches Thenia and simply lands on the home page.
 *  - Every word, every button and the list of categories come from Thenia (signed call «load»); nothing is written here.
 *    Thenia says «off» (the page is closed for this store) → the home page, nothing shown.
 *  - «Αποθήκευση» sends the choices to Thenia (signed call «save») and goes straight to the products Thenia answers
 *    (?product_cat=a,b on this site), with the email's click token (thenia_c), so a sale in this visit counts.
 *    No «thank you» page. Thenia doesn't answer → the chosen categories of this site, the same token.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Preferences {

	const PARAM = 'thenia-preferences';
	/** At most this many categories on one products page; more → the first (the most popular). */
	const MAX_CATEGORIES = 12;

	/** The answer of «load», for the page being rendered. */
	private static $page = null;
	private static $key  = '';

	public static function init() {
		if ( ! self::requested() ) {
			return;
		}
		Thenia_Safe::add_action( 'preferences', 'template_redirect', array( __CLASS__, 'handle' ), 1 );
	}

	/** Pure: does this request ask for the page? */
	public static function requested() {
		return isset( $_GET[ self::PARAM ] ) && ! is_admin(); // phpcs:ignore WordPress.Security.NonceVerification -- a signed key, checked below.
	}

	// ---- The key (pure): base64url(JSON) . base64url(HMAC-SHA256(secret, base64url(JSON))) — lib/preferences/keys.ts.

	public static function b64u( $raw ) {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/** The key's data when its signature, store and expiry are right; else null. */
	public static function verify_key( $secret, $key, $store_id, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$key = (string) $key;
		if ( '' === (string) $secret || strlen( $key ) > 1000 || ! preg_match( '/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $key, $m ) ) {
			return null;
		}
		if ( ! hash_equals( self::b64u( hash_hmac( 'sha256', $m[1], $secret, true ) ), $m[2] ) ) {
			return null;
		}
		$b64  = strtr( $m[1], '-_', '+/' );
		$json = base64_decode( $b64 . str_repeat( '=', ( 4 - strlen( $b64 ) % 4 ) % 4 ), true );
		$data = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) || ! isset( $data['s'], $data['c'], $data['m'], $data['e'] ) ) {
			return null;
		}
		if ( (int) $data['s'] !== (int) $store_id || (int) $data['e'] < $now ) {
			return null;
		}
		return $data;
	}

	/** Pure: the products page of these categories on this site (comma = all of them on one page), with the click token. */
	public static function products_url( $home, array $slugs, $token ) {
		$slugs = array_values( array_unique( array_filter( array_map( 'strval', $slugs ) ) ) );
		if ( count( $slugs ) > self::MAX_CATEGORIES ) {
			$slugs = array( $slugs[0] );
		}
		$home  = rtrim( (string) $home, '/' ) . '/';
		$query = array();
		if ( $slugs ) {
			// WordPress keeps a Greek slug already encoded («%ce%b3…»): never encoded twice (as lib/preferences/ask.ts).
			$enc     = function ( $s ) {
				return preg_match( '/%[0-9a-f]{2}/i', $s ) ? $s : rawurlencode( $s );
			};
			$query[] = 'product_cat=' . implode( ',', array_map( $enc, $slugs ) );
		}
		if ( '' !== (string) $token ) {
			$query[] = 'thenia_c=' . rawurlencode( (string) $token );
		}
		return $query ? $home . '?' . implode( '&', $query ) : $home;
	}

	/** Pure: a Thenia answer's address is followed only when it is on this very site. */
	public static function same_site( $url, $home ) {
		$u = wp_parse_url( (string) $url );
		$h = wp_parse_url( (string) $home );
		return is_array( $u ) && is_array( $h ) && isset( $u['host'], $h['host'] ) && strtolower( $u['host'] ) === strtolower( $h['host'] )
			&& in_array( isset( $u['scheme'] ) ? $u['scheme'] : '', array( 'http', 'https' ), true );
	}

	// ---- The request.

	private static function click_token() {
		$raw = '';
		if ( isset( $_GET['thenia_c'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$raw = sanitize_text_field( wp_unslash( $_GET['thenia_c'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		} elseif ( isset( $_COOKIE[ Thenia_Attribution::COOKIE ] ) ) {
			$raw = sanitize_text_field( wp_unslash( $_COOKIE[ Thenia_Attribution::COOKIE ] ) );
		}
		return Thenia_Attribution::clean( $raw );
	}

	private static function go( $url ) {
		wp_safe_redirect( $url, 302 );
		exit;
	}

	public static function handle() {
		$home  = home_url( '/' );
		$token = self::click_token();
		$key   = isset( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link in a customer email, authorised by its signed key (verify_key below), no session.
		if ( ! Thenia_Settings::is_connected() || null === self::verify_key( Thenia_Settings::secret(), $key, Thenia_Settings::store_id() ) ) {
			self::go( self::products_url( $home, array(), $token ) );
		}
		self::$key = $key;
		// Never cached: the page is one customer's (page-cache plugins honour DONOTCACHEPAGE).
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the standard constant page-cache plugins read.
		}
		nocache_headers();
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			self::save( $home, $token );
		}
		// 1.3.1 (#203) At most 3"; no answer → straight to the products.
		$answer = Thenia_Client::post( '/api/plugin/preferences', array( 'action' => 'load', 'key' => $key ), 3 );
		if ( ! is_array( $answer ) || empty( $answer['ok'] ) || empty( $answer['texts'] ) || empty( $answer['groups'] ) ) {
			$to = is_array( $answer ) && ! empty( $answer['redirect'] ) && self::same_site( $answer['redirect'], $home ) ? $answer['redirect'] : self::products_url( $home, array(), $token );
			self::go( $to );
		}
		self::$page = $answer;
		Thenia_Safe::add_filter( 'preferences', 'wp_robots', array( __CLASS__, 'robots' ) );
		Thenia_Safe::add_filter( 'preferences', 'document_title_parts', array( __CLASS__, 'title' ) );
		Thenia_Safe::add_action( 'preferences', 'wp_enqueue_scripts', array( __CLASS__, 'scripts' ) );
		status_header( 200 );
		self::render( self::form_html( $answer, self::categories( $answer ) ) );
		exit;
	}

	/** The page inside the store's theme: a classic theme's header.php / footer.php, or a block theme's template parts. */
	private static function render( $content ) {
		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			get_header();
			echo $content; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in form_html.
			get_footer();
			return;
		}
		// Rendered before wp_head(), as WordPress's own block template canvas does, so their styles are printed in <head>.
		$header = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
		$footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );
		echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1">'; // phpcs:ignore WordPress.Security.EscapeOutput
		wp_head();
		echo '</head><body class="' . esc_attr( implode( ' ', get_body_class() ) ) . '">';
		wp_body_open();
		echo '<div class="wp-site-blocks">' . $header . $content . $footer . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- the theme's own blocks; form_html escapes.
		wp_footer();
		echo '</body></html>';
	}

	/** «Αποθήκευση»: to Thenia, then straight to the products. */
	private static function save( $home, $token ) {
		// phpcs:disable WordPress.Security.NonceVerification -- the signed key is the permission (one customer's link).
		$list   = function ( $name ) {
			return isset( $_POST[ $name ] ) && is_array( $_POST[ $name ] ) ? array_values( array_map( 'sanitize_text_field', wp_unslash( $_POST[ $name ] ) ) ) : array();
		};
		$choice = array(
			'action'     => 'save',
			'key'        => self::$key,
			'groups'     => $list( 'thenia_groups' ),
			'boy'        => ! empty( $_POST['thenia_boy'] ),
			'girl'       => ! empty( $_POST['thenia_girl'] ),
			'ages'       => $list( 'thenia_ages' ),
			'all'        => ! empty( $_POST['thenia_all'] ),
			'categories' => $list( 'thenia_categories' ),
		);
		// phpcs:enable
		$answer = Thenia_Client::post( '/api/plugin/preferences', $choice, 4 );
		if ( is_array( $answer ) && ! empty( $answer['ok'] ) && ! empty( $answer['redirect'] ) && self::same_site( $answer['redirect'], $home ) ) {
			// The small line above the products — Thenia's own text.
			if ( ! empty( $answer['confirm'] ) && function_exists( 'wc_add_notice' ) && function_exists( 'WC' ) && WC()->session ) {
				if ( ! WC()->session->has_session() ) {
					WC()->session->set_customer_session_cookie( true );
				}
				wc_add_notice( esc_html( (string) $answer['confirm'] ), 'success' );
			}
			self::go( $answer['redirect'] );
		}
		// Thenia didn't answer: the chosen categories of this site («Όλες» or none → the home page).
		self::go( self::products_url( $home, $choice['all'] ? array() : $choice['categories'], $token ) );
	}

	/** The categories Thenia listed that this site really has (the live WooCommerce name). */
	private static function categories( array $answer ) {
		$out = array();
		$all = isset( $answer['categories'] ) && is_array( $answer['categories'] ) ? $answer['categories'] : array();
		foreach ( $all as $c ) {
			if ( ! is_array( $c ) || empty( $c['slug'] ) ) {
				continue;
			}
			$term = get_term_by( 'slug', (string) $c['slug'], 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			$out[] = array(
				'slug' => $term->slug,
				'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				'tags' => isset( $c['tags'] ) && is_array( $c['tags'] ) ? array_map( 'strval', $c['tags'] ) : array(),
			);
		}
		return $out;
	}

	public static function robots( $robots ) {
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
		return $robots;
	}

	public static function title( $parts ) {
		if ( is_array( self::$page ) && ! empty( self::$page['texts']['title'] ) ) {
			$parts['title'] = wp_strip_all_tags( (string) self::$page['texts']['title'] );
		}
		return $parts;
	}

	public static function scripts() {
		wp_enqueue_script( 'thenia-preferences', plugins_url( 'assets/thenia-preferences.js', THENIA_FILE ), array(), THENIA_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script(
			'thenia-preferences',
			'theniaPreferences',
			array( 'tags' => isset( self::$page['choiceTags'] ) && is_array( self::$page['choiceTags'] ) ? self::$page['choiceTags'] : array() )
		);
	}

	/** Pure (WordPress escaping only): the page's form. Everything it says is Thenia's. */
	public static function form_html( array $p, array $categories ) {
		$t       = isset( $p['texts'] ) && is_array( $p['texts'] ) ? $p['texts'] : array();
		$text    = function ( $k ) use ( $t ) {
			return isset( $t[ $k ] ) ? esc_html( (string) $t[ $k ] ) : '';
		};
		$checked = isset( $p['checked'] ) && is_array( $p['checked'] ) ? $p['checked'] : array();
		$on      = function ( $list, $v ) use ( $checked ) {
			return isset( $checked[ $list ] ) && is_array( $checked[ $list ] ) && in_array( $v, $checked[ $list ], true ) ? ' checked' : '';
		};
		$groups  = isset( $p['groups'] ) && is_array( $p['groups'] ) ? array_values( array_intersect( array( 'women', 'men', 'kids' ), $p['groups'] ) ) : array();
		$box     = 'display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid rgba(0,0,0,.15);border-radius:10px;margin:8px 0;cursor:pointer;';
		$h       = '<main id="thenia-preferences" class="thenia-preferences" style="max-width:560px;margin:32px auto;padding:0 16px;">';
		$h      .= '<form method="post" action="' . esc_url( add_query_arg( array() ) ) . '">';
		$h      .= '<h1>' . $text( 'title' ) . '</h1>';
		$h      .= '<p>' . $text( 'titleHint' ) . '</p>';
		foreach ( $groups as $g ) {
			$h .= '<label style="' . $box . '"><input type="checkbox" name="thenia_groups[]" value="' . esc_attr( $g ) . '" data-thenia-group="' . esc_attr( $g ) . '"' . $on( 'groups', $g ) . '> ' . $text( $g ) . '</label>';
		}
		if ( in_array( 'kids', $groups, true ) ) {
			$h .= '<fieldset data-thenia-kids style="border:0;padding:0;margin:16px 0;">';
			$h .= '<legend style="font-weight:600;">' . $text( 'kidsQuestion' ) . '</legend>';
			$h .= '<label style="' . $box . '"><input type="checkbox" name="thenia_boy" value="1" data-thenia-kid="boy"' . ( ! empty( $checked['boy'] ) ? ' checked' : '' ) . '> ' . $text( 'boy' ) . '</label>';
			$h .= '<label style="' . $box . '"><input type="checkbox" name="thenia_girl" value="1" data-thenia-kid="girl"' . ( ! empty( $checked['girl'] ) ? ' checked' : '' ) . '> ' . $text( 'girl' ) . '</label>';
			$h .= '<div style="margin-top:12px;font-weight:600;">' . $text( 'kidsAge' ) . '</div>';
			$ages = isset( $p['ages'] ) && is_array( $p['ages'] ) ? $p['ages'] : array();
			foreach ( $ages as $a ) {
				if ( ! is_array( $a ) || ! isset( $a['value'], $a['label'] ) ) {
					continue;
				}
				$h .= '<label style="display:inline-flex;align-items:center;gap:6px;margin:8px 14px 0 0;cursor:pointer;"><input type="checkbox" name="thenia_ages[]" value="' . esc_attr( (string) $a['value'] ) . '"' . $on( 'ages', (string) $a['value'] ) . '> ' . esc_html( (string) $a['label'] ) . '</label>';
			}
			$h .= '</fieldset>';
		}
		$h .= '<h2 style="margin-top:24px;">' . $text( 'question2' ) . '</h2>';
		$all = ! isset( $checked['all'] ) || ! empty( $checked['all'] );
		$h  .= '<label style="' . $box . '"><input type="checkbox" name="thenia_all" value="1" data-thenia-all' . ( $all ? ' checked' : '' ) . '> ' . $text( 'all' ) . '</label>';
		foreach ( $categories as $c ) {
			$h .= '<label style="' . $box . '" data-thenia-tags="' . esc_attr( implode( ' ', $c['tags'] ) ) . '"><input type="checkbox" name="thenia_categories[]" value="' . esc_attr( $c['slug'] ) . '" data-thenia-category' . ( ! $all ? $on( 'categories', $c['slug'] ) : '' ) . '> ' . esc_html( $c['name'] ) . '</label>';
		}
		$h .= '<p style="margin-top:24px;text-align:center;"><button type="submit" class="button wp-element-button">' . $text( 'save' ) . '</button></p>';
		$h .= '</form></main>';
		return $h;
	}
}
