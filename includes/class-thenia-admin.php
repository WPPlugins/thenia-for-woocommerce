<?php
/**
 * WooCommerce → Thenia: the one screen (status, last signal, version,
 * resync, disconnect, open Thenia). Everything else — including whether the
 * checkout e-mail is kept for abandoned carts — is set in the Thenia app.
 */

defined( 'ABSPATH' ) || exit;

class Thenia_Admin {

	public static function init() {
		Thenia_Safe::add_action( 'admin', 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		Thenia_Safe::add_action( 'admin', 'admin_post_thenia_resync', array( __CLASS__, 'resync' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', 'Thenia', 'Thenia', 'manage_woocommerce', 'thenia', array( __CLASS__, 'render' ) );
	}

	public static function resync() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'thenia-for-woocommerce' ) );
		}
		check_admin_referer( 'thenia_resync' );
		// The last 7 days of orders again (Thenia ignores what it already has) and a fresh signal.
		$ids = wc_get_orders( array( 'date_modified' => '>' . ( time() - 7 * DAY_IN_SECONDS ), 'limit' => 500, 'return' => 'ids' ) );
		foreach ( $ids as $id ) {
			Thenia_Orders::queue_order( $id );
		}
		Thenia_Orders::send_pending();
		Thenia_Client::heartbeat();
		wp_safe_redirect( Thenia_Connect::admin_page_url( array( 'thenia_result' => 'resynced' ) ) );
		exit;
	}

	private static function notice( $result ) {
		$messages = array(
			'connected'    => array( 'success', __( 'Connected to Thenia.', 'thenia-for-woocommerce' ) ),
			'disconnected' => array( 'success', __( 'Disconnected. Nothing was deleted in Thenia.', 'thenia-for-woocommerce' ) ),
			'resynced'     => array( 'success', __( 'Resync started.', 'thenia-for-woocommerce' ) ),
			'state'        => array( 'error', __( 'The connection expired. Please try again.', 'thenia-for-woocommerce' ) ),
			'exchange'     => array( 'error', __( 'Thenia did not confirm the connection. Please try again.', 'thenia-for-woocommerce' ) ),
			'keys'         => array( 'error', __( 'The WooCommerce keys could not be created or verified.', 'thenia-for-woocommerce' ) ),
		);
		if ( ! isset( $messages[ $result ] ) ) {
			return;
		}
		printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', esc_attr( $messages[ $result ][0] ), esc_html( $messages[ $result ][1] ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$connected = Thenia_Settings::is_connected();
		// 1.4.0 (#221) Back from WooCommerce's approval: ask Thenia now whether the keys arrived (this page only).
		if ( $connected && Thenia_Settings::get( 'awaiting_keys', 0 ) ) {
			Thenia_Client::heartbeat();
		}
		$needs = Thenia_Connect::needs_connect();
		$last      = (int) Thenia_Settings::get( 'last_heartbeat', 0 );
		$result    = isset( $_GET['thenia_result'] ) ? sanitize_key( wp_unslash( $_GET['thenia_result'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="wrap">
			<h1>Thenia</h1>
			<?php self::notice( $result ); ?>
			<?php if ( $needs ) : ?>
				<?php // 1.4.0 (#221) The big «Σύνδεση με Thenia», first on the page until connected (and the keys arrived). 1.4.1 (product decision 2026-11-02): only the title and the button. ?>
				<div class="card" style="max-width:640px;padding:24px 28px;margin:16px 0 24px">
					<h2 style="margin-top:0"><?php esc_html_e( 'Connect your store', 'thenia-for-woocommerce' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="thenia_connect" />
						<?php wp_nonce_field( 'thenia_connect' ); ?>
						<?php submit_button( __( 'Connect to Thenia', 'thenia-for-woocommerce' ), 'primary hero', 'submit', false ); ?>
					</form>
				</div>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'thenia-for-woocommerce' ); ?></th>
					<td>
						<strong><?php echo $connected ? esc_html__( 'Connected', 'thenia-for-woocommerce' ) : esc_html__( 'Not connected', 'thenia-for-woocommerce' ); ?></strong>
						<?php if ( $connected ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %d: Thenia store id */ __( 'Store #%d', 'thenia-for-woocommerce' ), Thenia_Settings::store_id() ) ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last signal', 'thenia-for-woocommerce' ); ?></th>
					<td><?php echo $last ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) ) : '—'; ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Version', 'thenia-for-woocommerce' ); ?></th>
					<td><?php echo esc_html( THENIA_VERSION ); ?></td>
				</tr>
			</table>

			<p>
				<?php if ( $connected ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
						<input type="hidden" name="action" value="thenia_resync" />
						<?php wp_nonce_field( 'thenia_resync' ); ?>
						<?php submit_button( __( 'Resync', 'thenia-for-woocommerce' ), 'secondary', 'submit', false ); ?>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('<?php echo esc_js( __( 'Disconnect from Thenia? Nothing will be deleted in Thenia.', 'thenia-for-woocommerce' ) ); ?>');">
						<input type="hidden" name="action" value="thenia_disconnect" />
						<?php wp_nonce_field( 'thenia_disconnect' ); ?>
						<?php submit_button( __( 'Disconnect', 'thenia-for-woocommerce' ), 'delete', 'submit', false ); ?>
					</form>
					<a class="button" href="<?php echo esc_url( Thenia_Settings::app_url( '/' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open Thenia', 'thenia-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</p>

		</div>
		<?php
	}
}
