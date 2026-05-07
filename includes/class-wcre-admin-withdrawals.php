<?php
/**
 * Admin: withdrawal requests (wallet + affiliate).
 *
 * @package WCRE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce submenu + status updates.
 */
class WCRE_Admin_Withdrawals {

	public function __construct() {
		add_action( 'admin_menu', [ $this, 'register_menu' ], 60 );
		add_action( 'admin_post_wcre_withdrawal_update', [ $this, 'handle_status_update' ] );
	}

	/**
	 * Under WooCommerce.
	 */
	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'WCRE withdrawals', 'wcre' ),
			__( 'WCRE withdrawals', 'wcre' ),
			'manage_woocommerce',
			'wcre-withdrawals',
			[ $this, 'render_page' ]
		);
	}

	/**
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wcre_withdrawals';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at DESC LIMIT 200" );

		echo '<div class="wrap"><h1>' . esc_html__( 'WCRE withdrawals', 'wcre' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Wallet and affiliate cash-out requests. Mark as Success when paid to the customer bank account.', 'wcre' ) . '</p>';

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No withdrawal requests yet.', 'wcre' ) . '</p></div>';
			return;
		}

		echo '<table class="widefat striped" style="margin-top:1em;">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'ID', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'Date', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'User', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'Source', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'Amount', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'Bank', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'Account no.', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'Account name', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'wcre' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', 'wcre' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $r ) {
			$user = get_userdata( (int) $r->user_id );
			$name = $user ? $user->display_name : '#' . (int) $r->user_id;
			$mail = $user ? $user->user_email : '';
			$bank = isset( $r->bank_name ) ? $r->bank_name : '';
			$acc  = isset( $r->account_number ) ? $r->account_number : '';
			$hold = isset( $r->account_holder ) ? $r->account_holder : '';
			$src  = isset( $r->source ) ? $r->source : 'affiliate';
			$st   = $r->status;

			echo '<tr>';
			echo '<td>' . esc_html( (string) $r->id ) . '</td>';
			echo '<td>' . esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $r->created_at ) ) ) . '</td>';
			echo '<td>' . esc_html( $name );
			if ( $mail ) {
				echo '<br><small>' . esc_html( $mail ) . '</small>';
			}
			echo '</td>';
			echo '<td>' . esc_html( ucfirst( $src ) ) . '</td>';
			echo '<td><strong>' . wp_kses_post( wc_price( $r->amount ) ) . '</strong></td>';
			echo '<td>' . esc_html( $bank ) . '</td>';
			echo '<td>' . esc_html( $acc ) . '</td>';
			echo '<td>' . esc_html( $hold ) . '</td>';
			echo '<td><span class="wcre-admin-wd-status wcre-admin-wd-status--' . esc_attr( sanitize_html_class( $st ) ) . '">' . esc_html( ucfirst( $st ) ) . '</span></td>';
			echo '<td>';
			if ( 'pending' === $st ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
				wp_nonce_field( 'wcre_withdrawal_update' );
				echo '<input type="hidden" name="action" value="wcre_withdrawal_update" />';
				echo '<input type="hidden" name="withdrawal_id" value="' . esc_attr( (string) $r->id ) . '" />';
				echo '<input type="hidden" name="new_status" value="success" />';
				submit_button( __( 'Mark success', 'wcre' ), 'small primary', 'submit', false );
				echo '</form>';
			} else {
				echo '—';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<style>.wcre-admin-wd-status--pending{color:#92400e;font-weight:600}.wcre-admin-wd-status--success{color:#065f46;font-weight:600}</style>';
		echo '</div>';
	}

	/**
	 * POST handler.
	 */
	public function handle_status_update() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wcre' ) );
		}
		check_admin_referer( 'wcre_withdrawal_update' );

		$id   = isset( $_POST['withdrawal_id'] ) ? absint( $_POST['withdrawal_id'] ) : 0;
		$stat = isset( $_POST['new_status'] ) ? sanitize_key( wp_unslash( $_POST['new_status'] ) ) : '';

		if ( ! $id || 'success' !== $stat ) {
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=wcre-withdrawals' ) );
			exit;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wcre_withdrawals';
		$wpdb->update(
			$table,
			array( 'status' => 'success' ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=wcre-withdrawals&updated=1' ) );
		exit;
	}
}

new WCRE_Admin_Withdrawals();
