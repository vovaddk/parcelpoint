<?php
/**
 * A label could not be made.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Shipment;

/**
 * Reason for the shop manager, translated.
 */
final class LabelError extends \RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string $message      Message.
	 * @param bool   $is_temporary Whether the same request can work a little later without any change.
	 */
	public function __construct( string $message, public readonly bool $is_temporary = false ) {
		parent::__construct( $message );
	}
}
