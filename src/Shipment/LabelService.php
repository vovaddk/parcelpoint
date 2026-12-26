<?php
/**
 * Creates, checks and deletes labels.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Shipment;

use Parcelpoint\Carrier\Carrier;
use Parcelpoint\Carrier\CarrierException;
use Parcelpoint\Carrier\Label;
use Parcelpoint\Carrier\LabelRequest;
use Parcelpoint\Carrier\Rejected;
use Parcelpoint\Carrier\Uncertain;
use Parcelpoint\Directory\Directory;
use Parcelpoint\Domain\Phone;
use Parcelpoint\Domain\Point;
use Parcelpoint\Domain\TrackingStage;
use Parcelpoint\OrderPoint;
use Parcelpoint\RefusalText;
use Parcelpoint\Scheduler;
use Parcelpoint\Settings;

/**
 * One order, at most one label.
 *
 * The carrier has no idempotency key, so the shop has to be careful on its own:
 *
 * 1. A row with a unique order ID is the right to send. Whoever does not get it does not send.
 * 2. Before the decisive request the row says "a label may exist from now on".
 * 3. Only a clear refusal takes that back. A timeout does not.
 * 4. While a label may exist, nothing new is requested before the carrier's list was searched for our reference.
 */
final class LabelService {

	/**
	 * Order statuses a parcel can be sent in.
	 */
	public const STATUSES = array( 'processing', 'on-hold', 'completed' );

	private const MAX_TRIES  = 5;
	private const MAX_CHECKS = 10;

	/**
	 * Constructor.
	 *
	 * @param Carrier   $carrier   Carrier.
	 * @param Directory $directory Directory.
	 * @param Shipments $shipments Shipments.
	 * @param Settings  $settings  Settings.
	 * @param Scheduler $scheduler Scheduler.
	 */
	public function __construct(
		private readonly Carrier $carrier,
		private readonly Directory $directory,
		private readonly Shipments $shipments,
		private readonly Settings $settings,
		private readonly Scheduler $scheduler,
	) {}

	/**
	 * The label the order suggests.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function draft( \WC_Order $order ): Draft {
		// Only hryvnias can be declared. For other currencies the manager has to say.
		$value = 'UAH' === $order->get_currency() ? OrderPoint::goods_value( $order ) : 0.0;

		return new Draft( OrderPoint::ref( $order ), $this->settings->packer()->pack( OrderPoint::items( $order ) ), max( 0, (int) round( $value ) ) );
	}

	/**
	 * Creates the label of an order. When there is one already, that one is returned.
	 *
	 * @param \WC_Order $order Order.
	 * @param Draft     $draft Label data.
	 *
	 * @throws LabelError When there is no label afterwards, or nobody knows.
	 */
	public function create( \WC_Order $order, Draft $draft ): Shipment {
		$existing = $this->shipments->find( $order->get_id() );

		if ( null !== $existing && State::Created === $existing->state ) {
			return $existing;
		}

		$build = $this->prepare( $order, $draft );
		$claim = $this->shipments->claim( $order->get_id() );

		if ( null === $claim ) {
			return $this->explain_lost_claim( $order );
		}

		$known = $claim->doubtful_since;

		try {
			if ( $known > 0 ) {
				$labels = $this->carrier->find_labels( $claim->reference, $known, $claim->requested_at );

				if ( array() !== $labels ) {
					$order->add_order_note( __( 'An earlier request had made this label after all. It has the point and the measurements of that request, so please compare them.', 'parcelpoint' ) );

					return $this->record( $order, $claim, $labels );
				}
			}

			$request   = $build( $claim->reference );
			$recipient = $this->carrier->register_recipient( $request );
		} catch ( CarrierException $error ) {
			// No label was requested yet, so whatever went wrong, there is no new one.
			$this->shipments->failed( $claim, $error->getMessage(), $known );
			throw new LabelError( $error->getMessage(), ! $error instanceof Rejected );
		}

		// Planned before the request: if this process dies, somebody still finds out what became of it.
		$this->scheduler->check_label( $order->get_id() );

		if ( ! $this->shipments->mark_doubtful( $claim ) ) {
			throw new LabelError( __( 'The label took too long to prepare. Please try again.', 'parcelpoint' ), true );
		}

		try {
			$label = $this->carrier->create_label( $request, $recipient );
		} catch ( Uncertain $error ) {
			$this->shipments->uncertain( $claim, $error->getMessage() );
			/* translators: %s: what went wrong. */
			throw new LabelError( sprintf( __( '%s The label may exist. The shop checks this in a few minutes and does not create a second one before.', 'parcelpoint' ), $error->getMessage() ) );
		} catch ( CarrierException $error ) {
			$this->shipments->failed( $claim, $error->getMessage(), $known );
			throw new LabelError( $error->getMessage(), ! $error instanceof Rejected );
		}

		return $this->record( $order, $claim, array( $label ) );
	}

	/**
	 * Finds out whether a label exists after a request without a clear answer.
	 *
	 * @param \WC_Order $order Order.
	 *
	 * @return Shipment|null The shipment afterwards.
	 */
	public function check( \WC_Order $order ): ?Shipment {
		$shipment = $this->shipments->find( $order->get_id() );

		if ( null === $shipment || ! in_array( $shipment->state, array( State::Sending, State::Uncertain ), true ) ) {
			return $shipment;
		}

		$is_fresh = $shipment->claimed_at > time() - Shipments::LEASE;

		if ( State::Sending === $shipment->state && $is_fresh ) {
			return $shipment;
		}

		if ( 0 === $shipment->doubtful_since ) {
			$this->shipments->interrupted( $shipment, __( 'The request was interrupted before it was sent. You can try again.', 'parcelpoint' ) );

			return $this->shipments->find( $order->get_id() );
		}

		try {
			$labels = $this->carrier->find_labels( $shipment->reference, $shipment->doubtful_since, $shipment->requested_at );
		} catch ( CarrierException $error ) {
			$this->shipments->uncertain( $shipment, $error->getMessage() );

			return $this->shipments->find( $order->get_id() );
		}

		if ( array() !== $labels ) {
			return $this->record( $order, $shipment, $labels );
		}

		// A label can show up in the list with a delay, so "not found" counts only after a while.
		if ( ! $is_fresh ) {
			$this->shipments->failed( $shipment, __( 'The carrier has no label for this order. You can create it again.', 'parcelpoint' ), $shipment->doubtful_since );
		}

		return $this->shipments->find( $order->get_id() );
	}

	/**
	 * Deletes the label at the carrier. After that the order can get a new one.
	 *
	 * @param \WC_Order   $order Order.
	 * @param string|null $seen  Version of the shipment the person was looking at.
	 *
	 * @throws LabelError When it was not deleted.
	 */
	public function delete( \WC_Order $order, ?string $seen = null ): void {
		$shipment = $this->shipments->find( $order->get_id() );

		if ( null !== $seen && $shipment?->version() !== $seen ) {
			throw new LabelError( __( 'This has changed in the meantime. Please look at it again.', 'parcelpoint' ) );
		}

		if ( null === $shipment || State::Created !== $shipment->state || null === $shipment->label ) {
			throw new LabelError( __( 'This order has no label.', 'parcelpoint' ) );
		}

		try {
			$this->carrier->delete_label( $shipment->label );
		} catch ( CarrierException $error ) {
			// Perhaps it is deleted, and only the answer to this or an earlier request got lost.
			if ( ! $this->is_gone( $shipment ) ) {
				throw new LabelError( $error->getMessage(), ! $error instanceof Rejected );
			}
		}

		if ( $this->shipments->deleted( $order->get_id(), $shipment->label->number ) ) {
			/* translators: 1: carrier, 2: tracking number. */
			$order->add_order_note( sprintf( __( '%1$s label %2$s deleted.', 'parcelpoint' ), $this->carrier->name(), $shipment->label->number ), 0, true );
		}
	}

	/**
	 * A person has looked into the business cabinet and says that there is no label. The way out when the carrier cannot
	 * be asked, or never gives a clear answer.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $seen  Version of the shipment the person was looking at. A label found since then must stay.
	 *
	 * @throws LabelError When there is nothing to forget.
	 */
	public function forget( \WC_Order $order, string $seen ): void {
		$shipment = $this->shipments->find( $order->get_id() );

		if ( null !== $shipment && $shipment->version() === $seen && $shipment->requested_at > time() - Shipments::LEASE ) {
			throw new LabelError( __( 'A new label can be missing in the cabinet for a few minutes. Please look there again later.', 'parcelpoint' ) );
		}

		if ( null === $shipment || $shipment->version() !== $seen || ! $this->shipments->forget( $shipment ) ) {
			throw new LabelError( __( 'This has changed in the meantime. Please look at it again.', 'parcelpoint' ) );
		}

		/* translators: 1: carrier, 2: tracking number or reference. */
		$order->add_order_note( sprintf( __( '%1$s label %2$s forgotten by the shop. It was not deleted at the carrier.', 'parcelpoint' ), $this->carrier->name(), $shipment->label->number ?? $shipment->reference ), 0, true );
	}

	/**
	 * Background job: creates a label with the suggested data. Reports to the order notes, because nobody is watching.
	 *
	 * @param int $order_id Order.
	 * @param int $attempt  Attempt from 1.
	 */
	public function create_in_background( int $order_id, int $attempt ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		try {
			$this->create( $order, $this->draft( $order ) );
		} catch ( LabelError $error ) {
			if ( $error->is_temporary && $attempt < self::MAX_TRIES ) {
				$this->scheduler->create_label( $order_id, $attempt + 1 );
				return;
			}

			/* translators: 1: carrier, 2: reason. */
			$order->add_order_note( sprintf( __( '%1$s label not created: %2$s', 'parcelpoint' ), $this->carrier->name(), $error->getMessage() ) );
		}
	}

	/**
	 * Background job: checks a doubtful label, and again later while the carrier does not answer.
	 *
	 * @param int $order_id Order.
	 * @param int $attempt  Attempt from 1.
	 */
	public function check_in_background( int $order_id, int $attempt ): void {
		$order    = wc_get_order( $order_id );
		$shipment = $order instanceof \WC_Order ? $this->check( $order ) : null;

		if ( null !== $shipment && $attempt < self::MAX_CHECKS && in_array( $shipment->state, array( State::Sending, State::Uncertain ), true ) ) {
			$this->scheduler->check_label( $order_id, $attempt + 1 );
		}
	}

	/**
	 * Checks everything that can be checked without the carrier. Returns a function that makes the request, once the
	 * reference is known.
	 *
	 * @param \WC_Order $order Order.
	 * @param Draft     $draft Label data.
	 *
	 * @return \Closure(string): LabelRequest
	 *
	 * @throws LabelError When something is missing.
	 */
	private function prepare( \WC_Order $order, Draft $draft ): \Closure {
		if ( ! $order->has_status( self::STATUSES ) ) {
			throw new LabelError( __( 'Labels can be created for orders that are processing, on hold or completed.', 'parcelpoint' ) );
		}

		$missing = $this->settings->missing();
		$sender  = $this->settings->sender();
		$phone   = $this->settings->sender_phone();
		$from    = $this->directory->point_by_ref( $this->settings->sender_point() );

		if ( array() !== $missing || null === $sender || null === $phone || null === $from ) {
			/* translators: %s: list of settings. */
			throw new LabelError( sprintf( __( 'Please complete the settings first: %s.', 'parcelpoint' ), implode( ', ', array() === $missing ? array( __( 'branch you ship from', 'parcelpoint' ) ) : $missing ) ) );
		}

		$to = $this->directory->point_by_ref( $draft->point_ref );

		if ( null === $to ) {
			throw new LabelError( __( 'Please choose a branch or a parcel locker for this order.', 'parcelpoint' ) );
		}

		$refusal = $to->refusal( $draft->parcel );

		if ( null !== $refusal ) {
			throw new LabelError( RefusalText::of( $refusal ) );
		}

		$recipient_phone = Phone::normalize( OrderPoint::phone( $order ) );
		$first_name      = trim( '' !== $order->get_shipping_first_name() ? $order->get_shipping_first_name() : $order->get_billing_first_name() );
		$last_name       = trim( '' !== $order->get_shipping_last_name() ? $order->get_shipping_last_name() : $order->get_billing_last_name() );

		if ( null === $recipient_phone ) {
			throw new LabelError( __( 'The order needs a Ukrainian phone number of the recipient.', 'parcelpoint' ) );
		}

		if ( '' === $first_name || '' === $last_name ) {
			throw new LabelError( __( 'The order needs the first and last name of the recipient.', 'parcelpoint' ) );
		}

		if ( $draft->declared_value < 1 ) {
			throw new LabelError( __( 'Please enter the declared value in hryvnias.', 'parcelpoint' ) );
		}

		return fn( string $reference ): LabelRequest => new LabelRequest(
			$reference,
			$sender,
			$phone,
			$from,
			$to,
			$first_name,
			$last_name,
			$recipient_phone,
			$draft->parcel,
			$draft->declared_value,
			$this->settings->description(),
			$this->settings->payment_method()
		);
	}

	/**
	 * Whether a label certainly does not exist any more: the carrier has it neither in the list nor in its tracking.
	 * One of them alone could also mean that the API key belongs to another account now.
	 *
	 * @param Shipment $shipment Shipment with a label.
	 */
	private function is_gone( Shipment $shipment ): bool {
		$number = $shipment->label->number ?? '';

		// A new label may be missing in the list for a while.
		if ( $shipment->requested_at > time() - Shipments::LEASE ) {
			return false;
		}

		try {
			$labels = $this->carrier->find_labels( $shipment->reference, $shipment->doubtful_since, $shipment->requested_at );
			$status = $this->carrier->track( array( $number ) )[ $number ] ?? null;
		} catch ( CarrierException ) {
			return false;
		}

		return ! in_array( $number, array_column( $labels, 'number' ), true )
			&& ( null === $status || in_array( $status->stage, array( TrackingStage::Removed, TrackingStage::Unknown ), true ) );
	}

	/**
	 * Records a label and tells the order about it.
	 *
	 * @param \WC_Order             $order    Order.
	 * @param Shipment              $shipment Shipment the label belongs to.
	 * @param non-empty-list<Label> $labels   Labels with our reference, normally one.
	 *
	 * @throws LabelError When the shipment has disappeared.
	 */
	private function record( \WC_Order $order, Shipment $shipment, array $labels ): Shipment {
		$is_new  = $this->shipments->created( $shipment, $labels[0] );
		$current = $this->shipments->find( $order->get_id() );

		// The personal data was erased while the label was in doubt. The number must not come back with a note.
		if ( null !== $current && State::Created === $current->state && null === $current->label ) {
			return $current;
		}

		if ( $is_new ) {
			/* translators: 1: carrier, 2: tracking number. */
			$order->add_order_note( sprintf( __( '%1$s label %2$s created.', 'parcelpoint' ), $this->carrier->name(), $labels[0]->number ), 0, is_user_logged_in() );
		}

		$extra = array_diff( array_column( $labels, 'number' ), array( $current?->label?->number ) );

		if ( array() !== $extra ) {
			/* translators: 1: carrier, 2: tracking numbers. */
			$order->add_order_note( sprintf( __( '%1$s has more than one label for this order. Please delete in the business cabinet: %2$s.', 'parcelpoint' ), $this->carrier->name(), implode( ', ', $extra ) ) );
		}

		return $current ?? throw new LabelError( __( 'The shipment was removed in the meantime.', 'parcelpoint' ) );
	}

	/**
	 * Answers a request that did not get the claim.
	 *
	 * @param \WC_Order $order Order.
	 *
	 * @throws LabelError Unless the other request has finished with a label.
	 */
	private function explain_lost_claim( \WC_Order $order ): Shipment {
		$shipment = $this->shipments->find( $order->get_id() );

		if ( null !== $shipment && State::Created === $shipment->state ) {
			return $shipment;
		}

		throw new LabelError(
			null !== $shipment && State::Uncertain === $shipment->state
				? __( 'It is not clear yet whether the last request made a label. Check that first.', 'parcelpoint' )
				: __( 'The label is being created right now.', 'parcelpoint' ),
			false
		);
	}
}
