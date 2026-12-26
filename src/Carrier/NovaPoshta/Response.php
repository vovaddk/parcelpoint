<?php
/**
 * Answer of the Nova Poshta API.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier\NovaPoshta;

/**
 * Data of a successful answer.
 */
final class Response {

	/**
	 * Constructor.
	 *
	 * @param list<array<string, mixed>> $rows  Rows.
	 * @param int|null                   $total Rows on all pages, when known.
	 */
	public function __construct( public readonly array $rows, public readonly ?int $total ) {}

	/**
	 * A text field of the first row.
	 *
	 * @param string $key Field.
	 */
	public function first( string $key ): string {
		return self::text( $this->rows[0] ?? array(), $key );
	}

	/**
	 * A field as text. The API is not consistent about numbers and strings.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Field.
	 */
	public static function text( array $row, string $key ): string {
		return is_scalar( $row[ $key ] ?? null ) ? trim( (string) $row[ $key ] ) : '';
	}

	/**
	 * A field as a number, 0 when it is missing.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Field.
	 */
	public static function number( array $row, string $key ): float {
		return is_numeric( $row[ $key ] ?? null ) ? (float) $row[ $key ] : 0.0;
	}
}
