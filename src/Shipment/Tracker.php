<?php
/**
 * Follows the parcels.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Shipment;

use Parcelpoint\Carrier\Carrier;
use Parcelpoint\Carrier\CarrierException;
use Parcelpoint\Carrier\Rejected;
use Parcelpoint\Carrier\TrackingStatus;
use Parcelpoint\Domain\TrackingStage;
use Parcelpoint\Logger;
use Parcelpoint\Settings;

/**
 * Asks the carrier where the parcels are and updates the orders.
 */
final class Tracker {

	private const PER_REQUEST     = 100;
	private const SECONDS_PER_RUN = 20;
	private const MAX_REFUSALS    = 10;

	/**
	 * Labels older than this are not followed any more.
	 */
	private const MAX_AGE = 60 * DAY_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param Carrier   $carrier   Carrier.
	 * @param Shipments $shipments Shipments.
	 * @param Settings  $settings  Settings.
	 * @param Logger    $logger    Logger.
	 */
	public function __construct( private readonly Carrier $carrier, private readonly Shipments $shipments, private readonly Settings $settings, private readonly Logger $logger ) {}

	/**
	 * Updates all parcels that are on their way, or as many as fit into a run. The rest is first in line next time.
	 */
	public function run(): void {
		$started = time();

		while ( $this->carrier->is_configured() && time() - $started < self::SECONDS_PER_RUN ) {
			$batch = array_values(
				array_filter(
					$this->shipments->to_track( self::PER_REQUEST, $started - self::MAX_AGE, $started ),
					static fn( Shipment $shipment ): bool => null !== $shipment->label
				)
			);

			// Marked first: if one parcel breaks the run, the next run starts with others.
			$this->shipments->touch( $batch );

			try {
				$this->update( $batch );
			} catch ( CarrierException ) {
				// The client has logged it, and the next run comes in half an hour.
				return;
			}

			if ( count( $batch ) < self::PER_REQUEST ) {
				return;
			}
		}
	}

	/**
	 * Asks about some shipments and applies the answers. When the carrier refuses a request, one bad number may be the
	 * reason, so the halves are tried on their own.
	 *
	 * @param list<Shipment> $batch Shipments with a label.
	 *
	 * @throws Rejected When the carrier refuses everything.
	 */
	private function update( array $batch ): void {
		$queue    = array() === $batch ? array() : array( $batch );
		$refusals = 0;

		while ( array() !== $queue ) {
			$part = array_shift( $queue );

			try {
				$statuses = $this->carrier->track( array_map( static fn( Shipment $shipment ): string => $shipment->label->number ?? '', $part ) );
			} catch ( Rejected $error ) {
				// A single number is the reason itself. Halving a full batch takes seven steps, so many more refusals of
				// several numbers in a row have another reason.
				if ( count( $part ) > 1 ) {
					if ( ++$refusals > self::MAX_REFUSALS ) {
						throw $error;
					}

					array_unshift( $queue, ...array_chunk( $part, max( 1, intdiv( count( $part ) + 1, 2 ) ) ) );
				}

				continue;
			}

			$refusals = 0;

			foreach ( $part as $shipment ) {
				$status = $statuses[ $shipment->label->number ?? '' ] ?? null;

				if ( null !== $status ) {
					$this->react( $shipment, $status );
				}
			}
		}
	}

	/**
	 * Records a status and tells the order, also when an earlier run died between the two.
	 *
	 * @param Shipment       $shipment Shipment.
	 * @param TrackingStatus $status   Status.
	 */
	private function react( Shipment $shipment, TrackingStatus $status ): void {
		$is_unfinished = $shipment->status_code === $status->code && $shipment->applied_code !== $status->code;

		if ( ! $this->shipments->tracked( $shipment, $status ) && ! $is_unfinished ) {
			return;
		}

		try {
			$this->apply( $shipment, $status );
		} catch ( \Throwable $error ) {
			// Something else that listens to orders broke. The other parcels go on, and this status is not told twice.
			$this->logger->warning( sprintf( 'Order %d: %s while a tracking status was applied.', $shipment->order_id, $error::class ) );
		}

		$this->shipments->applied( $shipment, $status->code );
	}

	/**
	 * Tells the order about a new status.
	 *
	 * @param Shipment       $shipment Shipment.
	 * @param TrackingStatus $status   Status.
	 */
	private function apply( Shipment $shipment, TrackingStatus $status ): void {
		$order  = wc_get_order( $shipment->order_id );
		$number = $shipment->label->number ?? '';

		// A label that was only printed so far is not news.
		if ( ! $order instanceof \WC_Order || TrackingStage::Registered === $status->stage ) {
			return;
		}

		/* translators: 1: carrier, 2: tracking number, 3: status text of the carrier. */
		$note   = sprintf( __( '%1$s, parcel %2$s: %3$s', 'parcelpoint' ), $this->carrier->name(), $number, '' === $status->text ? $status->code : $status->text );
		$target = match ( $status->stage ) {
			TrackingStage::Delivered                    => $this->settings->delivered_status(),
			TrackingStage::Refused, TrackingStage::Lost => $this->settings->refused_status(),
			default                                     => '',
		};

		// Only an order that is waiting for its parcel moves on. A cancelled, refunded or already completed one was decided by a person.
		if ( '' !== $target && $order->has_status( array( 'processing', 'on-hold' ) ) && ! $order->has_status( $target ) ) {
			$order->update_status( $target, $note . ' ' );

			return;
		}

		$order->add_order_note( $note );
	}
}
