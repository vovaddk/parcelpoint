<?php
/**
 * Status codes of the carrier.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Parcelpoint\Carrier\NovaPoshta\NovaPoshta;
use Parcelpoint\Domain\TrackingStage;

final class StageTest extends TestCase {

	/** @dataProvider codes */
	public function test_stage( int $code, TrackingStage $stage ): void {
		self::assertSame( $stage, NovaPoshta::stage( $code ) );
	}

	/** @return array<string, array{int, TrackingStage}> */
	public static function codes(): array {
		return array(
			'label printed'  => array( 1, TrackingStage::Registered ),
			'deleted'        => array( 2, TrackingStage::Removed ),
			'not found'      => array( 3, TrackingStage::Unknown ),
			'on its way'     => array( 5, TrackingStage::InTransit ),
			'at the branch'  => array( 7, TrackingStage::Arrived ),
			'in the locker'  => array( 8, TrackingStage::Arrived ),
			'collected'      => array( 9, TrackingStage::Delivered ),
			'refused'        => array( 103, TrackingStage::Refused ),
			'a new code'     => array( 999, TrackingStage::Unknown ),
		);
	}

	public function test_an_unknown_code_does_not_end_the_tracking(): void {
		self::assertFalse( TrackingStage::Unknown->is_final() );
		self::assertTrue( TrackingStage::Delivered->is_final() );
	}
}
