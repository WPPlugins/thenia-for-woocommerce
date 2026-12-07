<?php
/**
 * 1.5.3 (product decision 2026-11-23, every store, as Klaviyo / Omnisend: the logo and the name come from the site itself,
 * whatever its theme; the site icon only as the last resort). The store's logo as its theme keeps it: WordPress's own
 * «custom_logo» (Astra, Kadence, Blocksy, Storefront, GeneratePress, OceanWP, Elementor's «Site Logo» widget and every
 * theme that uses the core setting), then the settings of the popular themes and builders that keep their own:
 *   Flatsome   theme mod «site_logo»                      (an attachment URL or id)
 *   Woodmart   option «xts-woodmart-options» → «logo»     (and the header builder: «whb_main_header» names the header,
 *              «whb_<that id>» holds it → its logo element)
 *   Divi       option «et_divi» → «divi_logo»             (a URL)
 *   Avada      option «fusion_options» → «logo»           (array: url / id)
 *   Porto      option «porto_settings» → «logo»           (array: url / id)
 *   XStore     theme mod «logo_img»                       (an id, a URL or array: url / id)
 *   The7       option «the7» → «header-logo_regular»      (array: [url, id] or url / id)
 *   Elementor  the active kit's page settings → «site_logo» (array: url / id)
 * A theme's own option is read only while that theme is the active one (its options outlive a theme switch); a theme
 * mod is per theme by itself. The site icon is sent apart («site_icon_url»): Thenia first looks for the logo in the site's own header, and uses
 * the icon only when nothing else is found. Never throws (every source in try / catch); reads options only.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Logo {

	/** The logo the theme keeps, as an absolute http(s) URL, or ''. */
	public static function theme_logo() {
		foreach ( self::sources() as $source ) {
			try {
				$url = self::to_url( call_user_func( $source ) );
				if ( '' !== $url ) {
					return $url;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return '';
	}

	/** The site icon (favicon), only for Thenia's last resort. */
	public static function site_icon() {
		try {
			$url = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( 512 ) : '';
			return self::to_url( $url );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** The sources, in order (each returns a raw value: an id, a URL, an array, or nothing). */
	private static function sources() {
		return array(
			function () {
				return (int) get_theme_mod( 'custom_logo' );
			},
			function () {
				return get_theme_mod( 'site_logo' ); // Flatsome
			},
			function () {
				if ( ! self::theme_is( 'woodmart' ) ) {
					return null;
				}
				// the header builder first (where Woodmart 5+ keeps it), then the old theme option
				$id   = get_option( 'whb_main_header' );
				$head = is_string( $id ) && '' !== $id ? get_option( 'whb_' . $id ) : null;
				$hb   = self::find_logo( $head, 0 );
				if ( null !== $hb ) {
					return $hb;
				}
				$o = get_option( 'xts-woodmart-options' );
				return is_array( $o ) && isset( $o['logo'] ) ? $o['logo'] : null;
			},
			function () {
				$o = self::theme_is( 'divi' ) ? get_option( 'et_divi' ) : null; // Divi
				return is_array( $o ) && isset( $o['divi_logo'] ) ? $o['divi_logo'] : null;
			},
			function () {
				$o = self::theme_is( 'avada' ) ? get_option( 'fusion_options' ) : null; // Avada
				return is_array( $o ) && isset( $o['logo'] ) ? $o['logo'] : null;
			},
			function () {
				$o = self::theme_is( 'porto' ) ? get_option( 'porto_settings' ) : null; // Porto
				return is_array( $o ) && isset( $o['logo'] ) ? $o['logo'] : null;
			},
			function () {
				return get_theme_mod( 'logo_img' ); // XStore
			},
			function () {
				$o = self::theme_is( 'dt-the7' ) ? get_option( 'the7' ) : null; // The7
				return is_array( $o ) && isset( $o['header-logo_regular'] ) ? $o['header-logo_regular'] : null;
			},
			function () {
				$kit = (int) get_option( 'elementor_active_kit' ); // Elementor (the kit's «Site Logo»)
				$s   = $kit ? get_post_meta( $kit, '_elementor_page_settings', true ) : null;
				return is_array( $s ) && isset( $s['site_logo'] ) ? $s['site_logo'] : null;
			},
		);
	}

	/**
	 * Pure-ish: a theme's raw value → an absolute http(s) URL, or ''. An attachment id → its full image; an array → its
	 * «url» (else «id», else the first element, as The7 keeps [url, id]); a URL → itself (a protocol-relative one gets
	 * https, a root-relative one the site's address).
	 */
	public static function to_url( $v ) {
		if ( is_array( $v ) ) {
			if ( ! empty( $v['url'] ) ) {
				return self::to_url( $v['url'] );
			}
			if ( ! empty( $v['id'] ) ) {
				return self::to_url( (int) $v['id'] );
			}
			if ( isset( $v[0] ) ) {
				$first = self::to_url( $v[0] );
				return '' !== $first ? $first : ( isset( $v[1] ) ? self::to_url( $v[1] ) : '' );
			}
			return '';
		}
		if ( is_int( $v ) || ( is_string( $v ) && preg_match( '/^\d+$/', $v ) ) ) {
			$id = (int) $v;
			if ( $id <= 0 || ! function_exists( 'wp_get_attachment_image_url' ) ) {
				return '';
			}
			$url = wp_get_attachment_image_url( $id, 'full' );
			return $url ? self::to_url( (string) $url ) : '';
		}
		if ( ! is_string( $v ) ) {
			return '';
		}
		$u = trim( $v );
		if ( '' === $u ) {
			return '';
		}
		if ( 0 === strpos( $u, '//' ) ) {
			$u = 'https:' . $u;
		} elseif ( 0 === strpos( $u, '/' ) && function_exists( 'home_url' ) ) {
			$u = rtrim( (string) home_url(), '/' ) . $u;
		}
		return preg_match( '#^https?://[^\s"\'<>]+$#i', $u ) ? esc_url_raw( $u ) : '';
	}

	/** Is this theme (its parent template, never a child theme's own folder name) the active one? */
	public static function theme_is( $slug ) {
		$t = function_exists( 'get_template' ) ? strtolower( (string) get_template() ) : '';
		return '' !== $t && strtolower( $slug ) === $t;
	}

	/** Pure: an image value of a builder (an array with url / id, or an http(s) URL) — never a bare number such as a width. */
	private static function image_value( $v ) {
		if ( is_array( $v ) ) {
			return ( ! empty( $v['url'] ) || ! empty( $v['id'] ) ) && '' !== self::to_url( $v );
		}
		return is_string( $v ) && preg_match( '#^(https?:)?//#i', $v ) && '' !== self::to_url( $v );
	}

	/** Pure: the first logo image inside a builder's settings (a key with «logo» holding a url / id), at most 6 levels deep. */
	public static function find_logo( $v, $depth ) {
		if ( ! is_array( $v ) || $depth > 6 ) {
			return null;
		}
		// a header builder's logo element ({type: logo, params: {image: …}}, Woodmart's)
		if ( isset( $v['type'] ) && 'logo' === $v['type'] && isset( $v['params']['image'] ) && self::image_value( $v['params']['image'] ) ) {
			return $v['params']['image'];
		}
		foreach ( $v as $k => $item ) {
			if ( is_string( $k ) && false !== stripos( $k, 'logo' ) && false === stripos( $k, 'sticky' ) && false === stripos( $k, 'mobile' ) ) {
				if ( self::image_value( $item ) ) {
					return $item;
				}
				if ( is_array( $item ) && isset( $item['image'] ) && self::image_value( $item['image'] ) ) {
					return $item['image'];
				}
			}
		}
		foreach ( $v as $item ) {
			$found = self::find_logo( $item, $depth + 1 );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}
}
