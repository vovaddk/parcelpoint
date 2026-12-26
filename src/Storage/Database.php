<?php
/**
 * Database access.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Storage;

/**
 * Thin layer over wpdb: table names, and errors as exceptions.
 */
final class Database {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Cities table.
	 */
	public function cities(): string {
		return $this->wpdb->prefix . 'parcelpoint_cities';
	}

	/**
	 * Points table.
	 */
	public function points(): string {
		return $this->wpdb->prefix . 'parcelpoint_points';
	}

	/**
	 * Shipments table.
	 */
	public function shipments(): string {
		return $this->wpdb->prefix . 'parcelpoint_shipments';
	}

	/**
	 * Character set and collation for CREATE TABLE.
	 */
	public function charset(): string {
		return $this->wpdb->get_charset_collate();
	}

	/**
	 * Runs a write and returns the number of affected rows.
	 *
	 * @param string            $sql    SQL with placeholders.
	 * @param array<int, mixed> $params Values for the placeholders.
	 *
	 * @throws StorageException When the query fails.
	 */
	public function execute( string $sql, array $params ): int {
		$suppressed = $this->wpdb->suppress_errors();
		// @phpstan-ignore argument.type (The callers pass fixed SQL. Table names go in through %i.)
		$affected = $this->wpdb->query( (string) $this->wpdb->prepare( $sql, $params ) );
		$error    = $this->wpdb->last_error;
		$this->wpdb->suppress_errors( $suppressed );

		if ( false === $affected ) {
			throw new StorageException( '' === $error ? 'The database rejected the query.' : $error );
		}

		return (int) $affected;
	}

	/**
	 * Fetches rows. Unlike get_results() it does not mistake a failed query for an empty result.
	 *
	 * @param string            $sql    SQL with placeholders.
	 * @param array<int, mixed> $params Values for the placeholders.
	 *
	 * @return list<array<string, string|null>>
	 *
	 * @throws StorageException When the query fails.
	 */
	public function rows( string $sql, array $params ): array {
		$this->execute( $sql, $params );

		return array_map( 'get_object_vars', array_values( (array) $this->wpdb->last_result ) );
	}

	/**
	 * Fetches a number, 0 when there is none.
	 *
	 * @param string            $sql    SQL with placeholders.
	 * @param array<int, mixed> $params Values for the placeholders.
	 *
	 * @throws StorageException When the query fails.
	 */
	public function number( string $sql, array $params ): int {
		$row = $this->rows( $sql, $params )[0] ?? array();

		return (int) reset( $row );
	}

	/**
	 * Escapes text for a LIKE pattern.
	 *
	 * @param string $text Search text.
	 */
	public function like( string $text ): string {
		return $this->wpdb->esc_like( $text );
	}
}
