<?php
/**
 * Mastodon (ActivityPub archive): reading the outbox, who could see a post, originals looked up, pictures from the
 * archive, a dry run, a run, a second run.
 *
 * The archive (fixtures/mastodon/archive) is invented: me@social.example, with a public post with a picture, a
 * followers-only post, a direct message, a reply in its own thread, a reply to a friend, two boosts (one of a post that
 * is gone), a boost of its own post, a like, a post without a real date and one with a video.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log\Entry;
use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Mastodon_Mapper;
use Flaghoist\Log_Import\Mastodon_Resolver;
use Flaghoist\Log_Import\Mastodon_Runner;
use Flaghoist\Log_Import\Wall;

/**
 * Mastodon source.
 */
class MastodonTest extends Import_TestCase {

	private const ME = 'https://social.example/users/me';

	/**
	 * Temporary files made by a test.
	 *
	 * @var list<string>
	 */
	private array $temporary = array();

	public function set_up(): void {
		parent::set_up();
		$this->http = array(
			'https://other.example/api/v1/statuses/500' => array( 200, (string) file_get_contents( $this->fixture( 'mastodon/status-500.json' ) ) ),
			'https://far.example/notes/abc'             => array( 200, (string) file_get_contents( $this->fixture( 'mastodon/note-abc.json' ) ) ),
			'https://far.example/actors/alice'          => array( 200, (string) file_get_contents( $this->fixture( 'mastodon/actor-alice.json' ) ) ),
		);
	}

	public function tear_down(): void {
		foreach ( array_reverse( $this->temporary ) as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			} elseif ( is_dir( $path ) ) {
				rmdir( $path );
			}
		}
		remove_filter( 'pre_http_request', array( $this, 'slow_answer' ), 11 );
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * An archive of its own for a test: these activities, the fixture's actor.json.
	 *
	 * @param list<array<string, mixed>> $activities Activities.
	 */
	private function make_archive( array $activities ): string {
		$dir = trailingslashit( get_temp_dir() ) . 'mastodon-test-' . wp_generate_password( 8, false, false );
		mkdir( $dir );
		$this->temporary[] = $dir;
		file_put_contents(
			$dir . '/outbox.json',
			wp_json_encode(
				array(
					'type'         => 'OrderedCollection',
					'orderedItems' => $activities,
				)
			)
		);
		copy( $this->archive() . '/actor.json', $dir . '/actor.json' );
		$this->temporary[] = $dir . '/outbox.json';
		$this->temporary[] = $dir . '/actor.json';
		return $dir;
	}

	/**
	 * A boost of an address.
	 *
	 * @return array<string, mixed>
	 */
	private function boost( int $n, string $address ): array {
		return array(
			'id'        => self::ME . '/statuses/' . ( 100 + $n ) . '/activity',
			'type'      => 'Announce',
			'actor'     => self::ME,
			'published' => sprintf( '2024-03-%02dT10:00:00Z', $n ),
			'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object'    => $address,
		);
	}

	/**
	 * A server that takes two seconds to answer.
	 *
	 * @param mixed  $pre  Answer so far.
	 * @param mixed  $args Arguments.
	 * @param string $url  Address.
	 * @return mixed
	 */
	public function slow_answer( $pre, $args, $url ) {
		if ( 'slow.example' === wp_parse_url( $url, PHP_URL_HOST ) ) {
			sleep( 2 );
		}
		return $pre;
	}

	private function archive(): string {
		return $this->fixture( 'mastodon/archive' );
	}

	private function my_account(): int {
		return $this->account( 'fediverse', 'fediverse', '@me@social.example' );
	}

	/**
	 * Requests made to a host.
	 */
	private function requests_to( string $host ): int {
		return count( array_filter( $this->requests, static fn( array $r ): bool => wp_parse_url( $r['url'], PHP_URL_HOST ) === $host ) );
	}

	public function test_open_reads_the_outbox_and_the_actor(): void {
		$archive = Mastodon_Mapper::open( $this->archive() );
		$this->assertIsArray( $archive );
		$this->assertSame( 'dir', $archive['type'] );
		$this->assertCount( 11, $archive['activities'] );
		$this->assertSame( 'me@social.example', Mastodon_Mapper::handle_of( $archive['actor'] ) );

		$also = Mastodon_Mapper::open( $this->archive() . '/outbox.json' );
		$this->assertIsArray( $also, 'outbox.json itself, actor.json next to it.' );
		$this->assertCount( 11, $also['activities'] );
	}

	public function test_open_refuses_what_is_not_an_archive(): void {
		$result = Mastodon_Mapper::open( $this->fixture( 'mastodon' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_not_mastodon', $result->get_error_code() );
	}

	public function test_open_reads_a_zip_wrapped_in_one_folder(): void {
		$zip_path          = wp_tempnam( 'mastodon-archive' );
		$this->temporary[] = $zip_path;
		$zip               = new ZipArchive();
		$this->assertTrue( $zip->open( $zip_path, ZipArchive::OVERWRITE ) );
		foreach ( array( 'outbox.json', 'actor.json', 'media_attachments/files/111/original/red-dot.png' ) as $file ) {
			$zip->addFile( $this->archive() . '/' . $file, 'archive-2024/' . $file );
		}
		$zip->close();

		$archive = Mastodon_Mapper::open( $zip_path );
		$this->assertIsArray( $archive );
		$this->assertSame( 'zip', $archive['type'] );
		$this->assertCount( 11, $archive['activities'] );
		$names = Mastodon_Mapper::file_names( $archive );
		$this->assertArrayHasKey( 'media_attachments/files/111/original/red-dot.png', $names );
		$this->assertSame( file_get_contents( $this->fixture( 'red-dot.png' ) ), Mastodon_Mapper::media_bytes( $archive, 'media_attachments/files/111/original/red-dot.png' ) );
		$this->assertNull( Mastodon_Mapper::media_bytes( $archive, '../outbox.json' ), 'Never a path out of the archive.' );
	}

	public function test_audience_from_the_addressing(): void {
		$public    = 'https://www.w3.org/ns/activitystreams#Public';
		$followers = self::ME . '/followers';
		$this->assertSame( 'public', Mastodon_Mapper::audience( array( 'to' => array( $public ) ) ) );
		$this->assertSame(
			'unlisted',
			Mastodon_Mapper::audience(
				array(
					'to' => array( $followers ),
					'cc' => array( $public ),
				)
			)
		);
		$this->assertSame( 'followers', Mastodon_Mapper::audience( array( 'to' => array( $followers ) ) ) );
		$this->assertSame( 'direct', Mastodon_Mapper::audience( array( 'to' => array( 'https://other.example/users/friend' ) ) ) );
	}

	public function test_first_link_skips_mentions_hashtags_and_the_quote_line(): void {
		$html = '<p class="quote-inline">RE: <a href="https://other.example/@friend/1">other.example/@friend/1</a></p>'
			. '<p><span class="h-card"><a href="https://other.example/@friend" class="u-url mention">@friend</a></span> '
			. '<a href="https://social.example/tags/demo" class="mention hashtag" rel="tag">#demo</a> '
			. '<a href="https://social.example/tags/other">#other</a> '
			. '<a href="https://news.example/a?b=1&amp;c=2">news.example/a</a></p>';
		$this->assertSame( 'https://news.example/a?b=1&c=2', Mastodon_Mapper::first_link( $html ) );
		$this->assertSame( '', Mastodon_Mapper::first_link( '<p>No link.</p>' ) );
	}

	public function test_mastodon_parts_of_an_address(): void {
		$this->assertSame(
			array(
				'base' => 'https://other.example',
				'id'   => '500',
			),
			Mastodon_Resolver::mastodon_parts( 'https://other.example/users/friend/statuses/500' )
		);
		$this->assertSame( '7', Mastodon_Resolver::mastodon_parts( 'https://other.example/@friend/7' )['id'] ?? '' );
		$this->assertNull( Mastodon_Resolver::mastodon_parts( 'https://far.example/notes/abc' ) );
	}

	public function test_prepare_refuses_an_account_of_someone_else(): void {
		$account = $this->account( 'fediverse', 'fediverse', 'someone@other.example' );
		$result  = Mastodon_Runner::prepare( $this->archive(), $account );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_account', $result->get_error_code() );
	}

	public function test_prepare_refuses_a_network_that_is_not_fediverse(): void {
		$account = $this->account( 'bluesky', 'bluesky', 'me.example' );
		$result  = Mastodon_Runner::prepare( $this->archive(), $account );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_account', $result->get_error_code() );
	}

	public function test_dry_run_counts_without_asking_anything(): void {
		$id     = $this->job( Mastodon_Runner::prepare( $this->archive(), $this->my_account() ) );
		$report = Mastodon_Runner::dry_run( $id );
		$this->assertIsArray( $report );

		$this->assertSame( 'mastodon', $report['source'] );
		$this->assertSame( 7, $report['total'] );
		$this->assertSame(
			array(
				'post'   => 3,
				'thread' => 1,
				'reply'  => 1,
				'repost' => 2,
			),
			$report['by_kind']
		);
		$this->assertSame( 0, $report['duplicates'] );
		$this->assertSame( 1, $report['self_threads'] );
		$this->assertSame( 2, $report['skipped_early'], 'The boost of its own post and the post without a date.' );
		$this->assertSame( 1, $report['direct'] );
		$this->assertSame( array( Mastodon_Mapper::AUDIENCE_FOLLOWERS => 1 ), $report['private'] );
		$this->assertSame( 3, $report['originals_count'] );
		$this->assertSame( 1, $report['pictures'] );
		$this->assertSame( 1, $report['blob_count'] );
		$this->assertSame( 0, $report['missing_files'] );
		$this->assertSame( 1, $report['link_cards'] );
		$this->assertSame( 7, $report['requests'] );
		$this->assertSame( array( 'en' => 5 ), $report['languages'] );
		$this->assertSame( '2024-01-01T10:00:00Z', $report['first'] );
		$this->assertSame( '2024-01-10T10:00:00Z', $report['last'] );
		foreach ( array( 'source', 'total', 'by_kind', 'duplicates', 'self_threads', 'pictures', 'link_cards', 'notes', 'languages', 'first', 'last', 'skipped_early', 'blob_count', 'originals_count', 'missing_files', 'private', 'direct', 'requests' ) as $key ) {
			$this->assertArrayHasKey( $key, $report );
		}
		$this->assertSame( array(), $this->requests, 'A dry run asks nothing.' );
	}

	public function test_direct_messages_are_left_out_unless_asked_for(): void {
		$id    = $this->job( Mastodon_Runner::prepare( $this->archive(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$queue = Job::read( $id, 'queue' );
		$ids   = array_map( static fn( array $e ): string => $e['item']['remote_post_id'], $queue['items'] );
		$this->assertNotContains( self::ME . '/statuses/3', $ids );

		$with   = $this->job( Mastodon_Runner::prepare( $this->archive(), $this->my_account(), false, array( 'include_direct' => true ) ) );
		$report = Mastodon_Runner::dry_run( $with );
		$this->assertSame( 0, $report['direct'] );
		$this->assertSame(
			array(
				Mastodon_Mapper::AUDIENCE_FOLLOWERS => 1,
				Mastodon_Mapper::AUDIENCE_DIRECT    => 1,
			),
			$report['private']
		);
	}

	public function test_boosts_can_be_left_out(): void {
		$id     = $this->job( Mastodon_Runner::prepare( $this->archive(), $this->my_account(), false, array( 'reposts' => false ) ) );
		$report = Mastodon_Runner::dry_run( $id );
		$this->assertArrayNotHasKey( 'repost', $report['by_kind'] );
		$this->assertSame( 2, $report['skipped_early'], 'The post without a date, and one line for the 3 boosts left out.' );
	}

	public function test_run_imports_with_originals_pictures_and_privacy(): void {
		$account = $this->my_account();
		$id      = $this->job( Mastodon_Runner::prepare( $this->archive(), $account, false, array( 'link_cards' => false ) ) );
		$summary = Mastodon_Runner::run( $id, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 7, $summary['cursor'] );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['failed'], (string) wp_json_encode( $summary['problems'] ) );
		$this->assertSame( 1, $summary['stats']['private'] );
		$this->assertSame( 1, $summary['stats']['pictures'] );
		$this->assertSame( 1, $summary['stats']['direct'] );

		// The post with its picture, from the archive, marked as an import copy, with the author's alt text.
		$first = Wall::find( 'fediverse', self::ME . '/statuses/1' );
		$this->assertGreaterThan( 0, $first );
		$this->assertSame( 'publish', get_post_status( $first ) );
		$media = json_decode( (string) get_post_meta( $first, Entry::META_MEDIA_IDS, true ), true );
		$this->assertCount( 1, $media );
		$this->assertSame( 'import', get_post_meta( $media[0], Entry::META_COPIED, true ) );
		$this->assertSame( 'A red dot', get_post_meta( $media[0], '_wp_attachment_image_alt', true ) );
		$this->assertSame( $first, wp_get_post_parent_id( $media[0] ), 'Attached to its post: it follows the post\'s visibility.' );

		// Followers only: private, with the reason.
		$followers = Wall::find( 'fediverse', self::ME . '/statuses/2' );
		$this->assertSame( 'private', get_post_status( $followers ) );
		$this->assertSame( Mastodon_Mapper::AUDIENCE_FOLLOWERS, get_post_meta( $followers, Wall::meta_key( 'audience' ), true ) );

		// The direct message is not there.
		$this->assertSame( 0, Wall::find( 'fediverse', self::ME . '/statuses/3' ) );

		// Its own thread.
		$this->assertSame( $first, wp_get_post_parent_id( Wall::find( 'fediverse', self::ME . '/statuses/4' ) ) );

		// A reply to a friend, with the copy from the friend's server.
		$reply  = Wall::find( 'fediverse', self::ME . '/statuses/5' );
		$quoted = Wall::quoted( $reply );
		$this->assertSame( 'friend@other.example', $quoted['author_handle'] );
		$this->assertSame( 'https://other.example/@friend/500', get_post_meta( $reply, Wall::meta_key( 'reference_url' ), true ) );

		// A boost read as ActivityPub with its author, and a boost of a post that is gone.
		$boost = Wall::quoted( Wall::find( 'fediverse', self::ME . '/statuses/6/activity' ) );
		$this->assertSame( 'alice@far.example', $boost['author_handle'] );
		$this->assertSame( 'Alice Example', $boost['author_name'] );
		$gone = Wall::quoted( Wall::find( 'fediverse', self::ME . '/statuses/7/activity' ) );
		$this->assertTrue( $gone['unavailable'] ?? false );

		// The video was noted; the post is there without it.
		$refs = array_column( $summary['notes'], 'ref' );
		$this->assertContains( self::ME . '/statuses/10', $refs );
		$this->assertContains( self::ME . '/statuses/7/activity', $refs );

		// Each original asked once, only of its own server.
		$this->assertSame( 1, $this->requests_to( 'other.example' ) );
		$this->assertSame( 2, $this->requests_to( 'far.example' ) );
		$this->assertSame( 1, $this->requests_to( 'gone.example' ) );
		$this->assertCount( 4, $this->requests );
	}

	public function test_a_second_run_finds_duplicates(): void {
		$account = $this->my_account();
		$first   = $this->job( Mastodon_Runner::prepare( $this->archive(), $account, false, array( 'link_cards' => false ) ) );
		Mastodon_Runner::run( $first, 60 );
		$asked = count( $this->requests );

		$second = $this->job( Mastodon_Runner::prepare( $this->archive(), $account, false, array( 'link_cards' => false ) ) );
		$report = Mastodon_Runner::dry_run( $second );
		$this->assertSame( 7, $report['duplicates'] );

		$summary = Mastodon_Runner::run( $second, 60 );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 0, $summary['stats']['imported'] );
		$this->assertSame( 7, $summary['stats']['duplicate'] );
		$this->assertCount( $asked, $this->requests, 'Nothing is asked again.' );
	}

	public function test_a_server_asking_to_slow_down_pauses_the_job(): void {
		$this->http['https://other.example/api/v1/statuses/500'] = array( 429, '', array( 'retry-after' => '120' ) );
		$id      = $this->job( Mastodon_Runner::prepare( $this->archive(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$summary = Mastodon_Runner::run( $id, 60 );
		$this->assertSame( 'paused', $summary['status'] );
		$this->assertGreaterThan( time(), $summary['paused_until'] );
		$this->assertSame( 3, $summary['cursor'], 'The cursor stays on the reply whose original could not be asked (the fourth post).' );
	}

	public function test_an_outbox_too_large_for_this_request_points_to_wp_cli(): void {
		$result = Mastodon_Mapper::open( $this->archive(), 1000 );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_too_big', $result->get_error_code() );
		$this->assertStringContainsString( 'WP-CLI', $result->get_error_message() );

		$zip_path          = wp_tempnam( 'mastodon-archive' );
		$this->temporary[] = $zip_path;
		$zip               = new ZipArchive();
		$this->assertTrue( $zip->open( $zip_path, ZipArchive::OVERWRITE ) );
		$zip->addFile( $this->archive() . '/outbox.json', 'outbox.json' );
		$zip->addFile( $this->archive() . '/actor.json', 'actor.json' );
		$zip->close();
		$this->assertSame( 'flaghoist_log_import_too_big', Mastodon_Mapper::open( $zip_path, 1000 )->get_error_code(), 'Refused by its declared size, before reading.' );
		$this->assertIsArray( Mastodon_Mapper::open( $zip_path ) );
		$this->assertGreaterThan( 0, Mastodon_Mapper::read_limit() );
	}

	public function test_a_zip_without_a_top_folder_finds_its_pictures_by_name(): void {
		$zip_path          = wp_tempnam( 'mastodon-archive' );
		$this->temporary[] = $zip_path;
		$zip               = new ZipArchive();
		$this->assertTrue( $zip->open( $zip_path, ZipArchive::OVERWRITE ) );
		foreach ( array( 'outbox.json', 'actor.json', 'media_attachments/files/111/original/red-dot.png' ) as $file ) {
			$zip->addFile( $this->archive() . '/' . $file, $file );
		}
		$zip->close();
		$archive = Mastodon_Mapper::open( $zip_path );
		$this->assertIsArray( $archive );
		$this->assertSame( '', $archive['prefix'] );
		$this->assertSame( file_get_contents( $this->fixture( 'red-dot.png' ) ), Mastodon_Mapper::media_bytes( $archive, '/media_attachments/files/111/original/red-dot.png' ) );
		$this->assertNull( Mastodon_Mapper::media_bytes( $archive, 'media_attachments/files/111/original/missing.png' ) );
	}

	public function test_a_server_that_does_not_answer_is_asked_once_per_job(): void {
		$this->http['https://dead.example/*'] = array( 503, '' );
		$dir                                  = $this->make_archive( array( $this->boost( 1, 'https://dead.example/notes/1' ), $this->boost( 2, 'https://dead.example/notes/2' ), $this->boost( 3, 'https://dead.example/users/x/statuses/3' ) ) );
		$id                                   = $this->job( Mastodon_Runner::prepare( $dir, $this->my_account() ) );
		$summary                              = Mastodon_Runner::run( $id, 60 );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 3, $summary['stats']['imported'] );
		$this->assertSame( 1, $this->requests_to( 'dead.example' ), 'Remembered as down after the first try.' );
		$this->assertArrayHasKey( 'dead.example', Job::read( $id, 'cache' )['down'] );
		foreach ( array( 1, 2, 3 ) as $n ) {
			$this->assertTrue( Wall::quoted( Wall::find( 'fediverse', self::ME . '/statuses/' . ( 100 + $n ) . '/activity' ) )['unavailable'] ?? false );
		}
	}

	public function test_a_step_stops_near_its_budget(): void {
		$this->http['https://slow.example/*'] = array( 200, (string) file_get_contents( $this->fixture( 'mastodon/note-abc.json' ) ) );
		add_filter( 'pre_http_request', array( $this, 'slow_answer' ), 11, 3 );
		$dir = $this->make_archive( array( $this->boost( 1, 'https://slow.example/notes/1' ), $this->boost( 2, 'https://slow.example/notes/2' ) ) );
		$id  = $this->job( Mastodon_Runner::prepare( $dir, $this->my_account() ) );

		$summary = Mastodon_Runner::run( $id, 1 );
		$this->assertSame( 'running', $summary['status'] );
		$this->assertSame( 1, $summary['cursor'], 'One slow lookup used the step: the next post waits for the next step.' );

		$summary = Mastodon_Runner::run( $id, 1 );
		$this->assertSame( 2, $summary['cursor'] );
		$this->assertSame( 'done', $summary['status'] );
	}

	public function test_an_author_that_cannot_be_read_now_is_not_remembered(): void {
		$this->http['https://far.example/actors/alice'] = array( 429, '', array( 'retry-after' => '30' ) );
		$id      = $this->job( Mastodon_Runner::prepare( $this->archive(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$summary = Mastodon_Runner::run( $id, 60 );
		$this->assertSame( 'paused', $summary['status'] );
		$this->assertSame( 4, $summary['cursor'], 'The cursor stays on the boost of far.example.' );
		$cache = Job::read( $id, 'cache' );
		$this->assertArrayNotHasKey( 'https://far.example/actors/alice', $cache['actors'] );
		$this->assertArrayNotHasKey( 'https://far.example/notes/abc', $cache['originals'] );
		$this->assertArrayNotHasKey( 'far.example', $cache['down'] );
	}

	public function test_each_picture_is_in_the_state_before_its_post_is_saved(): void {
		$id   = $this->job( Mastodon_Runner::prepare( $this->archive(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$seen = array();
		$spy  = static function ( $post_id, $item ) use ( $id, &$seen ): void {
			if ( ! empty( $item['media_ids'] ) ) {
				$seen[] = array_diff( $item['media_ids'], (array) Job::read( $id, 'state' )['attachments'] );
			}
		};
		add_action( 'flaghoist_log_archived_post_inserted', $spy, 10, 2 );
		Mastodon_Runner::run( $id, 60 );
		remove_action( 'flaghoist_log_archived_post_inserted', $spy, 10 );
		$this->assertSame( array( array() ), $seen, 'The picture was written to state.json before the post was inserted.' );
	}

	public function test_a_run_with_nothing_new_leaves_the_cache_file_alone(): void {
		$account = $this->my_account();
		Mastodon_Runner::run( $this->job( Mastodon_Runner::prepare( $this->archive(), $account, false, array( 'link_cards' => false ) ) ), 60 );

		$second = $this->job( Mastodon_Runner::prepare( $this->archive(), $account, false, array( 'link_cards' => false ) ) );
		$cache  = Job::dir( $second ) . '/cache.json';
		$old    = time() - 1000;
		touch( $cache, $old );
		clearstatcache();
		Mastodon_Runner::run( $second, 60 );
		clearstatcache();
		$this->assertSame( $old, filemtime( $cache ), 'Only duplicates: the cache did not change, so it is not written.' );
	}
}
