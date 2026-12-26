<?php
/**
 * A page of the directory.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

/**
 * One page of cities or points.
 *
 * @template-covariant T of object
 */
final class Page {

	/**
	 * Constructor.
	 *
	 * @param list<T>  $rows  Usable rows.
	 * @param int      $count Rows the carrier sent, with the unusable ones. 0 means the list is over.
	 * @param int|null $total Rows in the whole list, when the carrier says so.
	 */
	public function __construct( public readonly array $rows, public readonly int $count, public readonly ?int $total ) {}
}
