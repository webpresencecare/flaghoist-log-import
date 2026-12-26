<?php
/**
 * Reads a Mastodon archive (Preferences, Import and export, "Request your archive"): a .zip, or its unzipped folder,
 * holding `outbox.json` (an ActivityStreams OrderedCollection: `Create` = your posts and replies, `Announce` = your
 * boosts), `actor.json` (who you are) and `media_attachments/` (the files you posted). Any server that writes the same
 * ActivityPub outbox (Pixelfed, other Mastodon forks) is read the same way. Pure apart from reading the archive: no web
 * request, nothing written.
 *
 * Measured on archives (October 2026): a boost carries only the ADDRESS of the post it shares (the original is
 * looked up at run time), a reply only the address it answers, pictures are files in the archive (their `url` is a path
 * inside it), the shared link is an attachment of type `Link` (newer servers) or only a link in the text (older ones),
 * and who could see a post is in its `to` / `cc`.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use WP_Error;
use WP_HTML_Tag_Processor;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mastodon / ActivityPub archive reader and mapper.
 *
 * @phpstan-type Archive array{type: string, root: string, prefix: string, actor: array<string, mixed>, activities: list<array<mixed>>}
 */
final class Mastodon_Mapper {

	/** The ActivityStreams "everyone" address. */
	public const PUBLIC_ADDRESS = 'https://www.w3.org/ns/activitystreams#Public';

	/** Largest picture (or actor.json) read out of an archive. */
	public const MAX_BYTES = 52428800;

	/** Audience note of a followers-only post (stored on the entry: Log's audience filter groups by it). */
	public const AUDIENCE_FOLLOWERS = 'Followers only';

	/** Audience note of a direct message (stored on the entry). */
	public const AUDIENCE_DIRECT = 'Direct message (only the people it mentions)';

	/**
	 * Opens an archive: a .zip, its folder, or outbox.json itself (actor.json next to it).
	 *
	 * @param string   $path      Path on this server.
	 * @param int|null $max_bytes Largest outbox.json read whole (default: read_limit()).
	 * @return Archive|WP_Error
	 */
	public static function open( string $path, ?int $max_bytes = null ) {
		$max_bytes = $max_bytes ?? self::read_limit();
		if ( is_dir( $path ) ) {
			$dir    = rtrim( $path, '/' );
			$outbox = self::read_local( $dir . '/outbox.json', $max_bytes );
			return is_wp_error( $outbox ) ? $outbox : self::assemble( 'dir', $dir, '', $outbox, self::read_local( $dir . '/actor.json', self::MAX_BYTES ) );
		}
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'flaghoist_log_import_file', __( 'That archive could not be read.', 'flaghoist-log-import' ) );
		}
		$head = (string) file_get_contents( $path, false, null, 0, 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 2 bytes of the person's own file.
		if ( 'PK' === $head ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				return new WP_Error( 'flaghoist_log_import_zip', __( 'This server cannot open .zip files (the PHP zip extension is missing). Unzip the archive and give its folder instead.', 'flaghoist-log-import' ) );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return new WP_Error( 'flaghoist_log_import_zip', __( 'That .zip file could not be opened.', 'flaghoist-log-import' ) );
			}
			$prefix = self::zip_prefix( $zip );
			$outbox = self::read_zip( $zip, $prefix . 'outbox.json', $max_bytes );
			$actor  = self::read_zip( $zip, $prefix . 'actor.json', self::MAX_BYTES );
			$zip->close();
			return is_wp_error( $outbox ) ? $outbox : self::assemble( 'zip', $path, $prefix, $outbox, $actor );
		}
		$outbox = self::read_local( $path, $max_bytes );
		return is_wp_error( $outbox ) ? $outbox : self::assemble( 'dir', dirname( $path ), '', $outbox, self::read_local( dirname( $path ) . '/actor.json', self::MAX_BYTES ) );
	}

	/**
	 * How many bytes of JSON this request can read whole: about a fifth of the memory still free (decoding takes
	 * several times the file's size). No limit when PHP has none (WP-CLI usually).
	 *
	 * @return int
	 */
	public static function read_limit(): int {
		return Common::read_limit();
	}

	/**
	 * The error for an outbox too large to read in this request, pointing to WP-CLI.
	 *
	 * @param int $size      Its declared size.
	 * @param int $max_bytes What this request can read.
	 * @return WP_Error
	 */
	private static function too_big( int $size, int $max_bytes ): WP_Error {
		return new WP_Error(
			'flaghoist_log_import_too_big',
			sprintf(
				/* translators: 1: size of outbox.json, 2: what this request can read. */
				__( 'This archive’s outbox.json is too large to read in one web request here (%1$s to read, about %2$s possible). Import it with WP-CLI instead: wp flaghoist-log-import run <path> --account=<id>', 'flaghoist-log-import' ),
				size_format( $size ),
				size_format( $max_bytes )
			)
		);
	}

	/**
	 * A local file's content: null when it is not there, an error when it is larger than allowed.
	 *
	 * @param string $file      Path.
	 * @param int    $max_bytes Largest size read.
	 * @return string|null|WP_Error
	 */
	private static function read_local( string $file, int $max_bytes ) {
		if ( ! is_file( $file ) ) {
			return null;
		}
		$size = (int) filesize( $file );
		if ( $size > $max_bytes ) {
			return self::too_big( $size, $max_bytes );
		}
		return Files::read( $file );
	}

	/**
	 * The folder in front of the archive's own paths in a zip ('' when they are at the top): the one holding
	 * outbox.json. Found once, when the archive is opened.
	 *
	 * @param ZipArchive $zip Open archive.
	 * @return string
	 */
	private static function zip_prefix( ZipArchive $zip ): string {
		if ( false !== $zip->locateName( 'outbox.json' ) ) {
			return '';
		}
		for ( $i = 0, $count = $zip->count(); $i < $count; $i++ ) {
			if ( 1 === preg_match( '#^([^/]+/)outbox\.json$#', (string) $zip->getNameIndex( $i ), $m ) ) {
				return $m[1];
			}
		}
		return '';
	}

	/**
	 * A file of the zip by its full name: null when it is not there, an error when it is larger than allowed (its
	 * declared size, before anything is read).
	 *
	 * @param ZipArchive $zip       Open archive.
	 * @param string     $name      Name inside the zip.
	 * @param int        $max_bytes Largest size read.
	 * @return string|null|WP_Error
	 */
	private static function read_zip( ZipArchive $zip, string $name, int $max_bytes ) {
		$index = $zip->locateName( $name );
		$stat  = false === $index ? false : $zip->statIndex( $index );
		if ( false === $index || false === $stat ) {
			return null;
		}
		if ( (int) $stat['size'] > $max_bytes ) {
			return self::too_big( (int) $stat['size'], $max_bytes );
		}
		$read = $zip->getFromIndex( $index );
		return false === $read ? null : $read;
	}

	/**
	 * Builds the result of open() from the two JSON files.
	 *
	 * @param string               $type   zip|dir.
	 * @param string               $root   Where the media are looked for.
	 * @param string               $prefix The folder in front of the archive's paths in a zip.
	 * @param string|null          $outbox outbox.json.
	 * @param string|null|WP_Error $actor  actor.json.
	 * @return Archive|WP_Error
	 */
	private static function assemble( string $type, string $root, string $prefix, ?string $outbox, $actor ) {
		$collection = null === $outbox ? null : json_decode( $outbox, true );
		if ( ! is_array( $collection ) || ! isset( $collection['orderedItems'] ) || ! is_array( $collection['orderedItems'] ) ) {
			return new WP_Error( 'flaghoist_log_import_not_mastodon', __( 'No readable outbox.json was found there: that does not look like a Mastodon (ActivityPub) archive.', 'flaghoist-log-import' ) );
		}
		$owner = is_string( $actor ) ? json_decode( $actor, true ) : null;
		if ( ! is_array( $owner ) || empty( $owner['id'] ) || ! is_string( $owner['id'] ) ) {
			return new WP_Error( 'flaghoist_log_import_not_mastodon', __( 'The archive has no readable actor.json, so whose posts these are cannot be told.', 'flaghoist-log-import' ) );
		}
		return array(
			'type'       => $type,
			'root'       => $root,
			'prefix'     => $prefix,
			'actor'      => $owner,
			'activities' => array_values( array_filter( $collection['orderedItems'], 'is_array' ) ),
		);
	}

	/**
	 * The archive owner's handle, `user@server`.
	 *
	 * @param array<string, mixed> $actor actor.json.
	 * @return string
	 */
	public static function handle_of( array $actor ): string {
		$host = (string) wp_parse_url( (string) ( $actor['id'] ?? '' ), PHP_URL_HOST );
		$user = is_string( $actor['preferredUsername'] ?? null ) ? $actor['preferredUsername'] : '';
		return ( '' !== $user && '' !== $host ) ? strtolower( $user . '@' . $host ) : '';
	}

	/**
	 * Who could see an activity, from its addressing: public (the Public address in `to`), unlisted (in `cc`), followers
	 * (only the followers collection), or direct (only the people it names).
	 *
	 * @param array<mixed> $activity Activity (or object) with `to` / `cc`.
	 * @return string public|unlisted|followers|direct
	 */
	public static function audience( array $activity ): string {
		$to       = isset( $activity['to'] ) ? array_filter( (array) $activity['to'], 'is_string' ) : array();
		$cc       = isset( $activity['cc'] ) ? array_filter( (array) $activity['cc'], 'is_string' ) : array();
		$everyone = array( self::PUBLIC_ADDRESS, 'as:Public', 'Public' );
		if ( array_intersect( $to, $everyone ) ) {
			return 'public';
		}
		if ( array_intersect( $cc, $everyone ) ) {
			return 'unlisted';
		}
		foreach ( array_merge( $to, $cc ) as $address ) {
			if ( 1 === preg_match( '#/followers/?$#', $address ) ) {
				return 'followers';
			}
		}
		return 'direct';
	}

	/**
	 * The first web address a post's HTML links to that is not a mention, a hashtag or in the "RE:" line of a quote
	 * (older archives have no `Link` attachment for the shared link). Read with the HTML API.
	 *
	 * @param string $html Post HTML.
	 * @return string '' when there is none.
	 */
	public static function first_link( string $html ): string {
		$processor = new WP_HTML_Tag_Processor( $html );
		$skip_tag  = '';
		$depth     = 0;
		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = (string) $processor->get_tag();
			if ( '' !== $skip_tag ) {
				// Inside the quote's "RE:" line: wait for the element to close.
				if ( $tag === $skip_tag ) {
					$depth   += $processor->is_tag_closer() ? -1 : 1;
					$skip_tag = $depth > 0 ? $skip_tag : '';
				}
				continue;
			}
			if ( $processor->is_tag_closer() ) {
				continue;
			}
			if ( true === $processor->has_class( 'quote-inline' ) ) {
				$skip_tag = $tag;
				$depth    = 1;
				continue;
			}
			if ( 'A' !== $tag || true === $processor->has_class( 'mention' ) || true === $processor->has_class( 'hashtag' ) || true === $processor->has_class( 'u-url' ) ) {
				continue;
			}
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) || 1 !== preg_match( '#^https?://#i', $href ) ) {
				continue;
			}
			if ( 1 === preg_match( '#/tags/[^/]+$#', (string) wp_parse_url( $href, PHP_URL_PATH ) ) ) {
				continue;
			}
			return $href;
		}//end while
		return '';
	}

	/**
	 * Maps every activity of the outbox, oldest first.
	 *
	 * @param list<array<mixed>>   $activities The outbox's orderedItems.
	 * @param array<string, mixed> $ctx        { network_key, account_id, actor (the archive owner's id), include_direct (bool), reposts (bool, default true) }.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, string>>, direct: int, boosts_left_out: int}
	 */
	public static function map_all( array $activities, array $ctx ): array {
		$entries  = array();
		$problems = array();
		$direct   = 0;
		$left_out = 0;
		foreach ( $activities as $activity ) {
			$type = is_string( $activity['type'] ?? null ) ? $activity['type'] : '';
			if ( 'Create' === $type ) {
				$mapped = self::map_create( $activity, $ctx );
			} elseif ( 'Announce' === $type ) {
				if ( isset( $ctx['reposts'] ) && ! $ctx['reposts'] ) {
					++$left_out;
					continue;
				}
				$mapped = self::map_announce( $activity, $ctx );
			} else {
				// Likes, follows, updates: not posts.
				continue;
			}
			if ( isset( $mapped['direct'] ) ) {
				++$direct;
				continue;
			}
			if ( isset( $mapped['problem'] ) && is_array( $mapped['problem'] ) ) {
				$problems[] = $mapped['problem'];
				continue;
			}
			$entries[] = $mapped;
		}//end foreach
		usort( $entries, static fn( array $a, array $b ): int => strcmp( (string) $a['item']['published_gmt'], (string) $b['item']['published_gmt'] ) );
		return array(
			'entries'         => $entries,
			'problems'        => $problems,
			'direct'          => $direct,
			'boosts_left_out' => $left_out,
		);
	}

	/**
	 * A date as ISO 8601 UTC, or '' when it is not a real ISO date (an empty value must never become "now").
	 *
	 * @param mixed $value Date text.
	 * @return string
	 */
	public static function date_of( $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value ) ) {
			return '';
		}
		return Wall::normalize_date( $value );
	}

	/**
	 * A problem entry (the post is listed, not imported).
	 *
	 * @param string $ref  The activity.
	 * @param string $text Why.
	 * @return array{problem: array<string, string>}
	 */
	private static function problem( string $ref, string $text ): array {
		return array(
			'problem' => array(
				'ref'  => $ref,
				'kind' => 'skipped',
				'text' => $text,
			),
		);
	}

	/**
	 * The status and audience note of an activity, or null for a direct message that is left out.
	 *
	 * @param array<mixed>         $activity Activity.
	 * @param array<string, mixed> $ctx      Context.
	 * @return array{status: string, audience: string}|null
	 */
	private static function visibility( array $activity, array $ctx ): ?array {
		switch ( self::audience( $activity ) ) {
			case 'followers':
				return array(
					'status'   => 'private',
					'audience' => self::AUDIENCE_FOLLOWERS,
				);
			case 'direct':
				if ( empty( $ctx['include_direct'] ) ) {
					return null;
				}
				return array(
					'status'   => 'private',
					'audience' => self::AUDIENCE_DIRECT,
				);
			default:
				return array(
					'status'   => 'publish',
					'audience' => '',
				);
		}
	}

	/**
	 * Whether an attachment is a video or audio file (the timeline keeps neither from an upload).
	 *
	 * @param mixed $attachment Attachment.
	 * @return bool
	 */
	private static function is_video_or_audio( $attachment ): bool {
		if ( ! is_array( $attachment ) ) {
			return false;
		}
		$type = is_string( $attachment['type'] ?? null ) ? $attachment['type'] : '';
		$mime = is_string( $attachment['mediaType'] ?? null ) ? $attachment['mediaType'] : '';
		return in_array( $type, array( 'Video', 'Audio' ), true ) || ( 'Link' !== $type && '' !== $mime && ! str_starts_with( $mime, 'image/' ) );
	}

	/**
	 * Maps a Create (a post or a reply of the archive owner).
	 *
	 * @param array<mixed>         $activity Create activity.
	 * @param array<string, mixed> $ctx      Context.
	 * @return array<string, mixed> An entry { ref, item, media, link_url, self_parent, original, audience, notes }, or { problem } / { direct }.
	 */
	public static function map_create( array $activity, array $ctx ): array {
		$note = isset( $activity['object'] ) && is_array( $activity['object'] ) ? $activity['object'] : null;
		$ref  = is_array( $note ) && is_string( $note['id'] ?? null ) ? $note['id'] : ( is_string( $activity['id'] ?? null ) ? $activity['id'] : '?' );
		if ( ! $note ) {
			return self::problem( $ref, __( 'It does not carry the post itself.', 'flaghoist-log-import' ) );
		}
		$visibility = self::visibility( $note + $activity, $ctx );
		if ( null === $visibility ) {
			return array( 'direct' => true );
		}

		// Video and audio files are noted here, once; Log's parser does not see them (its own notice would repeat it).
		$notes   = array();
		$media   = array();
		$parsing = $note;
		$kept    = array();
		foreach ( isset( $note['attachment'] ) ? (array) $note['attachment'] : array() as $attachment ) {
			if ( self::is_video_or_audio( $attachment ) ) {
				$notes[] = __( 'It had a video or audio file: the timeline does not play uploaded files of that kind, so the post is imported without it.', 'flaghoist-log-import' );
				continue;
			}
			$kept[] = $attachment;
			if ( ! is_array( $attachment ) || 'Link' === ( $attachment['type'] ?? '' ) ) {
				continue;
			}
			$file = is_string( $attachment['url'] ?? null ) ? $attachment['url'] : '';
			if ( '' === $file || 1 === preg_match( '#^[a-z]+:#i', $file ) || str_contains( $file, '..' ) ) {
				$notes[] = __( 'A picture of it is not inside the archive, so it is imported without it.', 'flaghoist-log-import' );
				continue;
			}
			$media[] = array(
				'file' => ltrim( $file, '/' ),
				'alt'  => is_string( $attachment['name'] ?? null ) ? $attachment['name'] : '',
			);
		}//end foreach
		$parsing['attachment'] = $kept;

		$parsed = Wall::parse_activitypub_note( $parsing );
		if ( is_wp_error( $parsed ) ) {
			return self::problem( $ref, $parsed->get_error_message() );
		}
		$date = self::date_of( $note['published'] ?? ( $activity['published'] ?? '' ) );
		if ( '' === $date ) {
			return self::problem( $ref, __( 'It has no believable date.', 'flaghoist-log-import' ) );
		}
		foreach ( (array) ( $parsed['notices'] ?? array() ) as $notice ) {
			$notes[] = (string) $notice;
		}

		$kind          = (string) ( $parsed['kind'] ?? 'post' );
		$content_html  = (string) ( $parsed['content_html'] ?? '' );
		$reference_url = (string) ( $parsed['reference_url'] ?? '' );
		if ( '' === trim( (string) ( $parsed['text'] ?? '' ) ) && ! $media && 'quote' !== $kind ) {
			return self::problem( $ref, __( 'Nothing to keep: no text and no picture.', 'flaghoist-log-import' ) );
		}

		$link     = is_array( $parsed['link'] ?? null ) ? $parsed['link'] : array();
		$link_url = ! empty( $link['url'] ) ? (string) $link['url'] : self::first_link( is_string( $note['content'] ?? null ) ? $note['content'] : '' );

		$item = array(
			'network_key'     => (string) $ctx['network_key'],
			'account_id'      => (int) $ctx['account_id'],
			'origin'          => 'import',
			'kind'            => $kind,
			'content_html'    => $content_html,
			'published_gmt'   => $date,
			'status'          => $visibility['status'],
			'remote_post_id'  => (string) ( $parsed['remote_post_id'] ?? '' ),
			'remote_post_url' => (string) ( $parsed['remote_post_url'] ?? '' ),
			'language'        => (string) ( $parsed['language'] ?? '' ),
			'hashtags'        => (array) ( $parsed['hashtags'] ?? array() ),
		);
		if ( '' !== $reference_url ) {
			$item['reference_url'] = $reference_url;
		}
		$stats = array();
		foreach ( array(
			'likes'   => 'likes',
			'shares'  => 'reposts',
			'replies' => 'replies',
		) as $field => $key ) {
			$total = is_array( $note[ $field ] ?? null ) ? ( $note[ $field ]['totalItems'] ?? null ) : null;
			if ( is_numeric( $total ) ) {
				$stats[ $key ] = (int) $total;
			}
		}
		if ( $stats ) {
			$item['stats_snapshot'] = $stats;
		}

		// A reply to one of your own posts (the author is you): a thread when that post is on the timeline.
		$self_parent = '';
		if ( 'reply' === $kind && str_starts_with( $reference_url, rtrim( (string) $ctx['actor'], '/' ) . '/' ) ) {
			$self_parent = $reference_url;
		}

		return array(
			'ref'         => $ref,
			'item'        => $item,
			'media'       => $media,
			'link_url'    => $link_url,
			'self_parent' => $self_parent,
			'original'    => in_array( $kind, array( 'reply', 'quote' ), true ) ? $reference_url : '',
			'audience'    => $visibility['audience'],
			'notes'       => array_values( array_unique( $notes ) ),
		);
	}

	/**
	 * Maps an Announce (a boost): kind repost, no text of its own; the boosted post is looked up at run time.
	 *
	 * @param array<mixed>         $activity Announce activity.
	 * @param array<string, mixed> $ctx      Context.
	 * @return array<string, mixed> An entry as map_create(), or { problem } / { direct }.
	 */
	public static function map_announce( array $activity, array $ctx ): array {
		$ref    = is_string( $activity['id'] ?? null ) ? $activity['id'] : '?';
		$object = $activity['object'] ?? '';
		if ( is_array( $object ) ) {
			$object = $object['id'] ?? '';
		}
		if ( ! is_string( $object ) || 1 !== preg_match( '#^https?://#i', $object ) ) {
			return self::problem( $ref, __( 'A boost whose original has no address.', 'flaghoist-log-import' ) );
		}
		if ( str_starts_with( $object, rtrim( (string) $ctx['actor'], '/' ) . '/' ) ) {
			return self::problem( $ref, __( 'A boost of your own post: the post itself is imported, the boost adds nothing.', 'flaghoist-log-import' ) );
		}
		$visibility = self::visibility( $activity, $ctx );
		if ( null === $visibility ) {
			return array( 'direct' => true );
		}
		$date = self::date_of( $activity['published'] ?? '' );
		if ( '' === $date ) {
			return self::problem( $ref, __( 'It has no believable date.', 'flaghoist-log-import' ) );
		}
		return array(
			'ref'         => $ref,
			'item'        => array(
				'network_key'    => (string) $ctx['network_key'],
				'account_id'     => (int) $ctx['account_id'],
				'origin'         => 'import',
				'kind'           => 'repost',
				'content_html'   => '',
				'published_gmt'  => $date,
				'status'         => $visibility['status'],
				'remote_post_id' => $ref,
				'reference_url'  => $object,
				'language'       => '',
				'hashtags'       => array(),
			),
			'media'       => array(),
			'link_url'    => '',
			'self_parent' => '',
			'original'    => $object,
			'audience'    => $visibility['audience'],
			'notes'       => array(),
		);
	}

	/**
	 * The bytes of a file of the archive (a path such as `media_attachments/files/109/.../original/abc.jpeg`).
	 *
	 * @param array<string, mixed> $source { type: zip|dir, root, prefix }.
	 * @param string               $file   Its path inside the archive.
	 * @return string|null Null when it is not there (or too large).
	 */
	public static function media_bytes( array $source, string $file ): ?string {
		$file = ltrim( $file, '/' );
		$root = (string) ( $source['root'] ?? '' );
		if ( '' === $file || str_contains( $file, '..' ) || '' === $root ) {
			return null;
		}
		if ( 'zip' === ( $source['type'] ?? '' ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $root ) ) {
				return null;
			}
			// Found by name (the zip's own index), not by scanning every entry.
			$bytes = self::read_zip( $zip, (string) ( $source['prefix'] ?? '' ) . $file, self::MAX_BYTES );
			$zip->close();
			return is_string( $bytes ) ? $bytes : null;
		}
		$bytes = self::read_local( rtrim( $root, '/' ) . '/' . $file, self::MAX_BYTES );
		return is_string( $bytes ) ? $bytes : null;
	}

	/**
	 * Which files of the archive exist (to count missing pictures in a dry run without reading them).
	 *
	 * @param array<string, mixed> $source { type, root }.
	 * @return array<string, true> Paths relative to the archive's top.
	 */
	public static function file_names( array $source ): array {
		$names = array();
		$root  = rtrim( (string) ( $source['root'] ?? '' ), '/' );
		if ( 'zip' === ( $source['type'] ?? '' ) ) {
			$zip = new ZipArchive();
			if ( '' !== $root && true === $zip->open( $root ) ) {
				for ( $i = 0, $count = $zip->count(); $i < $count; $i++ ) {
					$name           = (string) $zip->getNameIndex( $i );
					$names[ $name ] = true;
					if ( 1 === preg_match( '#^[^/]+/(.+)$#', $name, $inner ) ) {
						// The same archive wrapped in one top folder.
						$names[ $inner[1] ] = true;
					}
				}
				$zip->close();
			}
			return $names;
		}
		if ( '' !== $root && is_dir( $root . '/media_attachments' ) ) {
			$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/media_attachments', FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( $file instanceof SplFileInfo ) {
					$names[ substr( $file->getPathname(), strlen( $root ) + 1 ) ] = true;
				}
			}
		}
		return $names;
	}
}
