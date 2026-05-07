<?php
/**
 * Plugin Name:       WooCommerce Car Rental & Features Ecosystem
 * Description:       An all-in-one extensive plugin handling Car Rentals, Wallet Funds, Point & Reward, Invoices, and Affiliate management based on WooCommerce.
 * Version:           1.3.0
 * Author:            Asyraf Digital
 * Text Domain:       wcre
 * Domain Path:       /languages
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Define Plugin Constants
define( 'WCRE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WCRE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WCRE_VERSION', '1.3.0' );

/**
 * Main wrapper class
 */
final class WCRE_Core {

    /**
     * Singleton instance
     */
    private static $instance = null;

    /**
     * Get instance
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        // Wait for plugins to be loaded to check WC
        add_action( 'plugins_loaded', [ $this, 'init' ] );
    }

    /**
     * Initialize plugin architecture
     */
    public function init() {
        // Check if WooCommerce is active
        if ( ! class_exists( 'WooCommerce' ) ) {
            add_action( 'admin_notices', [ $this, 'woocommerce_missing_notice' ] );
            return;
        }

        $this->load_dependencies();
        $this->init_modules();

        // Enqueue Global Styles
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_frontend_styles' ] );
    }

    /**
     * Enqueue CSS and Fonts (checkout, account, and product pages only).
     */
    public function enqueue_frontend_styles() {
        if ( is_admin() ) {
            return;
        }

        $load = is_cart() || is_checkout() || is_account_page() || is_product();
        if ( ! apply_filters( 'wcre_enqueue_frontend_assets', $load ) ) {
            return;
        }

        wp_enqueue_style( 'wcre-fonts', 'https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&display=swap', [], null );
        wp_enqueue_style( 'wcre-main-style', WCRE_PLUGIN_URL . 'assets/css/wcre-style.css', [ 'wcre-fonts' ], WCRE_VERSION );

        if ( is_checkout() ) {
            wp_enqueue_script(
                'wcre-checkout',
                WCRE_PLUGIN_URL . 'assets/js/wcre-checkout.js',
                array( 'jquery', 'wc-checkout' ),
                WCRE_VERSION,
                true
            );
            wp_localize_script(
                'wcre-checkout',
                'wcreCheckout',
                array(
                    'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
                    'nonceWallet' => wp_create_nonce( 'wcre_checkout_wallet' ),
                    'noncePoints' => wp_create_nonce( 'wcre_checkout_points' ),
                    'strings'     => array(
                        'applied' => __( 'Applied.', 'wcre' ),
                    ),
                )
            );
        }
    }

    /**
     * Admin notice if WooCommerce isn't installed
     */
    public function woocommerce_missing_notice() {
        ?>
        <div class="notice notice-error">
            <p><?php _e( 'WooCommerce Car Rental & Features Ecosystem requires WooCommerce to be installed and active.', 'wcre' ); ?></p>
        </div>
        <?php
    }

    /**
     * Load dependencies
     */
    private function load_dependencies() {
        // Core class requirements
        // e.g. require_once WCRE_PLUGIN_DIR . 'includes/class-wcre-utils.php';
    }

    /**
     * Init and load each module
     */
    private function init_modules() {
        require_once WCRE_PLUGIN_DIR . 'includes/class-wcre-banks.php';
        require_once WCRE_PLUGIN_DIR . 'includes/class-wcre-settings.php';
        require_once WCRE_PLUGIN_DIR . 'includes/class-wcre-checkout.php';

        if ( is_admin() ) {
            require_once WCRE_PLUGIN_DIR . 'includes/class-wcre-admin-withdrawals.php';
        }

        // 1. Car Rental Module
        require_once WCRE_PLUGIN_DIR . 'includes/modules/car-rental/class-car-rental.php';
        
        // 2. Wallet Fund Module
        require_once WCRE_PLUGIN_DIR . 'includes/modules/wallet-fund/class-wallet-fund.php';
        
        // 3. Points & Reward Module
        require_once WCRE_PLUGIN_DIR . 'includes/modules/points-reward/class-points-reward.php';
        
        // 4. Invoice to PDF Module
        require_once WCRE_PLUGIN_DIR . 'includes/modules/invoice-pdf/class-invoice-pdf.php';
        
        // 5. Affiliate System Module
        require_once WCRE_PLUGIN_DIR . 'includes/modules/affiliate-system/class-affiliate-system.php';
    }
}

/**
 * Return main instance
 */
function WCRE() {
    return WCRE_Core::instance();
}

// Global invocation
WCRE();

/**
 * Test seeder: WP-CLI, wp-admin Tools, or secret front-end URL (see README).
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		require_once WCRE_PLUGIN_DIR . 'includes/dev/class-wcre-test-seeder.php';
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WCRE_Test_Seeder::register_cli();
		}
		WCRE_Test_Seeder::register_web();
	},
	50
);
