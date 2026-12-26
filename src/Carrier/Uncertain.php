<?php
/**
 * Nobody knows whether the carrier did it.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier;

/**
 * The request was sent and no usable answer came back: a timeout, a 5xx, a broken body. The carrier may have done what
 * was asked, so a request that creates something must not be repeated before checking.
 */
final class Uncertain extends CarrierException {}
