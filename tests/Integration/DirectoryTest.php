<?php
/**
 * Directory download and search.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Tests\Integration;

use Parcelpoint\Directory\Sync;
use Parcelpoint\Domain\PointKind;
use Parcelpoint\Plugin;
use Parcelpoint\Scheduler;

final class DirectoryTest extends IntegrationTestCase {

	protected function tearDown(): void {
		delete_option( Sync::OPTION );
	}

	public function test_cities_are_found_in_both_alphabets(): void {
		$directory = Plugin::instance()->directory();

		self::assertSame( 'Львів', $directory->search_cities( 'льв' )[0]->name );
		self::assertSame( 'Львів', $directory->search_cities( 'Lv' )[0]->name );
		self::assertSame( array(), $directory->search_cities( 'ьвів' ), 'Only the beginning of the name counts.' );
		self::assertSame( array(), $directory->search_cities( 'Л%в' ), 'No wildcards.' );
	}

	public function test_no_table_mixes_character_sets(): void {
		global $wpdb;

		// wpdb takes a mix for ASCII and then refuses every query with Cyrillic letters.
		$charset = new \ReflectionMethod( \wpdb::class, 'get_table_charset' );

		foreach ( array( 'cities', 'points', 'shipments' ) as $table ) {
			self::assertStringStartsWith( 'utf8', (string) $charset->invoke( $wpdb, $wpdb->prefix . "parcelpoint_$table" ) );
		}
	}

	public function test_the_exact_number_comes_first_and_closed_points_are_missing(): void {
		$directory = Plugin::instance()->directory();
		$city      = $directory->search_cities( 'Львів' )[0]->ref;

		self::assertSame( 5, $directory->search_points( $city, '5', PointKind::Branch )[0]->number );

		foreach ( $directory->search_points( $city, '', null, 500 ) as $point ) {
			self::assertTrue( $point->is_open );
		}
	}

	public function test_a_download_goes_on_where_it_failed_and_the_old_directory_stays_until_then(): void {
		$plugin = Plugin::instance();
		$before = $plugin->directory()->active();

		$plugin->sync()->start();
		self::control( 'down', 'getWarehouses', 1 );
		self::assertFalse( $plugin->sync()->run( 60 ) );

		$state = Sync::state();
		self::assertNotNull( $state );
		self::assertSame( array( 'points', 1, 1 ), array( $state['stage'], $state['page'], $state['failures'] ) );
		self::assertSame( $before, $plugin->directory()->active() );
		self::assertNotEmpty( $plugin->directory()->search_cities( 'Львів' ) );
		self::assertSame( 1, self::pending( Scheduler::SYNC_STEP ) );

		$cities = count( self::requests( 'getCities' ) );
		self::assertTrue( $plugin->sync()->run( 60 ) );
		self::assertCount( $cities, self::requests( 'getCities' ), 'The cities were downloaded twice.' );
		self::assertGreaterThan( $before['generation'], $plugin->directory()->active()['generation'] );
		self::assertSame( $before['points'], $plugin->directory()->active()['points'] );
		self::assertNull( Sync::state() );
		self::assertSame( 0, self::pending( Scheduler::SYNC_STEP ) );
	}

	public function test_the_download_needs_no_key(): void {
		$plugin = Plugin::instance();
		$plugin->sync()->start();
		$plugin->sync()->run( 60 );

		foreach ( array_merge( self::requests( 'getCities' ), self::requests( 'getWarehouses' ) ) as $request ) {
			self::assertFalse( $request['hasKey'] );
		}
	}

	public function test_a_suspiciously_short_list_is_refused(): void {
		$plugin = Plugin::instance();
		$before = $plugin->directory()->active();
		update_option( 'parcelpoint_directory', array( 'points' => 90000 ) + $before );

		$plugin->sync()->start();
		self::assertFalse( $plugin->sync()->run( 60 ) );
		self::assertSame( $before['generation'], $plugin->directory()->active()['generation'] );
		self::assertStringContainsString( 'incomplete', Sync::state()['error'] ?? '' );

		update_option( 'parcelpoint_directory', $before );
	}

	public function test_the_search_route(): void {
		$request = new \WP_REST_Request( 'GET', '/parcelpoint/v1/cities' );
		$request->set_param( 'search', 'Одес' );
		wp_set_current_user( 0 );
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status() );
		self::assertStringContainsString( 'Одеса', (string) wp_json_encode( $response->get_data(), JSON_UNESCAPED_UNICODE ) );
	}
}
