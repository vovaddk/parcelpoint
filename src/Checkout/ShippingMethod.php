<?php
/**
 * Shipping method.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

use Parcelpoint\Carrier\QuoteRequest;
use Parcelpoint\OrderPoint;
use Parcelpoint\Plugin;
use Parcelpoint\Settings;

/**
 * Delivery to a branch or a parcel locker, for the WooCommerce shipping zones.
 */
final class ShippingMethod extends \WC_Shipping_Method {

	public const ID = Settings::METHOD;

	/**
	 * Key of the chosen city in a shipping package. WooCommerce keeps rates while the package stays the same.
	 */
	public const PACKAGE_CITY = 'parcelpoint_city';

	/**
	 * Constructor.
	 *
	 * @param int $instance_id Instance in a zone.
	 */
	public function __construct( $instance_id = 0 ) {
		parent::__construct( $instance_id );

		$this->id                   = self::ID;
		$this->instance_id          = absint( $instance_id );
		$this->method_title         = __( 'Nova Poshta branch or parcel locker', 'parcelpoint' );
		$this->method_description   = __( 'The customer picks a branch or a parcel locker at the checkout. Unofficial extension, not affiliated with Nova Poshta.', 'parcelpoint' );
		$this->supports             = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->instance_form_fields = array(
			'title'      => array(
				'title'   => __( 'Name', 'parcelpoint' ),
				'type'    => 'text',
				'default' => __( 'Nova Poshta: branch or parcel locker', 'parcelpoint' ),
			),
			'tax_status' => array(
				'title'   => __( 'Tax status', 'parcelpoint' ),
				'type'    => 'select',
				'default' => 'none',
				'options' => array(
					'taxable' => __( 'Taxable', 'parcelpoint' ),
					'none'    => __( 'None', 'parcelpoint' ),
				),
			),
			'live'       => array(
				'title'   => __( 'Live price', 'parcelpoint' ),
				'type'    => 'checkbox',
				'label'   => __( 'Ask the carrier for the price (only for shops that sell in hryvnias)', 'parcelpoint' ),
				'default' => 'yes',
			),
			'fallback'   => array(
				'title'             => __( 'Fixed price', 'parcelpoint' ),
				'type'              => 'price',
				'description'       => __( 'Used without a live price, until the customer has chosen a city, and when the carrier does not answer.', 'parcelpoint' ),
				'default'           => '80',
				'sanitize_callback' => array( $this, 'sanitize_amount' ),
			),
			'free_from'  => array(
				'title'             => __( 'Free from', 'parcelpoint' ),
				'type'              => 'price',
				'description'       => __( 'Goods after discounts for at least this amount are shipped free of charge. Empty: never.', 'parcelpoint' ),
				'default'           => '',
				'sanitize_callback' => array( $this, 'sanitize_amount' ),
			),
		);

		$this->title      = $this->get_option( 'title' );
		$this->tax_status = $this->get_option( 'tax_status' );
	}

	/**
	 * Cleans an amount.
	 *
	 * @param mixed $value Input.
	 *
	 * @throws \Exception When it is not an amount.
	 */
	public function sanitize_amount( $value ): string {
		$value = wc_format_decimal( is_scalar( $value ) ? sanitize_text_field( wp_unslash( (string) $value ) ) : '' );

		if ( '' !== $value && ( ! is_numeric( $value ) || (float) $value < 0 ) ) {
			throw new \Exception( esc_html__( 'Please enter an amount that is not negative.', 'parcelpoint' ) );
		}

		return $value;
	}

	/**
	 * Whether the method is offered. Without a directory the customer could not choose a point.
	 *
	 * @param array<string, mixed> $package Package.
	 */
	public function is_available( $package ): bool {
		$destination = $package['destination'] ?? null;

		return is_array( $destination )
			&& 'UA' === ( $destination['country'] ?? '' )
			&& Plugin::instance()->directory()->is_ready()
			&& parent::is_available( $package );
	}

	/**
	 * Adds the rate.
	 *
	 * @param array<string, mixed> $package Package.
	 */
	public function calculate_shipping( $package = array() ): void {
		$this->add_rate(
			array(
				'id'      => $this->get_rate_id(),
				'label'   => $this->title,
				'cost'    => $this->is_free( $package ) ? 0 : ( $this->live_price( $package ) ?? (float) wc_format_decimal( $this->get_option( 'fallback' ) ) ),
				'package' => $package,
			)
		);
	}

	/**
	 * Whether the goods cost enough. Counts what the customer pays for them, with tax when the cart shows prices with tax.
	 *
	 * @param array<string, mixed> $package Package.
	 */
	private function is_free( array $package ): bool {
		$from = (float) wc_format_decimal( $this->get_option( 'free_from' ) );

		if ( $from <= 0 ) {
			return false;
		}

		$with_tax = WC()->cart instanceof \WC_Cart && WC()->cart->display_prices_including_tax();
		$sum      = 0.0;

		foreach ( (array) ( $package['contents'] ?? array() ) as $line ) {
			$sum += (float) ( $line['line_total'] ?? 0 ) + ( $with_tax ? (float) ( $line['line_tax'] ?? 0 ) : 0 );
		}

		return round( $sum, wc_get_price_decimals() ) >= $from;
	}

	/**
	 * Price from the carrier, or null when there is none.
	 *
	 * @param array<string, mixed> $package Package.
	 */
	private function live_price( array $package ): ?float {
		$plugin = Plugin::instance();
		$city   = (string) ( $package[ self::PACKAGE_CITY ] ?? '' );
		$from   = $plugin->directory()->point_by_ref( $plugin->settings()->sender_point() );

		// The carrier counts in hryvnias.
		if ( 'yes' !== $this->get_option( 'live' ) || 'UAH' !== get_woocommerce_currency() || '' === $city || null === $from ) {
			return null;
		}

		return $plugin->rates()->price(
			new QuoteRequest( $from->city_ref, $city, $plugin->settings()->packer()->pack( self::items( $package ) ), max( 1, (int) round( (float) ( $package['contents_cost'] ?? 0 ) ) ) )
		);
	}

	/**
	 * Items of a package.
	 *
	 * @param array<string, mixed> $package Package.
	 *
	 * @return list<\Parcelpoint\Domain\Item>
	 */
	public static function items( array $package ): array {
		$items = array();

		foreach ( (array) ( $package['contents'] ?? array() ) as $line ) {
			$product = $line['data'] ?? null;

			if ( $product instanceof \WC_Product && $product->needs_shipping() ) {
				$items[] = OrderPoint::item( $product, (int) $line['quantity'] );
			}
		}

		return $items;
	}
}
