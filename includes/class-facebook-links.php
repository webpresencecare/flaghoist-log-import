<?php
/**
 * Fills the missing "View on the platform" address of imported Facebook entries from rows the person collected in
 * their own logged-in browser (tools/facebook-link-collector.js), and applies the audience those rows show. Facebook's
 * export has no ids or addresses, so the only way to a link is to match a collected row to a timeline entry by the
 * start of its text and its day and minute. Anything ambiguous is left alone and listed.
 *
 * Only an EMPTY address is ever written and nothing else is changed but the status (private, with the audience note)
 * of entries whose row says they were not public. Every write goes through the archive API (Wall::update()); entries are
 * read with WordPress's queries on the timeline's own names (Wall::post_type(), Wall::meta_key(),
 * Wall::kind_taxonomy()). A dry run is the default (the `facebook-links` command).
 *
 * A collector file is read with or without its `timezone` and its rows' `lines` (the same format otherwise).
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Matching of collected Facebook addresses to imported timeline entries.
 *
 * @phpstan-type When array{day: string|null, minute: int|null}
 * @phpstan-type Row array{url: string, text: string, time: int|null, tail: string, day: string}
 */
final class Facebook_Links {

	public const PREFIX_LENGTH = 40;
	public const MIN_LENGTH    = 12;
	public const MAX_OFFSET    = 500;
	/** 36 hours, in seconds: the collector's date may be in another time zone or only a day. */
	public const DATE_WINDOW = 129600;

	/** Entries read at once when many are read. */
	private const CHUNK = 500;

	/** The audience note of an entry no collected row mentions (Log's review queue takes notes starting "Unknown"). */
	public const UNSEEN = 'Unknown (not in any collected file)';

	/**
	 * Text reduced to what survives copy and paste between the export and the page: entities decoded, lower case,
	 * letters and digits only.
	 *
	 * @param string $text Plain text (an entry's text comes through Wall::html_to_text() first).
	 * @return string
	 */
	public static function normalize( string $text ): string {
		$text = mb_strtolower( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ), 'UTF-8' );
		return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', $text );
	}

	/**
	 * The start of a timeline entry's text, as it is looked for in a collected row: cut before the first web address
	 * (the page may show a link's text differently from the export, e.g. without "https://") and reduced by
	 * normalize().
	 *
	 * @param string $text A timeline entry's plain text.
	 * @return string
	 */
	public static function prefix_of( string $text ): string {
		$parts = preg_split( '#https?://#i', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ), 2 );
		return mb_substr( self::normalize( is_array( $parts ) ? (string) $parts[0] : '' ), 0, self::PREFIX_LENGTH, 'UTF-8' );
	}

	/**
	 * A clean permalink on facebook.com, or '' when the address is not a post's: tracking parameters, fragment and the
	 * mobile / web hosts are removed, only the parameters that identify a post are kept, and a profile, a hashtag or any
	 * other page is refused.
	 *
	 * @param string $url An address as collected.
	 * @return string
	 */
	public static function canonical_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
			return '';
		}
		if ( ! preg_match( '/^(?:www\.|m\.|web\.|mbasic\.)?facebook\.com$/', strtolower( $parts['host'] ) ) ) {
			return '';
		}
		$path = '/' . trim( (string) preg_replace( '#/{2,}#', '/', $parts['path'] ), '/' );
		parse_str( $parts['query'] ?? '', $query );
		// A parameter given as a list (fbid[]=...) identifies nothing.
		$query = array_filter( $query, 'is_string' );

		if ( preg_match( '#^/(?:[^/]+/){0,3}(?:posts|videos|reel|permalink)/[^/]*\d#', $path ) || preg_match( '#^/(?:[^/]+/){0,3}photos/(?:[^/]+/)*[^/]*\d#', $path ) || preg_match( '#^/share/[pvr]/[A-Za-z0-9]+$#', $path ) ) {
			// The path alone says which post; any parameter is tracking.
			$keep = array();
		} elseif ( in_array( $path, array( '/photo', '/photo.php' ), true ) ) {
			// The form the importer itself writes for a photo.
			$path = '/photo/';
			// Only the photo's id: the album (`set`) differs between the places a photo is shown, and the importer
			// writes `photo/?fbid=<id>` (Facebook_Mapper::photo_url()), so both sides meet in this one form.
			$keep = array_intersect_key( $query, array( 'fbid' => true ) );
			if ( empty( $keep['fbid'] ) ) {
				return '';
			}
		} elseif ( in_array( $path, array( '/permalink.php', '/story.php' ), true ) ) {
			$keep = array_intersect_key( $query, array_flip( array( 'story_fbid', 'id' ) ) );
			if ( empty( $keep['story_fbid'] ) ) {
				return '';
			}
		} elseif ( '/watch' === $path && ! empty( $query['v'] ) ) {
			$keep = array( 'v' => $query['v'] );
		} else {
			return '';
		}//end if
		ksort( $keep );

		return 'https://www.facebook.com' . $path . ( $keep ? '?' . http_build_query( $keep ) : '' );
	}

	/**
	 * The day and the minute of day an Activity-log row shows: a day header in front of the row ("23 September 2026 ...",
	 * only some rows have one), and the time before the "View" button at the end ("... Public 21:25 View"). Both are
	 * Facebook's own, in the browser's time zone.
	 *
	 * @param string $text A row's text.
	 * @param string $tail The end of the row's full text when the collector saved it (a long text is cut, taking the time with it).
	 * @return array{day: string|null, minute: int|null} Minute: minutes since midnight.
	 */
	public static function when_of( string $text, string $tail = '' ): array {
		static $months = array(
			'january'   => 1,
			'february'  => 2,
			'march'     => 3,
			'april'     => 4,
			'may'       => 5,
			'june'      => 6,
			'july'      => 7,
			'august'    => 8,
			'september' => 9,
			'october'   => 10,
			'november'  => 11,
			'december'  => 12,
		);
		$day           = null;
		$minute        = null;
		if ( preg_match( '/^(\d{1,2}) (January|February|March|April|May|June|July|August|September|October|November|December) (\d{4}) /', $text, $m ) ) {
			$day = sprintf( '%04d-%02d-%02d', (int) $m[3], $months[ strtolower( $m[2] ) ], (int) $m[1] );
		}
		$end = '' !== $tail ? $tail : $text;
		if ( preg_match( '/(\d{1,2}):(\d{2})\s*View\s*$/', $end, $t ) ) {
			$minute = (int) $t[1] * 60 + (int) $t[2];
		}
		return array(
			'day'    => $day,
			'minute' => $minute,
		);
	}

	/**
	 * How a collected row's date and time sit with a timeline entry's own (in the time zone Facebook displayed).
	 *
	 * @param array{day: string|null, minute: int|null} $when  The row's.
	 * @param array{day: string, minute: int}           $local The timeline entry's, in that time zone.
	 * @return string ok (the minute agrees, and the day when the row shows one), day (only the day is known and agrees),
	 *                bad (they disagree), unknown (nothing to compare).
	 */
	private static function time_state( array $when, array $local ): string {
		if ( null !== $when['day'] && $when['day'] !== $local['day'] ) {
			return 'bad';
		}
		if ( null !== $when['minute'] ) {
			return abs( $when['minute'] - $local['minute'] ) <= 1 ? 'ok' : 'bad';
		}
		return null !== $when['day'] ? 'day' : 'unknown';
	}

	/**
	 * The address of a COMMENT: the post's clean address plus the comment's own id (and the reply's, for a reply to a
	 * comment), which is what makes Facebook scroll to it. An address with no comment id is not a comment's.
	 *
	 * @param string $url An address as collected.
	 * @return string
	 */
	public static function comment_url( string $url ): string {
		$base  = self::canonical_url( $url );
		$parts = wp_parse_url( trim( $url ) );
		if ( '' === $base || ! is_array( $parts ) || empty( $parts['query'] ) ) {
			return '';
		}
		parse_str( $parts['query'], $query );
		$keep = array_intersect_key( $query, array_flip( array( 'comment_id', 'reply_comment_id' ) ) );
		if ( ! isset( $keep['comment_id'] ) || ! is_string( $keep['comment_id'] ) || ! ctype_digit( $keep['comment_id'] ) || ( isset( $keep['reply_comment_id'] ) && ( ! is_string( $keep['reply_comment_id'] ) || ! ctype_digit( $keep['reply_comment_id'] ) ) ) ) {
			return '';
		}
		return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . http_build_query( $keep );
	}

	/**
	 * Matches timeline entries to collected rows.
	 *
	 * Text finds the candidates (the start of the timeline text inside the row); the row's day and minute then confirm
	 * or reject them, and settle entries that start the same way. An entry with almost no text, only a link or none at
	 * all is matched by the minute alone, and only when the row shows its day too and exactly one row fits. Two rows at
	 * the same minute with the same start of text are paired one to one: they are interchangeable. If the time zone is
	 * wrong (the minutes of the surest matches do not agree), times are ignored.
	 *
	 * @param list<array{id: int, text: string, time: int, who?: string}>                            $posts    Timeline entries without an address (time: unix seconds, UTC).
	 * @param list<array{url?: string, text?: string, time?: int|null, tail?: string, day?: string}> $items    Collected rows (time: unix seconds or null).
	 * @param array<int, string>                                                                     $existing Addresses some timeline entry already has (never given to a second entry).
	 * @param array<string, mixed>                                                                   $options  comments (true: addresses are comments', see comment_url(), and a comment found by its day and minute alone is accepted when it is the only one at that minute); timezone (DateTimeZone the rows were displayed in; default the site's); trust_time (true when the zone was given explicitly: times are used without the self-check).
	 * @return array{matched: array<int, string>, by: array<int, string>, ambiguous: array<int, string>, unmatched: list<int>, ignored: int, time_agreement: float|null, time_used: bool}
	 */
	public static function match( array $posts, array $items, array $existing = array(), array $options = array() ): array {
		$comments = ! empty( $options['comments'] );
		$tz       = $options['timezone'] ?? null;
		$tz       = $tz instanceof DateTimeZone ? $tz : wp_timezone();
		$existing = array_flip( $existing );
		$clean    = array();
		$ignored  = 0;
		foreach ( $items as $item ) {
			$given = (string) ( $item['url'] ?? '' );
			$url   = $comments ? self::comment_url( $given ) : self::canonical_url( $given );
			if ( '' === $url || isset( $existing[ $url ] ) || ( ! $comments && str_contains( $given, 'comment_id=' ) ) ) {
				++$ignored;
				continue;
			}
			$raw  = (string) ( $item['text'] ?? '' );
			$norm = self::normalize( $raw );
			$key  = $url . '|' . $norm;
			if ( ! isset( $clean[ $key ] ) ) {
				$time          = $item['time'] ?? null;
				$clean[ $key ] = array(
					'url'  => $url,
					'norm' => $norm,
					'time' => is_numeric( $time ) ? (int) $time : null,
					'when' => self::when_of( $raw, (string) ( $item['tail'] ?? '' ) ),
				);
				// The day of the block the collector saw the row in (more reliable than a header in the row's own text,
				// which a day with several rows does not repeat).
				$day = (string) ( $item['day'] ?? '' );
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
					$clean[ $key ]['when']['day'] = $day;
				}
			}
		}//end foreach
		$clean = array_values( $clean );

		// What each timeline entry looks like.
		$info     = array();
		$prefixes = array();
		foreach ( $posts as $post ) {
			$local  = ( new DateTimeImmutable( '@' . (int) $post['time'] ) )->setTimezone( $tz );
			$prefix = self::prefix_of( $post['text'] );
			$link   = '';
			if ( preg_match( '#https?://\S+#i', html_entity_decode( $post['text'], ENT_QUOTES, 'UTF-8' ), $lm ) ) {
				$link = mb_substr( self::normalize( (string) preg_replace( '#^https?://(?:www\.)?#i', '', $lm[0] ) ), 0, 30, 'UTF-8' );
			}
			$who                 = self::normalize( (string) ( $post['who'] ?? '' ) );
			$info[ $post['id'] ] = array(
				'who'    => mb_strlen( $who, 'UTF-8' ) >= 3 ? $who : '',
				'prefix' => $prefix,
				'len'    => mb_strlen( $prefix, 'UTF-8' ),
				'link'   => mb_strlen( $link, 'UTF-8' ) >= 8 ? $link : '',
				'local'  => array(
					'day'    => $local->format( 'Y-m-d' ),
					'minute' => (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' ),
				),
			);
			if ( $info[ $post['id'] ]['len'] >= self::MIN_LENGTH ) {
				$prefixes[ $prefix ][] = $post['id'];
			}
		}//end foreach

		// Do the rows' times agree with the timeline's? Judged on entries whose text alone points at one address.
		$agree = 0;
		$total = 0;
		foreach ( $posts as $post ) {
			$id = $post['id'];
			if ( $info[ $id ]['len'] < 20 ) {
				continue;
			}
			$hits = array();
			foreach ( $clean as $item ) {
				$at = mb_strpos( $item['norm'], $info[ $id ]['prefix'], 0, 'UTF-8' );
				if ( false !== $at && $at <= self::MAX_OFFSET ) {
					$hits[ $item['url'] ] = $item;
				}
			}
			$hit = reset( $hits );
			if ( 1 === count( $hits ) && false !== $hit && null !== $hit['when']['minute'] ) {
				++$total;
				$agree += 'bad' === self::time_state( $hit['when'], $info[ $id ]['local'] ) ? 0 : 1;
			}
		}
		$agreement = $total >= 20 ? $agree / $total : null;
		$use_time  = ! empty( $options['trust_time'] ) || ( null !== $agreement && $agreement >= 0.8 );

		// Candidates.
		$cand = array();
		foreach ( $posts as $post ) {
			$id = $post['id'];
			foreach ( $clean as $n => $item ) {
				$state = $use_time ? self::time_state( $item['when'], $info[ $id ]['local'] ) : 'unknown';
				if ( 'bad' === $state ) {
					continue;
				}
				// A date the collector read itself must agree too.
				if ( null !== $item['time'] && ! empty( $post['time'] ) && abs( $item['time'] - $post['time'] ) > self::DATE_WINDOW ) {
					continue;
				}
				if ( 'unknown' === $state && null !== $item['time'] && ! empty( $post['time'] ) ) {
					// The collector read a date and it agrees (checked above).
					$state = 'day';
				}
				$kind = '';
				if ( $info[ $id ]['len'] >= self::MIN_LENGTH ) {
					$at   = mb_strpos( $item['norm'], $info[ $id ]['prefix'], 0, 'UTF-8' );
					$kind = ( false !== $at && $at <= self::MAX_OFFSET ) ? 'text' : '';
				} elseif ( 'ok' === $state && $info[ $id ]['len'] >= 3 ) {
					$kind = false !== mb_strpos( $item['norm'], $info[ $id ]['prefix'], 0, 'UTF-8' ) ? 'minute and a few words' : '';
				} elseif ( 'ok' === $state && '' !== $info[ $id ]['link'] ) {
					$kind = false !== mb_strpos( $item['norm'], $info[ $id ]['link'], 0, 'UTF-8' ) ? 'minute and link' : '';
				} elseif ( 'ok' === $state && null !== $item['when']['day'] && $info[ $id ]['len'] < 3 && '' === $info[ $id ]['link'] ) {
					$kind = 'day and minute';
				}
				// A short comment (or an emoji) is found by its minute, and a minute is shared with other rows (group
				// comments are in the files but not on the timeline): the row must also name the person the comment
				// answered.
				if ( $comments && '' !== $kind && 'text' !== $kind && '' !== $info[ $id ]['who'] && false === mb_strpos( $item['norm'], $info[ $id ]['who'], 0, 'UTF-8' ) ) {
					$kind = '';
				}
				if ( '' !== $kind ) {
					$cand[ $id ][] = array(
						'n'     => $n,
						'url'   => $item['url'],
						'kind'  => $kind,
						'state' => $state,
					);
				}
			}//end foreach
		}//end foreach

		$result = array(
			'matched'        => array(),
			'by'             => array(),
			'ambiguous'      => array(),
			'unmatched'      => array(),
			'ignored'        => $ignored,
			'time_agreement' => $agreement,
			'time_used'      => $use_time,
		);
		$used   = array();

		// Entries with text first (the fewest candidates first), then the ones found by their minute alone.
		foreach ( array( true, false ) as $texted ) {
			$order = array();
			foreach ( $posts as $post ) {
				$id = $post['id'];
				if ( isset( $result['matched'][ $id ] ) || isset( $result['ambiguous'][ $id ] ) || ! isset( $cand[ $id ] ) ) {
					continue;
				}
				if ( ( 'text' === $cand[ $id ][0]['kind'] ) === $texted ) {
					$order[ $id ] = count( $cand[ $id ] );
				}
			}
			asort( $order );
			foreach ( array_keys( $order ) as $id ) {
				$list = array_values( array_filter( $cand[ $id ], static fn( array $c ): bool => ! isset( $used[ $c['url'] ] ) ) );
				if ( ! $list ) {
					$result['ambiguous'][ $id ] = __( 'its only candidate address went to another log post', 'flaghoist-log-import' );
					continue;
				}
				// Keep the best-confirmed ones: the minute, then the day.
				$best_state = 'unknown';
				foreach ( array( 'ok', 'day' ) as $best ) {
					$sub = array_values( array_filter( $list, static fn( array $c ): bool => $c['state'] === $best ) );
					if ( $sub ) {
						$list       = $sub;
						$best_state = $best;
						break;
					}
				}
				$urls = array_values( array_unique( array_column( $list, 'url' ) ) );
				if ( count( $urls ) > 1 && 'ok' !== $best_state ) {
					$result['ambiguous'][ $id ] = __( 'several collected posts start the same way and no time tells them apart', 'flaghoist-log-import' );
					continue;
				}
				if ( count( $urls ) > 1 && 'text' !== $list[0]['kind'] ) {
					$result['ambiguous'][ $id ] = __( 'several rows fit this minute', 'flaghoist-log-import' );
					continue;
				}
				if ( 'unknown' === $best_state && 'text' === $list[0]['kind'] && count( $prefixes[ $info[ $id ]['prefix'] ] ?? array() ) > 1 ) {
					$result['ambiguous'][ $id ] = __( 'another log post starts the same way and no time tells them apart', 'flaghoist-log-import' );
					continue;
				}
				// Several rows at the very same minute with the same start are interchangeable: the first.
				$url                      = $urls[0];
				$used[ $url ]             = true;
				$result['matched'][ $id ] = $url;
				$result['by'][ $id ]      = $list[0]['kind'] . ( 'ok' === $best_state ? ' + minute' : ( 'day' === $best_state ? ' + day' : '' ) );
			}//end foreach
		}//end foreach
		// Comments only: what is left is matched by its day and minute alone when it is the only timeline comment AND
		// the only unused row at that minute.
		if ( $comments && $use_time ) {
			$slots = array();
			foreach ( $posts as $post ) {
				if ( ! isset( $result['matched'][ $post['id'] ] ) ) {
					$slots[ $info[ $post['id'] ]['local']['day'] . ' ' . $info[ $post['id'] ]['local']['minute'] ][] = $post['id'];
				}
			}
			$rows  = array();
			$norms = array();
			foreach ( $clean as $item ) {
				if ( ! isset( $used[ $item['url'] ] ) && null !== $item['when']['day'] && null !== $item['when']['minute'] ) {
					$rows[ $item['when']['day'] . ' ' . $item['when']['minute'] ][ $item['url'] ] = true;
					$norms[ $item['url'] ] = $item['norm'];
				}
			}
			foreach ( $slots as $slot => $ids ) {
				if ( 1 === count( $ids ) && isset( $rows[ $slot ] ) && 1 === count( $rows[ $slot ] ) ) {
					$url = (string) array_key_first( $rows[ $slot ] );
					// Never on a bare coincidence: the row must name the person this comment answered.
					if ( '' === $info[ $ids[0] ]['who'] || false === mb_strpos( $norms[ $url ], $info[ $ids[0] ]['who'], 0, 'UTF-8' ) ) {
						continue;
					}
					$result['matched'][ $ids[0] ] = $url;
					$result['by'][ $ids[0] ]      = 'day and minute only';
					unset( $result['ambiguous'][ $ids[0] ] );
					$used[ $url ] = true;
				}
			}
		}//end if
		foreach ( $posts as $post ) {
			$id = $post['id'];
			if ( ! isset( $result['matched'][ $id ] ) && ! isset( $result['ambiguous'][ $id ] ) ) {
				$result['unmatched'][] = $id;
			}
		}
		return $result;
	}

	/**
	 * The timeline's arguments for entries of a network, with or without the kind reply.
	 *
	 * @param string                   $network_key Network key.
	 * @param bool                     $replies     Only replies (true) or everything but replies (false).
	 * @param array<int, array<mixed>> $more_meta   More meta clauses.
	 * @param int                      $account_id  Only this account's imported Facebook entries (0: every entry of the network).
	 * @return array<string, mixed> WP_Query arguments.
	 */
	private static function query_args( string $network_key, bool $replies, array $more_meta = array(), int $account_id = 0 ): array {
		$scope = self::account_scope( $account_id );
		return array(
			'post_type'              => Wall::post_type(),
			'post_status'            => 'any',
			'posts_per_page'         => -1,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'update_post_term_cache' => false,
			'meta_query'             => array_merge( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a command run by hand, once per file set.
				array(
					array(
						'key'   => Wall::meta_key( 'network_key' ),
						'value' => $network_key,
					),
				),
				$more_meta,
				$scope['meta']
			),
			'tax_query'              => array_merge( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the kind and the account are taxonomies.
				array(
					array(
						'taxonomy' => Wall::kind_taxonomy(),
						'field'    => 'slug',
						'terms'    => array( 'reply' ),
						'operator' => $replies ? 'IN' : 'NOT IN',
					),
				),
				$scope['tax']
			),
		);
	}

	/**
	 * The clauses that keep a query to one account's entries made by a Facebook import (remote ids `facebook-…`): not a
	 * Page's entries on another account, not entries logged by hand or sent by another plugin.
	 *
	 * @param int $account_id Account (0: no limit).
	 * @return array{meta: array<int, array<string, mixed>>, tax: array<int, array<string, mixed>>}
	 */
	private static function account_scope( int $account_id ): array {
		if ( $account_id < 1 ) {
			return array(
				'meta' => array(),
				'tax'  => array(),
			);
		}
		return array(
			'meta' => array(
				array(
					'key'     => Wall::meta_key( 'remote_id' ),
					'value'   => '^facebook-',
					'compare' => 'REGEXP',
				),
			),
			'tax'  => array(
				array(
					'taxonomy' => Wall::account_taxonomy(),
					'field'    => 'term_id',
					'terms'    => array( $account_id ),
				),
			),
		);
	}

	/**
	 * The imported Facebook posts (or comments) that still have no address.
	 *
	 * @param string $network_key The network the entries are on (a test uses its own).
	 * @param string $kind        post (everything but comments) or reply (comments only).
	 * @param int    $account_id  Only this account's entries made by a Facebook import (0: every entry of the network).
	 * @return list<array{id: int, text: string, time: int, who: string}> Who: for a comment, the person it answered.
	 */
	public static function wall_posts( string $network_key = 'facebook', string $kind = 'post', int $account_id = 0 ): array {
		$replies = 'reply' === $kind;
		$args    = self::query_args(
			$network_key,
			$replies,
			array(
				array(
					'relation' => 'OR',
					array(
						'key'     => Wall::meta_key( 'remote_url' ),
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'   => Wall::meta_key( 'remote_url' ),
						'value' => '',
					),
				),
			),
			$account_id
		);
		// A reply's copy names the person it answered.
		$args['update_post_meta_cache'] = $replies;
		$out                            = array();
		foreach ( get_posts( $args ) as $post ) {
			if ( ! $post instanceof WP_Post || '' === $post->post_content ) {
				continue;
			}
			$quoted = $replies ? Wall::quoted( $post->ID ) : array();
			$out[]  = array(
				'id'   => $post->ID,
				'text' => Wall::html_to_text( $post->post_content ),
				'time' => (int) strtotime( $post->post_date_gmt . ' UTC' ),
				'who'  => is_string( $quoted['author_name'] ?? null ) ? $quoted['author_name'] : '',
			);
		}
		return $out;
	}

	/**
	 * The Facebook entries that already have an address, by that (clean) address.
	 *
	 * @param bool   $comments    Whether to read comment addresses.
	 * @param string $network_key The network the entries are on; '' for every network.
	 * @param int    $account_id  Only this account's entries made by a Facebook import (0: every account).
	 * @return array<string, int> Address => post id.
	 */
	public static function address_map( bool $comments = false, string $network_key = 'facebook', int $account_id = 0 ): array {
		$key   = Wall::meta_key( 'remote_url' );
		$scope = self::account_scope( $account_id );
		$args  = array(
			'post_type'      => Wall::post_type(),
			'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' ),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a command run by hand.
				array(
					'key'     => $key,
					'value'   => 'facebook.com',
					'compare' => 'LIKE',
				),
				...$scope['meta'],
			),
		);
		if ( $scope['tax'] ) {
			$args['tax_query'] = $scope['tax']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the account is a taxonomy.
		}
		if ( '' !== $network_key ) {
			$args['meta_query'][] = array(
				'key'   => Wall::meta_key( 'network_key' ),
				'value' => $network_key,
			);
		}
		$out = array();
		foreach ( array_chunk( array_map( 'intval', get_posts( $args ) ), self::CHUNK ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			foreach ( $chunk as $id ) {
				$stored = (string) get_post_meta( $id, $key, true );
				$url    = $comments ? self::comment_url( $stored ) : self::canonical_url( $stored );
				if ( '' !== $url && ( $comments || ! str_contains( $stored, 'comment_id=' ) ) ) {
					$out[ $url ] = $id;
				}
			}
		}
		return $out;
	}

	/**
	 * Every address a timeline entry already has, on any network (so a collected address is never given twice).
	 *
	 * @param bool $comments Whether to read comment addresses.
	 * @return list<string>
	 */
	public static function existing_urls( bool $comments = false ): array {
		$key  = Wall::meta_key( 'remote_url' );
		$ids  = get_posts(
			array(
				'post_type'      => Wall::post_type(),
				'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a command run by hand.
					array(
						'key'     => $key,
						'value'   => 'facebook.com',
						'compare' => 'LIKE',
					),
				),
			)
		);
		$urls = array();
		foreach ( array_chunk( array_map( 'intval', $ids ), self::CHUNK ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			foreach ( $chunk as $id ) {
				$stored    = (string) get_post_meta( $id, $key, true );
				$canonical = $comments ? self::comment_url( $stored ) : self::canonical_url( $stored );
				if ( '' !== $canonical ) {
					$urls[ $canonical ] = true;
				}
			}
		}
		return array_keys( $urls );
	}

	/**
	 * Decodes a collector file as it was saved (header fields such as `timezone` and `collector` included).
	 *
	 * @param string $real A real path the caller already checked.
	 * @return array<string, mixed>|WP_Error The file's data, with an `items` list.
	 */
	public static function decode_file( string $real ): array|WP_Error {
		$bytes = (int) filesize( $real );
		if ( $bytes > Facebook_Mapper::read_budget() ) {
			return Facebook_Mapper::too_big( $bytes );
		}
		$json = (string) Files::read( $real );
		$data = json_decode( $json, true );
		if ( null === $data ) {
			// A file whose long rows were cut at a fixed length may hold an emoji split in two: JavaScript writes the
			// half as a lone \udXXX escape and PHP refuses it. This is JSON text, not HTML.
			$json = (string) preg_replace( '/\\\\ud[89ab][0-9a-f]{2}(?!\\\\ud[c-f][0-9a-f]{2})/i', '', $json );
			$json = (string) preg_replace( '/(?<!\\\\ud[89ab][0-9a-f]{2})\\\\ud[c-f][0-9a-f]{2}/i', '', $json );
			$data = json_decode( $json, true );
		}
		if ( ! is_array( $data ) || ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return new WP_Error( 'flaghoist_log_import_links_file', __( 'That is not a file made by the link collector (no "items" list).', 'flaghoist-log-import' ) );
		}
		/**
		 * A JSON object: string keys.
		 *
		 * @var array<string, mixed> $data
		 */
		return $data;
	}

	/**
	 * The one time zone the files of a run were collected in: only when every file records one and they all record the
	 * same. Rows show their day and minute in the browser's time zone, so a run that mixes zones, or holds a file that
	 * does not say, cannot be read in one zone.
	 *
	 * @param array<int, string> $zones What read_file() gave for each file ('' for none).
	 * @return DateTimeZone|null
	 */
	public static function common_zone( array $zones ): ?DateTimeZone {
		$names = array_unique( $zones );
		if ( 1 !== count( $names ) || '' === reset( $names ) ) {
			return null;
		}
		try {
			return new DateTimeZone( (string) reset( $names ) );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Reads a collector file.
	 *
	 * @param string $path File (inside the folders an import may read).
	 * @param string $zone Set to the time zone the file records (`timezone`: the browser's, in which the rows show their
	 *                     day and minute), or to '' when it records none or something that is no time zone.
	 * @return list<Row>|WP_Error
	 */
	public static function read_file( string $path, string &$zone = '' ): array|WP_Error {
		$zone = '';
		$real = Sources::allowed_path( $path );
		if ( is_wp_error( $real ) ) {
			return $real;
		}
		$data = self::decode_file( $real );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$named = is_string( $data['timezone'] ?? null ) ? trim( $data['timezone'] ) : '';
		if ( '' !== $named ) {
			try {
				$zone = ( new DateTimeZone( $named ) )->getName();
			} catch ( Exception $e ) {
				$zone = '';
			}
		}
		$items = array();
		foreach ( (array) $data['items'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['url'] ) || ! is_string( $item['url'] ) ) {
				continue;
			}
			$time = null;
			if ( ! empty( $item['time'] ) && is_string( $item['time'] ) ) {
				$parsed = strtotime( $item['time'] );
				$time   = $parsed ? $parsed : null;
			}
			$items[] = array(
				'url'  => $item['url'],
				'text' => is_string( $item['text'] ?? null ) ? $item['text'] : '',
				'time' => $time,
				'tail' => is_string( $item['tail'] ?? null ) ? $item['tail'] : '',
				'day'  => is_string( $item['day'] ?? null ) ? $item['day'] : '',
			);
		}
		return $items;
	}

	/**
	 * Who could see a post or comment, as the Activity-log row says it just before the time: Public, Friends, Friends of
	 * friends, Custom (selected people), Only me, Public group, Private group. "Public Hidden from profile" (or "... from
	 * Page") is still Public. Empty when the row shows none.
	 *
	 * @param string $text A row's text.
	 * @param string $tail The end of the row's full text when the collector saved it.
	 * @return string
	 */
	public static function audience_of( string $text, string $tail = '' ): string {
		$end = '' !== $tail ? $tail : $text;
		if ( ! preg_match( '/^(.*?)\s*\d{1,2}:\d{2}\s*View\s*$/su', $end, $m ) ) {
			return '';
		}
		if ( preg_match( '/(Public group|Private group|Friends of friends|Only me|Custom|Friends|Public)(?:\s+Hidden from (?:profile|Page))?$/u', trim( $m[1] ), $a ) ) {
			return $a[1];
		}
		return '';
	}

	/**
	 * Whether an audience means the timeline entry must not be public: anything but a plain "Public" (a group, even a
	 * public one, counts as private).
	 *
	 * @param string $audience From audience_of().
	 * @return bool
	 */
	public static function is_private_audience( string $audience ): bool {
		return '' !== $audience && 'Public' !== $audience;
	}

	/**
	 * The audience of each collected row, by the row's clean address.
	 *
	 * @param array<int, array<string, mixed>> $items    From read_file().
	 * @param bool                             $comments Whether the addresses are comments'.
	 * @return array<string, string> Address => audience (rows without one are left out).
	 */
	public static function audiences( array $items, bool $comments = false ): array {
		$out = array();
		foreach ( $items as $item ) {
			$given = (string) ( $item['url'] ?? '' );
			$url   = $comments ? self::comment_url( $given ) : self::canonical_url( $given );
			$aud   = self::audience_of( (string) ( $item['text'] ?? '' ), (string) ( $item['tail'] ?? '' ) );
			if ( '' !== $url && '' !== $aud && ( $comments || ! str_contains( $given, 'comment_id=' ) ) ) {
				$out[ $url ] = $aud;
			}
		}
		return $out;
	}

	/**
	 * Which timeline entries must become private: those whose address is known (already on the entry, or just matched)
	 * and whose row says the audience was not Public.
	 *
	 * @param array<int, string>    $matched     Post id => address just matched (not written yet).
	 * @param array<string, string> $audiences   From audiences().
	 * @param bool                  $comments    Whether the addresses are comments'.
	 * @param string                $network_key The network the entries are on.
	 * @param int                   $account_id  Only this account's entries made by a Facebook import (0: every account).
	 * @return array{private: array<int, string>, known: array<int, bool>, already: int, public: int, unknown: int} Private: id => audience (published now).
	 */
	public static function privacy_plan( array $matched, array $audiences, bool $comments = false, string $network_key = 'facebook', int $account_id = 0 ): array {
		foreach ( self::address_map( $comments, $network_key, $account_id ) as $url => $id ) {
			if ( ! isset( $matched[ $id ] ) ) {
				$matched[ $id ] = $url;
			}
		}
		$plan = array(
			'private' => array(),
			'known'   => array(),
			'already' => 0,
			'public'  => 0,
			'unknown' => 0,
		);
		foreach ( $matched as $id => $url ) {
			if ( ! isset( $audiences[ $url ] ) ) {
				// An address from before, with no row in these files: nothing is known, nothing is changed.
				continue;
			}
			$audience             = $audiences[ $url ];
			$plan['known'][ $id ] = true;
			if ( ! self::is_private_audience( $audience ) ) {
				++$plan['public'];
				continue;
			}
			$status = get_post_status( $id );
			if ( 'private' === $status ) {
				++$plan['already'];
			} elseif ( 'publish' === $status && ! self::released( $id ) ) {
				$plan['private'][ $id ] = $audience;
			}
		}
		return $plan;
	}

	/**
	 * One account's published entries from Facebook, of a kind, whose audience no file told: they never appeared in
	 * the collected rows (not found, or their group / deleted original is not listed). On request they are made private,
	 * since nothing says they were public.
	 *
	 * @param bool             $comments    Comments (kind reply) or posts.
	 * @param array<int, bool> $known       Ids with a known audience, from privacy_plan()['known'].
	 * @param string           $network_key The network the entries are on (the account's).
	 * @param int              $account_id  The account whose entries these are: only its entries made by a Facebook
	 *                                      import (remote ids `facebook-…`) are ever touched; nothing without one.
	 * @return array<int, string> Post id => the note to store as the audience.
	 */
	public static function unseen_entries( bool $comments, array $known, string $network_key, int $account_id ): array {
		if ( $account_id < 1 ) {
			return array();
		}
		$args                = self::query_args( $network_key, $comments, array(), $account_id );
		$args['post_status'] = 'publish';
		$args['fields']      = 'ids';
		$out                 = array();
		foreach ( get_posts( $args ) as $id ) {
			$id = $id instanceof WP_Post ? $id->ID : (int) $id;
			if ( ! isset( $known[ $id ] ) && ! self::released( $id ) ) {
				$out[ $id ] = self::UNSEEN;
			}
		}
		return $out;
	}

	/**
	 * Whether a person made this entry public after reviewing it (the timeline's list, "Make public", or any other way
	 * back from private to published): a later run must never overrule that.
	 *
	 * @param int $id Post id.
	 * @return bool
	 */
	public static function released( int $id ): bool {
		$key = Wall::meta_key( 'audience_released' );
		return '' !== $key && '' !== (string) get_post_meta( $id, $key, true );
	}

	/**
	 * Makes entries private (only ones that are published now and that no person made public), with their audience note,
	 * through the archive API.
	 *
	 * @param array<int, string> $entries Post id => audience, from privacy_plan() or unseen_entries().
	 * @return int Changed.
	 */
	public static function apply_privacy( array $entries ): int {
		$changed = 0;
		foreach ( $entries as $id => $audience ) {
			$id = (int) $id;
			if ( 'publish' !== get_post_status( $id ) || Wall::post_type() !== get_post_type( $id ) || self::released( $id ) ) {
				continue;
			}
			$result = Wall::update(
				$id,
				array(
					'status'   => 'private',
					'audience' => (string) $audience,
				)
			);
			if ( true === $result ) {
				++$changed;
			}
		}
		return $changed;
	}

	/**
	 * Writes the matched addresses (only onto entries that still have none), through the archive API.
	 *
	 * @param array<int, string> $matched Post id => address.
	 * @return int Written.
	 */
	public static function apply( array $matched ): int {
		$written = 0;
		$key     = Wall::meta_key( 'remote_url' );
		foreach ( $matched as $id => $url ) {
			$id = (int) $id;
			if ( Wall::post_type() !== get_post_type( $id ) || '' !== (string) get_post_meta( $id, $key, true ) ) {
				continue;
			}
			if ( true === Wall::update( $id, array( 'remote_post_url' => (string) $url ) ) ) {
				++$written;
			}
		}
		return $written;
	}
}
