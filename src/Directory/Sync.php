<?php
/**
 * Download of the directory.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Directory;

use Parcelpoint\Carrier\Carrier;
use Parcelpoint\Carrier\CarrierException;
use Parcelpoint\Carrier\Page;
use Parcelpoint\Carrier\Rejected;
use Parcelpoint\Logger;
use Parcelpoint\Scheduler;
use Parcelpoint\Storage\StorageException;

/**
 * Downloads the directory page by page in the background.
 *
 * The position is saved after every page. A failure, a timeout or a killed process costs one page, and the next run goes
 * on from there. The shop keeps using the old directory until the new one is complete.
 */
final class Sync {

	/**
	 * Option with the running download.
	 */
	public const OPTION = 'parcelpoint_sync';

	/**
	 * Failures in a row after which only the next daily start tries again.
	 */
	public const MAX_FAILURES = 10;

	private const SECONDS_PER_RUN = 15;
	private const RESCUE_AFTER    = 5 * MINUTE_IN_SECONDS;

	/**
	 * A download that is older than this starts from the beginning, or it would mix very different days.
	 */
	private const MAX_AGE = 2 * DAY_IN_SECONDS;

	/**
	 * Pages without an end are a fault of the carrier.
	 */
	private const MAX_PAGES = 1000;

	/**
	 * Share of the announced rows that must have arrived. Points open and close during a download, so not all of them.
	 */
	private const COMPLETE = 0.99;

	/**
	 * A new directory smaller than this share of the old one is taken for a fault.
	 */
	private const PLAUSIBLE = 0.5;

	/**
	 * Constructor.
	 *
	 * @param Carrier   $carrier   Carrier.
	 * @param Directory $directory Directory.
	 * @param Scheduler $scheduler Scheduler.
	 * @param Logger    $logger    Logger.
	 */
	public function __construct(
		private readonly Carrier $carrier,
		private readonly Directory $directory,
		private readonly Scheduler $scheduler,
		private readonly Logger $logger,
	) {}

	/**
	 * The running or failed download, or null when there is none.
	 *
	 * @return array{generation: int, stage: string, page: int, size: int, total: int, skipped: int, started: int, failures: int, error: string}|null
	 */
	public static function state(): ?array {
		$state = get_option( self::OPTION );

		if ( ! is_array( $state ) || ! isset( $state['generation'], $state['stage'], $state['page'], $state['started'] ) ) {
			return null;
		}

		return array(
			'generation' => (int) $state['generation'],
			'stage'      => 'points' === $state['stage'] ? 'points' : 'cities',
			'page'       => (int) $state['page'],
			'size'       => (int) ( $state['size'] ?? 0 ),
			'total'      => (int) ( $state['total'] ?? 0 ),
			'skipped'    => (int) ( $state['skipped'] ?? 0 ),
			'started'    => (int) $state['started'],
			'failures'   => (int) ( $state['failures'] ?? 0 ),
			'error'      => (string) ( $state['error'] ?? '' ),
		);
	}

	/**
	 * Starts a download, or goes on with an unfinished one.
	 */
	public function start(): void {
		$state = self::state();

		if ( null === $state || $state['started'] < time() - self::MAX_AGE ) {
			$active = $this->directory->active()['generation'];
			$this->directory->remove_all_but( $active );
			$state = array(
				'generation' => max( time(), $active + 1 ),
				'stage'      => 'cities',
				'page'       => 1,
				'size'       => 0,
				'total'      => 0,
				'skipped'    => 0,
				'started'    => time(),
			);
		}

		$this->save( array( 'failures' => 0, 'error' => '' ) + $state ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Two resets.
		$this->scheduler->sync_step();
	}

	/**
	 * Works on the download for a while. Returns whether it is finished.
	 *
	 * @param int $seconds How long.
	 */
	public function run( int $seconds = self::SECONDS_PER_RUN ): bool {
		$deadline = microtime( true ) + $seconds;

		// If this process gets killed, somebody still goes on.
		$this->scheduler->sync_step( self::RESCUE_AFTER );

		do {
			$state = self::state();

			if ( null === $state ) {
				$this->scheduler->cancel_sync_step();

				return true;
			}

			try {
				if ( $this->step( $state ) ) {
					$this->scheduler->cancel_sync_step();

					return true;
				}
			} catch ( CarrierException | StorageException $error ) {
				$this->failed( $state, $error->getMessage() );

				return false;
			}
		} while ( microtime( true ) < $deadline );

		$this->scheduler->sync_step();

		return false;
	}

	/**
	 * Downloads and stores one page. Returns whether the whole download is finished.
	 *
	 * @param array{generation: int, stage: string, page: int, size: int, total: int, skipped: int, started: int, failures: int, error: string} $state State.
	 *
	 * @throws Rejected When the result cannot be right.
	 *
	 * @phpstan-throws Rejected|StorageException
	 */
	private function step( array $state ): bool {
		$is_cities = 'cities' === $state['stage'];
		$page      = $is_cities ? $this->carrier->cities( $state['page'] ) : $this->carrier->points( $state['page'] );

		if ( $this->is_over( $state, $page ) ) {
			$this->check( $state );

			if ( ! $is_cities ) {
				$this->directory->activate( $state['generation'] );
				delete_option( self::OPTION );

				return true;
			}

			$this->save( array( 'stage' => 'points', 'page' => 1, 'size' => 0, 'total' => 0, 'skipped' => 0, 'failures' => 0, 'error' => '' ) + $state ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per state.

			return false;
		}

		if ( $state['page'] >= self::MAX_PAGES ) {
			throw new Rejected( __( 'The directory of the carrier does not end.', 'parcelpoint' ) );
		}

		if ( $is_cities ) {
			/** @var Page<\Parcelpoint\Domain\City> $page */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Type for PHPStan.
			$this->directory->add_cities( $state['generation'], $page->rows );
		} else {
			/** @var Page<\Parcelpoint\Domain\Point> $page */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Type for PHPStan.
			$this->directory->add_points( $state['generation'], $page->rows );
		}

		$this->save(
			array(
				'page'     => $state['page'] + 1,
				'size'     => max( $state['size'], $page->count ),
				'total'    => $page->total ?? $state['total'],
				'skipped'  => $state['skipped'] + $page->count - count( $page->rows ),
				'failures' => 0,
				'error'    => '',
			) + $state
		);

		return false;
	}

	/**
	 * Whether the list has ended: an empty page, or more pages than the announced number of rows can fill. The second
	 * happens when the carrier ignores the page number and sends the same rows again.
	 *
	 * @param array{page: int, size: int, total: int} $state State.
	 * @param Page<object>                            $page  Page.
	 */
	private function is_over( array $state, Page $page ): bool {
		return 0 === $page->count
			|| ( $state['total'] > 0 && $state['size'] > 0 && $state['page'] > (int) ceil( $state['total'] / $state['size'] ) + 1 );
	}

	/**
	 * Refuses a list that is incomplete or suspiciously short.
	 *
	 * @param array{generation: int, stage: string, total: int, skipped: int} $state State.
	 *
	 * @throws Rejected When it is.
	 */
	private function check( array $state ): void {
		$stage = 'cities' === $state['stage'] ? 'cities' : 'points';
		$rows  = $this->directory->count( $state['generation'] )[ $stage ];
		$least = max( 1, self::COMPLETE * ( $state['total'] - $state['skipped'] ), self::PLAUSIBLE * $this->directory->active()[ $stage ] );

		if ( $rows < $least ) {
			delete_option( self::OPTION );

			/* translators: 1: number of rows received, 2: number of rows expected. */
			throw new Rejected( sprintf( __( 'The directory is incomplete: %1$d rows instead of at least %2$d.', 'parcelpoint' ), $rows, (int) ceil( $least ) ) );
		}
	}

	/**
	 * Notes a failure and plans the next attempt.
	 *
	 * @param array{started: int, failures: int} $state State before the failure.
	 * @param string                             $message Message.
	 */
	private function failed( array $state, string $message ): void {
		$failures = $state['failures'] + 1;
		// The download was given up in check(): the position is gone, but the message should be seen.
		$was_dropped = null === self::state();

		$this->logger->warning( "Directory download, failure $failures: $message" );
		$this->save( array( 'failures' => $failures, 'error' => $message, 'started' => $was_dropped ? 0 : $state['started'] ) + $state ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per state.

		if ( ! $was_dropped && $failures < self::MAX_FAILURES ) {
			$this->scheduler->sync_step( min( HOUR_IN_SECONDS, 30 * 2 ** $failures ) );
		} else {
			$this->scheduler->cancel_sync_step();
		}
	}

	/**
	 * Saves the state.
	 *
	 * @param array<string, int|string> $state State.
	 */
	private function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}
}
