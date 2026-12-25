<?php
/**
 * Updates from GitHub (this plugin's own updater): only its own release, checked; never a git working copy.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log_Import\Updater;

/**
 * @covers \Flaghoist\Log_Import\Updater
 */
class UpdatesTest extends Import_TestCase {

	/**
	 * A release as GitHub's API returns it.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @return array<string, mixed>
	 */
	private function release( array $changes = array() ): array {
		$slug = Updater::slug();
		$repo = Updater::OWNER . '/' . $slug;
		return array_merge(
			array(
				'tag_name'   => 'v9.8.7',
				'draft'      => false,
				'prerelease' => false,
				'body'       => 'Notes',
				'assets'     => array(
					array(
						'name'                 => $slug . '.zip',
						'state'                => 'uploaded',
						'size'                 => 1234,
						'digest'               => 'sha256:' . str_repeat( 'a', 64 ),
						'url'                  => 'https://api.github.com/repos/' . $repo . '/releases/assets/42',
						'browser_download_url' => 'https://github.com/' . $repo . '/releases/download/v9.8.7/' . $slug . '.zip',
					),
				),
			),
			$changes
		);
	}

	public function set_up(): void {
		parent::set_up();
		delete_site_transient( Updater::CACHE );
	}

	public function test_parses_a_usable_release_and_refuses_others(): void {
		$ok = Updater::parse_release( $this->release() );
		$this->assertSame( 'ok', $ok['status'] );
		$this->assertSame( '9.8.7', $ok['version'] );
		$this->assertSame( str_repeat( 'a', 64 ), $ok['digest'] );
		$this->assertSame( 'invalid', Updater::parse_release( $this->release( array( 'prerelease' => true ) ) )['status'] );
		$this->assertSame( 'invalid', Updater::parse_release( $this->release( array( 'tag_name' => 'latest' ) ) )['status'] );
		$other                     = $this->release();
		$other['assets'][0]['url'] = 'https://api.github.com/repos/someone/else/releases/assets/42';
		$this->assertSame( 'invalid', Updater::parse_release( $other )['status'], 'Assets must be in the same repository.' );
	}

	public function test_offers_its_own_update_only(): void {
		add_filter( 'flaghoist_log_import_update_checks', '__return_true' );
		$asked = array();
		add_filter(
			'pre_http_request',
			function ( $reply, $args, $url ) use ( &$asked ) {
				$asked[] = $url;
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode( $this->release() ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
		$headers = array( 'UpdateURI' => Updater::repository_url() );
		$update  = Updater::filter_update( false, $headers, Updater::plugin_file() );
		$this->assertIsArray( $update );
		$this->assertSame( '9.8.7', $update['version'] );
		$this->assertSame( array( 'https://api.github.com/repos/' . Updater::OWNER . '/' . Updater::slug() . '/releases/latest' ), $asked );

		$this->assertFalse( Updater::filter_update( false, array( 'UpdateURI' => 'https://github.com/webpresencecare/other' ), 'other/other.php' ), 'Another plugin: not its business.' );
		$this->assertFalse( Updater::filter_update( false, array( 'UpdateURI' => 'https://github.com/someone/else' ), Updater::plugin_file() ) );
	}

	/**
	 * Makes GitHub answer with a release (through the test case's answers), and checks for updates on.
	 *
	 * @param array<string, mixed> $release Release, as GitHub's API returns it.
	 * @return void
	 */
	private function github_answers( array $release ): void {
		add_filter( 'flaghoist_log_import_update_checks', '__return_true' );
		$this->http[ 'https://api.github.com/repos/' . Updater::OWNER . '/' . Updater::slug() . '/releases/latest' ] = array( 200, (string) wp_json_encode( $release ) );
	}

	public function test_an_offer_says_which_wordpress_and_php_the_release_needs(): void {
		// GitHub keeps the notes with Windows line ends; its own generated notes follow.
		$notes = "Requires at least: 98.7\r\nRequires PHP: 97.6.5\r\n\r\n## What's Changed\r\n* Something by @someone";
		$this->github_answers( $this->release( array( 'body' => $notes ) ) );

		$update = Updater::filter_update( false, array( 'UpdateURI' => Updater::repository_url() ), Updater::plugin_file() );
		$this->assertIsArray( $update );
		$this->assertSame( '98.7', $update['requires'], 'The field WordPress reads for its own version.' );
		$this->assertSame( '97.6.5', $update['requires_php'], 'The field WordPress reads for PHP.' );
		$this->assertSame( '9.8.7', $update['version'] );

		$details = Updater::plugin_information( false, 'plugin_information', (object) array( 'slug' => Updater::slug() ) );
		$this->assertIsObject( $details );
		$this->assertSame( '98.7', $details->requires, 'View details shows what the release needs.' );
		$this->assertSame( '97.6.5', $details->requires_php );
	}

	public function test_an_offer_from_a_release_that_does_not_say_is_as_before(): void {
		$this->github_answers( $this->release() );

		$update = Updater::filter_update( false, array( 'UpdateURI' => Updater::repository_url() ), Updater::plugin_file() );
		$this->assertIsArray( $update );
		$this->assertSame( '', $update['requires'] );
		$this->assertSame( '', $update['requires_php'] );
		$this->assertTrue( is_wp_version_compatible( $update['requires'] ) && is_php_version_compatible( $update['requires_php'] ), 'WordPress reads an empty value as no requirement.' );

		$headers = get_plugin_data( FLAGHOIST_LOG_IMPORT_FILE, false, false );
		$details = Updater::plugin_information( false, 'plugin_information', (object) array( 'slug' => Updater::slug() ) );
		$this->assertIsObject( $details );
		$this->assertNotSame( '', $headers['RequiresWP'] );
		$this->assertSame( $headers['RequiresWP'], $details->requires, 'View details falls back to the installed version.' );
		$this->assertSame( $headers['RequiresPHP'], $details->requires_php );
	}

	/**
	 * Notes whose lines are not a plain version on a line of its own (GitHub sends null for a release without notes).
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function malformed_requirements(): array {
		return array(
			'one number'       => array( "Requires at least: 7\nRequires PHP: 8" ),
			'four numbers'     => array( "Requires at least: 7.2.1.4\nRequires PHP: 8.4.0.1" ),
			'words'            => array( "Requires at least: 7.2 or later\nRequires PHP: 8.4-beta" ),
			'HTML'             => array( "Requires at least: <b>7.2</b>\nRequires PHP: 8.4<script>" ),
			'not a line start' => array( "* Requires at least: 7.2 by @someone\n> Requires PHP: 8.4" ),
			'empty'            => array( "Requires at least:\nRequires PHP:" ),
			'empty notes'      => array( '' ),
			'not text'         => array( null ),
		);
	}

	/**
	 * @dataProvider malformed_requirements
	 */
	public function test_a_malformed_requirement_is_ignored( ?string $notes ): void {
		$release = Updater::parse_release( $this->release( array( 'body' => $notes ) ) );
		$this->assertSame( 'ok', $release['status'], 'The release is still usable.' );
		$this->assertSame( '', $release['requires'] );
		$this->assertSame( '', $release['requires_php'] );
	}

	public function test_one_requirement_can_come_without_the_other(): void {
		$release = Updater::parse_release( $this->release( array( 'body' => "Requires at least: 7.2\nRequires PHP: soon" ) ) );
		$this->assertSame( '7.2', $release['requires'] );
		$this->assertSame( '', $release['requires_php'] );

		$this->github_answers( $this->release( array( 'body' => "Notes first\n\nRequires PHP:   8.4  \n" ) ) );
		$update = Updater::filter_update( false, array( 'UpdateURI' => Updater::repository_url() ), Updater::plugin_file() );
		$this->assertIsArray( $update );
		$this->assertSame( '', $update['requires'] );
		$this->assertSame( '8.4', $update['requires_php'] );
	}

	public function test_a_release_cached_by_an_earlier_version_still_reads(): void {
		add_filter( 'flaghoist_log_import_update_checks', '__return_true' );
		$cached = Updater::parse_release( $this->release() );
		unset( $cached['requires'], $cached['requires_php'] );
		set_site_transient( Updater::CACHE, $cached, HOUR_IN_SECONDS );

		$release = Updater::release();
		$this->assertSame( 'ok', $release['status'] );
		$this->assertSame( '', $release['requires'] );
		$this->assertSame( '', $release['requires_php'] );
		$update = Updater::filter_update( false, array( 'UpdateURI' => Updater::repository_url() ), Updater::plugin_file() );
		$this->assertIsArray( $update );
		$this->assertSame( '9.8.7', $update['version'] );
		$this->assertSame( '', $update['requires_php'] );
	}

	/**
	 * Asks the updater for the cached release's package, as WordPress does before it unpacks an update. The release
	 * is in the cache already, so every request seen is one for the package (the test case answers it "not found",
	 * not the redirect GitHub answers with: the download stops there, nothing is written).
	 *
	 * @param string $notes The release's notes.
	 * @return array{result: mixed, asked: string[]}
	 */
	private function download_of_a_release_with( string $notes ): array {
		add_filter( 'flaghoist_log_import_update_checks', '__return_true' );
		$release = Updater::parse_release( $this->release( array( 'body' => $notes ) ) );
		set_site_transient( Updater::CACHE, $release, HOUR_IN_SECONDS );
		$result = Updater::pre_download( false, $release['package'], null, array( 'plugin' => Updater::plugin_file() ) );
		return array(
			'result' => $result,
			'asked'  => array_column( $this->requests, 'url' ),
		);
	}

	public function test_a_release_that_needs_a_newer_wordpress_is_not_downloaded(): void {
		$download = $this->download_of_a_release_with( "Requires at least: 98.7\nRequires PHP: 7.4\n" );

		$this->assertWPError( $download['result'] );
		$this->assertSame( 'flaghoist_log_import_update_requirements', $download['result']->get_error_code() );
		$message = $download['result']->get_error_message();
		$this->assertStringContainsString( 'WordPress 98.7', $message, 'The version it needs.' );
		$this->assertStringContainsString( 'WordPress ' . wp_get_wp_version(), $message, 'The version the site has.' );
		$this->assertStringContainsString( '9.8.7', $message, 'The version of the plugin.' );
		$this->assertSame( array(), $download['asked'], 'Nothing was fetched.' );
	}

	public function test_a_release_that_needs_a_newer_php_is_not_downloaded(): void {
		$download = $this->download_of_a_release_with( "Requires at least: 5.0\nRequires PHP: 97.6\n" );

		$this->assertWPError( $download['result'] );
		$this->assertSame( 'flaghoist_log_import_update_requirements', $download['result']->get_error_code() );
		$message = $download['result']->get_error_message();
		$this->assertStringContainsString( 'PHP 97.6', $message, 'The version it needs.' );
		$this->assertStringContainsString( 'PHP ' . PHP_VERSION, $message, 'The version the site has.' );
		$this->assertSame( array(), $download['asked'], 'Nothing was fetched.' );

		$update = Updater::filter_update( false, array( 'UpdateURI' => Updater::repository_url() ), Updater::plugin_file() );
		$this->assertIsArray( $update, 'The offer stays: the new version still shows, with WordPress’s own notice about PHP.' );
		$this->assertSame( '97.6', $update['requires_php'] );
	}

	/**
	 * Notes of releases this site can install.
	 *
	 * @return array<string, array{string}>
	 */
	public static function installable_notes(): array {
		return array(
			'both met'           => array( "Requires at least: 5.0\nRequires PHP: 7.4\n" ),
			'exactly this site'  => array( 'Requires at least: ' . implode( '.', array_slice( explode( '.', explode( '-', wp_get_wp_version() )[0] ), 0, 2 ) ) . "\nRequires PHP: " . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . "\n" ),
			'no lines'           => array( 'Notes' ),
			'malformed is no no' => array( "Requires at least: 98.7 or later\nRequires PHP: soon\n" ),
		);
	}

	/**
	 * @dataProvider installable_notes
	 */
	public function test_a_release_this_site_can_install_is_downloaded_as_before( string $notes ): void {
		$download = $this->download_of_a_release_with( $notes );

		$package = 'https://api.github.com/repos/' . Updater::OWNER . '/' . Updater::slug() . '/releases/assets/42';
		$this->assertSame( array( $package ), $download['asked'], 'The package was asked for.' );
		$this->assertWPError( $download['result'] );
		$this->assertSame( 'flaghoist_log_import_download_failed', $download['result']->get_error_code(), 'Only the faked download stopped it.' );
	}

	/**
	 * An update offer as WordPress hands it to `auto_update_plugin`.
	 *
	 * @param array<string, mixed> $fields Fields of the offer.
	 * @return stdClass
	 */
	private function offer( array $fields = array() ): stdClass {
		return (object) array_merge(
			array(
				'plugin'      => Updater::plugin_file(),
				'slug'        => Updater::slug(),
				'new_version' => '9.8.7',
			),
			$fields
		);
	}

	public function test_no_automatic_update_starts_for_a_release_the_site_cannot_take(): void {
		$this->assertNotFalse( has_filter( 'auto_update_plugin', array( Updater::class, 'auto_update' ) ), 'The updater answers WordPress.' );

		$wordpress = $this->offer( array( 'requires' => '99.1' ) );
		$php       = $this->offer(
			array(
				'requires'     => '5.0',
				'requires_php' => '97.6',
			)
		);
		foreach ( array( true, false ) as $asked ) {
			$this->assertFalse( Updater::auto_update( $asked, $wordpress ), 'A newer WordPress is needed.' );
			$this->assertFalse( Updater::auto_update( $asked, $php ), 'A newer PHP is needed.' );
		}
		// Null is WordPress asking whether code forces the setting (Plugins screen): no answer, the switch stays.
		$this->assertNull( Updater::auto_update( null, $wordpress ) );
		$this->assertNull( Updater::auto_update( null, $php ) );
		$this->assertFalse( apply_filters( 'auto_update_plugin', true, $wordpress ), 'Through WordPress’s filter.' );
	}

	public function test_the_answer_about_automatic_updates_is_left_alone_in_every_other_case(): void {
		$fits    = $this->offer(
			array(
				'requires'     => '5.0',
				'requires_php' => '7.4',
			)
		);
		$silent  = $this->offer();
		$empty   = $this->offer(
			array(
				'requires'     => '',
				'requires_php' => '',
			)
		);
		$another = $this->offer(
			array(
				'plugin'       => 'other/other.php',
				'requires'     => '99.1',
				'requires_php' => '97.6',
			)
		);
		foreach ( array( $fits, $silent, $empty, $another, 'not an offer' ) as $item ) {
			$this->assertTrue( Updater::auto_update( true, $item ), 'On stays on.' );
			$this->assertFalse( Updater::auto_update( false, $item ), 'Off stays off: automatic updates are never switched on here.' );
			$this->assertNull( Updater::auto_update( null, $item ), 'Undecided stays undecided.' );
		}
	}

	public function test_git_working_copy_is_never_checked(): void {
		add_filter( 'flaghoist_log_import_update_checks', '__return_false' );
		$this->assertFalse( Updater::filter_update( false, array( 'UpdateURI' => Updater::repository_url() ), Updater::plugin_file() ) );
	}

	public function test_package_checks(): void {
		$zip     = wp_tempnam( 'package.zip' );
		$archive = new ZipArchive();
		$archive->open( $zip, ZipArchive::OVERWRITE );
		$archive->addFromString( Updater::slug() . '/readme.txt', 'x' );
		$archive->close();
		$this->assertTrue( Updater::zip_has_root( $zip ) );
		$release = Updater::parse_release( $this->release() );
		$this->assertWPError( Updater::verify_package( $zip, $release ), 'Wrong size and checksum.' );
		$release['size']   = (int) filesize( $zip );
		$release['digest'] = (string) hash_file( 'sha256', $zip );
		$this->assertTrue( Updater::verify_package( $zip, $release ) );

		$archive->open( $zip, ZipArchive::OVERWRITE );
		$archive->addFromString( 'elsewhere/evil.php', 'x' );
		$archive->close();
		$this->assertFalse( Updater::zip_has_root( $zip ) );
		unlink( $zip );
	}
}
