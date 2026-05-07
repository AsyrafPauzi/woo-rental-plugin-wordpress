<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Car Rental Booking Engine Module
 */
class WCRE_Car_Rental {

	/**
	 * Meta keys stored on order line items (must stay stable for inventory queries).
	 */
	const META_PICKUP_DATE     = 'Pickup Date';
	const META_RETURN_DATE     = 'Return Date';
	const META_PICKUP_LOCATION = 'Pickup Location';
	const META_RETURN_LOCATION = 'Return Location';
	const META_PICKUP_DATETIME = 'Pickup DateTime';
	const META_RETURN_DATETIME = 'Return DateTime';

	public function __construct() {
		add_action( 'init', [ $this, 'register_car_rental_product_type' ] );
		add_filter( 'product_type_selector', [ $this, 'add_car_rental_type' ] );

		add_action( 'woocommerce_product_options_general_product_data', [ $this, 'car_rental_product_options' ] );
		add_action( 'woocommerce_process_product_meta', [ $this, 'save_car_rental_options' ] );

		// Custom product types only fire woocommerce_{type}_add_to_cart — not simple.php hooks — unless we load that template here.
		add_action( 'woocommerce_car_rental_add_to_cart', [ $this, 'output_car_rental_add_to_cart' ] );

		add_action( 'woocommerce_before_add_to_cart_button', [ $this, 'render_booking_form' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_frontend_scripts' ] );

		add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'validate_booking_availability' ], 10, 3 );
		add_filter( 'woocommerce_add_cart_item_data', [ $this, 'add_booking_data_to_cart' ], 10, 2 );
		add_filter( 'woocommerce_add_cart_item', [ $this, 'apply_rental_price_to_cart_item' ], 20, 2 );
		add_filter( 'woocommerce_get_cart_item_from_session', [ $this, 'restore_rental_price_from_session' ], 20, 3 );
		add_filter( 'woocommerce_get_item_data', [ $this, 'display_cart_booking_data' ], 10, 2 );

		add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'add_booking_meta_to_order_item' ], 10, 4 );

		// Block / Site Editor: add-to-cart is a React block — PHP simple.php never runs unless we replace output.
		add_filter( 'render_block', [ $this, 'replace_add_to_cart_block_for_car_rental' ], 20, 2 );

		// Avoid empty add-to-cart when price/stock meta is inconsistent with rental fields.
		add_filter( 'woocommerce_is_purchasable', [ $this, 'ensure_car_rental_purchasable' ], 10, 2 );
		add_filter( 'woocommerce_product_is_in_stock', [ $this, 'ensure_car_rental_in_stock_for_display' ], 10, 2 );

		// Rentals are booked one vehicle per cart line.
		add_filter( 'woocommerce_quantity_input_args', [ $this, 'car_rental_quantity_args' ], 10, 2 );

		add_filter( 'woocommerce_product_single_add_to_cart_text', [ $this, 'car_rental_button_text' ], 10, 2 );
		add_filter( 'woocommerce_add_to_cart_redirect', [ $this, 'redirect_car_rental_to_checkout' ], 99, 1 );

		add_filter( 'woocommerce_order_button_text', [ $this, 'checkout_place_order_button_text' ], 20, 1 );
	}

	/**
	 * Checkout: use "Book now" when the cart contains a car rental.
	 *
	 * @param string $text Default button label.
	 * @return string
	 */
	public function checkout_place_order_button_text( $text ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return $text;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['data'] ) && is_object( $item['data'] ) && method_exists( $item['data'], 'get_type' ) && 'car_rental' === $item['data']->get_type() ) {
				return __( 'Book now', 'wcre' );
			}
		}
		return $text;
	}

	/**
	 * @param string     $text    Default text.
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public function car_rental_button_text( $text, $product ) {
		if ( $product instanceof WC_Product && $product->get_type() === 'car_rental' ) {
			return __( 'Book now', 'wcre' );
		}
		return $text;
	}

	/**
	 * Skip cart: go to checkout after adding a car rental booking.
	 *
	 * @param string $url Redirect URL.
	 * @return string
	 */
	public function redirect_car_rental_to_checkout( $url ) {
		if ( ! empty( $_POST['wcre_car_rental_book_now'] ) || ! empty( $_GET['wcre_car_rental_book_now'] ) ) {
			return wc_get_checkout_url();
		}
		return $url;
	}

	/**
	 * Map product type string to PHP class (WC 3+).
	 */
	public function register_car_rental_product_type() {
		add_filter( 'woocommerce_product_class', [ $this, 'product_class_car_rental' ], 10, 2 );
	}

	/**
	 * @param string $classname   Default class name.
	 * @param string $product_type Product type slug.
	 * @return string
	 */
	public function product_class_car_rental( $classname, $product_type ) {
		return 'car_rental' === $product_type ? 'WC_Product_Car_Rental' : $classname;
	}

	/**
	 * Output add-to-cart markup for car_rental by reusing the simple product template
	 * (which fires woocommerce_before_add_to_cart_button where the booking form hooks in).
	 */
	public function output_car_rental_add_to_cart() {
		wc_get_template( 'single-product/add-to-cart/simple.php' );
	}

	/**
	 * Site Editor / block single-product templates render add-to-cart as blocks — PHP hooks never run.
	 * Replace those blocks with the classic simple add-to-cart template for car_rental products.
	 *
	 * @param string $block_content Original HTML.
	 * @param array  $block         Block data.
	 * @return string
	 */
	public function replace_add_to_cart_block_for_car_rental( $block_content, $block ) {
		if ( is_admin() ) {
			return $block_content;
		}

		$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
		if ( ! $name || strpos( $name, 'woocommerce/' ) !== 0 ) {
			return $block_content;
		}

		$is_add_to_cart_block = ( false !== strpos( $name, 'add-to-cart' ) );
		if ( ! $is_add_to_cart_block ) {
			return $block_content;
		}

		$post_id = (int) get_the_ID();
		if ( ! $post_id && ! empty( $block['attrs']['productId'] ) ) {
			$post_id = (int) $block['attrs']['productId'];
		}
		if ( ! $post_id ) {
			return $block_content;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product || $product->get_type() !== 'car_rental' ) {
			return $block_content;
		}

		$post = get_post( $post_id );
		if ( $post ) {
			setup_postdata( $post );
		}

		$previous = isset( $GLOBALS['product'] ) ? $GLOBALS['product'] : null;
		$GLOBALS['product'] = $product;

		ob_start();
		$this->output_car_rental_add_to_cart();
		$html = ob_get_clean();

		if ( $post ) {
			wp_reset_postdata();
		}

		$GLOBALS['product'] = $previous;

		return $html ? $html : $block_content;
	}

	/**
	 * @param bool        $purchasable Purchasable.
	 * @param WC_Product  $product     Product.
	 * @return bool
	 */
	public function ensure_car_rental_purchasable( $purchasable, $product ) {
		if ( ! $product instanceof WC_Product || $product->get_type() !== 'car_rental' ) {
			return $purchasable;
		}
		if ( $purchasable ) {
			return true;
		}
		$price = $product->get_price();
		if ( '' !== (string) $price && null !== $price ) {
			return true;
		}
		$daily = $product->get_meta( '_car_base_daily_price', true );
		if ( '' !== (string) $daily && is_numeric( $daily ) ) {
			return true;
		}
		return $purchasable;
	}

	/**
	 * Keep the add-to-cart form visible when inventory is tracked via rental rules, not WC stock only.
	 *
	 * @param bool       $in_stock In stock.
	 * @param WC_Product $product  Product.
	 * @return bool
	 */
	public function ensure_car_rental_in_stock_for_display( $in_stock, $product ) {
		if ( ! $product instanceof WC_Product || $product->get_type() !== 'car_rental' ) {
			return $in_stock;
		}
		if ( $in_stock ) {
			return true;
		}
		if ( $product->managing_stock() ) {
			$qty = $product->get_stock_quantity();
			return null !== $qty && (float) $qty > 0;
		}
		// Not managing stock: show form unless explicitly marked out of stock in admin.
		return 'outofstock' !== $product->get_stock_status();
	}

	/**
	 * Reliable product object for templates where global $product may be missing or wrong type.
	 *
	 * @return WC_Product|null
	 */
	private function get_car_rental_product_from_context() {
		global $product;
		if ( $product instanceof WC_Product ) {
			return $product;
		}
		$pid = get_queried_object_id();
		if ( $pid && is_product() ) {
			$p = wc_get_product( $pid );
			return $p instanceof WC_Product ? $p : null;
		}
		return null;
	}

	/**
	 * Location rows: name, pickup_fee, return_fee (one-time each, store currency).
	 *
	 * @param WC_Product $product Product.
	 * @return array<int, array{name:string,pickup_fee:float,return_fee:float}>
	 */
	public function get_locations_config( $product ) {
		$json = $product->get_meta( '_wcre_locations_json', true );
		$data = json_decode( (string) $json, true );
		if ( is_array( $data ) && ! empty( $data ) ) {
			$out = array();
			foreach ( $data as $row ) {
				$name = isset( $row['name'] ) ? sanitize_text_field( (string) $row['name'] ) : '';
				if ( '' === $name ) {
					continue;
				}
				$out[] = array(
					'name'        => $name,
					'pickup_fee'  => isset( $row['pickup_fee'] ) ? (float) wc_format_decimal( $row['pickup_fee'] ) : 0,
					'return_fee'  => isset( $row['return_fee'] ) ? (float) wc_format_decimal( $row['return_fee'] ) : 0,
				);
			}
			if ( ! empty( $out ) ) {
				return $out;
			}
		}
		$legacy = $product->get_meta( '_car_locations', true );
		if ( $legacy ) {
			$out = array();
			foreach ( array_map( 'trim', explode( ',', $legacy ) ) as $name ) {
				if ( '' !== $name ) {
					$out[] = array(
						'name'       => $name,
						'pickup_fee' => 0,
						'return_fee' => 0,
					);
				}
			}
			return ! empty( $out ) ? $out : $this->default_location_row();
		}
		return $this->default_location_row();
	}

	/**
	 * @return array<int, array{name:string,pickup_fee:float,return_fee:float}>
	 */
	private function default_location_row() {
		return array(
			array(
				'name'       => 'JB',
				'pickup_fee' => 0,
				'return_fee' => 0,
			),
		);
	}

	/**
	 * Add-ons: id, title, description, price, per_day (bool).
	 *
	 * @param WC_Product $product Product.
	 * @return array<int, array{id:string,title:string,description:string,price:float,per_day:bool}>
	 */
	public function get_addons_config( $product ) {
		$data = json_decode( (string) $product->get_meta( '_wcre_addons_json', true ), true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $i => $row ) {
			$id = isset( $row['id'] ) ? sanitize_title( (string) $row['id'] ) : 'addon-' . $i;
			if ( '' === $id ) {
				$id = 'addon-' . $i;
			}
			$title = isset( $row['title'] ) ? sanitize_text_field( (string) $row['title'] ) : '';
			if ( '' === $title ) {
				continue;
			}
			$out[] = array(
				'id'          => $id,
				'title'       => $title,
				'description' => isset( $row['description'] ) ? wp_kses_post( (string) $row['description'] ) : '',
				'price'       => isset( $row['price'] ) ? (float) wc_format_decimal( $row['price'] ) : 0,
				'per_day'     => ! empty( $row['per_day'] ),
			);
		}
		return $out;
	}

	/**
	 * Insurance options: id, title, description, price_per_day.
	 *
	 * @param WC_Product $product Product.
	 * @return array<int, array{id:string,title:string,description:string,price_per_day:float}>
	 */
	public function get_insurance_config( $product ) {
		$data = json_decode( (string) $product->get_meta( '_wcre_insurance_json', true ), true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $i => $row ) {
			$id = isset( $row['id'] ) ? sanitize_title( (string) $row['id'] ) : 'ins-' . $i;
			$title = isset( $row['title'] ) ? sanitize_text_field( (string) $row['title'] ) : '';
			if ( '' === $title ) {
				continue;
			}
			$out[] = array(
				'id'            => $id,
				'title'         => $title,
				'description'   => isset( $row['description'] ) ? wp_kses_post( (string) $row['description'] ) : '',
				'price_per_day' => isset( $row['price_per_day'] ) ? (float) wc_format_decimal( $row['price_per_day'] ) : 0,
			);
		}
		return $out;
	}

	/**
	 * Security deposit (one-time).
	 *
	 * @param WC_Product $product Product.
	 * @return array{description:string,price:float}
	 */
	public function get_deposit_config( $product ) {
		return array(
			'description' => (string) $product->get_meta( '_wcre_deposit_description', true ),
			'price'       => (float) wc_format_decimal( $product->get_meta( '_wcre_deposit_price', true ) ),
		);
	}

	/**
	 * Find location row by name.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $name    Location name.
	 * @return array{name:string,pickup_fee:float,return_fee:float}|null
	 */
	private function get_location_row_by_name( $product, $name ) {
		$name = sanitize_text_field( $name );
		foreach ( $this->get_locations_config( $product ) as $row ) {
			if ( $row['name'] === $name ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Load scripts for date picking (car rental product pages only).
	 */
	public function enqueue_frontend_scripts() {
		if ( ! is_product() ) {
			return;
		}

		// Do not use global $product here: during wp_enqueue_scripts it may still be a
		// string/slug or unset. Resolve from the main query instead.
		$product_id = get_queried_object_id();
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof WC_Product || $product->get_type() !== 'car_rental' ) {
			return;
		}

		wp_enqueue_style( 'flatpickr', 'https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css', [], null );
		wp_enqueue_script( 'flatpickr', 'https://cdn.jsdelivr.net/npm/flatpickr', [], null, true );

		$days = (int) apply_filters( 'wcre_calendar_unavailable_days_ahead', 365 );
		$days = max( 30, min( 550, $days ) );

		wp_enqueue_script(
			'wcre-car-rental-booking',
			WCRE_PLUGIN_URL . 'assets/js/wcre-car-rental-booking.js',
			array( 'flatpickr' ),
			WCRE_VERSION,
			true
		);
		$base_daily = (float) $product->get_meta( '_car_base_daily_price', true );
		if ( $base_daily <= 0 ) {
			$base_daily = (float) $product->get_price( 'edit' );
		}

		wp_localize_script(
			'wcre-car-rental-booking',
			'wcreCarRentalBooking',
			array(
				'unavailableDates' => $this->get_unavailable_dates_for_calendar( $product_id, $days ),
				'currencySymbol'   => get_woocommerce_currency_symbol(),
				'baseDaily'        => $base_daily,
				'locations'        => $this->get_locations_config( $product ),
				'addons'           => $this->get_addons_config( $product ),
				'insurance'        => $this->get_insurance_config( $product ),
				'deposit'          => $this->get_deposit_config( $product ),
				'i18n'             => array(
					'base'           => __( 'Vehicle rental', 'wcre' ),
					'locationFees'   => __( 'Location fees', 'wcre' ),
					'addons'         => __( 'Add-ons', 'wcre' ),
					'insurance'      => __( 'Insurance', 'wcre' ),
					'deposit'        => __( 'Deposit', 'wcre' ),
					'selectDates'    => __( 'Select pickup and return to see pricing.', 'wcre' ),
				),
			)
		);
	}

	/**
	 * Register product type in selector
	 *
	 * @param array $types Product types.
	 * @return array
	 */
	public function add_car_rental_type( $types ) {
		$types['car_rental'] = __( 'Car Rental', 'wcre' );
		return $types;
	}

	/**
	 * Admin backend custom fields for Car settings
	 */
	public function car_rental_product_options() {
		global $post;

		echo '<div class="options_group show_if_car_rental" style="display:none;">';

		woocommerce_wp_text_input(
			array(
				'id'          => '_car_inventory_count',
				'label'       => __( 'Total vehicles (fleet size)', 'wcre' ),
				'description' => __( 'Used for availability calendar and double-booking checks.', 'wcre' ),
				'placeholder' => 'e.g. 5',
				'type'        => 'number',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => '_car_base_daily_price',
				'label'       => __( 'Base daily price', 'wcre' ),
				'description' => __( 'Before location fees, add-ons, insurance, and deposit.', 'wcre' ),
				'type'        => 'number',
				'step'        => '0.01',
			)
		);

		$product    = $post ? wc_get_product( $post->ID ) : null;
		$locations  = $product && $product->get_type() === 'car_rental' ? $this->get_locations_config( $product ) : $this->default_location_row();
		$addons     = $product && $product->get_type() === 'car_rental' ? $this->get_addons_config( $product ) : array();
		$insurance  = $product && $product->get_type() === 'car_rental' ? $this->get_insurance_config( $product ) : array();
		$deposit    = $product && $product->get_type() === 'car_rental' ? $this->get_deposit_config( $product ) : array( 'description' => '', 'price' => 0 );

		echo '<h4 style="margin:1em 0 .5em;">' . esc_html__( 'Pickup & return locations', 'wcre' ) . '</h4>';
		echo '<p class="form-field description">' . esc_html__( 'Each row: name, one-time pickup fee, one-time return fee (same currency as store).', 'wcre' ) . '</p>';
		echo '<table class="widefat wcre-admin-repeater" id="wcre-locations-table" style="max-width:900px;"><thead><tr><th>' . esc_html__( 'Name', 'wcre' ) . '</th><th>' . esc_html__( 'Pickup fee', 'wcre' ) . '</th><th>' . esc_html__( 'Return fee', 'wcre' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $locations as $row ) {
			echo '<tr class="wcre-loc-row">';
			echo '<td><input type="text" name="wcre_loc_name[]" value="' . esc_attr( $row['name'] ) . '" class="widefat" /></td>';
			echo '<td><input type="number" step="0.01" name="wcre_loc_pickup_fee[]" value="' . esc_attr( $row['pickup_fee'] ) . '" /></td>';
			echo '<td><input type="number" step="0.01" name="wcre_loc_return_fee[]" value="' . esc_attr( $row['return_fee'] ) . '" /></td>';
			echo '<td><button type="button" class="button wcre-remove-row">' . esc_html__( 'Remove', 'wcre' ) . '</button></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button type="button" class="button" id="wcre-add-location">' . esc_html__( 'Add location', 'wcre' ) . '</button></p>';

		echo '<h4 style="margin:1em 0 .5em;">' . esc_html__( 'Extra add-ons', 'wcre' ) . '</h4>';
		echo '<table class="widefat" id="wcre-addons-table" style="max-width:960px;"><thead><tr><th>' . esc_html__( 'Title', 'wcre' ) . '</th><th>' . esc_html__( 'Description', 'wcre' ) . '</th><th>' . esc_html__( 'Price', 'wcre' ) . '</th><th>' . esc_html__( 'Per day', 'wcre' ) . '</th><th></th></tr></thead><tbody>';
		if ( empty( $addons ) ) {
			$addons = array(
				array(
					'id'          => 'addon-0',
					'title'       => '',
					'description' => '',
					'price'       => 0,
					'per_day'     => true,
				),
			);
		}
		foreach ( $addons as $row ) {
			echo '<tr class="wcre-addon-row">';
			echo '<td><input type="text" name="wcre_addon_title[]" value="' . esc_attr( $row['title'] ) . '" class="widefat" /></td>';
			echo '<td><textarea name="wcre_addon_desc[]" rows="2" class="widefat">' . esc_textarea( $row['description'] ) . '</textarea></td>';
			echo '<td><input type="number" step="0.01" name="wcre_addon_price[]" value="' . esc_attr( $row['price'] ) . '" /></td>';
			echo '<td><select name="wcre_addon_per_day[]">';
			echo '<option value="1" ' . selected( ! empty( $row['per_day'] ), true, false ) . '>' . esc_html__( 'Per day', 'wcre' ) . '</option>';
			echo '<option value="0" ' . selected( empty( $row['per_day'] ), true, false ) . '>' . esc_html__( 'Once', 'wcre' ) . '</option>';
			echo '</select></td>';
			echo '<td><button type="button" class="button wcre-remove-row">' . esc_html__( 'Remove', 'wcre' ) . '</button></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button type="button" class="button" id="wcre-add-addon">' . esc_html__( 'Add add-on', 'wcre' ) . '</button></p>';

		echo '<h4 style="margin:1em 0 .5em;">' . esc_html__( 'Insurance options', 'wcre' ) . '</h4>';
		echo '<table class="widefat" id="wcre-insurance-table" style="max-width:960px;"><thead><tr><th>' . esc_html__( 'Title', 'wcre' ) . '</th><th>' . esc_html__( 'Description', 'wcre' ) . '</th><th>' . esc_html__( 'Price / day', 'wcre' ) . '</th><th></th></tr></thead><tbody>';
		if ( empty( $insurance ) ) {
			$insurance = array(
				array(
					'id'            => 'ins-0',
					'title'         => __( 'Basic', 'wcre' ),
					'description'   => '',
					'price_per_day' => 0,
				),
			);
		}
		foreach ( $insurance as $row ) {
			echo '<tr class="wcre-ins-row">';
			echo '<td><input type="text" name="wcre_ins_title[]" value="' . esc_attr( $row['title'] ) . '" class="widefat" /></td>';
			echo '<td><textarea name="wcre_ins_desc[]" rows="2" class="widefat">' . esc_textarea( $row['description'] ) . '</textarea></td>';
			echo '<td><input type="number" step="0.01" name="wcre_ins_price_day[]" value="' . esc_attr( $row['price_per_day'] ) . '" /></td>';
			echo '<td><button type="button" class="button wcre-remove-row">' . esc_html__( 'Remove', 'wcre' ) . '</button></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button type="button" class="button" id="wcre-add-insurance">' . esc_html__( 'Add insurance option', 'wcre' ) . '</button></p>';

		echo '<h4 style="margin:1em 0 .5em;">' . esc_html__( 'Security deposit', 'wcre' ) . '</h4>';
		echo '<p class="form-field"><label> ' . esc_html__( 'Description', 'wcre' ) . '</label><textarea name="_wcre_deposit_description" rows="2" class="widefat" style="max-width:600px;">' . esc_textarea( $deposit['description'] ) . '</textarea></p>';
		woocommerce_wp_text_input(
			array(
				'id'          => '_wcre_deposit_price',
				'label'       => __( 'Deposit amount (one-time)', 'wcre' ),
				'value'       => $deposit['price'] > 0 ? wc_format_decimal( $deposit['price'] ) : '',
				'type'        => 'number',
				'step'        => '0.01',
				'description' => __( 'Added to the booking total.', 'wcre' ),
			)
		);

		echo '</div>';
		?>
		<script type="text/javascript">
		jQuery(function($){
			$('select#product-type').on('change', function(){
				if($(this).val() === 'car_rental') {
					$('.show_if_car_rental').show();
					$('.general_options').show();
				} else {
					$('.show_if_car_rental').hide();
				}
			}).change();
			$('#wcre-add-location').on('click', function(){
				$('#wcre-locations-table tbody').append('<tr class="wcre-loc-row"><td><input type="text" name="wcre_loc_name[]" class="widefat" /></td><td><input type="number" step="0.01" name="wcre_loc_pickup_fee[]" value="0" /></td><td><input type="number" step="0.01" name="wcre_loc_return_fee[]" value="0" /></td><td><button type="button" class="button wcre-remove-row"><?php echo esc_js( __( 'Remove', 'wcre' ) ); ?></button></td></tr>');
			});
			$('#wcre-add-addon').on('click', function(){
				$('#wcre-addons-table tbody').append('<tr class="wcre-addon-row"><td><input type="text" name="wcre_addon_title[]" class="widefat" /></td><td><textarea name="wcre_addon_desc[]" rows="2" class="widefat"></textarea></td><td><input type="number" step="0.01" name="wcre_addon_price[]" value="0" /></td><td><select name="wcre_addon_per_day[]"><option value="1"><?php echo esc_js( __( 'Per day', 'wcre' ) ); ?></option><option value="0"><?php echo esc_js( __( 'Once', 'wcre' ) ); ?></option></select></td><td><button type="button" class="button wcre-remove-row"><?php echo esc_js( __( 'Remove', 'wcre' ) ); ?></button></td></tr>');
			});
			$('#wcre-add-insurance').on('click', function(){
				$('#wcre-insurance-table tbody').append('<tr class="wcre-ins-row"><td><input type="text" name="wcre_ins_title[]" class="widefat" /></td><td><textarea name="wcre_ins_desc[]" rows="2" class="widefat"></textarea></td><td><input type="number" step="0.01" name="wcre_ins_price_day[]" value="0" /></td><td><button type="button" class="button wcre-remove-row"><?php echo esc_js( __( 'Remove', 'wcre' ) ); ?></button></td></tr>');
			});
			$(document).on('click', '.wcre-remove-row', function(){ $(this).closest('tr').remove(); });
		});
		</script>
		<?php
	}

	/**
	 * Save Product fields
	 *
	 * @param int $post_id Post ID.
	 */
	public function save_car_rental_options( $post_id ) {
		if ( isset( $_POST['_car_inventory_count'] ) ) {
			update_post_meta( $post_id, '_car_inventory_count', sanitize_text_field( wp_unslash( $_POST['_car_inventory_count'] ) ) );
		}
		if ( isset( $_POST['_car_base_daily_price'] ) ) {
			$price = sanitize_text_field( wp_unslash( $_POST['_car_base_daily_price'] ) );
			update_post_meta( $post_id, '_car_base_daily_price', $price );
			update_post_meta( $post_id, '_regular_price', $price );
			update_post_meta( $post_id, '_price', $price );
		}

		$loc_names  = isset( $_POST['wcre_loc_name'] ) ? (array) wp_unslash( $_POST['wcre_loc_name'] ) : array();
		$loc_pick   = isset( $_POST['wcre_loc_pickup_fee'] ) ? (array) wp_unslash( $_POST['wcre_loc_pickup_fee'] ) : array();
		$loc_ret    = isset( $_POST['wcre_loc_return_fee'] ) ? (array) wp_unslash( $_POST['wcre_loc_return_fee'] ) : array();
		$locations  = array();
		$max         = max( count( $loc_names ), count( $loc_pick ), count( $loc_ret ) );
		for ( $i = 0; $i < $max; $i++ ) {
			$name = isset( $loc_names[ $i ] ) ? sanitize_text_field( $loc_names[ $i ] ) : '';
			if ( '' === $name ) {
				continue;
			}
			$locations[] = array(
				'name'       => $name,
				'pickup_fee' => isset( $loc_pick[ $i ] ) ? (float) wc_format_decimal( $loc_pick[ $i ] ) : 0,
				'return_fee' => isset( $loc_ret[ $i ] ) ? (float) wc_format_decimal( $loc_ret[ $i ] ) : 0,
			);
		}
		update_post_meta( $post_id, '_wcre_locations_json', wp_json_encode( $locations ) );
		$names_only = array_column( $locations, 'name' );
		update_post_meta( $post_id, '_car_locations', implode( ', ', $names_only ) );

		$titles = isset( $_POST['wcre_addon_title'] ) ? (array) wp_unslash( $_POST['wcre_addon_title'] ) : array();
		$descs  = isset( $_POST['wcre_addon_desc'] ) ? (array) wp_unslash( $_POST['wcre_addon_desc'] ) : array();
		$prices = isset( $_POST['wcre_addon_price'] ) ? (array) wp_unslash( $_POST['wcre_addon_price'] ) : array();
		$perday = isset( $_POST['wcre_addon_per_day'] ) ? (array) wp_unslash( $_POST['wcre_addon_per_day'] ) : array();
		$addons = array();
		for ( $i = 0; $i < count( $titles ); $i++ ) {
			$title = isset( $titles[ $i ] ) ? sanitize_text_field( $titles[ $i ] ) : '';
			if ( '' === $title ) {
				continue;
			}
			$addons[] = array(
				'id'          => 'addon-' . $i . '-' . sanitize_title( $title ),
				'title'       => $title,
				'description' => isset( $descs[ $i ] ) ? wp_kses_post( $descs[ $i ] ) : '',
				'price'       => isset( $prices[ $i ] ) ? (float) wc_format_decimal( $prices[ $i ] ) : 0,
				'per_day'     => ! empty( $perday[ $i ] ) && '1' === (string) $perday[ $i ],
			);
		}
		update_post_meta( $post_id, '_wcre_addons_json', wp_json_encode( $addons ) );

		$ins_titles = isset( $_POST['wcre_ins_title'] ) ? (array) wp_unslash( $_POST['wcre_ins_title'] ) : array();
		$ins_descs  = isset( $_POST['wcre_ins_desc'] ) ? (array) wp_unslash( $_POST['wcre_ins_desc'] ) : array();
		$ins_prices = isset( $_POST['wcre_ins_price_day'] ) ? (array) wp_unslash( $_POST['wcre_ins_price_day'] ) : array();
		$insurance  = array();
		for ( $i = 0; $i < count( $ins_titles ); $i++ ) {
			$title = isset( $ins_titles[ $i ] ) ? sanitize_text_field( $ins_titles[ $i ] ) : '';
			if ( '' === $title ) {
				continue;
			}
			$insurance[] = array(
				'id'            => 'ins-' . $i . '-' . sanitize_title( $title ),
				'title'         => $title,
				'description'   => isset( $ins_descs[ $i ] ) ? wp_kses_post( $ins_descs[ $i ] ) : '',
				'price_per_day' => isset( $ins_prices[ $i ] ) ? (float) wc_format_decimal( $ins_prices[ $i ] ) : 0,
			);
		}
		update_post_meta( $post_id, '_wcre_insurance_json', wp_json_encode( $insurance ) );

		if ( isset( $_POST['_wcre_deposit_description'] ) ) {
			update_post_meta( $post_id, '_wcre_deposit_description', wp_kses_post( wp_unslash( $_POST['_wcre_deposit_description'] ) ) );
		}
		if ( isset( $_POST['_wcre_deposit_price'] ) ) {
			update_post_meta( $post_id, '_wcre_deposit_price', wc_format_decimal( wp_unslash( $_POST['_wcre_deposit_price'] ) ) );
		}
	}

	/**
	 * Frontend rendered fields
	 */
	public function render_booking_form() {
		$product = $this->get_car_rental_product_from_context();
		if ( ! $product instanceof WC_Product || $product->get_type() !== 'car_rental' ) {
			return;
		}

		$locations = $this->get_locations_config( $product );
		$addons    = $this->get_addons_config( $product );
		$insurance = $this->get_insurance_config( $product );
		$deposit   = $this->get_deposit_config( $product );

		$subtitle = apply_filters( 'wcre_booking_form_subtitle', __( 'Choose your trip dates and pickup & return locations.', 'wcre' ) );

		echo '<div class="wcre-booking-form wcre-booking-form--premium">';
		echo '<input type="hidden" name="wcre_car_rental_book_now" value="1" />';

		echo '<header class="wcre-booking-form__header">';
		echo '<span class="wcre-booking-form__icon" aria-hidden="true">';
		echo '<svg width="40" height="40" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M18.92 6.01C18.72 5.42 18.16 5 17.5 5H6.5c-.66 0-1.21.42-1.42 1.01L3 12v8c0 .55.45 1 1 1h1c.55 0 1-.45 1-1v-1h12v1c0 .55.45 1 1 1h1c.55 0 1-.45 1-1v-8l-2.08-5.99zM6.5 7h11l1.04 3H5.46L6.5 7zM5 13h14v2H5v-2z" fill="currentColor"/></svg>';
		echo '</span>';
		echo '<div class="wcre-booking-form__titles">';
		echo '<h4 class="wcre-booking-form__title">' . esc_html__( 'Reserve your vehicle', 'wcre' ) . '</h4>';
		if ( $subtitle ) {
			echo '<p class="wcre-booking-form__subtitle">' . esc_html( $subtitle ) . '</p>';
		}
		echo '</div></header>';

		echo '<section class="wcre-booking-form__section" aria-labelledby="wcre-section-dates">';
		echo '<span id="wcre-section-dates" class="wcre-booking-form__section-label">' . esc_html__( 'Pickup & return', 'wcre' ) . '</span>';
		echo '<div class="wcre-booking-form__grid">';
		echo '<div class="wcre-booking-form__field form-row">';
		echo '<label for="wcre_pickup_datetime">' . esc_html__( 'Pickup date & time', 'wcre' ) . '</label>';
		echo '<input type="text" class="wcre-booking-form__input" id="wcre_pickup_datetime" name="wcre_pickup_datetime" placeholder="' . esc_attr__( 'Select', 'wcre' ) . '" required autocomplete="off">';
		echo '</div>';
		echo '<div class="wcre-booking-form__field form-row">';
		echo '<label for="wcre_return_datetime">' . esc_html__( 'Return date & time', 'wcre' ) . '</label>';
		echo '<input type="text" class="wcre-booking-form__input" id="wcre_return_datetime" name="wcre_return_datetime" placeholder="' . esc_attr__( 'Select', 'wcre' ) . '" required autocomplete="off">';
		echo '</div>';
		echo '</div></section>';

		echo '<section class="wcre-booking-form__section" aria-labelledby="wcre-section-locations">';
		echo '<span id="wcre-section-locations" class="wcre-booking-form__section-label">' . esc_html__( 'Locations', 'wcre' ) . '</span>';
		echo '<div class="wcre-booking-form__grid">';
		echo '<div class="wcre-booking-form__field form-row">';
		echo '<label for="wcre_pickup_location">' . esc_html__( 'Pickup from', 'wcre' ) . '</label>';
		echo '<select class="wcre-booking-form__select" id="wcre_pickup_location" name="wcre_pickup_location" required>';
		foreach ( $locations as $loc ) {
			$label = $loc['name'];
			if ( $loc['pickup_fee'] > 0 ) {
				$label .= ' (+' . wp_strip_all_tags( wc_price( $loc['pickup_fee'] ) ) . ' ' . esc_html__( 'pickup', 'wcre' ) . ')';
			}
			echo '<option value="' . esc_attr( $loc['name'] ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '</div>';
		echo '<div class="wcre-booking-form__field form-row">';
		echo '<label for="wcre_return_location">' . esc_html__( 'Return to', 'wcre' ) . '</label>';
		echo '<select class="wcre-booking-form__select" id="wcre_return_location" name="wcre_return_location" required>';
		foreach ( $locations as $loc ) {
			$label = $loc['name'];
			if ( $loc['return_fee'] > 0 ) {
				$label .= ' (+' . wp_strip_all_tags( wc_price( $loc['return_fee'] ) ) . ' ' . esc_html__( 'return', 'wcre' ) . ')';
			}
			echo '<option value="' . esc_attr( $loc['name'] ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '</div>';
		echo '</div></section>';

		if ( ! empty( $addons ) ) {
			echo '<section class="wcre-booking-form__section wcre-booking-form__section--addons" aria-labelledby="wcre-section-addons">';
			echo '<span id="wcre-section-addons" class="wcre-booking-form__section-label">' . esc_html__( 'Extra add-ons', 'wcre' ) . '</span>';
			echo '<div class="wcre-booking-addons">';
			foreach ( $addons as $a ) {
				echo '<div class="wcre-booking-addon wcre-booking-addon--inline" data-addon-id="' . esc_attr( $a['id'] ) . '" data-price="' . esc_attr( $a['price'] ) . '" data-per-day="' . esc_attr( $a['per_day'] ? '1' : '0' ) . '">';
				echo '<div class="wcre-booking-addon__row">';
				echo '<span class="wcre-booking-addon__title">' . esc_html( $a['title'] ) . '</span>';
				$desc_text = $a['description'] ? wp_strip_all_tags( $a['description'] ) : '';
				echo '<span class="wcre-booking-addon__desc' . ( '' === $desc_text ? ' wcre-booking-addon__desc--empty' : '' ) . '">' . ( '' !== $desc_text ? esc_html( $desc_text ) : '&nbsp;' ) . '</span>';
				echo '<span class="wcre-booking-addon__price">' . wp_kses_post( wc_price( $a['price'] ) ) . ( $a['per_day'] ? ' <small>' . esc_html__( '/day', 'wcre' ) . '</small>' : '' ) . '</span>';
				echo '<label class="wcre-booking-addon__qty-label"><span class="wcre-booking-addon__qty-text">' . esc_html__( 'Qty', 'wcre' ) . '</span> ';
				echo '<input type="number" class="wcre-booking-form__input wcre-addon-qty" name="wcre_addon_qty[' . esc_attr( $a['id'] ) . ']" min="0" max="99" value="0" />';
				echo '</label>';
				echo '</div>';
				echo '</div>';
			}
			echo '</div></section>';
		}

		if ( ! empty( $insurance ) ) {
			echo '<section class="wcre-booking-form__section" aria-labelledby="wcre-section-ins">';
			echo '<span id="wcre-section-ins" class="wcre-booking-form__section-label">' . esc_html__( 'Insurance', 'wcre' ) . '</span>';
			echo '<div class="wcre-booking-insurance">';
			$first = true;
			foreach ( $insurance as $ins ) {
				$id = 'wcre_ins_' . esc_attr( $ins['id'] );
				echo '<label class="wcre-booking-insurance__opt" for="' . esc_attr( $id ) . '">';
				echo '<input type="radio" id="' . esc_attr( $id ) . '" name="wcre_insurance_id" value="' . esc_attr( $ins['id'] ) . '" data-price-day="' . esc_attr( $ins['price_per_day'] ) . '" ' . checked( $first, true, false ) . ' /> ';
				echo '<span class="wcre-booking-insurance__title">' . esc_html( $ins['title'] ) . '</span>';
				echo ' <span class="wcre-booking-insurance__price">' . wp_kses_post( wc_price( $ins['price_per_day'] ) ) . '<small>/' . esc_html__( 'day', 'wcre' ) . '</small></span>';
				if ( $ins['description'] ) {
					echo '<span class="wcre-booking-insurance__desc">' . wp_kses_post( $ins['description'] ) . '</span>';
				}
				echo '</label>';
				$first = false;
			}
			echo '</div></section>';
		}

		if ( $deposit['price'] > 0 || $deposit['description'] ) {
			echo '<section class="wcre-booking-form__section wcre-booking-form__section--deposit" aria-labelledby="wcre-section-dep">';
			echo '<span id="wcre-section-dep" class="wcre-booking-form__section-label">' . esc_html__( 'Security deposit', 'wcre' ) . '</span>';
			echo '<div class="wcre-booking-deposit" data-deposit="' . esc_attr( $deposit['price'] ) . '">';
			if ( $deposit['description'] ) {
				echo '<div class="wcre-booking-deposit__desc">' . wp_kses_post( wpautop( $deposit['description'] ) ) . '</div>';
			}
			echo '<p class="wcre-booking-deposit__total"><strong>' . esc_html__( 'Deposit:', 'wcre' ) . '</strong> ' . wp_kses_post( wc_price( $deposit['price'] ) ) . ' <span class="wcre-muted">(' . esc_html__( 'one-time', 'wcre' ) . ')</span></p>';
			echo '</div></section>';
		}

		echo '<div class="wcre-booking-summary" id="wcre-booking-summary">';
		echo '<h4 class="wcre-booking-summary__title">' . esc_html__( 'Booking summary', 'wcre' ) . '</h4>';
		echo '<ul class="wcre-booking-summary__lines" id="wcre-summary-lines"></ul>';
		echo '<p class="wcre-booking-summary__total"><span>' . esc_html__( 'Estimated total', 'wcre' ) . '</span> <strong id="wcre-summary-total">' . wp_kses_post( wc_price( 0 ) ) . '</strong></p>';
		echo '<p class="wcre-booking-summary__note">' . esc_html__( 'Final price is confirmed at checkout. Taxes may apply.', 'wcre' ) . '</p>';
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Parse Y-m-d date string to DateTime in site timezone (start of day).
	 *
	 * @param string $ymd Date string.
	 * @return DateTime|null
	 */
	private function parse_rental_date( $ymd ) {
		$ymd = trim( (string) $ymd );
		if ( '' === $ymd ) {
			return null;
		}
		$d = DateTime::createFromFormat( 'Y-m-d', $ymd, wp_timezone() );
		if ( ! $d ) {
			return null;
		}
		$d->setTime( 0, 0, 0 );
		return $d;
	}

	/**
	 * Parse Y-m-d H:i or Y-m-d.
	 *
	 * @param string $raw Raw string.
	 * @return DateTime|null
	 */
	private function parse_rental_datetime( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		$d = DateTime::createFromFormat( 'Y-m-d H:i', $raw, wp_timezone() );
		if ( $d ) {
			return $d;
		}
		return $this->parse_rental_date( $raw );
	}

	/**
	 * Rental billable days from pickup to return datetimes (min 1).
	 *
	 * @param DateTime $pickup Pickup.
	 * @param DateTime $return Return.
	 * @return int
	 */
	private function count_rental_days_from_datetimes( DateTime $pickup, DateTime $return ) {
		if ( $return <= $pickup ) {
			return 0;
		}
		$sec = $return->getTimestamp() - $pickup->getTimestamp();
		return max( 1, (int) ceil( $sec / DAY_IN_SECONDS ) );
	}

	/**
	 * Order item → pickup/return window for inventory overlap.
	 *
	 * @param WC_Order_Item_Product $item Item.
	 * @return array{start: DateTime, end: DateTime}|null
	 */
	private function get_order_item_rental_window( $item ) {
		$pdt = $item->get_meta( self::META_PICKUP_DATETIME, true );
		$rdt = $item->get_meta( self::META_RETURN_DATETIME, true );
		if ( $pdt && $rdt ) {
			$p = $this->parse_rental_datetime( $pdt );
			$r = $this->parse_rental_datetime( $rdt );
			if ( $p && $r ) {
				return array(
					'start' => $p,
					'end'   => $r,
				);
			}
		}
		$p = $this->parse_rental_date( $item->get_meta( self::META_PICKUP_DATE, true ) );
		$r = $this->parse_rental_date( $item->get_meta( self::META_RETURN_DATE, true ) );
		if ( ! $p || ! $r ) {
			return null;
		}
		$r_end = clone $r;
		$r_end->setTime( 23, 59, 59 );
		return array(
			'start' => $p,
			'end'   => $r_end,
		);
	}

	/**
	 * Inclusive calendar days between pickup and return (same day = 1).
	 *
	 * @param DateTime $pickup Pickup.
	 * @param DateTime $return Return.
	 * @return int
	 */
	private function count_inclusive_rental_days( DateTime $pickup, DateTime $return ) {
		if ( $return < $pickup ) {
			return 0;
		}
		// +1 so same calendar day counts as 1 rental day.
		return max( 1, (int) $pickup->diff( $return )->days + 1 );
	}

	/**
	 * Whether two [start,end] date ranges overlap (inclusive).
	 *
	 * @param DateTime $a_start A start.
	 * @param DateTime $a_end   A end.
	 * @param DateTime $b_start B start.
	 * @param DateTime $b_end   B end.
	 * @return bool
	 */
	private function date_ranges_overlap( DateTime $a_start, DateTime $a_end, DateTime $b_start, DateTime $b_end ) {
		return $a_start <= $b_end && $b_start <= $a_end;
	}

	/**
	 * All booked pickup–return ranges for inventory calendar (same statuses as overlap check).
	 *
	 * @param int $product_id Product ID.
	 * @return array<int, array{start: DateTime, end: DateTime}>
	 */
	private function get_booking_date_ranges_for_product( $product_id ) {
		global $wpdb;

		$product_id = (int) $product_id;
		$rows       = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT oi.order_id, oi.order_item_id
				FROM {$wpdb->prefix}woocommerce_order_items oi
				INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim
					ON oi.order_item_id = oim.order_item_id
					AND oim.meta_key = '_product_id'
					AND oim.meta_value = %d
				WHERE oi.order_item_type = 'line_item'",
				$product_id
			)
		);

		$statuses = apply_filters(
			'wcre_inventory_order_statuses',
			array( 'pending', 'processing', 'on-hold', 'completed' )
		);

		$ranges = array();
		if ( empty( $rows ) ) {
			return $ranges;
		}

		foreach ( $rows as $row ) {
			$order = wc_get_order( (int) $row->order_id );
			if ( ! $order instanceof WC_Order || ! $order->has_status( $statuses ) ) {
				continue;
			}

			$item = $order->get_item( (int) $row->order_item_id );
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			if ( (int) $item->get_product_id() !== $product_id ) {
				continue;
			}

			$win = $this->get_order_item_rental_window( $item );
			if ( ! $win ) {
				continue;
			}
			$ranges[] = array(
				'start' => $win['start'],
				'end'   => $win['end'],
			);
		}

		return $ranges;
	}

	/**
	 * Y-m-d dates that are fully booked (overlap count >= fleet size). Empty if inventory not capped.
	 *
	 * @param int $product_id  Product ID.
	 * @param int $days_ahead  Days from today to evaluate.
	 * @return string[]
	 */
	private function get_unavailable_dates_for_calendar( $product_id, $days_ahead = 365 ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return array();
		}
		$inventory = (int) $product->get_meta( '_car_inventory_count' );
		if ( $inventory <= 0 ) {
			return array();
		}

		$ranges = $this->get_booking_date_ranges_for_product( $product_id );
		$tz     = wp_timezone();
		$start  = new DateTime( 'today', $tz );
		$out    = array();

		for ( $i = 0; $i < $days_ahead; $i++ ) {
			$day = clone $start;
			if ( $i > 0 ) {
				$day->modify( '+' . $i . ' days' );
			}
			$n = 0;
			foreach ( $ranges as $range ) {
				if ( $day >= $range['start'] && $day <= $range['end'] ) {
					++$n;
				}
			}
			if ( $n >= $inventory ) {
				$out[] = $day->format( 'Y-m-d' );
			}
		}

		return $out;
	}

	private function count_overlapping_bookings( $product_id, DateTime $pickup, DateTime $return ) {
		$ranges = $this->get_booking_date_ranges_for_product( $product_id );

		$count = 0;
		foreach ( $ranges as $range ) {
			$p = $range['start'];
			$r = $range['end'];
			if ( $this->date_ranges_overlap( $pickup, $return, $p, $r ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Force quantity 1 for car rental (single booking per line).
	 *
	 * @param array      $args    Args.
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public function car_rental_quantity_args( $args, $product ) {
		if ( $product instanceof WC_Product && $product->get_type() === 'car_rental' ) {
			$args['min_value']   = 1;
			$args['max_value']   = 1;
			$args['input_value'] = 1;
		}
		return $args;
	}

	/**
	 * Validate booking fields and inventory.
	 *
	 * @param bool $passed     Passed.
	 * @param int  $product_id Product ID.
	 * @param int  $quantity   Qty.
	 * @return bool
	 */
	public function validate_booking_availability( $passed, $product_id, $quantity ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->get_type() !== 'car_rental' ) {
			return $passed;
		}

		$pickup_raw = isset( $_POST['wcre_pickup_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_pickup_datetime'] ) ) : '';
		$return_raw = isset( $_POST['wcre_return_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_return_datetime'] ) ) : '';

		if ( '' === $pickup_raw || '' === $return_raw ) {
			wc_add_notice( __( 'Please select pickup and return date & time.', 'wcre' ), 'error' );
			return false;
		}

		$pickup = $this->parse_rental_datetime( $pickup_raw );
		$return = $this->parse_rental_datetime( $return_raw );

		if ( ! $pickup || ! $return ) {
			wc_add_notice( __( 'Invalid rental times. Please use the picker.', 'wcre' ), 'error' );
			return false;
		}

		if ( $return <= $pickup ) {
			wc_add_notice( __( 'Return must be after pickup.', 'wcre' ), 'error' );
			return false;
		}

		$allowed_names = array_column( $this->get_locations_config( $product ), 'name' );
		$pick_loc        = isset( $_POST['wcre_pickup_location'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_pickup_location'] ) ) : '';
		$ret_loc         = isset( $_POST['wcre_return_location'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_return_location'] ) ) : '';

		if ( ! in_array( $pick_loc, $allowed_names, true ) || ! in_array( $ret_loc, $allowed_names, true ) ) {
			wc_add_notice( __( 'Selected locations are not available for this vehicle.', 'wcre' ), 'error' );
			return false;
		}

		$inventory = (int) $product->get_meta( '_car_inventory_count' );
		if ( $inventory > 0 ) {
			$overlaps = $this->count_overlapping_bookings( $product_id, $pickup, $return );
			if ( $overlaps >= $inventory ) {
				wc_add_notice( __( 'No vehicles are available for the selected period. Please choose different times.', 'wcre' ), 'error' );
				return false;
			}
		}

		$calc = $this->calculate_rental_pricing_from_post( $product );
		if ( is_wp_error( $calc ) ) {
			wc_add_notice( $calc->get_error_message(), 'error' );
			return false;
		}

		return $passed;
	}

	/**
	 * Server-side price from POST (authoritative).
	 *
	 * @param WC_Product $product Product.
	 * @return array|WP_Error
	 */
	private function calculate_rental_pricing_from_post( $product ) {
		$pickup_raw = isset( $_POST['wcre_pickup_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_pickup_datetime'] ) ) : '';
		$return_raw = isset( $_POST['wcre_return_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_return_datetime'] ) ) : '';
		$pickup     = $this->parse_rental_datetime( $pickup_raw );
		$return     = $this->parse_rental_datetime( $return_raw );
		if ( ! $pickup || ! $return || $return <= $pickup ) {
			return new WP_Error( 'wcre_dates', __( 'Invalid rental period.', 'wcre' ) );
		}

		$days = $this->count_rental_days_from_datetimes( $pickup, $return );
		if ( $days < 1 ) {
			return new WP_Error( 'wcre_days', __( 'Rental must be at least one day.', 'wcre' ) );
		}

		$base = (float) $product->get_meta( '_car_base_daily_price' );
		if ( $base <= 0 ) {
			$base = (float) $product->get_price( 'edit' );
		}

		$pick_name = isset( $_POST['wcre_pickup_location'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_pickup_location'] ) ) : '';
		$ret_name  = isset( $_POST['wcre_return_location'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_return_location'] ) ) : '';
		$pick_row  = $this->get_location_row_by_name( $product, $pick_name );
		$ret_row   = $this->get_location_row_by_name( $product, $ret_name );
		if ( ! $pick_row || ! $ret_row ) {
			return new WP_Error( 'wcre_loc', __( 'Invalid locations.', 'wcre' ) );
		}

		$loc_fee = (float) $pick_row['pickup_fee'] + (float) $ret_row['return_fee'];

		$addons_cfg = $this->get_addons_config( $product );
		$addons_sum = 0;
		$addons_out = array();
		if ( isset( $_POST['wcre_addon_qty'] ) && is_array( $_POST['wcre_addon_qty'] ) ) {
			$qtys = wp_unslash( $_POST['wcre_addon_qty'] );
			foreach ( $addons_cfg as $a ) {
				$q = isset( $qtys[ $a['id'] ] ) ? max( 0, (int) $qtys[ $a['id'] ] ) : 0;
				if ( $q < 1 ) {
					continue;
				}
				$line = $a['per_day'] ? (float) $a['price'] * $days * $q : (float) $a['price'] * $q;
				$addons_sum += $line;
				$addons_out[] = array(
					'id'    => $a['id'],
					'title' => $a['title'],
					'qty'   => $q,
					'line'  => $line,
				);
			}
		}

		$ins_cfg   = $this->get_insurance_config( $product );
		$ins_id    = isset( $_POST['wcre_insurance_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_insurance_id'] ) ) : '';
		$ins_line  = 0;
		$ins_title = '';
		foreach ( $ins_cfg as $ins ) {
			if ( $ins['id'] === $ins_id ) {
				$ins_line  = (float) $ins['price_per_day'] * $days;
				$ins_title = $ins['title'];
				break;
			}
		}
		if ( ! empty( $ins_cfg ) && '' === $ins_id ) {
			return new WP_Error( 'wcre_ins', __( 'Please select an insurance option.', 'wcre' ) );
		}
		if ( ! empty( $ins_cfg ) && $ins_id && '' === $ins_title ) {
			return new WP_Error( 'wcre_ins', __( 'Invalid insurance selection.', 'wcre' ) );
		}

		$dep = $this->get_deposit_config( $product );
		$dep_amt = (float) $dep['price'];

		$subtotal = ( $base * $days ) + $loc_fee + $addons_sum + $ins_line + $dep_amt;

		return array(
			'pickup_raw'       => $pickup_raw,
			'return_raw'       => $return_raw,
			'pickup_date'      => $pickup->format( 'Y-m-d' ),
			'return_date'      => $return->format( 'Y-m-d' ),
			'days'             => $days,
			'base'             => $base,
			'base_total'       => $base * $days,
			'location_fee'     => $loc_fee,
			'addons'           => $addons_out,
			'addons_total'     => $addons_sum,
			'insurance_id'     => $ins_id,
			'insurance_title'  => $ins_title,
			'insurance_total'  => $ins_line,
			'deposit'          => $dep_amt,
			'total'            => round( $subtotal, wc_get_price_decimals() ),
		);
	}

	/**
	 * Store booking data and computed line price on cart item.
	 *
	 * @param array $cart_item_data Cart item data.
	 * @param int   $product_id     Product ID.
	 * @return array
	 */
	public function add_booking_data_to_cart( $cart_item_data, $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->get_type() !== 'car_rental' ) {
			return $cart_item_data;
		}

		$calc = $this->calculate_rental_pricing_from_post( $product );
		if ( is_wp_error( $calc ) ) {
			return $cart_item_data;
		}

		$cart_item_data['wcre_pickup_datetime']   = $calc['pickup_raw'];
		$cart_item_data['wcre_return_datetime']   = $calc['return_raw'];
		$cart_item_data['wcre_pickup_date']       = $calc['pickup_date'];
		$cart_item_data['wcre_return_date']       = $calc['return_date'];
		$cart_item_data['wcre_pickup_location']   = isset( $_POST['wcre_pickup_location'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_pickup_location'] ) ) : '';
		$cart_item_data['wcre_return_location']  = isset( $_POST['wcre_return_location'] ) ? sanitize_text_field( wp_unslash( $_POST['wcre_return_location'] ) ) : '';
		$cart_item_data['wcre_rental_days']      = $calc['days'];
		$cart_item_data['wcre_pricing']          = $calc;
		$cart_item_data['wcre_total_price']      = $calc['total'];
		$cart_item_data['wcre_booking_key']      = md5( wp_json_encode( $calc ) . wp_rand() );

		return $cart_item_data;
	}

	/**
	 * Apply computed rental price to the cart item product object.
	 *
	 * @param array $cart_item Cart item.
	 * @param string $cart_key Cart key.
	 * @return array
	 */
	public function apply_rental_price_to_cart_item( $cart_item, $cart_key ) {
		if ( empty( $cart_item['wcre_total_price'] ) || ! isset( $cart_item['data'] ) || ! is_object( $cart_item['data'] ) ) {
			return $cart_item;
		}
		$cart_item['data']->set_price( (float) $cart_item['wcre_total_price'] );
		return $cart_item;
	}

	/**
	 * Restore rental price when cart loads from session.
	 *
	 * @param array  $cart_item Session cart item.
	 * @param array  $values    Values.
	 * @param string $key       Key.
	 * @return array
	 */
	public function restore_rental_price_from_session( $cart_item, $values, $key ) {
		if ( empty( $values['wcre_total_price'] ) ) {
			return $cart_item;
		}
		$cart_item['wcre_pickup_datetime']  = $values['wcre_pickup_datetime'] ?? '';
		$cart_item['wcre_return_datetime']  = $values['wcre_return_datetime'] ?? '';
		$cart_item['wcre_pickup_date']      = $values['wcre_pickup_date'] ?? '';
		$cart_item['wcre_return_date']      = $values['wcre_return_date'] ?? '';
		$cart_item['wcre_pickup_location'] = $values['wcre_pickup_location'] ?? '';
		$cart_item['wcre_return_location']  = $values['wcre_return_location'] ?? '';
		$cart_item['wcre_total_price']      = $values['wcre_total_price'];
		$cart_item['wcre_rental_days']      = $values['wcre_rental_days'] ?? null;
		$cart_item['wcre_pricing']          = $values['wcre_pricing'] ?? array();
		if ( isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) ) {
			$cart_item['data']->set_price( (float) $values['wcre_total_price'] );
		}
		return $cart_item;
	}

	/**
	 * Show dates in Cart / Checkout
	 *
	 * @param array $item_data Item data rows.
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public function display_cart_booking_data( $item_data, $cart_item ) {
		if ( empty( $cart_item['wcre_pickup_date'] ) ) {
			return $item_data;
		}
		$pu = $cart_item['wcre_pickup_datetime'] ?? $cart_item['wcre_pickup_date'];
		$rt = $cart_item['wcre_return_datetime'] ?? $cart_item['wcre_return_date'];
		$item_data[] = array(
			'key'   => __( 'Rental period', 'wcre' ),
			'value' => $pu . ' → ' . $rt,
		);
		$item_data[] = array(
			'key'   => __( 'Route', 'wcre' ),
			'value' => $cart_item['wcre_pickup_location'] . ' → ' . $cart_item['wcre_return_location'],
		);
		if ( ! empty( $cart_item['wcre_rental_days'] ) ) {
			$item_data[] = array(
				'key'   => __( 'Billable days', 'wcre' ),
				'value' => (string) (int) $cart_item['wcre_rental_days'],
			);
		}
		if ( ! empty( $cart_item['wcre_pricing'] ) && is_array( $cart_item['wcre_pricing'] ) ) {
			$p = $cart_item['wcre_pricing'];
			if ( ! empty( $p['location_fee'] ) ) {
				$item_data[] = array(
					'key'   => __( 'Location fees', 'wcre' ),
					'value' => wp_strip_all_tags( wc_price( $p['location_fee'] ) ),
				);
			}
			if ( ! empty( $p['addons'] ) ) {
				foreach ( $p['addons'] as $a ) {
					$item_data[] = array(
						'key'   => $a['title'],
						'value' => sprintf(
							/* translators: 1: qty, 2: line price */
							__( '×%1$d — %2$s', 'wcre' ),
							(int) $a['qty'],
							wp_strip_all_tags( wc_price( $a['line'] ) )
						),
					);
				}
			}
			if ( ! empty( $p['insurance_title'] ) ) {
				$item_data[] = array(
					'key'   => __( 'Insurance', 'wcre' ),
					'value' => $p['insurance_title'] . ' — ' . wp_strip_all_tags( wc_price( $p['insurance_total'] ) ),
				);
			}
			if ( ! empty( $p['deposit'] ) ) {
				$item_data[] = array(
					'key'   => __( 'Deposit', 'wcre' ),
					'value' => wp_strip_all_tags( wc_price( $p['deposit'] ) ),
				);
			}
		}
		return $item_data;
	}

	/**
	 * Persist booking meta on the order line item (WC 3+).
	 *
	 * @param WC_Order_Item_Product $item         Order item.
	 * @param string                 $cart_key     Cart key.
	 * @param array                  $values       Cart values.
	 * @param WC_Order               $order        Order.
	 */
	public function add_booking_meta_to_order_item( $item, $cart_key, $values, $order ) {
		if ( empty( $values['wcre_pickup_date'] ) ) {
			return;
		}
		if ( ! empty( $values['wcre_pickup_datetime'] ) ) {
			$item->add_meta_data( self::META_PICKUP_DATETIME, $values['wcre_pickup_datetime'], true );
		}
		if ( ! empty( $values['wcre_return_datetime'] ) ) {
			$item->add_meta_data( self::META_RETURN_DATETIME, $values['wcre_return_datetime'], true );
		}
		$item->add_meta_data( self::META_PICKUP_DATE, $values['wcre_pickup_date'], true );
		$item->add_meta_data( self::META_RETURN_DATE, $values['wcre_return_date'], true );
		$item->add_meta_data( self::META_PICKUP_LOCATION, $values['wcre_pickup_location'], true );
		$item->add_meta_data( self::META_RETURN_LOCATION, $values['wcre_return_location'], true );
		if ( ! empty( $values['wcre_rental_days'] ) ) {
			$item->add_meta_data( __( 'Rental days', 'wcre' ), (string) (int) $values['wcre_rental_days'], true );
		}
		if ( ! empty( $values['wcre_pricing'] ) && is_array( $values['wcre_pricing'] ) ) {
			$item->add_meta_data( '_wcre_pricing_json', wp_json_encode( $values['wcre_pricing'] ), true );
		}
	}
}

if ( ! class_exists( 'WC_Product_Car_Rental' ) ) {
	class WC_Product_Car_Rental extends WC_Product {

		/**
		 * @return string
		 */
		public function get_type() {
			return 'car_rental';
		}

		/**
		 * Use rental base price when core price meta is empty (sync issues).
		 *
		 * @param string $context View or edit context.
		 * @return string
		 */
		public function get_price( $context = 'view' ) {
			$price = parent::get_price( $context );
			if ( 'view' === $context && ( '' === (string) $price || null === $price ) ) {
				$daily = $this->get_meta( '_car_base_daily_price', true );
				if ( '' !== (string) $daily && is_numeric( $daily ) ) {
					return wc_format_decimal( $daily );
				}
			}
			return $price;
		}
	}
}

new WCRE_Car_Rental();
