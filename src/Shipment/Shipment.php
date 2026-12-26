<?php
/**
 * A shipment.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Shipment;

use Parcelpoint\Carrier\Label;
use Parcelpoint\Domain\TrackingStage;

/**
 * Row of the shipments table: the label of one order.
 */
final class Shipment {

	/**
	 * Constructor.
	 *
	 * @param int                $order_id    Order.
	 * @param State              $state       State.
	 * @param string             $reference   Our reference at the carrier.
	 * @param int                $attempt     Grows when a label is made after the last one was deleted.
	 * @param string             $token       Token of the request that may record its result.
	 * @param int                $doubtful_since Time of the first request with this reference that got no clear answer, or 0.
	 * @param int                $claimed_at  Time of the last claim, renewed when the decisive request leaves.
	 * @param int                $requested_at Time of the last decisive request, or 0.
	 * @param Label|null         $label       Label.
	 * @param TrackingStage|null $stage       Stage of the delivery.
	 * @param string             $status_code Status code of the carrier.
	 * @param string             $status_text Status text of the carrier.
	 * @param string             $applied_code Status code the order has been told about.
	 * @param string             $error       Last error.
	 */
	public function __construct(
		public readonly int $order_id,
		public readonly State $state,
		public readonly string $reference,
		public readonly int $attempt,
		public readonly string $token,
		public readonly int $doubtful_since,
		public readonly int $claimed_at,
		public readonly int $requested_at,
		public readonly ?Label $label,
		public readonly ?TrackingStage $stage,
		public readonly string $status_code,
		public readonly string $status_text,
		public readonly string $applied_code,
		public readonly string $error,
	) {}

	/**
	 * Tells whether somebody acts on what they saw. Every request changes the token.
	 */
	public function version(): string {
		return $this->state->value . ':' . $this->token;
	}
}
