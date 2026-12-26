<?php
/**
 * Privacy tools.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

/**
 * Connects the plugin to the privacy tools of WordPress and WooCommerce.
 */
final class Privacy {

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
		add_filter( 'woocommerce_privacy_export_order_personal_data', array( $this, 'export' ), 10, 2 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'erase' ) );
		add_action( 'admin_init', array( $this, 'suggest_policy' ) );
	}

	/**
	 * Adds the parcel to the export of an order.
	 *
	 * @param array<int, array{name: string, value: string}> $data  Exported fields.
	 * @param \WC_Order                                      $order Order.
	 *
	 * @return array<int, array{name: string, value: string}>
	 */
	public function export( array $data, \WC_Order $order ): array {
		$point  = $this->plugin->directory()->point_by_ref( OrderPoint::ref( $order ) );
		$number = $this->plugin->shipments()->find( $order->get_id() )?->label?->number;

		if ( null !== $point ) {
			$data[] = array(
				'name'  => __( 'Delivery point', 'parcelpoint' ),
				'value' => $point->name,
			);
		}

		if ( null !== $number ) {
			$data[] = array(
				'name'  => __( 'Tracking number', 'parcelpoint' ),
				'value' => $number,
			);
		}

		return $data;
	}

	/**
	 * Removes the parcel and the point from an order whose personal data is being erased.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function erase( \WC_Order $order ): void {
		$order->delete_meta_data( OrderPoint::POINT );
		$order->delete_meta_data( OrderPoint::CITY );
		$order->save_meta_data();
		$this->plugin->shipments()->anonymize( $order->get_id() );
	}

	/**
	 * Suggests a paragraph for the privacy policy.
	 */
	public function suggest_policy(): void {
		wp_add_privacy_policy_content(
			'Parcelpoint',
			wp_kses_post(
				wpautop(
					__( 'When you choose delivery to a Nova Poshta branch or parcel locker, we pass your name, your phone number and the chosen point to Nova Poshta, which delivers the parcel. To show the price at the checkout we pass on only the city, the size and the value of the parcel.', 'parcelpoint' )
				)
			)
		);
	}
}
