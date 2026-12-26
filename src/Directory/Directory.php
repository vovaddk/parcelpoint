<?php
/**
 * Cities and points.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Directory;

use Parcelpoint\Domain\City;
use Parcelpoint\Domain\Point;
use Parcelpoint\Domain\PointKind;
use Parcelpoint\Domain\SearchText;
use Parcelpoint\Storage\Database;

/**
 * Copy of the carrier's directory in the shop's database.
 *
 * Every row belongs to a generation. The shop reads the active one. A download writes a new one, and a single option
 * update switches over, so a customer never sees half a directory.
 */
final class Directory {

	/**
	 * Option with the active generation, its row counts and its time.
	 */
	public const OPTION = 'parcelpoint_directory';

	private const INSERT_AT_ONCE = 100;

	/**
	 * Constructor.
	 *
	 * @param Database $db Database.
	 */
	public function __construct( private readonly Database $db ) {}

	/**
	 * The active directory. All zeros before the first download.
	 *
	 * @return array{generation: int, cities: int, points: int, updated: int}
	 */
	public function active(): array {
		$option = (array) get_option( self::OPTION, array() );

		return array(
			'generation' => (int) ( $option['generation'] ?? 0 ),
			'cities'     => (int) ( $option['cities'] ?? 0 ),
			'points'     => (int) ( $option['points'] ?? 0 ),
			'updated'    => (int) ( $option['updated'] ?? 0 ),
		);
	}

	/**
	 * Whether there is a directory.
	 */
	public function is_ready(): bool {
		return $this->active()['generation'] > 0;
	}

	/**
	 * Finds cities by the beginning of the name, in Ukrainian or in Latin letters. The ones with most points come first.
	 *
	 * @param string $text  Search text. Empty finds the biggest cities.
	 * @param int    $limit Most rows to return.
	 *
	 * @return list<City>
	 */
	public function search_cities( string $text, int $limit = 20 ): array {
		$prefix = $this->db->like( SearchText::normalize( $text ) ) . '%';
		$rows   = $this->db->rows(
			'SELECT ref, name, area FROM %i WHERE generation = %d AND points > 0 AND ( search_name LIKE %s OR search_latin LIKE %s )
			ORDER BY points DESC, name, area LIMIT %d',
			array( $this->db->cities(), $this->active()['generation'], $prefix, $prefix, $limit )
		);

		return array_map( self::city( ... ), $rows );
	}

	/**
	 * Finds open points in a city by number or by words of the address.
	 *
	 * @param string         $city_ref City.
	 * @param string         $text     Search text. Empty finds the first points.
	 * @param PointKind|null $kind     Only this kind.
	 * @param int            $limit    Most rows to return.
	 *
	 * @return list<Point>
	 */
	public function search_points( string $city_ref, string $text, ?PointKind $kind = null, int $limit = 30 ): array {
		$sql    = 'SELECT * FROM %i WHERE generation = %d AND city_ref = %s AND is_open = 1';
		$params = array( $this->db->points(), $this->active()['generation'], $city_ref );
		$text   = SearchText::normalize( $text );

		if ( null !== $kind ) {
			$sql     .= ' AND kind = %s';
			$params[] = $kind->value;
		}

		foreach ( '' === $text ? array() : explode( ' ', $text ) as $word ) {
			$sql     .= ' AND search_text LIKE %s';
			$params[] = '%' . $this->db->like( $word ) . '%';
		}

		// "5" finds number 5 before 15, 50 and the houses with a 5.
		$sql     .= ' ORDER BY CASE WHEN number = %d THEN 0 ELSE 1 END, number, name LIMIT %d';
		$params[] = ctype_digit( $text ) ? (int) $text : -1;
		$params[] = $limit;

		return array_map( self::point_from( ... ), $this->db->rows( $sql, $params ) );
	}

	/**
	 * A city by its identifier.
	 *
	 * @param string $ref Identifier.
	 */
	public function city_by_ref( string $ref ): ?City {
		$row = $this->db->rows( 'SELECT ref, name, area FROM %i WHERE generation = %d AND ref = %s', array( $this->db->cities(), $this->active()['generation'], $ref ) )[0] ?? null;

		return null === $row ? null : self::city( $row );
	}

	/**
	 * A point by its identifier. Closed ones are found too.
	 *
	 * @param string $ref Identifier.
	 */
	public function point_by_ref( string $ref ): ?Point {
		$row = $this->db->rows( 'SELECT * FROM %i WHERE generation = %d AND ref = %s', array( $this->db->points(), $this->active()['generation'], $ref ) )[0] ?? null;

		return null === $row ? null : self::point_from( $row );
	}

	/**
	 * Stores cities. Storing the same page twice changes nothing.
	 *
	 * @param int        $generation Generation.
	 * @param list<City> $cities     Cities.
	 */
	public function add_cities( int $generation, array $cities ): void {
		foreach ( array_chunk( $cities, self::INSERT_AT_ONCE ) as $chunk ) {
			$params = array( $this->db->cities() );

			foreach ( $chunk as $city ) {
				array_push( $params, $generation, $city->ref, self::cut( $city->name, 100 ), self::cut( $city->area, 100 ), self::cut( SearchText::normalize( $city->name ), 100 ), self::cut( SearchText::latin( $city->name ), 150 ) );
			}

			$this->db->execute(
				'REPLACE INTO %i (generation, ref, name, area, search_name, search_latin) VALUES ' . implode( ', ', array_fill( 0, count( $chunk ), '(%d, %s, %s, %s, %s, %s)' ) ),
				$params
			);
		}
	}

	/**
	 * Stores points. Storing the same page twice changes nothing.
	 *
	 * @param int         $generation Generation.
	 * @param list<Point> $points     Points.
	 */
	public function add_points( int $generation, array $points ): void {
		foreach ( array_chunk( $points, self::INSERT_AT_ONCE ) as $chunk ) {
			$params = array( $this->db->points() );

			foreach ( $chunk as $point ) {
				array_push(
					$params,
					$generation,
					$point->ref,
					$point->city_ref,
					$point->kind->value,
					$point->number,
					self::cut( $point->name, 255 ),
					self::cut( SearchText::normalize( $point->name ), 255 ),
					$point->is_open ? 1 : 0,
					$point->max_weight,
					...$point->max_sides
				);
			}

			$this->db->execute(
				'REPLACE INTO %i (generation, ref, city_ref, kind, number, name, search_text, is_open, max_weight, max_length, max_width, max_height) VALUES '
				. implode( ', ', array_fill( 0, count( $chunk ), '(%d, %s, %s, %s, %d, %s, %s, %d, %f, %f, %f, %f)' ) ),
				$params
			);
		}
	}

	/**
	 * Number of rows of a generation.
	 *
	 * @param int $generation Generation.
	 *
	 * @return array{cities: int, points: int}
	 */
	public function count( int $generation ): array {
		return array(
			'cities' => $this->db->number( 'SELECT COUNT(*) FROM %i WHERE generation = %d', array( $this->db->cities(), $generation ) ),
			'points' => $this->db->number( 'SELECT COUNT(*) FROM %i WHERE generation = %d', array( $this->db->points(), $generation ) ),
		);
	}

	/**
	 * Makes a complete generation the active one. The old one stays until the next download, because requests that are
	 * running right now still read it.
	 *
	 * @param int $generation Generation.
	 */
	public function activate( int $generation ): void {
		$this->db->execute(
			'UPDATE %i SET points = ( SELECT COUNT(*) FROM %i AS p WHERE p.generation = %d AND p.city_ref = %i.ref AND p.is_open = 1 ) WHERE generation = %d',
			array( $this->db->cities(), $this->db->points(), $generation, $this->db->cities(), $generation )
		);

		update_option( self::OPTION, array( 'generation' => $generation ) + $this->count( $generation ) + array( 'updated' => time() ) );
	}

	/**
	 * Removes the rows of other generations: old ones and downloads that were given up.
	 *
	 * @param int $generation Generation to keep.
	 */
	public function remove_all_but( int $generation ): void {
		$this->db->execute( 'DELETE FROM %i WHERE generation <> %d', array( $this->db->cities(), $generation ) );
		$this->db->execute( 'DELETE FROM %i WHERE generation <> %d', array( $this->db->points(), $generation ) );
	}

	/**
	 * City from a row.
	 *
	 * @param array<string, string|null> $row Row.
	 */
	private static function city( array $row ): City {
		return new City( (string) $row['ref'], (string) $row['name'], (string) $row['area'] );
	}

	/**
	 * Point from a row.
	 *
	 * @param array<string, string|null> $row Row.
	 */
	private static function point_from( array $row ): Point {
		return new Point(
			(string) $row['ref'],
			(string) $row['city_ref'],
			PointKind::from( (string) $row['kind'] ),
			(int) $row['number'],
			(string) $row['name'],
			1 === (int) $row['is_open'],
			(float) $row['max_weight'],
			array( (float) $row['max_length'], (float) $row['max_width'], (float) $row['max_height'] )
		);
	}

	/**
	 * Cuts a text to the length of its column.
	 *
	 * @param string $text   Text.
	 * @param int    $length Characters.
	 */
	private static function cut( string $text, int $length ): string {
		return mb_substr( $text, 0, $length, 'UTF-8' );
	}
}
