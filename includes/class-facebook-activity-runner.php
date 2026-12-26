<?php
/**
 * Runs a Facebook Page import from an Activity-log file (see Facebook_Activity_Mapper): prepares a job, reports what it
 * would do (dry run), then imports in resumable steps. Same rules as the other runners: only the archive API (through
 * Wall); oldest first; what is already on the timeline is skipped; the state is saved after every entry; every problem
 * is listed; nothing is stamped "now".
 *
 * The privacy rule of the Facebook profile import applies: an entry whose row shows an audience other than plain Public
 * is made private, its item's `audience` saying why (the same note `facebook-links` stores). A Page's own posts show no
 * audience (a Page posts publicly), so they stay published; a comment whose row shows none is made private, as nothing
 * says it was public.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use DateTimeZone;
use Exception;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Facebook Page (Activity-log file) import runner.
 */
final class Facebook_Activity_Runner {

	/** The audience note of a comment whose row shows none (Log's review queue takes notes starting "Unknown"). */
	public const NO_AUDIENCE = 'Unknown (the row shows no audience)';

	/** How far from a row's minute an entry already on the timeline may be, in seconds. */
	private const MINUTE_WINDOW = 60;

	/**
	 * Prepares a job: reads the file, checks the account, lists what is in it (nothing is imported yet).
	 *
	 * @param string               $path       A collector .json file.
	 * @param int                  $account_id A Flaghoist Log account on a network whose protocol is Facebook (one account per Page).
	 * @param bool                 $owns_file  Whether the file belongs to the job (an upload, kept until the job is deleted).
	 * @param array<string, mixed> $options    `link_cards` (bool, default true); `timezone` (the browser's zone when the
	 *                                         file does not say; default the site's); `before` (Y-m-d: only rows of
	 *                                         earlier days, for copying a renamed Page's old posts to its old account);
	 *                                         `page` (the Page's name as the rows give it, when it cannot be read from
	 *                                         them); `update_text` (bool: entries already on the timeline get this
	 *                                         file's text when its words are the same).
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
		if ( 'facebook' !== ( $network['publisher'] ?? '' ) ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'That account is not on a Facebook-type network (its network’s protocol must be Facebook).', 'flaghoist-log-import' ) );
		}

		$file = Facebook_Activity_Mapper::open( $path );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		// The zone the rows were shown in: the one the collector recorded, else the one given, else the site's.
		$zone_name = '' !== $file['timezone'] ? $file['timezone'] : (string) ( $options['timezone'] ?? '' );
		try {
			$tz = '' !== $zone_name ? new DateTimeZone( $zone_name ) : wp_timezone();
		} catch ( Exception $e ) {
			unset( $e );
			/* translators: %s: time zone name. */
			return new WP_Error( 'flaghoist_log_import_timezone', sprintf( __( 'Unknown time zone: %s', 'flaghoist-log-import' ), $zone_name ) );
		}
		$before = (string) ( $options['before'] ?? '' );
		if ( '' !== $before && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $before ) ) {
			return new WP_Error( 'flaghoist_log_import_before', __( 'The "before" day must be written YYYY-MM-DD.', 'flaghoist-log-import' ) );
		}

		$mapped = Facebook_Activity_Mapper::map_all(
			$file,
			array(
				'network_key' => (string) $network['network_key'],
				'account_id'  => (int) $account['id'],
				'page'        => (string) ( $options['page'] ?? '' ),
				'timezone'    => $tz,
				'before'      => $before,
			)
		);

		$state = array(
			'id'          => '',
			'source'      => 'facebook_activity',
			'file'        => $path,
			'owns_file'   => $owns_file,
			'account_id'  => (int) $account['id'],
			'network_key' => (string) $network['network_key'],
			'handle'      => (string) ( $account['handle'] ?? '' ),
			'page'        => $mapped['page'],
			'timezone'    => $tz->getName(),
			'before'      => $before,
			'counts'      => $mapped['counts'],
			'created'     => time(),
			'status'      => 'ready',
			'cursor'      => 0,
			'stats'       => array(
				'imported'    => 0,
				'duplicate'   => 0,
				'skipped'     => count( $mapped['problems'] ),
				'failed'      => 0,
				'pictures'    => 0,
				'private'     => 0,
				'updated'     => 0,
				'edited'      => 0,
				'readdressed' => 0,
				'by_kind'     => array(),
			),
			'posts'       => array(),
			'problems'    => array(),
			'notes'       => array(),
			'options'     => array(
				'link_cards'  => ! isset( $options['link_cards'] ) || (bool) $options['link_cards'],
				'update_text' => ! empty( $options['update_text'] ),
			),
		);
		foreach ( $mapped['problems'] as $problem ) {
			Job::add( $state, 'problems', $problem );
		}
		if ( ! $mapped['entries'] ) {
			return new WP_Error( 'flaghoist_log_import_empty', __( 'Nothing that can be imported was found in that file (likes and reactions, profile changes and rows without words are left out).', 'flaghoist-log-import' ) );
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
	 * Whether an entry will be made private: an audience other than plain Public, or a comment whose row shows none.
	 *
	 * @param array<mixed> $entry A queue entry.
	 * @return string The audience note to store, '' when it stays published.
	 */
	public static function private_audience( array $entry ): string {
		$audience = (string) ( $entry['audience'] ?? '' );
		if ( Facebook_Links::is_private_audience( $audience ) ) {
			return $audience;
		}
		if ( '' === $audience && 'reply' === ( $entry['item']['kind'] ?? '' ) ) {
			return self::NO_AUDIENCE;
		}
		return '';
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
	 * Says what the import would do, without fetching anything.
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
		$update_text       = ! empty( $state['options']['update_text'] );
		$link_cards        = ! empty( $state['options']['link_cards'] );
		$report            = array(
			'source'          => 'facebook_activity',
			'total'           => count( $items ),
			'by_kind'         => array(),
			'duplicates'      => 0,
			'updates'         => 0,
			'edited'          => 0,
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
			'requests'        => 0,
			'private'         => 0,
			'page'            => (string) ( $state['page'] ?? '' ),
		);
		// Posts of this job count as parents for the comments of the same job (they are imported first: oldest first,
		// and a comment comes after its post).
		$in_job = array();
		foreach ( $items as $entry ) {
			$in_job[ (string) $entry['item']['remote_post_id'] ] = true;
		}
		$claimed = array();
		foreach ( $items as $entry ) {
			$item     = (array) $entry['item'];
			$existing = self::find_existing( $state, $item, $claimed );
			if ( $existing ) {
				++$report['duplicates'];
				if ( $update_text ) {
					$change = self::text_change( $existing, (string) $item['content_html'] );
					if ( 'update' === $change ) {
						++$report['updates'];
					} elseif ( 'edited' === $change ) {
						++$report['edited'];
					}
				}
				continue;
			}
			$kind   = (string) $item['kind'];
			$parent = (string) ( $entry['self_parent'] ?? '' );
			if ( '' !== $parent && ( isset( $in_job[ $parent ] ) || Wall::find( (string) $state['network_key'], $parent ) ) ) {
				$kind = 'thread';
				++$report['self_threads'];
			}
			$report['by_kind'][ $kind ] = (int) ( $report['by_kind'][ $kind ] ?? 0 ) + 1;
			if ( '' !== (string) ( $entry['link_url'] ?? '' ) && $link_cards ) {
				++$report['link_cards'];
			}
			if ( '' !== self::private_audience( $entry ) ) {
				++$report['private'];
			}
		}//end foreach
		$report['requests'] = $report['link_cards'];
		if ( $update_text ) {
			$report['notes'][] = sprintf(
				/* translators: 1: entries whose text will be replaced, 2: entries left alone. */
				__( 'Update the text: %1$d entries already on the timeline get this file’s text (the same words, now complete or laid out differently); %2$d whose words differ from it (edited by hand?) are left alone and listed.', 'flaghoist-log-import' ),
				$report['updates'],
				$report['edited']
			);
		}
		$c = (array) ( $state['counts'] ?? array() );

		$report['notes'][] = sprintf(
			/* translators: 1: Page name, 2: time zone. */
			__( 'Page "%1$s"; times read in the time zone %2$s.', 'flaghoist-log-import' ),
			'' !== $report['page'] ? $report['page'] : '?',
			(string) ( $state['timezone'] ?? '' )
		);
		$report['notes'][] = __( 'The Activity log gives the words, the day, the minute and the address of each post, but no picture: entries are text only, with "View on the platform" pointing at the real post.', 'flaghoist-log-import' );
		$likes             = (int) ( $c['likes'] ?? 0 );
		$profile           = (int) ( $c['profile'] ?? 0 );
		if ( $likes || $profile ) {
			$report['notes'][] = sprintf(
				/* translators: 1: likes and reactions, 2: profile changes. */
				__( 'Left out: %1$d likes and reactions, %2$d profile picture / cover / bio changes and albums.', 'flaghoist-log-import' ),
				$likes,
				$profile
			);
		}
		$empty = (int) ( $c['empty'] ?? 0 );
		if ( $empty ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of rows. */
				_n( '%d row has no words to keep (a picture or a video alone) and is listed in the report.', '%d rows have no words to keep (a picture or a video alone) and are listed in the report.', $empty, 'flaghoist-log-import' ),
				$empty
			);
		}
		$before = (string) ( $state['before'] ?? '' );
		if ( '' !== $before ) {
			$report['notes'][] = sprintf(
				/* translators: 1: day, 2: number of rows. */
				__( 'Only what was posted before %1$s (%2$d later rows left out).', 'flaghoist-log-import' ),
				$before,
				(int) ( $c['later'] ?? 0 )
			);
		}
		if ( $report['private'] ) {
			$report['notes'][] = sprintf(
				/* translators: %d: number of entries. */
				_n( '%d entry will be private: its row shows an audience other than Public (or none, for a comment).', '%d entries will be private: their rows show an audience other than Public (or none, for a comment).', $report['private'], 'flaghoist-log-import' ),
				$report['private']
			);
		}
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

		$items           = array_values( (array) $queue['items'] );
		$state['status'] = 'running';
		$state['cursor'] = (int) ( $state['cursor'] ?? 0 );
		$started         = time();
		$total           = count( $items );

		Wall::begin_batch();
		while ( $state['cursor'] < $total && ( time() - $started ) < $budget ) {
			self::import_one( (array) $items[ $state['cursor'] ], $state );
			++$state['cursor'];
			// After every entry: stopping loses at most the one in progress.
			Job::write( $id, 'state', $state );
		}
		Wall::end_batch();

		if ( $state['cursor'] >= $total ) {
			// The file stays until the person deletes the job.
			$state['status']   = 'done';
			$state['finished'] = time();
		}
		Job::write( $id, 'state', $state );
		return Job::summary( $state, $queue );
	}

	/**
	 * Imports one entry of the queue.
	 *
	 * @param array<mixed>         $entry { item, link_url, ref, notes, self_parent, audience }.
	 * @param array<string, mixed> $state Job state.
	 * @return void
	 */
	private static function import_one( array $entry, array &$state ): void {
		$item = (array) $entry['item'];
		$ref  = (string) $entry['ref'];

		$claimed  = is_array( $state['claimed'] ?? null ) ? $state['claimed'] : array();
		$existing = self::find_existing( $state, $item, $claimed );
		if ( $existing ) {
			$state['claimed']            = $claimed;
			$state['stats']['duplicate'] = (int) ( $state['stats']['duplicate'] ?? 0 ) + 1;
			if ( ! empty( $state['options']['update_text'] ) ) {
				self::refresh_text( $existing, (string) $item['content_html'], $state, $ref );
			}
			return;
		}
		foreach ( (array) ( $entry['notes'] ?? array() ) as $note ) {
			Common::note( $state, $ref, (string) $note );
		}

		// A comment under one of the Page's own posts that is on the timeline continues that post as a thread.
		$self_parent = (string) ( $entry['self_parent'] ?? '' );
		if ( '' !== $self_parent ) {
			$parent = Wall::find( (string) $state['network_key'], $self_parent );
			if ( $parent ) {
				$item['kind']           = 'post';
				$item['parent_post_id'] = $parent;
				unset( $item['reference_url'], $item['quoted'] );
			}
		}

		$link_url = (string) ( $entry['link_url'] ?? '' );
		if ( '' !== $link_url && ! empty( $state['options']['link_cards'] ) ) {
			Common::link_card( $item, $link_url, $state, $ref );
		}

		// The same note the facebook-links command stores, so the timeline's Audience column and review filter show
		// why.
		$audience = self::private_audience( $entry );
		if ( '' !== $audience ) {
			$item['status']   = 'private';
			$item['audience'] = $audience;
		}
		$post_id = Common::insert( $item, $state, $ref, 0 );
		if ( ! $post_id ) {
			return;
		}
		// A twin row later in the file (same minute, same words) is another entry, not this one.
		$claimed[ $post_id ] = true;
		$state['claimed']    = $claimed;
		$state['posts'][]    = $post_id;
		if ( '' !== $audience ) {
			$state['stats']['private'] = (int) ( $state['stats']['private'] ?? 0 ) + 1;
		}
	}

	/**
	 * The entry already on the timeline for a row, if any. First by remote id (the row's address). Facebook does NOT
	 * keep a post's `pfbid` address stable: a later collection can give the same post another one (measured over two
	 * days: about one row in six changed), so a row whose address is unknown is then looked for among this account's entries at the
	 * same minute (±1): the one with the same words, or, when it is the only entry at that minute, that one (its text may
	 * have been edited by hand). Each entry is taken by one row only (two identical shares in the same minute are two
	 * entries).
	 *
	 * @param array<string, mixed>    $state   Job state.
	 * @param array<mixed>            $item    The row's item.
	 * @param array<int|string, bool> $claimed Entry ids already taken by a row of this job (id => true).
	 * @return int Post id, 0 when the row is new.
	 */
	public static function find_existing( array $state, array $item, array &$claimed ): int {
		$id = Wall::find( (string) $state['network_key'], (string) $item['remote_post_id'] );
		if ( $id && ! isset( $claimed[ $id ] ) ) {
			$claimed[ $id ] = true;
			return $id;
		}
		// A comment row is only ever another comment (a reply, or a Page's comment threaded under its post), a post row
		// only another post: a comment written within a minute of its post is not that post.
		$is_comment = isset( $item['kind'] ) && 'reply' === $item['kind'];
		$ids        = self::entries_at( (int) $state['account_id'], (string) $state['network_key'], (string) $item['published_gmt'], $is_comment );
		$free       = array_values( array_filter( $ids, static fn( int $candidate ): bool => ! isset( $claimed[ $candidate ] ) ) );
		$html       = (string) $item['content_html'];
		foreach ( $free as $candidate ) {
			$old = (string) get_post_field( 'post_content', $candidate );
			if ( wp_kses_post( $html ) === $old || self::same_words( $old, $html ) ) {
				$claimed[ $candidate ] = true;
				return $candidate;
			}
		}
		if ( 1 === count( $ids ) && 1 === count( $free ) ) {
			$claimed[ $free[0] ] = true;
			return $free[0];
		}
		return 0;
	}

	/**
	 * An account's comments, or its posts (not in the bin), within a minute of a moment, oldest id first.
	 *
	 * @param int    $account_id  Account (a term id).
	 * @param string $network_key Its network's key.
	 * @param string $iso         The moment, ISO 8601 UTC.
	 * @param bool   $comment     Comments (replies, or comments threaded under a post) or posts.
	 * @return list<int>
	 */
	private static function entries_at( int $account_id, string $network_key, string $iso, bool $comment ): array {
		$time = strtotime( $iso );
		if ( false === $time ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'              => Wall::post_type(),
				'post_status'            => 'any',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'date_query'             => array(
					array(
						'column'    => 'post_date_gmt',
						'after'     => gmdate( 'Y-m-d H:i:s', $time - self::MINUTE_WINDOW ),
						'before'    => gmdate( 'Y-m-d H:i:s', $time + self::MINUTE_WINDOW ),
						'inclusive' => true,
					),
				),
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the entries of one network at one minute.
					array(
						'key'   => Wall::meta_key( 'network_key' ),
						'value' => $network_key,
					),
				),
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the account is a taxonomy.
					array(
						'taxonomy' => Wall::account_taxonomy(),
						'field'    => 'term_id',
						'terms'    => array( $account_id ),
					),
				),
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$id    = $id instanceof WP_Post ? $id->ID : (int) $id;
			$kinds = wp_get_object_terms( $id, Wall::kind_taxonomy(), array( 'fields' => 'slugs' ) );
			$is    = ( is_array( $kinds ) && in_array( 'reply', $kinds, true ) ) || (int) get_post_field( 'post_parent', $id ) > 0;
			if ( $is === $comment ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * What an entry already on the timeline would get from this file's text: nothing (same text), the new text (the
	 * same words, only laid out differently or with a missing middle filled in: a newer collector file), or nothing
	 * because its words differ (edited by hand since).
	 *
	 * @param int    $post_id The entry.
	 * @param string $html    The text this file gives, as blocks.
	 * @return string same|update|edited
	 */
	public static function text_change( int $post_id, string $html ): string {
		$old = (string) get_post_field( 'post_content', $post_id );
		$new = wp_kses_post( $html );
		if ( $old === $new ) {
			return 'same';
		}
		return self::same_words( $old, $new ) ? 'update' : 'edited';
	}

	/**
	 * Whether two texts have the same words (letters and digits, in order), the old one allowed to miss a middle marked
	 * "[…]".
	 *
	 * @param string $old_html The entry's text.
	 * @param string $new_html This file's text.
	 * @return bool
	 */
	public static function same_words( string $old_html, string $new_html ): bool {
		$new   = Facebook_Links::normalize( Wall::html_to_text( $new_html ) );
		$parts = array_values( array_filter( array_map( array( Facebook_Links::class, 'normalize' ), explode( '[…]', Wall::html_to_text( $old_html ) ) ), static fn( string $part ): bool => '' !== $part ) );
		if ( ! $parts || '' === $new ) {
			return false;
		}
		if ( 1 === count( $parts ) ) {
			return $parts[0] === $new;
		}
		$at = 0;
		foreach ( $parts as $i => $part ) {
			$found = strpos( $new, $part, $at );
			if ( false === $found || ( 0 === $i && 0 !== $found ) ) {
				return false;
			}
			$at = $found + strlen( $part );
		}
		return true;
	}

	/**
	 * Gives an entry already on the timeline this file's text, when only its layout changed or a missing middle was
	 * filled in.
	 *
	 * @param int                  $post_id The entry.
	 * @param string               $html    The text this file gives.
	 * @param array<string, mixed> $state   Job state.
	 * @param string               $ref     The row it is about.
	 * @return void
	 */
	private static function refresh_text( int $post_id, string $html, array &$state, string $ref ): void {
		$change = self::text_change( $post_id, $html );
		if ( 'edited' === $change ) {
			$state['stats']['edited'] = (int) ( $state['stats']['edited'] ?? 0 ) + 1;
			Common::note( $state, $ref, __( 'Already on the timeline with other words (edited by hand?): its text was left as it is.', 'flaghoist-log-import' ) );
			return;
		}
		if ( 'update' !== $change ) {
			return;
		}
		$result = Wall::update( $post_id, array( 'content_html' => $html ) );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: reason. */
			Common::note( $state, $ref, sprintf( __( 'Its text could not be updated: %s', 'flaghoist-log-import' ), $result->get_error_message() ) );
			return;
		}
		$state['stats']['updated'] = (int) ( $state['stats']['updated'] ?? 0 ) + 1;
	}

	/**
	 * Cancels a job (the entries already imported stay on the timeline).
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
