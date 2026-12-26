<?php
/**
 * Runs a LinkedIn import: prepares a job from an export (a .zip, or one CSV), reports what it would do (dry run), then
 * imports in resumable steps. Same rules as the other runners: only Flaghoist Log's archive API (through Wall); posts go
 * in oldest first; what is already on the timeline is skipped before anything is downloaded; the state is saved after
 * every item; every problem is listed with its reason; nothing is stamped "now"; what was not public on LinkedIn does
 * not become public here.
 *
 * Differences from Bluesky: the export is small and holds everything, so the mapped posts are kept in the job; the
 * pictures and link cards come from the web (the export only has their addresses, LinkedIn's picture addresses expire,
 * so a missing picture is a note, never a failed post). The uploaded export stays with the job until the person deletes
 * the job.
 *
 * What the export leaves out is read from LinkedIn's PUBLIC pages (Linkedin_Reader, option `linkedin_pages`, on by
 * default): your own post's page (its picture, the post it quoted or reposted, whether it showed a link card), the page
 * of the post a comment answered or a repost shared (a copy: author, text, picture), and the real address behind every
 * `lnkd.in` link. A page that cannot be read leaves the entry as the export has it (the address is kept) and says so.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * LinkedIn import runner.
 */
final class Linkedin_Runner {

	/** Most pictures kept for one post. */
	public const MAX_PICTURES = 4;

	/**
	 * Prepares a job: reads the file, checks the account, lists what is in it (nothing is imported yet).
	 *
	 * @param string               $path       Path of the export (.zip) or of one of its CSV files.
	 * @param int                  $account_id A Flaghoist Log account on a LinkedIn-type network (a retired one is fine).
	 * @param bool                 $owns_file  Whether the file belongs to the job (an upload, kept until the job is deleted).
	 * @param array<string, mixed> $options    `link_cards` (bool, default true), `linkedin_pages` (bool, default true).
	 * @return string|WP_Error The job id.
	 */
	public static function prepare( string $path, int $account_id, bool $owns_file = false, array $options = array() ) {
		if ( ! Wall::available() ) {
			return new WP_Error( 'flaghoist_log_import_no_wall', __( 'Flaghoist Log must be active: this importer writes through its archive API.', 'flaghoist-log-import' ) );
		}
		$account = Wall::account( $account_id );
		$network = $account ? Wall::network_of( $account ) : null;
		if ( ! $account || ! $network ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'That account does not exist.', 'flaghoist-log-import' ) );
		}
		// Which protocol code runs is decided by the network's publisher, never its key or label.
		if ( 'linkedin' !== ( $network['publisher'] ?? '' ) ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'That account is not on a LinkedIn-type network (its network’s protocol must be LinkedIn).', 'flaghoist-log-import' ) );
		}

		$files = Linkedin_Mapper::read_files( $path );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$network_key = (string) $network['network_key'];
		$mapped      = Linkedin_Mapper::map_export(
			$files,
			array(
				'network_key' => $network_key,
				'account_id'  => (int) $account['id'],
			)
		);

		$state = array(
			'id'          => '',
			'source'      => 'linkedin',
			'file'        => $path,
			'owns_file'   => $owns_file,
			'account_id'  => (int) $account['id'],
			'network_key' => $network_key,
			'handle'      => (string) ( $account['handle'] ?? '' ),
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
			'ignored'     => $mapped['ignored'],
			'options'     => array(
				'link_cards'     => ! isset( $options['link_cards'] ) || (bool) $options['link_cards'],
				'linkedin_pages' => ! isset( $options['linkedin_pages'] ) || (bool) $options['linkedin_pages'],
			),
		);
		foreach ( $mapped['problems'] as $problem ) {
			Job::add( $state, 'problems', $problem );
		}
		foreach ( $mapped['notes'] as $note ) {
			Common::note( $state, '', $note );
		}
		if ( ! $mapped['entries'] ) {
			$message = __( 'Nothing that can be imported was found in that file.', 'flaghoist-log-import' );
			return new WP_Error( 'flaghoist_log_import_empty', $mapped['notes'] ? $message . ' ' . $mapped['notes'][0] : $message );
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
	 * The queue's entries.
	 *
	 * @param array<mixed> $queue Job queue.
	 * @return list<array<string, mixed>>
	 */
	private static function items( array $queue ): array {
		return array_values( array_filter( (array) ( $queue['items'] ?? array() ), 'is_array' ) );
	}

	/**
	 * Says what the import would do, without downloading or writing anything.
	 *
	 * @param string $id Job id.
	 * @return array<string, mixed>|WP_Error Counts and lists (the same keys as the other reports).
	 */
	public static function dry_run( string $id ) {
		$state = Job::read( $id, 'state' );
		$queue = Job::read( $id, 'queue' );
		if ( ! $state || ! $queue ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}

		$items       = self::items( $queue );
		$network_key = (string) $state['network_key'];
		$report      = array(
			'source'          => 'linkedin',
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
			'private'         => 0,
		);
		$pages       = self::pages( $state );
		$originals   = array();
		$short       = array();
		$own         = 0;
		foreach ( $items as $entry ) {
			$item = (array) $entry['item'];
			// Already on the timeline: nothing of it would be downloaded.
			if ( Wall::find( $network_key, (string) $item['remote_post_id'] ) ) {
				++$report['duplicates'];
				continue;
			}
			if ( $pages ) {
				self::count_pages( $entry, $own, $originals, $short );
			}
			$kind                       = (string) $item['kind'];
			$report['by_kind'][ $kind ] = ( $report['by_kind'][ $kind ] ?? 0 ) + 1;
			$report['pictures']        += count( (array) $entry['media_urls'] );
			$report['link_cards']      += '' !== (string) $entry['link_url'] ? 1 : 0;
			$report['private']         += 'private' === $item['status'] ? 1 : 0;
			foreach ( (array) $entry['notes'] as $note ) {
				$report['notes'][] = (string) $note;
			}
		}
		foreach ( (array) ( $state['notes'] ?? array() ) as $note ) {
			$report['notes'][] = (string) ( $note['text'] ?? '' );
		}
		$report['originals_count'] = count( $originals );
		$report['linkedin_pages']  = $own + count( $originals ) + count( $short );
		$report['blob_count']      = $report['pictures'];
		$report['requests']        = $report['pictures'] + $report['link_cards'] + $report['linkedin_pages'];
		if ( $pages && $report['linkedin_pages'] ) {
			$report['notes'][] = sprintf(
				/* translators: 1: own posts, 2: other people's posts, 3: short links. */
				__( 'LinkedIn’s public pages will be read (no login): %1$d of your own posts (their pictures and the posts they quoted), %2$d posts you answered or reposted (a copy of each), %3$d lnkd.in links (the real address). The copies of the originals’ own lnkd.in links add a few more.', 'flaghoist-log-import' ),
				$own,
				count( $originals ),
				count( $short )
			);
		}
		if ( $report['private'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post was not public on LinkedIn: it is imported as private (only you can see it) and is not published.', '%d posts were not public on LinkedIn: they are imported as private (only you can see them) and are not published.', $report['private'], 'flaghoist-log-import' ),
				$report['private']
			);
		}
		$ignored = (int) ( $state['ignored'] ?? 0 );
		if ( $ignored ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of files. */
				_n( '%d other file in the export (a document, a profile or cover photo) is not a post and was left out.', '%d other files in the export (documents, profile or cover photos) are not posts and were left out.', $ignored, 'flaghoist-log-import' ),
				$ignored
			);
		}
		$report['notes'] = array_values( array_unique( $report['notes'] ) );
		return $report;
	}

	/**
	 * Counts the LinkedIn pages an entry would read: its own page, the original it answers or shares, its short links.
	 *
	 * @param array<string, mixed> $entry     Queue entry.
	 * @param int                  $own       Own pages so far.
	 * @param array<string, true>  $originals Originals' addresses so far.
	 * @param array<string, true>  $short     Short links so far.
	 * @return void
	 */
	private static function count_pages( array $entry, int &$own, array &$originals, array &$short ): void {
		$own      += ! empty( $entry['own_page'] ) ? 1 : 0;
		$reference = (string) ( $entry['item']['reference_url'] ?? '' );
		if ( 'original' === ( $entry['fetch'] ?? '' ) && '' !== $reference ) {
			$originals[ $reference ] = true;
		}
		if ( ! empty( $entry['text'] ) && preg_match_all( '#https?://lnkd\.in/[A-Za-z0-9_-]+#i', (string) $entry['text'], $m ) ) {
			foreach ( $m[0] as $link ) {
				$short[ $link ] = true;
			}
		}
	}

	/**
	 * Imports in resumable steps for up to a time budget.
	 *
	 * @param string $id            Job id.
	 * @param int    $budget        Seconds this call may take.
	 * @param bool   $wait_on_limit Wait out LinkedIn's "later" here (the command line) instead of pausing the job.
	 * @return array<string, mixed>|WP_Error The job's state summary.
	 */
	public static function run( string $id, int $budget = 20, bool $wait_on_limit = false ) {
		$state = Job::read( $id, 'state' );
		$queue = Job::read( $id, 'queue' );
		if ( ! $state || ! $queue ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		if ( in_array( $state['status'] ?? '', array( 'done', 'cancelled' ), true ) ) {
			return Job::summary( $state, $queue );
		}
		$paused_until = (int) ( $state['paused_until'] ?? 0 );
		if ( 'paused' === ( $state['status'] ?? '' ) && $paused_until > time() ) {
			if ( ! $wait_on_limit ) {
				return Job::summary( $state, $queue );
			}
			sleep( min( 3600, $paused_until - time() ) );
		}

		$items           = self::items( $queue );
		$cache           = Job::read( $id, 'cache' ) ?? array();
		$state['status'] = 'running';
		unset( $state['paused_until'], $state['pause_reason'] );
		$started = time();
		$total   = count( $items );

		Wall::begin_batch();
		try {
			while ( (int) $state['cursor'] < $total && ( time() - $started ) < $budget ) {
				$later = self::import_one( $items[ (int) $state['cursor'] ], $state, $cache );
				Job::write( $id, 'cache', $cache );
				// LinkedIn asked to wait: the cursor stays on this entry.
				if ( $later ) {
					$wait = (int) ( $later->get_error_data()['retry_after'] ?? 60 );
					if ( $wait_on_limit ) {
						Job::write( $id, 'state', $state );
						sleep( min( 3600, $wait ) );
						continue;
					}
					$state['status']       = 'paused';
					$state['paused_until'] = time() + $wait;
					$state['pause_reason'] = $later->get_error_message();
					break;
				}
				$state['cursor'] = (int) $state['cursor'] + 1;
				// After every item: stopping loses at most the one in progress.
				Job::write( $id, 'state', $state );
			}//end while
		} finally {
			Wall::end_batch();
		}//end try

		if ( (int) $state['cursor'] >= $total ) {
			$state['status']   = 'done';
			$state['finished'] = time();
		}
		Job::write( $id, 'state', $state );
		return Job::summary( $state, $queue );
	}

	/**
	 * Whether the job reads LinkedIn's public pages.
	 *
	 * @param array<string, mixed> $state Job state.
	 * @return bool
	 */
	private static function pages( array $state ): bool {
		return ! isset( $state['options']['linkedin_pages'] ) || (bool) $state['options']['linkedin_pages'];
	}

	/**
	 * What a public page says, in the shape of the copy of an original post (its pictures copied, its lnkd.in links
	 * expanded).
	 *
	 * @param array<string, mixed> $post  From Linkedin_Reader::post() (or its `shared` part).
	 * @param string               $url   The original's address ('' when the page does not give it: a reshare's own page).
	 * @param array<mixed>         $cache Job cache.
	 * @param array<string, mixed> $state Job state.
	 * @param string               $ref   The entry, for notes.
	 * @return array<string, mixed>|WP_Error Linkedin_Reader::LATER when LinkedIn asked to wait.
	 */
	public static function copy_of( array $post, string $url, array &$cache, array &$state, string $ref ) {
		$text = Linkedin_Reader::expand_text( (string) ( $post['text'] ?? '' ), $cache, $state );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$created   = array();
		$image_url = (string) ( $post['image_url'] ?? '' );
		$images    = ! empty( $post['images'] ) && is_array( $post['images'] ) ? $post['images'] : ( '' !== $image_url ? array( array( 'url' => $image_url ) ) : array() );
		$snapshot  = array(
			'url'           => $url,
			'author_name'   => (string) ( $post['author_name'] ?? '' ),
			'author_url'    => (string) ( $post['author_url'] ?? '' ),
			'published_gmt' => Wall::normalize_date( $post['published_gmt'] ?? '' ),
			'content_html'  => Common::text_to_blocks( $text ),
			'images'        => $images,
		);
		return Common::quoted_for_api( $snapshot, $cache, $created, $state, $ref );
	}

	/**
	 * The first address in a text that is not LinkedIn's own.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	private static function first_outside_link( string $text ): string {
		if ( preg_match_all( '#https?://[^\s<>"]+#i', $text, $m ) ) {
			foreach ( $m[0] as $url ) {
				$url  = rtrim( $url, '.,;:!?\'")]}' );
				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
				if ( '' !== $host && ! preg_match( '/(^|\.)(linkedin\.com|lnkd\.in)$/', $host ) ) {
					return $url;
				}
			}
		}
		return '';
	}

	/**
	 * Fills in, from LinkedIn's public pages, what the export leaves out. Changes the entry and its item in place.
	 *
	 * @param array<string, mixed> $entry The queue entry.
	 * @param array<string, mixed> $item  Its archive item.
	 * @param array<string, mixed> $state Job state.
	 * @param array<mixed>         $cache Job cache.
	 * @return bool|WP_Error False when the entry has nothing left to import (a repost whose original could not be read);
	 *                       Linkedin_Reader::LATER when LinkedIn asked to wait.
	 */
	private static function read_pages( array &$entry, array &$item, array &$state, array &$cache ) {
		$ref = (string) $entry['ref'];

		// Your own post's page (read once, not kept): its picture, the post it quoted or reposted (when the export does
		// not say), its link card.
		$own     = null;
		$own_url = (string) ( $item['remote_post_url'] ?? '' );
		if ( ! empty( $entry['own_page'] ) && '' !== $own_url ) {
			$own = Linkedin_Reader::post( $own_url, $cache, $state, false );
			if ( is_wp_error( $own ) && Linkedin_Reader::LATER === $own->get_error_code() ) {
				return $own;
			}
			$own = is_wp_error( $own ) ? null : $own;
		}
		$text = (string) ( $entry['text'] ?? '' );
		if ( $own && ! empty( $own['shared'] ) && is_array( $own['shared'] ) && 'original' !== ( $entry['fetch'] ?? '' ) ) {
			// On a reshare's page the picture is the ORIGINAL's (LinkedIn adds none of yours to a reshare): it goes with
			// the copy.
			$shared = $own['shared'];
			if ( '' === (string) ( $shared['image_url'] ?? '' ) ) {
				$shared['image_url'] = (string) ( $own['image_url'] ?? '' );
				$shared['images']    = (array) ( $own['images'] ?? array() );
			}
			$copy = self::copy_of( $shared, '', $cache, $state, $ref );
			if ( is_wp_error( $copy ) ) {
				return $copy;
			}
			$item['kind']   = '' !== trim( $text ) ? 'quote' : 'repost';
			$item['quoted'] = $copy;
		} elseif ( 'repost' === $item['kind'] && empty( $item['reference_url'] ) ) {
			// A repost the export does not say of what, and its page could not tell either.
			return false;
		} elseif ( $own && '' !== (string) ( $own['image_url'] ?? '' ) && empty( $entry['media_urls'] ) ) {
			$entry['media_urls'] = array();
			$images              = ! empty( $own['images'] ) && is_array( $own['images'] ) ? $own['images'] : array( array( 'url' => (string) $own['image_url'] ) );
			foreach ( $images as $image ) {
				$entry['media_urls'][]                         = (string) $image['url'];
				$entry['media_alts'][ (string) $image['url'] ] = (string) ( $image['alt'] ?? '' );
			}
		}//end if

		$links = self::expand_links( $entry, $item, $text, $own, $state, $cache );
		return true === $links ? self::read_original( $entry, $item, $state, $cache ) : $links;
	}

	/**
	 * The real addresses behind the entry's lnkd.in links, and the link card LinkedIn showed for a link in the words
	 * (the export's SharedUrl is empty then).
	 *
	 * @param array<string, mixed>      $entry The queue entry.
	 * @param array<string, mixed>      $item  Its archive item.
	 * @param string                    $text  Its words.
	 * @param array<string, mixed>|null $own   Its own page, when read.
	 * @param array<string, mixed>      $state Job state.
	 * @param array<mixed>              $cache Job cache.
	 * @return true|WP_Error Linkedin_Reader::LATER when LinkedIn asked to wait.
	 */
	private static function expand_links( array &$entry, array &$item, string $text, ?array $own, array &$state, array &$cache ) {
		if ( '' !== $text && preg_match( '#https?://lnkd\.in/#i', $text ) ) {
			$text = Linkedin_Reader::expand_text( $text, $cache, $state );
			if ( is_wp_error( $text ) ) {
				return $text;
			}
			$item['content_html'] = Common::text_to_blocks( $text );
		}
		$link_url = (string) $entry['link_url'];
		if ( Wall::linkedin_is_short_link( $link_url ) ) {
			$real = Linkedin_Reader::expand( $link_url, $cache, $state );
			if ( is_wp_error( $real ) && Linkedin_Reader::LATER === $real->get_error_code() ) {
				return $real;
			}
			$entry['link_url'] = is_string( $real ) && '' !== $real ? $real : $link_url;
		}
		if ( '' === (string) $entry['link_url'] && $own && ! empty( $own['link_card'] ) ) {
			$entry['link_url'] = self::first_outside_link( $text );
		}
		return true;
	}

	/**
	 * The post a comment answered, or a repost or quote shared: a copy. A comment on a post LinkedIn does not show
	 * without logging in becomes private, for review on the timeline: it may have been made in a closed group or on a
	 * connections-only post.
	 *
	 * @param array<string, mixed> $entry The queue entry.
	 * @param array<string, mixed> $item  Its archive item.
	 * @param array<string, mixed> $state Job state.
	 * @param array<mixed>         $cache Job cache.
	 * @return true|WP_Error Linkedin_Reader::LATER when LinkedIn asked to wait.
	 */
	private static function read_original( array $entry, array &$item, array &$state, array &$cache ) {
		$ref       = (string) $entry['ref'];
		$reference = (string) ( $item['reference_url'] ?? '' );
		if ( 'original' !== ( $entry['fetch'] ?? '' ) || ! Linkedin_Mapper::is_linkedin_post( $reference ) ) {
			return true;
		}
		$original = Linkedin_Reader::post( $reference, $cache, $state );
		if ( is_wp_error( $original ) && Linkedin_Reader::LATER === $original->get_error_code() ) {
			return $original;
		}
		if ( is_wp_error( $original ) && 'reply' === $item['kind'] && Linkedin_Reader::NOT_PUBLIC === $original->get_error_code() ) {
			$item['status'] = 'private';
			// Stored for Flaghoist Log, which puts an entry whose reason starts with "Unknown" in its review queue: not translated.
			$item['audience'] = 'Unknown (LinkedIn: the post it answers is not public)';
			Common::note( $state, $ref, __( 'The post it answers is not public on LinkedIn (or was deleted): imported as private, for you to review.', 'flaghoist-log-import' ) );
			return true;
		}
		if ( is_wp_error( $original ) ) {
			/* translators: %s: why. */
			Common::note( $state, $ref, sprintf( __( 'The post it answers or shares could not be read (%s): its address is kept.', 'flaghoist-log-import' ), $original->get_error_message() ) );
			return true;
		}
		// A repost's page led to the post it shared: the copy is that post's, at its own address.
		$copy = self::copy_of( $original, ! empty( $original['via'] ) ? (string) $original['via'] : $reference, $cache, $state, $ref );
		if ( is_wp_error( $copy ) ) {
			return $copy;
		}
		$item['quoted'] = $copy;
		return true;
	}

	/**
	 * Lists an entry that is not imported.
	 *
	 * @param array<string, mixed> $state Job state.
	 * @param string               $ref   The entry.
	 * @param string               $text  Why.
	 * @return void
	 */
	private static function skip( array &$state, string $ref, string $text ): void {
		$state['stats']['skipped'] = (int) ( $state['stats']['skipped'] ?? 0 ) + 1;
		Job::add(
			$state,
			'problems',
			array(
				'ref'  => $ref,
				'kind' => 'skipped',
				'text' => $text,
			)
		);
	}

	/**
	 * Imports one entry of the queue.
	 *
	 * @param array<string, mixed> $entry { item, media_urls, link_url, ref, notes, text?, fetch?, own_page? }.
	 * @param array<string, mixed> $state Job state.
	 * @param array<mixed>         $cache Job cache.
	 * @return WP_Error|null Linkedin_Reader::LATER when LinkedIn asked to wait (nothing was written for the entry).
	 */
	private static function import_one( array $entry, array &$state, array &$cache ): ?WP_Error {
		$item = (array) $entry['item'];
		$ref  = (string) $entry['ref'];

		if ( Wall::find( (string) $state['network_key'], (string) $item['remote_post_id'] ) ) {
			$state['stats']['duplicate'] = (int) ( $state['stats']['duplicate'] ?? 0 ) + 1;
			return null;
		}

		$read = self::pages( $state ) ? self::read_pages( $entry, $item, $state, $cache ) : true;
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		if ( false === $read ) {
			self::skip( $state, $ref, __( 'A repost: the export does not say of what, and its LinkedIn page could not be read.', 'flaghoist-log-import' ) );
			return null;
		}
		if ( ! self::pages( $state ) && 'repost' === $item['kind'] && empty( $item['reference_url'] ) ) {
			self::skip( $state, $ref, __( 'A repost: the export does not say of what (reading LinkedIn’s pages is off).', 'flaghoist-log-import' ) );
			return null;
		}

		foreach ( (array) $entry['notes'] as $note ) {
			Common::note( $state, $ref, (string) $note );
		}
		if ( 'private' === ( $entry['item']['status'] ?? '' ) ) {
			Common::note( $state, $ref, __( 'It was not public on LinkedIn: imported as private, so the import does not publish it.', 'flaghoist-log-import' ) );
		}

		// Pictures: LinkedIn's addresses expire, so a picture that cannot be fetched is a note and the post still goes in.
		$media_ids = array();
		$alts      = (array) ( $entry['media_alts'] ?? array() );
		foreach ( array_slice( (array) $entry['media_urls'], 0, self::MAX_PICTURES ) as $url ) {
			$url = (string) $url;
			$id  = self::picture( $url, $item, $state, (string) ( $alts[ $url ] ?? '' ) );
			if ( is_wp_error( $id ) ) {
				Common::note(
					$state,
					$ref,
					sprintf(
						/* translators: %s: why the picture could not be kept. */
						__( 'A picture could not be copied (LinkedIn’s picture addresses expire): %s', 'flaghoist-log-import' ),
						$id->get_error_message()
					)
				);
				continue;
			}
			$media_ids[] = $id;
		}
		if ( $media_ids ) {
			$item['media_ids'] = $media_ids;
		}

		// The link the post shared: its card, with the Wayback Machine as the fallback for a page that is gone (as of the
		// post's date).
		$link_url = (string) $entry['link_url'];
		if ( '' !== $link_url && ( ! isset( $state['options']['link_cards'] ) || $state['options']['link_cards'] ) ) {
			Common::link_card( $item, $link_url, $state, $ref );
		}

		Common::insert( $item, $state, $ref, count( $media_ids ) );
		return null;
	}

	/**
	 * Copies one picture into the Media Library (a picture copied before from the same address is reused).
	 *
	 * @param string               $url   Its address.
	 * @param array<string, mixed> $item  The post's archive item (for the title).
	 * @param array<string, mixed> $state Job state (the attachment is recorded for cancel).
	 * @param string               $alt   Its alt text on LinkedIn ('' for none: the timeline then gives its default).
	 * @return int|WP_Error Attachment id.
	 */
	private static function picture( string $url, array $item, array &$state, string $alt = '' ) {
		$text = trim( Wall::html_to_text( (string) ( $item['content_html'] ?? '' ) ) );
		$id   = Wall::copy_picture( $url, '' !== $text ? wp_trim_words( $text, 8, '…' ) : __( 'LinkedIn picture', 'flaghoist-log-import' ), $alt );
		if ( ! is_wp_error( $id ) ) {
			$state['attachments'][] = $id;
		}
		return $id;
	}

	/**
	 * Cancels a job and removes the pictures it copied that no post uses.
	 *
	 * @param string $id Job id.
	 * @return array{removed_pictures: int}|WP_Error
	 */
	public static function cancel( string $id ) {
		return Job::cancel( $id );
	}

	/**
	 * A short summary of a job for a progress display.
	 *
	 * @param array<string, mixed> $state Job state.
	 * @param array<string, mixed> $queue Job queue.
	 * @return array<string, mixed>
	 */
	public static function summary( array $state, array $queue ): array {
		return Job::summary( $state, $queue );
	}
}
