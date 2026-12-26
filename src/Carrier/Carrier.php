<?php
/**
 * A delivery company.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

use Parcelpoint\Domain\City;
use Parcelpoint\Domain\Point;

/**
 * What the plugin needs from a delivery company. Another one can be added with the filter "parcelpoint_carrier".
 *
 * Every method throws a CarrierException when it does not work.
 */
interface Carrier {

	/**
	 * Name for screens and notes.
	 */
	public function name(): string;

	/**
	 * Whether the credentials are there. They are not checked.
	 */
	public function is_configured(): bool;

	/**
	 * A page of the list of cities.
	 *
	 * @param int $page Page number from 1.
	 *
	 * @return Page<City>
	 */
	public function cities( int $page ): Page;

	/**
	 * A page of the list of points in the whole country.
	 *
	 * @param int $page Page number from 1.
	 *
	 * @return Page<Point>
	 */
	public function points( int $page ): Page;

	/**
	 * Price in hryvnias. A customer is waiting, so this must give up early.
	 *
	 * @param QuoteRequest $request Request.
	 */
	public function quote( QuoteRequest $request ): float;

	/**
	 * Senders and contact persons of the account.
	 *
	 * @return list<Sender>
	 */
	public function senders(): array;

	/**
	 * Makes sure the carrier knows the recipient. May be repeated freely, it creates no label.
	 *
	 * @param LabelRequest $request Request.
	 *
	 * @return array{string, string} Identifiers of the recipient and its contact person.
	 */
	public function register_recipient( LabelRequest $request ): array;

	/**
	 * Creates a label. An Uncertain exception means that the label may exist.
	 *
	 * @param LabelRequest          $request   Request.
	 * @param array{string, string} $recipient Result of register_recipient().
	 */
	public function create_label( LabelRequest $request, array $recipient ): Label;

	/**
	 * Finds labels by our own reference.
	 *
	 * @param string $reference Reference.
	 * @param int    $since     When it was requested for the first time, Unix time.
	 * @param int    $until     When it was requested for the last time.
	 *
	 * @return list<Label> All matches, the oldest first. Empty only when the complete list was searched.
	 */
	public function find_labels( string $reference, int $since, int $until ): array;

	/**
	 * Deletes a label that was not handed over yet.
	 *
	 * @param Label $label Label.
	 */
	public function delete_label( Label $label ): void;

	/**
	 * The label as a PDF file.
	 *
	 * @param Label $label Label.
	 */
	public function label_pdf( Label $label ): string;

	/**
	 * Statuses by tracking number. Numbers the carrier does not mention are missing.
	 *
	 * @param list<string> $numbers Any number of tracking numbers.
	 *
	 * @return array<int|string, TrackingStatus>
	 */
	public function track( array $numbers ): array;

	/**
	 * Page where the customer sees the way of the parcel.
	 *
	 * @param string $number Tracking number.
	 */
	public function tracking_url( string $number ): string;
}
