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
		self::write( 'debug', sprintf( '%s: %d ms', $method, self::since( $started ) ) );
	}

	/**
	 * A request that failed.
	 *
	 * @param string $method  API method.
	 * @param string $message Scrubbed message.
	 * @param float  $started Start time.
	 */
	public function error( string $method, string $message, float $started ): void {
		self::write( 'error', sprintf( '%s: %d ms, %s', $method, self::since( $started ), $message ) );
	}

	/**
	 * Something worth knowing that is not a request.
	 *
	 * @param string $message Message without personal data.
	 */
	public function warning( string $message ): void {
		self::write( 'warning', $message );
	}

	/**
	 * Writes a line. A log that cannot be written, for example without access to its folder, must not stop an order.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 */
	private static function write( string $level, string $message ): void {
		try {
			wc_get_logger()->log( $level, $message, array( 'source' => 'parcelpoint' ) );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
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
