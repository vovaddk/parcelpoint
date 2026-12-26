<?php
/**
 * Order fields of the plugin.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

use Parcelpoint\Domain\Item;
use Parcelpoint\Domain\Point;
use Parcelpoint\Domain\City;

/**
 * Reads and writes the delivery point of an order. Uses only the order object, so it works with both kinds of order storage.
 */
final class OrderPoint {

	public const POINT = '_parcelpoint_point';
	public const CITY  = '_parcelpoint_city';

	/**
	 * Whether the order goes to a point.
	 *
	 * @param \WC_Abstract_Order $order Order.
	 */
	public static function is_ours( \WC_Abstract_Order $order ): bool {
		return $order->has_shipping_method( Settings::METHOD );
	}

	/**
	 * Identifier of the point, or an empty string.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function ref( \WC_Order $order ): string {
		return (string) $order->get_meta( self::POINT );
	}

	/**
	 * Writes the point to the order and makes it the shipping address. Does not save the order.
	 *
	 * @param \WC_Order $order Order.
	 * @param Point     $point Point.
	 * @param City|null $city  Its city.
	 */
	public static function set( \WC_Order $order, Point $point, ?City $city ): void {
		$order->update_meta_data( self::POINT, $point->ref );
		$order->update_meta_data( self::CITY, $point->city_ref );
		$order->set_shipping_country( 'UA' );
		$order->set_shipping_address_1( $point->name );
		$order->set_shipping_address_2( '' );
		$order->set_shipping_postcode( '' );

		if ( null !== $city ) {
			$order->set_shipping_city( $city->name );
			$order->set_shipping_state( $city->area );
		}

		if ( '' === $order->get_shipping_last_name() && '' === $order->get_shipping_first_name() ) {
			$order->set_shipping_first_name( $order->get_billing_first_name() );
			$order->set_shipping_last_name( $order->get_billing_last_name() );
		}
	}

	/**
	 * Phone of the person who collects the parcel.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function phone( \WC_Order $order ): string {
		return '' !== $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();
	}

	/**
	 * Items to pack.
	 *
	 * @param \WC_Order $order Order.
	 *
	 * @return list<Item>
	 */
	public static function items( \WC_Order $order ): array {
		$items = array();

		foreach ( $order->get_items() as $line ) {
			$product  = $line instanceof \WC_Order_Item_Product ? $line->get_product() : null;
			$quantity = (int) $line->get_quantity() + (int) $order->get_qty_refunded_for_item( $line->get_id() );

			// A deleted product still has to be sent. It gets the default weight.
			if ( $line instanceof \WC_Order_Item_Product && ( ! $product instanceof \WC_Product || $product->needs_shipping() ) ) {
				$items[] = self::item( $product instanceof \WC_Product ? $product : null, $quantity );
			}
		}

		return $items;
	}

	/**
	 * What the goods in the parcel cost: the order without shipping and without what was refunded.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function goods_value( \WC_Order $order ): float {
		$value = (float) $order->get_total() - (float) $order->get_shipping_total() - (float) $order->get_shipping_tax();

		foreach ( $order->get_refunds() as $refund ) {
			// Refunds count downwards, except for their amount.
			$value -= (float) $refund->get_amount() + (float) $refund->get_shipping_total() + (float) $refund->get_shipping_tax();
		}

		return $value;
	}

	/**
	 * Item for a product, in kilograms and centimetres.
	 *
	 * @param \WC_Product|null $product  Product.
	 * @param int              $quantity Pieces.
	 */
	public static function item( ?\WC_Product $product, int $quantity ): Item {
		$side = static fn( string $value ): ?float => is_numeric( $value ) ? (float) wc_get_dimension( (float) $value, 'cm' ) : null;

		return null === $product
			? new Item( $quantity, null, null, null, null )
			: new Item(
				$quantity,
				is_numeric( $product->get_weight() ) ? (float) wc_get_weight( (float) $product->get_weight(), 'kg' ) : null,
				$side( (string) $product->get_length() ),
				$side( (string) $product->get_width() ),
				$side( (string) $product->get_height() )
			);
	}
}
