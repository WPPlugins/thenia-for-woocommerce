<?php
/**
 * 1.2.5 — product decision 2026-10-20 (Ε1): the store's «Τα κουπόνια ισχύουν στις προσφορές» / «… στα Flash Sale» (Thenia app →
 * Ρυθμίσεις → Γενικά), checked AT THE CHECKOUT, for every coupon the Thenia sent — also the ones sent before, none of
 * them changed. A product on sale (or in a Flash Sale) at that moment gets no discount from a Thenia coupon while the
 * matching choice is off; every other product of the cart keeps it (WooCommerce asks per product).
 *
 * A Flash Sale is the Thenia's own list (features.sale_coupons.flash_ids — the WooCommerce ids of its active Flash
 * Sales, product or variation), never re-derived here; every other product on sale is an «offer».
 * Covers the percentage coupons (the only ones the Thenia makes since #106); a fixed-amount coupon WooCommerce applies to
 * the whole cart — left as before.
 * Never the owner's own WooCommerce coupons (no thenia_store_id meta), never a coupon of the owner's own campaign (its
 * own choice: meta thenia_sale_rule = own; older ones: the description «Thenia – Καμπάνια – …», or 1.5.4's English one).
 * The choices come with every answer of Thenia (features.sale_coupons); none yet → the Thenia's defaults (offers yes,
 * Flash Sales no). Any error → the coupon behaves as before (never a broken checkout).
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Sale_Coupons {

	/** product decision 2026-10-20: the check OFF at once (set by the app's signed call below) — every Thenia coupon as before 1.2.5. */
	const OFF_OPTION = 'thenia_sale_check_off';

	public static function init() {
		Thenia_Safe::add_filter( 'sale_check', 'woocommerce_coupon_is_valid_for_product', array( __CLASS__, 'valid_for_product' ), 20, 4 );
		// 1.3.1 The switch's own route answers even while the check is off (it is how it is switched back on).
		Thenia_Safe::add_action( 'switches', 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/** POST /wp-json/thenia/v1/sale-check {"on": false|true} — only Thenia, signed with this store's secret (as the coupons). */
	public static function routes() {
		register_rest_route(
			'thenia/v1',
			'/sale-check',
			array(
				'methods'             => 'POST',
				'permission_callback' => Thenia_Safe::permission( 'switches', array( 'Thenia_Coupons', 'signed' ) ),
				'callback'            => Thenia_Safe::rest( 'switches', array( __CLASS__, 'switch_now' ) ),
			)
		);
	}

	public static function switch_now( $request ) {
		$in = json_decode( $request->get_body(), true );
		if ( ! is_array( $in ) || ! array_key_exists( 'on', $in ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'on' ), 400 );
		}
		$on = (bool) $in['on'];
		update_option( self::OFF_OPTION, $on ? 0 : 1, false );
		return new WP_REST_Response( array( 'ok' => true, 'on' => ! self::off_now() ), 200 );
	}

	/** Pure read: the check switched off at once by the app. */
	public static function off_now() {
		return (bool) get_option( self::OFF_OPTION, 0 );
	}

	/** The store's two choices (from Thenia), with the Thenia's defaults. */
	public static function choices() {
		$f = Thenia_Settings::get( 'features', array() );
		$s = ( is_array( $f ) && isset( $f['sale_coupons'] ) && is_array( $f['sale_coupons'] ) ) ? $f['sale_coupons'] : array();
		$ids = ( isset( $s['flash_ids'] ) && is_array( $s['flash_ids'] ) ) ? array_map( 'intval', $s['flash_ids'] ) : array();
		// Only real ids: a 0 would match every simple product (its parent id is 0).
		$ids = array_values( array_filter( $ids, function ( $i ) { return $i > 0; } ) );
		return array(
			// The Thenia's off switch (lib/plugin/features.ts SALE_CHECK_AT_CHECKOUT): false → every coupon as before 1.2.5.
			'checkout'  => array_key_exists( 'checkout', $s ) ? (bool) $s['checkout'] : true,
			'on_offers' => array_key_exists( 'on_offers', $s ) ? (bool) $s['on_offers'] : true,
			'on_flash'  => array_key_exists( 'on_flash', $s ) ? (bool) $s['on_flash'] : false,
			'flash_ids' => $ids,
		);
	}

	/** A coupon the Thenia sent, that follows the store's choices (not an owner's campaign with its own choice). */
	public static function follows_store( $coupon ) {
		if ( ! $coupon || ! is_a( $coupon, 'WC_Coupon' ) ) {
			return false;
		}
		if ( '' === (string) $coupon->get_meta( 'thenia_store_id' ) ) {
			return false;
		}
		$rule = (string) $coupon->get_meta( 'thenia_sale_rule' );
		if ( 'own' === $rule ) {
			return false;
		}
		if ( 'store' === $rule ) {
			return true;
		}
		// Older coupons: the owner's own campaign is told by its description (lib/coupons/labels.ts «Καμπάνια»).
		return ! self::is_campaign_description( (string) $coupon->get_description() );
	}

	/**
	 * 1.5.4 An owner's campaign coupon by its description: «Thenia – Καμπάνια – …» as always, and «Thenia – Campaign – …»,
	 * the English name an English store's coupon gets once approved (class-thenia-store-names.php). A Greek store never
	 * has the English one, so it reads every coupon exactly as before.
	 */
	public static function is_campaign_description( $description ) {
		foreach ( array( 'Thenia – Καμπάνια – ', 'Thenia – Campaign – ' ) as $prefix ) {
			if ( 0 === strpos( (string) $description, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/** The product's sale now: null (not on sale), 'flash' (in the Thenia's list: itself or its parent) or 'offer'. */
	public static function sale_kind( $product, $flash_ids ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) || ! $product->is_on_sale( 'view' ) ) {
			return null;
		}
		$ids = array_filter( array( (int) $product->get_id(), (int) $product->get_parent_id() ), function ( $i ) { return $i > 0; } );
		return array_intersect( $ids, $flash_ids ) ? 'flash' : 'offer';
	}

	/** WooCommerce: may this coupon discount this product? */
	public static function valid_for_product( $valid, $product, $coupon, $values = null ) {
		if ( ! $valid ) {
			return $valid;
		}
		try {
			if ( self::off_now() ) {
				return $valid;
			}
			if ( ! self::follows_store( $coupon ) ) {
				return $valid;
			}
			$c    = self::choices();
			if ( ! $c['checkout'] ) {
				return $valid;
			}
			$kind = self::sale_kind( $product, $c['flash_ids'] );
			if ( null === $kind ) {
				return $valid;
			}
			if ( 'flash' === $kind && ! $c['on_flash'] ) {
				return false;
			}
			if ( 'offer' === $kind && ! $c['on_offers'] ) {
				return false;
			}
		} catch ( \Throwable $e ) {
			return $valid;
		}
		return $valid;
	}
}
