<?php
/**
 * On a single site (phpunit-single.xml.dist): jobs live in the site's uploads folder, uninstall removes them.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Uninstall;
use Flaghoist\Log_Import\Wall;

/**
 * Single site tests.
 */
class SingleSiteTest extends Import_TestCase {

	public function test_jobs_live_in_the_sites_uploads_and_uninstall_removes_them(): void {
		$this->assertFalse( is_multisite() );
		$this->assertTrue( Wall::available() );
		$id = Job::create();
		$this->assertIsString( $id );
		$uploads = wp_upload_dir();
		$this->assertStringStartsWith( $uploads['basedir'] . '/flaghoist-log-import/', Job::dir( $id ) );
		Uninstall::run();
		$this->assertDirectoryDoesNotExist( Job::dir( $id ) );
	}
}
