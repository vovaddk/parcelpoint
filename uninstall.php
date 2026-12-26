<?php
/**
 * Runs when the plugin is deleted: removes the tables, the settings, the zone methods, the order fields and the jobs.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/autoload.php';

if ( is_multisite() ) {
	$parcelpoint_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $parcelpoint_sites as $parcelpoint_site ) {
		switch_to_blog( (int) $parcelpoint_site );
		Parcelpoint\Uninstaller::run();
		restore_current_blog();
	}
} else {
	Parcelpoint\Uninstaller::run();
}
