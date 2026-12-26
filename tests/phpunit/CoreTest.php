<?php
/**
 * The core: jobs, the source registry, server paths.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log_Import\Http;
use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Plugin;
use Flaghoist\Log_Import\Sources;
use Flaghoist\Log_Import\Wall;

/**
 * Core tests.
 */
class CoreTest extends Import_TestCase {

	public function test_flaghoist_log_is_there(): void {
		$this->assertTrue( Wall::available() );
	}

	public function test_flaghoist_log_before_0_2_3_is_too_old(): void {
		$this->assertFalse( Wall::available( '0.2.0' ), 'It used a WordPress API that no longer exists.' );
		$this->assertFalse( Wall::available( '0.2.2' ), 'Pictures of private entries are protected from 0.2.3.' );
		$this->assertTrue( Wall::available( '0.2.3' ) );
		$this->assertTrue( Wall::available( '0.10.0' ) );
	}

	public function test_the_notice_names_the_version_needed(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		Plugin::missing_log_notice();
		$this->assertSame( '', ob_get_clean(), 'Only for people who can change plugins.' );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		ob_start();
		Plugin::missing_log_notice();
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( 'Flaghoist Log ' . Wall::MIN_LOG_VERSION . ' or later', $notice );
		$this->assertStringContainsString( 'notice-warning', $notice );
	}

	public function test_requests_name_the_plugin_never_the_site(): void {
		$this->assertSame( 'Flaghoist Log Import/' . FLAGHOIST_LOG_IMPORT_VERSION, Http::user_agent() );
		$this->assertStringNotContainsString( (string) wp_parse_url( home_url(), PHP_URL_HOST ), Http::user_agent() );
	}

	public function test_a_job_keeps_its_files_until_deleted(): void {
		$id = $this->job( Job::create() );
		$this->assertTrue( Job::valid_id( $id ) );
		$this->assertFileExists( Job::dir( $id ) . '/index.php' );
		$this->assertFileExists( Job::base_dir() . '/index.php' );
		$this->assertTrue(
			Job::write(
				$id,
				'state',
				array(
					'id'          => $id,
					'source'      => 'x',
					'status'      => 'running',
					'cursor'      => 0,
					'stats'       => array(),
					'attachments' => array(),
					'created'     => time(),
				)
			)
		);
		file_put_contents( Job::dir( $id ) . '/export.zip', 'private' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'running', Job::read( $id, 'state' )['status'] ?? '' );
		$this->assertGreaterThan( 0, Job::size( $id ) );
		$this->assertCount( 1, array_filter( Job::all(), static fn( array $job ): bool => $job['id'] === $id ) );

		$this->assertIsArray( Job::cancel( $id ) );
		$this->assertSame( 'cancelled', Job::read( $id, 'state' )['status'] ?? '' );
		$this->assertFileExists( Job::dir( $id ) . '/export.zip', 'Cancelling keeps the files (until the job is deleted).' );

		$this->assertTrue( Job::delete( $id ) );
		$this->assertDirectoryDoesNotExist( Job::dir( $id ) );
	}

	public function test_bad_job_ids_reach_no_file(): void {
		foreach ( array( '../../wp-config', 'ABCDEF0123456789', '0123', '0123456789abcdef/..' ) as $id ) {
			$this->assertSame( '', Job::dir( $id ) );
			$this->assertNull( Job::read( $id, 'state' ) );
			$this->assertFalse( Job::delete( $id ) );
		}
		$this->assertNull( Job::read( str_repeat( 'a', 16 ), 'wp-config' ) );
	}

	public function test_lists_count_past_their_limit(): void {
		$state = array();
		for ( $i = 0; $i < Job::MAX_LISTED + 3; $i++ ) {
			Job::add( $state, 'notes', array( 'ref' => (string) $i ) );
		}
		$this->assertCount( Job::MAX_LISTED, $state['notes'] );
		$this->assertSame( 3, $state['notes_dropped'] );
	}

	public function test_sources_fit_their_networks(): void {
		$this->assertSame( array( 'bluesky', 'linkedin', 'facebook', 'facebook_activity', 'mastodon', 'friendica', 'x' ), array_keys( Sources::all() ) );
		$this->assertSame( array( 'mastodon', 'friendica' ), Sources::for_network( array( 'publisher' => 'fediverse' ) ) );
		$this->assertSame( array( 'x' ), Sources::for_network( array( 'publisher' => '' ) ) );
		$this->assertSame( 'bluesky', Sources::for_publisher( 'bluesky' )['key'] ?? '' );
		$this->assertFalse( Sources::accepts( Sources::get( 'x' ) ?? array(), array( 'publisher' => 'bluesky' ) ) );
	}

	public function test_other_plugins_add_sources_but_never_replace_one(): void {
		$filter = static function ( array $sources ): array {
			$sources['myblog']  = array(
				'label'  => 'My blog',
				'runner' => Test_Runner::class,
			);
			$sources['bad key'] = array(
				'label'  => 'Bad',
				'runner' => Test_Runner::class,
			);
			$sources['norun']   = array(
				'label'  => 'No runner',
				'runner' => 'Missing_Class',
			);
			$sources['x']       = array(
				'label'  => 'Hijack',
				'runner' => Test_Runner::class,
			);
			return $sources;
		};
		add_filter( 'flaghoist_log_import_sources', $filter );
		$all = Sources::all();
		remove_filter( 'flaghoist_log_import_sources', $filter );
		$this->assertArrayHasKey( 'myblog', $all );
		$this->assertNull( $all['myblog']['publisher'] );
		$this->assertArrayNotHasKey( 'bad key', $all );
		$this->assertArrayNotHasKey( 'norun', $all );
		$this->assertNotSame( 'Hijack', $all['x']['label'] );
	}

	public function test_server_paths_must_be_inside_the_allowed_folders(): void {
		$uploads = wp_upload_dir();
		$inside  = $uploads['basedir'] . '/flaghoist-log-import-path-test.json';
		file_put_contents( $inside, '{}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( realpath( $inside ), Sources::allowed_path( $inside ) );
		$this->assertSame( realpath( $inside ), Sources::allowed_path( $uploads['basedir'] . '/../' . basename( $uploads['basedir'] ) . '/flaghoist-log-import-path-test.json' ) );
		wp_delete_file( $inside );
		$this->assertWPError( Sources::allowed_path( '/etc/passwd' ) );
		$this->assertWPError( Sources::allowed_path( '/nowhere/at/all' ) );
	}

	public function test_one_step_at_a_time(): void {
		$id = $this->job( Job::create() );
		$this->assertTrue( Job::lock( $id ) );
		$this->assertTrue( Job::locked( $id ) );
		$this->assertFalse( Job::lock( $id ), 'A second step waits.' );
		Job::unlock( $id );
		$this->assertFalse( Job::locked( $id ) );
		$this->assertTrue( Job::lock( $id ) );
		Job::unlock( $id );
	}

	public function test_remove_cancels_an_unfinished_job_then_deletes_it(): void {
		$id = $this->job( Job::create() );
		Job::write(
			$id,
			'state',
			array(
				'id'          => $id,
				'source'      => 'x',
				'status'      => 'running',
				'attachments' => array(),
			)
		);
		Job::lock( $id );
		$busy = Job::remove( $id );
		$this->assertWPError( $busy );
		$this->assertSame( 'flaghoist_log_import_busy', $busy->get_error_code() );
		Job::unlock( $id );
		$this->assertTrue( Job::remove( $id ) );
		$this->assertDirectoryDoesNotExist( Job::dir( $id ) );
		$this->assertWPError( Job::remove( $id ) );
	}

	public function test_sweep_removes_old_folders_that_never_became_jobs(): void {
		$job   = $this->job( Job::create() );
		$fresh = $this->job( Job::create() );
		$old   = $this->job( Job::create() );
		Job::write( $job, 'state', array( 'id' => $job ) );
		touch( Job::dir( $old ), time() - 2 * HOUR_IN_SECONDS );
		touch( Job::dir( $job ), time() - 2 * HOUR_IN_SECONDS );
		$this->assertSame( 1, Job::sweep() );
		$this->assertDirectoryDoesNotExist( Job::dir( $old ) );
		$this->assertDirectoryExists( Job::dir( $fresh ), 'A folder from the last hour may be an upload in progress.' );
		$this->assertDirectoryExists( Job::dir( $job ) );
	}

	public function test_the_folder_refuses_web_access_where_the_server_reads_htaccess(): void {
		$this->job( Job::create() );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( Job::base_dir() . '/.htaccess' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_server_paths_on_a_network_are_for_network_administrators(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse( Sources::may_use_paths() );
		grant_super_admin( get_current_user_id() );
		$this->assertTrue( Sources::may_use_paths() );
	}

	public function test_a_refused_path_never_says_whether_a_file_exists(): void {
		$missing = Sources::allowed_path( '/nowhere/at/all' );
		$outside = Sources::allowed_path( '/etc/hostname' );
		$this->assertWPError( $missing );
		$this->assertWPError( $outside );
		$this->assertSame( $missing->get_error_message(), $outside->get_error_message() );
		// The message names the two folders that allowed_path() really accepts.
		$this->assertStringContainsString( 'the folder that holds WordPress’s folder', $missing->get_error_message() );
		$this->assertStringContainsString( 'the uploads folder', $missing->get_error_message() );
	}
}
