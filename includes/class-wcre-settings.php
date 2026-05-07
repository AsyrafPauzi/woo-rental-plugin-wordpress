<?php
/**
 * WooCommerce settings: WCRE (affiliate, wallet rules).
 *
 * @package WCRE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central WCRE WooCommerce settings tab.
 */
class WCRE_Settings {

	const OPTION_AFFILIATE_COMMISSION_PCT   = 'wcre_affiliate_commission_percent';
	const OPTION_AFFILIATE_COMMISSION_TYPE  = 'wcre_affiliate_commission_type';
	const OPTION_AFFILIATE_COMMISSION_FIXED = 'wcre_affiliate_commission_fixed';
	const OPTION_AFFILIATE_MIN_WITHDRAW     = 'wcre_affiliate_min_withdrawal';
	const OPTION_WALLET_MIN_TOPUP         = 'wcre_wallet_min_topup';
	const OPTION_WALLET_MIN_WITHDRAW      = 'wcre_wallet_min_withdrawal';
	const OPTION_WALLET_TOPUP_PRODUCT_ID  = 'wcre_wallet_topup_product_id';

	const OPTION_MODULE_WALLET    = 'wcre_module_wallet';
	const OPTION_MODULE_POINTS    = 'wcre_module_points';
	const OPTION_MODULE_AFFILIATE = 'wcre_module_affiliate';

	public function __construct() {
		add_filter( 'woocommerce_settings_tabs_array', [ $this, 'add_tab' ], 52 );
		add_action( 'woocommerce_settings_wcre', [ $this, 'output' ] );
		add_action( 'woocommerce_update_options_wcre', [ $this, 'save' ] );
	}

	/**
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function add_tab( $tabs ) {
		$tabs['wcre'] = __( 'WCRE', 'wcre' );
		return $tabs;
	}

	/**
	 * Output settings fields.
	 */
	public function output() {
		woocommerce_admin_fields( $this->get_fields() );
	}

	/**
	 * Save.
	 */
	public function save() {
		woocommerce_update_options( $this->get_fields() );
	}

	/**
	 * @return array
	 */
	private function get_fields() {
		return array(
			array(
				'title' => __( 'Feature modules', 'wcre' ),
				'type'  => 'title',
				'desc'  => __( 'Turn off a module to disable its My Account areas, checkout options, and related behaviour.', 'wcre' ),
				'id'    => 'wcre_modules_title',
			),
			array(
				'title'   => __( 'Wallet module', 'wcre' ),
				'desc'    => __( 'Wallet balance, top-up product, and withdrawals.', 'wcre' ),
				'id'      => self::OPTION_MODULE_WALLET,
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'   => __( 'Points & rewards module', 'wcre' ),
				'desc'    => __( 'Earn and redeem loyalty points.', 'wcre' ),
				'id'      => self::OPTION_MODULE_POINTS,
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'   => __( 'Affiliate module', 'wcre' ),
				'desc'    => __( 'Referral links, commissions, and affiliate withdrawals.', 'wcre' ),
				'id'      => self::OPTION_MODULE_AFFILIATE,
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'wcre_modules_end',
			),
			array(
				'title' => __( 'Affiliate program', 'wcre' ),
				'type'  => 'title',
				'desc'  => __( 'Choose how commission is calculated when a referred order is completed. Wallet credit uses the same rules.', 'wcre' ),
				'id'    => 'wcre_affiliate_title',
			),
			array(
				'title'    => __( 'Commission type', 'wcre' ),
				'desc'     => __( 'Percentage uses order total; fixed pays the same amount per successful referral order (capped by order total). None keeps referral tracking without paying commission.', 'wcre' ),
				'id'       => self::OPTION_AFFILIATE_COMMISSION_TYPE,
				'type'     => 'select',
				'options'  => array(
					'percent' => __( 'Percentage of order total', 'wcre' ),
					'fixed'   => __( 'Fixed amount per completed order', 'wcre' ),
					'none'    => __( 'None (tracking only)', 'wcre' ),
				),
				'default'  => 'percent',
				'desc_tip' => true,
			),
			array(
				'title'             => __( 'Commission (%)', 'wcre' ),
				'desc'              => __( 'Used when type is “Percentage”. Example: 5 means 5%% of order total.', 'wcre' ),
				'id'                => self::OPTION_AFFILIATE_COMMISSION_PCT,
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '0.01',
					'min'  => '0',
					'max'  => '100',
				),
				'default'           => '5',
				'desc_tip'          => true,
			),
			array(
				'title'             => __( 'Fixed commission (per order)', 'wcre' ),
				'desc'              => __( 'Used when type is “Fixed”. Capped at the order total so the payout never exceeds what the customer paid.', 'wcre' ),
				'id'                => self::OPTION_AFFILIATE_COMMISSION_FIXED,
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '0.01',
					'min'  => '0',
				),
				'default'           => '10',
				'desc_tip'          => true,
			),
			array(
				'title'             => __( 'Minimum affiliate withdrawal', 'wcre' ),
				'desc'              => __( 'Minimum wallet balance required to request an affiliate withdrawal.', 'wcre' ),
				'id'                => self::OPTION_AFFILIATE_MIN_WITHDRAW,
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '0.01',
					'min'  => '0',
				),
				'default'           => '50',
				'desc_tip'          => true,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'wcre_affiliate_end',
			),
			array(
				'title' => __( 'Wallet', 'wcre' ),
				'type'  => 'title',
				'desc'  => __( 'Top-up uses a wallet top-up product priced at 1 unit per quantity (e.g. quantity 25 = 25 RM).', 'wcre' ),
				'id'    => 'wcre_wallet_title',
			),
			array(
				'title'             => __( 'Minimum top-up amount', 'wcre' ),
				'id'                => self::OPTION_WALLET_MIN_TOPUP,
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '1',
					'min'  => '1',
				),
				'default'           => '10',
				'desc_tip'          => true,
				'desc'              => __( 'Minimum currency units per top-up (quantity on the top-up product).', 'wcre' ),
			),
			array(
				'title'             => __( 'Minimum wallet withdrawal', 'wcre' ),
				'id'                => self::OPTION_WALLET_MIN_WITHDRAW,
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '0.01',
					'min'  => '0',
				),
				'default'           => '50',
				'desc_tip'          => true,
			),
			array(
				'title'    => __( 'Wallet top-up product ID', 'wcre' ),
				'desc'     => __( 'Simple/virtual product type “Wallet Top-up”, price 1.00 in your currency. Quantity = top-up amount.', 'wcre' ),
				'id'       => self::OPTION_WALLET_TOPUP_PRODUCT_ID,
				'type'     => 'number',
				'default'  => '',
				'desc_tip' => true,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'wcre_wallet_end',
			),
		);
	}

	/**
	 * Commission as decimal (0.05 for 5%).
	 *
	 * @return float
	 */
	public static function get_affiliate_commission_rate() {
		$pct = (float) get_option( self::OPTION_AFFILIATE_COMMISSION_PCT, '5' );
		$pct = max( 0, min( 100, $pct ) );
		return $pct / 100;
	}

	/**
	 * percent|fixed|none
	 *
	 * @return string
	 */
	public static function get_affiliate_commission_type() {
		$t = (string) get_option( self::OPTION_AFFILIATE_COMMISSION_TYPE, 'percent' );
		return in_array( $t, array( 'percent', 'fixed', 'none' ), true ) ? $t : 'percent';
	}

	/**
	 * Fixed commission in store currency (per referred completed order).
	 *
	 * @return float
	 */
	public static function get_affiliate_commission_fixed() {
		return max( 0, (float) wc_format_decimal( get_option( self::OPTION_AFFILIATE_COMMISSION_FIXED, '10' ) ) );
	}

	/**
	 * Commission amount for a given order total (settings + type).
	 * Use the `wcre_affiliate_commission_amount` filter for custom rules (“other” payouts).
	 *
	 * @param float          $order_total Order total (same basis as current affiliate logic).
	 * @param WC_Order|null  $order       Optional order for advanced filters.
	 * @return float
	 */
	public static function calculate_affiliate_commission_amount( $order_total, $order = null ) {
		$order_total = (float) wc_format_decimal( $order_total );
		$type        = self::get_affiliate_commission_type();
		if ( 'none' === $type ) {
			$amount = 0.0;
		} elseif ( 'fixed' === $type ) {
			$fx = self::get_affiliate_commission_fixed();
			$amount = min( $fx, $order_total );
		} else {
			$amount = $order_total * self::get_affiliate_commission_rate();
		}

		/**
		 * Filters the affiliate commission amount before crediting the wallet.
		 *
		 * @param float          $amount      Commission in store currency.
		 * @param float          $order_total Order total.
		 * @param string         $type        percent|fixed|none.
		 * @param WC_Order|null  $order       Order object if available.
		 */
		return (float) apply_filters( 'wcre_affiliate_commission_amount', $amount, $order_total, $type, $order );
	}

	/**
	 * @return float
	 */
	public static function get_affiliate_min_withdrawal() {
		return max( 0, (float) get_option( self::OPTION_AFFILIATE_MIN_WITHDRAW, '50' ) );
	}

	/**
	 * @return float
	 */
	public static function get_wallet_min_topup() {
		return max( 1, (float) get_option( self::OPTION_WALLET_MIN_TOPUP, '10' ) );
	}

	/**
	 * @return float
	 */
	public static function get_wallet_min_withdrawal() {
		return max( 0, (float) get_option( self::OPTION_WALLET_MIN_WITHDRAW, '50' ) );
	}

	/**
	 * @return int
	 */
	public static function get_wallet_topup_product_id() {
		return absint( get_option( self::OPTION_WALLET_TOPUP_PRODUCT_ID, 0 ) );
	}

	/**
	 * @return bool
	 */
	public static function is_module_wallet_enabled() {
		return 'yes' === get_option( self::OPTION_MODULE_WALLET, 'yes' );
	}

	/**
	 * @return bool
	 */
	public static function is_module_points_enabled() {
		return 'yes' === get_option( self::OPTION_MODULE_POINTS, 'yes' );
	}

	/**
	 * @return bool
	 */
	public static function is_module_affiliate_enabled() {
		return 'yes' === get_option( self::OPTION_MODULE_AFFILIATE, 'yes' );
	}
}

new WCRE_Settings();
