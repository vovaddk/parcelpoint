<?php
/**
 * Shipments table.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Shipment;

use Parcelpoint\Carrier\Label;
use Parcelpoint\Carrier\TrackingStatus;
use Parcelpoint\Domain\TrackingStage;
use Parcelpoint\Storage\Database;

/**
 * Reads and writes shipments. Every change of state is one conditional statement, so two processes cannot both win.
 */
final class Shipments {

	/**
	 * Seconds after which a request that never reported back counts as dead. Longer than any request takes.
	 */
	public const LEASE = 300;

	/**
	 * Constructor.
	 *
	 * @param Database $db      Database.
	 * @param string   $site_id Random name of the shop.
	 */
	public function __construct( private readonly Database $db, private readonly string $site_id ) {}

	/**
	 * The shipment of an order.
	 *
	 * @param int $order_id Order.
	 */
	public function find( int $order_id ): ?Shipment {
		$row = $this->db->rows( 'SELECT * FROM %i WHERE order_id = %d', array( $this->db->shipments(), $order_id ) )[0] ?? null;

		return null === $row ? null : self::shipment( $row );
	}

	/**
	 * Reserves the right to request a label for an order. Returns null when somebody else has it or the label exists.
	 *
	 * The unique key on the order decides between two first requests, the conditions of the UPDATE between two repeated
	 * ones.
	 *
	 * @param int $order_id Order.
	 */
	public function claim( int $order_id ): ?Shipment {
		$token = bin2hex( random_bytes( 16 ) );
		$won   = $this->db->execute(
			'INSERT IGNORE INTO %i (order_id, state, reference, attempt, token, claimed_at) VALUES (%d, %s, %s, 1, %s, %d)',
			array( $this->db->shipments(), $order_id, State::Sending->value, $this->reference( $order_id, 1 ), $token, time() )
		);

		if ( 0 === $won ) {
			$current = $this->find( $order_id );

			if ( null === $current ) {
				return null;
			}

			// The reference changes only after a deletion. After a failure it stays, so that a label which turns up late is still found by it.
			$attempt = State::Deleted === $current->state ? $current->attempt + 1 : $current->attempt;
			$won     = $this->db->execute(
				'UPDATE %i SET state = %s, reference = %s, attempt = %d, token = %s, claimed_at = %d, error = %s, carrier_ref = %s, number = %s, doubtful_since = %d
				WHERE order_id = %d AND token = %s AND ( state IN (%s, %s) OR ( state = %s AND doubtful_since = 0 AND claimed_at < %d ) )',
				array(
					$this->db->shipments(),
					State::Sending->value,
					$this->reference( $order_id, $attempt ),
					$attempt,
					$token,
					time(),
					'',
					'',
					'',
					State::Deleted === $current->state ? 0 : $current->doubtful_since,
					$order_id,
					$current->token,
					State::Failed->value,
					State::Deleted->value,
					State::Sending->value,
					time() - self::LEASE,
				)
			);
		}

		return 1 === $won ? $this->find_claimed( $order_id, $token ) : null;
	}

	/**
	 * Notes that the decisive request is about to leave. From here on a missing answer means "maybe". The lease starts
	 * anew, so that slow preparations do not use up the time of the request itself.
	 *
	 * @param Shipment $shipment Claimed shipment.
	 *
	 * @return bool False when the claim was lost, and nothing may be sent.
	 */
	public function mark_doubtful( Shipment $shipment ): bool {
		$now = time();

		$this->db->execute(
			'UPDATE %i SET doubtful_since = CASE WHEN doubtful_since = 0 THEN %d ELSE doubtful_since END, claimed_at = %d, requested_at = %d
			WHERE order_id = %d AND token = %s AND state = %s AND claimed_at > %d',
			array( $this->db->shipments(), $now, $now, $now, $shipment->order_id, $shipment->token, State::Sending->value, $now - self::LEASE )
		);

		// Not the number of affected rows: MySQL reports 0 when nothing had to change. Read back instead, so that nothing is
		// sent when the note was not written. An older time of request belongs to an earlier attempt.
		$current = $this->find_claimed( $shipment->order_id, $shipment->token );

		return null !== $current && State::Sending === $current->state && $current->doubtful_since > 0
			&& $current->requested_at === $now && $current->claimed_at === $now;
	}

	/**
	 * Records a label. It exists, so this also works for a process that has lost its claim meanwhile. When the personal
	 * data of the order was erased meanwhile, only the fact is recorded and not the number.
	 *
	 * @param Shipment $shipment Shipment.
	 * @param Label    $label    Label.
	 *
	 * @return bool Whether this call recorded it. False when a label is recorded already.
	 */
	public function created( Shipment $shipment, Label $label ): bool {
		return 1 === $this->db->execute(
			'UPDATE %i SET state = %s, carrier_ref = CASE WHEN erased = 1 THEN %s ELSE %s END, number = CASE WHEN erased = 1 THEN %s ELSE %s END, cost = %s, delivery = %s, stage = %s, status_code = %s, status_text = %s, applied_code = %s, tracked_at = 0, error = %s
			WHERE order_id = %d AND reference = %s AND state IN (%s, %s, %s)',
			array(
				$this->db->shipments(),
				State::Created->value,
				'',
				$label->ref,
				'',
				$label->number,
				number_format( $label->cost ?? 0, 2, '.', '' ),
				mb_substr( $label->delivery, 0, 30 ),
				TrackingStage::Registered->value,
				'',
				'',
				'',
				'',
				$shipment->order_id,
				$shipment->reference,
				State::Sending->value,
				State::Uncertain->value,
				State::Failed->value,
			)
		);
	}

	/**
	 * Records that there is no label.
	 *
	 * @param Shipment $shipment       Shipment as it was read before.
	 * @param string   $error          Message.
	 * @param int      $doubtful_since When not 0, the next attempt searches the carrier's list from that time on first.
	 */
	public function failed( Shipment $shipment, string $error, int $doubtful_since ): bool {
		return $this->finish( $shipment, State::Failed, $error, $doubtful_since );
	}

	/**
	 * Records that a request never left. Does nothing when it has left since the shipment was read.
	 *
	 * @param Shipment $shipment Shipment as it was read before.
	 * @param string   $error    Message.
	 */
	public function interrupted( Shipment $shipment, string $error ): bool {
		return 1 === $this->db->execute(
			'UPDATE %i SET state = %s, error = %s WHERE order_id = %d AND token = %s AND state = %s AND doubtful_since = 0 AND claimed_at = %d',
			array( $this->db->shipments(), State::Failed->value, mb_substr( $error, 0, 400 ), $shipment->order_id, $shipment->token, State::Sending->value, $shipment->claimed_at )
		);
	}

	/**
	 * Records that nobody knows whether there is a label.
	 *
	 * @param Shipment $shipment Shipment as it was read before.
	 * @param string   $error    Message.
	 */
	public function uncertain( Shipment $shipment, string $error ): bool {
		return $this->finish( $shipment, State::Uncertain, $error, $shipment->doubtful_since > 0 ? $shipment->doubtful_since : $shipment->claimed_at );
	}

	/**
	 * Records that the label was deleted.
	 *
	 * @param int    $order_id Order.
	 * @param string $number   Its tracking number.
	 */
	public function deleted( int $order_id, string $number ): bool {
		return 1 === $this->db->execute(
			'UPDATE %i SET state = %s, stage = %s WHERE order_id = %d AND number = %s AND state = %s',
			array( $this->db->shipments(), State::Deleted->value, TrackingStage::Removed->value, $order_id, $number, State::Created->value )
		);
	}

	/**
	 * Lets a person decide that there is no label. The next one gets a new reference.
	 *
	 * @param Shipment $shipment Shipment as it was read before.
	 */
	public function forget( Shipment $shipment ): bool {
		return 1 === $this->db->execute(
			'UPDATE %i SET state = %s, stage = %s, error = %s WHERE order_id = %d AND token = %s AND state = %s AND state <> %s',
			array( $this->db->shipments(), State::Deleted->value, TrackingStage::Removed->value, '', $shipment->order_id, $shipment->token, $shipment->state->value, State::Sending->value )
		);
	}

	/**
	 * Shipments on their way, the ones that waited longest first. Also those whose last status has not reached the order.
	 *
	 * @param int $limit        Most rows to return.
	 * @param int $since        Ignore labels that were requested earlier.
	 * @param int $asked_before Only those that were not asked about since this time.
	 *
	 * @return list<Shipment>
	 */
	public function to_track( int $limit, int $since, int $asked_before ): array {
		$final = array_filter( TrackingStage::cases(), static fn( TrackingStage $stage ): bool => $stage->is_final() );

		return array_map(
			self::shipment( ... ),
			$this->db->rows(
				'SELECT * FROM %i WHERE state = %s AND claimed_at > %d AND tracked_at < %d AND number <> %s AND ( applied_code <> status_code OR stage NOT IN (' . implode( ', ', array_fill( 0, count( $final ), '%s' ) ) . ') ) ORDER BY tracked_at, id LIMIT %d',
				array( $this->db->shipments(), State::Created->value, $since, $asked_before, '', ...array_column( $final, 'value' ), ...array( $limit ) )
			)
		);
	}

	/**
	 * Records a tracking status. A label that the carrier has removed ends here, and the order can get a new one.
	 *
	 * @param Shipment       $shipment Shipment as it was read before.
	 * @param TrackingStatus $status   Status.
	 *
	 * @return bool Whether this call changed the status, so that only one process reacts to it.
	 */
	public function tracked( Shipment $shipment, TrackingStatus $status ): bool {
		return 1 === $this->db->execute(
			'UPDATE %i SET state = %s, stage = %s, status_code = %s, status_text = %s WHERE order_id = %d AND number = %s AND state = %s AND status_code = %s AND status_code <> %s',
			array(
				$this->db->shipments(),
				TrackingStage::Removed === $status->stage ? State::Deleted->value : State::Created->value,
				$status->stage->value,
				mb_substr( $status->code, 0, 10 ),
				mb_substr( $status->text, 0, 255 ),
				$shipment->order_id,
				$shipment->label->number ?? '',
				State::Created->value,
				$shipment->status_code,
				mb_substr( $status->code, 0, 10 ),
			)
		);
	}

	/**
	 * Notes that the order knows about a status. Until then it is told again.
	 *
	 * @param Shipment $shipment Shipment.
	 * @param string   $code     Status code.
	 */
	public function applied( Shipment $shipment, string $code ): void {
		$this->db->execute(
			'UPDATE %i SET applied_code = %s WHERE order_id = %d AND token = %s AND status_code = %s',
			array( $this->db->shipments(), $code, $shipment->order_id, $shipment->token, $code )
		);
	}

	/**
	 * Notes that the shipments were asked about, so that others get their turn.
	 *
	 * @param list<Shipment> $shipments Shipments.
	 */
	public function touch( array $shipments ): void {
		if ( array() !== $shipments ) {
			$this->db->execute(
				'UPDATE %i SET tracked_at = %d WHERE order_id IN (' . implode( ', ', array_fill( 0, count( $shipments ), '%d' ) ) . ')',
				array( $this->db->shipments(), time(), ...array_column( $shipments, 'order_id' ) )
			);
		}
	}

	/**
	 * Removes what identifies the parcel. The row stays, so the order still cannot get a second label.
	 *
	 * @param int $order_id Order.
	 */
	public function anonymize( int $order_id ): void {
		$this->db->execute(
			'UPDATE %i SET carrier_ref = %s, number = %s, status_text = %s, error = %s, erased = 1 WHERE order_id = %d',
			array( $this->db->shipments(), '', '', '', '', $order_id )
		);
	}

	/**
	 * Removes the shipment of a deleted order.
	 *
	 * @param int $order_id Order.
	 */
	public function remove( int $order_id ): void {
		$this->db->execute( 'DELETE FROM %i WHERE order_id = %d', array( $this->db->shipments(), $order_id ) );
	}

	/**
	 * Ends a request without a label.
	 *
	 * @param Shipment $shipment       Shipment as it was read before.
	 * @param State    $state          New state.
	 * @param string   $error          Message.
	 * @param int      $doubtful_since Time since which a label may exist, or 0.
	 */
	private function finish( Shipment $shipment, State $state, string $error, int $doubtful_since ): bool {
		return 1 === $this->db->execute(
			'UPDATE %i SET state = %s, error = %s, doubtful_since = %d WHERE order_id = %d AND token = %s AND state IN (%s, %s)',
			array(
				$this->db->shipments(),
				$state->value,
				mb_substr( $error, 0, 400 ),
				$doubtful_since,
				$shipment->order_id,
				$shipment->token,
				State::Sending->value,
				State::Uncertain->value,
			)
		);
	}

	/**
	 * The shipment while the claim holds.
	 *
	 * @param int    $order_id Order.
	 * @param string $token    Token of the claim.
	 */
	private function find_claimed( int $order_id, string $token ): ?Shipment {
		$shipment = $this->find( $order_id );

		return null !== $shipment && $shipment->token === $token ? $shipment : null;
	}

	/**
	 * Reference of a label: unique for the shop, the order and the attempt.
	 *
	 * @param int $order_id Order.
	 * @param int $attempt  Attempt.
	 */
	private function reference( int $order_id, int $attempt ): string {
		return "PP-$this->site_id-$order_id-$attempt";
	}

	/**
	 * Shipment from a row.
	 *
	 * @param array<string, string|null> $row Row.
	 */
	private static function shipment( array $row ): Shipment {
		$has_label = '' !== (string) $row['number'];

		return new Shipment(
			(int) $row['order_id'],
			State::from( (string) $row['state'] ),
			(string) $row['reference'],
			(int) $row['attempt'],
			(string) $row['token'],
			(int) $row['doubtful_since'],
			(int) $row['claimed_at'],
			(int) $row['requested_at'],
			$has_label ? new Label( (string) $row['carrier_ref'], (string) $row['number'], (float) $row['cost'] > 0 ? (float) $row['cost'] : null, (string) $row['delivery'] ) : null,
			TrackingStage::tryFrom( (string) $row['stage'] ),
			(string) $row['status_code'],
			(string) $row['status_text'],
			(string) $row['applied_code'],
			(string) $row['error']
		);
	}
}
