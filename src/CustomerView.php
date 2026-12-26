<?php
/**
 * What customers see after the order.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

/**
 * Shows the tracking number in the account, on the thank-you page and in emails.
 */
final class CustomerView {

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
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'add_number' ), 10, 2 );
	}

	/**
	 * Adds a row below the shipping method.
	 *
	 * @param array<string, array<string, string>> $rows  Rows.
	 * @param \WC_Abstract_Order                   $order Order.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function add_number( array $rows, \WC_Abstract_Order $order ): array {
		$number = OrderPoint::is_ours( $order ) ? $this->plugin->shipments()->find( $order->get_id() )?->label?->number : null;

		if ( null === $number ) {
			return $rows;
		}

		$row = array(
			'parcelpoint' => array(
				'label' => __( 'Tracking number:', 'parcelpoint' ),
				'value' => sprintf( '<a href="%s">%s</a>', esc_url( $this->plugin->carrier()->tracking_url( $number ) ), esc_html( $number ) ),
			),
		);
		$at  = array_search( 'shipping', array_keys( $rows ), true );

		return false === $at ? $rows + $row : array_slice( $rows, 0, $at + 1, true ) + $row + array_slice( $rows, $at + 1, null, true );
	}
}
