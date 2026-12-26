<?php
/**
 * Labels: exactly one per order, whatever happens on the way.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Tests\Integration;

use Parcelpoint\Carrier\LabelRequest;
use Parcelpoint\Domain\Parcel;
use Parcelpoint\Domain\PointKind;
use Parcelpoint\OrderPoint;
use Parcelpoint\Plugin;
use Parcelpoint\Scheduler;
use Parcelpoint\Shipment\LabelError;
use Parcelpoint\Shipment\Shipments;
use Parcelpoint\Shipment\State;

final class LabelTest extends IntegrationTestCase {

	private static function create( \WC_Order $order ): ?LabelError {
		try {
			$labels = Plugin::instance()->labels();
			$labels->create( $order, $labels->draft( $order ) );
		} catch ( LabelError $error ) {
			return $error;
		}

		return null;
	}

	private static function state( \WC_Order $order ): ?State {
		return Plugin::instance()->shipments()->find( $order->get_id() )?->state;
	}

	/** Moves the last request into the past, as if the time had gone by. */
	private static function wait( \WC_Order $order ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET claimed_at = claimed_at - %d, requested_at = GREATEST( requested_at, %d ) - %d WHERE order_id = %d', $wpdb->prefix . 'parcelpoint_shipments', Shipments::LEASE + 60, Shipments::LEASE + 60, Shipments::LEASE + 60, $order->get_id() ) );
	}

	public function test_a_label_is_created_with_the_data_of_the_order(): void {
		$order = self::order( self::point( 'Львів', PointKind::Locker ) );

		self::assertNull( self::create( $order ) );

		$request  = self::requests( 'save' )[1]['properties'];
		$shipment = Plugin::instance()->shipments()->find( $order->get_id() );
		self::assertSame( self::labels()[0]['IntDocNumber'], $shipment?->label?->number );
		self::assertSame( array( '380671234567', '200', '0.5', 'Sender' ), array( $request['RecipientsPhone'], $request['Cost'], $request['Weight'], $request['PayerType'] ) );
		self::assertStringContainsString( (string) $shipment?->label?->number, self::notes( $order )[0] );
	}

	public function test_a_second_click_returns_the_same_label(): void {
		$order = self::order();

		self::assertNull( self::create( $order ) );
		self::assertNull( self::create( self::reload( $order ) ) );
		self::assertCount( 1, self::labels() );
	}

	public function test_only_one_of_two_requests_gets_the_claim(): void {
		$order     = self::order();
		$shipments = Plugin::instance()->shipments();

		self::assertNotNull( $shipments->claim( $order->get_id() ) );
		self::assertNull( $shipments->claim( $order->get_id() ) );
		self::assertStringContainsString( 'right now', (string) self::create( $order )?->getMessage() );
		self::assertCount( 0, self::labels() );
	}

	public function test_a_lost_answer_never_makes_a_second_label(): void {
		$order = self::order();
		self::fail_label( $order, 'lost' );

		self::assertSame( State::Uncertain, self::state( $order ) );
		self::assertCount( 1, self::labels() );
		self::assertNotNull( self::create( $order ), 'A new label must not be requested while the last one is in doubt.' );
		self::assertCount( 1, self::labels() );
		self::assertGreaterThan( 0, self::pending( Scheduler::CHECK_LABEL ) );

		Plugin::instance()->labels()->check_in_background( $order->get_id(), 1 );

		$shipment = Plugin::instance()->shipments()->find( $order->get_id() );
		self::assertSame( State::Created, $shipment?->state );
		self::assertSame( self::labels()[0]['IntDocNumber'], $shipment->label?->number );
	}

	public function test_a_request_that_really_failed_can_be_repeated_after_the_check(): void {
		$order = self::order();
		self::fail_label( $order, 'refuse' );
		$labels = Plugin::instance()->labels();

		self::assertSame( State::Uncertain, $labels->check( $order )?->state, 'Not in the list yet is no proof.' );
		self::wait( $order );
		self::assertSame( State::Failed, $labels->check( $order )?->state );
		self::assertNull( self::create( $order ) );
		self::assertCount( 1, self::labels() );
	}

	public function test_a_label_that_turns_up_after_the_check_is_adopted(): void {
		$order = self::order();
		self::fail_label( $order, 'refuse' );
		self::wait( $order );
		Plugin::instance()->labels()->check( $order );
		$shipment = Plugin::instance()->shipments()->find( $order->get_id() );
		self::assertNotNull( $shipment );

		// The first request got through very late.
		$carrier = Plugin::instance()->carrier();
		$request = self::request( $order, $shipment->reference );
		$late    = $carrier->create_label( $request, $carrier->register_recipient( $request ) );

		self::assertNull( self::create( $order ) );
		self::assertCount( 1, self::labels() );
		self::assertSame( $late->number, Plugin::instance()->shipments()->find( $order->get_id() )?->label?->number );
	}

	public function test_an_outage_before_the_request_leaves_no_doubt(): void {
		$order = self::order();
		self::control( 'down' );
		$error = self::create( $order );

		self::assertTrue( $error?->is_temporary );
		self::assertSame( State::Failed, self::state( $order ) );

		self::control( 'ok' );
		self::assertNull( self::create( $order ) );
		self::assertCount( 1, self::labels() );
	}

	public function test_a_process_that_died_before_the_request_does_not_block_the_order(): void {
		$order = self::order();
		Plugin::instance()->shipments()->claim( $order->get_id() );
		self::wait( $order );

		self::assertNull( self::create( $order ) );
		self::assertCount( 1, self::labels() );
	}

	public function test_a_process_that_died_after_the_request_does(): void {
		$order     = self::order();
		$shipments = Plugin::instance()->shipments();
		$claim     = $shipments->claim( $order->get_id() );
		self::assertNotNull( $claim );
		self::assertTrue( $shipments->mark_doubtful( $claim ) );
		self::wait( $order );

		self::assertNotNull( self::create( $order ) );
		self::assertCount( 0, self::labels() );
		self::assertSame( State::Failed, Plugin::instance()->labels()->check( $order )?->state );
	}

	public function test_after_a_deletion_there_can_be_a_new_label(): void {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		self::create( $order );
		$first = Plugin::instance()->shipments()->find( $order->get_id() );
		$labels->delete( $order );

		self::assertCount( 0, self::labels() );
		self::assertNull( self::create( $order ) );
		$second = Plugin::instance()->shipments()->find( $order->get_id() );
		self::assertNotSame( $first?->reference, $second?->reference );
		self::assertCount( 1, self::labels() );
	}

	public function test_a_label_without_a_number_in_the_list_is_no_proof_of_absence(): void {
		$order = self::order();
		$strip = static fn( string $body ): string => (string) preg_replace( '/"IntDocNumber":"\d+"/', '"IntDocNumber":""', $body );

		self::with_answers( 'save', $strip, static fn() => self::assertNotNull( self::create( $order ) ) );
		self::wait( $order );
		self::with_answers( 'getDocumentList', $strip, static fn() => Plugin::instance()->labels()->check( $order ) );

		self::assertSame( State::Uncertain, self::state( $order ) );
		self::assertCount( 1, self::labels() );
	}

	public function test_a_list_that_ends_too_early_is_no_proof_of_absence(): void {
		$order = self::order();
		self::fail_label( $order, 'lost' );
		self::wait( $order );
		// The carrier ignores the page number and shows other labels only.
		$other = static fn(): string => (string) wp_json_encode( array( 'success' => true, 'data' => array( array( 'Ref' => 'x', 'IntDocNumber' => '1', 'InfoRegClientBarcodes' => 'x' ) ), 'info' => array( 'totalCount' => 200 ) ) );
		self::with_answers( 'getDocumentList', $other, static fn() => Plugin::instance()->labels()->check( $order ) );

		self::assertSame( State::Uncertain, self::state( $order ) );
	}

	public function test_the_lease_starts_anew_with_the_decisive_request(): void {
		global $wpdb;

		$order     = self::order();
		$shipments = Plugin::instance()->shipments();
		$claim     = $shipments->claim( $order->get_id() );
		self::assertNotNull( $claim );
		$age = static fn( int $seconds ) => $wpdb->query( $wpdb->prepare( 'UPDATE %i SET claimed_at = %d WHERE order_id = %d', $wpdb->prefix . 'parcelpoint_shipments', time() - $seconds, $order->get_id() ) );

		$age( Shipments::LEASE - 10 );
		self::assertTrue( $shipments->mark_doubtful( $claim ) );
		self::assertGreaterThan( time() - 5, $shipments->find( $order->get_id() )?->claimed_at );

		$age( Shipments::LEASE + 1 );
		self::assertFalse( $shipments->mark_doubtful( $claim ), 'Somebody else may have taken over.' );
	}

	public function test_nothing_is_sent_when_the_doubt_could_not_be_written_down(): void {
		$order     = self::order();
		$shipments = Plugin::instance()->shipments();
		self::fail_label( $order, 'reject' );
		$break = static fn( string $sql ): string => str_contains( $sql, 'doubtful_since = CASE' ) ? 'SELECT 1' : $sql;
		$asked = count( self::requests( 'save' ) );

		add_filter( 'query', $break );
		$error = self::create( $order );
		remove_filter( 'query', $break );

		self::assertNotNull( $error );
		self::assertCount( 0, self::labels() );
		self::assertCount( $asked + 1, self::requests( 'save' ), 'The recipient, and no label.' );
		self::assertNotNull( $shipments->find( $order->get_id() ) );
	}

	public function test_a_deletion_whose_answer_was_lost_does_not_block_the_order(): void {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		self::create( $order );
		self::control( 'lost', 'delete', 1 );

		try {
			$labels->delete( $order );
			self::fail( 'A label this new could be missing in the list for another reason.' );
		} catch ( LabelError ) {
			self::assertSame( State::Created, self::state( $order ) );
		}

		self::wait( $order );
		$labels->delete( $order );
		self::assertSame( State::Deleted, self::state( $order ) );
		self::assertNull( self::create( $order ) );
		self::assertCount( 1, self::labels() );
	}

	public function test_a_refused_deletion_of_a_living_label_keeps_it(): void {
		$order = self::order();
		self::create( $order );
		self::wait( $order );
		self::control( 'reject', 'delete' );

		try {
			Plugin::instance()->labels()->delete( $order );
			self::fail( 'The carrier has refused.' );
		} catch ( LabelError ) {
			self::assertSame( State::Created, self::state( $order ) );
		}
	}

	public function test_a_person_can_end_the_doubt(): void {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		self::fail_label( $order, 'refuse' );
		self::control( 'reject', 'getDocumentList' );
		self::wait( $order );
		$labels->check( $order );
		self::assertSame( State::Uncertain, self::state( $order ) );

		$seen = (string) Plugin::instance()->shipments()->find( $order->get_id() )?->version();
		$labels->forget( $order, $seen );
		self::assertNull( self::create( $order ) );
		self::assertCount( 1, self::labels() );
		self::assertStringEndsWith( '-2', self::labels()[0]['InfoRegClientBarcodes'] );
	}

	public function test_a_label_that_was_found_meanwhile_is_not_forgotten(): void {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		self::fail_label( $order, 'lost' );
		$seen = (string) Plugin::instance()->shipments()->find( $order->get_id() )?->version();

		try {
			$labels->forget( $order, $seen );
			self::fail( 'The cabinet may not show the label yet.' );
		} catch ( LabelError ) {
			self::assertSame( State::Uncertain, self::state( $order ) );
		}

		self::wait( $order );
		$labels->check( $order );
		self::assertSame( State::Created, self::state( $order ) );

		foreach ( array( static fn() => $labels->forget( $order, $seen ), static fn() => $labels->delete( $order, $seen ) ) as $act ) {
			try {
				$act();
				self::fail( 'The person has not seen this label.' );
			} catch ( LabelError ) {
				self::assertSame( State::Created, self::state( $order ) );
			}
		}

		self::assertCount( 1, self::labels() );
	}

	public function test_a_late_check_does_not_overwrite_a_request_that_has_left(): void {
		$order     = self::order();
		$shipments = Plugin::instance()->shipments();
		$claim     = $shipments->claim( $order->get_id() );
		self::assertNotNull( $claim );
		self::assertTrue( $shipments->mark_doubtful( $claim ) );

		self::assertFalse( $shipments->interrupted( $claim, 'Read before the request left.' ) );
		self::assertSame( State::Sending, self::state( $order ) );
	}

	public function test_a_running_request_cannot_be_forgotten(): void {
		$order = self::order();
		Plugin::instance()->shipments()->claim( $order->get_id() );

		$this->expectException( LabelError::class );
		Plugin::instance()->labels()->forget( $order, (string) Plugin::instance()->shipments()->find( $order->get_id() )?->version() );
	}

	public function test_refunded_goods_are_not_declared(): void {
		$order = self::order();
		$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 50 ) );
		self::assertInstanceOf( \WC_Order_Refund::class, $refund, is_wp_error( $refund ) ? $refund->get_error_message() : '' );

		$order = self::reload( $order );

		if ( 'sqlite' === getenv( 'TEST_DB_ENGINE' ) && array() === $order->get_refunds() ) {
			self::markTestSkipped( 'WooCommerce 10.0 asks for refunds with a LIMIT that is too large for SQLite.' );
		}

		self::assertSame( 150, Plugin::instance()->labels()->draft( $order )->declared_value );
	}

	public function test_what_the_point_does_not_accept_is_not_requested(): void {
		$order = self::order( self::point( 'Львів', PointKind::Locker ), self::product( 25 ) );

		self::assertNotNull( self::create( $order ) );
		self::assertCount( 0, self::requests( 'save' ) );
	}

	public function test_an_order_without_a_ukrainian_phone_is_not_requested(): void {
		$order = self::order();
		$order->set_billing_phone( '+48 601 234 567' );
		$order->set_shipping_phone( '' );

		self::assertStringContainsString( 'phone', (string) self::create( $order )?->getMessage() );
		self::assertCount( 0, self::requests( 'save' ) );
	}

	public function test_an_unpaid_or_cancelled_order_gets_no_label(): void {
		$order = self::order();
		$order->set_status( 'cancelled' );

		self::assertNotNull( self::create( $order ) );
		self::assertCount( 0, self::labels() );
	}

	public function test_the_background_job_tries_again_and_reports_a_refusal(): void {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		self::control( 'down' );
		$labels->create_in_background( $order->get_id(), 1 );
		self::assertSame( 1, self::pending( Scheduler::CREATE_LABEL ) );

		self::control( 'reject' );
		$labels->create_in_background( $order->get_id(), 2 );
		self::assertSame( 1, self::pending( Scheduler::CREATE_LABEL ) );
		self::assertStringContainsString( 'Refused by the stand-in', self::notes( $order )[0] );
	}

	public function test_parallel_requests_make_one_label(): void {
		if ( 'sqlite' === getenv( 'TEST_DB_ENGINE' ) ) {
			self::markTestSkipped( 'SQLite locks the whole file. Only MariaDB shows what happens in a shop.' );
		}

		$order = self::order();
		self::control( 'slow', 'save', 0, 1 );
		$processes = array();

		for ( $i = 0; $i < 6; $i++ ) {
			$processes[] = proc_open( array( PHP_BINARY, __DIR__ . '/create-label.php', (string) $order->get_id() ), array( 1 => array( 'pipe', 'w' ) ), $pipes[] );
		}

		foreach ( $processes as $process ) {
			self::assertIsResource( $process );
			proc_close( $process );
		}

		self::assertCount( 1, self::labels() );
		self::assertCount( 2, self::requests( 'save' ), 'One recipient and one label.' );
		self::assertSame( State::Created, self::state( $order ) );
	}

	private static function request( \WC_Order $order, string $reference = 'test' ): LabelRequest {
		$plugin = Plugin::instance();
		$from   = self::point( 'Київ' );
		$to     = $plugin->directory()->point_by_ref( OrderPoint::ref( $order ) );
		$sender = $plugin->settings()->sender();
		self::assertNotNull( $to );
		self::assertNotNull( $sender );

		return new LabelRequest( $reference, $sender, '380670000000', $from, $to, 'Олена', 'Тестова', '380671234567', new Parcel( 0.5, 10, 10, 5 ), 200, 'Товари', 'Cash' );
	}

	/** Lets the recipient pass and breaks the decisive request. */
	private static function fail_label( \WC_Order $order, string $mode ): void {
		self::control( $mode, 'InternetDocumentGeneral.save' );
		self::assertNotNull( self::create( $order ) );
		self::control( 'ok' );
	}
}
