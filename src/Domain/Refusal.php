<?php
/**
 * Why a point does not take a parcel.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * Reasons to refuse.
 */
enum Refusal: string {

	case Closed = 'closed';
	case Weight = 'weight';
	case Size   = 'size';
}
