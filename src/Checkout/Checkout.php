<?php
/**
 * Checkout rules.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Checkout;

use Parcelpoint\Directory\Directory;
use Parcelpoint\Domain\Parcel;
use Parcelpoint\Domain\Phone;
use Parcelpoint\Domain\Point;
use Parcelpoint\RefusalText;
use Parcelpoint\Settings;

/**
 * Checks shared by both checkouts. The browser checks nothing that is not checked again here.
 *
 * Everything is answered from the shop's own database, so an outage of the carrier cannot stop an order.
 */
final class Checkout {

	/**
	 * Address fields that a parcel to a point does not need.
	 */
	private const ADDRESS = array( 'address_1', 'city', 'state', 'postcode' );

	private const PICKUP = array( 'local_pickup', 'pickup_location' );

	/**
	 * Address fields that this shop would require without us.
	 *
	 * @var list<string>
	 */
	private array $relaxed = array();

	/**
	 * Constructor.
	 *
	 * @param Directory $directory Directory.
	 * @param Settings  $settings  Settings.
	 */
	public function __construct( private readonly Directory $directory, private readonly Settings $settings ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_shipping_methods', array( $this, 'add_method' ) );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'add_city' ) );
		add_filter( 'woocommerce_get_country_locale', array( $this, 'relax_address' ), 1000 );
	}

	/**
	 * Registers the shipping method.
	 *
	 * @param array<string, string|object> $methods Methods.
	 *
	 * @return array<string, string|object>
	 */
	public function add_method( array $methods ): array {
		$methods[ ShippingMethod::ID ] = ShippingMethod::class;

		return $methods;
	}

	/**
	 * Adds the chosen city to the packages, so that a new city means a new price.
	 *
	 * @param array<int|string, array<string, mixed>> $packages Packages.
	 *
	 * @return array<int|string, array<string, mixed>>
	 */
	public function add_city( array $packages ): array {
		$city = Choice::current()->city;

		foreach ( '' === $city ? array() : array_keys( $packages ) as $key ) {
			$packages[ $key ][ ShippingMethod::PACKAGE_CITY ] = $city;
		}

		return $packages;
	}

	/**
	 * Makes street, city, region and postcode optional in Ukraine: a parcel to a point needs none of them.
	 *
	 * WooCommerce has one set of rules for a country, so a courier order without a street would get through as well. When
	 * the classic form is sent with another shipping method, the rules therefore stay as they are. The Checkout block has no
	 * such moment, which is what address_problem() is for.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $locale Address rules by country.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function relax_address( array $locale ): array {
		$this->relaxed = array();

		if ( ! $this->settings->relaxes_address() || $this->is_sent_with_another_method() ) {
			return $locale;
		}

		$defaults = WC()->countries->get_default_address_fields();

		foreach ( self::ADDRESS as $field ) {
			$rules = ( $locale['UA'][ $field ] ?? array() ) + ( $defaults[ $field ] ?? array() );

			if ( isset( $defaults[ $field ] ) && ! empty( $rules['required'] ) && empty( $rules['hidden'] ) ) {
				$this->relaxed[] = $field;
			}

			$locale['UA'][ $field ]['required'] = false;
		}

		return $locale;
	}

	/**
	 * Remembers what the customer picked, if it exists.
	 *
	 * @param string $city  City identifier.
	 * @param string $point Point identifier.
	 */
	public function choose( string $city, string $point ): Choice {
		$found  = $this->directory->point_by_ref( $point );
		$choice = null === $this->directory->city_by_ref( $city )
			? new Choice()
			: new Choice( $city, null !== $found && $found->city_ref === $city ? $point : '' );
		$choice->save();

		return $choice;
	}

	/**
	 * Why the order cannot be placed, or null when it can.
	 *
	 * @param string $ref   Point the form shows.
	 * @param string $phone Phone of the recipient.
	 * @param Parcel $parcel Parcel.
	 */
	public function problem( string $ref, string $phone, Parcel $parcel ): ?string {
		if ( '' === $ref ) {
			return __( 'Please choose a Nova Poshta branch or parcel locker.', 'parcelpoint' );
		}

		// The price was calculated for the choice in the session. Another tab may have changed it.
		if ( Choice::current()->point !== $ref ) {
			return __( 'Your delivery point has changed in the meantime. Please choose it again and check the price.', 'parcelpoint' );
		}

		$point   = $this->directory->point_by_ref( $ref );
		$refusal = $point?->refusal( $parcel );

		if ( null === $point ) {
			return __( 'This delivery point does not exist any more. Please choose another one.', 'parcelpoint' );
		}

		if ( null !== $refusal ) {
			return RefusalText::of( $refusal );
		}

		return null === Phone::normalize( $phone ) ? __( 'Nova Poshta needs a Ukrainian phone number of the recipient, for example 067 123 45 67.', 'parcelpoint' ) : null;
	}

	/**
	 * What is missing in the address of a block order with another shipping method, or null. Only what the shop would
	 * require without us.
	 *
	 * @param array<int|string, mixed> $methods Chosen methods.
	 * @param array<string, string>    $address Address with the key "country".
	 */
	public function address_problem( array $methods, array $address ): ?string {
		$locale = WC()->countries->get_country_locale();

		if ( ! self::has_another_method( $methods ) || 'UA' !== ( $address['country'] ?? '' ) ) {
			return null;
		}

		$fields  = WC()->countries->get_default_address_fields();
		$missing = array();

		foreach ( $this->relaxed as $field ) {
			if ( '' === trim( $address[ $field ] ?? '' ) ) {
				$missing[] = $locale['UA'][ $field ]['label'] ?? $fields[ $field ]['label'] ?? $field;
			}
		}

		/* translators: %s: list of address fields. */
		return array() === $missing ? null : sprintf( __( 'This shipping method needs your address. Please fill in: %s.', 'parcelpoint' ), implode( ', ', $missing ) );
	}

	/**
	 * Whether this request places a classic order that needs an address.
	 */
	private function is_sent_with_another_method(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Only makes the rules stricter. WooCommerce checks the nonce.
		return isset( $_POST['woocommerce-process-checkout-nonce'], $_POST['shipping_method'] )
			&& is_array( $_POST['shipping_method'] )
			&& self::has_another_method( array_map( 'sanitize_text_field', wp_unslash( $_POST['shipping_method'] ) ) );
		// phpcs:enable
	}

	/**
	 * Whether one of the methods brings the parcel to an address, as far as we can know.
	 *
	 * @param array<int|string, mixed> $methods Methods or rates, such as "flat_rate:2".
	 */
	private static function has_another_method( array $methods ): bool {
		foreach ( $methods as $method ) {
			if ( is_string( $method ) && ! in_array( strtok( $method, ':' ), array( Settings::METHOD, ...self::PICKUP ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The parcel for the current cart.
	 */
	public function parcel(): Parcel {
		$packages = WC()->cart instanceof \WC_Cart ? WC()->cart->get_shipping_packages() : array();

		return $this->settings->packer()->pack( array_merge( ...array_map( ShippingMethod::items( ... ), array_values( $packages ) ) ) );
	}

	/**
	 * What the browser needs to show the picker.
	 *
	 * @return array{city: array{ref: string, name: string, area: string}|null, point: array<string, mixed>|null, parcel: string}
	 */
	public function picker_state(): array {
		$choice = Choice::current();
		$city   = $this->directory->city_by_ref( $choice->city );
		$point  = $this->directory->point_by_ref( $choice->point );
		$parcel = $this->parcel();

		return array(
			'city'   => null === $city ? null : DirectoryRoutes::city( $city ),
			'point'  => $point instanceof Point ? DirectoryRoutes::point( $point, $parcel ) : null,
			'parcel' => implode( 'x', array( $parcel->weight, ...$parcel->sides ) ),
		);
	}
}
