<?php
/**
 * Dummy data seeder for local/staging tests (wallet, points, affiliate commission, rental meta).
 *
 * Usage (SSH on server):
 *   wp wcre seed
 *   wp wcre seed --product-id=16923
 *
 * Web (after defining WCRE_SEED_SECRET in wp-config.php):
 *   https://example.com/?wcre_run_seeder=1&key=YOUR_SECRET&product_id=16923
 *
 * Admin: Tools → WCRE Test Seeder (requires Administrator).
 *
 * @package WCRE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WCRE_Test_Seeder
 */
class WCRE_Test_Seeder {

	const USER_AFFILIATE = 'wcre_seeder_affiliate';
	const USER_CUSTOMER  = 'wcre_seeder_customer';
	const USER_BUYER     = 'wcre_seeder_buyer';

	/**
	 * Register WP-CLI commands.
	 */
	public static function register_cli() {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return;
		}

		\WP_CLI::add_command(
			'wcre seed',
			static function ( $args, $assoc_args ) {
				$product_id = isset( $assoc_args['product-id'] ) ? absint( $assoc_args['product-id'] ) : 16923;
				$report     = WCRE_Test_Seeder::run(
					array(
						'product_id' => $product_id,
					)
				);
				foreach ( $report['lines'] as $line ) {
					\WP_CLI::log( $line );
				}
				\WP_CLI::success( 'WCRE seed finished.' );
			},
			array(
				'shortdesc' => 'Insert dummy users, wallet/points rows, and a completed referral order for testing WCRE.',
				'synopsis'  => array(
					array(
						'type'        => 'assoc',
						'name'        => 'product-id',
						'description' => 'Car rental product ID (default 16923).',
						'optional'    => true,
					),
				),
			)
		);
	}

	/**
	 * URL + wp-admin Tools screen (no WP-CLI required).
	 */
	public static function register_web() {
		add_action( 'template_redirect', [ __CLASS__, 'maybe_run_public_seed_url' ], 0 );
		add_action( 'admin_menu', [ __CLASS__, 'register_admin_menu' ] );
		add_action( 'admin_post_wcre_run_seeder_admin', [ __CLASS__, 'handle_admin_post' ] );
	}

	/**
	 * Secret URL: only works if wp-config.php defines WCRE_SEED_SECRET (long random string).
	 */
	public static function maybe_run_public_seed_url() {
		if ( is_admin() ) {
			return;
		}
		if ( ! isset( $_GET['wcre_run_seeder'], $_GET['key'] ) || '1' !== sanitize_text_field( wp_unslash( $_GET['wcre_run_seeder'] ) ) ) {
			return;
		}

		if ( ! defined( 'WCRE_SEED_SECRET' ) || (string) WCRE_SEED_SECRET === '' ) {
			wp_die(
				esc_html__( 'Define WCRE_SEED_SECRET in wp-config.php to enable this URL. Remove it after testing.', 'wcre' ),
				esc_html__( 'WCRE seeder', 'wcre' ),
				array( 'response' => 403 )
			);
		}

		$key = isset( $_GET['key'] ) ? (string) wp_unslash( $_GET['key'] ) : '';
		if ( ! hash_equals( (string) WCRE_SEED_SECRET, $key ) ) {
			wp_die(
				esc_html__( 'Invalid key.', 'wcre' ),
				esc_html__( 'WCRE seeder', 'wcre' ),
				array( 'response' => 403 )
			);
		}

		if ( ! apply_filters( 'wcre_allow_public_seed_url', true ) ) {
			wp_die(
				esc_html__( 'Public seeder URL is disabled.', 'wcre' ),
				esc_html__( 'WCRE seeder', 'wcre' ),
				array( 'response' => 403 )
			);
		}

		$product_id = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 16923;
		$report     = self::run( array( 'product_id' => $product_id ) );

		nocache_headers();
		header( 'Content-Type: text/plain; charset=' . get_bloginfo( 'charset' ) );
		echo esc_html( implode( "\n", $report['lines'] ) );
		exit;
	}

	/**
	 * Tools → WCRE Test Seeder
	 */
	public static function register_admin_menu() {
		add_management_page(
			__( 'WCRE Test Seeder', 'wcre' ),
			__( 'WCRE Test Seeder', 'wcre' ),
			'manage_options',
			'wcre-test-seeder',
			[ __CLASS__, 'render_admin_page' ]
		);
	}

	/**
	 * Admin UI for running the seeder.
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wcre' ), 403 );
		}

		$log = get_transient( 'wcre_seeder_last_log_' . get_current_user_id() );
		if ( is_array( $log ) ) {
			delete_transient( 'wcre_seeder_last_log_' . get_current_user_id() );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'WCRE Test Seeder', 'wcre' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Creates test users, wallet and points rows, and sample orders. Use only on staging/playground.', 'wcre' ) . '</p>';

		if ( ! empty( $_GET['wcre_seeded'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Seeder finished.', 'wcre' ) . '</p></div>';
		}

		if ( is_array( $log ) && $log ) {
			echo '<h2>' . esc_html__( 'Last run output', 'wcre' ) . '</h2>';
			echo '<textarea readonly rows="18" class="large-text code" style="font-family:monospace;">';
			echo esc_textarea( implode( "\n", $log ) );
			echo '</textarea>';
		}

		echo '<h2>' . esc_html__( 'Run again', 'wcre' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wcre_run_seeder_admin' );
		echo '<input type="hidden" name="action" value="wcre_run_seeder_admin" />';
		echo '<p><label for="wcre_seed_product_id">' . esc_html__( 'Car rental product ID', 'wcre' ) . '</label> ';
		echo '<input type="number" id="wcre_seed_product_id" name="product_id" value="16923" min="1" class="small-text" /></p>';
		submit_button( __( 'Run seeder', 'wcre' ) );
		echo '</form>';

		if ( defined( 'WCRE_SEED_SECRET' ) && (string) WCRE_SEED_SECRET !== '' ) {
			$public_url = add_query_arg(
				array(
					'wcre_run_seeder' => '1',
					'key'             => rawurlencode( (string) WCRE_SEED_SECRET ),
					'product_id'      => '16923',
				),
				home_url( '/' )
			);
			echo '<h2>' . esc_html__( 'Secret URL (same as wp-config WCRE_SEED_SECRET)', 'wcre' ) . '</h2>';
			echo '<p><code style="word-break:break-all;">' . esc_html( $public_url ) . '</code></p>';
			echo '<p class="description">' . esc_html__( 'Change product_id in the query string if needed. Remove WCRE_SEED_SECRET from wp-config when done.', 'wcre' ) . '</p>';
		} else {
			echo '<h2>' . esc_html__( 'Secret URL (optional)', 'wcre' ) . '</h2>';
			echo '<p class="description">' . esc_html__( 'Add define( \'WCRE_SEED_SECRET\', \'your-long-random-string\' ); to wp-config.php to enable ?wcre_run_seeder=1&key=... on the front end.', 'wcre' ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Handle Tools form submit.
	 */
	public static function handle_admin_post() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'wcre' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'wcre_run_seeder_admin' );

		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 16923;
		$report     = self::run( array( 'product_id' => $product_id ) );

		set_transient( 'wcre_seeder_last_log_' . get_current_user_id(), $report['lines'], 300 );

		wp_safe_redirect(
			add_query_arg(
				'wcre_seeded',
				'1',
				admin_url( 'tools.php?page=wcre-test-seeder' )
			)
		);
		exit;
	}

	/**
	 * Run seeder (usable from WP-CLI or custom code).
	 *
	 * @param array $args product_id.
	 * @return array{ lines: string[] }
	 */
	public static function run( array $args ) {
		$lines   = array();
		$product_id = isset( $args['product_id'] ) ? absint( $args['product_id'] ) : 16923;

		if ( ! class_exists( 'WooCommerce' ) ) {
			$lines[] = 'ERROR: WooCommerce is not active.';
			return array( 'lines' => $lines );
		}

		self::ensure_tables( $lines );

		// Users (password documented in README).
		$pass = apply_filters( 'wcre_seeder_user_password', 'WcreSeed2026!Test' );

		$affiliate_id = self::get_or_create_user( self::USER_AFFILIATE, 'wcre.affiliate@seed.local', 'WCRE Affiliate (seed)', $pass, $lines );
		$customer_id  = self::get_or_create_user( self::USER_CUSTOMER, 'wcre.customer@seed.local', 'WCRE Customer (seed)', $pass, $lines );
		$buyer_id     = self::get_or_create_user( self::USER_BUYER, 'wcre.buyer@seed.local', 'WCRE Buyer (seed)', $pass, $lines );

		if ( ! $affiliate_id || ! $customer_id || ! $buyer_id ) {
			$lines[] = 'ERROR: Could not create or resolve test users.';
			return array( 'lines' => $lines );
		}

		// Product meta: 5 vehicles for inventory tests.
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			$lines[] = "ERROR: Product ID {$product_id} does not exist. Create it or pass --product-id=YOUR_ID.";
			return array( 'lines' => $lines );
		}

		update_post_meta( $product_id, '_car_inventory_count', '5' );
		if ( '' === (string) $product->get_regular_price() ) {
			update_post_meta( $product_id, '_regular_price', '100' );
			update_post_meta( $product_id, '_price', '100' );
		}
		update_post_meta( $product_id, '_car_base_daily_price', $product->get_regular_price() ? $product->get_regular_price() : '100' );
		$lines[] = "Product {$product_id}: set _car_inventory_count = 5 (and ensured base price meta).";

		// Wallet: direct credits (My Account → Wallet).
		if ( class_exists( 'WCRE_Wallet_Fund' ) ) {
			WCRE_Wallet_Fund::add_transaction( $customer_id, 'credit', 120.0, 'Seeder: test wallet credit' );
			WCRE_Wallet_Fund::add_transaction( $customer_id, 'debit', 20.0, 'Seeder: test wallet debit' );
			$lines[] = 'Wallet: customer user has +120 credit, -20 debit (balance should be +100 + any prior).';

			WCRE_Wallet_Fund::add_transaction( $affiliate_id, 'credit', 50.0, 'Seeder: starter balance for affiliate' );
			$lines[] = 'Wallet: affiliate user +50 starter credit.';
		} else {
			$lines[] = 'Wallet module not loaded; skipped.';
		}

		// Points.
		if ( class_exists( 'WCRE_Points_Reward' ) ) {
			WCRE_Points_Reward::add_transaction( $customer_id, 'earned', 750, 'Seeder: bonus points' );
			$lines[] = 'Points: customer +750 earned (check My Account → Reward points).';
		}

		// Completed order with referral → affiliate commission (5% of order total) via existing hooks.
		$order = self::create_completed_referral_order( $product_id, $buyer_id, $affiliate_id, $lines );

		if ( $order instanceof WC_Order ) {
			$total       = (float) $order->get_total();
			$commission  = $total * ( class_exists( 'WCRE_Affiliate_System' ) ? WCRE_Affiliate_System::$commission_rate : 0.05 );
			$lines[]     = sprintf(
				'Order #%d completed: buyer=%d, affiliate ref=%d, total=%s → commission ~%s to affiliate wallet.',
				$order->get_id(),
				$buyer_id,
				$affiliate_id,
				wp_strip_all_tags( wc_price( $total ) ),
				wp_strip_all_tags( wc_price( $commission ) )
			);
		}

		// Optional: wallet top-up product + completed order (tests top-up hook).
		$topup_id = self::get_or_create_wallet_topup_product( $lines );
		if ( $topup_id && class_exists( 'WCRE_Wallet_Fund' ) ) {
			self::create_completed_wallet_topup_order( $topup_id, $customer_id, $lines );
		}

		$lines[] = '---';
		$lines[] = 'Log in as affiliate: ' . self::USER_AFFILIATE . ' / ' . $pass;
		$lines[] = 'Log in as customer: ' . self::USER_CUSTOMER . ' / ' . $pass;
		$lines[] = 'Log in as buyer: ' . self::USER_BUYER . ' / ' . $pass;
		$lines[] = 'Referral link format: ' . add_query_arg( 'ref', $affiliate_id, home_url( '/' ) );
		$lines[] = 'Affiliate Hub: My Account → Affiliate Hub | Wallet: My Wallet Fund | Points: Reward points';

		return array( 'lines' => $lines );
	}

	/**
	 * Create WCRE custom tables without firing admin_init (avoids WooCommerce admin
	 * code that expects wc_get_page_screen_id() — not loaded on front-end requests).
	 *
	 * @param string[] $lines Log lines.
	 */
	private static function ensure_tables( array &$lines ) {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$table = $wpdb->prefix . 'wcre_wallet_transactions';
		$sql   = "CREATE TABLE $table (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			user_id bigint(20) NOT NULL,
			type varchar(20) NOT NULL,
			amount decimal(10,2) NOT NULL,
			reference varchar(255) DEFAULT '' NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id)
		) $charset_collate;";
		dbDelta( $sql );

		$table = $wpdb->prefix . 'wcre_points_transactions';
		$sql   = "CREATE TABLE $table (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			user_id bigint(20) NOT NULL,
			type varchar(20) NOT NULL,
			points int(11) NOT NULL,
			reference varchar(255) DEFAULT '' NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id)
		) $charset_collate;";
		dbDelta( $sql );

		$table = $wpdb->prefix . 'wcre_withdrawals';
		$sql   = "CREATE TABLE $table (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			user_id bigint(20) NOT NULL,
			amount decimal(10,2) NOT NULL,
			status varchar(20) DEFAULT 'pending' NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id)
		) $charset_collate;";
		dbDelta( $sql );

		update_option( 'wcre_wallet_db_version', WCRE_VERSION );
		update_option( 'wcre_points_db_version', WCRE_VERSION );
		update_option( 'wcre_affiliate_db_version', WCRE_VERSION );

		$lines[] = 'Tables: ensured via dbDelta (wallet / points / withdrawals).';
	}

	/**
	 * @param string   $login    Login.
	 * @param string   $email    Email.
	 * @param string   $name     Display name.
	 * @param string   $password Password.
	 * @param string[] $lines    Log.
	 * @return int User ID.
	 */
	private static function get_or_create_user( $login, $email, $name, $password, array &$lines ) {
		$user = get_user_by( 'login', $login );
		if ( $user ) {
			$lines[] = "User exists: {$login} (ID {$user->ID})";
			return (int) $user->ID;
		}
		$by_email = get_user_by( 'email', $email );
		if ( $by_email ) {
			$lines[] = "User email already in use: {$email} (ID {$by_email->ID}) — using that account.";
			return (int) $by_email->ID;
		}
		$uid = wp_create_user( $login, $password, $email );
		if ( is_wp_error( $uid ) ) {
			$lines[] = 'ERROR creating user ' . $login . ': ' . $uid->get_error_message();
			return 0;
		}
		wp_update_user(
			array(
				'ID'           => $uid,
				'display_name' => $name,
				'role'         => 'customer',
			)
		);
		$lines[] = "Created user {$login} (ID {$uid}).";
		return (int) $uid;
	}

	/**
	 * @param int      $product_id   Product ID.
	 * @param int      $buyer_id       Buyer user ID.
	 * @param int      $affiliate_id Affiliate user ID.
	 * @param string[] $lines        Log.
	 * @return WC_Order|null
	 */
	private static function create_completed_referral_order( $product_id, $buyer_id, $affiliate_id, array &$lines ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return null;
		}

		$order = wc_create_order(
			array(
				'customer_id' => $buyer_id,
				'status'      => 'pending',
			)
		);

		if ( is_wp_error( $order ) ) {
			$lines[] = 'ERROR creating order: ' . $order->get_error_message();
			return null;
		}

		$item_id = $order->add_product( $product, 1 );
		if ( ! $item_id ) {
			$lines[] = 'ERROR: add_product failed.';
			return null;
		}

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$item->add_meta_data( 'Pickup Date', gmdate( 'Y-m-d', strtotime( '+10 days' ) ), true );
			$item->add_meta_data( 'Return Date', gmdate( 'Y-m-d', strtotime( '+13 days' ) ), true );
			$item->save();
		}

		$order->set_billing_email( get_userdata( $buyer_id )->user_email );
		$order->set_billing_first_name( 'Seed' );
		$order->set_billing_last_name( 'Buyer' );

		$order->update_meta_data( '_wcre_affiliate_id', $affiliate_id );
		$order->calculate_totals();
		$order->save();

		// Triggers: points for buyer, affiliate commission, etc.
		$order->update_status( 'completed', 'WCRE test seeder order.', true );

		return $order;
	}

	/**
	 * @param string[] $lines Log.
	 * @return int Product ID or 0.
	 */
	private static function get_or_create_wallet_topup_product( array &$lines ) {
		$sku = 'wcre-seed-wallet-topup';
		$pid = wc_get_product_id_by_sku( $sku );
		if ( $pid ) {
			$lines[] = "Wallet top-up product already exists (ID {$pid}).";
			return (int) $pid;
		}

		$post_id = wp_insert_post(
			array(
				'post_title'  => 'WCRE Test Wallet Top-up',
				'post_status' => 'publish',
				'post_type'   => 'product',
			)
		);
		if ( ! $post_id || is_wp_error( $post_id ) ) {
			$lines[] = 'Could not create wallet top-up product.';
			return 0;
		}

		wp_set_object_terms( $post_id, 'wallet_topup', 'product_type' );
		// 1.00 per unit × quantity = top-up amount (see WCRE wallet settings).
		update_post_meta( $post_id, '_regular_price', '1' );
		update_post_meta( $post_id, '_price', '1' );
		update_post_meta( $post_id, '_virtual', 'yes' );
		update_post_meta( $post_id, '_sku', $sku );

		$lines[] = "Created wallet top-up product ID {$post_id} (SKU {$sku}).";
		return (int) $post_id;
	}

	/**
	 * @param int      $topup_product_id Product ID.
	 * @param int      $user_id          Customer.
	 * @param string[] $lines            Log.
	 */
	private static function create_completed_wallet_topup_order( $topup_product_id, $user_id, array &$lines ) {
		$product = wc_get_product( $topup_product_id );
		if ( ! $product ) {
			return;
		}

		$order = wc_create_order(
			array(
				'customer_id' => $user_id,
				'status'      => 'pending',
			)
		);
		if ( is_wp_error( $order ) ) {
			$lines[] = 'Top-up order error: ' . $order->get_error_message();
			return;
		}

		$order->add_product( $product, 1 );
		$u = get_userdata( $user_id );
		if ( $u ) {
			$order->set_billing_email( $u->user_email );
		}
		$order->calculate_totals();
		$order->save();
		$order->update_status( 'completed', 'WCRE seeder wallet top-up test.', true );

		$lines[] = sprintf( 'Completed wallet top-up order #%d (+50 to wallet if not duplicate processed).', $order->get_id() );
	}
}
