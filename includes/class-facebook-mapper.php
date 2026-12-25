<?php
/**
 * Turns a Facebook "Download your information" export (JSON format, the .zip or its unzipped folder) into the items
 * Flaghoist Log's archive API takes. Pure apart from reading the export's own files: no web request, no database.
 *
 * What it reads (a PROFILE export; a Page has its own export, with other files):
 * - `your_facebook_activity/posts/your_posts__check_ins__photos_and_videos_N.json`: your posts (status updates, shared
 *   links, photos, events, reels, shares from Instagram and YouTube...);
 * - `your_facebook_activity/posts/posts_on_other_pages_and_profiles.json`: what you wrote on other people's timelines;
 * - `your_facebook_activity/comments_and_reactions/comments.json`: your comments on other people's posts, photos and
 *   links, and your replies, which become `reply` entries like on every other source;
 * - the pictures themselves, in `your_facebook_activity/posts/media/`.
 *
 * Facebook's JSON has three quirks this class answers: every string is UTF-8 read as Latin-1 ("Ã©" for "é"), so each
 * is repaired; posts carry no id and no address, so the id is a hash of when and what and the only address that can be
 * made is a photo's (its file name is the photo's id); and a comment says whom it answered but never where, so a reply
 * names a person, not a link.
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
 * Facebook export reader and mapper.
 *
 * @phpstan-type Export array{type: string, root: string, posts: array<mixed>, other: array<mixed>, comments: array<mixed>, user: array{name: string}}
 * @phpstan-type Mapped array{item: array<string, mixed>, media: list<array{uri: string, alt: string}>, link_url: string, ref: string, notes: list<string>, videos: int}
 */
final class Facebook_Mapper {

	public const POSTS_DIR    = 'your_facebook_activity/posts/';
	public const COMMENTS     = 'your_facebook_activity/comments_and_reactions/comments.json';
	public const OTHER_PAGES  = 'your_facebook_activity/posts/posts_on_other_pages_and_profiles.json';
	public const PROFILE_INFO = 'personal_information/profile_information/profile_information.json';

	/** Largest picture read from an export, in bytes (20 MB). */
	public const MAX_PICTURE = 20971520;

	/**
	 * The folder in front of the export's own paths inside each zip read in this request (zip path => prefix).
	 *
	 * @var array<string, string>
	 */
	private static array $prefixes = array();

	/**
	 * How many bytes of JSON this request can read whole: about a fifth of the memory still free (decoding takes several
	 * times the file's size). No limit when PHP has none (WP-CLI usually).
	 *
	 * @return int
	 */
	public static function read_budget(): int {
		return Common::read_limit();
	}

	/**
	 * The error for files too large to read in this request, pointing to WP-CLI.
	 *
	 * @param int $bytes What would be read.
	 * @return WP_Error
	 */
	public static function too_big( int $bytes ): WP_Error {
		return new WP_Error(
			'flaghoist_log_import_too_big',
			sprintf(
				/* translators: 1: size of the files, 2: what this request can read. */
				__( 'This export is too large to read in one web request here (%1$s to read, about %2$s possible). Import it with WP-CLI instead: wp flaghoist-log-import run <path> --account=<id>', 'flaghoist-log-import' ),
				size_format( $bytes ),
				size_format( self::read_budget() )
			)
		);
	}

	/**
	 * The folder in front of the export's own paths in a zip ('' when they are at the top), found once per zip.
	 *
	 * @param ZipArchive $zip  The open zip.
	 * @param string     $path Its path (the cache key).
	 * @return string
	 */
	public static function zip_prefix( ZipArchive $zip, string $path ): string {
		if ( isset( self::$prefixes[ $path ] ) ) {
			return self::$prefixes[ $path ];
		}
		$prefix = '';
		for ( $i = 0, $count = $zip->count(); $i < $count; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			$at   = strpos( $name, 'your_facebook_activity/' );
			if ( false !== $at ) {
				$prefix = substr( $name, 0, $at );
				break;
			}
		}
		self::$prefixes[ $path ] = $prefix;
		return $prefix;
	}

	/**
	 * Repairs Facebook's text encoding: a string whose characters are all below U+0100 is UTF-8 bytes read as Latin-1
	 * and is converted back; a string that already holds real Unicode (a character above U+00FF) is left alone.
	 *
	 * @param mixed $value Any JSON value.
	 * @return mixed The same value with every string repaired.
	 */
	public static function fix( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'fix' ), $value );
		}
		if ( ! is_string( $value ) || '' === $value || preg_match( '/^[\x00-\x7F]*$/', $value ) || preg_match( '/[^\x00-\xFF]/u', $value ) ) {
			return $value;
		}
		$bytes = mb_convert_encoding( $value, 'ISO-8859-1', 'UTF-8' );
		return ( is_string( $bytes ) && mb_check_encoding( $bytes, 'UTF-8' ) ) ? $bytes : $value;
	}

	/**
	 * Opens an export.
	 *
	 * @param string $path A folder or a .zip.
	 * @return Export|WP_Error
	 */
	public static function open( string $path ): array|WP_Error {
		$posts_files = array();
		$zip         = null;
		if ( is_dir( $path ) ) {
			$type  = 'dir';
			$root  = rtrim( $path, '/' );
			$read  = static function ( string $relative ) use ( $root ): ?string {
				return Files::read( $root . '/' . $relative );
			};
			$size  = static function ( string $relative ) use ( $root ): int {
				$file = $root . '/' . $relative;
				return is_file( $file ) ? (int) filesize( $file ) : 0;
			};
			$found = glob( $root . '/' . self::POSTS_DIR . 'your_posts__check_ins__photos_and_videos_*.json' );
			foreach ( is_array( $found ) ? $found : array() as $file ) {
				$posts_files[] = substr( $file, strlen( $root ) + 1 );
			}
		} elseif ( is_file( $path ) && class_exists( ZipArchive::class ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
				return new WP_Error( 'flaghoist_log_import_zip', __( 'That .zip file could not be opened.', 'flaghoist-log-import' ) );
			}
			$type   = 'zip';
			$prefix = '';
			for ( $i = 0, $count = $zip->count(); $i < $count; $i++ ) {
				$name = (string) $zip->getNameIndex( $i );
				if ( preg_match( '#^(.*?)' . preg_quote( self::POSTS_DIR, '#' ) . 'your_posts__check_ins__photos_and_videos_\d+\.json$#', $name, $m ) ) {
					$prefix        = $m[1];
					$posts_files[] = substr( $name, strlen( $prefix ) );
				}
			}
			$read = static function ( string $relative ) use ( $zip, $prefix ): ?string {
				$data = $zip->getFromName( $prefix . $relative );
				return false === $data ? null : $data;
			};
			// The size the zip declares for an entry: what reading it whole costs.
			$size = static function ( string $relative ) use ( $zip, $prefix ): int {
				$stat = $zip->statName( $prefix . $relative );
				return is_array( $stat ) ? (int) $stat['size'] : 0;
			};
		} else {
			return new WP_Error( 'flaghoist_log_import_file', __( 'That export could not be read (a folder or a .zip is expected).', 'flaghoist-log-import' ) );
		}//end if

		if ( ! $posts_files ) {
			$zip?->close();
			return new WP_Error( 'flaghoist_log_import_not_facebook', __( 'No Facebook posts file was found there. Ask Facebook for a "Download your information" export in JSON format that includes your posts.', 'flaghoist-log-import' ) );
		}
		sort( $posts_files );

		// Everything below is read and decoded whole: refuse what this request's memory cannot hold.
		$total = 0;
		foreach ( array_merge( $posts_files, array( self::OTHER_PAGES, self::COMMENTS, self::PROFILE_INFO ) ) as $relative ) {
			$total += $size( $relative );
		}
		if ( $total > self::read_budget() ) {
			$zip?->close();
			return self::too_big( $total );
		}

		$posts = array();
		foreach ( $posts_files as $relative ) {
			$rows = json_decode( (string) $read( $relative ), true );
			if ( is_array( $rows ) ) {
				$posts = array_merge( $posts, $rows );
			}
		}
		$other    = json_decode( (string) $read( self::OTHER_PAGES ), true );
		$comments = json_decode( (string) $read( self::COMMENTS ), true );
		$profile  = json_decode( (string) $read( self::PROFILE_INFO ), true );
		$zip?->close();

		$name = '';
		if ( is_array( $profile ) && isset( $profile['profile_v2']['name']['full_name'] ) && is_string( $profile['profile_v2']['name']['full_name'] ) ) {
			$name = (string) self::fix( $profile['profile_v2']['name']['full_name'] );
		}
		return array(
			'type'     => $type,
			'root'     => $path,
			'posts'    => $posts,
			'other'    => is_array( $other ) ? $other : array(),
			'comments' => ( is_array( $comments ) && isset( $comments['comments_v2'] ) && is_array( $comments['comments_v2'] ) ) ? $comments['comments_v2'] : array(),
			'user'     => array( 'name' => $name ),
		);
	}

	/**
	 * A file of the export (a picture).
	 *
	 * @param array{type: string, root: string} $source Where the export is (from open() or the runner).
	 * @param string                            $uri    Its path inside the export.
	 * @return string|null Its bytes; null when the export does not have it (or it is too big).
	 */
	public static function media_bytes( array $source, string $uri ): ?string {
		$uri = ltrim( $uri, '/' );
		if ( '' === $uri || str_contains( $uri, '..' ) ) {
			return null;
		}
		if ( 'zip' === $source['type'] ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $source['root'], ZipArchive::RDONLY ) ) {
				return null;
			}
			$index = $zip->locateName( $uri );
			if ( false === $index ) {
				// The export inside a folder of the zip: its prefix is found once, then each picture is one lookup.
				$prefix = self::zip_prefix( $zip, $source['root'] );
				$index  = '' !== $prefix ? $zip->locateName( $prefix . $uri ) : false;
			}
			$bytes = null;
			if ( false !== $index ) {
				$stat = $zip->statIndex( $index );
				if ( is_array( $stat ) && (int) $stat['size'] <= self::MAX_PICTURE ) {
					$read  = $zip->getFromIndex( $index );
					$bytes = false === $read ? null : $read;
				}
			}
			$zip->close();
			return $bytes;
		}//end if
		$file = rtrim( $source['root'], '/' ) . '/' . $uri;
		return ( is_file( $file ) && filesize( $file ) <= self::MAX_PICTURE ) ? Files::read( $file ) : null;
	}

	/**
	 * A unix timestamp as ISO 8601 UTC.
	 *
	 * @param mixed $ts Seconds.
	 * @return string '' when it is not a believable moment (before 2004, when Facebook began, or in the future).
	 */
	public static function iso( mixed $ts ): string {
		$ts = is_numeric( $ts ) ? (int) $ts : 0;
		return ( $ts >= 1075593600 && $ts <= time() + 300 ) ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : '';
	}

	/**
	 * Facebook's text as blocks: paragraphs, web addresses and Facebook's own mention markup `@[id:2048:Name]` as links
	 * to the profile.
	 *
	 * @param string $text Plain text (already repaired).
	 * @return string
	 */
	public static function text_to_blocks( string $text ): string {
		return Common::text_to_blocks(
			$text,
			static fn(): array => array(
				'@\[(\d+):\d+:([^\]]*)\]' => static fn( array $g ): string => '<a href="' . esc_url( 'https://www.facebook.com/' . $g[1] ) . '" rel="nofollow ugc">@' . esc_html( $g[2] ) . '</a>',
			)
		);
	}

	/**
	 * The address of a photo post: the photo's own id is its file name.
	 *
	 * @param string $uri A photo's path in the export.
	 * @return string '' when the file name is not an id.
	 */
	public static function photo_url( string $uri ): string {
		$base = pathinfo( $uri, PATHINFO_FILENAME );
		return ( preg_match( '/^\d{8,}$/', $base ) && preg_match( '#/posts/media/[^/]+/#i', $uri ) ) ? 'https://www.facebook.com/photo/?fbid=' . $base : '';
	}

	/**
	 * A string field of a decoded JSON row.
	 *
	 * @param mixed  $row Row.
	 * @param string ...$path Keys.
	 * @return string '' when missing or not text.
	 */
	private static function text_at( mixed $row, string ...$path ): string {
		foreach ( $path as $key ) {
			if ( ! is_array( $row ) || ! array_key_exists( $key, $row ) ) {
				return '';
			}
			$row = $row[ $key ];
		}
		return is_string( $row ) || is_int( $row ) ? (string) $row : '';
	}

	/**
	 * The reference of a row in the report.
	 *
	 * @param string $what post, timeline or comment.
	 * @param mixed  $ts   Its timestamp.
	 * @return string
	 */
	private static function ref( string $what, mixed $ts ): string {
		$when = is_numeric( $ts ) ? (string) (int) $ts : '?';
		return match ( $what ) {
			/* translators: %s: Facebook's timestamp of the post. */
			'timeline' => sprintf( __( 'timeline post %s', 'flaghoist-log-import' ), $when ),
			/* translators: %s: Facebook's timestamp of the comment. */
			'comment'  => sprintf( __( 'comment %s', 'flaghoist-log-import' ), $when ),
			/* translators: %s: Facebook's timestamp of the post. */
			default    => sprintf( __( 'post %s', 'flaghoist-log-import' ), $when ),
		};
	}

	/**
	 * Maps one post of your timeline.
	 *
	 * @param array<mixed>         $post A post of your_posts__check_ins__photos_and_videos_N.json.
	 * @param array<string, mixed> $ctx  { network_key, account_id, user_name }.
	 * @return Mapped|array{empty: true, ref: string}|null Null when it has no believable date.
	 */
	public static function map_post( array $post, array $ctx ): ?array {
		$date = self::iso( $post['timestamp'] ?? 0 );
		$post = (array) self::fix( $post );
		$ref  = self::ref( 'post', $post['timestamp'] ?? null );
		if ( '' === $date ) {
			return null;
		}

		$text = '';
		foreach ( (array) ( $post['data'] ?? array() ) as $d ) {
			$said = trim( self::text_at( $d, 'post' ) );
			if ( '' === $text && '' !== $said ) {
				$text = $said;
			}
		}

		$media    = array();
		$link_url = '';
		$ref_url  = '';
		$extra    = array();
		$videos   = 0;
		$notes    = array();
		$first    = '';
		$caption  = '';
		foreach ( (array) ( $post['attachments'] ?? array() ) as $att ) {
			foreach ( (array) ( is_array( $att ) ? ( $att['data'] ?? array() ) : array() ) as $d ) {
				$url = trim( self::text_at( $d, 'external_context', 'url' ) );
				if ( '' !== $url ) {
					if ( preg_match( '#^https?://([a-z0-9-]+\.)?(facebook|fb)\.com/#i', $url ) ) {
						$ref_url = '' === $ref_url ? $url : $ref_url;
					} elseif ( '' === $link_url && preg_match( '#^https?://#i', $url ) ) {
						$link_url = $url;
					}
				}
				$uri = self::text_at( $d, 'media', 'uri' );
				if ( '' !== $uri ) {
					$ext = strtolower( pathinfo( $uri, PATHINFO_EXTENSION ) );
					if ( str_contains( $uri, '/stickers_used/' ) ) {
						// A sticker is not a picture of the post.
						continue;
					}
					if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ) {
						$media[] = array(
							'uri' => $uri,
							'alt' => '',
						);
						$first   = '' === $first ? $uri : $first;
						$said    = trim( self::text_at( $d, 'media', 'description' ) );
						if ( '' === $caption && '' !== $said ) {
							$caption = $said;
						}
					} else {
						++$videos;
					}
				}
				// Facebook's own words, kept in English: they are part of the post's identity hash below, which must not
				// change with the site's language (a second run would not recognise the post).
				$event = self::text_at( $d, 'event', 'name' );
				if ( '' !== $event ) {
					$line  = 'Event: ' . $event;
					$start = self::text_at( $d, 'event', 'start_timestamp' );
					if ( '' !== $start && (int) $start > 0 ) {
						$line .= ' (' . gmdate( 'j M Y', (int) $start ) . ')';
					}
					$extra[] = $line;
				}
				$poll = self::text_at( $d, 'poll', 'question' );
				if ( '' !== $poll ) {
					$extra[] = 'Poll: ' . $poll;
				}
				$life = self::text_at( $d, 'life_event', 'title' );
				if ( '' !== $life ) {
					$extra[] = 'Life event: ' . $life;
				}
			}//end foreach
		}//end foreach
		if ( '' === $text && '' !== $caption ) {
			// A photo post keeps its words in the photo's description.
			$text = $caption;
		}
		if ( $extra ) {
			$text = trim( $text . ( '' === $text ? '' : "\n\n" ) . implode( "\n", array_unique( $extra ) ) );
		}
		if ( $videos ) {
			$notes[] = __( 'It had a video. The timeline does not play uploaded videos yet, so it is imported without it (the file stays in your export).', 'flaghoist-log-import' );
		}

		if ( '' === $text && ! $media && '' === $link_url && '' === $ref_url ) {
			return array(
				'empty' => true,
				'ref'   => $ref,
			);
		}

		$item = array(
			'network_key'     => (string) $ctx['network_key'],
			'account_id'      => (int) $ctx['account_id'],
			'origin'          => 'import',
			'kind'            => 'post',
			'content_html'    => self::text_to_blocks( $text ),
			'published_gmt'   => $date,
			'status'          => 'publish',
			// Facebook gives a post no id: when and what identify it.
			'remote_post_id'  => 'facebook-post:' . sha1( (int) $post['timestamp'] . '|' . $text . '|' . $first . '|' . $link_url . '|' . $ref_url ),
			'remote_post_url' => '' !== $first ? self::photo_url( $first ) : '',
		);
		if ( '' !== $ref_url ) {
			$item['kind']          = '' === trim( $text ) ? 'repost' : 'quote';
			$item['reference_url'] = $ref_url;
			$item['quoted']        = array( 'url' => $ref_url );
		}
		return array(
			'item'     => $item,
			'media'    => $media,
			'link_url' => $link_url,
			'ref'      => $ref,
			'notes'    => $notes,
			'videos'   => $videos,
		);
	}

	/**
	 * Maps something you wrote on another page's or person's timeline.
	 *
	 * @param array<mixed>         $row A row of posts_on_other_pages_and_profiles.json (label_values).
	 * @param array<string, mixed> $ctx { network_key, account_id }.
	 * @return Mapped|array{empty: true, ref: string}|null Like map_post().
	 */
	public static function map_other( array $row, array $ctx ): ?array {
		$date = self::iso( $row['timestamp'] ?? 0 );
		$row  = (array) self::fix( $row );
		$ref  = self::ref( 'timeline', $row['timestamp'] ?? null );
		if ( '' === $date ) {
			return null;
		}
		$text = '';
		foreach ( (array) ( $row['label_values'] ?? array() ) as $lv ) {
			if ( 'Message' === self::text_at( $lv, 'label' ) ) {
				$text = trim( self::text_at( $lv, 'value' ) );
			}
		}
		if ( '' === $text ) {
			return array(
				'empty' => true,
				'ref'   => $ref,
			);
		}
		return array(
			'item'     => array(
				'network_key'     => (string) $ctx['network_key'],
				'account_id'      => (int) $ctx['account_id'],
				'origin'          => 'import',
				'kind'            => 'post',
				'content_html'    => self::text_to_blocks( $text ),
				'published_gmt'   => $date,
				'status'          => 'publish',
				'remote_post_id'  => 'facebook-timeline:' . sha1( (int) $row['timestamp'] . '|' . $text ),
				'remote_post_url' => '',
			),
			'media'    => array(),
			'link_url' => '',
			'ref'      => $ref,
			'notes'    => array( __( 'Written on someone else’s timeline: the export does not say whose.', 'flaghoist-log-import' ) ),
			'videos'   => 0,
		);
	}

	/**
	 * Maps one comment (or reply to a comment) of yours.
	 *
	 * @param array<mixed>         $comment A row of comments.json.
	 * @param array<string, mixed> $ctx     { network_key, account_id, user_name }.
	 * @return Mapped|array{empty: true, ref: string}|null Like map_post().
	 */
	public static function map_comment( array $comment, array $ctx ): ?array {
		$date    = self::iso( $comment['timestamp'] ?? 0 );
		$comment = (array) self::fix( $comment );
		$ref     = self::ref( 'comment', $comment['timestamp'] ?? null );
		if ( '' === $date ) {
			return null;
		}
		$text = '';
		foreach ( (array) ( $comment['data'] ?? array() ) as $d ) {
			$said = trim( self::text_at( $d, 'comment', 'comment' ) );
			if ( '' !== $said ) {
				$text = $said;
				break;
			}
		}
		if ( '' === $text ) {
			return array(
				'empty' => true,
				'ref'   => $ref,
			);
		}

		// "X commented on Y's post." / "X replied to Y's comment." / "X replied to her own comment." / "X commented on a
		// photo.": who it answered (Facebook's English title, plain text).
		$title  = self::text_at( $comment, 'title' );
		$target = '';
		if ( preg_match( '/ (?:commented on|replied to) (.+?)\'s (?:post|photo|link|reel|video|album|comment|note|event|story|profile|status)/u', $title, $m ) ) {
			$target = $m[1];
		} elseif ( preg_match( '/ (?:commented on|replied to) (?:her|his|their) own /u', $title ) ) {
			$target = (string) ( $ctx['user_name'] ?? '' );
		}

		$item = array(
			'network_key'     => (string) $ctx['network_key'],
			'account_id'      => (int) $ctx['account_id'],
			'origin'          => 'import',
			'kind'            => 'reply',
			'content_html'    => self::text_to_blocks( $text ),
			'published_gmt'   => $date,
			'status'          => 'publish',
			// A comment has no address in the export: it is known by when, what and where.
			'remote_post_id'  => 'facebook-comment:' . sha1( (int) $comment['timestamp'] . '|' . $text . '|' . $title ),
			'remote_post_url' => '',
		);
		if ( '' !== $target ) {
			$item['quoted'] = array( 'author_name' => $target );
		}
		return array(
			'item'     => $item,
			'media'    => array(),
			'link_url' => '',
			'ref'      => $ref,
			'notes'    => array(),
			'videos'   => 0,
		);
	}

	/**
	 * Maps everything the export holds, oldest first.
	 *
	 * @param array<string, mixed> $export From open().
	 * @param array<string, mixed> $ctx    { network_key, account_id }.
	 * @phpstan-param Export $export
	 * @return array{entries: list<Mapped>, problems: list<array{ref: string, kind: string, text: string}>, counts: array{posts: int, comments: int, other: int}}
	 */
	public static function map_all( array $export, array $ctx ): array {
		$ctx['user_name'] = $export['user']['name'];
		$out              = array(
			'entries'  => array(),
			'problems' => array(),
			'counts'   => array(
				'posts'    => 0,
				'comments' => 0,
				'other'    => 0,
			),
		);
		$sets             = array(
			'posts'    => array( $export['posts'], 'map_post' ),
			'other'    => array( $export['other'], 'map_other' ),
			'comments' => array( $export['comments'], 'map_comment' ),
		);
		foreach ( $sets as $which => $set ) {
			foreach ( $set[0] as $row ) {
				$row = is_array( $row ) ? $row : array();
				$m   = match ( $set[1] ) {
					'map_other'   => self::map_other( $row, $ctx ),
					'map_comment' => self::map_comment( $row, $ctx ),
					default       => self::map_post( $row, $ctx ),
				};
				if ( null === $m ) {
					$out['problems'][] = array(
						'ref'  => $which,
						'kind' => 'skipped',
						'text' => __( 'No believable date, so it is not imported (an import never dates a post "now").', 'flaghoist-log-import' ),
					);
					continue;
				}
				if ( isset( $m['empty'] ) ) {
					$out['problems'][] = array(
						'ref'  => $m['ref'],
						'kind' => 'skipped',
						'text' => __( 'Nothing in it to keep (no text, no picture, no link: a sticker or a share Facebook gives no content for).', 'flaghoist-log-import' ),
					);
					continue;
				}
				++$out['counts'][ $which ];
				$out['entries'][] = $m;
			}//end foreach
		}//end foreach
		usort(
			$out['entries'],
			static fn( array $a, array $b ): int => array( $a['item']['published_gmt'], $a['item']['remote_post_id'] ) <=> array( $b['item']['published_gmt'], $b['item']['remote_post_id'] )
		);
		return $out;
	}
}
