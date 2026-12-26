<?php
/**
 * A city of the directory.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * A town the carrier delivers to.
 */
final class City {

	/**
	 * Constructor.
	 *
	 * @param string $ref  Identifier of the carrier.
	 * @param string $name Name in Ukrainian.
	 * @param string $area Region. Many villages share a name.
	 */
	public function __construct( public readonly string $ref, public readonly string $name, public readonly string $area ) {}
}
