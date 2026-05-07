<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Custom Affiliate System Module
 */
class WCRE_Affiliate_System {

	/**
	 * Fallback commission rate if settings unavailable (decimal).
	 *
	 * @var float
	 */
	public static $commission_rate = 0.05;

	public function __construct() {
		add_action( 'init', [ $this, 'setup_database' ], 4 );

		if ( ! class_exists( 'WCRE_Settings' ) || ! WCRE_Settings::is_module_affiliate_enabled() ) {
			return;
		}

		add_action( 'init', [ $this, 'track_referral_cookie' ] );

		add_action( 'woocommerce_checkout_order_processed', [ $this, 'assign_affiliate_to_order' ], 10, 2 );

		add_action( 'woocommerce_order_status_completed', [ $this, 'pay_affiliate_commission' ], 10, 1 );

		add_action( 'wp_ajax_wcre_process_withdrawal', [ $this, 'ajax_process_withdrawal' ] );

		add_action( 'init', [ $this, 'add_affiliate_endpoint' ] );
		add_filter( 'woocommerce_account_menu_items', [ $this, 'add_affiliate_menu_item' ] );
		add_action( 'woocommerce_account_affiliate-dashboard_endpoint', [ $this, 'affiliate_dashboard_content' ] );
	}

	/**
	 * Withdrawals table + source column (affiliate | wallet) + bank fields; affiliate clicks table.
	 */
	public function setup_database() {
		if ( get_option( 'wcre_affiliate_db_version' ) === WCRE_VERSION ) {
			return;
		}

		global $wpdb;
		$table_name      = $wpdb->prefix . 'wcre_withdrawals';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			user_id bigint(20) NOT NULL,
			amount decimal(10,2) NOT NULL,
			status varchar(20) DEFAULT 'pending' NOT NULL,
			source varchar(20) DEFAULT 'affiliate' NOT NULL,
			bank_name varchar(191) DEFAULT '' NOT NULL,
			account_number varchar(64) DEFAULT '' NOT NULL,
			account_holder varchar(191) DEFAULT '' NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY source (source),
			KEY status (status)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$has_source = $wpdb->get_results( "SHOW COLUMNS FROM `{$table_name}` LIKE 'source'" );
		if ( empty( $has_source ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table_name}` ADD COLUMN source varchar(20) NOT NULL DEFAULT 'affiliate' AFTER status" );
		}
		foreach ( array( 'bank_name', 'account_number', 'account_holder' ) as $col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$exists = $wpdb->get_results( "SHOW COLUMNS FROM `{$table_name}` LIKE '" . esc_sql( $col ) . "'" );
			if ( empty( $exists ) ) {
				if ( 'bank_name' === $col ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$wpdb->query( "ALTER TABLE `{$table_name}` ADD COLUMN bank_name varchar(191) DEFAULT '' NOT NULL AFTER source" );
				} elseif ( 'account_number' === $col ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$wpdb->query( "ALTER TABLE `{$table_name}` ADD COLUMN account_number varchar(64) DEFAULT '' NOT NULL AFTER bank_name" );
				} else {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$wpdb->query( "ALTER TABLE `{$table_name}` ADD COLUMN account_holder varchar(191) DEFAULT '' NOT NULL AFTER account_number" );
				}
			}
		}

		$clicks_table = $wpdb->prefix . 'wcre_affiliate_clicks';
		$sql_clicks   = "CREATE TABLE $clicks_table (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			affiliate_user_id bigint(20) NOT NULL,
			target_url text NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY affiliate_user_id (affiliate_user_id),
			KEY created_at (created_at)
		) $charset_collate;";
		dbDelta( $sql_clicks );

		update_option( 'wcre_affiliate_db_version', WCRE_VERSION );
	}

	/**
	 * Set a tracking cookie if ?ref= is active
	 */
	public function track_referral_cookie() {
		if ( ! isset( $_GET['ref'] ) ) {
			return;
		}
		$affiliate_id = intval( wp_unslash( $_GET['ref'] ) );
		if ( $affiliate_id <= 0 || $affiliate_id === get_current_user_id() ) {
			return;
		}
		setcookie( 'wcre_affiliate_ref', (string) $affiliate_id, time() + ( 30 * DAY_IN_SECONDS ), COOKIEPATH, COOKIE_DOMAIN );
		$this->log_affiliate_click( $affiliate_id );
	}

	/**
	 * Store a click for reporting (same URL may repeat; use for totals and recent activity).
	 *
	 * @param int $affiliate_user_id Affiliate WP user ID.
	 */
	private function log_affiliate_click( $affiliate_user_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'wcre_affiliate_clicks';
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$host  = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$full  = ( is_ssl() ? 'https://' : 'http://' ) . $host . $uri;
		$clean = remove_query_arg( 'ref', $full );
		$wpdb->insert(
			$table,
			array(
				'affiliate_user_id' => (int) $affiliate_user_id,
				'target_url'        => esc_url_raw( $clean ),
			),
			array( '%d', '%s' )
		);
	}

	/**
	 * Tie the referee's order to the affiliate
	 *
	 * @param int   $order_id   Order ID.
	 * @param array $posted_data Posted.
	 */
	public function assign_affiliate_to_order( $order_id, $posted_data ) {
		if ( isset( $_COOKIE['wcre_affiliate_ref'] ) ) {
			$affiliate_id = intval( wp_unslash( $_COOKIE['wcre_affiliate_ref'] ) );
			$order        = wc_get_order( $order_id );
			if ( $order && $affiliate_id > 0 ) {
				$order->update_meta_data( '_wcre_affiliate_id', $affiliate_id );
				$order->save();
			}
		}
	}

	/**
	 * Complete Order -> Pay Affiliate into Wallet
	 *
	 * @param int $order_id Order ID.
	 */
	public function pay_affiliate_commission( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_wcre_affiliate_paid' ) ) {
			return;
		}

		$affiliate_id = $order->get_meta( '_wcre_affiliate_id' );
		if ( ! $affiliate_id ) {
			return;
		}

		$order_total = (float) $order->get_total();
		$commission    = class_exists( 'WCRE_Settings' )
			? WCRE_Settings::calculate_affiliate_commission_amount( $order_total, $order )
			: $order_total * self::$commission_rate;

		if ( $commission > 0 && class_exists( 'WCRE_Wallet_Fund' ) ) {
			WCRE_Wallet_Fund::add_transaction(
				(int) $affiliate_id,
				'credit',
				$commission,
				'Affiliate Commission: Order #' . $order_id
			);
		}

		$order->update_meta_data( '_wcre_affiliate_commission_amount', wc_format_decimal( $commission ) );
		$order->update_meta_data( '_wcre_affiliate_paid', 'yes' );
		$order->save();
	}

	/**
	 * AJAX action to submit affiliate withdrawal (wallet debit + pending row).
	 */
	public function ajax_process_withdrawal() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'wcre' ) ), 403 );
		}
		check_ajax_referer( 'wcre_affiliate_withdraw', 'security' );

		$amount = isset( $_POST['amount'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['amount'] ) ) : 0;
		$user_id = get_current_user_id();
		$balance = class_exists( 'WCRE_Wallet_Fund' ) ? WCRE_Wallet_Fund::get_user_balance( $user_id ) : 0;
		$min     = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_affiliate_min_withdrawal() : 50;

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
						/* translators: %s: min amount */
						__( 'Minimum withdrawal is %s.', 'wcre' ),
						wp_strip_all_tags( wc_price( $min ) )
					),
				)
			);
		}

		if ( $amount > $balance ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient wallet funds.', 'wcre' ) ) );
		}

		if ( class_exists( 'WCRE_Wallet_Fund' ) ) {
			WCRE_Wallet_Fund::add_transaction( $user_id, 'debit', $amount, __( 'Affiliate withdrawal request', 'wcre' ) );
		}

		global $wpdb;
		$table_name = $wpdb->prefix . 'wcre_withdrawals';
		$wpdb->insert(
			$table_name,
			array(
				'user_id'         => $user_id,
				'amount'          => $amount,
				'status'          => 'pending',
				'source'          => 'affiliate',
				'bank_name'       => $bank,
				'account_number'  => $acc,
				'account_holder'  => $holder,
			),
			array( '%d', '%f', '%s', '%s', '%s', '%s', '%s' )
		);

		wp_send_json_success( array( 'message' => __( 'Withdrawal requested successfully.', 'wcre' ) ) );
	}

	/**
	 * My Account Endpoints
	 */
	public function add_affiliate_endpoint() {
		add_rewrite_endpoint( 'affiliate-dashboard', EP_ROOT | EP_PAGES );
	}

	/**
	 * @param array $items Menu items.
	 * @return array
	 */
	public function add_affiliate_menu_item( $items ) {
		$items['affiliate-dashboard'] = __( 'Affiliate Hub', 'wcre' );
		return $items;
	}

	/**
	 * Affiliate dashboard (premium layout).
	 */
	public function affiliate_dashboard_content() {
		$user_id       = get_current_user_id();
		$referral_link = add_query_arg( 'ref', $user_id, site_url( '/' ) );
		$rate_pct      = class_exists( 'WCRE_Settings' ) ? (float) get_option( 'wcre_affiliate_commission_percent', '5' ) : ( self::$commission_rate * 100 );
		$comm_type     = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_affiliate_commission_type() : 'percent';
		$min_wd        = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::get_affiliate_min_withdrawal() : 50;
		$balance       = class_exists( 'WCRE_Wallet_Fund' ) ? WCRE_Wallet_Fund::get_user_balance( $user_id ) : 0;
		$nonce         = wp_create_nonce( 'wcre_affiliate_withdraw' );

		echo '<div class="wcre-pro wcre-pro-affiliate" data-aff-user="' . esc_attr( (string) $user_id ) . '">';

		echo '<div class="wcre-pro-hero">';
		echo '<div class="wcre-pro-hero__text">';
		echo '<p class="wcre-pro-eyebrow">' . esc_html__( 'Affiliate program', 'wcre' ) . '</p>';
		echo '<p class="wcre-pro-hero__sub">' . esc_html__( 'Share your link and earn commission on referred orders.', 'wcre' ) . '</p>';
		echo '</div></div>';

		echo '<div class="wcre-pro-card">';
		echo '<h3 class="wcre-pro-card__title">' . esc_html__( 'Your default referral link', 'wcre' ) . '</h3>';
		echo '<div class="wcre-referral-code" id="wcre_aff_ref_link" role="button" tabindex="0" data-url="' . esc_attr( $referral_link ) . '">' . esc_url( $referral_link ) . '</div>';
		if ( 'percent' === $comm_type ) {
			echo '<p class="wcre-pro-note">' . sprintf(
				/* translators: %s: commission percent */
				esc_html__( 'Commission: %s%% of each referred order total when the order completes.', 'wcre' ),
				esc_html( wc_format_decimal( $rate_pct, 2 ) )
			) . '</p>';
		} elseif ( 'fixed' === $comm_type && class_exists( 'WCRE_Settings' ) ) {
			echo '<p class="wcre-pro-note">' . sprintf(
				/* translators: %s: formatted fixed commission */
				esc_html__( 'Commission: %s per completed referred order.', 'wcre' ),
				wp_kses_post( wc_price( WCRE_Settings::get_affiliate_commission_fixed() ) )
			) . '</p>';
		} else {
			echo '<p class="wcre-pro-note">' . esc_html__( 'Referrals are tracked. This store has commission payouts disabled (tracking only).', 'wcre' ) . '</p>';
		}
		echo '</div>';

		echo '<div class="wcre-pro-card">';
		echo '<h3 class="wcre-pro-card__title">' . esc_html__( 'Custom referral link (any page)', 'wcre' ) . '</h3>';
		echo '<p class="wcre-pro-card__desc">' . esc_html__( 'Paste a full URL on this website (shop, product, blog, etc.). We add your referral code.', 'wcre' ) . '</p>';
		echo '<div class="wcre-aff-link-builder">';
		echo '<label class="screen-reader-text" for="wcre_aff_custom_url">' . esc_html__( 'Page URL', 'wcre' ) . '</label>';
		echo '<input type="url" class="wcre-pro-input" id="wcre_aff_custom_url" value="' . esc_attr( home_url( '/' ) ) . '" placeholder="https://"/>';
		echo '<button type="button" class="wcre-button" id="wcre_aff_build_link">' . esc_html__( 'Generate link', 'wcre' ) . '</button>';
		echo '</div>';
		echo '<div class="wcre-referral-code wcre-referral-code--generated" id="wcre_aff_custom_out" role="button" tabindex="0" data-url=""></div>';
		echo '<p class="wcre-pro-note" id="wcre_aff_custom_hint">' . esc_html__( 'Click the generated link to copy.', 'wcre' ) . '</p>';
		echo '</div>';

		global $wpdb;
		$clicks_table = $wpdb->prefix . 'wcre_affiliate_clicks';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total_visits = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$clicks_table} WHERE affiliate_user_id = %d", $user_id ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by_url = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT target_url, COUNT(*) AS visit_count, MAX(created_at) AS last_at FROM {$clicks_table} WHERE affiliate_user_id = %d GROUP BY target_url ORDER BY visit_count DESC, last_at DESC LIMIT 30",
				$user_id
			)
		);

		echo '<h3 class="wcre-pro-section-title">' . esc_html__( 'Link visits', 'wcre' ) . '</h3>';
		echo '<div class="wcre-aff-click-summary">';
		echo '<span class="wcre-aff-click-summary__stat"><strong>' . esc_html( number_format_i18n( $total_visits ) ) . '</strong> ' . esc_html__( 'total visits', 'wcre' ) . '</span>';
		if ( is_array( $by_url ) ) {
			echo '<span class="wcre-aff-click-summary__stat"><strong>' . esc_html( number_format_i18n( count( $by_url ) ) ) . '</strong> ' . esc_html__( 'unique landing pages', 'wcre' ) . '</span>';
		}
		echo '</div>';

		if ( $by_url ) {
			echo '<div class="wcre-table-container wcre-pro-table wcre-table--responsive wcre-aff-clicks-table">';
			echo '<table><thead><tr><th>' . esc_html__( 'Landing page', 'wcre' ) . '</th><th>' . esc_html__( 'Visits', 'wcre' ) . '</th><th>' . esc_html__( 'Last visit', 'wcre' ) . '</th></tr></thead><tbody>';
			foreach ( $by_url as $row ) {
				echo '<tr>';
				echo '<td data-label="' . esc_attr__( 'Landing page', 'wcre' ) . '"><span class="wcre-wrap-url">' . esc_html( $row->target_url ) . '</span></td>';
				echo '<td data-label="' . esc_attr__( 'Visits', 'wcre' ) . '"><strong>' . esc_html( number_format_i18n( (int) $row->visit_count ) ) . '</strong></td>';
				echo '<td data-label="' . esc_attr__( 'Last visit', 'wcre' ) . '">' . esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $row->last_at ) ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p class="wcre-pro-empty">' . esc_html__( 'No tracked visits yet. Share your link to start.', 'wcre' ) . '</p>';
		}

		$conv_orders = function_exists( 'wc_get_orders' )
			? wc_get_orders(
				array(
					'limit'      => 40,
					'status'     => array( 'completed' ),
					'meta_query' => array(
						array(
							'key'   => '_wcre_affiliate_id',
							'value' => (string) $user_id,
						),
					),
					'orderby'    => 'date',
					'order'      => 'DESC',
				)
			)
			: array();

		echo '<h3 class="wcre-pro-section-title">' . esc_html__( 'Conversions (completed orders)', 'wcre' ) . '</h3>';
		if ( $conv_orders ) {
			echo '<div class="wcre-table-container wcre-pro-table wcre-table--responsive">';
			echo '<table><thead><tr><th>' . esc_html__( 'Order', 'wcre' ) . '</th><th>' . esc_html__( 'Date', 'wcre' ) . '</th><th>' . esc_html__( 'Order total', 'wcre' ) . '</th><th>' . esc_html__( 'Commission', 'wcre' ) . '</th></tr></thead><tbody>';
			foreach ( $conv_orders as $ord ) {
				if ( ! $ord instanceof WC_Order ) {
					continue;
				}
				$tot  = (float) $ord->get_total();
				$comm = class_exists( 'WCRE_Settings' ) ? WCRE_Settings::calculate_affiliate_commission_amount( $tot, $ord ) : $tot * self::$commission_rate;
				$paid = $ord->get_meta( '_wcre_affiliate_commission_amount' );
				if ( '' !== $paid && is_numeric( $paid ) ) {
					$comm = (float) wc_format_decimal( $paid );
				}
				echo '<tr>';
				echo '<td data-label="' . esc_attr__( 'Order', 'wcre' ) . '"><a href="' . esc_url( $ord->get_view_order_url() ) . '">#' . esc_html( (string) $ord->get_id() ) . '</a></td>';
				echo '<td data-label="' . esc_attr__( 'Date', 'wcre' ) . '">' . esc_html( wc_format_datetime( $ord->get_date_completed() ? $ord->get_date_completed() : $ord->get_date_created() ) ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Order total', 'wcre' ) . '">' . wp_kses_post( wc_price( $tot ) ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Commission', 'wcre' ) . '">' . wp_kses_post( wc_price( $comm ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p class="wcre-pro-empty">' . esc_html__( 'No completed referred orders yet.', 'wcre' ) . '</p>';
		}

		if ( class_exists( 'WCRE_Wallet_Fund' ) ) {
			echo '<div class="wcre-pro-card">';
			echo '<h3 class="wcre-pro-card__title">' . esc_html__( 'Request withdrawal', 'wcre' ) . '</h3>';
			echo '<p class="wcre-pro-card__desc">' . sprintf(
				/* translators: %s: balance */
				esc_html__( 'Withdrawable wallet balance: %s. Use a bank account for affiliate payouts (can differ from wallet withdrawals).', 'wcre' ),
				wp_kses_post( wc_price( $balance ) )
			) . '</p>';

			if ( $balance >= $min_wd ) {
				echo '<div class="wcre-bank-grid">';
				echo '<div class="wcre-bank-field"><label for="wcre_aff_bank">' . esc_html__( 'Bank name', 'wcre' ) . '</label>';
				echo '<select class="wcre-pro-input" id="wcre_aff_bank">';
				if ( class_exists( 'WCRE_Malaysia_Banks' ) ) {
					WCRE_Malaysia_Banks::render_select_options();
				}
				echo '</select></div>';
				echo '<div class="wcre-bank-field"><label for="wcre_aff_acc">' . esc_html__( 'Account number', 'wcre' ) . '</label>';
				echo '<input type="text" class="wcre-pro-input" id="wcre_aff_acc" inputmode="numeric" autocomplete="off" /></div>';
				echo '<div class="wcre-bank-field wcre-bank-field--wide"><label for="wcre_aff_holder">' . esc_html__( 'Account holder', 'wcre' ) . '</label>';
				echo '<input type="text" class="wcre-pro-input" id="wcre_aff_holder" autocomplete="name" /></div>';
				echo '<div class="wcre-bank-field"><label for="wcre_withdraw_amount">' . esc_html__( 'Amount', 'wcre' ) . '</label>';
				echo '<input type="number" class="wcre-pro-input" id="wcre_withdraw_amount" max="' . esc_attr( $balance ) . '" min="' . esc_attr( $min_wd ) . '" step="0.01" value="' . esc_attr( $balance ) . '" /></div>';
				echo '</div>';
				echo '<button type="button" class="wcre-button" id="wcre_withdraw_btn">' . esc_html__( 'Submit request', 'wcre' ) . '</button>';
				echo '<div id="wcre_withdraw_msg" class="wcre-pro-msg" aria-live="polite"></div>';
			} else {
				echo '<p class="wcre-pro-note">' . sprintf(
					/* translators: %s: min */
					esc_html__( 'Minimum withdrawal is %s.', 'wcre' ),
					wp_kses_post( wc_price( $min_wd ) )
				) . '</p>';
			}
			echo '</div>';
		}

		echo '<h3 class="wcre-pro-section-title">' . esc_html__( 'Withdrawal history', 'wcre' ) . '</h3>';

		$table_name = $wpdb->prefix . 'wcre_withdrawals';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$requests = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE user_id = %d ORDER BY created_at DESC", $user_id ) );

		if ( $requests ) {
			echo '<div class="wcre-table-container wcre-pro-table wcre-table--responsive">';
			echo '<table>';
			echo '<thead><tr><th>' . esc_html__( 'Date', 'wcre' ) . '</th><th>' . esc_html__( 'Source', 'wcre' ) . '</th><th>' . esc_html__( 'Bank', 'wcre' ) . '</th><th>' . esc_html__( 'Amount', 'wcre' ) . '</th><th>' . esc_html__( 'Status', 'wcre' ) . '</th></tr></thead>';
			echo '<tbody>';
			foreach ( $requests as $req ) {
				$status_class = strtolower( $req->status );
				$src          = isset( $req->source ) ? $req->source : 'affiliate';
				$bank         = isset( $req->bank_name ) ? $req->bank_name : '—';
				echo '<tr>';
				echo '<td data-label="' . esc_attr__( 'Date', 'wcre' ) . '">' . esc_html( date_i18n( get_option( 'date_format' ), strtotime( $req->created_at ) ) ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Source', 'wcre' ) . '">' . esc_html( ucfirst( $src ) ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Bank', 'wcre' ) . '">' . esc_html( $bank ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Amount', 'wcre' ) . '" style="font-weight:700;">' . wp_kses_post( wc_price( $req->amount ) ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Status', 'wcre' ) . '"><span class="wcre-status-badge wcre-status-' . esc_attr( $status_class ) . '">' . esc_html( ucfirst( $req->status ) ) . '</span></td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p class="wcre-pro-empty">' . esc_html__( 'No withdrawal requests yet.', 'wcre' ) . '</p>';
		}

		echo '</div>';

		$ajax_url = esc_url( admin_url( 'admin-ajax.php' ) );
		$home_js  = esc_url_raw( home_url( '/' ) );
		?>
		<script>
		jQuery(function($){
			function copyLink($el){
				var u = $el.data('url');
				if (!u) return;
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(u).then(function(){
						alert(<?php echo wp_json_encode( __( 'Link copied.', 'wcre' ) ); ?>);
					});
				} else {
					window.prompt(<?php echo wp_json_encode( __( 'Copy link:', 'wcre' ) ); ?>, u);
				}
			}
			$('#wcre_aff_ref_link').on('click keypress', function(e){
				if (e.type === 'keypress' && e.which !== 13 && e.which !== 32) return;
				copyLink($(this));
			});
			$('#wcre_aff_build_link').on('click', function(){
				var raw = $('#wcre_aff_custom_url').val() || '';
				var u;
				try {
					u = new URL(raw, <?php echo wp_json_encode( $home_js ); ?>);
				} catch (err) {
					alert(<?php echo wp_json_encode( __( 'Please enter a valid URL for this website.', 'wcre' ) ); ?>);
					return;
				}
				if (u.hostname !== window.location.hostname) {
					alert(<?php echo wp_json_encode( __( 'URL must be on this site.', 'wcre' ) ); ?>);
					return;
				}
				u.searchParams.set('ref', $('.wcre-pro-affiliate').data('aff-user'));
				var s = u.toString();
				$('#wcre_aff_custom_out').text(s).attr('data-url', s);
				$('#wcre_aff_custom_hint').text(<?php echo wp_json_encode( __( 'Click the link above to copy.', 'wcre' ) ); ?>);
			});
			$('#wcre_aff_custom_out').on('click keypress', function(e){
				if (e.type === 'keypress' && e.which !== 13 && e.which !== 32) return;
				copyLink($(this));
			});
			$('#wcre_withdraw_btn').on('click', function(){
				var $btn = $(this);
				$btn.prop('disabled', true);
				$.post(<?php echo wp_json_encode( $ajax_url ); ?>, {
					action: 'wcre_process_withdrawal',
					security: <?php echo wp_json_encode( $nonce ); ?>,
					amount: $('#wcre_withdraw_amount').val(),
					bank_name: $('#wcre_aff_bank').val(),
					account_number: $('#wcre_aff_acc').val(),
					account_holder: $('#wcre_aff_holder').val()
				}).done(function(r){
					if (r.success) {
						$('#wcre_withdraw_msg').html('<span class="wcre-pro-msg--ok">' + (r.data && r.data.message ? r.data.message : '') + '</span>');
						setTimeout(function(){ location.reload(); }, 1500);
					} else {
						$('#wcre_withdraw_msg').html('<span class="wcre-pro-msg--err">' + (r.data && r.data.message ? r.data.message : '') + '</span>');
						$btn.prop('disabled', false);
					}
				});
			});
		});
		</script>
		<?php
	}
}

new WCRE_Affiliate_System();
