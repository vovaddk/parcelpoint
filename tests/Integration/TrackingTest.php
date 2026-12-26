<?php
/**
 * Tracking.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Tests\Integration;

use Parcelpoint\Plugin;
use Parcelpoint\Shipment\State;

final class TrackingTest extends IntegrationTestCase {

	private static function labelled_order(): \WC_Order {
		$order  = self::order();
		$labels = Plugin::instance()->labels();
		$labels->create( $order, $labels->draft( $order ) );

		return self::reload( $order );
	}

	private static function follow( \WC_Order $order, int $code ): \WC_Order {
		global $wpdb;

		$number = Plugin::instance()->shipments()->find( $order->get_id() )?->label?->number;
		self::mock( '/_track', array( 'number' => $number, 'code' => $code ) );
		// The next run comes later.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET tracked_at = 0', $wpdb->prefix . 'parcelpoint_shipments' ) );
		Plugin::instance()->tracker()->run();

		return self::reload( $order );
	}

	public function test_the_order_follows_the_parcel(): void {
		$order = self::labelled_order();

		$order = self::follow( $order, 5 );
		self::assertSame( 'processing', $order->get_status() );
		$notes = count( self::notes( $order ) );

		self::follow( $order, 5 );
		self::assertCount( $notes, self::notes( $order ), 'The same status is no news.' );

		$order = self::follow( $order, 9 );
		self::assertSame( 'completed', $order->get_status() );
	}

	public function test_a_refused_parcel_puts_the_order_on_hold(): void {
		self::assertSame( 'on-hold', self::follow( self::labelled_order(), 103 )->get_status() );
	}

	public function test_a_cancelled_order_stays_cancelled(): void {
		$order = self::labelled_order();
		$order->update_status( 'cancelled' );

		self::assertSame( 'cancelled', self::follow( $order, 9 )->get_status() );
	}

	public function test_a_label_deleted_in_the_cabinet_can_be_replaced(): void {
		$order = self::follow( self::labelled_order(), 2 );

		self::assertSame( State::Deleted, Plugin::instance()->shipments()->find( $order->get_id() )?->state );
	}

	public function test_a_status_that_did_not_reach_the_order_is_applied_later(): void {
		global $wpdb;

		$order = self::labelled_order();
		// The process died between the two steps.
		$wpdb->update( $wpdb->prefix . 'parcelpoint_shipments', array( 'stage' => 'delivered', 'status_code' => '9' ), array( 'order_id' => $order->get_id() ) );

		$order = self::follow( $order, 9 );
		self::assertSame( 'completed', $order->get_status() );
		$notes = count( self::notes( $order ) );
		self::assertCount( $notes, self::notes( self::follow( $order, 9 ) ) );
	}

	public function test_one_bad_number_does_not_stop_the_others(): void {
		$bad    = self::labelled_order();
		$good   = self::labelled_order();
		$number = (string) Plugin::instance()->shipments()->find( $bad->get_id() )?->label?->number;
		$refuse = static fn( string $body, array $request ): string => in_array( $number, array_column( $request['methodProperties']['Documents'], 'DocumentNumber' ), true ) ? '{"success":false,"errors":["Bad number"]}' : $body;

		self::with_answers(
			'getStatusDocuments',
			$refuse,
			static function () use ( $good ): void {
				self::assertSame( 'completed', self::follow( $good, 9 )->get_status() );
			}
		);
		self::assertSame( 'processing', self::reload( $bad )->get_status() );
	}

	public function test_a_broken_extension_does_not_stop_the_others(): void {
		$bad   = self::labelled_order();
		$good  = self::labelled_order();
		$break = static function ( int $note, \WC_Order $order ) use ( $bad ): void {
			if ( $order->get_id() === $bad->get_id() ) {
				throw new \TypeError( 'Somebody else is broken.' );
			}
		};
		add_action( 'woocommerce_order_note_added', $break, 10, 2 );
		self::follow( $bad, 5 );
		self::assertSame( 'completed', self::follow( $good, 9 )->get_status() );
		$notes = count( self::notes( $bad ) );
		self::follow( $good, 9 );
		remove_action( 'woocommerce_order_note_added', $break );

		self::assertCount( $notes, self::notes( $bad ), 'The same note must not come every half hour.' );
	}

	public function test_an_outage_changes_nothing(): void {
		$order = self::labelled_order();
		self::control( 'down', 'getStatusDocuments' );

		self::assertSame( 'processing', self::follow( $order, 9 )->get_status() );
		self::control( 'ok' );
		self::assertSame( 'completed', self::follow( $order, 9 )->get_status() );
	}
}
