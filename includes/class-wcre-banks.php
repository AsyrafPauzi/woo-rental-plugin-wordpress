<?php
/**
 * Malaysian bank list for withdrawal forms (FPX / online banking coverage).
 *
 * @package WCRE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static list + validation helpers.
 */
class WCRE_Malaysia_Banks {

	/**
	 * Major Malaysian banks and popular digital/Islamic options.
	 *
	 * @return string[]
	 */
	public static function get_bank_names() {
		return array(
			'Maybank',
			'CIMB Bank',
			'Public Bank',
			'RHB Bank',
			'Hong Leong Bank',
			'AmBank',
			'Bank Islam Malaysia',
			'Bank Muamalat',
			'Bank Rakyat',
			'UOB Malaysia',
			'OCBC Bank',
			'HSBC Bank Malaysia',
			'Standard Chartered',
			'Affin Bank',
			'Alliance Bank',
			'Al Rajhi Bank',
			'Kuwait Finance House',
			'MBSB Bank',
			'Agrobank',
			'Bank Simpanan Nasional (BSN)',
			'Co-op Bank Pertama',
			'GXBank',
			'Boost Bank',
			'AEON Bank',
			'BigPay',
			'Touch n Go eWallet (DuitNow)',
			'Other',
		);
	}

	/**
	 * @param string $name Bank label.
	 * @return bool
	 */
	public static function is_valid_bank( $name ) {
		$name = sanitize_text_field( $name );
		return in_array( $name, self::get_bank_names(), true );
	}

	/**
	 * Output <select> options.
	 *
	 * @param string $selected Selected value.
	 * @return void
	 */
	public static function render_select_options( $selected = '' ) {
		foreach ( self::get_bank_names() as $bank ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $bank ),
				selected( $selected, $bank, false ),
				esc_html( $bank )
			);
		}
	}
}
