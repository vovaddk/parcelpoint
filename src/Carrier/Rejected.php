<?php
/**
 * The carrier said no.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

/**
 * The carrier answered and refused. Nothing was created, and repeating the same request will not help.
 */
final class Rejected extends CarrierException {}
