<?php
/**
 * Everything a label needs.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

use Parcelpoint\Domain\Parcel;
use Parcelpoint\Domain\Point;

/**
 * Order for a shipping label.
 */
final class LabelRequest {

	/**
	 * Constructor.
	 *
	 * @param string $reference      Our own reference. The label can be found by it when the answer got lost.
	 * @param Sender $sender         Sender.
	 * @param string $sender_phone   Phone of the sender.
	 * @param Point  $from           Point where the shop hands parcels in.
	 * @param Point  $to             Point of the customer.
	 * @param string $first_name     First name of the recipient.
	 * @param string $last_name      Last name of the recipient.
	 * @param string $phone          Phone of the recipient.
	 * @param Parcel $parcel         Parcel.
	 * @param int    $declared_value Declared value in hryvnias.
	 * @param string $description    What is inside.
	 * @param string $payment_method Cash or NonCash.
	 */
	public function __construct(
		public readonly string $reference,
		public readonly Sender $sender,
		public readonly string $sender_phone,
		public readonly Point $from,
		public readonly Point $to,
		public readonly string $first_name,
		public readonly string $last_name,
		public readonly string $phone,
		public readonly Parcel $parcel,
		public readonly int $declared_value,
		public readonly string $description,
		public readonly string $payment_method,
	) {}
}
