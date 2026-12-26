<?php
/**
 * Facebook: the profile export (mojibake, posts, pictures, comments as replies), the Page Activity-log files, and the
 * link collector's address and audience matching, all through Flaghoist Log's archive API. Synthetic fixtures only.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log\Entry;
use Flaghoist\Log_Import\Common;
use Flaghoist\Log_Import\Facebook_Activity_Mapper;
use Flaghoist\Log_Import\Facebook_Activity_Runner;
use Flaghoist\Log_Import\Facebook_Links;
use Flaghoist\Log_Import\Facebook_Mapper;
use Flaghoist\Log_Import\Facebook_Runner;
use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Wall;

/**
 * Facebook tests.
 */
class FacebookTest extends Import_TestCase {

	private const NETWORK = 'fbtest';

	/**
	 * Files written during a test (removed after it).
	 *
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * The test's Facebook account (made once per test).
	 *
	 * @var int
	 */
	private int $account_id = 0;

	public function set_up(): void {
		parent::set_up();
		add_filter( 'flaghoist_log_import_allowed_roots', array( $this, 'allow_fixtures' ) );
	}

	public function tear_down(): void {
		remove_filter( 'flaghoist_log_import_allowed_roots', array( $this, 'allow_fixtures' ) );
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Lets an import read the fixtures folder.
	 *
	 * @param array<string> $roots Folders.
	 * @return array<string>
	 */
	public function allow_fixtures( $roots ): array {
		$roots   = (array) $roots;
		$roots[] = dirname( $this->fixture( 'facebook/activity-page.json' ) );
		return $roots;
	}

	private function account_id(): int {
		if ( ! $this->account_id ) {
			$this->account_id = $this->account( self::NETWORK, 'facebook', 'jane.example' );
		}
		return $this->account_id;
	}

	/**
	 * A collector file with some rows of the fixture, changed as given, written in uploads.
	 *
	 * @param array<int, int>   $rows   Fixture rows to keep.
	 * @param list<array>       $extra  Rows to add.
	 */
	private function activity_file( string $name, array $rows, array $extra = array() ): string {
		$data          = json_decode( (string) file_get_contents( $this->fixture( 'facebook/activity-page.json' ) ), true );
		$data['items'] = array_merge( array_values( array_intersect_key( $data['items'], array_flip( $rows ) ) ), $extra );
		$path          = trailingslashit( wp_upload_dir()['basedir'] ) . $name;
		$this->files[] = $path;
		file_put_contents( $path, wp_json_encode( $data ) );
		return $path;
	}

	/**
	 * The profile export zipped inside a folder, as Facebook's .zip has it.
	 */
	private function zipped_export(): string {
		$zip_path      = trailingslashit( wp_upload_dir()['basedir'] ) . 'facebook-test-export.zip';
		$this->files[] = $zip_path;
		$zip           = new ZipArchive();
		$this->assertTrue( $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$root  = $this->export();
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$zip->addFile( (string) $file, 'facebook-jane/' . substr( (string) $file, strlen( $root ) + 1 ) );
		}
		$zip->close();
		return $zip_path;
	}

	private function export(): string {
		return dirname( $this->fixture( 'facebook/activity-page.json' ) ) . '/profile-export';
	}

	/**
	 * The entry whose text holds some words.
	 */
	private function entry_with( string $words ): int {
		$ids = get_posts(
			array(
				'post_type'      => Wall::post_type(),
				'post_status'    => 'any',
				's'              => $words,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		$this->assertNotEmpty( $ids, 'An entry holds: ' . $words );
		return (int) $ids[0];
	}

	private function kind( int $post_id ): string {
		$terms = wp_get_object_terms( $post_id, Wall::kind_taxonomy(), array( 'fields' => 'slugs' ) );
		return is_array( $terms ) && $terms ? (string) $terms[0] : '';
	}

	/**
	 * An entry put on the timeline directly (for the address matching).
	 */
	private function wall_entry( string $text, string $iso, string $kind = 'post', array $more = array() ): int {
		$id = Wall::insert(
			array_merge(
				array(
					'account_id'     => $this->account_id(),
					'network_key'    => self::NETWORK,
					'origin'         => 'import',
					'kind'           => $kind,
					'content_html'   => Facebook_Mapper::text_to_blocks( $text ),
					'published_gmt'  => $iso,
					'remote_post_id' => 'facebook-test:' . sha1( $text . $iso ),
				),
				$more
			)
		);
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		return $id;
	}

	// The profile export.

	public function test_mojibake_is_repaired_and_real_unicode_left_alone(): void {
		$this->assertSame( 'Café', Facebook_Mapper::fix( "Caf\u{00c3}\u{00a9}" ) );
		$this->assertSame( 'Très bien !', Facebook_Mapper::fix( "Tr\u{00c3}\u{00a8}s bien !" ) );
		$this->assertSame( 'Plain text', Facebook_Mapper::fix( 'Plain text' ) );
		$this->assertSame( 'Café ✓', Facebook_Mapper::fix( 'Café ✓' ) );
		$this->assertSame( array( 'a' => array( 'Café' ) ), Facebook_Mapper::fix( array( 'a' => array( "Caf\u{00c3}\u{00a9}" ) ) ) );
	}

	public function test_mentions_become_profile_links_and_photo_addresses_are_made(): void {
		$html = Facebook_Mapper::text_to_blocks( 'Hi @[100000000000001:2048:Sam Sample]!' );
		$this->assertStringContainsString( 'href="https://www.facebook.com/100000000000001"', $html );
		$this->assertStringContainsString( '>@Sam Sample</a>!', $html );
		$this->assertSame( 'https://www.facebook.com/photo/?fbid=12345678901', Facebook_Mapper::photo_url( 'your_facebook_activity/posts/media/Mobileuploads_1/12345678901.png' ) );
		$this->assertSame( '', Facebook_Mapper::photo_url( 'your_facebook_activity/posts/media/Mobileuploads_1/cover.png' ) );
		$this->assertSame( 'https://www.facebook.com/photo/?fbid=12345678902', Facebook_Mapper::photo_url( 'your_facebook_activity/posts/media/Holidays_3/12345678902.jpg' ), 'An album of any name.' );
		$this->assertSame( '', Facebook_Mapper::photo_url( 'your_facebook_activity/messages/inbox/someone_1/photos/12345678903.jpg' ), 'Not a photo of a post.' );
	}

	public function test_profile_export_dry_run_reports_without_writing(): void {
		$job    = $this->job( Facebook_Runner::prepare( $this->export(), $this->account_id(), false, array( 'link_cards' => false ) ) );
		$report = Facebook_Runner::dry_run( $job );
		$this->assertIsArray( $report );
		$this->assertSame( 6, $report['total'] );
		$this->assertSame( 3, $report['by_kind']['post'] ?? 0 );
		$this->assertSame( 1, $report['by_kind']['repost'] ?? 0 );
		$this->assertSame( 2, $report['by_kind']['reply'] ?? 0 );
		$this->assertSame( 2, $report['comments'] );
		$this->assertSame( 1, $report['photo_links'] );
		$this->assertSame( 1, $report['pictures'] );
		$this->assertSame( 0, $report['missing_files'] );
		$this->assertSame( 1, $report['videos'] );
		$this->assertSame( 0, $report['link_cards'] );
		$this->assertSame( 2, $report['skipped_early'], 'A sticker alone and a post without a believable date.' );
		$this->assertSame( 0, $report['duplicates'] );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 0, (int) wp_count_posts( Wall::post_type() )->publish );
	}

	public function test_profile_export_imports_posts_pictures_and_comments_as_replies(): void {
		$job     = $this->job( Facebook_Runner::prepare( $this->export(), $this->account_id(), false, array( 'link_cards' => false ) ) );
		$summary = Facebook_Runner::run( $job, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 6, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['failed'] );
		$this->assertSame( 1, $summary['stats']['pictures'] );
		$this->assertSame( array(), $this->requests, 'Without link cards nothing is fetched.' );

		// A profile post with a picture and a link: repaired text, the mention linked, the photo's address.
		$post = $this->entry_with( 'Café' );
		$this->assertSame( 'publish', get_post_status( $post ) );
		$this->assertSame( 'post', $this->kind( $post ) );
		$this->assertStringContainsString( 'href="https://www.facebook.com/100000000000001"', (string) get_post_field( 'post_content', $post ) );
		$this->assertStringContainsString( 'href="https://example.com/page"', (string) get_post_field( 'post_content', $post ) );
		$this->assertSame( 'https://www.facebook.com/photo/?fbid=12345678901', get_post_meta( $post, Wall::meta_key( 'remote_url' ), true ) );
		$media = json_decode( (string) get_post_meta( $post, Entry::META_MEDIA_IDS, true ), true );
		$this->assertIsArray( $media );
		$this->assertCount( 1, $media );
		$this->assertSame( 'attachment', get_post_type( (int) $media[0] ) );
		$this->assertSame( Wall::COPIED, get_post_meta( (int) $media[0], Entry::META_COPIED, true ) );

		// A comment becomes a reply naming the person it answered; "her own" names the export's owner.
		$reply = $this->entry_with( 'Très bien' );
		$this->assertSame( 'reply', $this->kind( $reply ) );
		$this->assertSame( 'Sam Sample', Wall::quoted( $reply )['author_name'] ?? '' );
		$own = $this->entry_with( 'Thanks all' );
		$this->assertSame( 'Jane Example', Wall::quoted( $own )['author_name'] ?? '' );

		// A share of a Facebook post with no words is a repost of it.
		$this->assertSame( 1, (int) ( $summary['stats']['by_kind']['repost'] ?? 0 ) );

		// The video is noted, not imported.
		$notes = implode( ' ', array_column( $summary['notes'], 'text' ) );
		$this->assertStringContainsString( 'video', $notes );
	}

	public function test_a_second_run_finds_every_entry_already_on_the_wall(): void {
		$account = $this->account_id();
		$first   = $this->job( Facebook_Runner::prepare( $this->export(), $account, false, array( 'link_cards' => false ) ) );
		Facebook_Runner::run( $first, 60 );
		$count = (int) wp_count_posts( Wall::post_type() )->publish;

		$second = $this->job( Facebook_Runner::prepare( $this->export(), $account, false, array( 'link_cards' => false ) ) );
		$report = Facebook_Runner::dry_run( $second );
		$this->assertIsArray( $report );
		$this->assertSame( 6, $report['duplicates'] );
		$summary = Facebook_Runner::run( $second, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 0, $summary['stats']['imported'] );
		$this->assertSame( 6, $summary['stats']['duplicate'] );
		$this->assertSame( $count, (int) wp_count_posts( Wall::post_type() )->publish );
	}

	public function test_a_zipped_export_is_read_like_its_folder(): void {
		$zip_path = $this->zipped_export();
		$export   = Facebook_Mapper::open( $zip_path );
		$this->assertIsArray( $export );
		$this->assertSame( 'zip', $export['type'] );
		$this->assertCount( 5, $export['posts'] );
		$this->assertCount( 2, $export['comments'] );
		$this->assertSame( 'Jane Example', $export['user']['name'] );
		$bytes = Facebook_Mapper::media_bytes( $export, 'your_facebook_activity/posts/media/Mobileuploads_1/12345678901.png' );
		$this->assertSame( 'image/png', Common::image_mime( (string) $bytes ) );
		$this->assertNull( Facebook_Mapper::media_bytes( $export, '../outside.png' ) );
		$this->assertNull( Facebook_Mapper::media_bytes( $export, 'your_facebook_activity/posts/media/Mobileuploads_1/missing.png' ) );
	}

	public function test_pictures_in_a_zip_are_found_by_name_under_its_folder(): void {
		// The export sits in a folder of the zip: the dry run and the import find the picture by one lookup each.
		$job    = $this->job( Facebook_Runner::prepare( $this->zipped_export(), $this->account_id(), false, array( 'link_cards' => false ) ) );
		$report = Facebook_Runner::dry_run( $job );
		$this->assertIsArray( $report );
		$this->assertSame( 1, $report['pictures'] );
		$this->assertSame( 0, $report['missing_files'] );
		$summary = Facebook_Runner::run( $job, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 1, $summary['stats']['pictures'] );
	}

	public function test_an_export_too_large_for_the_request_is_refused_with_a_pointer_to_wp_cli(): void {
		// A posts file of about 400 KB, and only about 1.5 MB of memory left: a fifth of it cannot hold the file.
		$root = trailingslashit( wp_upload_dir()['basedir'] ) . 'facebook-test-big';
		wp_mkdir_p( $root . '/your_facebook_activity/posts' );
		$file          = $root . '/your_facebook_activity/posts/your_posts__check_ins__photos_and_videos_1.json';
		$this->files[] = $file;
		$rows          = array();
		for ( $i = 0; $i < 400; $i++ ) {
			$rows[] = array(
				'timestamp' => 1500000000 + $i,
				'data'      => array( array( 'post' => str_repeat( 'Words of a long post. ', 45 ) ) ),
			);
		}
		file_put_contents( $file, wp_json_encode( $rows ) );
		$collector     = $root . '/collector.json';
		$this->files[] = $collector;
		file_put_contents( $collector, wp_json_encode( array( 'items' => $rows ) ) );

		// As if only about 1.5 MB of memory were free: a fifth of it cannot hold the file.
		$small  = static fn(): int => 314572;
		add_filter( 'flaghoist_log_import_read_limit', $small );
		$export = Facebook_Mapper::open( $root );
		$links  = Facebook_Links::decode_file( $collector );
		remove_filter( 'flaghoist_log_import_read_limit', $small );
		unlink( $file );
		unlink( $collector );
		rmdir( $root . '/your_facebook_activity/posts' );
		rmdir( $root . '/your_facebook_activity' );
		rmdir( $root );

		$this->assertWPError( $export );
		$this->assertSame( 'flaghoist_log_import_too_big', $export->get_error_code() );
		$this->assertStringContainsString( 'wp flaghoist-log-import run', $export->get_error_message() );
		$this->assertWPError( $links );
		$this->assertSame( 'flaghoist_log_import_too_big', $links->get_error_code() );
	}

	public function test_each_stored_picture_is_in_the_state_before_its_entry_is_saved(): void {
		$job  = $this->job( Facebook_Runner::prepare( $this->export(), $this->account_id(), false, array( 'link_cards' => false ) ) );
		$seen = array();
		$spy  = static function ( $data ) use ( $job, &$seen ) {
			if ( Wall::post_type() === ( $data['post_type'] ?? '' ) && str_contains( (string) ( $data['post_content'] ?? '' ), 'Café' ) ) {
				$state = Job::read( $job, 'state' );
				$cache = Job::read( $job, 'cache' );
				$seen  = array(
					'attachments' => (array) ( $state['attachments'] ?? array() ),
					'pictures'    => (array) ( $cache['pictures'] ?? array() ),
				);
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $spy );
		Facebook_Runner::run( $job, 60 );
		remove_filter( 'wp_insert_post_data', $spy );

		// Read from disk while the entry was being saved: a step stopped there still lets Cancel find the picture.
		$this->assertCount( 1, $seen['attachments'] ?? array() );
		$this->assertSame( 'attachment', get_post_type( (int) $seen['attachments'][0] ) );
		$this->assertSame( (int) $seen['attachments'][0], (int) ( $seen['pictures']['facebook:12345678901.png'] ?? 0 ) );
	}

	public function test_a_link_card_keeps_the_link_even_when_no_preview_can_be_built(): void {
		$job     = $this->job( Facebook_Runner::prepare( $this->export(), $this->account_id() ) );
		$summary = Facebook_Runner::run( $job, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 6, $summary['stats']['imported'] );
		$post = $this->entry_with( 'Café' );
		$this->assertSame( 'https://example.com/page', get_post_meta( $post, Entry::META_LINK_URL, true ) );
		$this->assertNotEmpty( $this->requests, 'The link card asked for the page.' );
	}

	public function test_a_non_facebook_account_is_refused(): void {
		$other = $this->account( 'fbother', 'bluesky', 'jane.example' );
		$this->assertWPError( Facebook_Runner::prepare( $this->export(), $other ) );
		$this->assertWPError( Facebook_Runner::prepare( '/nowhere/at/all', $this->account_id() ) );
	}

	// Pages, from Activity-log files.

	public function test_activity_rows_are_understood(): void {
		$file = Facebook_Activity_Mapper::open( $this->fixture( 'facebook/activity-page.json' ) );
		$this->assertIsArray( $file );
		$this->assertSame( 'Europe/Paris', $file['timezone'] );
		$this->assertSame( 'Example Page', Facebook_Activity_Mapper::page_name( $file['items'] ) );

		$mapped = Facebook_Activity_Mapper::map_all(
			$file,
			array(
				'network_key' => self::NETWORK,
				'account_id'  => 7,
				'timezone'    => new DateTimeZone( 'Europe/Paris' ),
			)
		);
		$this->assertSame( 1, $mapped['counts']['posts'] );
		$this->assertSame( 3, $mapped['counts']['comments'] );
		$this->assertSame( 1, $mapped['counts']['likes'] );
		$this->assertSame( 1, $mapped['counts']['profile'] );

		$post = $mapped['entries'][0];
		$this->assertSame( '2024-03-15T09:15:00Z', $post['item']['published_gmt'], '10:15 in Paris.' );
		$this->assertSame( 'https://www.facebook.com/examplepage/posts/pfbid0AAA111', $post['item']['remote_post_url'] );
		$this->assertSame( 'https://fair.example/2024', $post['link_url'] );
		$this->assertSame( 'Public', $post['audience'] );
		$this->assertStringNotContainsString( 'Public', $post['item']['content_html'] );

		$own = $mapped['entries'][1];
		$this->assertSame( 'reply', $own['item']['kind'] );
		$this->assertSame( Facebook_Activity_Mapper::remote_id( 7, 'https://www.facebook.com/examplepage/posts/pfbid0AAA111' ), $own['self_parent'] );

		$this->assertSame( 'Friends', Facebook_Links::audience_of( 'Example Page commented on Sam Sample\'s post. Great work! Friends 11:00 View' ) );
		$this->assertSame( 'Public', Facebook_Links::audience_of( 'Jane Example updated her status. Hi Public Hidden from profile 09:00 View' ) );
		$this->assertSame( '', Facebook_Links::audience_of( 'Example Page replied to Sam Sample\'s comment. Agreed. 11:05 View' ) );
		$this->assertTrue( Facebook_Links::is_private_audience( 'Public group' ) );
		$this->assertFalse( Facebook_Links::is_private_audience( 'Public' ) );
		$this->assertFalse( Facebook_Links::is_private_audience( '' ) );
	}

	public function test_activity_import_threads_own_comments_and_keeps_non_public_ones_private(): void {
		$account = $this->account_id();
		$job     = $this->job( Facebook_Activity_Runner::prepare( $this->fixture( 'facebook/activity-page.json' ), $account, false, array( 'link_cards' => false ) ) );
		$report  = Facebook_Activity_Runner::dry_run( $job );
		$this->assertIsArray( $report );
		$this->assertSame( 4, $report['total'] );
		$this->assertSame( 1, $report['self_threads'] );
		$this->assertSame( 2, $report['private'] );
		$this->assertSame( 'Example Page', $report['page'] );

		$summary = Facebook_Activity_Runner::run( $job, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 4, $summary['stats']['imported'] );
		$this->assertSame( 2, $summary['stats']['private'] );
		$this->assertSame( array(), $this->requests );

		$post   = Wall::find( self::NETWORK, Facebook_Activity_Mapper::remote_id( $account, 'https://www.facebook.com/examplepage/posts/pfbid0AAA111' ) );
		$thread = $this->entry_with( 'Thanks everyone' );
		$this->assertGreaterThan( 0, $post );
		$this->assertSame( 'publish', get_post_status( $post ) );
		$this->assertSame( '2024-03-15 09:15:00', get_post_field( 'post_date_gmt', $post ) );
		$this->assertSame( $post, (int) get_post_field( 'post_parent', $thread ), 'The own comment continues the post as a thread.' );
		$this->assertSame( 'post', $this->kind( $thread ) );
		$this->assertSame( 'publish', get_post_status( $thread ) );

		$friends = $this->entry_with( 'Great work' );
		$this->assertSame( 'private', get_post_status( $friends ) );
		$this->assertSame( 'Friends', get_post_meta( $friends, Wall::meta_key( 'audience' ), true ) );
		$this->assertSame( 'reply', $this->kind( $friends ) );

		$unknown = $this->entry_with( 'Agreed' );
		$this->assertSame( 'private', get_post_status( $unknown ) );
		$this->assertSame( Facebook_Activity_Runner::NO_AUDIENCE, get_post_meta( $unknown, Wall::meta_key( 'audience' ), true ) );
	}

	public function test_a_post_whose_address_changed_is_found_by_its_minute_and_words(): void {
		$account = $this->account_id();
		$first   = $this->job( Facebook_Activity_Runner::prepare( $this->fixture( 'facebook/activity-page.json' ), $account, false, array( 'link_cards' => false ) ) );
		Facebook_Activity_Runner::run( $first, 60 );

		// Facebook gave the same post another address in a later collection.
		$data                    = json_decode( (string) file_get_contents( $this->fixture( 'facebook/activity-page.json' ) ), true );
		$data['items'][0]['url'] = 'https://www.facebook.com/examplepage/posts/pfbid0AAA999';
		$path                    = trailingslashit( wp_upload_dir()['basedir'] ) . 'facebook-test-activity.json';
		$this->files[]           = $path;
		file_put_contents( $path, wp_json_encode( $data ) );

		$second  = $this->job( Facebook_Activity_Runner::prepare( $path, $account, false, array( 'link_cards' => false ) ) );
		$summary = Facebook_Activity_Runner::run( $second, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 0, $summary['stats']['imported'] );
		$this->assertSame( 4, $summary['stats']['duplicate'] );
	}

	public function test_a_page_comment_in_the_minute_of_its_post_is_not_taken_for_the_post(): void {
		$account = $this->account_id();
		// Job 1: the Page's posts list.
		$first = $this->job( Facebook_Activity_Runner::prepare( $this->activity_file( 'facebook-test-posts.json', array( 0 ) ), $account, false, array( 'link_cards' => false ) ) );
		$done  = Facebook_Activity_Runner::run( $first, 60 );
		$this->assertIsArray( $done );
		$this->assertSame( 1, $done['stats']['imported'] );

		// Job 2: the comments list, with "the link in the first comment" written in the same minute as the post.
		$comment = array(
			'url'   => 'https://www.facebook.com/examplepage/posts/pfbid0AAA111?comment_id=999',
			'text'  => 'Example Page commented on their own post. Tickets here https://fair.example/tickets Public 10:15 View',
			'lines' => "Example Page commented on their own post.\nTickets here https://fair.example/tickets\nPublic\n10:15\nView",
			'tail'  => '',
			'day'   => '2024-03-15',
		);
		$second  = $this->job( Facebook_Activity_Runner::prepare( $this->activity_file( 'facebook-test-comments.json', array(), array( $comment ) ), $account, false, array( 'link_cards' => false ) ) );
		$summary = Facebook_Activity_Runner::run( $second, 60 );
		$this->assertIsArray( $summary );
		$this->assertSame( 1, $summary['stats']['imported'], 'The comment is imported, not counted as the post.' );
		$this->assertSame( 0, $summary['stats']['duplicate'] );
		$thread = $this->entry_with( 'Tickets here' );
		$this->assertSame( Wall::find( self::NETWORK, Facebook_Activity_Mapper::remote_id( $account, 'https://www.facebook.com/examplepage/posts/pfbid0AAA111' ) ), (int) get_post_field( 'post_parent', $thread ) );

		// The same comment again, under a new address: now it finds the comment, not the post.
		$comment['url'] = 'https://www.facebook.com/examplepage/posts/pfbid0AAA999?comment_id=1000';
		$third          = $this->job( Facebook_Activity_Runner::prepare( $this->activity_file( 'facebook-test-comments-2.json', array(), array( $comment ) ), $account, false, array( 'link_cards' => false ) ) );
		$again          = Facebook_Activity_Runner::run( $third, 60 );
		$this->assertIsArray( $again );
		$this->assertSame( 0, $again['stats']['imported'] );
		$this->assertSame( 1, $again['stats']['duplicate'] );
	}

	public function test_same_words_allows_a_missing_middle(): void {
		$this->assertTrue( Facebook_Activity_Runner::same_words( '<p>Hello, big world!</p>', '<p>hello big<br>world</p>' ) );
		$this->assertTrue( Facebook_Activity_Runner::same_words( '<p>Hello […] world</p>', '<p>Hello big wide world</p>' ) );
		$this->assertFalse( Facebook_Activity_Runner::same_words( '<p>Hello there</p>', '<p>Goodbye there</p>' ) );
	}

	// The link collector's addresses and audiences.

	public function test_addresses_are_cleaned(): void {
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid0X1', Facebook_Links::canonical_url( 'https://m.facebook.com/jane.example/posts/pfbid0X1?__cft__[0]=abc&__tn__=R#x' ) );
		$this->assertSame( 'https://www.facebook.com/photo/?fbid=123456789', Facebook_Links::canonical_url( 'https://www.facebook.com/photo.php?fbid=123456789&ref=x' ) );
		$this->assertSame( 'https://www.facebook.com/photo/?fbid=123456789', Facebook_Links::canonical_url( 'https://www.facebook.com/photo/?fbid=123456789&set=a.987654321' ), 'The album is left out: the importer writes the photo alone.' );
		$this->assertSame( '', Facebook_Links::canonical_url( 'https://www.facebook.com/jane.example' ) );
		$this->assertSame( '', Facebook_Links::canonical_url( 'https://example.com/jane/posts/1' ) );
		// The order Facebook gave is kept: addresses already on the timeline compare equal.
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid0X1?reply_comment_id=6&comment_id=5', Facebook_Links::comment_url( 'https://www.facebook.com/jane.example/posts/pfbid0X1?reply_comment_id=6&comment_id=5&__tn__=R' ) );
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid0X1?comment_id=5', Facebook_Links::comment_url( 'https://www.facebook.com/jane.example/posts/pfbid0X1?__cft__[0]=x&comment_id=5' ) );
		$this->assertSame( '', Facebook_Links::comment_url( 'https://www.facebook.com/jane.example/posts/pfbid0X1' ) );
	}

	public function test_matching_by_minute_and_words_leaves_ambiguous_entries_alone(): void {
		$utc   = new DateTimeZone( 'UTC' );
		$posts = array(
			array(
				'id'   => 1,
				'text' => 'The quick brown fox jumps over the lazy dog today',
				'time' => strtotime( '2024-03-15 10:15:00 UTC' ),
			),
			array(
				'id'   => 2,
				'text' => 'Hello again everyone, this is a second post',
				'time' => strtotime( '2024-03-16 08:00:00 UTC' ),
			),
			array(
				'id'   => 3,
				'text' => 'Hello again everyone, this is a second post',
				'time' => strtotime( '2024-03-17 08:00:00 UTC' ),
			),
			array(
				'id'   => 4,
				'text' => 'Yes!',
				'time' => strtotime( '2024-03-18 09:30:00 UTC' ),
			),
		);
		$items = array(
			array(
				'url'  => 'https://www.facebook.com/jane.example/posts/pfbid01',
				'text' => 'Jane Example updated her status. The quick brown fox jumps over the lazy dog today Public 10:15 View',
				'day'  => '2024-03-15',
			),
			array(
				'url'  => 'https://www.facebook.com/jane.example/posts/pfbid02',
				'text' => 'Jane Example updated her status. Hello again everyone, this is a second post Friends 08:00 View',
				'day'  => '2024-03-16',
			),
			array(
				'url'  => 'https://www.facebook.com/jane.example/posts/pfbid03',
				'text' => 'Jane Example updated her status. Hello again everyone, this is a second post Public 08:00 View',
				'day'  => '2024-03-17',
			),
			array(
				'url'  => 'https://www.facebook.com/jane.example/posts/pfbid04',
				'text' => 'Jane Example updated her status. Yes! Public 09:30 View',
				'day'  => '2024-03-18',
			),
			array(
				'url'  => 'https://www.facebook.com/jane.example',
				'text' => 'Not a post',
			),
		);

		// With the time zone given, the day and minute tell the twins apart, and a short text is found by its minute.
		$timed = Facebook_Links::match(
			$posts,
			$items,
			array(),
			array(
				'timezone'   => $utc,
				'trust_time' => true,
			)
		);
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid01', $timed['matched'][1] );
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid02', $timed['matched'][2] );
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid03', $timed['matched'][3] );
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid04', $timed['matched'][4] );
		$this->assertSame( 'text + minute', $timed['by'][1] );
		$this->assertSame( 'minute and a few words + minute', $timed['by'][4] );
		$this->assertSame( 1, $timed['ignored'] );

		// Without times, the twins are ambiguous and left alone; the short text has nothing to go by.
		$untimed = Facebook_Links::match( $posts, $items, array( 'https://www.facebook.com/jane.example/posts/pfbid01' ), array( 'timezone' => $utc ) );
		$this->assertArrayHasKey( 2, $untimed['ambiguous'] );
		$this->assertArrayHasKey( 3, $untimed['ambiguous'] );
		$this->assertArrayNotHasKey( 2, $untimed['matched'] );
		$this->assertSame( array( 1, 4 ), $untimed['unmatched'], 'Its address is already taken; the short text needs a minute.' );
		$this->assertFalse( $untimed['time_used'] );
	}

	public function test_apply_fills_empty_addresses_only_through_the_archive_api(): void {
		$first  = $this->wall_entry( 'The quick brown fox jumps over the lazy dog today', '2024-03-15T10:15:00Z' );
		$second = $this->wall_entry( 'Hello again everyone, this is a second post', '2024-03-16T08:00:00Z', 'post', array( 'remote_post_url' => 'https://www.facebook.com/jane.example/posts/pfbid0OLD' ) );
		$reply  = $this->wall_entry( 'Nice', '2024-03-16T09:00:00Z', 'reply', array( 'quoted' => array( 'author_name' => 'Sam Sample' ) ) );

		$posts = Facebook_Links::wall_posts( self::NETWORK, 'post' );
		$this->assertSame( array( $first ), array_column( $posts, 'id' ) );
		$this->assertSame( strtotime( '2024-03-15 10:15:00 UTC' ), $posts[0]['time'] );
		$replies = Facebook_Links::wall_posts( self::NETWORK, 'reply' );
		$this->assertSame( array( $reply ), array_column( $replies, 'id' ) );
		$this->assertSame( 'Sam Sample', $replies[0]['who'] );
		$this->assertContains( 'https://www.facebook.com/jane.example/posts/pfbid0OLD', Facebook_Links::existing_urls() );

		$written = Facebook_Links::apply(
			array(
				$first  => 'https://www.facebook.com/jane.example/posts/pfbid01',
				$second => 'https://www.facebook.com/jane.example/posts/pfbid02',
			)
		);
		$this->assertSame( 1, $written );
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid01', get_post_meta( $first, Wall::meta_key( 'remote_url' ), true ) );
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid0OLD', get_post_meta( $second, Wall::meta_key( 'remote_url' ), true ), 'An address already there is never replaced.' );
		$this->assertSame( array(), Facebook_Links::wall_posts( self::NETWORK, 'post' ) );
	}

	public function test_privacy_makes_non_public_entries_private_through_the_archive_api(): void {
		$friends = $this->wall_entry( 'For friends only', '2024-03-15T10:15:00Z', 'post', array( 'remote_post_url' => 'https://www.facebook.com/jane.example/posts/pfbid0F' ) );
		$public  = $this->wall_entry( 'For everyone', '2024-03-15T11:15:00Z', 'post', array( 'remote_post_url' => 'https://www.facebook.com/jane.example/posts/pfbid0P' ) );
		$unseen  = $this->wall_entry( 'Never collected', '2024-03-15T12:15:00Z' );
		$matched = $this->wall_entry( 'Matched just now', '2024-03-15T13:15:00Z' );

		$items     = array(
			array(
				'url'  => 'https://www.facebook.com/jane.example/posts/pfbid0F',
				'text' => 'Jane Example updated her status. For friends only Friends 10:15 View',
			),
			array(
				'url'  => 'https://www.facebook.com/jane.example/posts/pfbid0P',
				'text' => 'Jane Example updated her status. For everyone Public 11:15 View',
			),
			array(
				'url'  => 'https://www.facebook.com/jane.example/posts/pfbid0M',
				'text' => 'Jane Example updated her status. Matched just now Only me 13:15 View',
			),
		);
		$audiences = Facebook_Links::audiences( $items );
		$this->assertSame( 'Only me', $audiences['https://www.facebook.com/jane.example/posts/pfbid0M'] );

		$plan = Facebook_Links::privacy_plan( array( $matched => 'https://www.facebook.com/jane.example/posts/pfbid0M' ), $audiences, false, self::NETWORK );
		$this->assertSame(
			array(
				$matched => 'Only me',
				$friends => 'Friends',
			),
			$plan['private']
		);
		$this->assertSame( 1, $plan['public'] );
		$unseen_plan = Facebook_Links::unseen_entries( false, $plan['known'], self::NETWORK, $this->account_id() );
		$this->assertSame( array( $unseen => Facebook_Links::UNSEEN ), $unseen_plan );

		$this->assertSame( 2, Facebook_Links::apply_privacy( $plan['private'] ) );
		$this->assertSame( 1, Facebook_Links::apply_privacy( $unseen_plan ) );
		$this->assertSame( 'private', get_post_status( $friends ) );
		$this->assertSame( 'Friends', get_post_meta( $friends, Wall::meta_key( 'audience' ), true ) );
		$this->assertSame( '2024-03-15 10:15:00', get_post_field( 'post_date_gmt', $friends ), 'The date is kept.' );
		$this->assertSame( 'private', get_post_status( $unseen ) );
		$this->assertSame( Facebook_Links::UNSEEN, get_post_meta( $unseen, Wall::meta_key( 'audience' ), true ) );
		$this->assertSame( 'publish', get_post_status( $public ) );
		$this->assertSame( 0, Facebook_Links::apply_privacy( $plan['private'] ), 'Already private: nothing to do.' );
	}

	public function test_an_entry_a_person_made_public_is_never_made_private_again(): void {
		$id = $this->wall_entry( 'Released by hand', '2024-03-15T10:15:00Z', 'post', array( 'remote_post_url' => 'https://www.facebook.com/jane.example/posts/pfbid0R' ) );
		update_post_meta( $id, Entry::META_AUDIENCE_RELEASED, 'Friends' );

		$this->assertTrue( Facebook_Links::released( $id ) );
		$plan = Facebook_Links::privacy_plan( array(), array( 'https://www.facebook.com/jane.example/posts/pfbid0R' => 'Friends' ), false, self::NETWORK );
		$this->assertSame( array(), $plan['private'] );
		$this->assertSame( array(), Facebook_Links::unseen_entries( false, array(), self::NETWORK, $this->account_id() ) );
		$this->assertSame( 0, Facebook_Links::apply_privacy( array( $id => 'Friends' ) ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_a_friends_only_photo_found_with_its_album_becomes_private(): void {
		// The importer stores a photo post as photo/?fbid=<id>; the Activity log links it with its album (set=).
		$photo     = $this->wall_entry( 'Our garden', '2017-07-14T02:40:00Z', 'post', array( 'remote_post_url' => 'https://www.facebook.com/photo/?fbid=12345678901' ) );
		$items     = array(
			array(
				'url'  => 'https://www.facebook.com/photo/?fbid=12345678901&set=a.10150000000000001&__tn__=R',
				'text' => 'Jane Example added a new photo. Our garden Friends 04:40 View',
			),
		);
		$audiences = Facebook_Links::audiences( $items );
		$this->assertSame( array( 'https://www.facebook.com/photo/?fbid=12345678901' => 'Friends' ), $audiences );
		$plan = Facebook_Links::privacy_plan( array(), $audiences, false, self::NETWORK, $this->account_id() );
		$this->assertSame( array( $photo => 'Friends' ), $plan['private'] );
		$this->assertSame( 1, Facebook_Links::apply_privacy( $plan['private'] ) );
		$this->assertSame( 'private', get_post_status( $photo ) );
		$this->assertSame( 'Friends', get_post_meta( $photo, Wall::meta_key( 'audience' ), true ) );
		$this->assertSame( array(), Facebook_Links::unseen_entries( false, $plan['known'], self::NETWORK, $this->account_id() ), 'Its audience is known.' );
	}

	public function test_unseen_entries_and_wall_posts_keep_to_one_accounts_imported_entries(): void {
		$mine   = $this->wall_entry( 'Imported for me', '2024-03-15T10:15:00Z' );
		$manual = $this->wall_entry( 'Logged by hand', '2024-03-15T11:15:00Z', 'post', array( 'remote_post_id' => 'manual-1' ) );
		$page   = $this->account( self::NETWORK, 'facebook', 'page.example' );
		$theirs = Wall::insert(
			array(
				'account_id'     => $page,
				'network_key'    => self::NETWORK,
				'origin'         => 'import',
				'kind'           => 'post',
				'content_html'   => Facebook_Mapper::text_to_blocks( 'A Page post' ),
				'published_gmt'  => '2024-03-15T12:15:00Z',
				'remote_post_id' => 'facebook-activity:' . $page . ':x',
			)
		);
		$this->assertIsInt( $theirs );

		$this->assertSame( array( $mine => Facebook_Links::UNSEEN ), Facebook_Links::unseen_entries( false, array(), self::NETWORK, $this->account_id() ) );
		$this->assertSame( array( $theirs => Facebook_Links::UNSEEN ), Facebook_Links::unseen_entries( false, array(), self::NETWORK, $page ) );
		$this->assertSame( array(), Facebook_Links::unseen_entries( false, array(), self::NETWORK, 0 ), 'Never without an account.' );
		$this->assertSame( array( $mine ), array_column( Facebook_Links::wall_posts( self::NETWORK, 'post', $this->account_id() ), 'id' ) );
		$this->assertSame( array( $mine, $manual, $theirs ), array_column( Facebook_Links::wall_posts( self::NETWORK, 'post' ), 'id' ), 'Without an account: the whole network, as before.' );
	}

	public function test_collector_files_are_read_with_their_rows_and_old_half_emojis(): void {
		$items = Facebook_Links::read_file( $this->fixture( 'facebook/activity-page.json' ) );
		$this->assertIsArray( $items );
		$this->assertCount( 6, $items );
		$this->assertSame( '2024-03-15', $items[0]['day'] );

		// A file whose long text was cut in the middle of an emoji: the lone half is dropped, the file is read.
		$path          = trailingslashit( wp_upload_dir()['basedir'] ) . 'facebook-test-old.json';
		$this->files[] = $path;
		file_put_contents( $path, '{"items":[{"url":"https://www.facebook.com/jane.example/posts/pfbid0E","text":"Cut here \ud83d"}]}' );
		$old = Facebook_Links::read_file( $path );
		$this->assertIsArray( $old );
		$this->assertSame( 'Cut here ', $old[0]['text'] );

		$this->assertWPError( Facebook_Links::read_file( '/etc/hostname' ) );
	}

	public function test_a_collector_file_gives_the_time_zone_it_records(): void {
		$zone = 'unset';
		Facebook_Links::read_file( $this->fixture( 'facebook/activity-page.json' ), $zone );
		$this->assertSame( 'Europe/Paris', $zone );

		$base = trailingslashit( wp_upload_dir()['basedir'] );
		foreach (
			array(
				'none'  => array( '{"items":[]}', '' ),
				'wrong' => array( '{"timezone":"Mars/Phobos","items":[]}', '' ),
				'other' => array( '{"timezone":" America/Toronto ","items":[]}', 'America/Toronto' ),
				'list'  => array( '{"timezone":["Europe/Paris"],"items":[]}', '' ),
			) as $name => $case
		) {
			$path          = $base . 'facebook-test-zone-' . $name . '.json';
			$this->files[] = $path;
			file_put_contents( $path, $case[0] );
			$zone = 'unset';
			$this->assertSame( array(), Facebook_Links::read_file( $path, $zone ) );
			$this->assertSame( $case[1], $zone, $name );
		}
		$zone = 'unset';
		$this->assertWPError( Facebook_Links::read_file( '/etc/hostname', $zone ) );
		$this->assertSame( '', $zone, 'A file that is not read gives no time zone.' );
	}

	public function test_files_share_a_time_zone_only_when_all_record_the_same(): void {
		$zone = Facebook_Links::common_zone( array( 'Europe/Paris', 'Europe/Paris' ) );
		$this->assertInstanceOf( DateTimeZone::class, $zone );
		$this->assertSame( 'Europe/Paris', $zone->getName() );
		$this->assertNull( Facebook_Links::common_zone( array( 'Europe/Paris', 'America/Toronto' ) ), 'Two zones: no single one.' );
		$this->assertNull( Facebook_Links::common_zone( array( 'Europe/Paris', '' ) ), 'A file that does not say: no single one.' );
		$this->assertNull( Facebook_Links::common_zone( array( '' ) ) );
		$this->assertNull( Facebook_Links::common_zone( array() ) );
		$this->assertNull( Facebook_Links::common_zone( array( 'Mars/Phobos' ) ) );
	}

	/**
	 * The site is on UTC, the rows were collected by a browser in Paris (one hour later in March). Read in the site's
	 * zone the minutes of the surest matches disagree, so times are not used and a short post finds no row; read in the
	 * zone the files record they agree, and the short post is found by its minute.
	 */
	public function test_rows_are_read_in_the_time_zone_their_files_record(): void {
		update_option( 'timezone_string', 'UTC' );
		$words = array( 'harbor', 'lantern', 'meadow', 'orchard', 'pebble', 'quarry', 'ribbon', 'saddle', 'thimble', 'umbrella', 'violin', 'walnut', 'anchor', 'basket', 'candle', 'dolphin', 'ember', 'feather', 'garden', 'hammock', 'island', 'juniper' );
		$posts = array();
		$items = array();
		foreach ( $words as $index => $word ) {
			$id      = $index + 1;
			$minute  = 10 + $index;
			$text    = "A long enough sentence about the $word that no other post repeats, number $id of the set";
			$posts[] = array(
				'id'   => $id,
				'text' => $text,
				'time' => (int) strtotime( "2024-03-15 08:$minute:00 UTC" ),
			);
			$items[] = array(
				'url'  => "https://www.facebook.com/jane.example/posts/pfbid1$id",
				'text' => "Jane Example updated her status. $text Public 09:$minute View",
				'day'  => '2024-03-15',
			);
		}
		$short   = count( $words ) + 1;
		$posts[] = array(
			'id'   => $short,
			'text' => 'Yes!',
			'time' => (int) strtotime( '2024-03-18 09:30:00 UTC' ),
		);
		$items[] = array(
			'url'  => 'https://www.facebook.com/jane.example/posts/pfbid1short',
			'text' => 'Jane Example updated her status. Yes! Friends 10:30 View',
			'day'  => '2024-03-18',
		);

		$site = Facebook_Links::match( $posts, $items );
		$this->assertFalse( $site['time_used'], 'In the site\'s zone the minutes disagree.' );
		$this->assertContains( $short, $site['unmatched'], 'The short post has nothing to go by.' );

		$recorded = Facebook_Links::common_zone( array( 'Europe/Paris', 'Europe/Paris' ) );
		$files    = Facebook_Links::match( $posts, $items, array(), array( 'timezone' => $recorded ) );
		$this->assertTrue( $files['time_used'], 'Not trusted outright: the surest matches agree with the times.' );
		$this->assertEqualsWithDelta( 1.0, $files['time_agreement'], 0.0001 );
		$this->assertSame( 'https://www.facebook.com/jane.example/posts/pfbid1short', $files['matched'][ $short ] );
	}

	/**
	 * The command itself: without --timezone it takes the zone its files record, and says so.
	 */
	public function test_the_facebook_links_command_reads_the_time_zone_of_its_files(): void {
		if ( ! class_exists( 'WP_CLI', false ) ) {
			require_once __DIR__ . '/includes/class-wp-cli.php';
		}
		update_option( 'timezone_string', 'UTC' );
		$words = array( 'harbor', 'lantern', 'meadow', 'orchard', 'pebble', 'quarry', 'ribbon', 'saddle', 'thimble', 'umbrella', 'violin', 'walnut', 'anchor', 'basket', 'candle', 'dolphin', 'ember', 'feather', 'garden', 'hammock', 'island', 'juniper' );
		$rows  = array();
		foreach ( $words as $index => $word ) {
			$minute = 10 + $index;
			$text   = "A long enough sentence about the $word that no other post repeats, number $index of the set";
			$this->wall_entry( $text, "2024-03-15T08:$minute:00Z" );
			$rows[] = array(
				'url'  => "https://www.facebook.com/jane.example/posts/pfbid2$index",
				'text' => "Jane Example updated her status. $text Public 09:$minute View",
				'day'  => '2024-03-15',
			);
		}
		$base          = trailingslashit( wp_upload_dir()['basedir'] );
		$paris         = $base . 'facebook-test-cli-paris.json';
		$silent        = $base . 'facebook-test-cli-silent.json';
		$this->files[] = $paris;
		$this->files[] = $silent;
		file_put_contents(
			$paris,
			(string) wp_json_encode(
				array(
					'timezone' => 'Europe/Paris',
					'items'    => $rows,
				)
			)
		);
		file_put_contents( $silent, '{"items":[]}' );
		$command = new Flaghoist\Log_Import\Cli();
		$account = array( 'account' => (string) $this->account_id() );

		WP_CLI::$lines = array();
		$command->facebook_links( array( $paris ), $account );
		$printed = implode( "\n", WP_CLI::$lines );
		$this->assertStringContainsString( 'Time zone of the files: Europe/Paris.', $printed );
		$this->assertStringContainsString( '100%', $printed, 'Read in Paris time, the minutes agree with the timeline.' );
		$this->assertStringNotContainsString( 'NOT used', $printed );

		// A file that records none beside it: the site's zone, and the command says so.
		WP_CLI::$lines = array();
		$command->facebook_links( array( $paris, $silent ), $account );
		$printed = implode( "\n", WP_CLI::$lines );
		$this->assertStringContainsString( 'do not record one common time zone', $printed );
		$this->assertStringNotContainsString( 'Time zone of the files', $printed );
		$this->assertStringContainsString( 'NOT used', $printed, 'In the site\'s zone the minutes disagree.' );

		// Only a file that records none: the same warning (nothing says in which zone its rows show the time).
		WP_CLI::$lines = array();
		$command->facebook_links( array( $silent ), $account );
		$this->assertStringContainsString( 'do not record one common time zone', implode( "\n", WP_CLI::$lines ) );

		// --timezone decides, whatever the files record.
		WP_CLI::$lines = array();
		$command->facebook_links( array( $paris, $silent ), $account + array( 'timezone' => 'Europe/Paris' ) );
		$printed = implode( "\n", WP_CLI::$lines );
		$this->assertStringContainsString( 'with the time zone you gave', $printed );
		$this->assertStringNotContainsString( 'Time zone of the files', $printed );
		$this->assertStringNotContainsString( 'do not record', $printed );
	}
}
