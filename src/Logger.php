<?php
/**
 * Log.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

/**
 * Writes to the WooCommerce log (WooCommerce > Status > Logs, source "parcelpoint").
 *
 * Only method names, durations, error codes and scrubbed messages end up there. Requests and answers are never logged:
 * they hold names, phone numbers and the API key.
 */
class Logger {

	/**
	 * A request that worked.
	 *
	 * @param string $method  API method.
	 * @param float  $started Start time.
	 */
	public function debug( string $method, float $started ): void {
		wc_get_logger()->debug( sprintf( '%s: %d ms', $method, self::since( $started ) ), array( 'source' => 'parcelpoint' ) );
	}

	/**
	 * A request that failed.
	 *
	 * @param string $method  API method.
	 * @param string $message Scrubbed message.
	 * @param float  $started Start time.
	 */
	public function error( string $method, string $message, float $started ): void {
		wc_get_logger()->error( sprintf( '%s: %d ms, %s', $method, self::since( $started ), $message ), array( 'source' => 'parcelpoint' ) );
	}

	/**
	 * Something worth knowing that is not a request.
	 *
	 * @param string $message Message without personal data.
	 */
	public function warning( string $message ): void {
		wc_get_logger()->warning( $message, array( 'source' => 'parcelpoint' ) );
	}

	/**
	 * Milliseconds since a moment.
	 *
	 * @param float $started Start time.
	 */
	private static function since( float $started ): int {
		return (int) round( ( microtime( true ) - $started ) * 1000 );
	}
}
