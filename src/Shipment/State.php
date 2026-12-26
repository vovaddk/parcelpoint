<?php
/**
 * States of a shipment.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Shipment;

/**
 * What the shop knows about the label of an order.
 *
 * Sending: a request is on its way, or its process died.
 * Uncertain: the carrier got the request and nobody knows whether the label exists.
 * Failed: there is no label, and a new attempt is allowed.
 */
enum State: string {

	case Sending   = 'sending';
	case Created   = 'created';
	case Uncertain = 'uncertain';
	case Failed    = 'failed';
	case Deleted   = 'deleted';
}
