<?php
/**
 * Who sends.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

/**
 * A sender registered with the carrier, with one of its contact persons.
 */
final class Sender {

	/**
	 * Constructor.
	 *
	 * @param string $ref         Identifier of the sender.
	 * @param string $contact_ref Identifier of the contact person.
	 * @param string $name        Name for the settings screen.
	 */
	public function __construct( public readonly string $ref, public readonly string $contact_ref, public readonly string $name ) {}
}
