<?php
/**
 * Uninstall (called by uninstall.php): on every site, the plugin's job folders (working files: uploaded exports and
 * caches, which hold private data) and its transients go. Entries already imported stay: they belong to Flaghoist
 * Log's timeline.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes the plugin's files and caches.
 */
final class Uninstall {

	/**
	 * Runs on every site.
	 *
	 * @return void
	 */
	public static function run(): void {
		$sites = is_multisite() ? array_map(
			'intval',
			get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		) : array( get_current_blog_id() );
		foreach ( $sites as $site_id ) {
			if ( is_multisite() ) {
				switch_to_blog( $site_id );
			}
			self::site();
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
		delete_site_transient( Updater::CACHE );
	}

	/**
	 * The current site's job folders and transients.
	 *
	 * @return void
	 */
	public static function site(): void {
		global $wpdb;
		// Every job folder, also one without a report (an upload that never became a job): exports are private.
		$folders = glob( Job::base_dir() . '/*', GLOB_ONLYDIR );
		foreach ( is_array( $folders ) ? $folders : array() as $folder ) {
			if ( Job::valid_id( basename( $folder ) ) ) {
				Job::delete( basename( $folder ) );
			}
		}
		$base = Job::base_dir();
		foreach ( array( 'index.php', '.htaccess' ) as $guard ) {
			if ( is_file( $base . '/' . $guard ) ) {
				wp_delete_file( $base . '/' . $guard );
			}
		}
		if ( is_dir( $base ) ) {
			// Only when empty: a job folder made by hand stays.
			Files::direct()->rmdir( $base );
		}
		// The plugin's own marker on Bluesky pictures (their blob id, to copy a picture once); the pictures stay.
		delete_post_meta_by_key( '_flaghoist_log_import_blob' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: the plugin's own transients.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_flaghoist_log_import_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_flaghoist_log_import_' ) . '%'
			)
		);
		// Step locks (core's upgrader locks, options `flaghoist_log_import_<job>.lock`).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: the plugin's own locks.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'flaghoist_log_import_' ) . '%' . $wpdb->esc_like( '.lock' )
			)
		);
	}
}
