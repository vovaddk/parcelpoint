<?php
/**
 * Error of a carrier.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

/**
 * A request to the carrier did not work. What may be done next depends on which of the three subclasses it is.
 */
abstract class CarrierException extends \RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string       $message Message without secrets and personal data.
	 * @param list<string> $codes   Error codes of the carrier.
	 */
	final public function __construct( string $message, public readonly array $codes = array() ) {
		parent::__construct( $message );
	}
}
