<?php
/**
 * Settings.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint;

use Parcelpoint\Carrier\NovaPoshta\Client;
use Parcelpoint\Carrier\Sender;
use Parcelpoint\Domain\Packer;
use Parcelpoint\Domain\Parcel;
use Parcelpoint\Domain\Phone;

/**
 * Reads the options of the plugin.
 */
final class Settings {

	/**
	 * Identifier of the shipping method. It is here because this class also works without WooCommerce.
	 */
	public const METHOD = 'parcelpoint';

	public const API_KEY          = 'parcelpoint_api_key';
	public const SENDERS          = 'parcelpoint_senders';
	public const SENDER           = 'parcelpoint_sender';
	public const SENDER_PHONE     = 'parcelpoint_sender_phone';
	public const SENDER_POINT     = 'parcelpoint_sender_point';
	public const PAYMENT_METHOD   = 'parcelpoint_payment_method';
	public const DESCRIPTION      = 'parcelpoint_description';
	public const ITEM_WEIGHT      = 'parcelpoint_item_weight';
	public const BOX_LENGTH       = 'parcelpoint_box_length';
	public const BOX_WIDTH        = 'parcelpoint_box_width';
	public const BOX_HEIGHT       = 'parcelpoint_box_height';
	public const RELAX_ADDRESS    = 'parcelpoint_relax_address';
	public const DELIVERED_STATUS = 'parcelpoint_delivered_status';
	public const REFUSED_STATUS   = 'parcelpoint_refused_status';
	public const SITE_ID          = 'parcelpoint_site_id';

	/**
	 * Options the plugin creates, for the clean-up on uninstall.
	 */
	public const ALL = array(
		self::API_KEY,
		self::SENDERS,
		self::SENDER,
		self::SENDER_PHONE,
		self::SENDER_POINT,
		self::PAYMENT_METHOD,
		self::DESCRIPTION,
		self::ITEM_WEIGHT,
		self::BOX_LENGTH,
		self::BOX_WIDTH,
		self::BOX_HEIGHT,
		self::RELAX_ADDRESS,
		self::DELIVERED_STATUS,
		self::REFUSED_STATUS,
		self::SITE_ID,
	);

	/**
	 * API key. The constant wins over the option.
	 */
	public function api_key(): string {
		return $this->has_key_constant() ? trim( (string) constant( 'PARCELPOINT_API_KEY' ) ) : trim( $this->text( self::API_KEY ) );
	}

	/**
	 * Whether wp-config.php sets the key.
	 */
	public function has_key_constant(): bool {
		return defined( 'PARCELPOINT_API_KEY' ) && '' !== trim( (string) constant( 'PARCELPOINT_API_KEY' ) );
	}

	/**
	 * Address of the API. Only wp-config.php can change it, for tests against a stand-in.
	 */
	public function api_url(): string {
		return defined( 'PARCELPOINT_API_URL' ) ? (string) constant( 'PARCELPOINT_API_URL' ) : Client::API_URL;
	}

	/**
	 * Address of the label files. Only wp-config.php can change it, for tests against a stand-in.
	 */
	public function print_url(): string {
		return defined( 'PARCELPOINT_PRINT_URL' ) ? (string) constant( 'PARCELPOINT_PRINT_URL' ) : Client::PRINT_URL;
	}

	/**
	 * Senders loaded from the carrier.
	 *
	 * @return array<string, Sender> By the key that the settings store.
	 */
	public function senders(): array {
		$senders = array();

		foreach ( (array) get_option( self::SENDERS, array() ) as $row ) {
			if ( is_array( $row ) && isset( $row['ref'], $row['contact'], $row['name'] ) ) {
				$senders[ $row['ref'] . '|' . $row['contact'] ] = new Sender( (string) $row['ref'], (string) $row['contact'], (string) $row['name'] );
			}
		}

		return $senders;
	}

	/**
	 * Remembers the senders the carrier knows. The first one is selected when the current choice is gone.
	 *
	 * @param list<Sender> $senders Senders.
	 */
	public function save_senders( array $senders ): void {
		$rows = array_map(
			static fn( Sender $sender ): array => array(
				'ref'     => $sender->ref,
				'contact' => $sender->contact_ref,
				'name'    => $sender->name,
			),
			$senders
		);
		update_option( self::SENDERS, $rows, false );

		if ( null === $this->sender() ) {
			update_option( self::SENDER, (string) array_key_first( $this->senders() ), false );
		}
	}

	/**
	 * The chosen sender.
	 */
	public function sender(): ?Sender {
		return $this->senders()[ $this->text( self::SENDER ) ] ?? null;
	}

	/**
	 * Phone of the sender in the form the carrier takes.
	 */
	public function sender_phone(): ?string {
		return Phone::normalize( $this->text( self::SENDER_PHONE ) );
	}

	/**
	 * Point where the shop hands parcels in.
	 */
	public function sender_point(): string {
		return $this->text( self::SENDER_POINT );
	}

	/**
	 * How the shop pays the carrier.
	 */
	public function payment_method(): string {
		return 'NonCash' === $this->text( self::PAYMENT_METHOD ) ? 'NonCash' : 'Cash';
	}

	/**
	 * What the label says is inside.
	 */
	public function description(): string {
		$text = $this->text( self::DESCRIPTION );

		return '' === $text ? 'Товари' : $text;
	}

	/**
	 * Packer with the measurements for products that have none.
	 */
	public function packer(): Packer {
		return new Packer(
			$this->number( self::ITEM_WEIGHT, 0.5 ),
			new Parcel( 1, $this->number( self::BOX_LENGTH, 30 ), $this->number( self::BOX_WIDTH, 20 ), $this->number( self::BOX_HEIGHT, 10 ) )
		);
	}

	/**
	 * Whether street, postcode and region are optional for addresses in Ukraine.
	 */
	public function relaxes_address(): bool {
		return 'no' !== $this->text( self::RELAX_ADDRESS );
	}

	/**
	 * Status an order gets when the parcel was collected, or an empty string.
	 */
	public function delivered_status(): string {
		return $this->text( self::DELIVERED_STATUS, 'completed' );
	}

	/**
	 * Status an order gets when the parcel was refused, or an empty string.
	 */
	public function refused_status(): string {
		return $this->text( self::REFUSED_STATUS, 'on-hold' );
	}

	/**
	 * Random name of this shop. References of labels start with it, so two shops with one account do not mix them up.
	 */
	public function site_id(): string {
		$id = $this->text( self::SITE_ID );

		if ( '' === $id ) {
			$id = strtoupper( wp_generate_password( 8, false ) );
			add_option( self::SITE_ID, $id );
			$id = $this->text( self::SITE_ID );
		}

		return $id;
	}

	/**
	 * What is missing before labels can be created.
	 *
	 * @return list<string> Translated texts.
	 */
	public function missing(): array {
		return array_keys(
			array_filter(
				array(
					__( 'API key', 'parcelpoint' ) => '' === $this->api_key(),
					__( 'sender', 'parcelpoint' )  => null === $this->sender(),
					__( 'phone of the sender', 'parcelpoint' ) => null === $this->sender_phone(),
					__( 'branch you ship from', 'parcelpoint' ) => '' === $this->sender_point(),
				)
			)
		);
	}

	/**
	 * A text option.
	 *
	 * @param string $option  Name.
	 * @param string $default Value when it was never saved.
	 */
	private function text( string $option, string $default = '' ): string { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Same name as in get_option().
		$value = get_option( $option, $default );

		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * A positive number.
	 *
	 * @param string $option  Name.
	 * @param float  $default Value when there is none.
	 */
	private function number( string $option, float $default ): float { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Same name as in get_option().
		$value = (float) str_replace( ',', '.', $this->text( $option ) );

		return $value > 0 ? $value : $default;
	}
}
