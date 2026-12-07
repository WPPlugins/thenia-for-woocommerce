<?php
/**
 * 1.4.2 (product decision 2026-11-06 — customers' GDPR rights, as Klaviyo / Omnisend / Mailchimp): Thenia in
 * WordPress's own privacy tools (Tools → «Erase Personal Data» / «Export Personal Data»). When the shop owner runs one
 * for an email, the plugin asks the app (a signed request, like every other call — Thenia_Client::post) and the app runs
 * the SAME erasure as Thenia's own screen, or returns the export in WordPress's format (group «Thenia»).
 *
 * Safe by construction (#203): registered through Thenia_Safe, each callback wrapped by Thenia_Safe::tool — off, broken,
 * or Thenia not answering in time → a plain message to the shop owner and WordPress's tool goes on (WooCommerce's own
 * eraser / exporter still run). Only in wp-admin, by the owner: never on a customer's page.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Privacy {

	/** The shop owner waits in wp-admin (never a customer); the app answers well within it. */
	const TIMEOUT = 25;

	public static function init() {
		Thenia_Safe::add_filter( 'privacy', 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		Thenia_Safe::add_filter( 'privacy', 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
	}

	public static function register_eraser( $erasers ) {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}
		$erasers['thenia'] = array(
			'eraser_friendly_name' => 'Thenia',
			'callback'             => Thenia_Safe::tool( 'privacy', array( __CLASS__, 'erase' ), array( __CLASS__, 'erase_failed' ) ),
		);
		return $erasers;
	}

	public static function register_exporter( $exporters ) {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		$exporters['thenia'] = array(
			'exporter_friendly_name' => 'Thenia',
			'callback'               => Thenia_Safe::tool( 'privacy', array( __CLASS__, 'export' ), array( __CLASS__, 'export_failed' ) ),
		);
		return $exporters;
	}

	// ---- Erase.

	public static function erase( $email, $page = 1 ) {
		$answer = Thenia_Client::post( '/api/plugin/privacy', array( 'action' => 'erase', 'email' => (string) $email ), self::TIMEOUT );
		return self::erase_response( $answer );
	}

	/** Pure: WordPress's eraser answer from the app's (null = no answer). Thenia erases in one go: always done. */
	public static function erase_response( $answer ) {
		if ( ! is_array( $answer ) || empty( $answer['ok'] ) ) {
			return self::erase_failed();
		}
		if ( empty( $answer['found'] ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array( ( function_exists( '__' ) ? __( 'Thenia holds no data for this email address.', 'thenia-for-woocommerce' ) : 'Thenia holds no data for this email address.' ) ),
				'done'           => true,
			);
		}
		return array(
			'items_removed'  => true,
			'items_retained' => false,
			'messages'       => array( ( function_exists( '__' ) ? __( 'Thenia: the customer\'s data was erased. Only an anonymous code is kept to prevent further emails from this store.', 'thenia-for-woocommerce' ) : 'Thenia: the customer\'s data was erased. Only an anonymous code is kept to prevent further emails from this store.' ) ),
			'done'           => true,
		);
	}

	/** Pure: Thenia did not answer (or this function is off / broken) — the owner is told, the tool goes on. */
	public static function erase_failed() {
		return array(
			'items_removed'  => false,
			'items_retained' => true,
			'messages'       => array( ( function_exists( '__' ) ? __( 'Could not connect to Thenia. Try again in a few minutes or erase the customer’s data in Thenia (Settings → Privacy & data).', 'thenia-for-woocommerce' ) : 'Could not connect to Thenia. Try again in a few minutes or erase the customer’s data in Thenia (Settings → Privacy & data).' ) ),
			'done'           => true,
		);
	}

	// ---- Export.

	public static function export( $email, $page = 1 ) {
		$answer = Thenia_Client::post( '/api/plugin/privacy', array( 'action' => 'export', 'email' => (string) $email, 'page' => max( 1, (int) $page ) ), self::TIMEOUT );
		return self::export_response( $answer );
	}

	/** Pure: WordPress's exporter answer from the app's — only well-formed items, every value a string. */
	public static function export_response( $answer ) {
		if ( ! is_array( $answer ) || empty( $answer['ok'] ) || ! isset( $answer['data'] ) || ! is_array( $answer['data'] ) ) {
			return self::export_failed();
		}
		$data = array();
		foreach ( $answer['data'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['item_id'] ) || ! isset( $item['data'] ) || ! is_array( $item['data'] ) ) {
				continue;
			}
			$pairs = array();
			foreach ( $item['data'] as $p ) {
				if ( is_array( $p ) && isset( $p['name'], $p['value'] ) && is_scalar( $p['name'] ) && is_scalar( $p['value'] ) ) {
					$pairs[] = array( 'name' => (string) $p['name'], 'value' => (string) $p['value'] );
				}
			}
			$data[] = array(
				'group_id'          => 'thenia',
				'group_label'       => 'Thenia',
				'group_description' => isset( $item['group_description'] ) && is_scalar( $item['group_description'] ) ? (string) $item['group_description'] : '',
				'item_id'           => (string) $item['item_id'],
				'data'              => $pairs,
			);
		}
		return array( 'data' => $data, 'done' => ! empty( $answer['done'] ) );
	}

	/** Pure: Thenia did not answer — one item saying so (never an error that would stop WordPress's whole export). */
	public static function export_failed() {
		return array(
			'data' => array(
				array(
					'group_id'    => 'thenia',
					'group_label' => 'Thenia',
					'item_id'     => 'thenia-unavailable',
					'data'        => array(
						array(
							'name'  => 'Thenia',
							'value' => ( function_exists( '__' ) ? __( 'Could not connect to Thenia. Try again in a few minutes or export the customer’s data in Thenia (Settings → Privacy & data).', 'thenia-for-woocommerce' ) : 'Could not connect to Thenia. Try again in a few minutes or export the customer’s data in Thenia (Settings → Privacy & data).' ),
						),
					),
				),
			),
			'done' => true,
		);
	}

}
