<?php
/**
 * X / Twitter: the archive read (tweets.js, manifest.js, a folder or a .zip), the mapping (replies, threads, quotes,
 * retweets, pictures, videos), a dry run, a run that inserts entries, and a second run that finds them all.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log\Entry;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Wall;
use Flaghoist\Log_Import\X_Mapper;
use Flaghoist\Log_Import\X_Runner;

/**
 * X / Twitter import.
 */
class XTest extends Import_TestCase {

	/**
	 * Archives built during the test.
	 *
	 * @var list<string>
	 */
	private array $zips = array();

	/**
	 * A 1×1 PNG.
	 *
	 * @return string
	 */
	private function png(): string {
		return (string) file_get_contents( $this->fixture( 'x/square.png' ) );
	}

	public function tear_down(): void {
		foreach ( $this->zips as $zip ) {
			if ( is_file( $zip ) ) {
				unlink( $zip );
			}
		}
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Builds an archive as X gives it: a .zip with data/tweets.js, data/manifest.js and data/tweets_media/.
	 *
	 * @param bool   $with_picture Whether the picture of post 1001 is in it.
	 * @param string $protection   Content of data/protected-history.js ('' for none).
	 * @return string Path.
	 */
	private function archive( bool $with_picture = true, string $protection = '' ): string {
		$path = get_temp_dir() . 'flaghoist-x-' . wp_generate_password( 8, false ) . '.zip';
		$zip  = new ZipArchive();
		$this->assertTrue( $zip->open( $path, ZipArchive::CREATE ) );
		$zip->addFromString( 'Your archive.html', '<!doctype html><title>Archive</title>' );
		$zip->addFromString( 'data/tweets.js', (string) file_get_contents( $this->fixture( 'x/tweets.js' ) ) );
		$zip->addFromString( 'data/manifest.js', (string) file_get_contents( $this->fixture( 'x/manifest.js' ) ) );
		if ( $with_picture ) {
			$zip->addFromString( 'data/tweets_media/1001-abc.png', $this->png() );
		}
		if ( '' !== $protection ) {
			$zip->addFromString( 'data/protected-history.js', $protection );
		}
		$zip->addFromString( 'data/direct-messages.js', 'window.YTD.direct_messages.part0 = []' );
		$zip->close();
		$this->zips[] = $path;
		return $path;
	}

	/**
	 * The mapping context of the fixture's owner.
	 *
	 * @return array{network_key: string, account_id: int, user_id: string, screen_name: string}
	 */
	private function ctx(): array {
		return array(
			'network_key' => 'x',
			'account_id'  => 7,
			'user_id'     => '42',
			'screen_name' => 'me_example',
		);
	}

	/**
	 * The mapped entries of the fixture, by post id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function mapped(): array {
		$archive = X_Mapper::open( $this->fixture( 'x/tweets.js' ) );
		$this->assertIsArray( $archive );
		$out = array();
		foreach ( X_Mapper::map_all( $archive['tweets'], $this->ctx() )['entries'] as $entry ) {
			$out[ $entry['ref'] ] = $entry;
		}
		return $out;
	}

	public function test_reads_tweets_js_alone_a_folder_and_a_zip(): void {
		$alone = X_Mapper::open( $this->fixture( 'x/tweets.js' ) );
		$this->assertIsArray( $alone );
		$this->assertSame( 'js', $alone['type'] );
		$this->assertCount( 9, $alone['tweets'] );
		$this->assertSame( '', $alone['user']['id'], 'tweets.js alone has no manifest.' );

		$folder = X_Mapper::open( dirname( $this->fixture( 'x/tweets.js' ) ) );
		$this->assertIsArray( $folder );
		$this->assertSame( 'dir', $folder['type'] );
		$this->assertSame(
			array(
				'id'          => '42',
				'screen_name' => 'me_example',
				'name'        => 'Me Example',
			),
			$folder['user']
		);

		$zip = X_Mapper::open( $this->archive() );
		$this->assertIsArray( $zip );
		$this->assertSame( 'zip', $zip['type'] );
		$this->assertCount( 9, $zip['tweets'] );
		$this->assertSame( 'me_example', $zip['user']['screen_name'] );
		$this->assertSame( array(), $zip['protection'] );

		// The pictures: the .zip opened once, each file of tweets_media found by its name.
		$media = X_Mapper::media( $this->archive() );
		$this->assertSame( 'zip', $media['type'] );
		$this->assertInstanceOf( ZipArchive::class, $media['zip'] );
		$this->assertSame( array( '1001-abc.png' ), array_keys( $media['files'] ) );
		$this->assertSame( $this->png(), X_Mapper::media_bytes( $media, '1001-abc.png' ) );
		$this->assertNull( X_Mapper::media_bytes( $media, '1001-missing.png' ) );
		X_Mapper::close_media( $media );
	}

	public function test_refuses_an_archive_too_large_for_one_request(): void {
		foreach ( array( $this->archive(), $this->fixture( 'x/tweets.js' ), dirname( $this->fixture( 'x/tweets.js' ) ) ) as $path ) {
			$result = X_Mapper::open( $path, 100 );
			$this->assertWPError( $result );
			$this->assertSame( 'flaghoist_log_import_too_big', $result->get_error_code() );
			$this->assertStringContainsString( 'wp flaghoist-log-import run', $result->get_error_message() );
		}
		$this->assertIsArray( X_Mapper::open( $this->archive(), 1048576 ), 'Under the limit, it opens.' );
	}

	public function test_posts_made_while_the_account_was_protected_are_private(): void {
		$archive = X_Mapper::open( $this->archive( true, (string) file_get_contents( $this->fixture( 'x/protected-history.js' ) ) ) );
		$this->assertIsArray( $archive );
		$this->assertSame(
			array(
				array(
					'at'     => '2018-01-03T00:00:00Z',
					'action' => 'protect',
				),
				array(
					'at'     => '2018-01-05T00:00:00Z',
					'action' => 'unprotect',
				),
			),
			$archive['protection']
		);
		$ctx    = array_merge( $this->ctx(), array( 'protection' => $archive['protection'] ) );
		$mapped = array_column( X_Mapper::map_all( $archive['tweets'], $ctx )['entries'], null, 'ref' );
		foreach ( array( '1004', '1005' ) as $ref ) {
			$this->assertSame( 'private', $mapped[ $ref ]['item']['status'], $ref );
			$this->assertSame( X_Mapper::PROTECTED, $mapped[ $ref ]['item']['audience'], $ref );
		}
		foreach ( array( '1001', '1003', '1008', '1009' ) as $ref ) {
			$this->assertSame( 'publish', $mapped[ $ref ]['item']['status'], $ref );
			$this->assertArrayNotHasKey( 'audience', $mapped[ $ref ]['item'], $ref );
		}

		// Protected now: every post is for followers only.
		$now = array(
			array(
				'at'     => '2018-01-03T00:00:00Z',
				'action' => 'protect',
			),
		);
		$this->assertTrue( X_Mapper::protected_at( $now, '2017-01-01T00:00:00Z' ) );
		// Unprotected first: it was protected before.
		$before = array(
			array(
				'at'     => '2018-01-03T00:00:00Z',
				'action' => 'unprotect',
			),
		);
		$this->assertTrue( X_Mapper::protected_at( $before, '2018-01-02T00:00:00Z' ) );
		$this->assertFalse( X_Mapper::protected_at( $before, '2018-01-04T00:00:00Z' ) );
		$this->assertFalse( X_Mapper::protected_at( array(), '2018-01-04T00:00:00Z' ) );
	}

	public function test_a_protected_account_is_imported_private_and_the_dry_run_says_so(): void {
		$account = $this->account( 'x', '', 'me_example' );
		$id      = $this->job( X_Runner::prepare( $this->archive( true, (string) file_get_contents( $this->fixture( 'x/protected-history.js' ) ) ), $account, false, array( 'link_cards' => false ) ) );
		$report  = X_Runner::dry_run( $id );
		$this->assertIsArray( $report );
		$this->assertSame( 2, $report['private'] );
		$this->assertCount( 1, array_filter( $report['notes'], static fn( string $note ): bool => str_contains( $note, 'protected' ) ) );

		$summary = X_Runner::run( $id, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$quote = Wall::find( 'x', '1004' );
		$this->assertSame( 'private', get_post_status( $quote ) );
		$this->assertSame( X_Mapper::PROTECTED, get_post_meta( $quote, Wall::meta_key( 'audience' ), true ) );
		$this->assertSame( 'publish', get_post_status( Wall::find( 'x', '1001' ) ) );
	}

	public function test_a_stored_picture_is_in_the_state_before_its_post_is_inserted(): void {
		$account = $this->account( 'x', '', 'me_example' );
		$id      = $this->job( X_Runner::prepare( $this->archive(), $account, false, array( 'link_cards' => false ) ) );
		$stop    = static function ( array $data ): array {
			if ( Wall::post_type() === $data['post_type'] ) {
				throw new RuntimeException( 'The step stops here.' );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $stop );
		try {
			X_Runner::run( $id, 60 );
			$this->fail( 'The step was meant to stop.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'The step stops here.', $e->getMessage() );
		} finally {
			remove_filter( 'wp_insert_post_data', $stop );
		}

		$state = Job::read( $id, 'state' );
		$cache = Job::read( $id, 'cache' );
		$this->assertIsArray( $state );
		$this->assertIsArray( $cache );
		$this->assertSame( 0, $state['cursor'], 'The post was not inserted.' );
		$this->assertCount( 1, $state['attachments'] );
		$picture = (int) $state['attachments'][0];
		$this->assertSame( $picture, (int) $cache['pictures']['x:1001-abc.png'] );
		$this->assertStringStartsWith( 'x-1001-abc', basename( (string) get_attached_file( $picture ) ) );

		$this->assertSame( array( 'removed_pictures' => 1 ), X_Runner::cancel( $id ), 'Cancel finds the picture.' );
		$this->assertNull( get_post( $picture ) );
	}

	public function test_refuses_what_is_not_an_archive(): void {
		$this->assertWPError( X_Mapper::parse_js( 'window.YTD.tweets.part0 = nothing' ) );
		$empty = X_Mapper::open( dirname( $this->fixture( 'x/tweets.js' ), 2 ) );
		$this->assertWPError( $empty );
		$this->assertSame( 'flaghoist_log_import_not_x', $empty->get_error_code() );
	}

	public function test_dates_and_languages(): void {
		$this->assertSame( '2018-10-10T20:19:24Z', X_Mapper::parse_date( 'Wed Oct 10 20:19:24 +0000 2018' ) );
		$this->assertSame( '2018-10-10T18:19:24Z', X_Mapper::parse_date( 'Wed Oct 10 20:19:24 +0200 2018' ) );
		$this->assertSame( '', X_Mapper::parse_date( 'yesterday' ) );
		$this->assertSame( 'id', X_Mapper::language( 'in' ) );
		$this->assertSame( '', X_Mapper::language( 'und' ) );
		$this->assertSame( 'fr', X_Mapper::language( 'FR' ) );
	}

	public function test_skips_posts_without_a_date_or_anything_in_them(): void {
		$archive = X_Mapper::open( $this->fixture( 'x/tweets.js' ) );
		$this->assertIsArray( $archive );
		$mapped = X_Mapper::map_all( $archive['tweets'], $this->ctx() );
		$this->assertCount( 7, $mapped['entries'] );
		$this->assertSame( array( '1006', '1007' ), array_column( $mapped['problems'], 'ref' ) );
		$this->assertSame( array( 'skipped', 'skipped' ), array_column( $mapped['problems'], 'kind' ) );
		$dates  = array_map( static fn( array $e ): string => $e['item']['published_gmt'], $mapped['entries'] );
		$sorted = $dates;
		sort( $sorted );
		$this->assertSame( $sorted, $dates, 'Oldest first.' );
	}

	public function test_maps_a_post_with_its_picture_link_and_mention(): void {
		$entry = $this->mapped()['1001'];
		$item  = $entry['item'];
		$this->assertSame( 'post', $item['kind'] );
		$this->assertSame( 7, $item['account_id'] );
		$this->assertSame( '1001', $item['remote_post_id'] );
		$this->assertSame( 'https://x.com/me_example/status/1001', $item['remote_post_url'] );
		$this->assertSame( '2018-01-01T10:00:00Z', $item['published_gmt'] );
		$this->assertSame( 'en', $item['language'] );
		$this->assertSame(
			array(
				'likes'   => 3,
				'reposts' => 1,
			),
			$item['stats_snapshot']
		);
		$this->assertSame(
			array(
				array(
					'file' => '1001-abc.png',
					'alt'  => 'A small square',
				),
			),
			$entry['media']
		);
		$this->assertSame( 'https://example.org/article', $entry['link_url'] );
		$this->assertStringContainsString( 'Hello &amp; welcome', $item['content_html'] );
		$this->assertStringContainsString( 'href="https://x.com/friend_ex"', $item['content_html'] );
		$this->assertStringContainsString( 'href="https://example.org/article"', $item['content_html'] );
		$this->assertStringNotContainsString( 't.co', $item['content_html'] );
		$this->assertStringContainsString( '#news', $item['content_html'] );
	}

	public function test_maps_replies_to_others_and_to_self(): void {
		$mapped = $this->mapped();

		$self = $mapped['1002'];
		$this->assertSame( 'reply', $self['item']['kind'] );
		$this->assertSame( '1001', $self['self_parent'] );
		$this->assertSame( 'https://x.com/me_example/status/1001', $self['item']['reference_url'] );

		$other = $mapped['1003'];
		$this->assertSame( 'reply', $other['item']['kind'] );
		$this->assertSame( '', $other['self_parent'] );
		$this->assertSame( 'https://x.com/someone_ex/status/5000', $other['item']['reference_url'] );
		$this->assertSame( 'someone_ex', $other['item']['quoted']['author_handle'] );
		$this->assertSame( 'https://x.com/someone_ex', $other['item']['quoted']['author_url'] );

		// No screen name in the archive, but the owner's id: the owner's own post.
		$lost = $mapped['1009'];
		$this->assertSame( '999', $lost['self_parent'] );
		$this->assertSame( 'https://x.com/me_example/status/999', $lost['item']['reference_url'] );
		$this->assertSame( 'id', $lost['item']['language'] );
	}

	public function test_maps_quotes_and_retweets(): void {
		$mapped = $this->mapped();

		$quote = $mapped['1004']['item'];
		$this->assertSame( 'quote', $quote['kind'] );
		$this->assertSame( 'https://x.com/other_ex/status/7000', $quote['reference_url'] );
		$this->assertSame( 'other_ex', $quote['quoted']['author_handle'] );
		$this->assertStringNotContainsString( 'https://', $quote['content_html'], 'The quoted post\'s address leaves the text.' );
		$this->assertSame( '', $mapped['1004']['link_url'] );

		$retweet = $mapped['1005'];
		$this->assertSame( 'repost', $retweet['item']['kind'] );
		$this->assertSame( '', $retweet['item']['content_html'] );
		$this->assertSame( 'Other Example', $retweet['item']['quoted']['author_name'] );
		$this->assertSame( 'https://x.com/other_ex', $retweet['item']['quoted']['url'], 'Without the original\'s id: its author\'s profile.' );
		$this->assertStringContainsString( 'The original words, cut', $retweet['item']['quoted']['content_html'] );
		$this->assertStringNotContainsString( 't.co', $retweet['item']['quoted']['content_html'] );
	}

	public function test_a_video_is_a_note_and_counted(): void {
		$video = $this->mapped()['1008'];
		$this->assertSame( 1, $video['videos'] );
		$this->assertSame( array(), $video['media'] );
		$this->assertCount( 1, $video['notes'] );
		$this->assertArrayNotHasKey( 'language', $video['item'], '"und" is no language.' );
	}

	public function test_refuses_an_account_on_a_network_with_a_protocol(): void {
		$account = $this->account( 'bluesky', 'bluesky', 'me.bsky.example' );
		$result  = X_Runner::prepare( $this->archive(), $account );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_account', $result->get_error_code() );
	}

	public function test_dry_run_counts_without_writing(): void {
		$account = $this->account( 'x', '', 'me_example' );
		$id      = $this->job( X_Runner::prepare( $this->archive(), $account, false, array( 'link_cards' => false ) ) );
		$posts   = wp_count_posts( Wall::post_type() );

		$report = X_Runner::dry_run( $id );
		$this->assertIsArray( $report );
		$this->assertSame( 'x', $report['source'] );
		$this->assertSame( 7, $report['total'] );
		$this->assertSame( 0, $report['duplicates'] );
		$this->assertSame( 1, $report['self_threads'] );
		$this->assertSame(
			array(
				'post'   => 2,
				'thread' => 1,
				'reply'  => 2,
				'quote'  => 1,
				'repost' => 1,
			),
			$report['by_kind']
		);
		$this->assertSame( 1, $report['pictures'] );
		$this->assertSame( 0, $report['missing_files'] );
		$this->assertSame( 1, $report['videos'] );
		$this->assertSame( 1, $report['retweets'] );
		$this->assertSame( 0, $report['link_cards'] );
		$this->assertSame( 2, $report['skipped_early'] );
		$this->assertSame( 4, $report['languages']['en'] );
		$this->assertSame( '2018-01-01T10:00:00Z', $report['first'] );
		$this->assertSame( '2018-01-07T08:00:00Z', $report['last'] );
		foreach ( array( 'blob_count', 'originals_count', 'requests', 'notes' ) as $key ) {
			$this->assertArrayHasKey( $key, $report );
		}
		$this->assertEquals( $posts, wp_count_posts( Wall::post_type() ), 'A dry run writes nothing.' );

		$missing = $this->job( X_Runner::prepare( $this->archive( false ), $account, false, array( 'link_cards' => false ) ) );
		$report  = X_Runner::dry_run( $missing );
		$this->assertIsArray( $report );
		$this->assertSame( 0, $report['pictures'] );
		$this->assertSame( 1, $report['missing_files'] );
	}

	public function test_run_inserts_entries_and_a_second_run_finds_them(): void {
		$account = $this->account( 'x', '', 'me_example' );
		$archive = $this->archive();
		$id      = $this->job( X_Runner::prepare( $archive, $account, true, array( 'link_cards' => false ) ) );

		$summary = X_Runner::run( $id, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['failed'] );
		$this->assertSame( 2, $summary['stats']['skipped'] );
		$this->assertSame( 1, $summary['stats']['pictures'] );
		$this->assertFileExists( $archive, 'The archive stays until the job is deleted.' );

		$first = Wall::find( 'x', '1001' );
		$this->assertGreaterThan( 0, $first );
		$media = json_decode( (string) get_post_meta( $first, Entry::META_MEDIA_IDS, true ), true );
		$this->assertIsArray( $media );
		$this->assertCount( 1, $media );
		$this->assertSame( 'attachment', get_post_type( $media[0] ) );
		$this->assertSame( Wall::COPIED, get_post_meta( $media[0], Entry::META_COPIED, true ) );
		$this->assertSame( 'A small square', get_post_meta( $media[0], '_wp_attachment_image_alt', true ) );

		// A reply to one's own post on the timeline is a thread.
		$thread = Wall::find( 'x', '1002' );
		$this->assertSame( $first, wp_get_post_parent_id( $thread ) );
		$this->assertSame( 'post', Taxonomies::get_kind( $thread ) );

		$this->assertSame( 'quote', Taxonomies::get_kind( Wall::find( 'x', '1004' ) ) );
		$this->assertSame( 'repost', Taxonomies::get_kind( Wall::find( 'x', '1005' ) ) );
		$this->assertSame( 'reply', Taxonomies::get_kind( Wall::find( 'x', '1009' ) ), 'Its parent is not on the wall: a reply.' );
		$this->assertContains( '1009', array_column( $summary['notes'], 'ref' ) );

		$again = $this->job( X_Runner::prepare( $archive, $account, false, array( 'link_cards' => false ) ) );
		$this->assertSame( 7, X_Runner::dry_run( $again )['duplicates'] );
		$summary = X_Runner::run( $again, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 0, $summary['stats']['imported'] );
		$this->assertSame( 7, $summary['stats']['duplicate'] );
	}

	public function test_a_link_card_is_asked_for_through_safe_requests(): void {
		$account = $this->account( 'x', '', 'me_example' );
		$id      = $this->job( X_Runner::prepare( $this->archive(), $account ) );
		$summary = X_Runner::run( $id, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$this->assertContains( 'https://example.org/article', array_column( $this->requests, 'url' ) );
	}
}
