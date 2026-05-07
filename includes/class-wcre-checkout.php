<?php
/**
 * Combined checkout: points discount + wallet credit + gateway remainder.
 *
 * @package WCRE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WCRE_Checkout
 */
class WCRE_Checkout {

	const SESSION_WALLET_AMOUNT = 'wcre_wallet_apply_amount';
	const SESSION_POINTS_AMOUNT = 'wcre_points_apply_amount';

	public function __construct() {
		add_action( 'woocommerce_cart_calculate_fees', [ $this, 'apply_combined_fees' ], 25 );

		add_action( 'wp_ajax_wcre_set_checkout_wallet', [ $this, 'ajax_set_wallet' ] );
		add_action( 'wp_ajax_wcre_set_checkout_points', [ $this, 'ajax_set_points' ] );

		add_action( 'woocommerce_review_order_before_payment', [ $this, 'render_checkout_panel' ], 5 );

		add_action( 'woocommerce_checkout_order_processed', [ $this, 'save_order_payment_meta' ], 10, 2 );
		add_action( 'woocommerce_thankyou', [ $this, 'clear_checkout_session' ], 10, 1 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'settle_wallet_and_points' ], 15, 1 );
	}

	/**
	 * Reset wallet/points session after order so the next cart is clean.
	 *
	 * @param int $order_id Order ID.
	 */
	public function clear_checkout_session( $order_id ) {
		if ( ! $order_id || ! WC()->session ) {
			return;
		}
		WC()->session->set( self::SESSION_WALLET_AMOUNT, 0 );
		WC()->session->set( self::SESSION_POINTS_AMOUNT, 0 );
	}

	/**
	 * Checkout: wallet + points amounts (AJAX updates via wcre-checkout.js).
	 */
	public function render_checkout_panel() {
		if ( ! is_user_logged_in() || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}

		$cart = WC()->cart;
		if ( $this->cart_contains_wallet_topup( $cart ) ) {
			return;
		}

		$wallet_on = class_exists( 'WCRE_Settings' ) && WCRE_Settings::is_module_wallet_enabled();
		$points_on = class_exists( 'WCRE_Settings' ) && WCRE_Settings::is_module_points_enabled();
		if ( ! $wallet_on && ! $points_on ) {
			return;
		}

		$user_id  = get_current_user_id();
		$subtotal = (float) $cart->get_subtotal();

		$wallet_balance = 0;
		if ( $wallet_on && class_exists( 'WCRE_Wallet_Fund' ) ) {
			$wallet_balance = WCRE_Wallet_Fund::get_user_balance( $user_id );
		}

		$points_balance = 0;
		$ratio          = 100;
		$max_points_cur = 0;
		if ( $points_on && class_exists( 'WCRE_Points_Reward' ) ) {
			$points_balance = WCRE_Points_Reward::get_points_balance( $user_id );
			$ratio          = WCRE_Points_Reward::get_redemption_ratio();
			$max_points_cur = floor( $points_balance / max( 1, $ratio ) );
		}

		$w_session = WC()->session ? (float) WC()->session->get( self::SESSION_WALLET_AMOUNT, 0 ) : 0;
		$p_session = WC()->session ? (float) WC()->session->get( self::SESSION_POINTS_AMOUNT, 0 ) : 0;

		$w_session = min( $w_session, $wallet_balance, $subtotal );
		$p_session = min( $p_session, (float) $max_points_cur, $subtotal );

		echo '<div id="wcre-checkout-panel" class="wcre-pro-card wcre-checkout-panel" data-subtotal="' . esc_attr( wc_format_decimal( $subtotal, wc_get_price_decimals() ) ) . '" data-wallet-max="' . esc_attr( wc_format_decimal( $wallet_balance, wc_get_price_decimals() ) ) . '" data-points-max="' . esc_attr( wc_format_decimal( $max_points_cur, wc_get_price_decimals() ) ) . '" data-ratio="' . esc_attr( (string) $ratio ) . '" data-points-balance="' . esc_attr( (string) $points_balance ) . '">';

		echo '<h3 class="wcre-pro-card__title">' . esc_html__( 'WCRE payment options', 'wcre' ) . '</h3>';
		echo '<p class="wcre-pro-card__desc">' . esc_html__( 'Apply reward points first, then wallet. The total discount cannot exceed your order subtotal.', 'wcre' ) . '</p>';

		if ( $points_on && $points_balance >= $ratio ) {
			echo '<div class="wcre-checkout-panel__row">';
			echo '<label for="wcre_co_points_cur">' . esc_html__( 'Points discount (amount)', 'wcre' ) . '</label>';
			echo '<div class="wcre-checkout-panel__inputs">';
			echo '<input type="number" id="wcre_co_points_cur" class="wcre-pro-input" step="0.01" min="0" max="' . esc_attr( $max_points_cur ) . '" value="' . esc_attr( $p_session ) . '" />';
			echo '<button type="button" class="wcre-button wcre-button--ghost" id="wcre_co_points_max">' . esc_html__( 'Max', 'wcre' ) . '</button>';
			echo '<button type="button" class="wcre-button" id="wcre_co_points_apply">' . esc_html__( 'Apply', 'wcre' ) . '</button>';
			echo '</div>';
			echo '<p class="wcre-pro-note">' . sprintf(
				/* translators: 1: points balance, 2: ratio */
				esc_html__( 'Balance: %1$s pts · %2$s points = 1 unit of discount.', 'wcre' ),
				esc_html( number_format_i18n( $points_balance ) ),
				esc_html( number_format_i18n( $ratio ) )
			) . '</p>';
			echo '</div>';
		}

		if ( $wallet_on && $wallet_balance > 0 ) {
			echo '<div class="wcre-checkout-panel__row">';
			echo '<label for="wcre_co_wallet_cur">' . esc_html__( 'Wallet balance', 'wcre' ) . '</label>';
			echo '<div class="wcre-checkout-panel__inputs">';
			echo '<input type="number" id="wcre_co_wallet_cur" class="wcre-pro-input" step="0.01" min="0" max="' . esc_attr( $wallet_balance ) . '" value="' . esc_attr( $w_session ) . '" />';
			echo '<button type="button" class="wcre-button wcre-button--ghost" id="wcre_co_wallet_max">' . esc_html__( 'Max', 'wcre' ) . '</button>';
			echo '<button type="button" class="wcre-button" id="wcre_co_wallet_apply">' . esc_html__( 'Apply', 'wcre' ) . '</button>';
			echo '</div>';
			echo '<p class="wcre-pro-note">' . sprintf(
				/* translators: %s: formatted balance */
				esc_html__( 'Available: %s', 'wcre' ),
				wp_kses_post( wc_price( $wallet_balance ) )
			) . '</p>';
			echo '</div>';
		}

		echo '<div id="wcre-checkout-panel-msg" class="wcre-pro-msg" aria-live="polite"></div>';
		echo '</div>';
	}

	/**
	 * Apply points fee first, then wallet, capped by cart subtotal.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function apply_combined_fees( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		if ( ! is_user_logged_in() || $cart->is_empty() ) {
			return;
		}

		// Wallet top-up is paid in full via gateway; do not apply reward points or wallet balance here.
		if ( $this->cart_contains_wallet_topup( $cart ) ) {
			return;
		}

		$user_id = get_current_user_id();
		$subtotal = (float) $cart->get_subtotal();
		if ( $subtotal <= 0 ) {
			return;
		}

		$remaining = $subtotal;

		// Fee order: points discount first, then wallet, each capped by remaining subtotal (see plan).
		// Points (currency discount).
		$points_currency = (float) WC()->session->get( self::SESSION_POINTS_AMOUNT, 0 );
		if ( $points_currency > 0 && class_exists( 'WCRE_Settings' ) && WCRE_Settings::is_module_points_enabled() && class_exists( 'WCRE_Points_Reward' ) ) {
			$ratio   = WCRE_Points_Reward::get_redemption_ratio();
			$balance = WCRE_Points_Reward::get_points_balance( $user_id );
			$max_from_points = floor( $balance / $ratio );
			$points_currency = min( $points_currency, $max_from_points, $remaining );
			$points_currency = max( 0, $points_currency );
			if ( $points_currency > 0 ) {
				$cart->add_fee( __( 'Reward points', 'wcre' ), -$points_currency, true );
				$remaining -= $points_currency;
			}
		}

		// Wallet.
		$wallet_amount = (float) WC()->session->get( self::SESSION_WALLET_AMOUNT, 0 );
		if ( $wallet_amount > 0 && class_exists( 'WCRE_Settings' ) && WCRE_Settings::is_module_wallet_enabled() && class_exists( 'WCRE_Wallet_Fund' ) ) {
			$balance = WCRE_Wallet_Fund::get_user_balance( $user_id );
			$wallet_amount = min( $wallet_amount, $balance, $remaining );
			$wallet_amount = max( 0, $wallet_amount );
			if ( $wallet_amount > 0 ) {
				$cart->add_fee( __( 'Wallet balance', 'wcre' ), -$wallet_amount, true );
			}
		}
	}

	/**
	 * @return void
	 */
	public function ajax_set_wallet() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'wcre' ) ), 403 );
		}
		if ( ! class_exists( 'WCRE_Settings' ) || ! WCRE_Settings::is_module_wallet_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Wallet is not available.', 'wcre' ) ), 400 );
		}
		check_ajax_referer( 'wcre_checkout_wallet', 'security' );
		$amount = isset( $_POST['amount'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['amount'] ) ) : 0;
		$amount = max( 0, $amount );
		if ( class_exists( 'WCRE_Wallet_Fund' ) ) {
			$bal = WCRE_Wallet_Fund::get_user_balance( get_current_user_id() );
			$amount = min( $amount, $bal );
		}
		WC()->session->set( self::SESSION_WALLET_AMOUNT, $amount );
		wp_send_json_success( array( 'amount' => $amount ) );
	}

	/**
	 * @return void
	 */
	public function ajax_set_points() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'wcre' ) ), 403 );
		}
		if ( ! class_exists( 'WCRE_Settings' ) || ! WCRE_Settings::is_module_points_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Points are not available.', 'wcre' ) ), 400 );
		}
		check_ajax_referer( 'wcre_checkout_points', 'security' );
		$amount = isset( $_POST['amount'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['amount'] ) ) : 0;
		$amount = max( 0, $amount );
		if ( class_exists( 'WCRE_Points_Reward' ) ) {
			$ratio   = WCRE_Points_Reward::get_redemption_ratio();
			$balance = WCRE_Points_Reward::get_points_balance( get_current_user_id() );
			$max_cur = floor( $balance / $ratio );
			$amount  = min( $amount, $max_cur );
		}
		WC()->session->set( self::SESSION_POINTS_AMOUNT, $amount );
		wp_send_json_success( array( 'amount' => $amount ) );
	}

	/**
	 * Persist session amounts on order for settlement on completion.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $posted   Posted data.
	 */
	public function save_order_payment_meta( $order_id, $posted ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$w = WC()->session ? (float) WC()->session->get( self::SESSION_WALLET_AMOUNT, 0 ) : 0;
		$p = WC()->session ? (float) WC()->session->get( self::SESSION_POINTS_AMOUNT, 0 ) : 0;
		$order->update_meta_data( '_wcre_wallet_applied', $w );
		$order->update_meta_data( '_wcre_points_discount_currency', $p );
		if ( class_exists( 'WCRE_Points_Reward' ) && $p > 0 ) {
			$ratio = WCRE_Points_Reward::get_redemption_ratio();
			$order->update_meta_data( '_wcre_points_redeemed_estimate', (int) ceil( $p * $ratio ) );
		}
		$order->save();
	}

	/**
	 * Debit wallet and record points redemption when order completes.
	 *
	 * @param int $order_id Order ID.
	 */
	public function settle_wallet_and_points( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_wcre_payment_settled' ) ) {
			return;
		}

		$user_id = $order->get_user_id();
		if ( ! $user_id ) {
			return;
		}

		$wallet = (float) $order->get_meta( '_wcre_wallet_applied' );
		if ( $wallet > 0 && class_exists( 'WCRE_Settings' ) && WCRE_Settings::is_module_wallet_enabled() && class_exists( 'WCRE_Wallet_Fund' ) ) {
			WCRE_Wallet_Fund::add_transaction( $user_id, 'debit', $wallet, 'Order #' . $order_id . ' payment' );
		}

		$points_currency = (float) $order->get_meta( '_wcre_points_discount_currency' );
		if ( $points_currency > 0 && class_exists( 'WCRE_Settings' ) && WCRE_Settings::is_module_points_enabled() && class_exists( 'WCRE_Points_Reward' ) ) {
			$ratio  = WCRE_Points_Reward::get_redemption_ratio();
			$points = (int) ceil( $points_currency * $ratio );
			if ( $points > 0 ) {
				WCRE_Points_Reward::add_transaction( $user_id, 'redeemed', $points, 'Redeemed on Order #' . $order_id );
			}
		}

		$order->update_meta_data( '_wcre_payment_settled', 'yes' );
		$order->save();
	}

	/**
	 * Whether the cart has a wallet top-up line (not eligible for points/wallet discounts).
	 *
	 * @param WC_Cart $cart Cart.
	 * @return bool
	 */
	private function cart_contains_wallet_topup( $cart ) {
		foreach ( $cart->get_cart() as $item ) {
			if ( ! empty( $item['data'] ) && is_object( $item['data'] ) && method_exists( $item['data'], 'get_type' ) && $item['data']->get_type() === 'wallet_topup' ) {
				return true;
			}
		}
		return false;
	}
}

new WCRE_Checkout();
