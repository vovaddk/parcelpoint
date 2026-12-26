<?php
/**
 * A place where parcels are collected.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * A branch or a parcel locker with its limits.
 */
final class Point {

	/**
	 * Constructor.
	 *
	 * @param string                     $ref        Identifier of the carrier.
	 * @param string                     $city_ref   City identifier of the carrier.
	 * @param PointKind                  $kind       Kind.
	 * @param int                        $number     Number the customer knows it by.
	 * @param string                     $name       Name with the address.
	 * @param bool                       $is_open    Whether new parcels can be sent there.
	 * @param float                      $max_weight Limit in kilograms, 0 when the carrier states none.
	 * @param array{float, float, float} $max_sides  Limits in centimetres in any order, 0 when the carrier states none.
	 */
	public function __construct(
		public readonly string $ref,
		public readonly string $city_ref,
		public readonly PointKind $kind,
		public readonly int $number,
		public readonly string $name,
		public readonly bool $is_open,
		public readonly float $max_weight,
		public readonly array $max_sides,
	) {}

	/**
	 * Why the point does not take the parcel, or null when it does.
	 *
	 * @param Parcel $parcel Parcel.
	 */
	public function refusal( Parcel $parcel ): ?Refusal {
		if ( ! $this->is_open ) {
			return Refusal::Closed;
		}

		if ( $this->max_weight > 0 && $parcel->weight > $this->max_weight ) {
			return Refusal::Weight;
		}

		$limits = $this->max_sides;
		rsort( $limits );

		// With one limit missing the others cannot be matched to the sides, so only complete ones count.
		if ( $limits[2] > 0 ) {
			foreach ( $parcel->sides as $index => $side ) {
				if ( $side > $limits[ $index ] ) {
					return Refusal::Size;
				}
			}
		}

		return null;
	}
}
