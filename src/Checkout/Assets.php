<?php
/**
 * Scripts and styles.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

/**
 * Registers the files of the plugin. Whoever needs one enqueues it.
 */
final class Assets {

	public const PICKER = 'parcelpoint-picker';

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_files' ) );
	}

	/**
	 * Registers the files.
	 */
	public function register_files(): void {
		$this->script( self::PICKER, 'picker.js', array() );
		$this->script( 'parcelpoint-classic', 'classic.js', array( 'jquery', self::PICKER ) );
		$this->script( 'parcelpoint-block', 'block.js', array( 'wp-element', 'wp-data', 'wc-blocks-checkout', 'wc-blocks-data-store', self::PICKER ) );
		$this->script( 'parcelpoint-block-editor', 'block-editor.js', array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-i18n' ) );
		$this->script( 'parcelpoint-admin', 'admin.js', array( self::PICKER ) );

		wp_register_style( self::PICKER, plugins_url( 'assets/picker.css', PARCELPOINT_FILE ), array(), self::version( 'picker.css' ) );
		wp_register_style( 'parcelpoint-admin', plugins_url( 'assets/admin.css', PARCELPOINT_FILE ), array( self::PICKER ), self::version( 'admin.css' ) );

		wp_add_inline_script( self::PICKER, 'window.parcelpoint = ' . wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Addresses and texts for the picker.
	 *
	 * @return array{cities: string, points: string, text: array<string, string>}
	 */
	private static function config(): array {
		return array(
			'cities' => rest_url( DirectoryRoutes::NAMESPACE . '/cities' ),
			'points' => rest_url( DirectoryRoutes::NAMESPACE . '/points' ),
			'text'   => array(
				'city'        => __( 'City or village', 'parcelpoint' ),
				'cityHint'    => __( 'Type the first letters, in Ukrainian or in Latin letters.', 'parcelpoint' ),
				'point'       => __( 'Branch or parcel locker', 'parcelpoint' ),
				'pointHint'   => __( 'Type the number or the street.', 'parcelpoint' ),
				'pointLocked' => __( 'Choose the city first.', 'parcelpoint' ),
				'kind'        => __( 'Show', 'parcelpoint' ),
				'all'         => __( 'All', 'parcelpoint' ),
				'branch'      => __( 'Branches', 'parcelpoint' ),
				'locker'      => __( 'Parcel lockers', 'parcelpoint' ),
				'loading'     => __( 'Searching…', 'parcelpoint' ),
				'nothing'     => __( 'Nothing found.', 'parcelpoint' ),
				/* translators: %d: number of search results. */
				'found'       => __( 'Results: %d. Use the arrow keys to choose.', 'parcelpoint' ),
				'failed'      => __( 'The search does not work right now. Please try again.', 'parcelpoint' ),
				'fromList'    => __( 'Please choose an entry from the list.', 'parcelpoint' ),
				'required'    => __( 'Please choose a Nova Poshta branch or parcel locker.', 'parcelpoint' ),
				'notSaved'    => __( 'Your choice was not saved. Please choose again.', 'parcelpoint' ),
			),
		);
	}

	/**
	 * Registers a script.
	 *
	 * @param non-empty-string       $handle       Handle.
	 * @param non-empty-string       $file         File in assets.
	 * @param list<non-empty-string> $dependencies Handles it needs.
	 */
	private function script( string $handle, string $file, array $dependencies ): void {
		wp_register_script( $handle, plugins_url( '', PARCELPOINT_FILE ) . '/assets/' . $file, $dependencies, self::version( $file ), array( 'in_footer' => true ) );
	}

	/**
	 * Version of a file. While scripts are being debugged it changes with the file.
	 *
	 * @param string $file File in assets.
	 */
	private static function version( string $file ): string {
		return defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? (string) filemtime( dirname( PARCELPOINT_FILE ) . '/assets/' . $file ) : PARCELPOINT_VERSION;
	}
}
