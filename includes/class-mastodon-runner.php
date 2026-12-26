<?php
/**
 * Runs a Mastodon (ActivityPub archive) import: prepares a job from the archive, reports what it would do (dry run),
 * then imports in resumable steps. Same rules as the other runners: only the archive API (through Wall); oldest first;
 * what is already on the timeline is skipped before anything is read or fetched; the state is saved after every post;
 * every problem is listed with its reason; nothing is stamped "now".
 *
 * What is different: the pictures come out of the archive (nothing to download), but the posts that boosts, replies
 * and quotes refer to are only addresses, so they are looked up on their servers (public, read only;
 * Mastodon_Resolver). A boost whose original is gone is kept as "Reposted a deleted post", as on Bluesky. Who could see
 * a post decides its status: public and unlisted are published, followers-only is private (with the audience note the
 * timeline's review tool shows), and direct messages are left out unless asked for (then private too).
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
 * Mastodon import runner.
 */
final class Mastodon_Runner {

	/** Most pictures kept for one post (Mastodon allows four). */
	public const MAX_PICTURES = 4;


	/**
	 * Prepares a job: reads the archive, checks the account, lists what is in it (nothing is imported yet).
	 *
	 * @param string               $path       The .zip, its folder, or outbox.json.
	 * @param int                  $account_id A Flaghoist Log account (a retired one is fine) on a network whose protocol is Fediverse.
	 * @param bool                 $owns_file  Whether the file belongs to the job (an upload, kept until the job is deleted).
	 * @param array<string, mixed> $options    `link_cards` (bool, default true), `include_direct` (bool, default false), `reposts` (bool, default true: the boosts).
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
			return new WP_Error( 'flaghoist_log_import_account', __( 'A Mastodon archive goes onto an account of a network whose protocol is Fediverse.', 'flaghoist-log-import' ) );
		}

		$archive = Mastodon_Mapper::open( $path );
		if ( is_wp_error( $archive ) ) {
			return $archive;
		}
		// The archive must be this account's: importing someone else's posts (or another of your accounts) here would be
		// wrong for good.
		$owner  = Mastodon_Mapper::handle_of( $archive['actor'] );
		$handle = strtolower( ltrim( trim( (string) ( $account['handle'] ?? '' ) ), '@' ) );
		if ( '' !== $handle && '' !== $owner && $handle !== $owner ) {
			return new WP_Error(
				'flaghoist_log_import_account',
				/* translators: 1: the archive's account, 2: the chosen account's handle. */
				sprintf( __( 'This archive belongs to @%1$s, but the account you chose is @%2$s. Choose the account of that archive (or create it on the Accounts screen).', 'flaghoist-log-import' ), $owner, $handle )
			);
		}

		$actor          = (string) $archive['actor']['id'];
		$network_key    = (string) $network['network_key'];
		$include_direct = ! empty( $options['include_direct'] );
		$mapped         = Mastodon_Mapper::map_all(
			$archive['activities'],
			array(
				'network_key'    => $network_key,
				'account_id'     => (int) $account['id'],
				'actor'          => $actor,
				'include_direct' => $include_direct,
				'reposts'        => ! isset( $options['reposts'] ) || (bool) $options['reposts'],
			)
		);
		if ( $mapped['boosts_left_out'] ) {
			$mapped['problems'][] = array(
				'ref'  => $actor,
				'kind' => 'skipped',
				/* translators: %d: number of boosts. */
				'text' => sprintf( _n( '%d boost left out (you chose not to include the posts you reposted).', '%d boosts left out (you chose not to include the posts you reposted).', $mapped['boosts_left_out'], 'flaghoist-log-import' ), $mapped['boosts_left_out'] ),
			);
		}

		$state = array(
			'id'          => '',
			'source'      => 'mastodon',
			'file'        => $path,
			'owns_file'   => $owns_file,
			'account_id'  => (int) $account['id'],
			'network_key' => $network_key,
			'handle'      => '' !== $handle ? $handle : $owner,
			'actor'       => $actor,
			'archive'     => array(
				'type'   => $archive['type'],
				'root'   => $archive['root'],
				'prefix' => $archive['prefix'],
			),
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
				'direct'    => $mapped['direct'],
				'by_kind'   => array(),
			),
			'problems'    => array(),
			'notes'       => array(),
			'posts'       => array(),
			'attachments' => array(),
			'options'     => array(
				'link_cards'     => ! isset( $options['link_cards'] ) || (bool) $options['link_cards'],
				'include_direct' => $include_direct,
			),
		);
		foreach ( $mapped['problems'] as $problem ) {
			Job::add( $state, 'problems', $problem );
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
		Job::write( $id, 'cache', Fediverse_Job::empty_cache() );
		return $id;
	}

	/**
	 * Says what the import would do, without reading pictures or fetching anything.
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
		$names       = Mastodon_Mapper::file_names( (array) ( $state['archive'] ?? array() ) );
		$own         = array();
		foreach ( $items as $entry ) {
			$own[ (string) $entry['item']['remote_post_id'] ] = true;
		}

		$report    = array(
			'source'          => 'mastodon',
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
			'direct'          => (int) ( $state['stats']['direct'] ?? 0 ),
		);
		$originals = array();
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
				$originals[ (string) $entry['original'] ] = true;
			}
			$report['by_kind'][ $kind ] = ( $report['by_kind'][ $kind ] ?? 0 ) + 1;
			$media                      = (array) $entry['media'];
			foreach ( array_slice( $media, 0, self::MAX_PICTURES ) as $picture ) {
				if ( isset( $names[ (string) ( $picture['file'] ?? '' ) ] ) ) {
					++$report['blob_count'];
				} else {
					++$report['missing_files'];
				}
			}
			if ( $media ) {
				++$report['pictures'];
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
		arsort( $report['languages'] );
		$report['originals_count'] = count( $originals );
		$report['requests']        = 2 * $report['originals_count'] + $report['link_cards'];

		if ( $report['originals_count'] ) {
			$report['notes'][] = __( 'Boosts, replies and quotes carry only the address of the other post: each is looked up on its own server (public, read only). A post that is gone is kept as "Reposted a deleted post" (a boost) or with its address only (a reply or quote).', 'flaghoist-log-import' );
		}
		foreach ( $report['private'] as $audience => $count ) {
			$report['notes'][] = sprintf(
				/* translators: 1: number of posts, 2: who could see them on Mastodon. */
				_n( '%1$d post will be PRIVATE on the timeline (on Mastodon: %2$s).', '%1$d posts will be PRIVATE on the timeline (on Mastodon: %2$s).', $count, 'flaghoist-log-import' ),
				$count,
				$audience
			);
		}
		if ( $report['direct'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of direct messages. */
				_n( '%d direct message (a post only the people it mentions could see) is left out. To keep direct messages as private entries, tick "Also import my direct messages" (command line: --include-direct).', '%d direct messages (posts only the people they mention could see) are left out. To keep them as private entries, tick "Also import my direct messages" (command line: --include-direct).', $report['direct'], 'flaghoist-log-import' ),
				$report['direct']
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
		return $report;
	}

	/**
	 * Imports in resumable steps for up to a time budget (Fediverse_Job::run(), with the archive's pictures).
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
			static fn( array $entry, array $item, array &$state, array &$cache, array &$created, string $ref, array &$step ): array => self::pictures( (array) $entry['media'], $item, $state, $cache, $created, $ref, $step )
		);
	}

	/**
	 * Copies a post's pictures from the archive into the Media Library (a picture this job stored before is reused).
	 *
	 * @param array<mixed>         $media   { file, alt } of each.
	 * @param array<string, mixed> $item    The post's item (for the title).
	 * @param array<string, mixed> $state   Job state.
	 * @param array<string, mixed> $cache   Job cache.
	 * @param array<int>           $created Pictures made in this step.
	 * @param string               $ref     The post.
	 * @param array<string, mixed> $step    The step (the state is written right after each picture stored).
	 * @return list<int> Attachment ids.
	 */
	private static function pictures( array $media, array $item, array &$state, array &$cache, array &$created, string $ref, array &$step ): array {
		$ids   = array();
		$text  = Wall::html_to_text( (string) ( $item['content_html'] ?? '' ) );
		$title = '' !== $text ? wp_trim_words( $text, 8, '…' ) : __( 'Mastodon picture', 'flaghoist-log-import' );
		$host  = (string) wp_parse_url( (string) $state['actor'], PHP_URL_HOST );
		foreach ( array_slice( $media, 0, self::MAX_PICTURES ) as $picture ) {
			if ( ! is_array( $picture ) ) {
				continue;
			}
			$file = (string) ( $picture['file'] ?? '' );
			$key  = 'mastodon:' . $host . ':' . $file;
			$have = (int) ( $cache['pictures'][ $key ] ?? 0 );
			if ( $have && 'attachment' === get_post_type( $have ) ) {
				$ids[] = $have;
				continue;
			}
			$bytes = Mastodon_Mapper::media_bytes( (array) ( $state['archive'] ?? array() ), $file );
			if ( null === $bytes ) {
				Common::note( $state, $ref, __( 'A picture of this post is not in the archive, so it is imported without it.', 'flaghoist-log-import' ) );
				continue;
			}
			$id = self::store_picture( $bytes, $key, $title, (string) ( $picture['alt'] ?? '' ) );
			if ( is_wp_error( $id ) ) {
				/* translators: %s: reason. */
				Common::note( $state, $ref, sprintf( __( 'A picture could not be kept: %s', 'flaghoist-log-import' ), $id->get_error_message() ) );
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
	 * Puts a picture of the archive in the Media Library, marked as an import copy, with its alt text (kept as written
	 * by the author; an empty one is given the timeline's default when the entry is saved).
	 *
	 * @param string $bytes File content.
	 * @param string $key   What it is in the archive (for its file name).
	 * @param string $title Attachment title.
	 * @param string $alt   Alt text, '' for none.
	 * @return int|WP_Error Attachment id.
	 */
	private static function store_picture( string $bytes, string $key, string $title, string $alt ) {
		return Common::store_picture( $bytes, 'mastodon-' . substr( md5( $key ), 0, 12 ), $title, $alt );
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
