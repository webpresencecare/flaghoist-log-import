<?php
/**
 * Uninstall: job folders and transients go; imported entries stay.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Uninstall;
use Flaghoist\Log_Import\Wall;

/**
 * Uninstall tests.
 */
class UninstallTest extends Import_TestCase {

	public function test_job_files_go_and_entries_stay(): void {
		$account = $this->account( 'fedi', 'fediverse', 'me@fedi.example' );
		$entry   = Wall::insert(
			array(
				'account_id'     => $account,
				'network_key'    => 'fedi',
				'origin'         => 'import',
				'content_html'   => '<p>Imported</p>',
				'published_gmt'  => '2023-05-01T10:00:00Z',
				'remote_post_id' => 'https://fedi.example/objects/uninstall',
			)
		);
		$this->assertIsInt( $entry );
		$id = Job::create();
		$this->assertIsString( $id );
		file_put_contents( Job::dir( $id ) . '/export.zip', 'private' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		Job::write( $id, 'state', array( 'id' => $id ) );
		set_transient( 'flaghoist_log_import_lock_' . $id, 1, 60 );

		Uninstall::run();
		wp_cache_flush();

		$this->assertDirectoryDoesNotExist( Job::dir( $id ) );
		$this->assertFalse( get_transient( 'flaghoist_log_import_lock_' . $id ) );
		$this->assertSame( Wall::post_type(), get_post_type( $entry ) );
	}
}
