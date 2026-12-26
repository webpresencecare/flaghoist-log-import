<?php
/**
 * Runs a Bluesky import: prepares a job from a repo.car, reports what it would do (dry run), then imports in resumable
 * steps.
 *
 * Rules it keeps (docs/developer/adding-a-source.md): it writes only through Flaghoist Log's archive API (Wall); posts go
 * in oldest first so a reply to yourself finds its parent; what is already on the timeline is skipped before anything
 * is downloaded; the job's state is saved after every item and every stored picture, so stopping at any moment (a
 * timeout, a rate limit, closing the browser) loses at most the item in progress; a step stops after the post during
 * which its time runs out; only a problem that may go away (a time-out, a server error, a rate limit) pauses or holds
 * anything back, anything permanent is noted and the import goes on; every problem is listed with its reason, none is
 * dropped silently; nothing is ever stamped with "now".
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
 * Bluesky import runner.
 *
 * @phpstan-import-type Context from Bluesky_Mapper
 * @phpstan-import-type Mapped from Bluesky_Mapper
 * @phpstan-import-type Blob from Bluesky_Mapper
 * @phpstan-type Entry array{0: string, 1: string, 2: int, 3: string, 4: int, 5: int}
 */
final class Bluesky_Runner {

	/** How many posts are looked at together (Bluesky's getPosts takes 25 addresses per request). */
	public const SLICE = 25;

	/** Steps in a row that may pause on an unreachable lookup service before its copies are given up. */
	public const MAX_TRIES = 3;

	/** Collections read, and the queue type of each. */
	private const COLLECTIONS = array(
		'app.bsky.feed.post'   => 'post',
		'app.bsky.feed.repost' => 'repost',
	);

	/**
	 * Prepares a job: reads the file, checks it is the account's own export, and lists what is in it with each record's
	 * position in the file (nothing is imported yet). The account's identity document is looked up once, here: it
	 * gives the export's handle (compared with the account's) and the server that holds its pictures.
	 *
	 * @param string               $path       Path of a repo.car.
	 * @param int                  $account_id An account of Flaghoist Log on a Bluesky network (a retired one is fine).
	 * @param bool                 $owns_file  Whether the file belongs to the job (an upload, deleted with the job).
	 * @param array<string, mixed> $options    `reposts` (bool, default true).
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
		if ( 'bluesky' !== ( $network['publisher'] ?? '' ) ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'That account is not on a Bluesky network (its network’s protocol must be Bluesky).', 'flaghoist-log-import' ) );
		}

		$reader = Car_Reader::open( $path );
		if ( is_wp_error( $reader ) ) {
			return $reader;
		}
		$commit = $reader->commit();
		if ( ! $commit ) {
			$reader->close();
			return new WP_Error( 'flaghoist_log_import_not_car', __( 'That file has no account data in it.', 'flaghoist-log-import' ) );
		}

		$ctx   = array(
			'did'         => (string) $commit['did'],
			'handle'      => (string) ( $account['handle'] ?? '' ),
			'network_key' => (string) ( $network['network_key'] ?? '' ),
			'account_id'  => (int) $account['id'],
		);
		$state = array(
			'id'            => '',
			'source'        => 'bluesky',
			'file'          => $path,
			'owns_file'     => $owns_file,
			'account_id'    => $ctx['account_id'],
			'network_key'   => $ctx['network_key'],
			'did'           => $ctx['did'],
			'handle'        => $ctx['handle'],
			'export_handle' => '',
			'pds'           => false,
			'created'       => time(),
			'status'        => 'ready',
			'cursor'        => 0,
			'stats'         => array(
				'imported'  => 0,
				'duplicate' => 0,
				'skipped'   => 0,
				'failed'    => 0,
				'pictures'  => 0,
				'by_kind'   => array(),
			),
			'problems'      => array(),
			'notes'         => array(),
			'attachments'   => array(),
			'options'       => array( 'reposts' => ! isset( $options['reposts'] ) || (bool) $options['reposts'] ),
		);

		$identity = self::identity( $ctx, $state );
		if ( is_wp_error( $identity ) ) {
			$reader->close();
			return $identity;
		}

		$items       = array();
		$collections = self::COLLECTIONS;
		if ( ! $state['options']['reposts'] ) {
			unset( $collections['app.bsky.feed.repost'] );
		}
		foreach ( $reader->records() as list( $collection, $rkey, $cid ) ) {
			if ( ! isset( $collections[ $collection ] ) ) {
				continue;
			}
			$type     = $collections[ $collection ];
			$m        = self::map( $type, $rkey, $reader->decoded( $cid ), $ctx );
			$ref      = Bluesky_Mapper::at_uri( $ctx['did'], $collection, $rkey );
			$position = $reader->position( $cid );
			if ( ! $m || ! $position ) {
				self::skip( $state, $ref, __( 'Not a readable post record.', 'flaghoist-log-import' ) );
				continue;
			}
			if ( '' === $m['item']['published_gmt'] ) {
				self::skip( $state, $ref, implode( ' ', $m['notes'] ) );
				continue;
			}
			$items[] = array( $type, $rkey, (int) strtotime( (string) $m['item']['published_gmt'] ), (string) $cid, $position[0], $position[1] );
		}
		$reader->close();

		// Oldest first, so a reply to your own post finds its parent already imported.
		usort( $items, static fn( array $a, array $b ): int => array( $a[2], $a[1] ) <=> array( $b[2], $b[1] ) );

		$id = Job::create();
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$state['id'] = $id;
		Job::write( $id, 'queue', array( 'items' => $items ) );
		Job::write( $id, 'state', $state );
		Job::write(
			$id,
			'cache',
			array(
				'originals' => array(),
				'pictures'  => array(),
			)
		);
		return $id;
	}

	/**
	 * Reads the export's identity document into the state: its handle (refused when it is not the account's) and its
	 * data server. An account that no longer exists is imported without pictures; an answer that may come later stops
	 * the preparation, to be tried again.
	 *
	 * @param array<string, mixed> $ctx   Mapping context.
	 * @param array<string, mixed> $state Job state being built.
	 * @return true|WP_Error
	 * @phpstan-param Context $ctx
	 */
	private static function identity( array $ctx, array &$state ): true|WP_Error {
		$doc = Bluesky_Resolver::did_document( $ctx['did'] );
		if ( is_wp_error( $doc ) ) {
			if ( Bluesky_Resolver::is_temporary( $doc ) ) {
				/* translators: %s: reason. */
				return new WP_Error( 'flaghoist_log_import_identity', sprintf( __( 'The export’s account could not be checked right now (%s). Try again in a moment.', 'flaghoist-log-import' ), $doc->get_error_message() ) );
			}
			/* translators: %s: reason. */
			Common::note( $state, $ctx['did'], sprintf( __( 'The export’s account was not found on Bluesky (%s): it may have been deleted. Its handle could not be compared with the account’s, and the posts are imported without their pictures.', 'flaghoist-log-import' ), $doc->get_error_message() ) );
			return true;
		}

		$handle = Bluesky_Resolver::handle_from( $doc );
		$mine   = strtolower( ltrim( trim( $ctx['handle'] ), '@' ) );
		if ( '' !== $handle && '' !== $mine && $handle !== $mine && $ctx['did'] !== $mine ) {
			return new WP_Error(
				'flaghoist_log_import_wrong_account',
				sprintf(
					/* translators: 1: the export's handle, 2: the chosen account's handle. */
					__( 'This export belongs to %1$s, not to the chosen account (%2$s). Choose the account of %1$s, or, if its handle changed, correct the account’s handle in Flaghoist Log first.', 'flaghoist-log-import' ),
					$handle,
					$mine
				)
			);
		}
		$state['export_handle'] = $handle;

		$pds = Bluesky_Resolver::pds_from( $doc );
		if ( '' === $pds ) {
			Common::note( $state, $ctx['did'], __( 'The export’s account names no data server: the posts are imported without their pictures.', 'flaghoist-log-import' ) );
			return true;
		}
		$state['pds'] = $pds;
		return true;
	}

	/**
	 * Says what the import would do, without downloading or writing anything.
	 *
	 * @param string $id Job id.
	 * @return array<string, mixed>|WP_Error Counts and lists.
	 */
	public static function dry_run( string $id ): array|WP_Error {
		$state = Job::read( $id, 'state' );
		$queue = Job::read( $id, 'queue' );
		if ( ! $state || ! $queue ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		$reader = Car_Reader::open( (string) ( $state['file'] ?? '' ), false );
		if ( is_wp_error( $reader ) ) {
			return $reader;
		}
		$ctx   = self::context( $state );
		$items = self::items( $queue );

		$own_posts = array();
		foreach ( $items as $entry ) {
			if ( 'post' === $entry[0] ) {
				$own_posts[ Bluesky_Mapper::at_uri( $ctx['did'], 'app.bsky.feed.post', $entry[1] ) ] = true;
			}
		}

		$first_ts = $items ? $items[0][2] : 0;
		$last_ts  = $items ? $items[ count( $items ) - 1 ][2] : 0;
		$report   = array(
			'total'         => count( $items ),
			'handle'        => (string) ( $state['export_handle'] ?? '' ),
			'by_kind'       => array(),
			'duplicates'    => 0,
			'self_threads'  => 0,
			'pictures'      => 0,
			'link_cards'    => 0,
			'notes'         => array(),
			'languages'     => array(),
			'first'         => $first_ts ? gmdate( 'Y-m-d\TH:i:s\Z', $first_ts ) : '',
			'last'          => $last_ts ? gmdate( 'Y-m-d\TH:i:s\Z', $last_ts ) : '',
			'skipped_early' => (int) ( $state['stats']['skipped'] ?? 0 ),
		);
		$blobs    = array();
		$wanted   = array();

		foreach ( $items as $entry ) {
			$m = self::map_entry( $entry, $reader, $ctx );
			if ( ! $m ) {
				continue;
			}
			$item = $m['item'];

			if ( Wall::find( $ctx['network_key'], (string) $item['remote_post_id'] ) ) {
				++$report['duplicates'];
				// Already on the timeline: nothing of it would be downloaded.
				continue;
			}

			$kind = (string) $item['kind'];
			if ( '' !== $m['self_parent'] && isset( $own_posts[ $m['self_parent'] ] ) ) {
				$kind = 'thread';
				++$report['self_threads'];
			}
			$report['by_kind'][ $kind ] = ( $report['by_kind'][ $kind ] ?? 0 ) + 1;

			foreach ( $m['blobs'] as $blob ) {
				$blobs[ $blob['cid'] ] = true;
				if ( 'image' === $blob['role'] ) {
					++$report['pictures'];
				}
			}
			if ( isset( $item['link'] ) ) {
				++$report['link_cards'];
			}
			foreach ( $m['originals'] as $uri => $why ) {
				if ( 'thread' === $kind && 'reply_parent' === $why ) {
					continue;
				}
				$wanted[ $uri ] = true;
			}
			foreach ( $m['notes'] as $note ) {
				$report['notes'][] = $note;
			}
			$language = (string) $item['language'];
			if ( '' !== $language ) {
				$report['languages'][ $language ] = ( $report['languages'][ $language ] ?? 0 ) + 1;
			}
		}//end foreach
		$reader->close();

		$report['blob_count']      = count( $blobs );
		$report['originals_count'] = count( $wanted );
		// The identity document was read when the job was prepared; pictures only when the data server is known.
		$report['requests'] = ( is_string( $state['pds'] ?? null ) ? $report['blob_count'] : 0 ) + (int) ceil( $report['originals_count'] / self::SLICE );
		$report['notes']    = array_values( array_unique( $report['notes'] ) );
		arsort( $report['languages'] );
		return $report;
	}

	/**
	 * Imports in resumable steps for up to a time budget: the step stops after the post during which it runs out.
	 *
	 * @param string $id            Job id.
	 * @param int    $budget        Seconds this call may take (a request has a time limit; the command line passes a big number).
	 * @param bool   $wait_on_limit On a rate limit: sleep it out (command line) instead of pausing the job.
	 * @return array<string, mixed>|WP_Error The job's state summary.
	 */
	public static function run( string $id, int $budget = 20, bool $wait_on_limit = false ): array|WP_Error {
		$deadline = time() + $budget;
		$state    = Job::read( $id, 'state' );
		$queue    = Job::read( $id, 'queue' );
		$cache    = Job::read( $id, 'cache' );
		if ( ! $state || ! $queue ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		if ( ! is_array( $cache ) ) {
			$cache = array();
		}
		$cache += array(
			'originals' => array(),
			'pictures'  => array(),
		);
		if ( in_array( $state['status'] ?? '', array( 'done', 'cancelled' ), true ) ) {
			return self::summary( $state, $queue );
		}
		$paused_until = (int) ( $state['paused_until'] ?? 0 );
		if ( 'paused' === ( $state['status'] ?? '' ) && $paused_until > time() ) {
			if ( ! $wait_on_limit ) {
				return self::summary( $state, $queue );
			}
			sleep( min( 3600, $paused_until - time() ) );
			$deadline = time() + $budget;
		}

		$reader = Car_Reader::open( (string) ( $state['file'] ?? '' ), false );
		if ( is_wp_error( $reader ) ) {
			$state['status'] = 'failed';
			$state['error']  = $reader->get_error_message();
			Job::write( $id, 'state', $state );
			return $reader;
		}
		$ctx   = self::context( $state );
		$items = self::items( $queue );

		$state['status'] = 'running';
		$state['cursor'] = (int) ( $state['cursor'] ?? 0 );
		unset( $state['paused_until'], $state['pause_reason'] );
		$total = count( $items );

		Wall::begin_batch();
		while ( $state['cursor'] < $total ) {
			$slice  = array_slice( $items, $state['cursor'], self::SLICE );
			$result = self::process_slice( $slice, $reader, $ctx, $state, $cache, $id, $deadline );
			if ( is_wp_error( $result ) ) {
				// Rate limited or unreachable for now: pause, the cursor stays where it is.
				$data = $result->get_error_data();
				$wait = is_array( $data ) && isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 60;
				if ( $wait_on_limit && 'flaghoist_log_import_rate_limited' === $result->get_error_code() ) {
					Job::write( $id, 'state', $state );
					Job::write( $id, 'cache', $cache );
					sleep( min( 3600, max( 1, $wait ) ) );
					$deadline = time() + $budget;
					continue;
				}
				$state['status']       = 'paused';
				$state['paused_until'] = time() + $wait;
				$state['pause_reason'] = $result->get_error_message();
				break;
			}
			if ( time() >= $deadline ) {
				break;
			}
		}//end while
		Wall::end_batch();
		$reader->close();

		if ( $state['cursor'] >= $total ) {
			$state['status']   = 'done';
			$state['finished'] = time();
		}

		Job::write( $id, 'state', $state );
		Job::write( $id, 'cache', $cache );
		return self::summary( $state, $queue );
	}

	/**
	 * Imports one slice (up to 25) of the queue, stopping after the post during which the deadline passes.
	 *
	 * @param array<int, array<int, mixed>> $slice    Queue entries.
	 * @param Car_Reader                    $reader   Reader.
	 * @param array<string, mixed>          $ctx      Mapping context.
	 * @param array<string, mixed>          $state    Job state (the cursor, counts and problems advance item by item).
	 * @param array<string, mixed>          $cache    Job cache.
	 * @param string                        $id       Job id.
	 * @param int                           $deadline When the step must stop (Unix time).
	 * @return true|WP_Error True, or the error that pauses the job.
	 * @phpstan-param list<Entry> $slice
	 * @phpstan-param Context $ctx
	 */
	private static function process_slice( array $slice, Car_Reader $reader, array $ctx, array &$state, array &$cache, string $id, int $deadline ): true|WP_Error {
		$key = $ctx['network_key'];

		// Stage A: map each entry, drop what is already on the timeline, find the thread parent, list the originals
		// needed.
		$plan  = array();
		$needs = array();
		// Posts of this very slice: the ones before another are on the timeline by the time it is reached, so a thread
		// inside one slice works.
		$in_slice = array();
		foreach ( $slice as $entry ) {
			if ( 'post' === $entry[0] ) {
				$in_slice[ Bluesky_Mapper::at_uri( $ctx['did'], 'app.bsky.feed.post', $entry[1] ) ] = true;
			}
		}
		foreach ( $slice as $entry ) {
			$m = self::map_entry( $entry, $reader, $ctx );
			if ( ! $m ) {
				$plan[] = array(
					'skip' => __( 'Not a readable post record.', 'flaghoist-log-import' ),
					'ref'  => $entry[1],
				);
				continue;
			}
			$ref = (string) $m['item']['remote_post_id'];
			if ( Wall::find( $key, $ref ) ) {
				$plan[] = array(
					'duplicate' => true,
					'ref'       => $ref,
				);
				continue;
			}
			$expected = '' !== $m['self_parent'] && ( isset( $in_slice[ $m['self_parent'] ] ) || Wall::find( $key, $m['self_parent'] ) );
			foreach ( $m['originals'] as $uri => $why ) {
				// A thread: the parent is on the timeline (or is imported just before this one), no copy of it is
				// needed.
				if ( $expected && 'reply_parent' === $why ) {
					continue;
				}
				if ( ! array_key_exists( $uri, (array) $cache['originals'] ) ) {
					$needs[ $uri ] = true;
				}
			}
			$plan[] = array(
				'm'   => $m,
				'ref' => $ref,
			);
		}//end foreach

		// Stage B: the originals, in one batched lookup. A pause comes before anything of this slice is written.
		if ( $needs ) {
			$fetched = self::originals( array_map( 'strval', array_keys( $needs ) ), $state );
			if ( is_wp_error( $fetched ) ) {
				return $fetched;
			}
			foreach ( $fetched as $uri => $snapshot ) {
				$cache['originals'][ $uri ] = $snapshot;
			}
		}

		// Stage C: finish the items one by one, saving progress after each.
		foreach ( $plan as $step ) {
			if ( isset( $step['skip'] ) ) {
				self::skip( $state, $step['ref'], $step['skip'] );
			} elseif ( isset( $step['duplicate'] ) ) {
				$state['stats']['duplicate'] = (int) ( $state['stats']['duplicate'] ?? 0 ) + 1;
			} elseif ( isset( $step['m'] ) ) {
				// The thread parent is looked up now, not when the slice was planned: the item just before may have
				// imported it a moment ago.
				$parent_id = '' !== $step['m']['self_parent'] ? Wall::find( $key, $step['m']['self_parent'] ) : 0;
				$outcome   = self::finish_item( $step['m'], $parent_id, $ctx, $state, $cache, $id );
				if ( is_wp_error( $outcome ) ) {
					// Rate limited while downloading a picture: pause; this item is tried again.
					return $outcome;
				}
			}
			++$state['cursor'];
			Job::write( $id, 'state', $state );
			if ( time() >= $deadline ) {
				break;
			}
		}//end foreach
		Job::write( $id, 'cache', $cache );
		return true;
	}

	/**
	 * The originals a slice needs. An unreachable service pauses the job, up to MAX_TRIES steps in a row; after that
	 * (and for anything permanent, which the resolver answers as "gone") the posts keep only the address.
	 *
	 * @param string[]             $uris  at:// addresses.
	 * @param array<string, mixed> $state Job state.
	 * @return array<string, array<string, mixed>|false>|WP_Error
	 * @phpstan-param list<string> $uris
	 */
	private static function originals( array $uris, array &$state ): array|WP_Error {
		$fetched = Bluesky_Resolver::fetch_originals( $uris );
		if ( is_wp_error( $fetched ) ) {
			if ( 'flaghoist_log_import_rate_limited' === $fetched->get_error_code() ) {
				return $fetched;
			}
			$state['lookup_tries'] = (int) ( $state['lookup_tries'] ?? 0 ) + 1;
			if ( $state['lookup_tries'] < self::MAX_TRIES ) {
				return $fetched;
			}
			Common::note(
				$state,
				'',
				sprintf(
					/* translators: 1: number of posts, 2: reason. */
					_n( 'Bluesky’s public service could not be reached after several tries (%2$s): %1$d post that is replied to, quoted or reposted is kept with its address only.', 'Bluesky’s public service could not be reached after several tries (%2$s): %1$d posts that are replied to, quoted or reposted are kept with their address only.', count( $uris ), 'flaghoist-log-import' ),
					count( $uris ),
					$fetched->get_error_message()
				)
			);
			$fetched = array_fill_keys( $uris, false );
		}
		$state['lookup_tries'] = 0;
		return $fetched;
	}

	/**
	 * Downloads an item's pictures, assembles it and writes it through the archive API.
	 *
	 * @param array<string, mixed> $m         The mapped record.
	 * @param int                  $parent_id The earlier post of the same thread, 0 for none.
	 * @param array<string, mixed> $ctx       Mapping context.
	 * @param array<string, mixed> $state     Job state.
	 * @param array<string, mixed> $cache     Job cache.
	 * @param string               $id        Job id.
	 * @return true|WP_Error True when handled (imported, or skipped or failed and recorded); an error only to pause the job.
	 * @phpstan-param Mapped $m
	 * @phpstan-param Context $ctx
	 */
	private static function finish_item( array $m, int $parent_id, array $ctx, array &$state, array &$cache, string $id ): true|WP_Error {
		$item = $m['item'];
		$ref  = (string) $item['remote_post_id'];
		foreach ( $m['notes'] as $note ) {
			Common::note( $state, $ref, $note );
		}

		// A reply to your own earlier post, which is on the timeline, is a thread (kind post, with its parent).
		if ( $parent_id ) {
			$item['kind']           = 'post';
			$item['parent_post_id'] = $parent_id;
			unset( $item['reference_url'] );
		}

		$snapshot = self::snapshot( $m, $item, $state, $cache );
		// Pictures stored for this item: removed again if it is not inserted.
		$created = array();

		// The pictures and the link card's thumbnail (blobs on the account's own server).
		$media_ids = array();
		$pds       = is_string( $state['pds'] ?? null ) ? $state['pds'] : '';
		if ( $m['blobs'] && '' === $pds ) {
			Common::note( $state, $ref, __( 'Its pictures were not imported: the account’s data server is not known (the account may have been deleted).', 'flaghoist-log-import' ) );
		} elseif ( $m['blobs'] ) {
			foreach ( $m['blobs'] as $blob ) {
				$attachment = self::picture( $blob, $pds, $ctx['did'], $m['text'], $state, $cache, $created, $id );
				if ( is_wp_error( $attachment ) ) {
					if ( 'flaghoist_log_import_rate_limited' === $attachment->get_error_code() ) {
						return $attachment;
					}
					if ( Bluesky_Resolver::is_temporary( $attachment ) ) {
						// Still failing after the retries, for a reason that may go away. Importing the post without its
						// picture would lose the picture for good (a later run sees the post as already imported), so the
						// post is held back for a later run; the rest of the import goes on.
						Wall::delete_unused_pictures( $created );
						$state['stats']['failed'] = (int) ( $state['stats']['failed'] ?? 0 ) + 1;
						Job::add(
							$state,
							'problems',
							array(
								'ref'  => $ref,
								'kind' => 'failed',
								/* translators: %s: reason. */
								'text' => sprintf( __( 'A picture could not be downloaded right now (%s). The post was NOT imported, so that it comes in complete: run the import again later.', 'flaghoist-log-import' ), $attachment->get_error_message() ),
							)
						);
						return true;
					}
					/* translators: %s: reason. */
					Common::note( $state, $ref, sprintf( __( 'A picture could not be imported (%s), the post was imported without it.', 'flaghoist-log-import' ), $attachment->get_error_message() ) );
					continue;
				}//end if
				$state['stats']['pictures'] = (int) ( $state['stats']['pictures'] ?? 0 ) + 1;
				if ( 'image' === $blob['role'] ) {
					$media_ids[] = $attachment;
				} elseif ( is_array( $item['link'] ?? null ) ) {
					$item['link']['image_id'] = $attachment;
				}
			}//end foreach
		}//end if
		if ( $media_ids ) {
			$item['media_ids'] = $media_ids;
		}

		if ( $snapshot ) {
			$item['quoted'] = Common::quoted_for_api( $snapshot, $cache, $created, $state, $ref );
		}

		$result = Wall::insert( $item );
		if ( is_wp_error( $result ) ) {
			if ( $created ) {
				Wall::delete_unused_pictures( $created );
			}
			if ( Wall::DUPLICATE === $result->get_error_code() ) {
				$state['stats']['duplicate'] = (int) ( $state['stats']['duplicate'] ?? 0 ) + 1;
				return true;
			}
			$state['stats']['failed'] = (int) ( $state['stats']['failed'] ?? 0 ) + 1;
			Job::add(
				$state,
				'problems',
				array(
					'ref'  => $ref,
					'kind' => 'failed',
					'text' => $result->get_error_message(),
				)
			);
			return true;
		}

		$counted                               = $parent_id ? 'thread' : (string) $item['kind'];
		$state['stats']['imported']            = (int) ( $state['stats']['imported'] ?? 0 ) + 1;
		$state['stats']['by_kind'][ $counted ] = (int) ( $state['stats']['by_kind'][ $counted ] ?? 0 ) + 1;
		return true;
	}

	/**
	 * The copy of the post an item answers, quotes or reposts, from the cache, with the notes when there is none; a
	 * repost of a post that is gone, or of an author who asked not to be shown to logged-out visitors, keeps only the
	 * address, marked as not available.
	 *
	 * @param array<string, mixed> $m     The mapped record.
	 * @param array<string, mixed> $item  The item being built (its quoted copy may be set here).
	 * @param array<string, mixed> $state Job state.
	 * @param array<string, mixed> $cache Job cache.
	 * @return array<string, mixed> The copy to send through Common::quoted_for_api(), empty for none.
	 * @phpstan-param Mapped $m
	 */
	private static function snapshot( array $m, array &$item, array &$state, array $cache ): array {
		$wanted = array(
			'reply'  => 'reply_parent',
			'quote'  => 'quote',
			'repost' => 'repost',
		);
		$kind   = (string) $item['kind'];
		$ref    = (string) $item['remote_post_id'];
		if ( ! isset( $wanted[ $kind ] ) ) {
			return array();
		}
		$snapshot = array();
		foreach ( $m['originals'] as $uri => $why ) {
			if ( $why === $wanted[ $kind ] ) {
				$found    = $cache['originals'][ $uri ] ?? false;
				$snapshot = is_array( $found ) ? $found : array();
				break;
			}
		}
		if ( ! empty( $snapshot['withheld'] ) ) {
			unset( $snapshot['withheld'] );
			Common::note( $state, $ref, __( 'The author of the post this one replies to, quotes or reposts asked apps not to show their account to logged-out visitors: only its address is kept, marked as not available.', 'flaghoist-log-import' ) );
			return $snapshot;
		}
		if ( $snapshot ) {
			return $snapshot;
		}
		if ( 'repost' === $kind ) {
			// Kept as a trace, on purpose: the timeline says "Reposted a deleted post", with the repost's date.
			$item['quoted'] = array(
				'url'         => (string) ( $item['reference_url'] ?? '' ),
				'unavailable' => true,
			);
			Common::note( $state, $ref, __( 'The post this one reposted is no longer available (deleted, or from an account that is private or blocks you): it is kept as "Reposted a deleted post".', 'flaghoist-log-import' ) );
		} else {
			Common::note( $state, $ref, __( 'The post this one replied to or quoted is no longer available, so only its address was kept.', 'flaghoist-log-import' ) );
		}
		return array();
	}

	/**
	 * One picture of the post: already in the Media Library (a re-run, or the same picture used twice), else downloaded,
	 * checked against its CID and stored; the state is written right after, so a step killed before the insert still
	 * knows the picture (Cancel removes it).
	 *
	 * @param array<string, mixed> $blob    The blob: cid, mime, size, role, alt.
	 * @param string               $pds     The account's data server.
	 * @param string               $did     The account's DID.
	 * @param string               $text    The post's text (names the picture).
	 * @param array<string, mixed> $state   Job state.
	 * @param array<string, mixed> $cache   Job cache.
	 * @param array<int>           $created Pictures stored for this item (a new one is added).
	 * @param string               $id      Job id.
	 * @return int|WP_Error Attachment id.
	 * @phpstan-param Blob $blob
	 */
	private static function picture( array $blob, string $pds, string $did, string $text, array &$state, array &$cache, array &$created, string $id ): int|WP_Error {
		$cid    = $blob['cid'];
		$cached = (int) ( $cache['pictures'][ $cid ] ?? 0 );
		if ( $cached > 0 && 'attachment' === get_post_type( $cached ) ) {
			return $cached;
		}
		$existing = Bluesky_Resolver::existing_image( $cid );
		if ( $existing ) {
			$cache['pictures'][ $cid ] = $existing;
			return $existing;
		}

		// A time-out or a server error is usually gone a moment later: try again a couple of times before giving up.
		/**
		 * Filters the waits, in seconds, before each new try of a download that failed for a temporary reason.
		 *
		 * @param int[] $delays Seconds.
		 */
		$delays = array_values( (array) apply_filters( 'flaghoist_log_import_retry_delays', array( 2, 6 ) ) );
		$file   = Bluesky_Resolver::fetch_blob( $pds, $did, $cid );
		foreach ( $delays as $delay ) {
			if ( ! is_wp_error( $file ) || ! Bluesky_Resolver::is_temporary( $file ) || 'flaghoist_log_import_rate_limited' === $file->get_error_code() ) {
				break;
			}
			if ( (int) $delay > 0 ) {
				sleep( min( 60, (int) $delay ) );
			}
			$file = Bluesky_Resolver::fetch_blob( $pds, $did, $cid );
		}
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$text   = trim( $text );
		$title  = '' !== $text ? wp_trim_words( $text, 8, '…' ) : __( 'Bluesky picture', 'flaghoist-log-import' );
		$stored = Bluesky_Resolver::store_image( $file['bytes'], $cid, $title, $blob['alt'] );
		if ( ! is_wp_error( $stored ) ) {
			$cache['pictures'][ $cid ] = $stored;
			$state['attachments'][]    = $stored;
			$created[]                 = $stored;
			Job::write( $id, 'state', $state );
		}
		return $stored;
	}

	/**
	 * Cancels a job: stops it and removes the pictures it copied that no entry uses. Its files stay until it is deleted.
	 *
	 * @param string $id Job id.
	 * @return array{removed_pictures: int}|WP_Error
	 */
	public static function cancel( string $id ): array|WP_Error {
		return Job::cancel( $id );
	}

	/**
	 * A job's report for a progress display.
	 *
	 * @param array<string, mixed> $state Job state.
	 * @param array<string, mixed> $queue Job queue.
	 * @return array<string, mixed>
	 */
	public static function summary( array $state, array $queue ): array {
		return Job::summary( $state, $queue );
	}

	/**
	 * Maps a queue entry, reading its record at the position stored when the job was prepared.
	 *
	 * @param array<int, mixed>    $entry  Queue entry.
	 * @param Car_Reader           $reader Reader (not indexed).
	 * @param array<string, mixed> $ctx    Mapping context.
	 * @return array<string, mixed>
	 * @phpstan-param Entry $entry
	 * @phpstan-param Context $ctx
	 * @phpstan-return Mapped|array{}
	 */
	private static function map_entry( array $entry, Car_Reader $reader, array $ctx ): array {
		return self::map( $entry[0], $entry[1], $reader->decoded_at( $entry[4], $entry[5], $entry[3] ), $ctx );
	}

	/**
	 * Maps a record.
	 *
	 * @param string               $type   post or repost.
	 * @param string               $rkey   Record key.
	 * @param mixed                $record Decoded record.
	 * @param array<string, mixed> $ctx    Mapping context.
	 * @return array<string, mixed>
	 * @phpstan-param Context $ctx
	 * @phpstan-return Mapped|array{}
	 */
	private static function map( string $type, string $rkey, mixed $record, array $ctx ): array {
		return 'post' === $type ? Bluesky_Mapper::map_post( $rkey, $record, $ctx ) : Bluesky_Mapper::map_repost( $rkey, $record, $ctx );
	}

	/**
	 * Counts and lists a skipped record.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $ref   Reference.
	 * @param string               $text  Reason.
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
	 * The mapping context of a job.
	 *
	 * @param array<mixed> $state Job state.
	 * @return array<string, mixed>
	 * @phpstan-return Context
	 */
	private static function context( array $state ): array {
		return array(
			'did'         => (string) ( $state['did'] ?? '' ),
			'handle'      => (string) ( $state['handle'] ?? '' ),
			'network_key' => (string) ( $state['network_key'] ?? '' ),
			'account_id'  => (int) ( $state['account_id'] ?? 0 ),
		);
	}

	/**
	 * A job's queue entries, well formed: type, record key, time, CID, data offset, data length.
	 *
	 * @param array<mixed> $queue Queue.
	 * @return array<int, array<int, mixed>>
	 * @phpstan-return list<Entry>
	 */
	private static function items( array $queue ): array {
		$items = array();
		foreach ( is_array( $queue['items'] ?? null ) ? $queue['items'] : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry[0], $entry[1], $entry[2], $entry[3], $entry[4], $entry[5] ) ) {
				$items[] = array( (string) $entry[0], (string) $entry[1], (int) $entry[2], (string) $entry[3], (int) $entry[4], (int) $entry[5] );
			}
		}
		return $items;
	}
}
