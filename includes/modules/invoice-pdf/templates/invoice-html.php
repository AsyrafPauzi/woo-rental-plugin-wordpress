<?php
/**
 * Invoice HTML for Dompdf (variables: $order WC_Order).
 *
 * @package WCRE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$pickup_k  = class_exists( 'WCRE_Car_Rental' ) ? WCRE_Car_Rental::META_PICKUP_DATE : 'Pickup Date';
$return_k  = class_exists( 'WCRE_Car_Rental' ) ? WCRE_Car_Rental::META_RETURN_DATE : 'Return Date';
$ploc_k    = class_exists( 'WCRE_Car_Rental' ) ? WCRE_Car_Rental::META_PICKUP_LOCATION : 'Pickup Location';
$rloc_k    = class_exists( 'WCRE_Car_Rental' ) ? WCRE_Car_Rental::META_RETURN_LOCATION : 'Return Location';
$store     = get_bloginfo( 'name' );
$order_no  = $order->get_order_number();
$created   = $order->get_date_created() ? wc_format_datetime( $order->get_date_created() ) : '';
$pay_label = $order->get_payment_method_title();

?>
<!DOCTYPE html>
<html>
<head>
	<meta charset="utf-8">
	<style>
		* { box-sizing: border-box; }
		body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 11px; color: #0f172a; line-height: 1.45; margin: 0; padding: 32px; }
		.inv-header { border-bottom: 3px solid #1e3a5f; padding-bottom: 16px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: flex-start; }
		.inv-brand { font-size: 20px; font-weight: 800; color: #1e3a5f; letter-spacing: -0.02em; }
		.inv-meta { text-align: right; font-size: 10px; color: #64748b; }
		.inv-meta strong { color: #0f172a; display: block; font-size: 14px; margin-bottom: 4px; }
		.inv-grid { width: 100%; margin-bottom: 24px; }
		.inv-grid td { vertical-align: top; width: 50%; padding: 0 12px 0 0; }
		.inv-block-title { font-size: 9px; text-transform: uppercase; letter-spacing: 0.08em; color: #64748b; margin: 0 0 6px 0; }
		.inv-block { font-size: 11px; }
		table.inv-lines { width: 100%; border-collapse: collapse; margin-top: 8px; }
		table.inv-lines th { text-align: left; background: #f1f5f9; padding: 10px 8px; font-size: 9px; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; border-bottom: 2px solid #e2e8f0; }
		table.inv-lines td { padding: 10px 8px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
		table.inv-lines td.num { text-align: right; white-space: nowrap; }
		.inv-rental { font-size: 9px; color: #475569; margin-top: 4px; }
		.inv-totals { width: 100%; margin-top: 16px; }
		.inv-totals td { padding: 4px 0; }
		.inv-totals td.label { text-align: right; color: #64748b; padding-right: 16px; }
		.inv-totals td.val { text-align: right; font-weight: 600; }
		.inv-grand { font-size: 16px; font-weight: 800; color: #1e3a5f; padding-top: 12px !important; border-top: 2px solid #1e3a5f; }
	</style>
</head>
<body>
	<div class="inv-header">
		<div>
			<div class="inv-brand"><?php echo esc_html( $store ); ?></div>
			<div style="font-size:10px;color:#64748b;margin-top:4px;"><?php esc_html_e( 'Tax invoice', 'wcre' ); ?></div>
		</div>
		<div class="inv-meta">
			<strong>#<?php echo esc_html( $order_no ); ?></strong>
			<?php echo esc_html( $created ); ?><br>
			<?php esc_html_e( 'Payment:', 'wcre' ); ?> <?php echo esc_html( $pay_label ); ?>
		</div>
	</div>

	<table class="inv-grid">
		<tr>
			<td>
				<p class="inv-block-title"><?php esc_html_e( 'Bill to', 'wcre' ); ?></p>
				<div class="inv-block"><?php echo wp_kses_post( $order->get_formatted_billing_full_name() ); ?><br>
					<?php echo wp_kses_post( $order->get_formatted_billing_address() ); ?>
				</div>
			</td>
			<td>
				<?php if ( $order->get_formatted_shipping_address() ) : ?>
				<p class="inv-block-title"><?php esc_html_e( 'Ship to', 'wcre' ); ?></p>
				<div class="inv-block"><?php echo wp_kses_post( $order->get_formatted_shipping_address() ); ?></div>
				<?php endif; ?>
			</td>
		</tr>
	</table>

	<p class="inv-block-title" style="margin-bottom:0;"><?php esc_html_e( 'Line items', 'wcre' ); ?></p>
	<table class="inv-lines">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Description', 'wcre' ); ?></th>
				<th style="width:12%;"><?php esc_html_e( 'Qty', 'wcre' ); ?></th>
				<th style="width:18%;text-align:right;"><?php esc_html_e( 'Total', 'wcre' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $order->get_items() as $item_id => $item ) : ?>
			<?php
			$name = $item->get_name();
			$qty  = $item->get_quantity();
			$tot  = $item->get_total();
			$pu   = $item->get_meta( $pickup_k, true );
			$ru   = $item->get_meta( $return_k, true );
			$pl   = $item->get_meta( $ploc_k, true );
			$rl   = $item->get_meta( $rloc_k, true );
			?>
			<tr>
				<td>
					<?php echo esc_html( $name ); ?>
					<?php if ( $pu || $ru || $pl || $rl ) : ?>
					<div class="inv-rental">
						<?php if ( $pu ) : ?>
							<strong><?php esc_html_e( 'Pickup:', 'wcre' ); ?></strong> <?php echo esc_html( $pu ); ?>
							<?php if ( $pl ) : ?> — <?php echo esc_html( $pl ); ?><?php endif; ?>
							<br>
						<?php endif; ?>
						<?php if ( $ru ) : ?>
							<strong><?php esc_html_e( 'Return:', 'wcre' ); ?></strong> <?php echo esc_html( $ru ); ?>
							<?php if ( $rl ) : ?> — <?php echo esc_html( $rl ); ?><?php endif; ?>
						<?php endif; ?>
					</div>
					<?php endif; ?>
				</td>
				<td><?php echo esc_html( wc_format_decimal( $qty ) ); ?></td>
				<td class="num"><?php echo wp_kses_post( wc_price( $tot, array( 'currency' => $order->get_currency() ) ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>

	<table class="inv-totals" style="max-width:320px;margin-left:auto;">
		<tr>
			<td class="label"><?php esc_html_e( 'Subtotal', 'wcre' ); ?></td>
			<td class="val"><?php echo wp_kses_post( wc_price( $order->get_subtotal(), array( 'currency' => $order->get_currency() ) ) ); ?></td>
		</tr>
		<?php if ( (float) $order->get_total_tax() > 0 ) : ?>
		<tr>
			<td class="label"><?php esc_html_e( 'Tax', 'wcre' ); ?></td>
			<td class="val"><?php echo wp_kses_post( wc_price( $order->get_total_tax(), array( 'currency' => $order->get_currency() ) ) ); ?></td>
		</tr>
		<?php endif; ?>
		<?php foreach ( $order->get_items( 'fee' ) as $fee ) : ?>
		<tr>
			<td class="label"><?php echo esc_html( $fee->get_name() ); ?></td>
			<td class="val"><?php echo wp_kses_post( wc_price( $fee->get_total(), array( 'currency' => $order->get_currency() ) ) ); ?></td>
		</tr>
		<?php endforeach; ?>
		<?php if ( (float) $order->get_shipping_total() > 0 || $order->get_shipping_method() ) : ?>
		<tr>
			<td class="label"><?php esc_html_e( 'Shipping', 'wcre' ); ?></td>
			<td class="val"><?php echo wp_kses_post( wc_price( $order->get_shipping_total(), array( 'currency' => $order->get_currency() ) ) ); ?></td>
		</tr>
		<?php endif; ?>
		<tr>
			<td class="label inv-grand"><?php esc_html_e( 'Order total', 'wcre' ); ?></td>
			<td class="val inv-grand"><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></td>
		</tr>
	</table>
</body>
</html>
