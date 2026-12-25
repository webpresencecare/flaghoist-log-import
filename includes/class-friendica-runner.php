<?php
/**
 * Runs a Friendica import (the account backup, see Friendica_Mapper): prepares a job, reports what it would do (dry
 * run), then imports in resumable steps through the archive API (Wall), like the other runners.
 *
 * What is different: the backup holds the posts the account boosted or answered, so their copies come from the file
 * itself; only an original that is missing from it is looked up on its server (public, read only, Mastodon_Resolver).
 * Pictures are addresses in the BBCode (no picture files are in a backup) and are copied from the web. The backup's
 * first line (the account, with its password hash) is never decoded.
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
 * Friendica import runner.
 */
final class Friendica_Runner {

	/** Most pictures kept for one post. */
	public const MAX_PICTURES = 4;

	/** Bytes read from the start of the file to find its first line. */
	private const HEADER_BYTES = 1048576;

	/**
	 * Prepares a job: reads the backup, checks the account, lists what is in it (nothing is imported yet).
	 *
	 * @param string               $path       The backup file.
	 * @param int                  $account_id A Flaghoist Log account on a Fediverse network whose handle is `user@server` of the backup's server.
	 * @param bool                 $owns_file  Whether the file belongs to the job (an upload, kept until the job is deleted).
	 * @param array<string, mixed> $options    `link_cards` (bool, default true), `reposts` (bool, default true: the boosts).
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
		if ( 'fediverse' !== ( $network['publisher'] ?? '' ) ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'A Friendica backup goes onto an account of a network whose protocol is Fediverse.', 'flaghoist-log-import' ) );
		}
		$handle = strtolower( ltrim( trim( (string) ( $account['handle'] ?? '' ) ), '@' ) );
		if ( 1 !== preg_match( '/^([^@\s]+)@([^@\s]+)$/', $handle, $parts ) ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'Give the account its handle (profile-name@server.example) first, on the Accounts screen: it tells the account’s own posts from the others in the backup.', 'flaghoist-log-import' ) );
		}

		// The server, from the first line only (read as text: that line also holds the password hash), before reading
		// the big rest.
		$first = is_file( $path ) && is_readable( $path ) ? (string) file_get_contents( $path, false, null, 0, self::HEADER_BYTES ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the start of the person's own file.
		$cut   = strpos( $first, "\n" );
		$line  = false === $cut ? $first : substr( $first, 0, $cut );
		unset( $first );
		$header = Friendica_Mapper::header( $line );
		unset( $line );
		if ( ! $header ) {
			return new WP_Error( 'flaghoist_log_import_not_friendica', __( 'That does not look like a Friendica account backup (its first line names no server).', 'flaghoist-log-import' ) );
		}
		$host = strtolower( (string) wp_parse_url( $header['baseurl'], PHP_URL_HOST ) );
		if ( $host !== $parts[2] ) {
			return new WP_Error(
				'flaghoist_log_import_account',
				/* translators: 1: the backup's server, 2: the chosen account's handle. */
				sprintf( __( 'This backup comes from %1$s, but the account you chose is @%2$s. Choose the account on that server.', 'flaghoist-log-import' ), $host, $handle )
			);
		}
		$profile = $header['baseurl'] . '/profile/' . $parts[1];

		$read = Friendica_Mapper::read( $path, $profile );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		if ( ! $read['own'] && ! $read['deleted'] && ! $read['likes'] ) {
			/* translators: %s: the account's profile address. */
			return new WP_Error( 'flaghoist_log_import_empty', sprintf( __( 'Nothing written by %s was found in that backup: is it this account’s?', 'flaghoist-log-import' ), $profile ) );
		}
		$network_key = (string) $network['network_key'];
		$reposts     = ! isset( $options['reposts'] ) || (bool) $options['reposts'];
		$mapped      = Friendica_Mapper::map_all(
			$read,
			array(
				'network_key' => $network_key,
				'account_id'  => (int) $account['id'],
				'profile'     => $profile,
			)
		);
		$left_out    = 0;
		if ( ! $reposts ) {
			$before            = count( $mapped['entries'] );
			$mapped['entries'] = array_values( array_filter( $mapped['entries'], static fn( array $e ): bool => 'repost' !== ( $e['item']['kind'] ?? '' ) ) );
			$left_out          = $before - count( $mapped['entries'] );
		}
		if ( $left_out ) {
			$mapped['problems'][] = array(
				'ref'  => $profile,
				'kind' => 'skipped',
				/* translators: %d: number of boosts. */
				'text' => sprintf( _n( '%d boost left out (you chose not to include the posts you reposted).', '%d boosts left out (you chose not to include the posts you reposted).', $left_out, 'flaghoist-log-import' ), $left_out ),
			);
		}

		$state = array(
			'id'          => '',
			'source'      => 'friendica',
			'file'        => $path,
			'owns_file'   => $owns_file,
			'account_id'  => (int) $account['id'],
			'network_key' => $network_key,
			'handle'      => $handle,
			'profile'     => $profile,
			'created'     => time(),
			'status'      => 'ready',
			'cursor'      => 0,
			'stats'       => array(
				'imported'  => 0,
				'duplicate' => 0,
				'skipped'   => count( $mapped['problems'] ),
				'failed'    => 0,
				'pictures'  => 0,
				'private'   => 0,
				'likes'     => $read['likes'],
				'by_kind'   => array(),
			),
			'problems'    => array(),
			'notes'       => array(),
			'posts'       => array(),
			'attachments' => array(),
			'options'     => array(
				'link_cards' => ! isset( $options['link_cards'] ) || (bool) $options['link_cards'],
				'reposts'    => $reposts,
			),
		);
		foreach ( $mapped['problems'] as $problem ) {
			Job::add( $state, 'problems', $problem );
		}
		if ( ! $mapped['entries'] ) {
			return new WP_Error( 'flaghoist_log_import_empty', __( 'Nothing that can be imported was found in that backup.', 'flaghoist-log-import' ) );
		}
		$id = Job::create();
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$state['id'] = $id;
		Job::write( $id, 'queue', array( 'items' => $mapped['entries'] ) );
		Job::write( $id, 'state', $state );
		Job::write( $id, 'cache', Fediverse_Job::empty_cache() );
		return $id;
	}

	/**
	 * Says what the import would do, without fetching anything.
	 *
	 * @param string $id Job id.
	 * @return array<string, mixed>|WP_Error Counts and lists (the same keys as the other reports).
	 */
	public static function dry_run( string $id ) {
		$job = Fediverse_Job::load( $id );
		if ( ! $job ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		$state       = $job['state'];
		$items       = $job['items'];
		$network_key = (string) $state['network_key'];
		$own         = array();
		$report      = array(
			'source'          => 'friendica',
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
			'private'         => array(),
			'in_file'         => 0,
		);
		$withheld    = 0;
		foreach ( $items as $entry ) {
			$own[ (string) $entry['item']['remote_post_id'] ] = true;
		}
		foreach ( $items as $entry ) {
			$item = $entry['item'];
			if ( Wall::find( $network_key, (string) $item['remote_post_id'] ) ) {
				++$report['duplicates'];
				continue;
			}
			$kind        = (string) $item['kind'];
			$self_parent = (string) $entry['self_parent'];
			if ( '' !== $self_parent && ( isset( $own[ $self_parent ] ) || Wall::find( $network_key, $self_parent ) ) ) {
				++$report['self_threads'];
				$kind = 'thread';
			} elseif ( '' !== (string) $entry['original'] ) {
				if ( ! empty( $entry['withheld'] ) ) {
					++$withheld;
				} elseif ( $entry['copy'] ) {
					++$report['in_file'];
				} else {
					++$report['originals_count'];
				}
			}
			$report['by_kind'][ $kind ] = ( $report['by_kind'][ $kind ] ?? 0 ) + 1;
			$media                      = (array) $entry['media'];
			if ( $media ) {
				++$report['pictures'];
				$report['blob_count'] += min( self::MAX_PICTURES, count( $media ) );
			}
			if ( '' !== (string) $entry['link_url'] && ! empty( $state['options']['link_cards'] ) ) {
				++$report['link_cards'];
			}
			$audience = (string) $entry['audience'];
			if ( '' !== $audience ) {
				$report['private'][ $audience ] = ( $report['private'][ $audience ] ?? 0 ) + 1;
			}
			$language = (string) ( $item['language'] ?? '' );
			if ( '' !== $language ) {
				$report['languages'][ $language ] = ( $report['languages'][ $language ] ?? 0 ) + 1;
			}
		}//end foreach
		$report['requests'] = 2 * $report['originals_count'] + $report['link_cards'] + $report['blob_count'];
		if ( $report['in_file'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d boosted, answered or quoted post is in the backup itself: its copy comes from the file, nothing is fetched.', '%d boosted, answered or quoted posts are in the backup itself: their copies come from the file, nothing is fetched.', $report['in_file'], 'flaghoist-log-import' ),
				$report['in_file']
			);
		}
		if ( $report['originals_count'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post this account boosted or answered is not in the backup: it is looked up on its server (public, read only).', '%d posts this account boosted or answered are not in the backup: they are looked up on their servers (public, read only).', $report['originals_count'], 'flaghoist-log-import' ),
				$report['originals_count']
			);
		}
		if ( $withheld ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post this account boosted or answered was deleted by its author or is not public: it is not copied, only its address is kept.', '%d posts this account boosted or answered were deleted by their authors or are not public: they are not copied, only their addresses are kept.', $withheld, 'flaghoist-log-import' ),
				$withheld
			);
		}
		$likes = (int) ( $state['stats']['likes'] ?? 0 );
		if ( $likes ) {
			/* translators: %d: number of likes. */
			$report['notes'][] = sprintf( _n( '%d like is left out (likes are not posts).', '%d likes are left out (likes are not posts).', $likes, 'flaghoist-log-import' ), $likes );
		}
		foreach ( $report['private'] as $audience => $count ) {
			/* translators: 1: number of posts, 2: who could see them. */
			$report['notes'][] = sprintf( _n( '%1$d post will be PRIVATE on the timeline (on Friendica: %2$s).', '%1$d posts will be PRIVATE on the timeline (on Friendica: %2$s).', $count, 'flaghoist-log-import' ), $count, $audience );
		}
		if ( $report['blob_count'] ) {
			$report['notes'][] = __( 'A backup holds no picture files: the pictures are copied from their addresses on the server.', 'flaghoist-log-import' );
		}
		return $report;
	}

	/**
	 * Imports in resumable steps for up to a time budget (Fediverse_Job::run(), with pictures copied from the web).
	 *
	 * @param string $id            Job id.
	 * @param int    $budget        Seconds this call may take.
	 * @param bool   $wait_on_limit Wait out a server's "slow down" here (the command line) instead of pausing the job.
	 * @return array<string, mixed>|WP_Error The job's state summary.
	 */
	public static function run( string $id, int $budget = 20, bool $wait_on_limit = false ) {
		return Fediverse_Job::run(
			$id,
			$budget,
			$wait_on_limit,
			static fn( array $entry, array $item, array &$state, array &$cache, array &$created, string $ref, array &$step ): array => self::pictures( (array) $entry['media'], $state, $cache, $created, $ref, $step )
		);
	}

	/**
	 * Copies a post's pictures from their addresses (a backup holds no picture files); one copied before in this job is
	 * reused.
	 *
	 * @param array<mixed>         $media   { url, alt } of each.
	 * @param array<string, mixed> $state   Job state.
	 * @param array<string, mixed> $cache   Job cache.
	 * @param array<int>           $created Pictures made in this step.
	 * @param string               $ref     The post.
	 * @param array<string, mixed> $step    The step (the state is written right after each picture stored).
	 * @return list<int> Attachment ids.
	 */
	private static function pictures( array $media, array &$state, array &$cache, array &$created, string $ref, array &$step ): array {
		$ids = array();
		foreach ( array_slice( $media, 0, self::MAX_PICTURES ) as $picture ) {
			if ( ! is_array( $picture ) || empty( $picture['url'] ) ) {
				continue;
			}
			$url  = (string) $picture['url'];
			$alt  = (string) ( $picture['alt'] ?? '' );
			$key  = 'url:' . $url;
			$have = (int) ( $cache['pictures'][ $key ] ?? 0 );
			if ( $have && 'attachment' === get_post_type( $have ) ) {
				$ids[] = $have;
				continue;
			}
			$id = Wall::copy_picture( $url, '' !== $alt ? $alt : __( 'Friendica picture', 'flaghoist-log-import' ), $alt );
			if ( is_wp_error( $id ) ) {
				/* translators: %s: reason. */
				Common::note( $state, $ref, sprintf( __( 'A picture could not be copied (%s): the post is imported without it.', 'flaghoist-log-import' ), $id->get_error_message() ) );
				continue;
			}
			$cache['pictures'][ $key ] = $id;
			$state['attachments'][]    = $id;
			$created[]                 = $id;
			$ids[]                     = $id;
			// Known to the job at once: a step stopped before the post is saved can still cancel or reuse it.
			Fediverse_Job::save( $step, $state, $cache );
		}//end foreach
		return $ids;
	}

	/**
	 * Cancels a job and removes the pictures it copied that nothing uses.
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
