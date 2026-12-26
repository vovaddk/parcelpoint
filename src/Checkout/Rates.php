<?php
/**
 * Prices.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

use Parcelpoint\Carrier\Carrier;
use Parcelpoint\Carrier\CarrierException;
use Parcelpoint\Carrier\QuoteRequest;
use Parcelpoint\Carrier\Rejected;

/**
 * Asks the carrier for a price, at most once per question, and never for long.
 */
final class Rates {

	private const CACHE_SECONDS = 12 * HOUR_IN_SECONDS;

	/**
	 * After a failure nobody asks for this long. Otherwise every customer would wait for the timeout during an outage.
	 */
	private const PAUSE_SECONDS = MINUTE_IN_SECONDS;

	private const PAUSE           = 'parcelpoint_quote_pause';
	private const REFUSED         = 'refused';
	private const REFUSED_SECONDS = 10 * MINUTE_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param Carrier $carrier Carrier.
	 */
	public function __construct( private readonly Carrier $carrier ) {}

	/**
	 * Price in hryvnias, or null when the fallback has to do.
	 *
	 * @param QuoteRequest $request Request.
	 */
	public function price( QuoteRequest $request ): ?float {
		$key    = 'parcelpoint_quote_' . md5( (string) wp_json_encode( $request ) );
		$cached = get_transient( $key );

		if ( false !== $cached ) {
			return is_numeric( $cached ) ? (float) $cached : null;
		}

		if ( ! $this->carrier->is_configured() || false !== get_transient( self::PAUSE ) ) {
			return null;
		}

		try {
			$price = $this->carrier->quote( $request );
		} catch ( Rejected ) {
			// The carrier works and refuses this one parcel. Others can still get their price.
			set_transient( $key, self::REFUSED, self::REFUSED_SECONDS );

			return null;
		} catch ( CarrierException ) {
			set_transient( self::PAUSE, 1, self::PAUSE_SECONDS );

			return null;
		}

		set_transient( $key, $price, self::CACHE_SECONDS );

		return $price;
	}
}
