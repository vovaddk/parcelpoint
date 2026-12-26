<?php
/**
 * Removes secrets and personal data from text of the carrier.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * The carrier and the HTTP library repeat parts of a request in their error messages: phone numbers, and the address
 * of a label with the API key in it.
 */
final class Scrubber {

	private const MAX_LENGTH = 300;

	/**
	 * Text that is safe to log and to show.
	 *
	 * @param string $text   Message.
	 * @param string $secret API key, may be empty.
	 */
	public static function clean( string $text, string $secret = '' ): string {
		if ( '' !== $secret ) {
			$text = str_ireplace( array( $secret, rawurlencode( $secret ) ), '[key]', $text );
		}

		$text = (string) preg_replace( '~(apiKey["\'/=:\s]+)[^\s/"\'&,}]+~i', '$1[key]', $text );
		$text = (string) preg_replace( '/\+?\d(?:[\s()\-]*\d){8,}/', '[number]', $text );
		$text = (string) preg_replace( '/[^\s@]+@[^\s@]+\.[^\s@]+/', '[email]', $text );

		return mb_substr( trim( $text ), 0, self::MAX_LENGTH, 'UTF-8' );
	}
}
