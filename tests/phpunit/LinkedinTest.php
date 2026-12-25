<?php
/**
 * LinkedIn: the export's CSV quirks, the mapping (posts, private posts, reshares, comments, reactions, instant
 * reposts, the quick export), the public page reader (answered by the test's HTTP, paced, stopped after 5 refusals in
 * a row, short links), a dry run, a run that inserts entries, and a second run that finds them all.
 *
 * The reader waits 1.5 seconds between two requests to LinkedIn, so the tests that make several take a few seconds.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log\Entry;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Linkedin_Mapper;
use Flaghoist\Log_Import\Linkedin_Reader;
use Flaghoist\Log_Import\Linkedin_Runner;
use Flaghoist\Log_Import\Wall;

/**
 * LinkedIn import.
 */
class LinkedinTest extends Import_TestCase {

	/** The fixture's own post page. */
	private const OWN = 'https://www.linkedin.com/feed/update/urn%3Ali%3Ashare%3A7000000000000000001';

	/** The fixture's reshared original. */
	private const ORIGINAL = 'https://www.linkedin.com/posts/someone-example_activity-7000000000000000099-abcd';

	/** The fixture's own post picture. */
	private const PICTURE = 'https://media.licdn.example/dms/image/feedshare-shrink_800/pic.png';

	/**
	 * Exports built during the test.
	 *
	 * @var list<string>
	 */
	private array $zips = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'stream' ), 11, 3 );
	}

	/**
	 * A 1×1 PNG.
	 *
	 * @return string
	 */
	private function png(): string {
		return (string) file_get_contents( $this->fixture( 'linkedin/square.png' ) );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stream' ), 11 );
		foreach ( $this->zips as $zip ) {
			if ( is_file( $zip ) ) {
				unlink( $zip );
			}
		}
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Writes a streamed download to its file, as the real request would (pictures are copied that way).
	 *
	 * @param mixed                $response The answer from Import_TestCase::answer().
	 * @param array<string, mixed> $args     Arguments.
	 * @return mixed
	 */
	public function stream( $response, $args ) {
		if ( is_array( $response ) && ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $response['body'] );
			$response['filename'] = $args['filename'];
		}
		return $response;
	}

	/**
	 * Builds an export .zip as LinkedIn gives it (folders, member ids in the names).
	 *
	 * @param array<string, string> $files Name → content.
	 * @return string Path.
	 */
	private function export( array $files ): string {
		$path = get_temp_dir() . 'flaghoist-linkedin-' . wp_generate_password( 8, false ) . '.zip';
		$zip  = new ZipArchive();
		$this->assertTrue( $zip->open( $path, ZipArchive::CREATE ) );
		foreach ( $files as $name => $content ) {
			$zip->addFromString( 'Basic_LinkedInDataExport/' . $name, $content );
		}
		$zip->close();
		$this->zips[] = $path;
		return $path;
	}

	/**
	 * The full fixture export as a .zip.
	 *
	 * @return string Path.
	 */
	private function fixture_export(): string {
		$files = array();
		foreach ( array( 'Shares_123456.csv', 'Comments_123456.csv', 'Reactions_123456.csv', 'InstantReposts_123456.csv' ) as $name ) {
			$files[ $name ] = (string) file_get_contents( $this->fixture( 'linkedin/' . $name ) );
		}
		return $this->export( $files );
	}

	/**
	 * A small export for a run: a public post with a short link, a private post, a reshare, a comment.
	 *
	 * @return string Path.
	 */
	private function run_export(): string {
		$shares   = "Date,ShareLink,ShareCommentary,SharedUrl,MediaUrl,Visibility\n"
			. '2024-05-14 09:21:33,' . self::OWN . ",\"Line one\"\"\n\"\"Line two with https://lnkd.in/abc123\",,,MEMBER_NETWORK\n"
			. "2024-05-15 10:00:00,,\"Only for my connections\",,,CONNECTIONS\n"
			. '2024-05-16 11:00:00,,"Worth reading",' . self::ORIGINAL . ",,MEMBER_NETWORK\n";
		$comments = "Date,Link,Message\n2024-06-01 08:00:00,https://www.linkedin.com/feed/update/urn:li:activity:7000000000000000050,\"Thanks for this\"\n";
		return $this->export(
			array(
				'Shares_123456.csv'   => $shares,
				'Comments_123456.csv' => $comments,
			)
		);
	}

	/**
	 * The mapping context.
	 *
	 * @return array{network_key: string, account_id: int}
	 */
	private function ctx(): array {
		return array(
			'network_key' => 'linkedin',
			'account_id'  => 9,
		);
	}

	/**
	 * Answers the fixture's LinkedIn pages and picture.
	 *
	 * @return void
	 */
	private function answer_pages(): void {
		$this->http[ self::OWN ]              = array( 200, (string) file_get_contents( $this->fixture( 'linkedin/post-page.html' ) ) );
		$this->http[ self::ORIGINAL ]         = array( 200, (string) file_get_contents( $this->fixture( 'linkedin/original-page.html' ) ) );
		$this->http['https://lnkd.in/abc123'] = array( 301, '', array( 'location' => 'https://example.org/expanded' ) );
		$this->http['https://www.linkedin.com/feed/update/urn:li:activity:7000000000000000050'] = array( 200, '<!doctype html><title>Sign in</title><p>Sign in to see this post.</p>' );
		$this->http[ self::PICTURE ] = array( 200, $this->png(), array( 'content-type' => 'image/png' ) );
	}

	/**
	 * Requests made to LinkedIn so far.
	 *
	 * @return int
	 */
	private function linkedin_requests(): int {
		return count( array_filter( array_column( $this->requests, 'url' ), static fn( string $url ): bool => str_contains( $url, 'linkedin.com' ) || str_contains( $url, 'lnkd.in' ) ) );
	}

	public function test_reads_the_csv_quirks(): void {
		$this->assertSame( 'shares.csv', Linkedin_Mapper::file_key( 'Basic_LinkedInDataExport/Shares_123456.csv' ) );
		$this->assertSame( 'rich_media.csv', Linkedin_Mapper::file_key( 'Rich_Media.csv' ) );

		$comments = Linkedin_Mapper::csv_rows( (string) file_get_contents( $this->fixture( 'linkedin/Comments_123456.csv' ) ), true );
		$this->assertCount( 2, $comments );
		$this->assertSame( 'He said "hello" to me, twice', $comments[0]['message'], 'A backslash-escaped quote is a quote.' );

		$shares = Linkedin_Mapper::csv_rows( (string) file_get_contents( $this->fixture( 'linkedin/Shares_123456.csv' ) ) );
		$this->assertSame( array( 'date', 'sharelink', 'sharecommentary', 'sharedurl', 'mediaurl', 'visibility' ), array_keys( $shares[0] ), 'The byte order mark is not part of the first name.' );

		$this->assertSame( '2024-05-14T09:21:33Z', Linkedin_Mapper::parse_utc( '2024-05-14 09:21:33' ) );
		$this->assertSame( '2024-05-18T00:00:00Z', Linkedin_Mapper::parse_utc( '2024-05-18' ) );
		$this->assertSame( '', Linkedin_Mapper::parse_utc( '2024-02-31 10:00:00' ) );
		$this->assertSame( '2026-02-16T11:01:00Z', Linkedin_Mapper::parse_rich_media_date( 'You uploaded a feed photo on February 16, 2026 at 11:01 AM (GMT)' ) );

		$this->assertSame( 'urn:li:share:7000000000000000001', Linkedin_Mapper::remote_id( self::OWN, 'x' ) );
		$this->assertSame( 'urn:li:activity:7000000000000000099', Linkedin_Mapper::remote_id( self::ORIGINAL, 'x' ) );
		$this->assertSame( 'linkedin:' . sha1( 'seed' ), Linkedin_Mapper::remote_id( 'https://example.org/', 'seed' ) );
	}

	public function test_a_post_ending_in_a_backslash_keeps_to_its_own_row(): void {
		$csv  = "Date,ShareLink,ShareCommentary,SharedUrl,MediaUrl,Visibility\n"
			. "2024-05-14 09:21:33,,\"My files are in C:\\\",,,CONNECTIONS\n"
			. "2024-05-15 09:21:33,,\"A public post\",,,MEMBER_NETWORK\n";
		$rows = Linkedin_Mapper::csv_rows( $csv );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'My files are in C:\\', $rows[0]['sharecommentary'] );
		$this->assertSame( 'CONNECTIONS', $rows[0]['visibility'] );

		$mapped = Linkedin_Mapper::map_export( array( 'shares.csv' => $csv ), $this->ctx() );
		$this->assertCount( 2, $mapped['entries'] );
		$this->assertSame( 'private', $mapped['entries'][0]['item']['status'], 'The private post stays private.' );
		$this->assertSame( 'publish', $mapped['entries'][1]['item']['status'] );
		$this->assertSame( 'A public post', $mapped['entries'][1]['text'], 'The next post is not lost.' );
	}

	public function test_reads_only_the_files_it_maps_and_not_too_much(): void {
		$export = $this->export(
			array(
				'Shares_123456.csv'      => (string) file_get_contents( $this->fixture( 'linkedin/Shares_123456.csv' ) ),
				'messages.csv'           => "CONVERSATION ID,FROM,CONTENT\n1,Someone,A private message\n",
				'Connections_123456.csv' => "First Name,Last Name\nSome,One\n",
			)
		);
		$files  = Linkedin_Mapper::read_files( $export );
		$this->assertIsArray( $files );
		$this->assertSame( array( 'shares.csv' ), array_keys( $files ), 'Never the messages.' );

		$only = Linkedin_Mapper::read_files( $this->export( array( 'messages.csv' => "CONVERSATION ID,FROM,CONTENT\n" ) ) );
		$this->assertWPError( $only );
		$this->assertSame( 'flaghoist_log_import_not_linkedin', $only->get_error_code() );

		foreach ( array( $export, $this->fixture( 'linkedin/Shares_123456.csv' ) ) as $path ) {
			$big = Linkedin_Mapper::read_files( $path, 100 );
			$this->assertWPError( $big );
			$this->assertSame( 'flaghoist_log_import_too_big', $big->get_error_code() );
			$this->assertStringContainsString( 'wp flaghoist-log-import run', $big->get_error_message() );
		}
	}

	public function test_asks_only_pages_that_can_help(): void {
		$files = Linkedin_Mapper::read_files( $this->fixture_export() );
		$this->assertIsArray( $files );
		$by_ref = array_column( Linkedin_Mapper::map_export( $files, $this->ctx() )['entries'], null, 'ref' );
		$this->assertTrue( $by_ref['Shares.csv row 2']['own_page'] );
		$this->assertFalse( $by_ref['Shares.csv row 3']['own_page'], 'A private post\'s page cannot be read.' );

		$rows = array(
			array(
				'date'    => '2024-06-01 08:00:00',
				'link'    => 'https://example.org/forum/thread',
				'message' => 'Not on LinkedIn',
			),
		);
		$this->assertSame( '', Linkedin_Mapper::map_comments( $rows, $this->ctx() )['entries'][0]['fetch'], 'Only LinkedIn posts are asked.' );
		$this->assertSame(
			'',
			Linkedin_Mapper::map_instant_reposts(
				array(
					array(
						'date' => '2024-06-01 08:00:00',
						'link' => 'https://example.org/x',
					),
				),
				$this->ctx()
			)['entries'][0]['fetch']
		);
	}

	public function test_a_lone_csv_is_known_by_its_header(): void {
		$files = Linkedin_Mapper::read_files( $this->fixture( 'linkedin/Comments_123456.csv' ) );
		$this->assertIsArray( $files );
		$this->assertSame( array( 'comments.csv' ), array_keys( $files ) );
		$files = Linkedin_Mapper::read_files( $this->fixture( 'linkedin/Reactions_123456.csv' ) );
		$this->assertIsArray( $files );
		$this->assertSame( array( 'reactions.csv' ), array_keys( $files ) );
		$this->assertWPError( Linkedin_Mapper::read_files( $this->fixture( 'linkedin/missing.csv' ) ) );
	}

	public function test_maps_posts_reshares_comments_reactions_and_reposts(): void {
		$files = Linkedin_Mapper::read_files( $this->fixture_export() );
		$this->assertIsArray( $files );
		$mapped = Linkedin_Mapper::map_export( $files, $this->ctx() );
		$this->assertCount( 9, $mapped['entries'] );
		$this->assertSame( array( 'Shares.csv row 6', 'Shares.csv row 7', 'Comments.csv row 3' ), array_column( $mapped['problems'], 'ref' ) );
		$this->assertSame( array(), $mapped['notes'] );

		$by_ref = array_column( $mapped['entries'], null, 'ref' );

		$post = $by_ref['Shares.csv row 2'];
		$this->assertSame( 'post', $post['item']['kind'] );
		$this->assertSame( 9, $post['item']['account_id'] );
		$this->assertSame( 'urn:li:share:7000000000000000001', $post['item']['remote_post_id'] );
		$this->assertSame( "Line one\nLine two with https://lnkd.in/abc123", $post['text'], 'A line break is not a quote, break, quote.' );
		$this->assertTrue( $post['own_page'] );
		$this->assertSame( 'publish', $post['item']['status'] );

		$private = $by_ref['Shares.csv row 3']['item'];
		$this->assertSame( 'private', $private['status'] );
		$this->assertSame( 'LinkedIn visibility: CONNECTIONS', $private['audience'] );

		$reshare = $by_ref['Shares.csv row 4'];
		$this->assertSame( 'quote', $reshare['item']['kind'] );
		$this->assertSame( self::ORIGINAL, $reshare['item']['reference_url'] );
		$this->assertSame( 'original', $reshare['fetch'] );

		$link = $by_ref['Shares.csv row 5'];
		$this->assertSame( 'post', $link['item']['kind'] );
		$this->assertSame( 'https://example.org/page', $link['link_url'] );

		$comment = $by_ref['Comments.csv row 2'];
		$this->assertSame( 'reply', $comment['item']['kind'] );
		$this->assertStringStartsWith( 'linkedin-comment:', $comment['item']['remote_post_id'] );
		$this->assertSame( 'https://www.linkedin.com/feed/update/urn:li:activity:7000000000000000050', $comment['item']['reference_url'] );

		$praise = $by_ref['Reactions.csv row 2']['item'];
		$this->assertSame( 'reaction', $praise['kind'] );
		$this->assertSame( 'celebrate', $praise['reaction'] );
		$this->assertSame( 'linkedin-reaction:urn:li:activity:7000000000000000060', $praise['remote_post_id'] );

		$love = $by_ref['Reactions.csv row 3']['item'];
		$this->assertSame( 'love', $love['reaction'] );
		$this->assertSame( 'comment', $love['reaction_target'] );
		$this->assertSame( 'linkedin-reaction:urn:li:comment:(activity:7000000000000000060,7000000000000000061)', $love['remote_post_id'] );

		$unknown = $by_ref['Reactions.csv row 4'];
		$this->assertSame( 'like', $unknown['item']['reaction'] );
		$this->assertCount( 1, $unknown['notes'] );

		$repost = $by_ref['InstantReposts.csv row 2']['item'];
		$this->assertSame( 'repost', $repost['kind'] );
		$this->assertSame( 'linkedin-repost:urn:li:activity:7000000000000000070@2024-06-06T08:00:00Z', $repost['remote_post_id'] );

		$dates  = array_map( static fn( array $e ): string => $e['item']['published_gmt'], $mapped['entries'] );
		$sorted = $dates;
		sort( $sorted );
		$this->assertSame( $sorted, $dates, 'Oldest first.' );
	}

	public function test_maps_the_quick_export(): void {
		$files = Linkedin_Mapper::read_files( $this->fixture( 'linkedin/Rich_Media.csv' ) );
		$this->assertIsArray( $files );
		$mapped = Linkedin_Mapper::map_export( $files, $this->ctx() );
		$this->assertCount( 1, $mapped['entries'] );
		$this->assertSame( 1, $mapped['ignored'], 'A profile photo is not a post.' );
		$this->assertCount( 1, $mapped['problems'], 'A feed photo with no text cannot be placed.' );
		$this->assertCount( 1, $mapped['notes'] );
		$entry = $mapped['entries'][0];
		$this->assertSame( '2026-02-16T11:01:00Z', $entry['item']['published_gmt'] );
		$this->assertStringContainsString( 'My photo post', $entry['item']['content_html'] );
		$this->assertStringNotContainsString( 'post -', $entry['item']['content_html'] );
		$this->assertSame( array( 'https://media.licdn.example/dms/image/feedshare-1.png' ), $entry['media_urls'] );
	}

	public function test_refuses_an_account_on_another_network(): void {
		$account = $this->account( 'x', '', 'me_example' );
		$result  = Linkedin_Runner::prepare( $this->fixture_export(), $account );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_account', $result->get_error_code() );
	}

	public function test_dry_run_counts_pages_and_private_posts_without_asking_anything(): void {
		$account = $this->account( 'linkedin', 'linkedin', 'me-example' );
		$export  = $this->fixture_export();
		$id      = $this->job( Linkedin_Runner::prepare( $export, $account, true ) );
		$this->assertFileExists( $export, 'An uploaded export stays with the job until the job is deleted.' );
		$state = Job::read( $id, 'state' );
		$this->assertIsArray( $state );
		$this->assertTrue( $state['owns_file'] );

		$report = Linkedin_Runner::dry_run( $id );
		$this->assertIsArray( $report );
		$this->assertSame( 0, $this->linkedin_requests(), 'A dry run asks nothing.' );
		$this->assertSame( 'linkedin', $report['source'] );
		$this->assertSame( 9, $report['total'] );
		$this->assertSame( 0, $report['duplicates'] );
		$this->assertSame( 3, $report['skipped_early'] );
		$this->assertSame( 1, $report['private'] );
		$this->assertSame( 1, $report['link_cards'] );
		$this->assertSame( 3, $report['originals_count'] );
		$this->assertSame( 7, $report['linkedin_pages'], '3 own public pages, 3 originals, 1 short link.' );
		$this->assertSame( 8, $report['requests'] );
		$this->assertSame( 3, $report['by_kind']['post'] );
		$this->assertSame( 3, $report['by_kind']['reaction'] );
		$this->assertSame( 1, $report['by_kind']['quote'] );
		$this->assertSame( 1, $report['by_kind']['reply'] );
		$this->assertSame( 1, $report['by_kind']['repost'] );
		foreach ( array( 'self_threads', 'pictures', 'languages', 'first', 'last', 'blob_count', 'notes' ) as $key ) {
			$this->assertArrayHasKey( $key, $report );
		}
		$this->assertCount( 3, $report['notes'], 'The unknown reaction, the pages to read, the private post.' );

		$off    = $this->job( Linkedin_Runner::prepare( $export, $account, false, array( 'linkedin_pages' => false ) ) );
		$report = Linkedin_Runner::dry_run( $off );
		$this->assertIsArray( $report );
		$this->assertSame( 0, $report['linkedin_pages'] );
	}

	public function test_reader_is_paced_waits_on_refusals_and_stops_after_five_in_a_row(): void {
		$this->http['https://www.linkedin.com/feed/update/urn:li:activity:1*'] = array( 999, '' );
		$state = array( 'li_refusals' => 3 );
		$cache = array();

		$started = microtime( true );
		$later   = Linkedin_Reader::post( 'https://www.linkedin.com/feed/update/urn:li:activity:11', $cache, $state );
		$this->assertWPError( $later );
		$this->assertSame( Linkedin_Reader::LATER, $later->get_error_code(), 'A refusal pauses the job.' );
		$this->assertSame( 240, $later->get_error_data()['retry_after'], 'Longer at each refusal in a row.' );
		$this->assertSame( 4, $state['li_refusals'] );
		$this->assertArrayNotHasKey( 'li_stopped', $state );
		$stopped = Linkedin_Reader::post( 'https://www.linkedin.com/feed/update/urn:li:activity:12', $cache, $state );
		$this->assertGreaterThanOrEqual( Linkedin_Reader::DELAY - 0.05, microtime( true ) - $started, 'Two requests are spaced.' );
		$this->assertSame( Linkedin_Reader::STOPPED, $stopped->get_error_code() );
		$this->assertSame( 5, $state['li_refusals'] );
		$this->assertTrue( $state['li_stopped'] );
		$this->assertCount( 1, $state['notes'] );

		$asked   = count( $this->requests );
		$stopped = Linkedin_Reader::post( 'https://www.linkedin.com/feed/update/urn:li:activity:13', $cache, $state );
		$this->assertSame( Linkedin_Reader::STOPPED, $stopped->get_error_code() );
		$this->assertCount( $asked, $this->requests, 'Nothing more is asked.' );
		$short = Linkedin_Reader::expand( 'https://lnkd.in/zzz', $cache, $state );
		$this->assertWPError( $short );
		$this->assertCount( $asked, $this->requests );

		$this->assertArrayNotHasKey( 'li_posts', $cache, 'A refusal is never remembered as an answer.' );
		$this->assertArrayNotHasKey( 'li_short', $cache );
		$this->assertSame( 2, $state['requests'] );
	}

	public function test_reader_counts_a_rate_limit_and_resets_on_an_answer(): void {
		$this->http['https://www.linkedin.com/feed/update/urn:li:activity:21'] = array( 429, '', array( 'retry-after' => '30' ) );
		$this->http[ self::ORIGINAL ] = array( 200, (string) file_get_contents( $this->fixture( 'linkedin/original-page.html' ) ) );
		$state                        = array( 'li_refusals' => 2 );
		$cache                        = array();

		$later = Linkedin_Reader::post( 'https://www.linkedin.com/feed/update/urn:li:activity:21', $cache, $state );
		$this->assertSame( Linkedin_Reader::LATER, $later->get_error_code() );
		$this->assertSame( 30, $later->get_error_data()['retry_after'], 'As long as LinkedIn asked.' );
		$this->assertSame( 3, $state['li_refusals'] );
		$post = Linkedin_Reader::post( self::ORIGINAL, $cache, $state );
		$this->assertIsArray( $post );
		$this->assertSame( 0, $state['li_refusals'] );
		$this->assertSame( 'Someone Example', $post['author_name'] );
		$this->assertSame( 'The original post, with care.', $post['text'] );

		$asked = count( $this->requests );
		$this->assertSame( $post, Linkedin_Reader::post( self::ORIGINAL, $cache, $state ), 'From the job cache.' );
		$this->assertCount( $asked, $this->requests );
	}

	public function test_reader_keeps_not_public_with_its_code_and_never_keeps_own_pages(): void {
		$login                   = 'https://www.linkedin.com/feed/update/urn:li:activity:7000000000000000050';
		$this->http[ $login ]    = array( 200, '<!doctype html><title>Sign in</title><p>Sign in to see this post.</p>' );
		$this->http[ self::OWN ] = array( 200, (string) file_get_contents( $this->fixture( 'linkedin/post-page.html' ) ) );
		$state                   = array();
		$cache                   = array();

		$this->assertSame( Linkedin_Reader::NOT_PUBLIC, Linkedin_Reader::post( $login, $cache, $state )->get_error_code() );
		$asked = count( $this->requests );
		$this->assertSame( Linkedin_Reader::NOT_PUBLIC, Linkedin_Reader::post( $login, $cache, $state )->get_error_code(), 'The code is kept in the cache.' );
		$this->assertCount( $asked, $this->requests );

		$this->assertIsArray( Linkedin_Reader::post( self::OWN, $cache, $state, false ) );
		$this->assertArrayNotHasKey( 'url:' . self::OWN, $cache['li_posts'] );
	}

	public function test_reader_expands_short_links_by_redirect_or_page(): void {
		$this->http['https://lnkd.in/aaa'] = array( 301, '', array( 'location' => 'https://example.org/target' ) );
		$this->http['https://lnkd.in/bbb'] = array( 200, (string) file_get_contents( $this->fixture( 'linkedin/short-link-page.html' ) ) );
		$state                             = array();
		$cache                             = array();

		$this->assertSame(
			'See https://example.org/target and https://example.org/expanded.',
			Linkedin_Reader::expand_text( 'See https://lnkd.in/aaa and https://lnkd.in/bbb.', $cache, $state )
		);
		$asked = count( $this->requests );
		$this->assertSame( 'https://example.org/target', Linkedin_Reader::expand( 'https://lnkd.in/aaa', $cache, $state ) );
		$this->assertCount( $asked, $this->requests, 'From the job cache.' );
		$this->assertSame( 2, $state['requests'] );
		$this->assertNotContains( 'https://example.org/target', array_column( $this->requests, 'url' ), 'A redirect is not followed.' );
	}

	public function test_reader_short_links_keep_their_case_and_a_4xx_or_999_is_not_asked_again(): void {
		$this->http['https://lnkd.in/AbC']  = array( 301, '', array( 'location' => 'https://example.org/upper' ) );
		$this->http['https://lnkd.in/abc']  = array( 301, '', array( 'location' => 'https://example.org/lower' ) );
		$this->http['https://lnkd.in/gone'] = array( 404, '' );
		$this->http['https://lnkd.in/busy'] = array( 999, '' );
		$state                              = array();
		$cache                              = array();

		$this->assertSame( 'https://example.org/upper', Linkedin_Reader::expand( 'https://lnkd.in/AbC', $cache, $state ) );
		$this->assertSame( 'https://example.org/lower', Linkedin_Reader::expand( 'https://lnkd.in/abc', $cache, $state ) );

		$this->assertSame( '', Linkedin_Reader::expand( 'https://lnkd.in/gone', $cache, $state ) );
		$this->assertCount( 1, array_keys( array_column( $this->requests, 'url' ), 'https://lnkd.in/gone', true ), 'Asked once, not again another way.' );
		$this->assertSame( '', $cache['li_short']['https://lnkd.in/gone'] );

		$busy = Linkedin_Reader::expand( 'https://lnkd.in/busy', $cache, $state );
		$this->assertWPError( $busy );
		$this->assertSame( Linkedin_Reader::LATER, $busy->get_error_code() );
		$this->assertCount( 1, array_keys( array_column( $this->requests, 'url' ), 'https://lnkd.in/busy', true ) );
		$this->assertSame( 1, $state['li_refusals'] );
		$this->assertArrayNotHasKey( 'https://lnkd.in/busy', $cache['li_short'] );
	}

	public function test_a_refusal_pauses_the_job_on_its_entry_and_it_resumes(): void {
		$this->http[ self::OWN ] = array( 429, '', array( 'retry-after' => '120' ) );
		$account                 = $this->account( 'linkedin', 'linkedin', 'me-example' );
		$export                  = $this->export( array( 'Shares_123456.csv' => "Date,ShareLink,ShareCommentary,SharedUrl,MediaUrl,Visibility\n2024-05-14 09:21:33," . self::OWN . ",\"Hello\",,,MEMBER_NETWORK\n" ) );
		$id                      = $this->job( Linkedin_Runner::prepare( $export, $account, false, array( 'link_cards' => false ) ) );

		$summary = Linkedin_Runner::run( $id, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 'paused', $summary['status'] );
		$this->assertSame( 0, $summary['cursor'] );
		$this->assertSame( 0, $summary['stats']['imported'] );
		$this->assertGreaterThan( time() + 60, $summary['paused_until'] );
		$cache = Job::read( $id, 'cache' );
		$this->assertArrayNotHasKey( 'li_posts', (array) $cache, 'The refusal is not remembered.' );

		$asked = count( $this->requests );
		$this->assertSame( 'paused', Linkedin_Runner::run( $id, 60 )['status'], 'Still waiting.' );
		$this->assertCount( $asked, $this->requests );

		$state                 = Job::read( $id, 'state' );
		$state['paused_until'] = time() - 1;
		Job::write( $id, 'state', $state );
		$this->http[ self::OWN ]     = array( 200, (string) file_get_contents( $this->fixture( 'linkedin/post-page.html' ) ) );
		$this->http[ self::PICTURE ] = array( 200, $this->png(), array( 'content-type' => 'image/png' ) );
		$summary                     = Linkedin_Runner::run( $id, 60 );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 1, $summary['stats']['imported'] );
		$this->assertSame( 1, $summary['stats']['pictures'] );
	}

	public function test_reader_follows_a_repost_page_to_the_post_it_shared(): void {
		$repost                = 'https://www.linkedin.com/feed/update/urn:li:activity:7000000000000000070';
		$shared                = 'https://www.linkedin.com/feed/update/urn:li:activity:7000000000000000099';
		$this->http[ $repost ] = array( 200, (string) file_get_contents( $this->fixture( 'linkedin/repost-page.html' ) ) );
		$this->http[ $shared ] = array( 200, (string) file_get_contents( $this->fixture( 'linkedin/original-page.html' ) ) );
		$state                 = array();
		$cache                 = array();

		$post = Linkedin_Reader::post( $repost, $cache, $state );
		$this->assertIsArray( $post );
		$this->assertSame( $shared, $post['via'] );
		$this->assertSame( 'Someone Example', $post['author_name'] );
	}

	public function test_run_reads_pages_inserts_entries_and_a_second_run_finds_them(): void {
		$this->answer_pages();
		$account = $this->account( 'linkedin', 'linkedin', 'me-example' );
		$export  = $this->run_export();
		$id      = $this->job( Linkedin_Runner::prepare( $export, $account, true, array( 'link_cards' => false ) ) );

		$summary = Linkedin_Runner::run( $id, 120 );
		$this->assertIsArray( $summary );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 4, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['failed'] );
		$this->assertSame( 1, $summary['stats']['pictures'] );
		$this->assertFileExists( $export, 'The export stays until the job is deleted.' );

		// The own post: its picture from its page, its short link expanded.
		$post = Wall::find( 'linkedin', 'urn:li:share:7000000000000000001' );
		$this->assertGreaterThan( 0, $post );
		$content = (string) get_post_field( 'post_content', $post );
		$this->assertStringContainsString( 'href="https://example.org/expanded"', $content );
		$this->assertStringNotContainsString( 'lnkd.in', $content );
		$media = json_decode( (string) get_post_meta( $post, Entry::META_MEDIA_IDS, true ), true );
		$this->assertIsArray( $media );
		$this->assertCount( 1, $media );
		$this->assertSame( Wall::COPIED, get_post_meta( $media[0], Entry::META_COPIED, true ) );
		$this->assertSame( 'A small square', get_post_meta( $media[0], '_wp_attachment_image_alt', true ) );

		// The private post stays private, with its reason (no address in the export: known by a hash).
		$private = Wall::find( 'linkedin', 'linkedin:' . sha1( '2024-05-15T10:00:00Z|Only for my connections|' ) );
		$this->assertGreaterThan( 0, $private );
		$this->assertSame( 'private', get_post_status( $private ) );
		$this->assertSame( 'LinkedIn visibility: CONNECTIONS', get_post_meta( $private, Wall::meta_key( 'audience' ), true ) );

		// The reshare: a copy of the original from its page.
		$quote = Wall::find( 'linkedin', 'linkedin:' . sha1( '2024-05-16T11:00:00Z|Worth reading|' . self::ORIGINAL ) );
		$this->assertGreaterThan( 0, $quote );
		$this->assertSame( 'quote', Taxonomies::get_kind( $quote ) );
		$this->assertSame( self::ORIGINAL, get_post_meta( $quote, Wall::meta_key( 'reference_url' ), true ) );
		$this->assertSame( 'Someone Example', Wall::quoted( $quote )['author_name'] );

		// The comment answers a post LinkedIn does not show without logging in: private, for review.
		$comment = Wall::find( 'linkedin', 'linkedin-comment:' . sha1( '2024-06-01T08:00:00Z|https://www.linkedin.com/feed/update/urn:li:activity:7000000000000000050|Thanks for this' ) );
		$this->assertGreaterThan( 0, $comment );
		$this->assertSame( 'reply', Taxonomies::get_kind( $comment ) );
		$this->assertSame( 'private', get_post_status( $comment ) );
		$this->assertSame( 'Unknown (LinkedIn: the post it answers is not public)', get_post_meta( $comment, Wall::meta_key( 'audience' ), true ) );
		$this->assertContains( 'Comments.csv row 2', array_column( $summary['notes'], 'ref' ) );

		// Own pages are read once and not kept.
		$cache = Job::read( $id, 'cache' );
		$this->assertIsArray( $cache );
		$this->assertArrayNotHasKey( 'url:' . self::OWN, $cache['li_posts'] );
		$this->assertArrayHasKey( 'url:' . self::ORIGINAL, $cache['li_posts'] );

		$asked = $this->linkedin_requests();
		$again = $this->job( Linkedin_Runner::prepare( $export, $account, false, array( 'link_cards' => false ) ) );
		$this->assertSame( 4, Linkedin_Runner::dry_run( $again )['duplicates'] );
		$summary = Linkedin_Runner::run( $again, 120 );
		$this->assertIsArray( $summary );
		$this->assertSame( 0, $summary['stats']['imported'] );
		$this->assertSame( 4, $summary['stats']['duplicate'] );
		$this->assertSame( $asked, $this->linkedin_requests(), 'What is on the wall is never looked up again.' );
	}

	public function test_without_pages_nothing_is_asked_of_linkedin(): void {
		$account = $this->account( 'linkedin', 'linkedin', 'me-example' );
		$id      = $this->job(
			Linkedin_Runner::prepare(
				$this->run_export(),
				$account,
				false,
				array(
					'link_cards'     => false,
					'linkedin_pages' => false,
				)
			)
		);
		$summary = Linkedin_Runner::run( $id, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 4, $summary['stats']['imported'] );
		$this->assertSame( 0, $this->linkedin_requests() );
	}
}
