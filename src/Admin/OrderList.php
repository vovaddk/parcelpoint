<?php
/**
 * Order list.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Admin;

use Parcelpoint\OrderPoint;
use Parcelpoint\Plugin;
use Parcelpoint\Scheduler;
use Parcelpoint\Shipment\State;

/**
 * Column and bulk action in the order list, for the new and the old order storage.
 */
final class OrderList {

	private const COLUMN = 'parcelpoint';
	private const ACTION = 'parcelpoint_create';
	private const QUEUED = 'parcelpoint_queued';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( private readonly Plugin $plugin ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_filter( "manage_{$screen}_columns", array( $this, 'add_column' ), 20 );
			add_filter( "bulk_actions-{$screen}", array( $this, 'add_action' ) );
			add_filter( "handle_bulk_actions-{$screen}", array( $this, 'handle' ), 10, 3 );
		}

		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'show' ), 10, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'show' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'show_notice' ) );
		add_filter( 'removable_query_args', static fn( array $names ): array => array( ...$names, self::QUEUED ) );
	}

	/**
	 * Adds the column after the status.
	 *
	 * @param array<string, string> $columns Columns.
	 *
	 * @return array<string, string>
	 */
	public function add_column( array $columns ): array {
		$at = array_search( 'order_status', array_keys( $columns ), true );
		$at = false === $at ? count( $columns ) : $at + 1;

		return array_slice( $columns, 0, $at, true ) + array( self::COLUMN => $this->plugin->carrier()->name() ) + array_slice( $columns, $at, null, true );
	}

	/**
	 * Prints a cell.
	 *
	 * @param string        $column Column.
	 * @param \WC_Order|int $order  Order, or its number with the old storage.
	 */
	public function show( string $column, $order ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );

		if ( ! $order instanceof \WC_Order || ! OrderPoint::is_ours( $order ) ) {
			return;
		}

		$shipment = $this->plugin->shipments()->find( $order->get_id() );

		echo esc_html(
			match ( $shipment?->state ) {
				State::Created   => $shipment->label->number ?? '',
				State::Sending   => __( 'Being created', 'parcelpoint' ),
				State::Uncertain => __( 'Being checked', 'parcelpoint' ),
				State::Failed    => __( 'Failed', 'parcelpoint' ),
				default          => '–',
			}
		);

		if ( null !== $shipment && '' !== $shipment->status_text ) {
			printf( '<br><small>%s</small>', esc_html( $shipment->status_text ) );
		}
	}

	/**
	 * Adds the bulk action.
	 *
	 * @param array<string, string> $actions Actions.
	 *
	 * @return array<string, string>
	 */
	public function add_action( array $actions ): array {
		/* translators: %s: carrier. */
		$actions[ self::ACTION ] = sprintf( __( 'Create %s labels', 'parcelpoint' ), $this->plugin->carrier()->name() );

		return $actions;
	}

	/**
	 * Plans one job per order. A hundred labels would not fit into one request. WordPress has checked the nonce.
	 *
	 * @param string                 $url    Address to return to.
	 * @param string                 $action Action.
	 * @param array<int, int|string> $ids    Orders.
	 */
	public function handle( string $url, string $action, array $ids ): string {
		if ( self::ACTION !== $action || ! current_user_can( 'edit_shop_orders' ) ) {
			return $url;
		}

		$scheduler = new Scheduler();
		$queued    = 0;

		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			$order = wc_get_order( $id );

			if ( $order instanceof \WC_Order && OrderPoint::is_ours( $order ) && State::Created !== $this->plugin->shipments()->find( $id )?->state ) {
				$scheduler->create_label( $id );
				++$queued;
			}
		}

		return add_query_arg( self::QUEUED, $queued, $url );
	}

	/**
	 * Says how many labels are on their way.
	 */
	public function show_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only a number that is shown.
		$queued = isset( $_GET[ self::QUEUED ] ) ? absint( $_GET[ self::QUEUED ] ) : null;

		if ( null === $queued ) {
			return;
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			0 === $queued ? 'warning' : 'success',
			esc_html(
				0 === $queued
					? __( 'None of these orders needs a label.', 'parcelpoint' )
					/* translators: %d: number of labels. */
					: sprintf( _n( '%d label is being created in the background. Problems are written to the notes of the order.', '%d labels are being created in the background. Problems are written to the notes of the order.', $queued, 'parcelpoint' ), $queued )
			)
		);
	}
}
