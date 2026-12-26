<?php
/**
 * What the two Fediverse runners (Mastodon_Runner, Friendica_Runner) share: reading a job, the resumable loop, the
 * originals looked up on their servers, and importing one entry. Each runner keeps its own prepare(), dry run and
 * pictures (from the archive for Mastodon, from the web for Friendica).
 *
 * The loop stops after the post during which its time budget runs out, and before a second lookup once it has. A
 * server asking to slow down pauses the job (on the command line, the step waits); a server that does not answer is
 * remembered for the job and not asked again; neither is ever stored as "the post is gone". The state is written after
 * each post and right after each picture stored; the cache only when it changed.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use Closure;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared steps of the Fediverse runners.
 *
 * @phpstan-type Loaded array{state: array<string, mixed>, queue: array<string, mixed>, items: list<array<string, mixed>>, cache: array<string, mixed>}
 */
final class Fediverse_Job {

	/** Error code: the step used its time before a lookup (the next step goes on). */
	public const BUDGET = 'flaghoist_log_import_budget';

	/**
	 * A job's empty cache: originals by address (a copy, or false when gone), actor documents, servers down for this
	 * job, pictures stored (key => attachment id).
	 *
	 * @return array{originals: array<string, mixed>, actors: array<string, mixed>, down: array<string, string>, pictures: array<string, int>}
	 */
	public static function empty_cache(): array {
		return array(
			'originals' => array(),
			'actors'    => array(),
			'down'      => array(),
			'pictures'  => array(),
		);
	}

	/**
	 * A job's files, read and shaped.
	 *
	 * @param string $id Job id.
	 * @return Loaded|null
	 */
	public static function load( string $id ): ?array {
		$state = Job::read( $id, 'state' );
		$queue = Job::read( $id, 'queue' );
		if ( ! $state || ! $queue || ! isset( $queue['items'] ) || ! is_array( $queue['items'] ) ) {
			return null;
		}
		$cache = Job::read( $id, 'cache' );
		$items = array();
		foreach ( $queue['items'] as $entry ) {
			if ( is_array( $entry ) ) {
				$items[] = self::string_keys( $entry );
			}
		}
		return array(
			'state' => self::string_keys( $state ),
			'queue' => self::string_keys( $queue ),
			'items' => $items,
			'cache' => self::string_keys( is_array( $cache ) ? $cache : array() ) + self::empty_cache(),
		);
	}

	/**
	 * An array read from a job file, with its string keys (all of them, as the runner wrote it).
	 *
	 * @param array<mixed> $data Array.
	 * @return array<string, mixed>
	 */
	private static function string_keys( array $data ): array {
		return array_filter( $data, 'is_string', ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Imports in resumable steps for up to a time budget.
	 *
	 * @param string  $id            Job id.
	 * @param int     $budget        Seconds this call may take.
	 * @param bool    $wait_on_limit Wait out a server's "slow down" here (the command line) instead of pausing the job.
	 * @param Closure $pictures      The runner's pictures: function( array $entry, array $item, array &$state, array &$cache,
	 *                               array &$created, string $ref, array &$step ): list<int> (attachment ids).
	 * @return array<string, mixed>|WP_Error The job's state summary.
	 */
	public static function run( string $id, int $budget, bool $wait_on_limit, Closure $pictures ) {
		$job = self::load( $id );
		if ( ! $job ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		$state = $job['state'];
		$queue = $job['queue'];
		$cache = $job['cache'];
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

		$state['status'] = 'running';
		unset( $state['paused_until'], $state['pause_reason'] );
		$step  = array(
			'id'       => $id,
			'deadline' => time() + $budget,
			'tries'    => $wait_on_limit ? 2 : 1,
			'lookups'  => 0,
			'written'  => $cache,
		);
		$total = count( $job['items'] );

		Wall::begin_batch();
		while ( (int) $state['cursor'] < $total && time() < $step['deadline'] ) {
			$result = self::import_one( $job['items'][ (int) $state['cursor'] ], $state, $cache, $step, $pictures );
			if ( is_wp_error( $result ) ) {
				// Out of time before a lookup, or a server asked us to slow down: the cursor stays on this post.
				if ( self::BUDGET === $result->get_error_code() ) {
					break;
				}
				$retry = $result->get_error_data();
				$wait  = is_array( $retry ) && isset( $retry['retry_after'] ) ? (int) $retry['retry_after'] : 60;
				if ( $wait_on_limit ) {
					self::save( $step, $state, $cache );
					sleep( min( 3600, $wait ) );
					continue;
				}
				$state['status']       = 'paused';
				$state['paused_until'] = time() + $wait;
				$state['pause_reason'] = $result->get_error_message();
				break;
			}
			$state['cursor'] = (int) $state['cursor'] + 1;
			// After every post: stopping loses at most the one in progress.
			self::save( $step, $state, $cache );
		}//end while
		Wall::end_batch();

		if ( (int) $state['cursor'] >= $total ) {
			$state['status']   = 'done';
			$state['finished'] = time();
		}
		self::save( $step, $state, $cache );
		return Job::summary( $state, $queue );
	}

	/**
	 * Writes the state, and the cache when it changed since it was last written.
	 *
	 * @param array<string, mixed> $step  The step (id, written).
	 * @param array<string, mixed> $state Job state.
	 * @param array<string, mixed> $cache Job cache.
	 * @return void
	 */
	public static function save( array &$step, array $state, array $cache ): void {
		$id = (string) $step['id'];
		Job::write( $id, 'state', $state );
		// Unchanged, the two are the same array and compare at once; changed, the cache is written anyway.
		if ( $cache !== $step['written'] ) {
			Job::write( $id, 'cache', $cache );
			$step['written'] = $cache;
		}
	}

	/**
	 * The copy of the post an entry refers to, looked up once per address. A post that is gone is remembered (false);
	 * a server that does not answer is remembered as down for the job; "slow down" is not remembered.
	 *
	 * @param string               $uri   Its address.
	 * @param array<string, mixed> $cache Job cache.
	 * @param array<string, mixed> $step  The step (deadline, tries, lookups).
	 * @return array<string, mixed>|false|WP_Error An error: BUDGET (stop the step), Mastodon_Resolver::RATE_LIMITED
	 *                                             (pause) or Mastodon_Resolver::DOWN (no copy for this post).
	 */
	private static function lookup( string $uri, array &$cache, array &$step ) {
		$originals = (array) $cache['originals'];
		if ( array_key_exists( $uri, $originals ) ) {
			return is_array( $originals[ $uri ] ) ? self::string_keys( $originals[ $uri ] ) : false;
		}
		// One lookup per step is always made, so every step moves on.
		if ( (int) $step['lookups'] > 0 && time() >= (int) $step['deadline'] ) {
			return new WP_Error( self::BUDGET, __( 'This step used its time; the next one goes on.', 'flaghoist-log-import' ) );
		}
		$step['lookups'] = (int) $step['lookups'] + 1;
		$actors          = (array) $cache['actors'];
		$down            = (array) $cache['down'];
		$found           = Mastodon_Resolver::original( $uri, $actors, $down, (int) $step['tries'] );
		$cache['actors'] = $actors;
		$cache['down']   = $down;
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$originals[ $uri ]  = $found;
		$cache['originals'] = $originals;
		return $found;
	}

	/**
	 * Imports one entry of the queue: a mapped entry { ref, item, media, link_url, self_parent, original, copy (a copy
	 * from the export itself, or empty), withheld (the original must not be copied), audience, notes }.
	 *
	 * @param array<string, mixed> $entry    Entry.
	 * @param array<string, mixed> $state    Job state.
	 * @param array<string, mixed> $cache    Job cache.
	 * @param array<string, mixed> $step     The step.
	 * @param Closure              $pictures The runner's pictures (see run()).
	 * @return true|WP_Error An error only when the step must stop on this post (nothing was written; try it again).
	 */
	private static function import_one( array $entry, array &$state, array &$cache, array &$step, Closure $pictures ) {
		$item        = (array) $entry['item'];
		$ref         = (string) $entry['ref'];
		$network_key = (string) $state['network_key'];
		if ( Wall::find( $network_key, (string) $item['remote_post_id'] ) ) {
			$state['stats']['duplicate'] = (int) ( $state['stats']['duplicate'] ?? 0 ) + 1;
			return true;
		}

		// A reply to the account's own earlier post, which is on the timeline, is a thread (a post with its parent).
		$original    = (string) $entry['original'];
		$self_parent = (string) $entry['self_parent'];
		if ( '' !== $self_parent ) {
			$parent = Wall::find( $network_key, $self_parent );
			if ( $parent ) {
				$item['kind']           = 'post';
				$item['parent_post_id'] = $parent;
				unset( $item['reference_url'] );
				$original = '';
			} else {
				Common::note( $state, $ref, __( 'It answered one of your own posts that is not on the timeline (deleted, a direct message, or not in this export), so it is kept as a reply.', 'flaghoist-log-import' ) );
			}
		}

		// Pictures copied for this post: removed again if the post is not created.
		$created = array();
		if ( '' !== $original && ! empty( $entry['withheld'] ) ) {
			$item['quoted'] = array(
				'url'         => $original,
				'unavailable' => true,
			);
			Common::note( $state, $ref, __( 'The post it refers to was deleted by its author or is not public: only its address is kept.', 'flaghoist-log-import' ) );
		} elseif ( '' !== $original ) {
			$copy = is_array( $entry['copy'] ?? null ) && $entry['copy'] ? $entry['copy'] : null;
			$why  = __( 'deleted, private, or no longer shown without logging in', 'flaghoist-log-import' );
			if ( null === $copy ) {
				$found = self::lookup( $original, $cache, $step );
				if ( is_wp_error( $found ) && Mastodon_Resolver::DOWN !== $found->get_error_code() ) {
					return $found;
				}
				if ( is_wp_error( $found ) ) {
					/* translators: %s: reason. */
					$why = sprintf( __( 'its server could not be reached (%s)', 'flaghoist-log-import' ), $found->get_error_message() );
				} elseif ( $found ) {
					$copy = $found;
				}
			}
			if ( null !== $copy ) {
				$before         = count( $created );
				$item['quoted'] = Common::quoted_for_api( $copy, $cache, $created, $state, $ref );
				if ( count( $created ) > $before ) {
					self::save( $step, $state, $cache );
				}
				if ( ! empty( $copy['url'] ) ) {
					// Its web page, rather than its ActivityPub id.
					$item['reference_url'] = (string) $copy['url'];
				}
			} elseif ( 'repost' === $item['kind'] ) {
				// As on Bluesky, on purpose: the timeline says "Reposted a deleted post", with the boost's date.
				$item['quoted'] = array(
					'url'         => $original,
					'unavailable' => true,
				);
				/* translators: %s: why. */
				Common::note( $state, $ref, sprintf( __( 'The post this one boosted could not be read (%s): it is kept as "Reposted a deleted post".', 'flaghoist-log-import' ), $why ) );
			} else {
				/* translators: %s: why. */
				Common::note( $state, $ref, sprintf( __( 'The post this one replied to or quoted could not be read (%s), so only its address was kept.', 'flaghoist-log-import' ), $why ) );
			}//end if
		}//end if
		foreach ( (array) $entry['notes'] as $note ) {
			Common::note( $state, $ref, (string) $note );
		}

		$media_ids = $pictures( $entry, $item, $state, $cache, $created, $ref, $step );
		if ( $media_ids ) {
			$item['media_ids'] = $media_ids;
		}
		if ( '' !== (string) $entry['link_url'] && ! empty( $state['options']['link_cards'] ) ) {
			Common::link_card( $item, (string) $entry['link_url'], $state, $ref );
		}
		$audience = (string) $entry['audience'];
		if ( '' !== $audience ) {
			// The note the timeline's Audience column and review filter show.
			$item['audience'] = $audience;
		}

		$post_id = Common::insert( $item, $state, $ref, count( $media_ids ) );
		if ( ! $post_id ) {
			Wall::delete_unused_pictures( $created );
			return true;
		}
		$state['posts'][] = $post_id;
		if ( '' !== $audience ) {
			$state['stats']['private'] = (int) ( $state['stats']['private'] ?? 0 ) + 1;
		}
		return true;
	}
}
