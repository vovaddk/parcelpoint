<?php
/**
 * Where a parcel is.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

use Parcelpoint\Domain\TrackingStage;

/**
 * Answer to a tracking request.
 */
final class TrackingStatus {

	/**
	 * Constructor.
	 *
	 * @param TrackingStage $stage Stage.
	 * @param string        $code  Code of the carrier.
	 * @param string        $text  Description by the carrier.
	 */
	public function __construct( public readonly TrackingStage $stage, public readonly string $code, public readonly string $text ) {}
}
