<?php
/**
 * Parcel, packer and limits of a point.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Parcelpoint\Domain\Item;
use Parcelpoint\Domain\Packer;
use Parcelpoint\Domain\Parcel;
use Parcelpoint\Domain\Point;
use Parcelpoint\Domain\PointKind;
use Parcelpoint\Domain\Refusal;

final class ParcelTest extends TestCase {

	private static function packer(): Packer {
		return new Packer( 0.5, new Parcel( 1, 30, 20, 10 ) );
	}

	/** @param array{float, float, float} $sides Limits. */
	private static function point( float $weight, array $sides, bool $is_open = true ): Point {
		return new Point( 'ref', 'city', PointKind::Locker, 1, 'Point', $is_open, $weight, $sides );
	}

	public function test_items_are_stacked_on_their_smallest_side(): void {
		$parcel = self::packer()->pack( array( new Item( 3, 0.3, 2, 21, 15 ), new Item( 1, 1, 10, 25, 5 ) ) );

		self::assertSame( 1.9, $parcel->weight );
		self::assertSame( array( 25.0, 15.0, 11.0 ), $parcel->sides );
	}

	public function test_items_without_measurements_share_the_default_box(): void {
		$parcel = self::packer()->pack( array( new Item( 4, null, null, null, null ) ) );

		self::assertSame( 2.0, $parcel->weight );
		self::assertSame( array( 30.0, 20.0, 10.0 ), $parcel->sides );
	}

	public function test_an_empty_cart_still_gives_a_valid_parcel(): void {
		self::assertSame( Parcel::MIN_WEIGHT, self::packer()->pack( array() )->weight );
	}

	public function test_refunded_items_do_not_count(): void {
		self::assertSame( 0.3, self::packer()->pack( array( new Item( 0, 9, 90, 90, 90 ), new Item( 1, 0.3, 1, 1, 1 ) ) )->weight );
	}

	/** @dataProvider invalid_measurements */
	public function test_a_parcel_needs_positive_numbers( float $weight, float $length ): void {
		$this->expectException( \InvalidArgumentException::class );
		new Parcel( $weight, $length, 1, 1 );
	}

	/** @return array<string, array{float, float}> */
	public static function invalid_measurements(): array {
		return array(
			'zero weight'   => array( 0, 1 ),
			'negative side' => array( 1, -1 ),
			'not a number'  => array( NAN, 1 ),
			'infinite'      => array( 1, INF ),
		);
	}

	public function test_a_parcel_may_be_turned_to_fit(): void {
		self::assertNull( self::point( 20, array( 40.0, 30.0, 60.0 ) )->refusal( new Parcel( 5, 30, 60, 40 ) ) );
	}

	public function test_a_side_that_is_too_long_is_refused(): void {
		self::assertSame( Refusal::Size, self::point( 20, array( 40.0, 30.0, 60.0 ) )->refusal( new Parcel( 5, 61, 5, 5 ) ) );
	}

	public function test_weight_is_checked_up_to_the_limit(): void {
		self::assertNull( self::point( 20, array( 0.0, 0.0, 0.0 ) )->refusal( new Parcel( 20, 1, 1, 1 ) ) );
		self::assertSame( Refusal::Weight, self::point( 20, array( 0.0, 0.0, 0.0 ) )->refusal( new Parcel( 20.01, 1, 1, 1 ) ) );
	}

	public function test_no_stated_limit_means_no_limit(): void {
		self::assertNull( self::point( 0, array( 0.0, 0.0, 0.0 ) )->refusal( new Parcel( 900, 300, 100, 100 ) ) );
	}

	public function test_a_closed_point_takes_nothing(): void {
		self::assertSame( Refusal::Closed, self::point( 0, array( 0.0, 0.0, 0.0 ), false )->refusal( new Parcel( 1, 1, 1, 1 ) ) );
	}
}
