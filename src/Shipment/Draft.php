<?php
/**
 * What a label is made from.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Shipment;

use Parcelpoint\Domain\Parcel;

/**
 * The part of a label that the shop manager may change. Everything else comes from the order and the settings.
 */
final class Draft {

	/**
	 * Constructor.
	 *
	 * @param string $point_ref      Point of the customer.
	 * @param Parcel $parcel         Parcel.
	 * @param int    $declared_value Declared value in hryvnias.
	 */
	public function __construct( public readonly string $point_ref, public readonly Parcel $parcel, public readonly int $declared_value ) {}
}
