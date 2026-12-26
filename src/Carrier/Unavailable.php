<?php
/**
 * The carrier was not reached.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

/**
 * The request was certainly not processed: no connection, or turned away because of too many requests. It may be repeated.
 */
final class Unavailable extends CarrierException {}
