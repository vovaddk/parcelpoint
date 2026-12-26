<?php
/**
 * Size and weight of a parcel.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * One box: weight in kilograms, sides in centimetres.
 */
final class Parcel {

	/**
	 * The carrier does not accept less.
	 */
	public const MIN_WEIGHT = 0.1;

	/**
	 * Weight in kilograms.
	 *
	 * @var float
	 */
	public readonly float $weight;

	/**
	 * Sides in centimetres, the longest first.
	 *
	 * @var array{float, float, float}
	 */
	public readonly array $sides;

	/**
	 * Constructor. The box may be turned, so the order of the sides does not matter.
	 *
	 * @param float $weight Weight in kilograms.
	 * @param float $length A side in centimetres.
	 * @param float $width  A side in centimetres.
	 * @param float $height A side in centimetres.
	 *
	 * @throws \InvalidArgumentException When a value is not a positive number.
	 */
	public function __construct( float $weight, float $length, float $width, float $height ) {
		foreach ( array( $weight, $length, $width, $height ) as $value ) {
			if ( ! is_finite( $value ) || $value <= 0 ) {
				throw new \InvalidArgumentException( 'A parcel needs a positive weight and positive sides.' );
			}
		}

		$sides = array( $length, $width, $height );
		rsort( $sides );

		$this->weight = max( self::MIN_WEIGHT, round( $weight, 3 ) );
		$this->sides  = array( round( $sides[0], 1 ), round( $sides[1], 1 ), round( $sides[2], 1 ) );
	}

	/**
	 * Volume in cubic metres.
	 */
	public function volume(): float {
		return $this->sides[0] * $this->sides[1] * $this->sides[2] / 1_000_000;
	}
}
