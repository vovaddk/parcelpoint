<?php
/**
 * A shipping label.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

/**
 * A label that exists at the carrier.
 */
final class Label {

	/**
	 * Constructor.
	 *
	 * @param string     $ref      Identifier of the carrier.
	 * @param string     $number   Tracking number.
	 * @param float|null $cost     Price of the delivery, when known.
	 * @param string     $delivery Expected delivery date as the carrier writes it, or an empty string.
	 */
	public function __construct(
		public readonly string $ref,
		public readonly string $number,
		public readonly ?float $cost = null,
		public readonly string $delivery = '',
	) {}
}
