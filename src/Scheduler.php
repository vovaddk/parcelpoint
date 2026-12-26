<?php
/**
 * Background jobs.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

/**
 * Plans the background jobs with Action Scheduler, which comes with WooCommerce.
 */
class Scheduler {

	public const GROUP        = 'parcelpoint';
	public const SYNC_START   = 'parcelpoint_sync_start';
	public const SYNC_NOW     = 'parcelpoint_sync_now';
	public const SYNC_STEP    = 'parcelpoint_sync_step';
	public const TRACK        = 'parcelpoint_track';
	public const CREATE_LABEL = 'parcelpoint_create_label';
	public const CHECK_LABEL  = 'parcelpoint_check_label';

	private const TRACK_EVERY = 30 * MINUTE_IN_SECONDS;

	/**
	 * Plans the repeating jobs that are missing.
	 */
	public function ensure(): void {
		if ( ! as_has_scheduled_action( self::SYNC_START, array(), self::GROUP ) ) {
			// The carrier recommends once a day. The random minute keeps shops from asking all at once.
			as_schedule_recurring_action( strtotime( 'tomorrow 01:00 UTC' ) + wp_rand( 0, 2 * HOUR_IN_SECONDS ), DAY_IN_SECONDS, self::SYNC_START, array(), self::GROUP, true );
		}

		if ( ! as_has_scheduled_action( self::TRACK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::TRACK_EVERY, self::TRACK_EVERY, self::TRACK, array(), self::GROUP, true );
		}
	}

	/**
	 * Plans a start of the directory download as soon as possible. It has a hook of its own, because older versions of
	 * Action Scheduler would take it for a duplicate of the daily one.
	 */
	public function sync_now(): void {
		as_enqueue_async_action( self::SYNC_NOW, array(), self::GROUP, true );
	}

	/**
	 * Plans the next part of the directory download.
	 *
	 * @param int $delay Seconds to wait.
	 */
	public function sync_step( int $delay = 0 ): void {
		// One chain is enough. A unique action would not do: the one that is running right now counts as a duplicate.
		$this->cancel_sync_step();
		as_schedule_single_action( time() + $delay, self::SYNC_STEP, array(), self::GROUP );
	}

	/**
	 * Cancels the planned part of the download.
	 */
	public function cancel_sync_step(): void {
		as_unschedule_all_actions( self::SYNC_STEP, array(), self::GROUP );
	}

	/**
	 * Plans the creation of a label.
	 *
	 * @param int $order_id Order.
	 * @param int $attempt  Attempt from 1.
	 */
	public function create_label( int $order_id, int $attempt = 1 ): void {
		as_schedule_single_action( 1 === $attempt ? time() : time() + 60 * 2 ** $attempt, self::CREATE_LABEL, array( $order_id, $attempt ), self::GROUP );
	}

	/**
	 * Plans a check whether a label exists at the carrier.
	 *
	 * @param int $order_id Order.
	 * @param int $attempt  Attempt from 1.
	 */
	public function check_label( int $order_id, int $attempt = 1 ): void {
		as_schedule_single_action( time() + min( 6 * HOUR_IN_SECONDS, 330 * 2 ** ( $attempt - 1 ) ), self::CHECK_LABEL, array( $order_id, $attempt ), self::GROUP );
	}

	/**
	 * Removes all jobs.
	 */
	public function clear(): void {
		as_unschedule_all_actions( '', array(), self::GROUP );
	}
}
