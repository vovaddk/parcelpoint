<?php
/**
 * Estimates the box for a list of items.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * Puts everything into one box by piling the items on their largest side.
 *
 * This is an estimate, not a packing algorithm. It never comes out smaller than an item, and it can come out larger
 * than what a person would pack.
 */
final class Packer {

	/**
	 * Constructor.
	 *
	 * @param float  $default_weight Weight in kilograms of one piece without a weight.
	 * @param Parcel $default_box    Box for items without dimensions.
	 */
	public function __construct( private readonly float $default_weight, private readonly Parcel $default_box ) {}

	/**
	 * The box for the items.
	 *
	 * @param iterable<Item> $items Items.
	 */
	public function pack( iterable $items ): Parcel {
		$weight = 0.0;
		$sides  = array( 0.0, 0.0, 0.0 );
		$loose  = false;

		foreach ( $items as $item ) {
			if ( $item->quantity < 1 ) {
				continue;
			}

			$weight += $item->quantity * ( $item->weight > 0 ? $item->weight : $this->default_weight );

			if ( ! ( $item->length > 0 && $item->width > 0 && $item->height > 0 ) ) {
				$loose = true;
				continue;
			}

			$own = array( (float) $item->length, (float) $item->width, (float) $item->height );
			rsort( $own );

			$sides[0]  = max( $sides[0], $own[0] );
			$sides[1]  = max( $sides[1], $own[1] );
			$sides[2] += $item->quantity * $own[2];
		}

		// Items without dimensions share one default box, however many there are.
		if ( $loose || 0.0 === $sides[0] ) {
			$box       = $this->default_box->sides;
			$sides[0]  = max( $sides[0], $box[0] );
			$sides[1]  = max( $sides[1], $box[1] );
			$sides[2] += $box[2];
		}

		return new Parcel( max( Parcel::MIN_WEIGHT, $weight ), ...$sides );
	}
}
