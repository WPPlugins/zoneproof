<?php
/**
 * Removes every saved check when the plugin is deleted.
 *
 * @package ZoneProof
 */

namespace Zignites\ZoneProof\Uninstall;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes all checks on the current site, in batches.
 *
 * @return void
 */
function delete_site_checks() {
	do {
		$ids   = get_posts(
			array(
				'post_type'     => 'zoneproof_check',
				'post_status'   => array( 'any', 'trash', 'auto-draft' ),
				'fields'        => 'ids',
				'numberposts'   => 100,
				'no_found_rows' => true,
			)
		);
		$found = count( $ids );
		foreach ( $ids as $id ) {
			if ( ! wp_delete_post( $id, true ) ) {
				return;
			}
		}
	} while ( 100 === $found );
	delete_option( 'zoneproof_status' );
}

/**
 * Runs the cleanup on every site in a network, or on the single site.
 *
 * @return void
 */
function run() {
	if ( ! is_multisite() ) {
		delete_site_checks();
		return;
	}
	$offset = 0;
	do {
		$sites = get_sites(
			array(
				'number'  => 100,
				'offset'  => $offset,
				'fields'  => 'ids',
				'orderby' => 'id',
				'order'   => 'ASC',
			)
		);
		$found = count( $sites );
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			delete_site_checks();
			restore_current_blog();
		}
		$offset += $found;
	} while ( 100 === $found );
}

run();
