<?php
/**
 * What the customer has chosen.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

/**
 * City and point of the current customer, kept in the WooCommerce session.
 */
final class Choice {

	private const KEY = 'parcelpoint_choice';

	/**
	 * Constructor.
	 *
	 * @param string $city  City identifier or an empty string.
	 * @param string $point Point identifier or an empty string.
	 */
	public function __construct( public readonly string $city = '', public readonly string $point = '' ) {}

	/**
	 * The choice of the current customer.
	 */
	public static function current(): self {
		$stored = WC()->session instanceof \WC_Session ? WC()->session->get( self::KEY ) : null;

		return is_array( $stored ) ? new self( (string) ( $stored['city'] ?? '' ), (string) ( $stored['point'] ?? '' ) ) : new self();
	}

	/**
	 * Remembers the choice.
	 */
	public function save(): void {
		if ( WC()->session instanceof \WC_Session ) {
			WC()->session->set(
				self::KEY,
				array(
					'city'  => $this->city,
					'point' => $this->point,
				)
			);
		}
	}
}
