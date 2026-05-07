<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wallet Fund Module
 */
class WCRE_Wallet_Fund {

	public function __construct() {
		add_action( 'init', [ $this, 'setup_database' ], 5 );

		if ( ! class_exists( 'WCRE_Settings' ) || ! WCRE_Settings::is_module_wallet_enabled() ) {
			return;
		}

		add_filter( 'product_type_selector', [ $this, 'add_wallet_topup_type' ] );
		add_action( 'init', [ $this, 'register_wallet_topup_product_type' ] );

		add_action( 'woocommerce_wallet_topup_add_to_cart', [ $this, 'output_wallet_topup_add_to_cart' ], 30 );

		add_action( 'woocommerce_order_status_completed', [ $this, 'process_wallet_topup_purchases' ], 10, 1 );

		add_filter( 'woocommerce_add_cart_item_data', [ $this, 'add_topup_amount_to_cart_item' ], 10, 3 );
		add_action( 'woocommerce_before_calculate_totals', [ $this, 'set_topup_line_price' ], 25, 1 );
		add_filter( 'woocommerce_add_to_cart_quantity', [ $this, 'force_topup_quantity' ], 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'validate_topup_amount' ], 10, 5 );
		add_filter( 'woocommerce_get_item_data', [ $this, 'display_cart_topup_amount' ], 10, 2 );
		add_filter( 'woocommerce_add_to_cart_redirect', [ $this, 'redirect_topup_to_checkout' ], 99, 1 );

		add_action( 'init', [ $this, 'add_wallet_endpoint' ] );
		add_filter( 'woocommerce_account_menu_items', [ $this, 'add_wallet_menu_item' ] );
		add_action( 'woocommerce_account_wallet_endpoint', [ $this, 'wallet_dashboard_content' ] );

		add_action( 'wp_ajax_wcre_process_wallet_withdrawal', [ $this, 'ajax_wallet_withdrawal' ] );
	}

	/**
	 * Output add-to-cart form: amount field only (quantity is always 1 in the form).
	 */
	public function output_wallet_topup_add_to_cart() {
		global $product;
		if ( ! $product instanceof WC_Product || $product->get_type() !== 'wallet_topup' ) {
			return;
		}
		$min_top = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_wallet_min_topup() : 10;
		wc_get_template(
			'add-to-cart-wallet-topup.php',
			array(
				'min_top' => $min_top,
			),
			'',
			WCRE_PLUGIN_DIR . 'includes/modules/wallet-fund/templates/'
		);
	}

	/**
	 * Read top-up amount from POST/GET and store on cart line (dynamic price, qty 1).
	 *
	 * @param array $cart_item_data Cart data.
	 * @param int   $product_id     Product ID.
	 * @param int   $variation_id Variation.
	 * @param int   $quantity       Qty.
	 * @return array
	 */
	public function add_topup_amount_to_cart_item( $cart_item_data, $product_id, $variation_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->get_type() !== 'wallet_topup' ) {
			return $cart_item_data;
		}

		$raw = null;
		if ( isset( $_POST['wcre_wallet_topup_amount'] ) ) {
			$raw = wp_unslash( $_POST['wcre_wallet_topup_amount'] );
		} elseif ( isset( $_GET['wcre_wallet_topup_amount'] ) ) {
			$raw = wp_unslash( $_GET['wcre_wallet_topup_amount'] );
		}
		if ( null === $raw || '' === $raw ) {
			return $cart_item_data;
		}

		$amount = (float) wc_format_decimal( $raw );
		if ( $amount <= 0 ) {
			return $cart_item_data;
		}

		$cart_item_data['wcre_topup_amount'] = $amount;
		// Prevent merging separate top-up lines.
		$cart_item_data['wcre_topup_uid'] = wp_generate_password( 8, false );

		return $cart_item_data;
	}

	/**
	 * Set line item price from stored top-up amount.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function set_topup_line_price( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( empty( $cart_item['wcre_topup_amount'] ) || empty( $cart_item['data'] ) ) {
				continue;
			}
			$cart_item['data']->set_price( (float) $cart_item['wcre_topup_amount'] );
		}
	}

	/**
	 * Wallet top-up lines always use quantity 1; amount is the line total.
	 *
	 * @param int $quantity   Quantity.
	 * @param int $product_id Product ID.
	 * @return int
	 */
	public function force_topup_quantity( $quantity, $product_id ) {
		$product = wc_get_product( $product_id );
		if ( $product && $product->get_type() === 'wallet_topup' ) {
			return 1;
		}
		return $quantity;
	}

	/**
	 * Validate minimum top-up amount.
	 *
	 * @param bool $passed     Passed.
	 * @param int  $product_id Product ID.
	 * @param int  $quantity   Qty.
	 * @return bool
	 */
	public function validate_topup_amount( $passed, $product_id, $quantity, $variation_id = 0, $variations = array() ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->get_type() !== 'wallet_topup' ) {
			return $passed;
		}

		$raw = null;
		if ( isset( $_POST['wcre_wallet_topup_amount'] ) ) {
			$raw = wp_unslash( $_POST['wcre_wallet_topup_amount'] );
		} elseif ( isset( $_GET['wcre_wallet_topup_amount'] ) ) {
			$raw = wp_unslash( $_GET['wcre_wallet_topup_amount'] );
		}

		if ( null === $raw || '' === $raw ) {
			wc_add_notice( __( 'Please enter a wallet top-up amount.', 'wcre' ), 'error' );
			return false;
		}

		$amount = (float) wc_format_decimal( $raw );
		$min    = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_wallet_min_topup() : 10;

		if ( $amount < $min ) {
			wc_add_notice(
				sprintf(
					/* translators: %s: minimum amount */
					__( 'Minimum wallet top-up is %s.', 'wcre' ),
					wp_strip_all_tags( wc_price( $min ) )
				),
				'error'
			);
			return false;
		}

		return $passed;
	}

	/**
	 * Show top-up amount in cart / mini-cart.
	 *
	 * @param array $item_data Item data.
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public function display_cart_topup_amount( $item_data, $cart_item ) {
		if ( empty( $cart_item['wcre_topup_amount'] ) ) {
			return $item_data;
		}
		$item_data[] = array(
			'name'  => __( 'Top-up amount', 'wcre' ),
			'value' => wp_strip_all_tags( wc_price( (float) $cart_item['wcre_topup_amount'] ) ),
		);
		return $item_data;
	}

	/**
	 * My Account / GET add-to-cart: redirect straight to checkout when requested.
	 *
	 * @param string $url Redirect URL.
	 * @return string
	 */
	public function redirect_topup_to_checkout( $url ) {
		if ( ! empty( $_REQUEST['wcre_wallet_topup_to_checkout'] ) ) {
			return wc_get_checkout_url();
		}
		return $url;
	}

	/**
	 * Create the custom database table
	 */
	public function setup_database() {
		if ( get_option( 'wcre_wallet_db_version' ) !== WCRE_VERSION ) {
			global $wpdb;
			$table_name      = $wpdb->prefix . 'wcre_wallet_transactions';
			$charset_collate = $wpdb->get_charset_collate();

			$sql = "CREATE TABLE $table_name (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                user_id bigint(20) NOT NULL,
                type varchar(20) NOT NULL,
                amount decimal(10,2) NOT NULL,
                reference varchar(255) DEFAULT '' NOT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
                PRIMARY KEY  (id),
                KEY user_id (user_id)
            ) $charset_collate;";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );

			update_option( 'wcre_wallet_db_version', WCRE_VERSION );
		}
	}

	/**
	 * Helper: Get User Balance
	 *
	 * @param int $user_id User ID.
	 * @return float
	 */
	public static function get_user_balance( $user_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'wcre_wallet_transactions';

		$credits = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(amount) FROM $table_name WHERE user_id = %d AND type = 'credit'", $user_id ) );
		$debits  = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(amount) FROM $table_name WHERE user_id = %d AND type = 'debit'", $user_id ) );

		return floatval( $credits ) - floatval( $debits );
	}

	/**
	 * Helper: Add Transaction
	 *
	 * @param int    $user_id User ID.
	 * @param string $type    credit|debit.
	 * @param float  $amount  Amount.
	 * @param string $reference Ref.
	 */
	public static function add_transaction( $user_id, $type, $amount, $reference ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'wcre_wallet_transactions';

		$wpdb->insert(
			$table_name,
			array(
				'user_id'   => $user_id,
				'type'      => in_array( $type, array( 'credit', 'debit' ), true ) ? $type : 'credit',
				'amount'    => abs( floatval( $amount ) ),
				'reference' => $reference,
			),
			array( '%d', '%s', '%f', '%s' )
		);
	}

	/**
	 * Register 'wallet_topup' in WooCommerce product dropdown
	 *
	 * @param array $types Types.
	 * @return array
	 */
	public function add_wallet_topup_type( $types ) {
		$types['wallet_topup'] = __( 'Wallet Top-up', 'wcre' );
		return $types;
	}

	/**
	 * Map wallet_topup product type to PHP class
	 */
	public function register_wallet_topup_product_type() {
		add_filter( 'woocommerce_product_class', [ $this, 'product_class_wallet_topup' ], 10, 2 );
	}

	/**
	 * @param string $classname    Default class.
	 * @param string $product_type Type slug.
	 * @return string
	 */
	public function product_class_wallet_topup( $classname, $product_type ) {
		return 'wallet_topup' === $product_type ? 'WC_Product_Wallet_Topup' : $classname;
	}

	/**
	 * Top-up Wallet when top-up orders complete
	 *
	 * @param int $order_id Order ID.
	 */
	public function process_wallet_topup_purchases( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$user_id = $order->get_user_id();
		if ( ! $user_id ) {
			return;
		}

		if ( $order->get_meta( '_wcre_wallet_processed' ) ) {
			return;
		}

		foreach ( $order->get_items() as $item_id => $item ) {
			$product = $item->get_product();
			if ( $product && $product->get_type() === 'wallet_topup' ) {
				$topup_amount = $item->get_total();
				self::add_transaction( $user_id, 'credit', $topup_amount, 'Order #' . $order_id . ' Wallet Top-up' );
			}
		}

		$order->update_meta_data( '_wcre_wallet_processed', 'yes' );
		$order->save();
	}

	/**
	 * Add Dashboard Endpoint
	 */
	public function add_wallet_endpoint() {
		add_rewrite_endpoint( 'wallet', EP_ROOT | EP_PAGES );
	}

	/**
	 * Add Dashboard Menu Item
	 *
	 * @param array $items Items.
	 * @return array
	 */
	public function add_wallet_menu_item( $items ) {
		$new_items = array();
		foreach ( $items as $key => $value ) {
			$new_items[ $key ] = $value;
			if ( 'orders' === $key ) {
				$new_items['wallet'] = __( 'Wallet', 'wcre' );
			}
		}
		return $new_items;
	}

	/**
	 * Add top-up product to cart via URL (GET). Amount is the line total; redirects to checkout if $to_checkout.
	 *
	 * @param float $amount       Top-up amount (currency).
	 * @param bool  $to_checkout  If true, append flag to redirect to checkout after add.
	 * @return string
	 */
	public static function get_topup_add_to_cart_url( $amount, $to_checkout = true ) {
		$pid = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_wallet_topup_product_id() : 0;
		$shop = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';
		if ( ! $shop ) {
			$shop = home_url( '/' );
		}
		if ( ! $pid ) {
			return $shop;
		}
		$amount = wc_format_decimal( $amount, wc_get_price_decimals() );
		$args     = array(
			'add-to-cart'                 => $pid,
			'quantity'                    => 1,
			'wcre_wallet_topup_amount'    => $amount,
		);
		if ( $to_checkout ) {
			$args['wcre_wallet_topup_to_checkout'] = '1';
		}
		return add_query_arg( $args, $shop );
	}

	/**
	 * AJAX wallet withdrawal
	 */
	public function ajax_wallet_withdrawal() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'wcre' ) ), 403 );
		}
		check_ajax_referer( 'wcre_wallet_withdraw', 'security' );

		$amount = isset( $_POST['amount'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['amount'] ) ) : 0;
		$user_id = get_current_user_id();
		$balance = self::get_user_balance( $user_id );
		$min     = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_wallet_min_withdrawal() : 50;

		$bank   = isset( $_POST['bank_name'] ) ? sanitize_text_field( wp_unslash( $_POST['bank_name'] ) ) : '';
		$acc    = isset( $_POST['account_number'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['account_number'] ) ) ) : '';
		$holder = isset( $_POST['account_holder'] ) ? sanitize_text_field( wp_unslash( $_POST['account_holder'] ) ) : '';

		if ( ! class_exists( 'WCRE_Malaysia_Banks' ) || ! WCRE_Malaysia_Banks::is_valid_bank( $bank ) ) {
			wp_send_json_error( array( 'message' => __( 'Please select a valid bank.', 'wcre' ) ) );
		}
		if ( strlen( $acc ) < 5 || strlen( $acc ) > 32 ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid account number.', 'wcre' ) ) );
		}
		if ( strlen( $holder ) < 2 ) {
			wp_send_json_error( array( 'message' => __( 'Please enter the account holder name as per bank records.', 'wcre' ) ) );
		}

		if ( $amount < $min ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: formatted min */
						__( 'Minimum withdrawal is %s.', 'wcre' ),
						wp_strip_all_tags( wc_price( $min ) )
					),
				)
			);
		}

		if ( $amount > $balance ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient wallet balance.', 'wcre' ) ) );
		}

		self::add_transaction( $user_id, 'debit', $amount, __( 'Wallet withdrawal request', 'wcre' ) );

		global $wpdb;
		$table = $wpdb->prefix . 'wcre_withdrawals';
		$wpdb->insert(
			$table,
			array(
				'user_id'        => $user_id,
				'amount'         => $amount,
				'status'         => 'pending',
				'source'         => 'wallet',
				'bank_name'      => $bank,
				'account_number' => $acc,
				'account_holder' => $holder,
			),
			array( '%d', '%f', '%s', '%s', '%s', '%s', '%s' )
		);

		wp_send_json_success( array( 'message' => __( 'Withdrawal request submitted.', 'wcre' ) ) );
	}

	/**
	 * Render Dashboard Content
	 */
	public function wallet_dashboard_content() {
		$user_id = get_current_user_id();
		$balance = self::get_user_balance( $user_id );
		$min_top = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_wallet_min_topup() : 10;
		$min_wd  = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_wallet_min_withdrawal() : 50;
		$top_pid = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_wallet_topup_product_id() : 0;
		$nonce   = wp_create_nonce( 'wcre_wallet_withdraw' );

		echo '<div class="wcre-pro wcre-pro-wallet">';

		echo '<div class="wcre-pro-hero">';
		echo '<div class="wcre-pro-hero__text">';
		echo '<p class="wcre-pro-eyebrow">' . esc_html__( 'Wallet balance', 'wcre' ) . '</p>';
		echo '<p class="wcre-pro-hero__amount">' . wp_kses_post( wc_price( $balance ) ) . '</p>';
		echo '</div></div>';

		echo '<div class="wcre-pro-card">';
		echo '<h3 class="wcre-pro-card__title">' . esc_html__( 'Add funds', 'wcre' ) . '</h3>';
		echo '<p class="wcre-pro-card__desc">' . esc_html__( 'Enter how much to add. You will be taken to checkout to pay securely.', 'wcre' ) . '</p>';
		echo '<div class="wcre-pro-inline">';
		echo '<label class="screen-reader-text" for="wcre_topup_amt">' . esc_html__( 'Amount', 'wcre' ) . '</label>';
		echo '<input type="number" class="wcre-pro-input" id="wcre_topup_amt" min="' . esc_attr( $min_top ) . '" step="0.01" value="' . esc_attr( max( $min_top, 50 ) ) . '" />';
		if ( $top_pid && wc_get_product( $top_pid ) ) {
			echo '<a href="#" class="wcre-button wcre-pro-topup-btn" data-min="' . esc_attr( $min_top ) . '">' . esc_html__( 'Continue to checkout', 'wcre' ) . '</a>';
		} else {
			echo '<p class="wcre-pro-note">' . esc_html__( 'Set a wallet top-up product ID under WooCommerce → Settings → WCRE.', 'wcre' ) . '</p>';
		}
		echo '<p class="wcre-pro-note">' . sprintf(
			/* translators: %s: min amount */
			esc_html__( 'Minimum top-up: %s. Reward points cannot be used toward wallet top-up.', 'wcre' ),
			wp_kses_post( wc_price( $min_top ) )
		) . '</p>';
		echo '</div></div>';

		echo '<div class="wcre-pro-card">';
		echo '<h3 class="wcre-pro-card__title">' . esc_html__( 'Withdraw to bank', 'wcre' ) . '</h3>';
		if ( $balance >= $min_wd ) {
			echo '<div class="wcre-bank-grid">';
			echo '<div class="wcre-bank-field"><label for="wcre_wallet_bank">' . esc_html__( 'Bank name', 'wcre' ) . '</label>';
			echo '<select class="wcre-pro-input" id="wcre_wallet_bank">';
			if ( class_exists( 'WCRE_Malaysia_Banks' ) ) {
				WCRE_Malaysia_Banks::render_select_options();
			}
			echo '</select></div>';
			echo '<div class="wcre-bank-field"><label for="wcre_wallet_acc">' . esc_html__( 'Account number', 'wcre' ) . '</label>';
			echo '<input type="text" class="wcre-pro-input" id="wcre_wallet_acc" inputmode="numeric" autocomplete="off" /></div>';
			echo '<div class="wcre-bank-field wcre-bank-field--wide"><label for="wcre_wallet_holder">' . esc_html__( 'Account holder', 'wcre' ) . '</label>';
			echo '<input type="text" class="wcre-pro-input" id="wcre_wallet_holder" autocomplete="name" /></div>';
			echo '<div class="wcre-bank-field"><label for="wcre_wallet_wd_amt">' . esc_html__( 'Amount', 'wcre' ) . '</label>';
			echo '<input type="number" class="wcre-pro-input" id="wcre_wallet_wd_amt" min="' . esc_attr( $min_wd ) . '" max="' . esc_attr( $balance ) . '" step="0.01" value="' . esc_attr( $balance ) . '" /></div>';
			echo '</div>';
			echo '<button type="button" class="wcre-button" id="wcre_wallet_wd_btn">' . esc_html__( 'Request withdrawal', 'wcre' ) . '</button>';
			echo '<div id="wcre_wallet_wd_msg" class="wcre-pro-msg" aria-live="polite"></div>';
		} else {
			echo '<p class="wcre-pro-note">' . sprintf(
				/* translators: %s: min */
				esc_html__( 'Minimum withdrawal is %s.', 'wcre' ),
				wp_kses_post( wc_price( $min_wd ) )
			) . '</p>';
		}
		echo '</div>';

		echo '<h3 class="wcre-pro-section-title">' . esc_html__( 'Transaction history', 'wcre' ) . '</h3>';

		global $wpdb;
		$table_name   = $wpdb->prefix . 'wcre_wallet_transactions';
		$transactions = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table_name WHERE user_id = %d ORDER BY created_at DESC LIMIT 30", $user_id ) );

		if ( $transactions ) {
			echo '<div class="wcre-table-container wcre-pro-table">';
			echo '<table>';
			echo '<thead><tr><th>' . esc_html__( 'Date', 'wcre' ) . '</th><th>' . esc_html__( 'Reference', 'wcre' ) . '</th><th>' . esc_html__( 'Type', 'wcre' ) . '</th><th>' . esc_html__( 'Amount', 'wcre' ) . '</th></tr></thead><tbody>';
			foreach ( $transactions as $tx ) {
				$color = 'credit' === $tx->type ? '#0d9488' : '#dc2626';
				$sign  = 'credit' === $tx->type ? '+' : '-';
				echo '<tr>';
				echo '<td>' . esc_html( date_i18n( get_option( 'date_format' ), strtotime( $tx->created_at ) ) ) . '</td>';
				echo '<td>' . esc_html( $tx->reference ) . '</td>';
				echo '<td><span class="wcre-status-badge wcre-status-' . esc_attr( 'credit' === $tx->type ? 'completed' : 'pending' ) . '">' . esc_html( ucfirst( $tx->type ) ) . '</span></td>';
				echo '<td style="color:' . esc_attr( $color ) . ';font-weight:700;">' . esc_html( $sign ) . wp_kses_post( wc_price( $tx->amount ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p class="wcre-pro-empty">' . esc_html__( 'No transactions yet.', 'wcre' ) . '</p>';
		}

		echo '</div>';

		$shop_base = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' );
		$topup_url   = $top_pid
			? add_query_arg(
				array(
					'add-to-cart'                 => absint( $top_pid ),
					'quantity'                    => 1,
					'wcre_wallet_topup_to_checkout' => 1,
				),
				$shop_base
			)
			: '';

		?>
		<script>
		jQuery(function($){
			$(document).on('click', '.wcre-pro-topup-btn', function(e){
				e.preventDefault();
				var min = parseFloat($(this).data('min')) || 10;
				var amt = parseFloat($('#wcre_topup_amt').val()) || 0;
				if (amt < min) { alert(<?php echo wp_json_encode( __( 'Amount is below the minimum.', 'wcre' ) ); ?>); return; }
				var base = <?php echo wp_json_encode( $topup_url ); ?>;
				var sep = base.indexOf('?') > -1 ? '&' : '?';
				window.location.href = base + sep + 'wcre_wallet_topup_amount=' + encodeURIComponent(amt.toFixed(2));
			});
			$('#wcre_wallet_wd_btn').on('click', function(){
				var $btn = $(this), amt = $('#wcre_wallet_wd_amt').val();
				$btn.prop('disabled', true);
				$.post(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {
					action: 'wcre_process_wallet_withdrawal',
					security: <?php echo wp_json_encode( $nonce ); ?>,
					amount: amt,
					bank_name: $('#wcre_wallet_bank').val(),
					account_number: $('#wcre_wallet_acc').val(),
					account_holder: $('#wcre_wallet_holder').val()
				}).done(function(r){
					if (r.success) {
						$('#wcre_wallet_wd_msg').html('<span class="wcre-pro-msg--ok">' + (r.data && r.data.message ? r.data.message : '') + '</span>');
						setTimeout(function(){ location.reload(); }, 1200);
					} else {
						$('#wcre_wallet_wd_msg').html('<span class="wcre-pro-msg--err">' + (r.data && r.data.message ? r.data.message : '') + '</span>');
						$btn.prop('disabled', false);
					}
				});
			});
		});
		</script>
		<?php
	}
}

if ( ! class_exists( 'WC_Product_Wallet_Topup' ) ) {
	/**
	 * Virtual top-up: catalog price is a placeholder; cart uses the entered top-up amount (qty 1).
	 */
	class WC_Product_Wallet_Topup extends WC_Product_Simple {
		/**
		 * @return string
		 */
		public function get_type() {
			return 'wallet_topup';
		}

		/**
		 * @return bool
		 */
		public function is_virtual() {
			return true;
		}
	}
}

new WCRE_Wallet_Fund();
