<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Points & Reward Module
 */
class WCRE_Points_Reward {

	const OPTION_EARN_RATIO       = 'wcre_points_earn_ratio';
	const OPTION_REDEMPTION_RATIO = 'wcre_points_redemption_ratio';

	/**
	 * Points earned per 1 unit of order total (currency).
	 *
	 * @return float
	 */
	public static function get_earn_ratio() {
		$v = get_option( self::OPTION_EARN_RATIO, '1' );
		return max( 0, (float) $v );
	}

	/**
	 * Points required for 1 unit of currency discount at checkout.
	 *
	 * @return int
	 */
	public static function get_redemption_ratio() {
		$v = (int) get_option( self::OPTION_REDEMPTION_RATIO, 100 );
		return max( 1, $v );
	}

	public function __construct() {
		add_action( 'init', [ $this, 'setup_database' ], 5 );

		if ( ! class_exists( 'WCRE_Settings' ) || ! WCRE_Settings::is_module_points_enabled() ) {
			return;
		}

		add_action( 'woocommerce_order_status_completed', [ $this, 'award_points_for_order' ], 10, 1 );

		add_action( 'init', [ $this, 'add_points_endpoint' ] );
		add_filter( 'woocommerce_account_menu_items', [ $this, 'add_points_menu_item' ] );
		add_action( 'woocommerce_account_points-dashboard_endpoint', [ $this, 'points_dashboard_content' ] );

		add_filter( 'woocommerce_settings_tabs_array', [ $this, 'add_settings_tab' ], 60 );
		add_action( 'woocommerce_settings_wcre_rewards', [ $this, 'output_settings' ] );
		add_action( 'woocommerce_update_options_wcre_rewards', [ $this, 'save_settings' ] );
	}

	/**
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function add_settings_tab( $tabs ) {
		$tabs['wcre_rewards'] = __( 'Rewards (WCRE)', 'wcre' );
		return $tabs;
	}

	/**
	 * Output WooCommerce settings fields for points.
	 */
	public function output_settings() {
		woocommerce_admin_fields( $this->get_settings_fields() );
	}

	/**
	 * Save settings.
	 */
	public function save_settings() {
		woocommerce_update_options( $this->get_settings_fields() );
	}

	/**
	 * @return array
	 */
	private function get_settings_fields() {
		return array(
			array(
				'title' => __( 'Loyalty points', 'wcre' ),
				'type'  => 'title',
				'desc'  => __( 'Configure how customers earn and redeem points.', 'wcre' ),
				'id'    => 'wcre_points_settings_title',
			),
			array(
				'title'             => __( 'Points per currency unit (on order total)', 'wcre' ),
				'desc'              => __( 'Example: 1 means 1 point per RM 1 (or your store currency) when the order is completed.', 'wcre' ),
				'id'                => self::OPTION_EARN_RATIO,
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '0.01',
					'min'  => '0',
				),
				'default'           => '1',
				'desc_tip'          => true,
			),
			array(
				'title'             => __( 'Points per 1 currency unit of discount', 'wcre' ),
				'desc'              => __( 'Example: 100 means customers redeem 100 points for RM 1 off (or equivalent).', 'wcre' ),
				'id'                => self::OPTION_REDEMPTION_RATIO,
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '1',
					'min'  => '1',
				),
				'default'           => '100',
				'desc_tip'          => true,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'wcre_points_settings_end',
			),
		);
	}

	/**
	 * Create the custom database table
	 */
	public function setup_database() {
		if ( get_option( 'wcre_points_db_version' ) !== WCRE_VERSION ) {
			global $wpdb;
			$table_name      = $wpdb->prefix . 'wcre_points_transactions';
			$charset_collate = $wpdb->get_charset_collate();

			$sql = "CREATE TABLE $table_name (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                user_id bigint(20) NOT NULL,
                type varchar(20) NOT NULL,
                points int(11) NOT NULL,
                reference varchar(255) DEFAULT '' NOT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
                PRIMARY KEY  (id),
                KEY user_id (user_id)
            ) $charset_collate;";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );

			update_option( 'wcre_points_db_version', WCRE_VERSION );
		}
	}

	/**
	 * Helper: Get User Points Balance
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public static function get_points_balance( $user_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'wcre_points_transactions';

		$earned   = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(points) FROM $table_name WHERE user_id = %d AND type = 'earned'", $user_id ) );
		$redeemed = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(points) FROM $table_name WHERE user_id = %d AND type = 'redeemed'", $user_id ) );

		return intval( $earned ) - intval( $redeemed );
	}

	/**
	 * Helper: Add Points Transaction
	 *
	 * @param int    $user_id User ID.
	 * @param string $type    earned|redeemed.
	 * @param int    $points  Points.
	 * @param string $reference Ref.
	 */
	public static function add_transaction( $user_id, $type, $points, $reference ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'wcre_points_transactions';

		$wpdb->insert(
			$table_name,
			array(
				'user_id'   => $user_id,
				'type'      => in_array( $type, array( 'earned', 'redeemed' ), true ) ? $type : 'earned',
				'points'    => abs( intval( $points ) ),
				'reference' => $reference,
			),
			array( '%d', '%s', '%d', '%s' )
		);
	}

	/**
	 * Award points to the user for completed orders
	 *
	 * @param int $order_id Order ID.
	 */
	public function award_points_for_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$user_id = $order->get_user_id();

		if ( ! $user_id || $order->get_meta( '_wcre_points_awarded' ) ) {
			return;
		}

		$ratio           = self::get_earn_ratio();
		$order_total     = (float) $order->get_total();
		$points_to_award = (int) floor( $order_total * $ratio );

		if ( $points_to_award > 0 ) {
			self::add_transaction( $user_id, 'earned', $points_to_award, 'Earned from Order #' . $order_id );
		}

		$order->update_meta_data( '_wcre_points_awarded', 'yes' );
		$order->save();
	}

	/**
	 * My Account Endpoints
	 */
	public function add_points_endpoint() {
		add_rewrite_endpoint( 'points-dashboard', EP_ROOT | EP_PAGES );
	}

	/**
	 * @param array $items Menu items.
	 * @return array
	 */
	public function add_points_menu_item( $items ) {
		if ( isset( $items['points-dashboard'] ) ) {
			return $items;
		}

		$label = __( 'Reward points', 'wcre' );
		if ( isset( $items['wallet'] ) ) {
			$new_items = array();
			foreach ( $items as $key => $value ) {
				$new_items[ $key ] = $value;
				if ( 'wallet' === $key ) {
					$new_items['points-dashboard'] = $label;
				}
			}
			return $new_items;
		}

		$logout = $items['customer-logout'] ?? null;
		unset( $items['customer-logout'] );
		$items['points-dashboard'] = $label;
		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	/**
	 * My Account: points dashboard.
	 */
	public function points_dashboard_content() {
		$user_id = get_current_user_id();
		$balance = self::get_points_balance( $user_id );
		$ratio   = self::get_redemption_ratio();
		$equiv   = floor( $balance / $ratio );

		echo '<div class="wcre-pro wcre-pro-points">';

		echo '<div class="wcre-pro-hero wcre-pro-hero--accent">';
		echo '<div class="wcre-pro-hero__text">';
		echo '<p class="wcre-pro-eyebrow">' . esc_html__( 'Reward points', 'wcre' ) . '</p>';
		echo '<p class="wcre-pro-hero__amount">' . esc_html( number_format_i18n( $balance ) ) . ' <span class="wcre-pro-hero__unit">PTS</span></p>';
		printf(
			'<p class="wcre-pro-hero__sub">%s</p>',
			sprintf(
				/* translators: %s: formatted price */
				esc_html__( 'Redeemable for up to %s at checkout.', 'wcre' ),
				wp_kses_post( wc_price( $equiv ) )
			)
		);
		echo '</div></div>';

		echo '<h3 class="wcre-pro-section-title">' . esc_html__( 'Recent activity', 'wcre' ) . '</h3>';

		global $wpdb;
		$table_name   = $wpdb->prefix . 'wcre_points_transactions';
		$transactions = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table_name WHERE user_id = %d ORDER BY created_at DESC LIMIT 15", $user_id ) );

		if ( $transactions ) {
			echo '<div class="wcre-table-container wcre-pro-table">';
			echo '<table>';
			echo '<thead><tr><th>' . esc_html__( 'Date', 'wcre' ) . '</th><th>' . esc_html__( 'Reference', 'wcre' ) . '</th><th>' . esc_html__( 'Type', 'wcre' ) . '</th><th>' . esc_html__( 'Points', 'wcre' ) . '</th></tr></thead>';
			echo '<tbody>';
			foreach ( $transactions as $tx ) {
				$color = 'earned' === $tx->type ? '#10b981' : '#ef4444';
				$sign  = 'earned' === $tx->type ? '+' : '-';
				echo '<tr>';
				echo '<td>' . esc_html( date_i18n( get_option( 'date_format' ), strtotime( $tx->created_at ) ) ) . '</td>';
				echo '<td>' . esc_html( $tx->reference ) . '</td>';
				echo '<td><span class="wcre-status-badge wcre-status-' . esc_attr( 'earned' === $tx->type ? 'completed' : 'pending' ) . '">' . esc_html( ucfirst( $tx->type ) ) . '</span></td>';
				echo '<td style="color:' . esc_attr( $color ) . '; font-weight:700;">' . esc_html( $sign . number_format_i18n( $tx->points ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p class="wcre-pro-empty">' . esc_html__( 'No points history yet.', 'wcre' ) . '</p>';
		}

		echo '</div>';
	}
}

new WCRE_Points_Reward();
