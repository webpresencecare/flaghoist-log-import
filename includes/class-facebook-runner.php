<?php
/**
 * Runs a Facebook import: prepares a job from the export (.zip or folder), reports what it would do (dry run), then
 * imports in resumable steps. Same rules as the other runners: only the archive API (through Wall); oldest first; what
 * is already on the timeline is skipped before anything is read or fetched; the state is saved after every post; every
 * problem is listed with its reason; nothing is stamped "now".
 *
 * Everything is imported PUBLISHED (on purpose: the timeline is reviewed before it goes live; the audience comes later
 * from the link collector, Facebook_Links). The pictures come out of the export itself; the link cards (one web request
 * each, plus the Wayback Machine for pages that are gone) are optional because years of links make them the slow part.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Facebook import runner.
 */
final class Facebook_Runner {

	/** Most pictures kept for one post. */
	public const MAX_PICTURES = 4;


	/**
	 * Prepares a job: reads the export, checks the account, lists what is in it (nothing is imported yet).
	 *
	 * @param string               $path       A folder or a .zip.
	 * @param int                  $account_id A Flaghoist Log account (a retired one is fine) on a network whose protocol is Facebook.
	 * @param bool                 $owns_file  Whether the file belongs to the job (an upload, kept until the job is deleted).
	 * @param array<string, mixed> $options    `link_cards` (bool, default true).
	 * @return string|WP_Error The job id.
	 */
	public static function prepare( string $path, int $account_id, bool $owns_file = false, array $options = array() ): string|WP_Error {
		if ( ! Wall::available() ) {
			return new WP_Error( 'flaghoist_log_import_no_wall', __( 'Flaghoist Log must be active: this importer writes through its archive API.', 'flaghoist-log-import' ) );
		}
		$account = Wall::account( $account_id );
		$network = $account ? Wall::network_of( $account ) : null;
		if ( ! $account || ! $network ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'That account does not exist.', 'flaghoist-log-import' ) );
		}
		// Which protocol code runs is decided by the network's protocol, never its key or label.
		if ( 'facebook' !== ( $network['publisher'] ?? '' ) ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'That account is not on a Facebook-type network (its network’s protocol must be Facebook).', 'flaghoist-log-import' ) );
		}

		$export = Facebook_Mapper::open( $path );
		if ( is_wp_error( $export ) ) {
			return $export;
		}
		$mapped = Facebook_Mapper::map_all(
			$export,
			array(
				'network_key' => (string) $network['network_key'],
				'account_id'  => (int) $account['id'],
			)
		);
		$name   = $export['user']['name'];
		unset( $export );

		$state = array(
			'id'          => '',
			'source'      => 'facebook',
			'file'        => $path,
			'owns_file'   => $owns_file,
			'account_id'  => (int) $account['id'],
			'network_key' => (string) $network['network_key'],
			'handle'      => (string) ( $account['handle'] ?? '' ),
			'fb_name'     => $name,
			'counts'      => $mapped['counts'],
			'created'     => time(),
			'status'      => 'ready',
			'cursor'      => 0,
			'stats'       => array(
				'imported'  => 0,
				'duplicate' => 0,
				'skipped'   => count( $mapped['problems'] ),
				'failed'    => 0,
				'pictures'  => 0,
				'by_kind'   => array(),
			),
			'problems'    => array(),
			'notes'       => array(),
			'options'     => array( 'link_cards' => ! isset( $options['link_cards'] ) || (bool) $options['link_cards'] ),
		);
		foreach ( $mapped['problems'] as $problem ) {
			Job::add( $state, 'problems', $problem );
		}
		if ( ! $mapped['entries'] ) {
			return new WP_Error( 'flaghoist_log_import_empty', __( 'Nothing that can be imported was found in that export.', 'flaghoist-log-import' ) );
		}

		$id = Job::create();
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$state['id'] = $id;
		Job::write( $id, 'queue', array( 'items' => $mapped['entries'] ) );
		Job::write( $id, 'state', $state );
		Job::write( $id, 'cache', array() );
		return $id;
	}

	/**
	 * Where the job's pictures are.
	 *
	 * @param array<string, mixed> $state Job state.
	 * @return array{type: string, root: string}
	 */
	private static function media_source( array $state ): array {
		$file = (string) ( $state['file'] ?? '' );
		return array(
			'type' => is_dir( $file ) ? 'dir' : 'zip',
			'root' => is_dir( $file ) ? rtrim( $file, '/' ) : $file,
		);
	}

	/**
	 * A job's state and queue, or an error.
	 *
	 * @param string $id Job id.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}|WP_Error
	 */
	private static function load( string $id ): array|WP_Error {
		$state = Job::read( $id, 'state' );
		$queue = Job::read( $id, 'queue' );
		if ( ! $state || ! $queue || ! is_array( $queue['items'] ?? null ) ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		/**
		 * The job's files, written by prepare() with string keys.
		 *
		 * @var array<string, mixed> $state
		 * @var array<string, mixed> $queue
		 */
		return array( $state, $queue );
	}

	/**
	 * Says what the import would do, without reading pictures or fetching anything.
	 *
	 * @param string $id Job id.
	 * @return array<string, mixed>|WP_Error Counts and lists (the same keys as the other reports).
	 */
	public static function dry_run( string $id ): array|WP_Error {
		$loaded = self::load( $id );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		[ $state, $queue ] = $loaded;
		$items             = array_values( (array) $queue['items'] );
		$source            = self::media_source( $state );
		$zip               = null;
		$prefix            = '';
		if ( 'zip' === $source['type'] && class_exists( ZipArchive::class ) ) {
			$zip = new ZipArchive();
			if ( true === $zip->open( $source['root'], ZipArchive::RDONLY ) ) {
				$prefix = Facebook_Mapper::zip_prefix( $zip, $source['root'] );
			} else {
				$zip = null;
			}
		}
		$link_cards = ! empty( $state['options']['link_cards'] );

		$report = array(
			'source'          => 'facebook',
			'total'           => count( $items ),
			'by_kind'         => array(),
			'duplicates'      => 0,
			'self_threads'    => 0,
			'pictures'        => 0,
			'link_cards'      => 0,
			'notes'           => array(),
			'languages'       => array(),
			'first'           => $items ? (string) $items[0]['item']['published_gmt'] : '',
			'last'            => $items ? (string) $items[ count( $items ) - 1 ]['item']['published_gmt'] : '',
			'skipped_early'   => (int) ( $state['stats']['skipped'] ?? 0 ),
			'blob_count'      => 0,
			'originals_count' => 0,
			'missing_files'   => 0,
			'videos'          => 0,
			'comments'        => 0,
			'photo_links'     => 0,
		);
		foreach ( $items as $entry ) {
			$item = (array) $entry['item'];
			if ( Wall::find( (string) $state['network_key'], (string) $item['remote_post_id'] ) ) {
				++$report['duplicates'];
				continue;
			}
			$kind                       = (string) $item['kind'];
			$report['by_kind'][ $kind ] = (int) ( $report['by_kind'][ $kind ] ?? 0 ) + 1;
			if ( str_starts_with( (string) $item['remote_post_id'], 'facebook-comment:' ) ) {
				++$report['comments'];
			}
			if ( '' !== (string) $item['remote_post_url'] ) {
				++$report['photo_links'];
			}
			foreach ( (array) ( $entry['media'] ?? array() ) as $media ) {
				$uri     = (string) ( $media['uri'] ?? '' );
				$present = 'zip' === $source['type']
					? null !== $zip && '' !== $uri && ! str_contains( $uri, '..' ) && ( false !== $zip->locateName( $uri ) || false !== $zip->locateName( $prefix . $uri ) )
					: is_file( $source['root'] . '/' . $uri );
				if ( $present ) {
					++$report['pictures'];
				} else {
					++$report['missing_files'];
				}
			}
			if ( '' !== (string) ( $entry['link_url'] ?? '' ) && $link_cards ) {
				++$report['link_cards'];
			}
			if ( (int) ( $entry['videos'] ?? 0 ) > 0 ) {
				++$report['videos'];
			}
		}//end foreach
		$zip?->close();
		$report['blob_count'] = $report['pictures'];
		$report['requests']   = $report['link_cards'];

		$report['notes'][] = __( 'Everything is imported published (you review the timeline before it goes live). Comments become replies that name the person you answered: the export does not say which post they were under, so there is no link.', 'flaghoist-log-import' );
		if ( $report['photo_links'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post has a photo, so "View on the platform" points at that photo. The other posts have no address of their own in the export, so that link is left out.', '%d posts have a photo, so "View on the platform" points at the photo. The other posts have no address of their own in the export, so that link is left out.', $report['photo_links'], 'flaghoist-log-import' ),
				$report['photo_links']
			);
		}
		if ( $report['videos'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post had a video: the timeline does not play uploaded videos yet, so it is imported without it.', '%d posts had a video: the timeline does not play uploaded videos yet, so they are imported without it.', $report['videos'], 'flaghoist-log-import' ),
				$report['videos']
			);
		}
		if ( $report['missing_files'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of pictures. */
				_n( '%d picture is not in the export: its post is imported without it.', '%d pictures are not in the export: their posts are imported without them.', $report['missing_files'], 'flaghoist-log-import' ),
				$report['missing_files']
			);
		}
		$report['notes'][] = __( 'This is a profile export: the posts of your Pages are in the Pages’ own exports.', 'flaghoist-log-import' );
		if ( ! $link_cards ) {
			$report['notes'][] = __( 'Link cards are switched off: shared links stay as plain links.', 'flaghoist-log-import' );
		}
		return $report;
	}

	/**
	 * Imports in resumable steps for up to a time budget.
	 *
	 * @param string $id            Job id.
	 * @param int    $budget        Seconds this call may take.
	 * @param bool   $wait_on_limit Unused (no source of rate limits here).
	 * @return array<string, mixed>|WP_Error The job's summary.
	 */
	public static function run( string $id, int $budget = 20, bool $wait_on_limit = false ): array|WP_Error {
		unset( $wait_on_limit );
		$loaded = self::load( $id );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		[ $state, $queue ] = $loaded;
		if ( in_array( $state['status'] ?? '', array( 'done', 'cancelled' ), true ) ) {
			return Job::summary( $state, $queue );
		}

		$source          = self::media_source( $state );
		$cache           = Job::read( $id, 'cache' ) ?? array();
		$items           = array_values( (array) $queue['items'] );
		$state['status'] = 'running';
		$state['cursor'] = (int) ( $state['cursor'] ?? 0 );
		$started         = time();
		$total           = count( $items );

		Wall::begin_batch();
		while ( $state['cursor'] < $total && ( time() - $started ) < $budget ) {
			self::import_one( $id, (array) $items[ $state['cursor'] ], $state, $cache, $source );
			++$state['cursor'];
			// After every post: stopping loses at most the one in progress.
			Job::write( $id, 'state', $state );
		}
		Wall::end_batch();

		if ( $state['cursor'] >= $total ) {
			// The export stays until the person deletes the job.
			$state['status']   = 'done';
			$state['finished'] = time();
		}
		Job::write( $id, 'state', $state );
		return Job::summary( $state, $queue );
	}

	/**
	 * Imports one entry of the queue.
	 *
	 * @param string                            $id     Job id.
	 * @param array<mixed>                      $entry  { item, media, link_url, ref, notes, videos }.
	 * @param array<string, mixed>              $state  Job state.
	 * @param array<mixed>                      $cache  Job cache: pictures already stored, by `facebook:<file name>`.
	 * @param array{type: string, root: string} $source Where the pictures are.
	 * @return void
	 */
	private static function import_one( string $id, array $entry, array &$state, array &$cache, array $source ): void {
		$item = (array) $entry['item'];
		$ref  = (string) $entry['ref'];

		if ( Wall::find( (string) $state['network_key'], (string) $item['remote_post_id'] ) ) {
			$state['stats']['duplicate'] = (int) ( $state['stats']['duplicate'] ?? 0 ) + 1;
			return;
		}
		foreach ( (array) ( $entry['notes'] ?? array() ) as $note ) {
			Common::note( $state, $ref, (string) $note );
		}

		$media_ids = array();
		$text      = Wall::html_to_text( (string) $item['content_html'] );
		$title     = '' !== $text ? wp_trim_words( $text, 8, '…' ) : __( 'Facebook picture', 'flaghoist-log-import' );
		foreach ( array_slice( (array) ( $entry['media'] ?? array() ), 0, self::MAX_PICTURES ) as $m ) {
			$uri = (string) ( $m['uri'] ?? '' );
			$key = 'facebook:' . basename( $uri );
			$had = (int) ( $cache['pictures'][ $key ] ?? 0 );
			if ( $had > 0 && 'attachment' === get_post_type( $had ) ) {
				$media_ids[] = $had;
				continue;
			}
			$bytes = Facebook_Mapper::media_bytes( $source, $uri );
			if ( null === $bytes ) {
				Common::note( $state, $ref, __( 'A picture of this post is not in the export, so it is imported without it.', 'flaghoist-log-import' ) );
				continue;
			}
			$picture = self::store_picture( $bytes, $key, $title, (string) ( $m['alt'] ?? '' ) );
			if ( is_wp_error( $picture ) ) {
				/* translators: %s: reason. */
				Common::note( $state, $ref, sprintf( __( 'A picture could not be kept: %s', 'flaghoist-log-import' ), $picture->get_error_message() ) );
				continue;
			}
			$cache['pictures'][ $key ] = $picture;
			$state['attachments'][]    = $picture;
			$media_ids[]               = $picture;
			// Written at once: a step stopped before the entry is saved still lets Cancel remove the picture, and a
			// resume reuses it instead of storing it again.
			Job::write( $id, 'cache', $cache );
			Job::write( $id, 'state', $state );
		}//end foreach
		if ( $media_ids ) {
			$item['media_ids'] = $media_ids;
		}

		$link_url = (string) ( $entry['link_url'] ?? '' );
		if ( '' !== $link_url && ! empty( $state['options']['link_cards'] ) ) {
			Common::link_card( $item, $link_url, $state, $ref );
		}

		Common::insert( $item, $state, $ref, count( $media_ids ) );
	}

	/**
	 * Puts a picture from the export in the Media Library, marked as an import copy (so it goes with its entry).
	 *
	 * @param string $bytes File content.
	 * @param string $key   `facebook:<file name>` (names the file).
	 * @param string $title Attachment title.
	 * @param string $alt   Alt text, '' for none (the timeline gives one when the entry is saved).
	 * @return int|WP_Error Attachment id.
	 */
	private static function store_picture( string $bytes, string $key, string $title, string $alt ): int|WP_Error {
		return Common::store_picture( $bytes, 'facebook-' . substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', $key ), -12 ), $title, $alt );
	}

	/**
	 * Cancels a job and removes the pictures it copied that no post uses.
	 *
	 * @param string $id Job id.
	 * @return array{removed_pictures: int}|WP_Error
	 */
	public static function cancel( string $id ): array|WP_Error {
		return Job::cancel( $id );
	}

	/**
	 * A job's summary for a progress display.
	 *
	 * @param array<string, mixed> $state Job state.
	 * @param array<string, mixed> $queue Job queue.
	 * @return array<string, mixed>
	 */
	public static function summary( array $state, array $queue ): array {
		return Job::summary( $state, $queue );
	}
}
