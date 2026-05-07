<?php
/**
 * Wallet top-up: dynamic amount, quantity fixed to 1.
 *
 * @package WCRE
 * @var WC_Product $product
 * @var float      $min_top Minimum amount.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $product;

if ( ! $product instanceof WC_Product || $product->get_type() !== 'wallet_topup' ) {
	return;
}

$min_top = isset( $min_top ) ? (float) $min_top : 10;
$default = max( $min_top, 50 );

?>
<form class="cart wcre-wallet-topup-form" action="<?php echo esc_url( apply_filters( 'woocommerce_add_to_cart_form_action', $product->get_permalink() ) ); ?>" method="post" enctype="multipart/form-data">
	<?php do_action( 'woocommerce_before_add_to_cart_button' ); ?>

	<div class="wcre-wallet-topup-field">
		<label for="wcre_wallet_topup_amount_product"><?php esc_html_e( 'Amount to add', 'wcre' ); ?></label>
		<input
			type="number"
			name="wcre_wallet_topup_amount"
			id="wcre_wallet_topup_amount_product"
			min="<?php echo esc_attr( $min_top ); ?>"
			step="0.01"
			value="<?php echo esc_attr( $default ); ?>"
			required
		/>
		<p class="wcre-wallet-topup-hint">
			<?php
			printf(
				/* translators: %s: minimum formatted */
				esc_html__( 'Minimum %s. This amount will be added to your wallet after payment.', 'wcre' ),
				wp_kses_post( wc_price( $min_top ) )
			);
			?>
		</p>
	</div>

	<input type="hidden" name="quantity" value="1" />

	<?php
	$btn_class = 'single_add_to_cart_button button alt';
	if ( function_exists( 'wc_wp_theme_get_element_class_name' ) && wc_wp_theme_get_element_class_name( 'button' ) ) {
		$btn_class .= ' ' . wc_wp_theme_get_element_class_name( 'button' );
	}
	?>
	<button type="submit" name="add-to-cart" value="<?php echo esc_attr( $product->get_id() ); ?>" class="<?php echo esc_attr( $btn_class ); ?>">
		<?php echo esc_html( $product->single_add_to_cart_text() ); ?>
	</button>

	<?php do_action( 'woocommerce_after_add_to_cart_button' ); ?>
</form>
