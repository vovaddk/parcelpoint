<?php
/**
 * What a delivery would cost.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

use Parcelpoint\Domain\Parcel;

/**
 * Question about a price.
 */
final class QuoteRequest {

	/**
	 * Constructor.
	 *
	 * @param string $from_city      City of the shop.
	 * @param string $to_city        City of the customer.
	 * @param Parcel $parcel         Parcel.
	 * @param int    $declared_value Declared value in hryvnias.
	 */
	public function __construct(
		public readonly string $from_city,
		public readonly string $to_city,
		public readonly Parcel $parcel,
		public readonly int $declared_value,
	) {}
}
