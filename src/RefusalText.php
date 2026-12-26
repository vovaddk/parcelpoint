<?php
/**
 * Texts for refusals.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

use Parcelpoint\Domain\Refusal;

/**
 * Explains to people why a point does not take a parcel.
 */
final class RefusalText {

	/**
	 * Translated sentence.
	 *
	 * @param Refusal $refusal Reason.
	 */
	public static function of( Refusal $refusal ): string {
		return match ( $refusal ) {
			Refusal::Closed => __( 'This point is closed. Please choose another one.', 'parcelpoint' ),
			Refusal::Weight => __( 'The parcel is too heavy for this point. Please choose another one.', 'parcelpoint' ),
			Refusal::Size   => __( 'The parcel is too big for this point. Please choose another one.', 'parcelpoint' ),
		};
	}
}
