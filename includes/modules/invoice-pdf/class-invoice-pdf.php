<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Invoice to PDF Module
 */
class WCRE_Invoice_PDF {

	/**
	 * Load Composer autoloader (dompdf/dompdf) bundled under plugin/vendor/.
	 */
	private static function load_dompdf() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		if ( ! defined( 'WCRE_PLUGIN_DIR' ) ) {
			return;
		}
		$autoload = WCRE_PLUGIN_DIR . 'vendor/autoload.php';
		if ( is_readable( $autoload ) ) {
			require_once $autoload;
		}
	}

	public function __construct() {
		add_filter( 'woocommerce_email_attachments', [ $this, 'attach_pdf_to_emails' ], 10, 4 );
		add_filter( 'woocommerce_my_account_my_orders_actions', [ $this, 'add_download_invoice_button' ], 10, 2 );
		add_action( 'template_redirect', [ $this, 'process_invoice_download' ] );
		add_action( 'woocommerce_update_order', [ $this, 'invalidate_invoice_cache' ], 20, 1 );
	}

	/**
	 * Delete cached PDF when order data changes.
	 *
	 * @param int $order_id Order ID.
	 */
	public function invalidate_invoice_cache( $order_id ) {
		if ( is_object( $order_id ) && is_a( $order_id, 'WC_Order' ) ) {
			$order_id = $order_id->get_id();
		}
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}
		$upload_dir = wp_upload_dir();
		$pdf_path   = $upload_dir['basedir'] . '/wcre_invoices/invoice-' . $order_id . '.pdf';
		if ( file_exists( $pdf_path ) ) {
			if ( function_exists( 'wp_delete_file' ) ) {
				wp_delete_file( $pdf_path );
			} else {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( $pdf_path );
			}
		}
	}

	/**
	 * Build HTML for Dompdf.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_invoice_html( $order ) {
		ob_start();
		include WCRE_PLUGIN_DIR . 'includes/modules/invoice-pdf/templates/invoice-html.php';
		return (string) ob_get_clean();
	}

	/**
	 * Engine to generate the PDF file and return its path
	 *
	 * @param int $order_id Order ID.
	 * @return string|false
	 */
	private function generate_invoice_pdf( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		$upload_dir = wp_upload_dir();
		$pdf_dir    = $upload_dir['basedir'] . '/wcre_invoices';
		if ( ! file_exists( $pdf_dir ) ) {
			wp_mkdir_p( $pdf_dir );
		}

		$pdf_path = $pdf_dir . '/invoice-' . $order_id . '.pdf';

		if ( file_exists( $pdf_path ) ) {
			return $pdf_path;
		}

		self::load_dompdf();

		if ( class_exists( 'Dompdf\Dompdf' ) ) {
			$dompdf = new \Dompdf\Dompdf();
			$html   = $this->get_invoice_html( $order );
			$dompdf->loadHtml( $html );
			$dompdf->setPaper( 'A4', 'portrait' );
			$dompdf->render();

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents
			file_put_contents( $pdf_path, $dompdf->output() );
			return $pdf_path;
		}

		if ( ! class_exists( 'Dompdf\Dompdf' ) ) {
			wc_get_logger()->warning(
				'WCRE: Dompdf not found. Run "composer install" in the plugin folder so vendor/autoload.php exists.',
				array( 'source' => 'wcre-invoice-pdf' )
			);
		}

		return false;
	}

	/**
	 * Attach Invoice selectively to outgoing WooCommerce emails
	 *
	 * @param array    $attachments Attachments.
	 * @param string   $email_id    Email ID.
	 * @param WC_Order $order       Order.
	 * @param mixed    $email_object Email.
	 * @return array
	 */
	public function attach_pdf_to_emails( $attachments, $email_id, $order, $email_object ) {
		if ( $email_id === 'customer_completed_order' && is_a( $order, 'WC_Order' ) ) {
			$pdf_path = $this->generate_invoice_pdf( $order->get_id() );
			if ( $pdf_path && file_exists( $pdf_path ) ) {
				$attachments[] = $pdf_path;
			}
		}
		return $attachments;
	}

	/**
	 * Add action button dynamically in User's Order History
	 *
	 * @param array    $actions Actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public function add_download_invoice_button( $actions, $order ) {
		if ( $order->has_status( 'completed' ) ) {
			$actions['invoice'] = array(
				'url'  => wp_nonce_url( add_query_arg( 'download_invoice', $order->get_id() ), 'wcre_dl_invoice' ),
				'name' => __( 'Download Invoice', 'wcre' ),
			);
		}
		return $actions;
	}

	/**
	 * Intercept the page load if URL params contain our download trigger
	 */
	public function process_invoice_download() {
		if ( isset( $_GET['download_invoice'] ) && isset( $_GET['_wpnonce'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wcre_dl_invoice' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'wcre' ) );
			}

			$order_id = intval( $_GET['download_invoice'] );
			$order    = wc_get_order( $order_id );

			if ( ! $order || $order->get_user_id() !== get_current_user_id() ) {
				wp_die( esc_html__( 'You do not have permission to view this invoice.', 'wcre' ) );
			}

			$pdf_path = $this->generate_invoice_pdf( $order_id );

			if ( $pdf_path && file_exists( $pdf_path ) ) {
				header( 'Content-Description: File Transfer' );
				header( 'Content-Type: application/pdf' );
				header( 'Content-Disposition: attachment; filename="' . basename( $pdf_path ) . '"' );
				header( 'Expires: 0' );
				header( 'Cache-Control: must-revalidate' );
				header( 'Pragma: public' );
				header( 'Content-Length: ' . filesize( $pdf_path ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_readfile
				readfile( $pdf_path );
				exit;
			}

			wp_die(
				esc_html__( 'The invoice PDF could not be generated. Ensure the plugin includes the vendor folder (run composer install in the plugin directory on the server).', 'wcre' ),
				esc_html__( 'Invoice unavailable', 'wcre' ),
				array( 'response' => 503 )
			);
		}
	}
}

new WCRE_Invoice_PDF();
