<?php
/**
 * Phone numbers, search texts and log messages.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Parcelpoint\Domain\Phone;
use Parcelpoint\Domain\Scrubber;
use Parcelpoint\Domain\SearchText;

final class TextTest extends TestCase {

	/** @dataProvider phones */
	public function test_phone( string $input, ?string $expected ): void {
		self::assertSame( $expected, Phone::normalize( $input ) );
	}

	/** @return array<string, array{string, string|null}> */
	public static function phones(): array {
		return array(
			'national'          => array( '067 123 45 67', '380671234567' ),
			'international'     => array( '+38 (067) 123-45-67', '380671234567' ),
			'digits'            => array( '380671234567', '380671234567' ),
			'old long distance' => array( '80671234567', '380671234567' ),
			'double zero'       => array( '00380671234567', '380671234567' ),
			'too short'         => array( '067 123 45 6', null ),
			'too long'          => array( '067 123 45 678', null ),
			'Polish'            => array( '+48 601 234 567', null ),
			'empty'             => array( '', null ),
		);
	}

	public function test_search_ignores_case_punctuation_and_apostrophes(): void {
		self::assertSame( 'камянець подільський', SearchText::normalize( ' Кам’янець-Подільський ' ) );
		self::assertSame( SearchText::normalize( "Кам'янець" ), SearchText::normalize( 'Камʼянець' ) );
	}

	/** @dataProvider names */
	public function test_latin_names_follow_the_official_table( string $name, string $latin ): void {
		self::assertSame( $latin, SearchText::latin_name( $name ) );
	}

	/** @return array<string, array{string, string}> */
	public static function names(): array {
		return array(
			'Kyiv'              => array( 'Київ', 'Kyiv' ),
			'Zaporizhzhia'      => array( 'Запоріжжя', 'Zaporizhzhia' ),
			'Yaremche'          => array( 'Яремче', 'Yaremche' ),
			'Zghorany'          => array( 'Згорани', 'Zghorany' ),
			'Ivano-Frankivsk'   => array( 'Івано-Франківськ', 'Ivano-Frankivsk' ),
			'Bila Tserkva'      => array( 'Біла Церква', 'Bila Tserkva' ),
		);
	}

	public function test_logs_hold_neither_the_key_nor_personal_data(): void {
		$text = Scrubber::clean( 'Key abc123secret, phone +38 (067) 123-45-67, mail a.b@example.com, /apiKey/zzz999/', 'abc123secret' );

		foreach ( array( 'abc123secret', '067', 'example.com', 'zzz999' ) as $leak ) {
			self::assertStringNotContainsString( $leak, $text );
		}
	}

	public function test_an_address_with_the_key_is_cleaned_too(): void {
		self::assertStringNotContainsString( 'k%2Fey', Scrubber::clean( 'GET /type/pdf/apiKey/k%2Fey failed', 'k/ey' ) );
	}

	public function test_short_numbers_stay_readable(): void {
		self::assertSame( 'HTTP 503 after 20001 ms', Scrubber::clean( 'HTTP 503 after 20001 ms' ) );
	}
}
