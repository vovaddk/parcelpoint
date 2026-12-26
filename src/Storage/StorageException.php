<?php
/**
 * Storage error.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Storage;

/**
 * The database did not do what it was asked.
 */
final class StorageException extends \RuntimeException {}
