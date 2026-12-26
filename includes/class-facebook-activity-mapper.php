<?php
/**
 * Reads a Facebook PAGE's history from Activity-log files made by the link collector (tools/facebook-link-collector.js)
 * and maps it to timeline items.
 *
 * Used when no data export exists for a Page: the rows the Activity log shows are then the only copy of the Page's posts.
 * A row gives the text (on one line in `text`; with its line breaks in `lines`, when the file has that field), the day,
 * the minute, the post's own address and the audience; it gives no picture. So a Page post becomes a text entry with its
 * real address and date; the comments the Page wrote become replies (a comment under one of the Page's own posts, when
 * that post is on the timeline, becomes the next post of a thread, as on X and Bluesky).
 *
 * Rows that are not something the Page wrote are left out and counted: likes and reactions, profile picture / cover
 * photo / bio changes, albums, and rows with no words left once Facebook's own wording is removed (a picture or a video
 * alone, which the Activity log does not give).
 *
 * The rows are plain text (what the browser showed), read with Facebook's English wording. Pure: no database, no web
 * request. The runner does the writing.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activity-log rows of a Facebook Page -> timeline items.
 *
 * @phpstan-type Row array{url: string, text: string, tail: string, day: string, lines: string}
 * @phpstan-type Entry array{item: array<string, mixed>, link_url: string, ref: string, notes: list<string>, self_parent: string, audience: string}
 */
final class Facebook_Activity_Mapper {

	/**
	 * How long the collector's one-line `text` is at most (a row without `lines` keeps nothing longer, apart from its
	 * last 80 characters in `tail`).
	 */
	public const TEXT_CUT = 1500;

	/**
	 * What a Page does, as the Activity log words it after the Page's name ("Example Page updated their status."). A post.
	 */
	public const POST_VERBS = '(?:updated (?:their|his|her|its) status|shared (?:a|an) (?:link|post|event|Page|photo|video|memory|album|reel|story|note|live video)|shared (?:\d+|a few) (?:photos|videos|posts)|added (?:a new|\d+ new) (?:photo|photos|video|videos)(?: to the album[^.]*)?|posted (?:a|an) (?:link|photo|video|note)|was live|wrote a note)';

	/** Housekeeping that is no post: left out. */
	public const PROFILE_VERBS = '(?:updated (?:their|his|her|its) (?:profile picture|cover photo|bio|website|phone number|address|hours|category|description|info|username|name)|changed (?:their|his|her|its) (?:profile picture|cover photo|name|username|category)|created the album|added (?:a|an) (?:category|website|address))';

	/** Audiences a row may show (Facebook's wording), removed from the text. */
	public const AUDIENCES = 'Public group|Private group|Friends of friends|Only me|Custom|Friends|Public';

	/**
	 * Reads a collector file (only inside the folders an import may read).
	 *
	 * @param string $path File.
	 * @return array{items: list<Row>, timezone: string, source: string}|WP_Error Timezone: the browser's, '' when the collector did not record it.
	 */
	public static function open( string $path ): array|WP_Error {
		$real = Sources::allowed_path( $path );
		if ( is_wp_error( $real ) ) {
			return $real;
		}
		$data = Facebook_Links::decode_file( $real );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$items = array();
		foreach ( (array) $data['items'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['url'] ) || ! is_string( $item['url'] ) ) {
				continue;
			}
			$items[] = array(
				'url'   => $item['url'],
				'text'  => is_string( $item['text'] ?? null ) ? $item['text'] : '',
				'tail'  => is_string( $item['tail'] ?? null ) ? $item['tail'] : '',
				'day'   => is_string( $item['day'] ?? null ) ? $item['day'] : '',
				'lines' => is_string( $item['lines'] ?? null ) ? $item['lines'] : '',
			);
		}
		return array(
			'items'    => $items,
			'timezone' => is_string( $data['timezone'] ?? null ) ? $data['timezone'] : '',
			'source'   => is_string( $data['source'] ?? null ) ? $data['source'] : '',
		);
	}

	/**
	 * The name the rows give the Page: the words most rows start with, before what it did ("Example Page shared a link.").
	 *
	 * @param array<int, array<string, string>> $items Rows.
	 * @phpstan-param list<Row> $items
	 * @return string '' when no row says.
	 */
	public static function page_name( array $items ): string {
		$names = array();
		foreach ( $items as $item ) {
			$text = self::strip_day( self::one_line( $item ) );
			if ( preg_match( '/^(.{2,80}?) (?:updated|shared|added|posted|commented|replied|likes|liked|reacted|Shared from|was live|wrote|changed|created)\b/u', $text, $m ) && ! str_starts_with( $m[1], 'You ' ) && 'You' !== $m[1] ) {
				$names[ $m[1] ] = ( $names[ $m[1] ] ?? 0 ) + 1;
			}
		}
		if ( ! $names ) {
			return '';
		}
		arsort( $names );
		return (string) array_key_first( $names );
	}

	/**
	 * The row's text on one line, as long as it can be had: the one-line text, completed with the saved end of the row
	 * when the collector cut it.
	 *
	 * @param array<string, string> $item A row.
	 * @phpstan-param Row $item
	 * @return string
	 */
	public static function one_line( array $item ): string {
		if ( '' !== $item['lines'] ) {
			return trim( (string) preg_replace( '/\s+/u', ' ', $item['lines'] ) );
		}
		return self::uncut( $item['text'], $item['tail'] );
	}

	/**
	 * A cut text joined back to its saved end: when the end starts with what the text ends with, the whole text is back;
	 * otherwise the missing middle is marked "[…]".
	 *
	 * @param string $text The cut text.
	 * @param string $tail The row's last characters.
	 * @return string
	 */
	public static function uncut( string $text, string $tail ): string {
		if ( '' === $tail || mb_strlen( $text, 'UTF-8' ) < self::TEXT_CUT - 2 || false !== mb_strpos( $text, $tail, 0, 'UTF-8' ) ) {
			return $text;
		}
		$len = mb_strlen( $tail, 'UTF-8' );
		for ( $k = $len - 1; $k >= 10; $k-- ) {
			$start = mb_substr( $tail, 0, $k, 'UTF-8' );
			if ( mb_substr( $text, -$k, null, 'UTF-8' ) === $start ) {
				return $text . mb_substr( $tail, $k, null, 'UTF-8' );
			}
		}
		return rtrim( $text ) . ' […] ' . ltrim( $tail );
	}

	/**
	 * Whether the row lost part of its text (a cut the end could not repair).
	 *
	 * @param array<string, string> $item A row.
	 * @phpstan-param Row $item
	 * @return bool
	 */
	public static function was_cut( array $item ): bool {
		return '' === $item['lines'] && str_contains( self::uncut( $item['text'], $item['tail'] ), ' […] ' ) && ! str_contains( $item['text'], ' […] ' );
	}

	/**
	 * The text without the day header some rows start with ("23 September 2026 ...").
	 *
	 * @param string $text Row text.
	 * @return string
	 */
	private static function strip_day( string $text ): string {
		return (string) preg_replace( '/^\s*\d{1,2} (?:January|February|March|April|May|June|July|August|September|October|November|December) \d{4}\s+/u', '', $text );
	}

	/**
	 * Removes Facebook's own words at the end of a row: "By <admin>", the audience, the time and "View".
	 *
	 * @param string $text Row text (line breaks allowed).
	 * @return string
	 */
	private static function strip_footer( string $text ): string {
		$name = '(?:\p{Lu}[\p{L}\'’.-]*\s+){0,4}\p{Lu}[\p{L}\'’.-]*';
		return (string) preg_replace( '/\s*(?:\bBy\s+' . $name . '\s*)?(?:(?:' . self::AUDIENCES . ')(?:\s+Hidden from (?:profile|Page))?\s*)?\d{1,2}:\d{2}\s*View\s*$/u', '', $text );
	}

	/**
	 * Understands one row.
	 *
	 * @param array<string, string> $item A row.
	 * @phpstan-param Row $item
	 * @param string                $page The Page's name as the rows give it.
	 * @return array{what: string, target: string, own: bool, text: string, audience: string} What: post, comment, like,
	 *         profile, album or other; target: whom a comment answered; own: a comment under the Page's own post.
	 */
	public static function parse( array $item, string $page ): array {
		$audience = Facebook_Links::audience_of( $item['text'], $item['tail'] );
		$raw      = '' !== $item['lines'] ? $item['lines'] : self::uncut( $item['text'], $item['tail'] );
		$raw      = trim( str_replace( array( "\r\n", "\r" ), "\n", $raw ) );
		$text     = self::strip_footer( self::strip_day( $raw ) );
		$out      = array(
			'what'     => 'other',
			'target'   => '',
			'own'      => false,
			'text'     => '',
			'audience' => $audience,
		);
		$actor    = '' !== $page ? preg_quote( $page, '/' ) : '\S.{0,79}?';

		if ( preg_match( '/^\s*You created the album\b/u', $text ) ) {
			$out['what'] = 'album';
			return $out;
		}
		if ( preg_match( '/^\s*' . $actor . '\s+(?:likes|liked|reacted to)\s/u', $text ) ) {
			$out['what'] = 'like';
			return $out;
		}
		if ( preg_match( '/^\s*' . $actor . '\s+' . self::PROFILE_VERBS . '\b/u', $text ) ) {
			$out['what'] = 'profile';
			return $out;
		}
		if ( preg_match( '/^\s*' . $actor . '\s+(?:commented on|replied to)\s+(.+?)\s+(post|photo|link|reel|video|album|comment|event|status|story|note|live video)\.\s*/su', $text, $m ) ) {
			$whose = trim( $m[1] );
			if ( preg_match( '/^(?:their|his|her|its) own$/u', $whose ) ) {
				$target = $page;
			} else {
				$target = (string) preg_replace( '/[\'’]s$/u', '', $whose );
				$target = (string) preg_replace( '/^(?:a|an)$/u', '', $target );
			}
			$out['what']   = 'comment';
			$out['target'] = $target;
			$out['own']    = '' !== $page && $target === $page && 'comment' !== $m[2];
			$out['text']   = trim( substr( $text, strlen( $m[0] ) ) );
			return $out;
		}
		if ( preg_match( '/^\s*' . $actor . '\s+' . self::POST_VERBS . '\.\s*/su', $text, $m ) || preg_match( '/^\s*' . $actor . '\s+Shared from Instagram\s*/su', $text, $m ) ) {
			$out['what'] = 'post';
			$out['text'] = trim( substr( $text, strlen( $m[0] ) ) );
			return $out;
		}
		if ( '' !== $page && preg_match( '/^\s*' . $actor . '\s+/u', $text, $m ) ) {
			// The Page's name and then its words, with no wording of Facebook's in between (seen on old rows).
			$out['what'] = 'post';
			$out['text'] = trim( substr( $text, strlen( $m[0] ) ) );
			return $out;
		}
		if ( '' !== $page && preg_match( '/^\s*\d{1,2}:\d{2}\s*View\s*$|^\s*$/u', $text ) ) {
			// Only a day, an admin and a time: a picture or a video; nothing to keep (empty text).
			$out['what'] = 'post';
		}
		return $out;
	}

	/**
	 * The address a row gives, cleaned: a post's permalink, or for a comment the post's permalink plus the comment's id.
	 * Facebook pages that the profile cleaner does not know (an event's post) keep their path and the parameters that
	 * say which post or comment.
	 *
	 * @param string $url     As collected.
	 * @param bool   $comment Whether the row is a comment.
	 * @return string '' when it is not a facebook.com address.
	 */
	public static function clean_url( string $url, bool $comment ): string {
		$clean = $comment ? Facebook_Links::comment_url( $url ) : Facebook_Links::canonical_url( $url );
		if ( '' !== $clean ) {
			return $clean;
		}
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) || ! preg_match( '/^(?:www\.|m\.|web\.|mbasic\.)?facebook\.com$/i', $parts['host'] ) ) {
			return '';
		}
		parse_str( $parts['query'] ?? '', $query );
		$names = $comment ? array( 'post_id', 'story_fbid', 'id', 'fbid', 'set', 'comment_id', 'reply_comment_id' ) : array( 'post_id', 'story_fbid', 'id', 'fbid', 'set', 'v' );
		$keep  = array_filter( array_intersect_key( $query, array_flip( $names ) ), static fn( $value ): bool => is_string( $value ) && '' !== $value );
		ksort( $keep );
		return 'https://www.facebook.com/' . trim( $parts['path'], '/' ) . '/' . ( $keep ? '?' . http_build_query( $keep ) : '' );
	}

	/**
	 * The post a comment is under: its address without the comment's ids.
	 *
	 * @param string $comment_url From clean_url( ..., true ).
	 * @return string
	 */
	public static function post_of_comment( string $comment_url ): string {
		$parts = wp_parse_url( $comment_url );
		if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
			return '';
		}
		parse_str( $parts['query'] ?? '', $query );
		unset( $query['comment_id'], $query['reply_comment_id'] );
		return 'https://www.facebook.com' . $parts['path'] . ( $query ? '?' . http_build_query( $query ) : '' );
	}

	/**
	 * The remote id of a row on the timeline: the account and the row's own address (the Activity log gives no post id,
	 * but each row's "View" address is that post's or comment's own). The account is part of it so the same Page post
	 * can be copied to a second account (a Page that was renamed and is also kept under its old name).
	 *
	 * @param int    $account_id The account.
	 * @param string $url        From clean_url().
	 * @return string
	 */
	public static function remote_id( int $account_id, string $url ): string {
		return 'facebook-activity:' . $account_id . ':' . sha1( $url );
	}

	/**
	 * A row's date as ISO 8601 UTC, from its day and the minute it shows, read in the browser's time zone.
	 *
	 * @param array<string, string> $item A row.
	 * @phpstan-param Row $item
	 * @param DateTimeZone          $tz   The zone the Activity log was shown in.
	 * @return array{iso: string, minute_known: bool} Iso: '' when there is no day.
	 */
	public static function date_of( array $item, DateTimeZone $tz ): array {
		$when = Facebook_Links::when_of( $item['text'], $item['tail'] );
		$day  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $item['day'] ) ? $item['day'] : (string) $when['day'];
		$none = array(
			'iso'          => '',
			'minute_known' => false,
		);
		if ( '' === $day ) {
			return $none;
		}
		$minute = $when['minute'] ?? 12 * 60;
		try {
			$local = new DateTimeImmutable( sprintf( '%s %02d:%02d:00', $day, intdiv( $minute, 60 ), $minute % 60 ), $tz );
		} catch ( Exception $e ) {
			unset( $e );
			return $none;
		}
		return array(
			'iso'          => $local->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
			'minute_known' => null !== $when['minute'],
		);
	}

	/**
	 * The text as timeline blocks. A web address Facebook shortened for display ("https://example.com/long-pa.../") is
	 * no longer a working address: it is kept as text, not as a link.
	 *
	 * @param string $text The Page's words (plain text).
	 * @return array{html: string, shortened: int} Shortened: how many such addresses.
	 */
	public static function blocks( string $text ): array {
		$shortened = 0;
		$text      = (string) preg_replace_callback(
			'#https?://(\S*?\.\.\.\S*)#u',
			static function ( array $m ) use ( &$shortened ): string {
				++$shortened;
				return $m[1];
			},
			$text
		);
		return array(
			'html'      => Common::text_to_blocks( $text ),
			'shortened' => $shortened,
		);
	}

	/**
	 * The first full web address in a post's words that is not Facebook's own (the link card's).
	 *
	 * @param string $text The Page's words (plain text).
	 * @return string
	 */
	public static function link_of( string $text ): string {
		if ( preg_match_all( '#https?://[^\s<>"]+#u', $text, $m ) ) {
			foreach ( $m[0] as $url ) {
				$url = rtrim( $url, '.,;:!?\'")]}' );
				if ( ! str_contains( $url, '...' ) && ! preg_match( '#^https?://([a-z0-9-]+\.)*(facebook|fb)\.(com|me)/#i', $url ) ) {
					return $url;
				}
			}
		}
		return '';
	}

	/**
	 * Maps every row of a file, oldest first.
	 *
	 * @param array<string, mixed> $file From open().
	 * @phpstan-param array{items: list<Row>} $file
	 * @param array<string, mixed> $ctx  { network_key, account_id, page (the Page's name, '' = from the rows), timezone
	 *                                   (DateTimeZone), before (Y-m-d: only rows of earlier days, '' = all) }.
	 * @return array{entries: list<Entry>, problems: list<array{ref: string, kind: string, text: string}>, counts: array{posts: int, comments: int, likes: int, profile: int, empty: int, later: int}, page: string}
	 */
	public static function map_all( array $file, array $ctx ): array {
		$page       = is_string( $ctx['page'] ?? null ) && '' !== $ctx['page'] ? $ctx['page'] : self::page_name( $file['items'] );
		$tz         = $ctx['timezone'] ?? null;
		$tz         = $tz instanceof DateTimeZone ? $tz : wp_timezone();
		$before     = (string) ( $ctx['before'] ?? '' );
		$account_id = (int) $ctx['account_id'];
		$out        = array(
			'entries'  => array(),
			'problems' => array(),
			'counts'   => array(
				'posts'    => 0,
				'comments' => 0,
				'likes'    => 0,
				'profile'  => 0,
				'empty'    => 0,
				'later'    => 0,
			),
			'page'     => $page,
		);
		$seen       = array();
		foreach ( $file['items'] as $item ) {
			$row     = self::parse( $item, $page );
			$comment = 'comment' === $row['what'];
			$url     = self::clean_url( $item['url'], $comment );
			$ref     = ( '' !== $item['day'] ? $item['day'] . ' ' : '' ) . mb_substr( self::strip_day( self::one_line( $item ) ), 0, 60, 'UTF-8' );

			if ( 'like' === $row['what'] ) {
				++$out['counts']['likes'];
				continue;
			}
			if ( in_array( $row['what'], array( 'profile', 'album' ), true ) ) {
				++$out['counts']['profile'];
				continue;
			}
			if ( '' === $url || isset( $seen[ $url ] ) ) {
				// Not an address of a post (or the same row twice).
				continue;
			}
			$seen[ $url ] = true;

			$date = self::date_of( $item, $tz );
			if ( '' === $date['iso'] ) {
				$out['problems'][] = array(
					'ref'  => $ref,
					'kind' => 'skipped',
					'text' => __( 'The row shows no day, so it is not imported (an import never dates a post "now").', 'flaghoist-log-import' ),
				);
				continue;
			}
			if ( '' !== $before ) {
				$local_day = ( new DateTimeImmutable( $date['iso'] ) )->setTimezone( $tz )->format( 'Y-m-d' );
				if ( $local_day >= $before ) {
					++$out['counts']['later'];
					continue;
				}
			}
			if ( 'other' === $row['what'] || '' === trim( $row['text'] ) ) {
				++$out['counts']['empty'];
				$out['problems'][] = array(
					'ref'  => $ref,
					'kind' => 'skipped',
					'text' => 'other' === $row['what']
						? __( 'Not understood as something the Page wrote, so it is left out.', 'flaghoist-log-import' )
						: __( 'No words in it (a picture or a video alone: the Activity log does not give them), so there is nothing to keep.', 'flaghoist-log-import' ),
				);
				continue;
			}

			$notes  = array();
			$blocks = self::blocks( $row['text'] );
			if ( $blocks['shortened'] ) {
				$notes[] = __( 'Facebook showed a web address shortened ("..."): it is kept as text, it no longer works as a link.', 'flaghoist-log-import' );
			}
			if ( self::was_cut( $item ) ) {
				$notes[] = __( 'The collector kept only the start and the end of this long text: the middle is marked […].', 'flaghoist-log-import' );
			}
			if ( ! $date['minute_known'] ) {
				$notes[] = __( 'The row shows no time: it is dated at noon of its day.', 'flaghoist-log-import' );
			}

			$item_out    = array(
				'network_key'     => (string) $ctx['network_key'],
				'account_id'      => $account_id,
				'origin'          => 'import',
				'kind'            => $comment ? 'reply' : 'post',
				'content_html'    => $blocks['html'],
				'published_gmt'   => $date['iso'],
				'status'          => 'publish',
				'remote_post_id'  => self::remote_id( $account_id, $url ),
				'remote_post_url' => $url,
			);
			$self_parent = '';
			if ( $comment ) {
				$under = self::post_of_comment( $url );
				if ( '' !== $under ) {
					$item_out['reference_url'] = $under;
				}
				if ( '' !== $row['target'] ) {
					$item_out['quoted'] = array_filter(
						array(
							'author_name' => $row['target'],
							'url'         => $under,
						)
					);
				}
				if ( $row['own'] && '' !== $under ) {
					$self_parent = self::remote_id( $account_id, $under );
				}
				++$out['counts']['comments'];
			} else {
				++$out['counts']['posts'];
			}

			$out['entries'][] = array(
				'item'        => $item_out,
				'link_url'    => $comment ? '' : self::link_of( $row['text'] ),
				'ref'         => $ref,
				'notes'       => $notes,
				'self_parent' => $self_parent,
				'audience'    => $row['audience'],
			);
		}//end foreach
		usort(
			$out['entries'],
			static fn( array $a, array $b ): int => array( $a['item']['published_gmt'], $a['item']['remote_post_id'] ) <=> array( $b['item']['published_gmt'], $b['item']['remote_post_id'] )
		);
		return $out;
	}
}
