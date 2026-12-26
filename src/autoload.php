<?php
/**
 * Class loader. The plugin has no Composer dependencies at runtime, so it ships its own.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, 'Parcelpoint\\' ) ) {
			return;
		}

		$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class_name, strlen( 'Parcelpoint\\' ) ) ) . '.php';

		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);
