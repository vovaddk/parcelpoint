<?php
/**
 * Something to be packed.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * An item of a cart or an order. Unknown measurements are null.
 */
final class Item {

	/**
	 * Constructor.
	 *
	 * @param int        $quantity Number of pieces.
	 * @param float|null $weight   Weight of one piece in kilograms.
	 * @param float|null $length   A side in centimetres.
	 * @param float|null $width    A side in centimetres.
	 * @param float|null $height   A side in centimetres.
	 */
	public function __construct(
		public readonly int $quantity,
		public readonly ?float $weight,
		public readonly ?float $length,
		public readonly ?float $width,
		public readonly ?float $height,
	) {}
}
