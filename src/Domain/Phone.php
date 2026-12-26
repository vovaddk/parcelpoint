<?php
/**
 * Ukrainian phone numbers.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * Brings a phone number to the form the carrier takes.
 */
final class Phone {

	/**
	 * The number as 380XXXXXXXXX, or null when it is not a Ukrainian one.
	 *
	 * @param string $input What the customer typed.
	 */
	public static function normalize( string $input ): ?string {
		$digits = (string) preg_replace( '/\D+/', '', $input );

		// People write 067…, 8067…, 38067…, +38 (067)… and 0038067….
		return 1 === preg_match( '/^(?:(?:00)?38|8)?(0[3-9]\d{8})$/', $digits, $match ) ? '38' . $match[1] : null;
	}
}
