<?php
/**
 * The Import screen's REST routes: permissions, preparing from a server path (inside and outside the allowed
 * folders) or an upload (checked), the list, a job's report, a step and its lock, cancel, delete (the job's files and
 * its uploaded export, never another job's). A source registered here (`restfake`) with its own runner keeps these
 * tests away from the real runners.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Rest;

/**
 * @covers \Flaghoist\Log_Import\Rest
 */
class RestTest extends Import_TestCase {

	private const NS = '/flaghoist-log-import/v1';

	/**
	 * Files made by a test, removed afterwards.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		require_once __DIR__ . '/includes/class-rest-fake-runner.php';
		Rest_Fake_Runner::reset();
		add_filter( 'flaghoist_log_import_sources', array( $this, 'add_source' ) );
		add_filter( 'flaghoist_log_import_allowed_roots', array( $this, 'roots' ) );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		parent::tear_down();
	}

	/**
	 * The test source.
	 *
	 * @param array<string, mixed> $sources Sources.
	 * @return array<string, mixed>
	 */
	public function add_source( $sources ): array {
		$sources['restfake'] = array(
			'label'      => 'Rest fake',
			'publisher'  => null,
			'runner'     => Rest_Fake_Runner::class,
			'extensions' => array( 'fake' ),
			'file_help'  => 'a .fake file',
			'what'       => 'test posts',
			'path'       => true,
		);
		return $sources;
	}

	/**
	 * Only the uploads folder may be read (the default also allows the folder holding WordPress, which is /tmp in CI).
	 *
	 * @return list<string>
	 */
	public function roots(): array {
		return array( (string) wp_upload_dir()['basedir'] );
	}

	/**
	 * Logs in an administrator of the site; on a network, also a network administrator unless asked not to (only
	 * they may give a path on the server).
	 *
	 * @param bool $network Network administrator too.
	 * @return int User id.
	 */
	private function admin( bool $network = true ): int {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( $network && is_multisite() ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
		return $id;
	}

	/**
	 * A file of the test, in the uploads folder or the system's temporary folder.
	 *
	 * @param string $extension Extension.
	 * @param bool   $inside    In the uploads folder.
	 * @return string
	 */
	private function file( string $extension, bool $inside = true ): string {
		$folder = $inside ? (string) wp_upload_dir()['basedir'] : sys_get_temp_dir();
		wp_mkdir_p( $folder );
		$file = $folder . '/rest-test-' . wp_generate_password( 12, false ) . '.' . $extension;
		file_put_contents( $file, 'export' );
		$this->files[] = $file;
		return $file;
	}

	/**
	 * Sends a request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under the namespace.
	 * @param array<string, mixed> $params Body parameters.
	 * @param array<string, mixed> $files  File parameters.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array(), array $files = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, self::NS . $route );
		if ( $params ) {
			$request->set_body_params( $params );
		}
		if ( $files ) {
			$request->set_file_params( $files );
		}
		return rest_do_request( $request );
	}

	private function error_code( WP_REST_Response $response ): string {
		$data = $response->get_data();
		return is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '';
	}

	/**
	 * Prepares a job from a server path with the test source.
	 *
	 * @return array{0: string, 1: int} Job id, account id.
	 */
	private function prepared(): array {
		$this->admin();
		$account  = $this->account( 'restfakenet', '' );
		$response = $this->call(
			'POST',
			'/jobs',
			array(
				'account_id' => $account,
				'source'     => 'restfake',
				'path'       => $this->file( 'fake' ),
			)
		);
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return array( $this->job( $response->get_data()['job']['id'] ), $account );
	}

	/**
	 * Job folders on disk.
	 *
	 * @return int
	 */
	private function folders(): int {
		return count( (array) glob( Job::base_dir() . '/*', GLOB_ONLYDIR ) );
	}

	public function test_visitors_get_401_and_editors_are_refused(): void {
		$routes = array(
			array( 'GET', '/sources' ),
			array( 'GET', '/accounts' ),
			array( 'GET', '/jobs' ),
			array( 'POST', '/jobs' ),
			array( 'GET', '/jobs/0123456789abcdef' ),
			array( 'DELETE', '/jobs/0123456789abcdef' ),
			array( 'POST', '/jobs/0123456789abcdef/run' ),
			array( 'POST', '/jobs/0123456789abcdef/cancel' ),
		);
		wp_set_current_user( 0 );
		foreach ( $routes as $route ) {
			$this->assertSame( 401, $this->call( $route[0], $route[1] )->get_status(), implode( ' ', $route ) );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( $routes as $route ) {
			$this->assertSame( 403, $this->call( $route[0], $route[1] )->get_status(), implode( ' ', $route ) );
		}
	}

	public function test_sources_and_accounts_for_the_form(): void {
		$this->admin();
		$account     = $this->account( 'restfakenet', '' );
		$sky_account = $this->account( 'restfakesky', 'bluesky' );

		$sources = $this->call( 'GET', '/sources' )->get_data();
		$fake    = wp_list_filter( $sources, array( 'key' => 'restfake' ) );
		$this->assertCount( 1, $fake );
		$fake = array_values( $fake )[0];
		$this->assertSame( array( 'fake' ), $fake['extensions'] );
		$this->assertTrue( $fake['path'] );
		$this->assertSame( array(), $fake['options'] );

		$accounts = $this->call( 'GET', '/accounts' )->get_data();
		$mine     = array_values( wp_list_filter( $accounts, array( 'id' => $account ) ) );
		$this->assertCount( 1, $mine );
		$this->assertContains( 'restfake', $mine[0]['sources'] );
		$this->assertStringContainsString( 'Me on restfakenet', $mine[0]['label'] );
		$this->assertStringContainsString( '(@me.example)', $mine[0]['label'] );
		$sky = array_values( wp_list_filter( $accounts, array( 'id' => $sky_account ) ) );
		if ( $sky ) {
			$this->assertNotContains( 'restfake', $sky[0]['sources'], 'A Bluesky network does not take the test source.' );
		}
	}

	public function test_prepare_from_a_path_inside_the_allowed_folders_gives_the_dry_run(): void {
		$this->admin();
		$account  = $this->account( 'restfakenet', '' );
		$path     = $this->file( 'fake' );
		$response = $this->call(
			'POST',
			'/jobs',
			array(
				'account_id' => $account,
				'source'     => 'restfake',
				'path'       => $path,
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$id   = $this->job( $data['job']['id'] );
		$this->assertSame( 2, $data['report']['total'] );
		$this->assertSame( 'ready', $data['job']['status'] );
		$this->assertFalse( $data['job']['owns_file'] );

		$this->assertCount( 1, Rest_Fake_Runner::$calls );
		$call = Rest_Fake_Runner::$calls[0];
		$this->assertSame( realpath( $path ), $call['path'] );
		$this->assertSame( $account, $call['account_id'] );
		$this->assertFalse( $call['owns_file'], 'A file given by its path is never the job’s.' );
		$this->assertSame( array(), $call['options'], 'A source added by another plugin gets no options.' );
		$this->assertDirectoryExists( Job::dir( $id ) );
	}

	public function test_prepare_refuses_a_path_outside_the_allowed_folders(): void {
		$this->admin();
		$account = $this->account( 'restfakenet', '' );
		$before  = $this->folders();
		foreach ( array( $this->file( 'fake', false ), '/etc/passwd', '../../../../etc/passwd', '/no/such/file.fake' ) as $path ) {
			$response = $this->call(
				'POST',
				'/jobs',
				array(
					'account_id' => $account,
					'source'     => 'restfake',
					'path'       => $path,
				)
			);
			$this->assertSame( 400, $response->get_status(), $path );
			$this->assertSame( 'flaghoist_log_import_path', $this->error_code( $response ), $path );
		}
		$this->assertSame( array(), Rest_Fake_Runner::$calls );
		$this->assertSame( $before, $this->folders() );
	}

	public function test_prepare_refuses_a_path_of_another_type_and_an_account_the_source_does_not_suit(): void {
		$this->admin();
		$account  = $this->account( 'restfakenet', '' );
		$response = $this->call(
			'POST',
			'/jobs',
			array(
				'account_id' => $account,
				'source'     => 'restfake',
				'path'       => $this->file( 'txt' ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'flaghoist_log_import_upload', $this->error_code( $response ) );

		$response = $this->call(
			'POST',
			'/jobs',
			array(
				'account_id' => $this->account( 'restfakesky', 'bluesky' ),
				'source'     => 'restfake',
				'path'       => $this->file( 'fake' ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'flaghoist_log_import_account', $this->error_code( $response ) );

		$response = $this->call(
			'POST',
			'/jobs',
			array(
				'account_id' => $account,
				'source'     => 'nosuchsource',
				'path'       => $this->file( 'fake' ),
			)
		);
		$this->assertSame( 'flaghoist_log_import_source', $this->error_code( $response ) );
		$this->assertSame( array(), Rest_Fake_Runner::$calls );
	}

	public function test_an_upload_is_checked_before_anything_is_saved(): void {
		$this->admin();
		$account = $this->account( 'restfakenet', '' );
		$before  = $this->folders();
		$params  = array(
			'account_id' => $account,
			'source'     => 'restfake',
		);
		$upload  = static fn( string $name, int $error = UPLOAD_ERR_OK, string $tmp = '' ): array => array(
			'export' => array(
				'name'     => $name,
				'type'     => 'application/octet-stream',
				'tmp_name' => $tmp,
				'error'    => $error,
				'size'     => 6,
			),
		);

		// A wrong extension, whatever type the browser claims.
		$response = $this->call( 'POST', '/jobs', $params, $upload( 'export.php', UPLOAD_ERR_OK, $this->file( 'php', false ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'flaghoist_log_import_upload', $this->error_code( $response ) );
		$this->assertStringContainsString( 'a .fake file', $response->get_data()['message'] );

		// The right extension, but not a file uploaded with this request.
		$response = $this->call( 'POST', '/jobs', $params, $upload( 'export.fake', UPLOAD_ERR_OK, $this->file( 'fake', false ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'flaghoist_log_import_upload', $this->error_code( $response ) );

		// Larger than PHP accepts.
		$response = $this->call( 'POST', '/jobs', $params, $upload( 'export.fake', UPLOAD_ERR_INI_SIZE ) );
		$this->assertSame( 413, $response->get_status() );
		$this->assertSame( 'flaghoist_log_import_too_large', $this->error_code( $response ) );
		$this->assertStringContainsString( '(' . size_format( wp_max_upload_size() ) . ')', $response->get_data()['message'], 'The message gives the server\'s limit.' );

		// Nothing given.
		$response = $this->call( 'POST', '/jobs', $params );
		$this->assertSame( 400, $response->get_status() );

		$this->assertSame( array(), Rest_Fake_Runner::$calls );
		$this->assertSame( $before, $this->folders(), 'No folder is made for a refused upload.' );
	}

	public function test_the_parts_of_an_account_label_are_texts_of_their_own_for_translators(): void {
		$account = array(
			'label'         => 'Me',
			'network_label' => 'Fediverse',
			'handle'        => '@me@social.example',
			'retired'       => true,
		);
		$this->assertSame( 'Fediverse: Me (@me@social.example) (retired)', Rest::account_label( $account ) );

		// The same two English texts mean other things elsewhere: each meaning has its context.
		$formats = array(
			'network and account' => array( '%1$s: %2$s', '%2$s on %1$s' ),
			'account and handle'  => array( '%1$s (%2$s)', '%1$s [%2$s]' ),
		);
		add_filter(
			'gettext_with_context_flaghoist-log-import',
			static fn ( string $translation, string $text, string $context ): string => isset( $formats[ $context ] ) && $formats[ $context ][0] === $text ? $formats[ $context ][1] : $translation,
			10,
			3
		);
		$this->assertSame( 'Me on Fediverse [@me@social.example] (retired)', Rest::account_label( $account ) );
	}

	public function test_the_list_and_a_job_with_its_report(): void {
		[ $id ] = $this->prepared();

		$rows = $this->call( 'GET', '/jobs' )->get_data();
		$row  = array_values( wp_list_filter( $rows, array( 'id' => $id ) ) );
		$this->assertCount( 1, $row );
		$this->assertSame( 'restfake', $row[0]['source'] );
		$this->assertSame( 'Rest fake', $row[0]['source_label'] );
		$this->assertStringContainsString( 'Me on restfakenet', $row[0]['account_label'] );
		$this->assertSame( 2, $row[0]['total'] );
		$this->assertSame( 0, $row[0]['cursor'] );
		$this->assertGreaterThan( 0, $row[0]['size'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $row[0]['created'] );

		$job = $this->call( 'GET', '/jobs/' . $id )->get_data();
		$this->assertSame( 2, $job['report']['total'], 'A job waiting to start comes with its dry run.' );
		$this->assertSame( 'ready', $job['summary']['status'] );

		$this->assertSame( 404, $this->call( 'GET', '/jobs/0123456789abcdef' )->get_status() );
	}

	public function test_a_step_runs_once_at_a_time_and_frees_its_lock(): void {
		[ $id ] = $this->prepared();

		// The lock WP-CLI takes too (Job::lock(): atomic).
		$this->assertTrue( Job::lock( $id ) );
		$this->assertFalse( Job::lock( $id ), 'A second step of the same job is refused.' );
		foreach ( array( array( 'POST', '/run' ), array( 'POST', '/cancel' ), array( 'DELETE', '' ) ) as $route ) {
			$response = $this->call( $route[0], '/jobs/' . $id . $route[1] );
			$this->assertSame( 409, $response->get_status(), implode( ' ', $route ) );
			$this->assertSame( 'flaghoist_log_import_busy', $this->error_code( $response ) );
		}
		$this->assertSame( 0, Rest_Fake_Runner::$runs );
		$this->assertDirectoryExists( Job::dir( $id ) );

		Job::unlock( $id );
		$response = $this->call( 'POST', '/jobs/' . $id . '/run' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'done', $response->get_data()['status'] );
		$this->assertSame( 2, $response->get_data()['cursor'] );
		$this->assertSame( 1, Rest_Fake_Runner::$runs );
		$this->assertSame( Rest::BUDGET, Rest_Fake_Runner::$budget );
		$this->assertFalse( Job::locked( $id ), 'The lock goes with the step.' );

		// An import that has ended is not run again.
		$this->assertSame( 'done', $this->call( 'POST', '/jobs/' . $id . '/run' )->get_data()['status'] );
		$this->assertSame( 1, Rest_Fake_Runner::$runs );
	}

	public function test_a_paused_step_says_how_long_to_wait(): void {
		[ $id ]                        = $this->prepared();
		Rest_Fake_Runner::$next_status = 'paused';
		$data                          = $this->call( 'POST', '/jobs/' . $id . '/run' )->get_data();
		$this->assertSame( 'paused', $data['status'] );
		$this->assertGreaterThan( 0, $data['retry_after'] );
		$this->assertLessThanOrEqual( 60, $data['retry_after'] );
	}

	public function test_cancel_stops_the_job_and_keeps_its_files(): void {
		[ $id ]   = $this->prepared();
		$response = $this->call( 'POST', '/jobs/' . $id . '/cancel' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'cancelled', $response->get_data()['job']['status'] );
		$this->assertSame( 1, Rest_Fake_Runner::$cancels );
		$this->assertDirectoryExists( Job::dir( $id ) );
	}

	public function test_paths_are_for_network_administrators_only(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'On a single site, its administrators may give paths.' );
		}
		$this->admin( false );
		$account = $this->account( 'restfakenet', '' );
		$fake    = array_values( wp_list_filter( $this->call( 'GET', '/sources' )->get_data(), array( 'key' => 'restfake' ) ) );
		$this->assertFalse( $fake[0]['path'], 'The screen offers no path to a site administrator.' );

		$response = $this->call(
			'POST',
			'/jobs',
			array(
				'account_id' => $account,
				'source'     => 'restfake',
				'path'       => $this->file( 'fake' ),
			)
		);
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'flaghoist_log_import_path', $this->error_code( $response ) );
		$this->assertSame( array(), Rest_Fake_Runner::$calls );
	}

	public function test_missing_and_refused_paths_get_the_same_answer(): void {
		$this->admin();
		$account  = $this->account( 'restfakenet', '' );
		$messages = array();
		foreach ( array( '/no/such/file.fake', $this->file( 'fake', false ) ) as $path ) {
			$response   = $this->call(
				'POST',
				'/jobs',
				array(
					'account_id' => $account,
					'source'     => 'restfake',
					'path'       => $path,
				)
			);
			$messages[] = $response->get_data()['message'];
		}
		$this->assertSame( $messages[0], $messages[1], 'The answer never tells which files exist.' );
	}

	public function test_the_list_sweeps_uploads_whose_preparation_died(): void {
		[ $id ] = $this->prepared();
		$dead   = $this->job( Job::create() );
		file_put_contents( Job::dir( $dead ) . '/export.fake', 'private' );
		touch( Job::dir( $dead ), time() - 2 * HOUR_IN_SECONDS );
		$fresh = $this->job( Job::create() );

		$this->assertSame( 200, $this->call( 'GET', '/jobs' )->get_status() );
		$this->assertDirectoryDoesNotExist( Job::dir( $dead ), 'An old folder with no job goes.' );
		$this->assertDirectoryExists( Job::dir( $fresh ), 'An upload being prepared stays.' );
		$this->assertDirectoryExists( Job::dir( $id ) );
	}

	public function test_the_total_is_kept_in_the_state(): void {
		[ $id ] = $this->prepared();
		$state  = (array) Job::read( $id, 'state' );
		$this->assertSame( 2, $state['total'], 'Stored once, when the job is prepared.' );

		// The list reads it from the state, not from the queue.
		$state['total'] = 5;
		Job::write( $id, 'state', $state );
		$row = array_values( wp_list_filter( $this->call( 'GET', '/jobs' )->get_data(), array( 'id' => $id ) ) );
		$this->assertSame( 5, $row[0]['total'] );

		// A job prepared before the total was stored: counted from its queue.
		unset( $state['total'] );
		Job::write( $id, 'state', $state );
		$this->assertSame( 2, Rest::total( $id, $state ) );
	}

	public function test_an_upload_is_saved_under_a_name_of_ours(): void {
		$this->assertSame( 'export.zip', Rest::upload_name( 'zip' ) );
		$this->assertSame( 'export.js', Rest::upload_name( 'js' ) );
	}

	public function test_delete_removes_the_job_folder_and_its_uploaded_export_only(): void {
		[ $id, $account ] = $this->prepared();
		$this->assertSame( 200, $this->call( 'DELETE', '/jobs/' . $id )->get_status() );
		$this->assertDirectoryDoesNotExist( Job::dir( $id ) );
		$this->assertSame( 1, Rest_Fake_Runner::$cancels, 'An unfinished job is cancelled before it goes.' );
		$this->assertSame( 404, $this->call( 'DELETE', '/jobs/' . $id )->get_status() );

		// An uploaded export, in a folder of its own: deleted with its job, and counted in its size.
		$upload = $this->job( Job::create() );
		$file   = Job::dir( $upload ) . '/export.fake';
		file_put_contents( $file, str_repeat( 'x', 1000 ) );
		$owned = $this->job( Rest_Fake_Runner::prepare( $file, $account, true ) );
		$this->assertSame( $upload, Job::upload_folder( $owned, (array) Job::read( $owned, 'state' ) ) );
		$this->assertGreaterThan( 1000, Rest::size( $owned, (array) Job::read( $owned, 'state' ) ) );

		// A job whose "own" export sits in another job's folder never deletes that job.
		$other = $this->job( Rest_Fake_Runner::prepare( Job::dir( $owned ) . '/state.json', $account, true ) );
		$this->assertSame( '', Job::upload_folder( $other, (array) Job::read( $other, 'state' ) ) );
		$this->assertSame( 200, $this->call( 'DELETE', '/jobs/' . $other )->get_status() );
		$this->assertDirectoryExists( Job::dir( $owned ) );

		$this->assertSame( 200, $this->call( 'DELETE', '/jobs/' . $owned )->get_status() );
		$this->assertDirectoryDoesNotExist( Job::dir( $owned ) );
		$this->assertDirectoryDoesNotExist( Job::dir( $upload ) );
	}
}
