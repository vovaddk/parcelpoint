<?php
/**
 * Tables.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Storage;

/**
 * Creates and removes the tables.
 */
final class Schema {

	public const VERSION = '1';
	public const OPTION  = 'parcelpoint_schema';

	/**
	 * Constructor.
	 *
	 * @param Database $db Database.
	 */
	public function __construct( private readonly Database $db ) {}

	/**
	 * Whether the tables were made by another version.
	 */
	public function is_outdated(): bool {
		return self::VERSION !== get_option( self::OPTION );
	}

	/**
	 * Creates or upgrades the tables.
	 *
	 * Cities and points exist in several generations at once: a download fills a new one while the shop reads the old one.
	 * Shipments have one row per order, which is what makes a second label impossible.
	 *
	 * All columns have the same character set on purpose. In a table that mixes them wpdb refuses every query with
	 * Cyrillic letters.
	 */
	public function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $this->db->charset();

		dbDelta(
			array(
				"CREATE TABLE {$this->db->cities()} (
					generation int unsigned NOT NULL,
					ref char(36) NOT NULL,
					name varchar(100) NOT NULL,
					area varchar(100) NOT NULL,
					search_name varchar(100) NOT NULL,
					search_latin varchar(150) NOT NULL,
					points int unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (generation,ref),
					KEY by_name (generation,search_name),
					KEY by_latin (generation,search_latin)
				) $charset;",
				"CREATE TABLE {$this->db->points()} (
					generation int unsigned NOT NULL,
					ref char(36) NOT NULL,
					city_ref char(36) NOT NULL,
					kind varchar(10) NOT NULL,
					number int unsigned NOT NULL,
					name varchar(255) NOT NULL,
					search_text varchar(255) NOT NULL,
					is_open tinyint unsigned NOT NULL,
					max_weight decimal(10,2) NOT NULL,
					max_length decimal(10,1) NOT NULL,
					max_width decimal(10,1) NOT NULL,
					max_height decimal(10,1) NOT NULL,
					PRIMARY KEY  (generation,ref),
					KEY by_city (generation,city_ref,number)
				) $charset;",
				"CREATE TABLE {$this->db->shipments()} (
					id bigint unsigned NOT NULL AUTO_INCREMENT,
					order_id bigint unsigned NOT NULL,
					state varchar(10) NOT NULL,
					reference varchar(36) NOT NULL,
					attempt int unsigned NOT NULL,
					token char(32) NOT NULL,
					doubtful_since bigint unsigned NOT NULL DEFAULT 0,
					claimed_at bigint unsigned NOT NULL,
					requested_at bigint unsigned NOT NULL DEFAULT 0,
					carrier_ref varchar(64) NOT NULL DEFAULT '',
					number varchar(36) NOT NULL DEFAULT '',
					cost decimal(10,2) NULL,
					delivery varchar(30) NOT NULL DEFAULT '',
					stage varchar(20) NOT NULL DEFAULT '',
					status_code varchar(10) NOT NULL DEFAULT '',
					status_text varchar(255) NOT NULL DEFAULT '',
					applied_code varchar(10) NOT NULL DEFAULT '',
					tracked_at bigint unsigned NOT NULL DEFAULT 0,
					error varchar(400) NOT NULL DEFAULT '',
					erased tinyint unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (id),
					UNIQUE KEY one_per_order (order_id),
					KEY to_track (state,tracked_at)
				) $charset;",
			)
		);

		update_option( self::OPTION, self::VERSION );
	}

	/**
	 * Removes the tables.
	 */
	public function drop(): void {
		foreach ( array( $this->db->cities(), $this->db->points(), $this->db->shipments() ) as $table ) {
			$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $table ) );
		}

		delete_option( self::OPTION );
	}
}
