<?php
/**
 * Admin screens, permissions, privacy, storage of orders and uninstallation.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Tests\Integration;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Parcelpoint\Admin\SettingsScreen;
use Parcelpoint\OrderPoint;
use Parcelpoint\Plugin;
use Parcelpoint\Scheduler;
use Parcelpoint\Settings;
use Parcelpoint\Shipment\LabelError;
use Parcelpoint\Shipment\State;

final class AdminTest extends IntegrationTestCase {

	protected function tearDown(): void {
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
	}

	/**
	 * Calls the AJAX action of the order panel.
	 *
	 * @param array<string, string> $input Input.
	 *
	 * @return array<string, mixed>|null Answer, or null when the request was refused before.
	 */
	private static function ajax( \WC_Order $order, array $input, ?string $nonce = null ): ?array {
		$_POST    = array( 'order' => (string) $order->get_id(), '_ajax_nonce' => $nonce ?? wp_create_nonce( 'parcelpoint_label' . $order->get_id() ) ) + $input;
		$_REQUEST = $_POST;
		$handler  = static fn() => static function (): void {
			throw new \RuntimeException( 'die' );
		};

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $handler );
		ob_start();

		try {
			do_action( 'wp_ajax_parcelpoint_label' );
		} catch ( \RuntimeException ) {
			unset( $handler );
		}

		remove_all_filters( 'wp_die_ajax_handler' );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$answer = json_decode( (string) ob_get_clean(), true );

		return is_array( $answer ) ? $answer : null;
	}

	/** @return array<string, string> */
	private static function form( \WC_Order $order ): array {
		return array(
			'operation' => 'create',
			'point'     => OrderPoint::ref( $order ),
			'weight'    => '1,5',
			'length'    => '20',
			'width'     => '15',
			'height'    => '10',
			'value'     => '300',
		);
	}

	public function test_orders_are_stored_where_this_run_wants_them(): void {
		self::assertSame( 'hpos' === getenv( 'TEST_ORDER_STORAGE' ), OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	public function test_the_plugin_is_declared_compatible(): void {
		$features = FeaturesUtil::get_compatible_features_for_plugin( 'parcelpoint/parcelpoint.php' );

		self::assertContains( 'custom_order_tables', $features['compatible'] );
		self::assertContains( 'cart_checkout_blocks', $features['compatible'] );
	}

	public function test_the_panel_creates_a_label(): void {
		$order  = self::order();
		$answer = self::ajax( $order, self::form( $order ) );

		self::assertTrue( $answer['success'] ?? false );
		self::assertSame( '', $answer['data']['message'] );
		self::assertSame( '1.5', self::requests( 'save' )[1]['properties']['Weight'] );
		self::assertStringContainsString( self::labels()[0]['IntDocNumber'], $answer['data']['html'] );
	}

	public function test_the_panel_can_change_the_point(): void {
		$order  = self::order();
		$other  = self::point( 'Одеса' );
		$answer = self::ajax( $order, array( 'point' => $other->ref ) + self::form( $order ) );

		self::assertSame( 'Одеса', $answer['data']['address']['city'] ?? '' );
		self::assertSame( $other->ref, OrderPoint::ref( self::reload( $order ) ) );
		self::assertSame( $other->ref, self::requests( 'save' )[1]['properties']['RecipientAddress'] );
	}

	public function test_without_permission_or_nonce_nothing_happens(): void {
		$order = self::order();
		self::ajax( $order, self::form( $order ), 'wrong' );

		$customer = wp_insert_user( array( 'user_login' => 'c' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
		self::assertIsInt( $customer );
		wp_set_current_user( $customer );
		$answer = self::ajax( $order, self::form( $order ) );

		self::assertFalse( $answer['success'] ?? true );
		self::assertCount( 0, self::requests( 'save' ) );
	}

	public function test_the_key_is_never_printed(): void {
		wp_set_current_user( 1 );
		$settings = apply_filters( 'woocommerce_get_settings_shipping', array(), SettingsScreen::SECTION );
		self::assertNotEmpty( $settings );
		ob_start();
		\WC_Admin_Settings::output_fields( $settings );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="' . Settings::API_KEY . '"', $html );
		self::assertStringNotContainsString( self::KEY, $html );
	}

	public function test_an_empty_key_field_keeps_the_saved_key(): void {
		$settings = apply_filters( 'woocommerce_get_settings_shipping', array(), SettingsScreen::SECTION );
		$_POST    = array( Settings::API_KEY => '' );
		\WC_Admin_Settings::save_fields( $settings, $_POST );
		self::assertSame( self::KEY, get_option( Settings::API_KEY ) );

		// The form had no other fields, so they are empty now.
		self::setUpBeforeClass();
	}

	public function test_the_bulk_action_plans_one_job_per_order_without_a_label(): void {
		$first  = self::order();
		$second = self::order();
		$labels = Plugin::instance()->labels();
		$labels->create( $first, $labels->draft( $first ) );
		$screen = OrderUtil::custom_orders_table_usage_is_enabled() ? 'woocommerce_page_wc-orders' : 'edit-shop_order';
		$url    = apply_filters( "handle_bulk_actions-$screen", 'https://example.test/', 'parcelpoint_create', array( $first->get_id(), $second->get_id(), $second->get_id() ) );

		self::assertStringContainsString( 'parcelpoint_queued=1', $url );
		self::assertSame( 1, self::pending( Scheduler::CREATE_LABEL ) );

		do_action( Scheduler::CREATE_LABEL, $second->get_id(), 1 );
		self::assertCount( 2, self::labels() );
	}

	public function test_personal_data_is_exported_and_erased(): void {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		$labels->create( $order, $labels->draft( $order ) );
		$number = self::labels()[0]['IntDocNumber'];
		$export = \WC_Privacy_Exporters::order_data_exporter( 'olena@example.test', 1 );

		self::assertStringContainsString( $number, (string) wp_json_encode( $export ) );

		\WC_Privacy_Erasers::remove_order_personal_data( $order );
		$shipment = Plugin::instance()->shipments()->find( $order->get_id() );
		self::assertSame( '', OrderPoint::ref( self::reload( $order ) ) );
		self::assertNull( $shipment?->label );
		self::assertSame( State::Created, $shipment?->state, 'The order still cannot get a second label.' );
	}

	public function test_erased_data_does_not_come_back_with_a_late_answer(): void {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		self::control( 'lost', 'InternetDocumentGeneral.save' );

		try {
			$labels->create( $order, $labels->draft( $order ) );
			self::fail( 'The answer was lost.' );
		} catch ( LabelError ) {
			self::control( 'ok' );
		}

		\WC_Privacy_Erasers::remove_order_personal_data( $order );
		$labels->check_in_background( $order->get_id(), 1 );

		$shipment = Plugin::instance()->shipments()->find( $order->get_id() );
		self::assertSame( State::Created, $shipment?->state );
		self::assertNull( $shipment->label );
		self::assertStringNotContainsString( self::labels()[0]['IntDocNumber'], implode( self::notes( $order ) ) );
	}

	public function test_the_ukrainian_translation_is_loaded(): void {
		$ukrainian = static fn(): string => 'uk';
		$text      = static fn(): string => __( 'Print label', 'parcelpoint' );
		self::assertSame( 'Print label', $text() );

		add_filter( 'locale', $ukrainian );
		unload_textdomain( 'parcelpoint', true );
		$translated = $text();
		remove_filter( 'locale', $ukrainian );
		unload_textdomain( 'parcelpoint', true );

		self::assertMatchesRegularExpression( '/\p{Cyrillic}/u', $translated );
		self::assertSame( 'Print label', $text() );
	}

	public function test_deleting_an_order_deletes_its_shipment(): void {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		$labels->create( $order, $labels->draft( $order ) );
		$id = $order->get_id();
		$order->delete( true );

		self::assertNull( Plugin::instance()->shipments()->find( $id ) );
	}

	public function test_uninstalling_leaves_nothing_behind(): void {
		global $wpdb;

		$order = self::order();
		// WordPress deletes plugins while WooCommerce may be switched off or gone.
		$process = proc_open( array( PHP_BINARY, __DIR__ . '/uninstall.php' ), array( 1 => array( 'pipe', 'w' ) ), $pipes );
		self::assertIsResource( $process );
		self::assertSame( 'done', stream_get_contents( $pipes[1] ) );
		proc_close( $process );
		wp_cache_flush();

		self::assertSame( array(), $wpdb->get_col( "SHOW TABLES LIKE '%parcelpoint%'" ) );
		self::assertSame( array(), $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%parcelpoint%'" ) );
		self::assertSame( '', OrderPoint::ref( self::reload( $order ) ) );
		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_shipping_zone_methods WHERE method_id = %s", 'parcelpoint' ) ) );
		self::assertSame( 0, self::pending( Scheduler::TRACK ) );

		// Ready for the next test.
		foreach ( \WC_Shipping_Zones::get_zones() as $zone ) {
			\WC_Shipping_Zones::delete_zone( $zone['zone_id'] );
		}

		self::$method = 0;
		Plugin::instance()->install();
		self::assertSame( 1, self::pending( Scheduler::SYNC_NOW ) );
		self::setUpBeforeClass();
		self::assertTrue( Plugin::instance()->directory()->is_ready() );
	}
}
