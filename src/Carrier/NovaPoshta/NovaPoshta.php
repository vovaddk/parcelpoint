<?php
/**
 * Nova Poshta.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier\NovaPoshta;

use Parcelpoint\Carrier\Carrier;
use Parcelpoint\Carrier\Label;
use Parcelpoint\Carrier\LabelRequest;
use Parcelpoint\Carrier\Page;
use Parcelpoint\Carrier\QuoteRequest;
use Parcelpoint\Carrier\Rejected;
use Parcelpoint\Carrier\Sender;
use Parcelpoint\Carrier\TrackingStatus;
use Parcelpoint\Carrier\Uncertain;
use Parcelpoint\Domain\City;
use Parcelpoint\Domain\Parcel;
use Parcelpoint\Domain\Point;
use Parcelpoint\Domain\PointKind;
use Parcelpoint\Domain\Scrubber;
use Parcelpoint\Domain\TrackingStage;

/**
 * The carrier behind its JSON API 2.0. The README lists which of its rules are assumptions.
 */
final class NovaPoshta implements Carrier {

	private const PAGE_SIZE     = 500;
	private const LIST_PAGES    = 50;
	private const TRACK_AT_ONCE = 100;
	private const QUOTE_TIMEOUT = 3;
	private const LOCKER_TYPES  = array( 'f9316480-5f2d-425d-bc2c-ac7cd29decf0', '95dc212d-479c-4ffb-a8ab-8c1b9073d0bc' );
	private const NAME_LENGTH   = 36;
	private const SERVICE       = 'WarehouseWarehouse';
	private const DELIVERED     = array( 9, 10, 11, 106 );
	private const ON_ITS_WAY    = array( 4, 5, 6, 12, 15, 41, 101, 104, 107, 111, 112 );

	/**
	 * Constructor.
	 *
	 * @param Client $client Client.
	 */
	public function __construct( private readonly Client $client ) {}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return __( 'Nova Poshta', 'parcelpoint' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured(): bool {
		return $this->client->has_key();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $page Page number from 1.
	 */
	public function cities( int $page ): Page {
		$response = $this->client->directory( 'getCities', self::page( $page ) );
		$cities   = array();

		foreach ( $response->rows as $row ) {
			if ( '' !== Response::text( $row, 'Ref' ) && '' !== Response::text( $row, 'Description' ) ) {
				$cities[] = new City( Response::text( $row, 'Ref' ), Response::text( $row, 'Description' ), Response::text( $row, 'AreaDescription' ) );
			}
		}

		return new Page( $cities, count( $response->rows ), $response->total );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $page Page number from 1.
	 */
	public function points( int $page ): Page {
		$response = $this->client->directory( 'getWarehouses', self::page( $page ) );
		$points   = array();

		foreach ( $response->rows as $row ) {
			if ( '' !== Response::text( $row, 'Ref' ) && '' !== Response::text( $row, 'CityRef' ) ) {
				$points[] = self::point( $row );
			}
		}

		return new Page( $points, count( $response->rows ), $response->total );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param QuoteRequest $request Request.
	 *
	 * @throws Uncertain When the answer holds no price.
	 */
	public function quote( QuoteRequest $request ): float {
		$response = $this->client->call(
			'InternetDocumentGeneral',
			'getDocumentPrice',
			array(
				'CitySender'    => $request->from_city,
				'CityRecipient' => $request->to_city,
				'Weight'        => self::decimal( $request->parcel->weight ),
				'ServiceType'   => self::SERVICE,
				'Cost'          => (string) $request->declared_value,
				'CargoType'     => 'Parcel',
				'SeatsAmount'   => '1',
				'OptionsSeat'   => array( self::seat( $request->parcel ) ),
			),
			self::QUOTE_TIMEOUT
		);
		$price    = Response::number( $response->rows[0] ?? array(), 'Cost' );

		if ( $price <= 0 ) {
			throw new Uncertain( __( 'The carrier sent no price.', 'parcelpoint' ) );
		}

		return $price;
	}

	/**
	 * {@inheritDoc}
	 */
	public function senders(): array {
		$senders = array();
		$list    = $this->client->call(
			'CounterpartyGeneral',
			'getCounterparties',
			array(
				'CounterpartyProperty' => 'Sender',
				'Page'                 => '1',
			)
		);

		foreach ( $list->rows as $row ) {
			$ref      = Response::text( $row, 'Ref' );
			$contacts = $this->client->call(
				'CounterpartyGeneral',
				'getCounterpartyContactPersons',
				array(
					'Ref'  => $ref,
					'Page' => '1',
				)
			);

			foreach ( $contacts->rows as $contact ) {
				$senders[] = new Sender( $ref, Response::text( $contact, 'Ref' ), Response::text( $row, 'Description' ) . ', ' . Response::text( $contact, 'Description' ) );
			}
		}

		return $senders;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param LabelRequest $request Request.
	 *
	 * @throws Rejected When the carrier returns no recipient.
	 */
	public function register_recipient( LabelRequest $request ): array {
		$response = $this->client->call(
			'CounterpartyGeneral',
			'save',
			array(
				'CounterpartyProperty' => 'Recipient',
				'CounterpartyType'     => 'PrivatePerson',
				'CityRef'              => $request->to->city_ref,
				'FirstName'            => self::cut( $request->first_name ),
				'MiddleName'           => '',
				'LastName'             => self::cut( $request->last_name ),
				'Phone'                => $request->phone,
				'Email'                => '',
			)
		);
		$person   = $response->rows[0]['ContactPerson'] ?? null;
		$contact  = is_array( $person ) && is_array( $person['data'][0] ?? null ) ? Response::text( $person['data'][0], 'Ref' ) : '';

		if ( '' === $response->first( 'Ref' ) || '' === $contact ) {
			throw new Rejected( __( 'The carrier did not accept the recipient.', 'parcelpoint' ) );
		}

		return array( $response->first( 'Ref' ), $contact );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param LabelRequest          $request   Request.
	 * @param array{string, string} $recipient Identifiers of the recipient and its contact person.
	 *
	 * @throws Uncertain When the carrier reports success and sends no number.
	 */
	public function create_label( LabelRequest $request, array $recipient ): Label {
		$response = $this->client->call(
			'InternetDocumentGeneral',
			'save',
			array(
				// The shop has already charged the customer. For lockers the carrier allows nothing else either.
				'PayerType'             => 'Sender',
				'PaymentMethod'         => $request->payment_method,
				'DateTime'              => self::day( time() ),
				'CargoType'             => 'Parcel',
				'Weight'                => self::decimal( $request->parcel->weight ),
				'ServiceType'           => self::SERVICE,
				'SeatsAmount'           => '1',
				'OptionsSeat'           => array( self::seat( $request->parcel ) ),
				'Description'           => self::cut( $request->description ),
				'Cost'                  => (string) $request->declared_value,
				'CitySender'            => $request->from->city_ref,
				'Sender'                => $request->sender->ref,
				'SenderAddress'         => $request->from->ref,
				'ContactSender'         => $request->sender->contact_ref,
				'SendersPhone'          => $request->sender_phone,
				'CityRecipient'         => $request->to->city_ref,
				'Recipient'             => $recipient[0],
				'RecipientAddress'      => $request->to->ref,
				'ContactRecipient'      => $recipient[1],
				'RecipientsPhone'       => $request->phone,
				'InfoRegClientBarcodes' => $request->reference,
			),
			30
		);
		$label    = self::label( $response->rows[0] ?? array() );

		if ( null === $label ) {
			throw new Uncertain( __( 'The carrier confirmed the label but sent no number.', 'parcelpoint' ) );
		}

		return $label;
	}

	/**
	 * {@inheritDoc}
	 *
	 * The list is searched here and not by the carrier: a filter it ignores or does not know would look like "not found".
	 *
	 * @param string $reference Reference.
	 * @param int    $since     When it was requested for the first time, Unix time.
	 * @param int    $until     When it was requested for the last time.
	 *
	 * @throws Uncertain When "not found" would be a guess: the list was not read to its end, or a match has no number.
	 */
	public function find_labels( string $reference, int $since, int $until ): array {
		$found    = array();
		$previous = null;
		$read     = 0;

		for ( $page = 1; $page <= self::LIST_PAGES; $page++ ) {
			$response = $this->client->call(
				'InternetDocumentGeneral',
				'getDocumentList',
				array(
					'DateTimeFrom' => self::day( $since - DAY_IN_SECONDS ),
					'DateTimeTo'   => self::day( max( $since, $until ) + DAY_IN_SECONDS ),
					'Page'         => (string) $page,
					'GetFullList'  => '0',
				)
			);

			// The end, or a carrier that sends the same page again and again.
			if ( array() === $response->rows || $response->rows === $previous ) {
				// Without a total a repeated page does not say whether there are more.
				$is_complete = null === $response->total ? array() === $response->rows : $read >= $response->total;

				if ( array() === $found && ! $is_complete ) {
					break;
				}

				return array_values( $found );
			}

			foreach ( $response->rows as $row ) {
				if ( Response::text( $row, 'InfoRegClientBarcodes' ) !== $reference ) {
					continue;
				}

				$label = self::label( $row );

				if ( null === $label ) {
					throw new Uncertain( __( 'The carrier confirmed the label but sent no number.', 'parcelpoint' ) );
				}

				$found[ $label->ref ] = $label;
			}

			$previous = $response->rows;
			$read    += count( $previous );
		}

		if ( array() !== $found ) {
			return array_values( $found );
		}

		throw new Uncertain( __( 'The list of labels at the carrier could not be read to its end.', 'parcelpoint' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Label $label Label.
	 */
	public function delete_label( Label $label ): void {
		$this->client->call( 'InternetDocumentGeneral', 'delete', array( 'DocumentRefs' => array( $label->ref ) ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Label $label Label.
	 */
	public function label_pdf( Label $label ): string {
		return $this->client->pdf( $label->ref );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param list<string> $numbers Tracking numbers.
	 */
	public function track( array $numbers ): array {
		$statuses = array();

		foreach ( array_chunk( $numbers, self::TRACK_AT_ONCE ) as $chunk ) {
			// With the phone number of the recipient the carrier would tell more. The status is all that is needed.
			$documents = array_map( static fn( string $number ): array => array( 'DocumentNumber' => $number ), $chunk );
			$response  = $this->client->call( 'TrackingDocumentGeneral', 'getStatusDocuments', array( 'Documents' => $documents ) );

			foreach ( $response->rows as $row ) {
				$code = Response::text( $row, 'StatusCode' );
				$statuses[ Response::text( $row, 'Number' ) ] = new TrackingStatus( self::stage( (int) $code ), $code, Scrubber::clean( Response::text( $row, 'Status' ) ) );
			}
		}

		return $statuses;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $number Tracking number.
	 */
	public function tracking_url( string $number ): string {
		return 'https://novaposhta.ua/tracking/?cargo_number=' . rawurlencode( $number );
	}

	/**
	 * Stage for a status code.
	 *
	 * @param int $code Status code of the carrier.
	 */
	public static function stage( int $code ): TrackingStage {
		return match ( true ) {
			1 === $code                                 => TrackingStage::Registered,
			2 === $code                                 => TrackingStage::Removed,
			in_array( $code, self::ON_ITS_WAY, true )   => TrackingStage::InTransit,
			7 === $code, 8 === $code                    => TrackingStage::Arrived,
			in_array( $code, self::DELIVERED, true )    => TrackingStage::Delivered,
			102 === $code, 103 === $code, 105 === $code => TrackingStage::Refused,
			124 === $code                               => TrackingStage::Lost,
			default                                     => TrackingStage::Unknown,
		};
	}

	/**
	 * A point of the directory.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function point( array $row ): Point {
		$limits    = is_array( $row['ReceivingLimitationsOnDimensions'] ?? null ) ? $row['ReceivingLimitationsOnDimensions'] : array();
		$per_place = Response::number( $row, 'PlaceMaxWeightAllowed' );
		$total     = Response::number( $row, 'TotalMaxWeightAllowed' );
		$weights   = array_filter( array( $per_place, $total ), static fn( float $weight ): bool => $weight > 0 );
		$is_locker = 'Postomat' === Response::text( $row, 'CategoryOfWarehouse' ) || in_array( Response::text( $row, 'TypeOfWarehouse' ), self::LOCKER_TYPES, true );

		return new Point(
			Response::text( $row, 'Ref' ),
			Response::text( $row, 'CityRef' ),
			$is_locker ? PointKind::Locker : PointKind::Branch,
			(int) Response::number( $row, 'Number' ),
			Response::text( $row, 'Description' ),
			'1' !== Response::text( $row, 'DenyToSelect' ) && in_array( Response::text( $row, 'WarehouseStatus' ), array( '', 'Working' ), true ),
			array() === $weights ? 0.0 : min( $weights ),
			array( Response::number( $limits, 'Length' ), Response::number( $limits, 'Width' ), Response::number( $limits, 'Height' ) )
		);
	}

	/**
	 * A label from the answer to "save" or from the list, or null when the identifiers are missing.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function label( array $row ): ?Label {
		$ref    = Response::text( $row, 'Ref' );
		$number = Response::text( $row, 'IntDocNumber' );
		$cost   = Response::number( $row, 'CostOnSite' );

		return '' === $ref || '' === $number ? null : new Label( $ref, $number, $cost > 0 ? $cost : null, Response::text( $row, 'EstimatedDeliveryDate' ) );
	}

	/**
	 * Parameters of a page.
	 *
	 * @param int $page Page number.
	 *
	 * @return array{Page: string, Limit: string}
	 */
	private static function page( int $page ): array {
		return array(
			'Page'  => (string) $page,
			'Limit' => (string) self::PAGE_SIZE,
		);
	}

	/**
	 * Measurements of the parcel. Parcel lockers need them.
	 *
	 * @param Parcel $parcel Parcel.
	 *
	 * @return array<string, string>
	 */
	private static function seat( Parcel $parcel ): array {
		return array(
			'weight'           => self::decimal( $parcel->weight ),
			'volumetricLength' => self::decimal( $parcel->sides[0] ),
			'volumetricWidth'  => self::decimal( $parcel->sides[1] ),
			'volumetricHeight' => self::decimal( $parcel->sides[2] ),
			'volumetricVolume' => self::decimal( max( 0.0004, $parcel->volume() ), 4 ),
		);
	}

	/**
	 * A number with a point, whatever the locale, and without needless zeros.
	 *
	 * @param float $value  Number.
	 * @param int   $digits Digits after the point.
	 */
	private static function decimal( float $value, int $digits = 2 ): string {
		return rtrim( rtrim( number_format( $value, $digits, '.', '' ), '0' ), '.' );
	}

	/**
	 * A text of at most 36 characters, the length the carrier allows.
	 *
	 * @param string $text Text.
	 */
	private static function cut( string $text ): string {
		return mb_substr( trim( $text ), 0, self::NAME_LENGTH, 'UTF-8' );
	}

	/**
	 * The day in Ukraine. The carrier refuses dates in the past, and a server on UTC is behind for two or three hours a night.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function day( int $timestamp ): string {
		return ( new \DateTimeImmutable( "@$timestamp" ) )->setTimezone( new \DateTimeZone( 'Europe/Kyiv' ) )->format( 'd.m.Y' );
	}
}
