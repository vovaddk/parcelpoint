<?php
/**
 * Text for searching.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Domain;

/**
 * Makes names comparable: case, apostrophes and the alphabet do not matter.
 */
final class SearchText {

	/**
	 * Official transliteration of 2010 (Cabinet of Ministers, resolution 55), the one on road signs and in passports.
	 */
	// phpcs:disable WordPress.Arrays -- One line per letter would hide the table.
	private const LATIN = array(
		'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'h', 'ґ' => 'g', 'д' => 'd', 'е' => 'e', 'є' => 'ie', 'ж' => 'zh',
		'з' => 'z', 'и' => 'y', 'і' => 'i', 'ї' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
		'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'kh', 'ц' => 'ts',
		'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch', 'ь' => '', 'ю' => 'iu', 'я' => 'ia',
	);

	private const WORD_START = array( 'є' => 'ye', 'ї' => 'yi', 'й' => 'y', 'ю' => 'yu', 'я' => 'ya' );
	// phpcs:enable WordPress.Arrays

	/**
	 * Lower case, no apostrophes, single spaces.
	 *
	 * @param string $text Text.
	 */
	public static function normalize( string $text ): string {
		$text = mb_strtolower( $text, 'UTF-8' );
		$text = (string) preg_replace( '/[\'’ʼ`´"«»“”]+/u', '', $text );

		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) );
	}

	/**
	 * Latin spelling of a Ukrainian name, normalized: "Запоріжжя" is "zaporizhzhia".
	 *
	 * @param string $text Text.
	 */
	public static function latin( string $text ): string {
		$words = explode( ' ', self::normalize( $text ) );

		foreach ( $words as $index => $word ) {
			$first           = mb_substr( $word, 0, 1, 'UTF-8' );
			$start           = isset( self::WORD_START[ $first ] ) ? self::WORD_START[ $first ] . mb_substr( $word, 1, null, 'UTF-8' ) : $word;
			$words[ $index ] = strtr( str_replace( 'зг', 'zgh', $start ), self::LATIN );
		}

		return implode( ' ', $words );
	}

	/**
	 * Latin spelling for display: "Івано-Франківськ" is "Ivano-Frankivsk".
	 *
	 * @param string $name Name of a place.
	 */
	public static function latin_name( string $name ): string {
		$parts = (array) preg_split( '/([\s\-]+)/u', $name, -1, PREG_SPLIT_DELIM_CAPTURE );

		return implode( '', array_map( static fn( $part ): string => 1 === preg_match( '/\p{L}/u', (string) $part ) ? ucfirst( self::latin( (string) $part ) ) : (string) $part, $parts ) );
	}
}
