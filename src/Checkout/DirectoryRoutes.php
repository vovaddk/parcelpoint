<?php
/**
 * Search for the picker.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

use Parcelpoint\Directory\Directory;
use Parcelpoint\Domain\City;
use Parcelpoint\Domain\Parcel;
use Parcelpoint\Domain\Point;
use Parcelpoint\Domain\PointKind;
use Parcelpoint\Domain\SearchText;
use Parcelpoint\RefusalText;

/**
 * Public REST routes that search the directory. They read public data from the shop's own tables and change nothing.
 */
final class DirectoryRoutes {

	public const NAMESPACE = 'parcelpoint/v1';

	private const REF = '^[0-9a-zA-Z-]{1,36}$';

	/**
	 * Constructor.
	 *
	 * @param Directory $directory Directory.
	 */
	public function __construct( private readonly Directory $directory ) {}

	/**
	 * Registers the routes.
	 */
	public function register(): void {
		$search = array(
			'type'      => 'string',
			'default'   => '',
			'maxLength' => 100,
		);

		register_rest_route(
			self::NAMESPACE,
			'/cities',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'cities' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'search' => $search ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/points',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'points' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'city'   => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => self::REF,
					),
					'search' => $search,
					'kind'   => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array( '', PointKind::Branch->value, PointKind::Locker->value ),
					),
					'parcel' => array(
						'type'    => 'string',
						'default' => '',
						'pattern' => '^([0-9.]{1,10}x[0-9.]{1,10}x[0-9.]{1,10}x[0-9.]{1,10})?$',
					),
				),
			)
		);
	}

	/**
	 * Cities by the beginning of the name.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function cities( \WP_REST_Request $request ): \WP_REST_Response {
		return self::respond( array_map( self::city( ... ), $this->directory->search_cities( (string) $request['search'] ) ) );
	}

	/**
	 * Points of a city.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function points( \WP_REST_Request $request ): \WP_REST_Response {
		$parcel = self::parcel( (string) $request['parcel'] );
		$points = $this->directory->search_points( (string) $request['city'], (string) $request['search'], PointKind::tryFrom( (string) $request['kind'] ) );

		return self::respond( array_map( static fn( Point $point ): array => self::point( $point, $parcel ), $points ) );
	}

	/**
	 * City for the browser. Latin letters are added for shops in other languages.
	 *
	 * @param City $city City.
	 *
	 * @return array{ref: string, name: string, area: string}
	 */
	public static function city( City $city ): array {
		return array(
			'ref'  => $city->ref,
			'name' => str_starts_with( determine_locale(), 'uk' ) ? $city->name : $city->name . ' (' . SearchText::latin_name( $city->name ) . ')',
			'area' => $city->area,
		);
	}

	/**
	 * Point for the browser.
	 *
	 * @param Point       $point  Point.
	 * @param Parcel|null $parcel Parcel it should take.
	 *
	 * @return array{ref: string, name: string, kind: string, problem: string}
	 */
	public static function point( Point $point, ?Parcel $parcel ): array {
		$refusal = null === $parcel ? null : $point->refusal( $parcel );

		return array(
			'ref'     => $point->ref,
			'name'    => $point->name,
			'kind'    => $point->kind->value,
			'problem' => null === $refusal ? '' : RefusalText::of( $refusal ),
		);
	}

	/**
	 * Parcel from "weight x length x width x height", or null.
	 *
	 * @param string $text Text.
	 */
	private static function parcel( string $text ): ?Parcel {
		$values = array_map( 'floatval', explode( 'x', $text ) );

		try {
			return 4 === count( $values ) ? new Parcel( ...$values ) : null;
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Answer that may be kept for a while. The directory changes once a day.
	 *
	 * @param list<array<string, string>> $rows Rows.
	 */
	private static function respond( array $rows ): \WP_REST_Response {
		return new \WP_REST_Response( $rows, 200, array( 'Cache-Control' => 'public, max-age=300' ) );
	}
}
