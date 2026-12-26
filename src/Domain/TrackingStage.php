<?php
/**
 * Where a parcel is, in terms every carrier shares.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * Stages of a delivery. The codes of a carrier are translated into these.
 */
enum TrackingStage: string {

	case Registered = 'registered';
	case InTransit  = 'in_transit';
	case Arrived    = 'arrived';
	case Delivered  = 'delivered';
	case Refused    = 'refused';
	case Removed    = 'removed';
	case Lost       = 'lost';
	case Unknown    = 'unknown';

	/**
	 * Whether nothing more will happen, so there is no need to ask again.
	 */
	public function is_final(): bool {
		return in_array( $this, array( self::Delivered, self::Refused, self::Removed, self::Lost ), true );
	}
}
