<?php
/**
 * Runs an X / Twitter import: prepares a job from an archive (a folder, a .zip, or tweets.js), reports what it would do
 * (dry run), then imports in resumable steps. Same rules as the other runners: only the archive API (through Wall);
 * oldest first; what is already on the timeline is skipped before anything is read or fetched; the state is saved after
 * every post; every problem is listed with its reason; nothing is stamped "now".
 *
 * What is different: the pictures come out of the archive itself (nothing to download), a reply to your own post becomes
 * a thread when its parent is on the timeline, and the link cards (one web request each, plus the Wayback Machine for
 * pages that are gone) are optional because an account with years of links makes them the slow part.
 *
 * The archive stays where it is until the person deletes the job (an uploaded one included).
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
 * X / Twitter import runner.
 */
final class X_Runner {

	/** Most pictures kept for one post (X allows four). */
	public const MAX_PICTURES = 4;

	/**
	 * Prepares a job: reads the archive, checks the account, lists what is in it (nothing is imported yet).
	 *
	 * @param string               $path       A folder, a .zip, or tweets.js.
	 * @param int                  $account_id A Flaghoist Log account (a retired one is fine) on a network with no protocol.
	 * @param bool                 $owns_file  Whether the file belongs to the job (an upload).
	 * @param array<string, mixed> $options    `link_cards` (bool, default true).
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
		// An X archive is chosen by the person (the source), not by a protocol: a network that already has a protocol of
		// its own (Bluesky, LinkedIn...) is somebody else's.
		if ( '' !== (string) ( $network['publisher'] ?? '' ) ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'That account’s network has a protocol of its own (Bluesky, LinkedIn...). Add a network for X / Twitter with the protocol "Other" and an account on it.', 'flaghoist-log-import' ) );
		}

		$archive = X_Mapper::open( $path );
		if ( is_wp_error( $archive ) ) {
			return $archive;
		}
		$user        = $archive['user'];
		$handle      = ltrim( (string) ( $account['handle'] ?? '' ), '@' );
		$network_key = (string) $network['network_key'];
		$mapped      = X_Mapper::map_all(
			$archive['tweets'],
			array(
				'network_key' => $network_key,
				'account_id'  => (int) $account['id'],
				'user_id'     => $user['id'],
				'screen_name' => '' !== $user['screen_name'] ? $user['screen_name'] : $handle,
				'protection'  => $archive['protection'],
			)
		);
		$protection  = $archive['protection'];
		unset( $archive );

		$state = array(
			'id'          => '',
			'source'      => 'x',
			'file'        => $path,
			'owns_file'   => $owns_file,
			'account_id'  => (int) $account['id'],
			'network_key' => $network_key,
			'handle'      => $handle,
			'x_user'      => $user,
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
		if ( $protection ) {
			Common::note( $state, '', __( 'The account was protected at times (its archive says when): the posts made while it was protected, or all of them when it is protected now, are imported as private.', 'flaghoist-log-import' ) );
		}
		if ( ! $mapped['entries'] ) {
			return new WP_Error( 'flaghoist_log_import_empty', __( 'Nothing that can be imported was found in that archive.', 'flaghoist-log-import' ) );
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
	 * Says what the import would do, without reading pictures or fetching anything.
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
		$media       = X_Mapper::media( (string) ( $state['file'] ?? '' ) );
		$names       = $media['files'];
		X_Mapper::close_media( $media );
		$own = array();
		foreach ( $items as $entry ) {
			$own[ (string) $entry['ref'] ] = true;
		}

		$report = array(
			'source'          => 'x',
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
			'retweets'        => 0,
			'private'         => 0,
		);
		foreach ( $items as $entry ) {
			if ( Wall::find( $network_key, (string) $entry['item']['remote_post_id'] ) ) {
				++$report['duplicates'];
				continue;
			}
			self::count_entry( $report, $entry, $own, $names, ! empty( $state['options']['link_cards'] ) );
		}
		arsort( $report['languages'] );
		$report['blob_count'] = $report['pictures'];
		$report['requests']   = $report['link_cards'];

		if ( $report['retweets'] ) {
			$report['notes'][] = __( 'Retweets keep only what the archive kept of the original: its author and the first 140 characters of its text (no picture, no link to the original unless the archive has one).', 'flaghoist-log-import' );
		}
		if ( $report['by_kind']['reply'] ?? 0 ) {
			$report['notes'][] = __( 'A reply keeps the address of the post you answered and its author. The archive does not keep the text of other people’s posts.', 'flaghoist-log-import' );
		}
		if ( $report['videos'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post had a video or an animated GIF: the timeline does not play uploaded videos yet, so the post is imported without it.', '%d posts had a video or an animated GIF: the timeline does not play uploaded videos yet, so they are imported without it.', $report['videos'], 'flaghoist-log-import' ),
				$report['videos']
			);
		}
		if ( $report['missing_files'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of pictures. */
				_n( '%d picture is not in the archive: its post is imported without it.', '%d pictures are not in the archive: their posts are imported without them.', $report['missing_files'], 'flaghoist-log-import' ),
				$report['missing_files']
			);
		}
		if ( empty( $state['options']['link_cards'] ) ) {
			$report['notes'][] = __( 'Link cards are switched off: shared links stay as plain links.', 'flaghoist-log-import' );
		}
		if ( $report['private'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post was made while the account was protected (or it is protected now): it is imported as private.', '%d posts were made while the account was protected (or it is protected now): they are imported as private.', $report['private'], 'flaghoist-log-import' ),
				$report['private']
			);
		}
		return $report;
	}

	/**
	 * Counts one entry that is not on the timeline yet into the dry run's report.
	 *
	 * @param array<string, mixed> $report     Report.
	 * @param array<string, mixed> $entry      Queue entry.
	 * @param array<string, true>  $own        Ids of the posts in this archive.
	 * @param array<string, mixed> $names      Files in the archive's tweets_media folder (name → where).
	 * @param bool                 $link_cards Whether link cards are built.
	 * @return void
	 */
	private static function count_entry( array &$report, array $entry, array $own, array $names, bool $link_cards ): void {
		$item   = (array) $entry['item'];
		$kind   = (string) $item['kind'];
		$parent = (string) ( $entry['self_parent'] ?? '' );
		if ( '' !== $parent && isset( $own[ $parent ] ) ) {
			// A thread: a post with its parent.
			++$report['self_threads'];
			$kind = 'thread';
		}
		$report['by_kind'][ $kind ] = ( $report['by_kind'][ $kind ] ?? 0 ) + 1;
		foreach ( array_merge( (array) $entry['media'], (array) $entry['quoted_media'] ) as $media ) {
			if ( isset( $names[ (string) $media['file'] ] ) ) {
				++$report['pictures'];
			} else {
				++$report['missing_files'];
			}
		}
		$report['link_cards'] += ( $link_cards && '' !== (string) $entry['link_url'] ) ? 1 : 0;
		$report['retweets']   += 'repost' === $item['kind'] ? 1 : 0;
		$report['private']    += 'private' === ( $item['status'] ?? '' ) ? 1 : 0;
		$report['videos']     += (int) ( $entry['videos'] ?? 0 ) > 0 ? 1 : 0;
		if ( ! empty( $item['language'] ) ) {
			$language                         = (string) $item['language'];
			$report['languages'][ $language ] = ( $report['languages'][ $language ] ?? 0 ) + 1;
		}
	}

	/**
	 * Imports in resumable steps for up to a time budget.
	 *
	 * @param string $id            Job id.
	 * @param int    $budget        Seconds this call may take.
	 * @param bool   $wait_on_limit Unused (nothing here is rate limited in a way worth waiting for).
	 * @return array<string, mixed>|WP_Error The job's state summary.
	 */
	public static function run( string $id, int $budget = 20, bool $wait_on_limit = false ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the shared runner signature.
		$state = Job::read( $id, 'state' );
		$queue = Job::read( $id, 'queue' );
		if ( ! $state || ! $queue ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		if ( in_array( $state['status'] ?? '', array( 'done', 'cancelled' ), true ) ) {
			return Job::summary( $state, $queue );
		}

		$items           = self::items( $queue );
		$media           = X_Mapper::media( (string) ( $state['file'] ?? '' ) );
		$cache           = Job::read( $id, 'cache' ) ?? array();
		$state['status'] = 'running';
		$started         = time();
		$total           = count( $items );

		Wall::begin_batch();
		try {
			while ( (int) $state['cursor'] < $total && ( time() - $started ) < $budget ) {
				self::import_one( $id, $items[ (int) $state['cursor'] ], $state, $cache, $media );
				$state['cursor'] = (int) $state['cursor'] + 1;
				// After every post: stopping loses at most the one in progress.
				Job::write( $id, 'cache', $cache );
				Job::write( $id, 'state', $state );
			}
		} finally {
			Wall::end_batch();
			X_Mapper::close_media( $media );
		}

		if ( (int) $state['cursor'] >= $total ) {
			$state['status']   = 'done';
			$state['finished'] = time();
		}
		Job::write( $id, 'state', $state );
		return Job::summary( $state, $queue );
	}

	/**
	 * Imports one post of the queue.
	 *
	 * @param string               $id    Job id.
	 * @param array<string, mixed> $entry { item, media, quoted_media, link_url, self_parent, ref, notes, videos }.
	 * @param array<string, mixed> $state Job state.
	 * @param array<mixed>         $cache Job cache (pictures already kept).
	 * @param array<string, mixed> $media The archive's pictures, from X_Mapper::media().
	 * @return void
	 * @phpstan-param array{type: string, zip: \ZipArchive|null, files: array<string, int|string>} $media
	 */
	private static function import_one( string $id, array $entry, array &$state, array &$cache, array $media ): void {
		$item        = (array) $entry['item'];
		$ref         = (string) $entry['ref'];
		$network_key = (string) $state['network_key'];

		if ( Wall::find( $network_key, (string) $item['remote_post_id'] ) ) {
			$state['stats']['duplicate'] = (int) ( $state['stats']['duplicate'] ?? 0 ) + 1;
			return;
		}
		foreach ( (array) $entry['notes'] as $note ) {
			Common::note( $state, $ref, (string) $note );
		}

		// A reply to your own earlier post, which is on the timeline, is a thread (a post with its parent), as on
		// Bluesky.
		$self_parent = (string) ( $entry['self_parent'] ?? '' );
		if ( '' !== $self_parent ) {
			$parent = Wall::find( $network_key, $self_parent );
			if ( $parent ) {
				$item['kind']           = 'post';
				$item['parent_post_id'] = $parent;
				unset( $item['reference_url'], $item['quoted'] );
			} else {
				Common::note( $state, $ref, __( 'It answered one of your own posts that is not on the timeline (deleted, or not in this archive), so it is kept as a reply.', 'flaghoist-log-import' ) );
			}
		}

		$media_ids = self::pictures( $id, (array) $entry['media'], $item, $state, $cache, $media );
		if ( $media_ids ) {
			$item['media_ids'] = $media_ids;
		}
		if ( ! empty( $entry['quoted_media'] ) && isset( $item['quoted'] ) && is_array( $item['quoted'] ) ) {
			$quoted_ids = self::pictures( $id, (array) $entry['quoted_media'], $item, $state, $cache, $media );
			if ( $quoted_ids ) {
				$item['quoted']['image_ids'] = $quoted_ids;
			}
		}

		$link_url = (string) $entry['link_url'];
		if ( '' !== $link_url && ! empty( $state['options']['link_cards'] ) ) {
			Common::link_card( $item, $link_url, $state, $ref );
		}

		Common::insert( $item, $state, $ref, count( $media_ids ) );
	}

	/**
	 * Copies a post's pictures from the archive into the Media Library (a picture kept before in this job is reused).
	 * The job's state and cache are written right after each new copy, so a step stopped before the post is inserted
	 * leaves no picture that Cancel cannot find, and the resume reuses it.
	 *
	 * @param string               $id    Job id.
	 * @param array<mixed>         $files { file, alt } of each.
	 * @param array<string, mixed> $item  The post's item (for the title).
	 * @param array<string, mixed> $state Job state.
	 * @param array<mixed>         $cache Job cache.
	 * @param array<string, mixed> $media The archive's pictures, from X_Mapper::media().
	 * @return list<int> Attachment ids.
	 * @phpstan-param array{type: string, zip: \ZipArchive|null, files: array<string, int|string>} $media
	 */
	private static function pictures( string $id, array $files, array $item, array &$state, array &$cache, array $media ): array {
		$ids   = array();
		$ref   = (string) ( $item['remote_post_id'] ?? '' );
		$text  = trim( Wall::html_to_text( (string) ( $item['content_html'] ?? '' ) ) );
		$title = '' !== $text ? wp_trim_words( $text, 8, '…' ) : __( 'X picture', 'flaghoist-log-import' );
		foreach ( array_slice( array_filter( $files, 'is_array' ), 0, self::MAX_PICTURES ) as $m ) {
			$file = (string) ( $m['file'] ?? '' );
			$key  = 'x:' . $file;
			$kept = (int) ( $cache['pictures'][ $key ] ?? 0 );
			if ( $kept > 0 && 'attachment' === get_post_type( $kept ) ) {
				$ids[] = $kept;
				continue;
			}
			$bytes = X_Mapper::media_bytes( $media, $file );
			$new   = null === $bytes ? null : Common::store_picture( $bytes, 'x-' . pathinfo( $file, PATHINFO_FILENAME ), $title, (string) ( $m['alt'] ?? '' ) );
			if ( null === $new ) {
				Common::note( $state, $ref, __( 'A picture of this post is not in the archive, so it is imported without it.', 'flaghoist-log-import' ) );
				continue;
			}
			if ( is_wp_error( $new ) ) {
				/* translators: %s: reason. */
				Common::note( $state, $ref, sprintf( __( 'A picture could not be kept: %s', 'flaghoist-log-import' ), $new->get_error_message() ) );
				continue;
			}
			$cache['pictures'][ $key ] = $new;
			$state['attachments'][]    = $new;
			$ids[]                     = $new;
			Job::write( $id, 'state', $state );
			Job::write( $id, 'cache', $cache );
		}//end foreach
		return $ids;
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
