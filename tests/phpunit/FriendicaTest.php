<?php
/**
 * Friendica (account backup): the account line never decoded, the own items and what they refer to read from the file,
 * Friendica's HTML and BBCode, private items private, a dry run, a run, a second run.
 *
 * The backup (fixtures/friendica/example.backup) is invented: me@friends.example, with a post (hashtag, shortened link,
 * picture), a friend's post, a private comment on it, a comment in its own thread, a like, two boosts (one of a post
 * missing from the file and gone from its server) and a deleted post. Its first line holds a made-up password hash and
 * e-mail address, which must never reach anything the importer keeps.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log\Entry;
use Flaghoist\Log_Import\Friendica_Mapper;
use Flaghoist\Log_Import\Friendica_Runner;
use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Wall;

/**
 * Friendica source.
 */
class FriendicaTest extends Import_TestCase {

	private const BASE = 'https://friends.example';

	public function set_up(): void {
		parent::set_up();
		$this->http = array(
			'https://friends.example/photo/a.png' => array( 200, (string) file_get_contents( $this->fixture( 'red-dot.png' ) ), array( 'content-type' => 'image/png' ) ),
		);
		// Pictures are copied as a streamed download: write the answer where the request asked for it.
		add_filter( 'pre_http_request', array( $this, 'stream_to_file' ), 11, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stream_to_file' ), 11 );
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Writes a short-circuited answer to the file a streamed request names.
	 *
	 * @param mixed                $pre  The answer so far.
	 * @param array<string, mixed> $args Arguments.
	 * @return mixed
	 */
	public function stream_to_file( $pre, $args ) {
		if ( is_array( $pre ) && ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $pre['body'] );
			$pre['filename'] = $args['filename'];
			$pre['body']     = '';
		}
		return $pre;
	}

	private function backup(): string {
		return $this->fixture( 'friendica/example.backup' );
	}

	private function my_account(): int {
		return $this->account( 'fediverse', 'fediverse', 'me@friends.example' );
	}

	public function test_header_reads_the_server_only(): void {
		$first  = (string) strtok( (string) file_get_contents( $this->backup() ), "\n" );
		$header = Friendica_Mapper::header( $first );
		$this->assertSame(
			array(
				'baseurl' => self::BASE,
				'version' => '2026.01',
			),
			$header
		);
		$this->assertNull( Friendica_Mapper::header( '{"item":[]}' ) );
	}

	public function test_the_account_line_never_reaches_the_job(): void {
		$id    = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account() ) );
		$files = '';
		foreach ( array( 'state', 'queue', 'cache' ) as $name ) {
			$files .= (string) wp_json_encode( Job::read( $id, $name ) );
		}
		$this->assertStringNotContainsString( 'EXAMPLEHASHNEVERDECODED', $files );
		$this->assertStringNotContainsString( 'private-address@mail.example', $files );

		$read = Friendica_Mapper::read( $this->backup(), self::BASE . '/profile/me' );
		$this->assertIsArray( $read );
		$this->assertStringNotContainsString( 'EXAMPLEHASHNEVERDECODED', (string) wp_json_encode( $read ) );
	}

	public function test_read_keeps_own_items_and_what_they_refer_to(): void {
		$read = Friendica_Mapper::read( $this->backup(), self::BASE . '/profile/me' );
		$this->assertIsArray( $read );
		$this->assertSame( 13, $read['items'] );
		$this->assertSame( 1, $read['likes'] );
		$this->assertSame( array( self::BASE . '/objects/d1' ), $read['deleted'] );
		$this->assertCount( 8, $read['own'] );
		$this->assertArrayHasKey( 'https://other.example/objects/o1', $read['parents'] );
		$this->assertArrayHasKey( self::BASE . '/objects/p1', $read['parents'] );
		$this->assertArrayNotHasKey( 'origin', $read['own'][0], 'Only the columns the importer uses are kept.' );
	}

	public function test_html_to_blocks_expands_shortened_links_and_plain_hashtags(): void {
		$blocks = Friendica_Mapper::html_to_blocks( '<p>Hello #<a href="https://friends.example/search?tag=fedi" class="tag" rel="tag">fedi</a> see <a href="https://news.example/2024/a-long-story">news.example/2024/…</a>, <a href="https://www.site.example/a/b/page/">site.example/…/page/</a> and <a href="https://news.example/other">a story</a></p>' );
		$this->assertStringContainsString( 'Hello #fedi', $blocks );
		$this->assertStringNotContainsString( 'search?tag=', $blocks );
		$this->assertStringContainsString( '>https://news.example/2024/a-long-story</a>', $blocks );
		$this->assertStringContainsString( '>https://www.site.example/a/b/page/</a>', $blocks );
		$this->assertStringContainsString( '>a story</a>', $blocks, 'A link with its own words keeps them.' );
	}

	public function test_bbcode_to_html(): void {
		$html = Friendica_Mapper::bbcode_to_html( "Hello #[url=https://friends.example/search?tag=fedi]fedi[/url] and [b]bold[/b] <i>not html</i>\n[url=https://news.example/x]a link[/url] [url]https://news.example/y[/url] [img]https://friends.example/photo/a.png[/img][attachment type='link' url='https://news.example/x']card[/attachment][/i][i]open" );
		$this->assertStringContainsString( 'Hello #fedi and <strong>bold</strong>', $html );
		$this->assertStringContainsString( '&lt;i&gt;not html&lt;/i&gt;<br>', $html );
		$this->assertStringContainsString( '<a href="https://news.example/x">a link</a>', $html );
		$this->assertStringContainsString( '<a href="https://news.example/y">https://news.example/y</a>', $html );
		$this->assertStringNotContainsString( 'photo/a.png', $html );
		$this->assertStringNotContainsString( 'card', $html );
		$this->assertStringEndsWith( '<em>open</em>', $html, 'A stray closing tag is dropped, an open one closed.' );
	}

	public function test_bbcode_helpers(): void {
		$body = '#[url=https://friends.example/search?tag=Fedi]Fedi[/url] #[url=https://friends.example/search?tag=fedi]fedi[/url] [url=https://news.example/z]z[/url] [img=https://friends.example/photo/b.png]Alt &amp; text[/img]';
		$this->assertSame( array( 'fedi' ), Friendica_Mapper::hashtags( $body ) );
		$this->assertSame( 'https://news.example/z', Friendica_Mapper::link_of( $body ) );
		$this->assertSame( 'https://news.example/card', Friendica_Mapper::link_of( "[attachment type='link' url='https://news.example/card']x[/attachment]" ) );
		$this->assertSame(
			array(
				array(
					'url' => 'https://friends.example/photo/b.png',
					'alt' => 'Alt & text',
				),
			),
			Friendica_Mapper::pictures( $body )
		);
		$this->assertSame( 'en', Friendica_Mapper::language_of( '{"fr":0.2,"en":0.7}' ) );
		$this->assertSame( '2024-02-01T08:00:00Z', Friendica_Mapper::date_of( '2024-02-01 08:00:00' ) );
		$this->assertSame( '', Friendica_Mapper::date_of( '0001-01-01 00:00:00' ) );
		$this->assertSame( 'friend@other.example', Friendica_Mapper::handle_of( 'https://other.example/profile/friend' ) );
	}

	public function test_prepare_needs_the_handle_on_the_backups_server(): void {
		$no_server = Friendica_Runner::prepare( $this->backup(), $this->account( 'fediverse', 'fediverse', 'me' ) );
		$this->assertWPError( $no_server );
		$this->assertSame( 'flaghoist_log_import_account', $no_server->get_error_code() );

		$elsewhere = Friendica_Runner::prepare( $this->backup(), $this->account( 'fediverse', 'fediverse', 'me@other.example' ) );
		$this->assertWPError( $elsewhere );
		$this->assertSame( 'flaghoist_log_import_account', $elsewhere->get_error_code() );

		$not_mine = Friendica_Runner::prepare( $this->backup(), $this->account( 'fediverse', 'fediverse', 'nobody@friends.example' ) );
		$this->assertWPError( $not_mine );
		$this->assertSame( 'flaghoist_log_import_empty', $not_mine->get_error_code() );
	}

	public function test_dry_run_counts_without_asking_anything(): void {
		$id     = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account() ) );
		$report = Friendica_Runner::dry_run( $id );
		$this->assertIsArray( $report );
		$this->assertSame( 'friendica', $report['source'] );
		$this->assertSame( 7, $report['total'] );
		$this->assertSame(
			array(
				'post'   => 1,
				'reply'  => 2,
				'thread' => 1,
				'repost' => 3,
			),
			$report['by_kind']
		);
		$this->assertSame( 1, $report['self_threads'] );
		$this->assertSame( 2, $report['in_file'] );
		$this->assertSame( 1, $report['originals_count'] );
		$this->assertSame( 2, $report['skipped_early'], 'The deleted post and the boost of its own post.' );
		$this->assertSame( array( Friendica_Mapper::AUDIENCE_SELECTED => 1 ), $report['private'] );
		$this->assertSame( 1, $report['pictures'] );
		$this->assertSame( 1, $report['blob_count'] );
		$this->assertSame( 1, $report['link_cards'] );
		$this->assertSame( 4, $report['requests'] );
		$this->assertSame( array( 'en' => 1 ), $report['languages'] );
		foreach ( array( 'source', 'total', 'by_kind', 'duplicates', 'self_threads', 'pictures', 'link_cards', 'notes', 'languages', 'first', 'last', 'skipped_early', 'blob_count', 'originals_count', 'missing_files', 'private', 'in_file', 'requests' ) as $key ) {
			$this->assertArrayHasKey( $key, $report );
		}
		$this->assertSame( array(), $this->requests, 'A dry run asks nothing.' );
	}

	public function test_run_imports_private_items_private(): void {
		$id      = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$summary = Friendica_Runner::run( $id, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['failed'], (string) wp_json_encode( $summary['problems'] ) );
		$this->assertSame( 1, $summary['stats']['private'] );
		$this->assertSame( 1, $summary['stats']['likes'] );
		$this->assertSame( 1, $summary['stats']['pictures'] );

		// The post: Friendica's HTML cleaned, its picture copied from the web and marked.
		$post = Wall::find( 'fediverse', self::BASE . '/objects/p1' );
		$this->assertSame( 'publish', get_post_status( $post ) );
		$this->assertStringContainsString( 'https://news.example/2024/a-long-story</a>', (string) get_post_field( 'post_content', $post ) );
		$media = json_decode( (string) get_post_meta( $post, Entry::META_MEDIA_IDS, true ), true );
		$this->assertCount( 1, $media );
		$this->assertSame( 'import', get_post_meta( $media[0], Entry::META_COPIED, true ) );

		// The private comment: private, with the reason, and the friend's post copied from the file.
		$comment = Wall::find( 'fediverse', self::BASE . '/objects/c1' );
		$this->assertSame( 'private', get_post_status( $comment ) );
		$this->assertSame( Friendica_Mapper::AUDIENCE_SELECTED, get_post_meta( $comment, Wall::meta_key( 'audience' ), true ) );
		$this->assertSame( 'friend@other.example', Wall::quoted( $comment )['author_handle'] );

		// Its own thread.
		$this->assertSame( $post, wp_get_post_parent_id( Wall::find( 'fediverse', self::BASE . '/objects/c2' ) ) );

		// Boosts: one from the file, one gone.
		$this->assertSame( 'Friend Example', Wall::quoted( Wall::find( 'fediverse', self::BASE . '/objects/b1' ) )['author_name'] );
		$this->assertTrue( Wall::quoted( Wall::find( 'fediverse', self::BASE . '/objects/b2' ) )['unavailable'] ?? false );

		// Likes and the deleted post are not entries.
		$this->assertSame( 0, Wall::find( 'fediverse', self::BASE . '/objects/l1' ) );
		$this->assertSame( 0, Wall::find( 'fediverse', self::BASE . '/objects/d1' ) );

		// Only the missing original and the picture were asked for.
		$this->assertEqualSets( array( 'https://gone.example/objects/x', 'https://friends.example/photo/a.png' ), array_column( $this->requests, 'url' ) );
	}

	public function test_a_second_run_finds_duplicates(): void {
		$account = $this->my_account();
		$first   = $this->job( Friendica_Runner::prepare( $this->backup(), $account, false, array( 'link_cards' => false ) ) );
		Friendica_Runner::run( $first, 60 );
		$asked = count( $this->requests );

		$second  = $this->job( Friendica_Runner::prepare( $this->backup(), $account, false, array( 'link_cards' => false ) ) );
		$summary = Friendica_Runner::run( $second, 60 );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 0, $summary['stats']['imported'] );
		$this->assertSame( 7, $summary['stats']['duplicate'] );
		$this->assertCount( $asked, $this->requests, 'Nothing is asked again.' );
	}

	public function test_a_run_with_nothing_new_leaves_the_cache_file_alone(): void {
		$account = $this->my_account();
		Friendica_Runner::run( $this->job( Friendica_Runner::prepare( $this->backup(), $account, false, array( 'link_cards' => false ) ) ), 60 );

		$second = $this->job( Friendica_Runner::prepare( $this->backup(), $account, false, array( 'link_cards' => false ) ) );
		$cache  = Job::dir( $second ) . '/cache.json';
		$old    = time() - 1000;
		touch( $cache, $old );
		clearstatcache();
		Friendica_Runner::run( $second, 60 );
		clearstatcache();
		$this->assertSame( $old, filemtime( $cache ), 'Only duplicates: the cache did not change, so it is not written.' );
	}

	public function test_boosts_can_be_left_out(): void {
		$id     = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account(), false, array( 'reposts' => false ) ) );
		$report = Friendica_Runner::dry_run( $id );
		$this->assertSame( 4, $report['total'] );
		$this->assertArrayNotHasKey( 'repost', $report['by_kind'] );
	}

	public function test_deleted_or_private_originals_are_never_copied(): void {
		$read = Friendica_Mapper::read( $this->backup(), self::BASE . '/profile/me' );
		$this->assertIsArray( $read );
		$this->assertArrayNotHasKey( 'body', $read['parents']['https://other.example/objects/o2'], 'A deleted original keeps no words.' );
		$this->assertArrayNotHasKey( 'body', $read['parents']['https://other.example/objects/o3'], 'A private original keeps no words.' );

		$id    = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$queue = (string) wp_json_encode( Job::read( $id, 'queue' ) );
		$this->assertStringNotContainsString( 'Words the friend removed', $queue );
		$this->assertStringNotContainsString( 'Friends-only words', $queue );
		$report = Friendica_Runner::dry_run( $id );
		$this->assertSame( 2, $report['in_file'], 'The withheld ones are not counted as copies from the file.' );

		Friendica_Runner::run( $id, 60 );
		foreach ( array(
			'c3' => 'Words the friend removed',
			'b3' => 'Friends-only words',
		) as $own => $words ) {
			$post   = Wall::find( 'fediverse', self::BASE . '/objects/' . $own );
			$quoted = Wall::quoted( $post );
			$this->assertGreaterThan( 0, $post );
			$this->assertTrue( $quoted['unavailable'] ?? false );
			$this->assertStringNotContainsString( $words, (string) wp_json_encode( $quoted ) . get_post_field( 'post_content', $post ) );
		}
		$this->assertNotContains( 'https://other.example/objects/o2', array_column( $this->requests, 'url' ), 'Nothing is looked up for them.' );
	}

	public function test_a_boost_of_its_own_post_is_left_out(): void {
		$id    = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account() ) );
		$state = Job::read( $id, 'state' );
		$this->assertContains( self::BASE . '/objects/b4', array_column( $state['problems'], 'ref' ) );
		Friendica_Runner::run( $id, 60 );
		$this->assertSame( 0, Wall::find( 'fediverse', self::BASE . '/objects/b4' ) );
	}

	public function test_slow_down_pauses_and_is_never_taken_for_gone(): void {
		$this->http['https://gone.example/objects/x'] = array( 429, '', array( 'retry-after' => '30' ) );
		$id      = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$summary = Friendica_Runner::run( $id, 60 );
		$this->assertSame( 'paused', $summary['status'] );
		$this->assertSame( 4, $summary['cursor'], 'The cursor stays on the boost whose original could not be asked.' );
		$this->assertSame( 0, Wall::find( 'fediverse', self::BASE . '/objects/b2' ) );
		$this->assertArrayNotHasKey( 'https://gone.example/objects/x', Job::read( $id, 'cache' )['originals'] );

		// Later the server answers: gone.
		unset( $this->http['https://gone.example/objects/x'] );
		$state                 = Job::read( $id, 'state' );
		$state['paused_until'] = time() - 1;
		Job::write( $id, 'state', $state );
		$summary = Friendica_Runner::run( $id, 60 );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertTrue( Wall::quoted( Wall::find( 'fediverse', self::BASE . '/objects/b2' ) )['unavailable'] ?? false );
	}

	public function test_a_server_that_does_not_answer_is_noted_as_unreachable(): void {
		$this->http['https://gone.example/objects/x'] = array( 503, '' );
		$id      = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$summary = Friendica_Runner::run( $id, 60 );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertArrayHasKey( 'gone.example', Job::read( $id, 'cache' )['down'] );
		$this->assertTrue( Wall::quoted( Wall::find( 'fediverse', self::BASE . '/objects/b2' ) )['unavailable'] ?? false );
	}

	public function test_each_picture_is_in_the_state_before_its_post_is_saved(): void {
		$id   = $this->job( Friendica_Runner::prepare( $this->backup(), $this->my_account(), false, array( 'link_cards' => false ) ) );
		$seen = array();
		$spy  = static function ( $post_id, $item ) use ( $id, &$seen ): void {
			if ( ! empty( $item['media_ids'] ) ) {
				$seen[] = array_diff( $item['media_ids'], (array) Job::read( $id, 'state' )['attachments'] );
			}
		};
		add_action( 'flaghoist_log_archived_post_inserted', $spy, 10, 2 );
		Friendica_Runner::run( $id, 60 );
		remove_action( 'flaghoist_log_archived_post_inserted', $spy, 10 );
		$this->assertSame( array( array() ), $seen, 'The picture was written to state.json before the post was inserted.' );
	}
}
