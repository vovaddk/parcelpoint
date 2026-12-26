<?php
/**
 * Kinds of delivery points.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * What the customer collects the parcel from.
 */
enum PointKind: string {

	case Branch = 'branch';
	case Locker = 'locker';
}
