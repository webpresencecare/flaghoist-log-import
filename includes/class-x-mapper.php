<?php
/**
 * Turns an X / Twitter data archive into the items Flaghoist Log's archive API takes. Pure apart from reading the
 * archive's own files: no web request, no database.
 *
 * The archive (the "Your archive.html" viewer plus a `data/` folder; a .zip of it, the folder itself, or `tweets.js`
 * alone) holds every post in `data/tweets.js` as JSON behind a `window.YTD.tweets.part0 = ` prefix (big accounts:
 * several `tweets-partN.js`), and the pictures, GIFs and videos you posted in `data/tweets_media/`, named
 * `{tweet id}-{file}`.
 *
 * What each post becomes (the same rules as every importer):
 * - a plain post: kind `post`, with its pictures (from the archive, nothing downloaded) and the link it shared (a link
 *   card is built later);
 * - a reply to somebody else's post: kind `reply`, pointing at that post (`https://x.com/{screen name}/status/{id}`).
 *   The archive keeps only the id and the screen name of what you answered, never its text, so the copy is just the
 *   author;
 * - a reply to your own post: a reply too, and the runner makes it a thread (a post with a parent) when the parent is
 *   on the timeline;
 * - a post whose text links to another post and is not a reply: kind `quote`, the link removed from the text;
 * - a retweet: kind `repost`, with the original's author and what the archive kept of its text (the first 140
 *   characters).
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * X / Twitter archive reader and mapper.
 *
 * @phpstan-type Archive array{type: string, root: string, tweets: list<array<mixed>>, user: array{id: string, screen_name: string, name: string}, protection: list<array{at: string, action: string}>}
 * @phpstan-type Context array{network_key: string, account_id: int, user_id: string, screen_name: string, protection?: list<array{at: string, action: string}>}
 * @phpstan-type Media array{type: string, zip: ZipArchive|null, files: array<string, int|string>}
 * @phpstan-type Problem array{ref: string, kind: string, text: string}
 */
final class X_Mapper {

	/** Language codes X uses for "no language": never stored as a language. */
	public const NO_LANGUAGE = array( 'und', 'zxx', 'qme', 'qam', 'qht', 'qst', 'art' );

	/** The reason a protected account's post is private (stored on the entry). */
	public const PROTECTED = 'X: protected account (followers only)';

	/** Largest picture read from the archive (20 MB). */
	public const MAX_MEDIA_BYTES = 20971520;

	/** An address of a post on X (or Twitter): screen name and id. */
	private const STATUS_URL = '#^https?://(?:www\.|mobile\.)?(?:twitter|x)\.com/([A-Za-z0-9_]+)/status/(\d+)#i';

	/**
	 * Opens an archive. Its files are read whole, so their declared sizes are checked first.
	 *
	 * @param string   $path      A folder, a .zip, or a tweets.js file.
	 * @param int|null $max_bytes Most bytes read in all (default: a fifth of the memory still free).
	 * @return array<string, mixed>|WP_Error { type: dir|zip|js, root, tweets, user: { id, screen_name, name }, protection }.
	 * @phpstan-return Archive|WP_Error
	 */
	public static function open( string $path, ?int $max_bytes = null ) {
		$max_bytes = $max_bytes ?? self::read_limit();
		if ( is_dir( $path ) ) {
			return self::open_dir( rtrim( $path, '/' ), $max_bytes );
		}
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'flaghoist_log_import_file', __( 'That archive could not be read.', 'flaghoist-log-import' ) );
		}
		$head = (string) file_get_contents( $path, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 4 bytes.
		if ( str_starts_with( $head, 'PK' ) ) {
			return self::open_zip( $path, $max_bytes );
		}
		if ( (int) filesize( $path ) > $max_bytes ) {
			return self::too_big( (int) filesize( $path ), $max_bytes );
		}
		return self::assemble( 'js', dirname( $path ), array( (string) Files::read( $path ) ), array() );
	}

	/**
	 * Most bytes an archive may bring into memory in this request: a fifth of what is still free (tweets.js costs
	 * several times its size once decoded), no limit when PHP has none (the command line, usually).
	 *
	 * @return int
	 */
	private static function read_limit(): int {
		return Common::read_limit();
	}

	/**
	 * The error of an archive too large for this request.
	 *
	 * @param int $size      Size of the files to read.
	 * @param int $max_bytes Most bytes allowed.
	 * @return WP_Error
	 */
	private static function too_big( int $size, int $max_bytes ): WP_Error {
		return new WP_Error(
			'flaghoist_log_import_too_big',
			sprintf(
				/* translators: 1: size of the archive's files, 2: most this server can read in one step. */
				__( 'That archive is too large to read in one step on this server (%1$s; at most %2$s here). Import it on the command line instead: wp flaghoist-log-import run <path> --account=<id> --source=x', 'flaghoist-log-import' ),
				size_format( $size ),
				size_format( $max_bytes )
			)
		);
	}

	/**
	 * The archive file a name inside it is, if it is read: `tweets` (tweets.js, tweets-partN.js), `manifest`,
	 * `protected` (protected-history.js), or ''.
	 *
	 * @param string $name Name (with its folders).
	 * @return string
	 */
	private static function role( string $name ): string {
		$roles = array(
			'tweets'    => 'tweets(-part\d+)?\.js',
			'manifest'  => 'manifest\.js',
			'protected' => 'protected-history\.js',
		);
		foreach ( $roles as $role => $file ) {
			if ( preg_match( '#((^|/)data/|^)' . $file . '$#', $name ) ) {
				return $role;
			}
		}
		return '';
	}

	/**
	 * Opens an archive given as its folder.
	 *
	 * @param string $dir       The folder.
	 * @param int    $max_bytes Most bytes read in all.
	 * @return array<string, mixed>|WP_Error
	 * @phpstan-return Archive|WP_Error
	 */
	private static function open_dir( string $dir, int $max_bytes ) {
		$data  = is_dir( $dir . '/data' ) ? $dir . '/data' : $dir;
		$found = glob( $data . '/*.js' );
		$files = array();
		$size  = 0;
		foreach ( is_array( $found ) ? $found : array() as $file ) {
			$role = self::role( 'data/' . basename( $file ) );
			if ( '' !== $role && is_file( $file ) ) {
				$files[] = array( $role, $file );
				$size   += (int) filesize( $file );
			}
		}
		if ( $size > $max_bytes ) {
			return self::too_big( $size, $max_bytes );
		}
		$texts = array();
		foreach ( $files as list( $role, $file ) ) {
			$texts[ $role ][] = (string) Files::read( $file );
		}
		return self::assemble( 'dir', $dir, $texts['tweets'] ?? array(), $texts );
	}

	/**
	 * Opens an archive given as a .zip.
	 *
	 * @param string $path      The .zip.
	 * @param int    $max_bytes Most bytes read in all.
	 * @return array<string, mixed>|WP_Error
	 * @phpstan-return Archive|WP_Error
	 */
	private static function open_zip( string $path, int $max_bytes ) {
		if ( ! class_exists( ZipArchive::class ) ) {
			return new WP_Error( 'flaghoist_log_import_zip', __( 'This server cannot open .zip files (the PHP zip extension is missing). Unzip the archive and give its folder instead.', 'flaghoist-log-import' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'flaghoist_log_import_zip', __( 'That .zip file could not be opened.', 'flaghoist-log-import' ) );
		}
		$files = array();
		$size  = 0;
		for ( $i = 0, $count = $zip->count(); $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			$role = is_array( $stat ) ? self::role( (string) $stat['name'] ) : '';
			if ( is_array( $stat ) && '' !== $role ) {
				$files[] = array( $role, $i );
				$size   += (int) $stat['size'];
			}
		}
		if ( $size > $max_bytes ) {
			$zip->close();
			return self::too_big( $size, $max_bytes );
		}
		$texts = array();
		foreach ( $files as list( $role, $i ) ) {
			$texts[ $role ][] = (string) $zip->getFromIndex( $i );
		}
		$zip->close();
		return self::assemble( 'zip', $path, $texts['tweets'] ?? array(), $texts );
	}

	/**
	 * Builds the result of open() from the texts of the files.
	 *
	 * @param string                       $type   dir|zip|js.
	 * @param string                       $root   Where the media are looked for.
	 * @param string[]                     $tweets Contents of the tweets files.
	 * @param array<string, array<string>> $others Contents of the other files read, by role (manifest, protected).
	 * @return array<string, mixed>|WP_Error
	 * @phpstan-return Archive|WP_Error
	 */
	private static function assemble( string $type, string $root, array $tweets, array $others ) {
		if ( ! $tweets ) {
			return new WP_Error( 'flaghoist_log_import_not_x', __( 'No tweets.js was found there: that does not look like an X / Twitter archive.', 'flaghoist-log-import' ) );
		}
		$rows = array();
		foreach ( $tweets as $text ) {
			$part = self::parse_js( $text );
			if ( is_wp_error( $part ) ) {
				return $part;
			}
			$rows = array_merge( $rows, $part );
		}
		// manifest.js is JavaScript holding JSON: its three values are read as plain text.
		$manifest = (string) ( $others['manifest'][0] ?? '' );
		$user     = array(
			'id'          => preg_match( '/"accountId"\s*:\s*"(\d+)"/', $manifest, $a ) ? $a[1] : '',
			'screen_name' => preg_match( '/"userName"\s*:\s*"([^"]+)"/', $manifest, $u ) ? $u[1] : '',
			'name'        => preg_match( '/"displayName"\s*:\s*"([^"]*)"/', $manifest, $d ) ? $d[1] : '',
		);
		return array(
			'type'       => $type,
			'root'       => $root,
			'tweets'     => $rows,
			'user'       => $user,
			'protection' => self::protection( (string) ( $others['protected'][0] ?? '' ) ),
		);
	}

	/**
	 * The objects of a `window.YTD.<name>.part0 = [ { "<key>": {...} }, ... ]` file.
	 *
	 * @param string $text File content.
	 * @param string $key  Key of each object.
	 * @return array<int, array<mixed>>|null Null when it is not such a file.
	 * @phpstan-return list<array<mixed>>|null
	 */
	private static function ytd_rows( string $text, string $key ): ?array {
		$start = strpos( $text, '[' );
		$data  = false === $start ? null : json_decode( substr( $text, $start ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$out = array();
		foreach ( $data as $row ) {
			if ( is_array( $row ) && isset( $row[ $key ] ) && is_array( $row[ $key ] ) ) {
				$out[] = $row[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Reads `window.YTD.tweets.part0 = [ { "tweet": {...} }, ... ]`.
	 *
	 * @param string $text File content.
	 * @return array<int, array<mixed>>|WP_Error The tweet objects.
	 * @phpstan-return list<array<mixed>>|WP_Error
	 */
	public static function parse_js( string $text ) {
		return self::ytd_rows( $text, 'tweet' ) ?? new WP_Error( 'flaghoist_log_import_not_x', __( 'tweets.js could not be read: it is not the JSON an X / Twitter archive holds.', 'flaghoist-log-import' ) );
	}

	/**
	 * When the account was protected and unprotected, oldest first, from protected-history.js
	 * (`{ "protectedHistory": { "protectedAt": "2020-01-01T00:00:00.000Z", "action": "Protect" } }`).
	 *
	 * @param string $text File content ('' when the archive has none).
	 * @return array<int, array{at: string, action: string}> Action `protect` or `unprotect`.
	 * @phpstan-return list<array{at: string, action: string}>
	 */
	public static function protection( string $text ): array {
		$out = array();
		foreach ( self::ytd_rows( $text, 'protectedHistory' ) ?? array() as $row ) {
			$action = strtolower( self::str( $row, 'action' ) );
			$at     = self::iso( self::str( $row, 'protectedAt' ) );
			if ( '' !== $at && in_array( $action, array( 'protect', 'unprotect' ), true ) ) {
				$out[] = array(
					'at'     => $at,
					'action' => $action,
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => $a['at'] <=> $b['at'] );
		return $out;
	}

	/**
	 * Whether a post was followers-only: posted while the account was protected, or the account is protected now (its
	 * last change was to protect it). Before the first change, the account was the opposite of that change.
	 *
	 * @param array<int, array<string, string>> $protection From protection().
	 * @param string                            $date       The post's date (ISO 8601 UTC).
	 * @return bool
	 * @phpstan-param list<array{at: string, action: string}> $protection
	 */
	public static function protected_at( array $protection, string $date ): bool {
		if ( ! $protection || 'protect' === $protection[ count( $protection ) - 1 ]['action'] ) {
			return (bool) $protection;
		}
		$protected = 'unprotect' === $protection[0]['action'];
		foreach ( $protection as $change ) {
			if ( $change['at'] > $date ) {
				break;
			}
			$protected = 'protect' === $change['action'];
		}
		return $protected;
	}

	/**
	 * An ISO 8601 date as UTC in the format of the items ('' when it is not one).
	 *
	 * @param string $value Date.
	 * @return string
	 */
	private static function iso( string $value ): string {
		try {
			return '' === $value ? '' : ( new DateTimeImmutable( $value ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( \Exception $e ) {
			return '';
		}
	}

	/**
	 * Where an archive's pictures are, opened once for a whole step: the .zip kept open, and each file of tweets_media
	 * by name (its index in the .zip, or its path). Close the .zip with close_media().
	 *
	 * @param string $path The archive as given (a folder, a .zip, or tweets.js).
	 * @return array<string, mixed> { type: dir|zip|js, zip: ZipArchive|null, files: name → index or path }.
	 * @phpstan-return Media
	 */
	public static function media( string $path ): array {
		$files = array();
		if ( is_file( $path ) && str_starts_with( (string) file_get_contents( $path, false, null, 0, 2 ), 'PK' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 2 bytes of the person's own file.
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return array(
					'type'  => 'zip',
					'zip'   => null,
					'files' => array(),
				);
			}
			for ( $i = 0, $count = $zip->count(); $i < $count; $i++ ) {
				$name = (string) $zip->getNameIndex( $i );
				if ( str_starts_with( $name, 'tweets_media/' ) || str_contains( $name, '/tweets_media/' ) ) {
					$files[ basename( $name ) ] ??= $i;
				}
			}
			return array(
				'type'  => 'zip',
				'zip'   => $zip,
				'files' => $files,
			);
		}//end if
		$root = is_dir( $path ) ? rtrim( $path, '/' ) : dirname( $path );
		foreach ( array( $root . '/data/tweets_media', $root . '/tweets_media' ) as $dir ) {
			$found = glob( $dir . '/*' );
			foreach ( is_array( $found ) ? $found : array() as $file ) {
				$files[ basename( $file ) ] ??= $file;
			}
		}
		return array(
			'type'  => is_dir( $path ) ? 'dir' : 'js',
			'zip'   => null,
			'files' => $files,
		);
	}

	/**
	 * Closes what media() opened.
	 *
	 * @param array<string, mixed> $media From media().
	 * @return void
	 * @phpstan-param Media $media
	 */
	public static function close_media( array $media ): void {
		if ( $media['zip'] instanceof ZipArchive ) {
			$media['zip']->close();
		}
	}

	/**
	 * A picture, GIF or video file of the archive.
	 *
	 * @param array<string, mixed> $media From media().
	 * @param string               $file  File name inside tweets_media.
	 * @return string|null Its bytes, null when the archive does not have it (or it is too large).
	 * @phpstan-param Media $media
	 */
	public static function media_bytes( array $media, string $file ): ?string {
		$where = $media['files'][ basename( $file ) ] ?? null;
		if ( is_int( $where ) && $media['zip'] instanceof ZipArchive ) {
			$stat = $media['zip']->statIndex( $where );
			$read = is_array( $stat ) && (int) $stat['size'] <= self::MAX_MEDIA_BYTES ? $media['zip']->getFromIndex( $where ) : false;
			return false === $read ? null : $read;
		}
		if ( is_string( $where ) && is_file( $where ) && filesize( $where ) <= self::MAX_MEDIA_BYTES ) {
			return (string) Files::read( $where );
		}
		return null;
	}

	/**
	 * X's date ("Wed Oct 10 20:19:24 +0000 2018") as ISO 8601 UTC.
	 *
	 * @param string $value Date text.
	 * @return string '' when it is not a real date.
	 */
	public static function parse_date( string $value ): string {
		$date = DateTimeImmutable::createFromFormat( 'D M d H:i:s O Y', trim( $value ) );
		$err  = DateTimeImmutable::getLastErrors();
		if ( ! $date || ( false !== $err && ( $err['warning_count'] > 0 || $err['error_count'] > 0 ) ) ) {
			return '';
		}
		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * A language X reports, as a code worth keeping.
	 *
	 * @param string $lang X's `lang`.
	 * @return string '' for "no language".
	 */
	public static function language( string $lang ): string {
		$lang = strtolower( trim( $lang ) );
		// X still says "in" for Indonesian.
		$lang = 'in' === $lang ? 'id' : $lang;
		return ( preg_match( '/^[a-z]{2,3}$/', $lang ) && ! in_array( $lang, self::NO_LANGUAGE, true ) ) ? $lang : '';
	}

	/**
	 * The address of a post.
	 *
	 * @param string $screen_name Author's screen name.
	 * @param string $id          Post id ('' for the author's profile).
	 * @return string
	 */
	public static function status_url( string $screen_name, string $id ): string {
		$base = 'https://x.com/' . rawurlencode( ltrim( $screen_name, '@' ) );
		return '' === $id ? $base : $base . '/status/' . $id;
	}

	/**
	 * The text of a post as blocks: paragraphs, line breaks, web addresses and @mentions as links (the mention to the
	 * profile on X), hashtags left as text (the timeline links them to its own archive). Works on plain text.
	 *
	 * @param string $text Plain text.
	 * @return string '' when there is no text.
	 */
	public static function text_to_blocks( string $text ): string {
		return Common::text_to_blocks(
			$text,
			static fn(): array => array(
				'(?<![\\w@/.])@([A-Za-z0-9_]{1,15})(?![\\w@])' => static fn( array $g ): string => '<a href="' . esc_url( 'https://x.com/' . $g[1] ) . '" rel="nofollow ugc">@' . esc_html( (string) $g[1] ) . '</a>',
			)
		);
	}

	/**
	 * A string field of a decoded JSON object ('' when absent or not a string or number).
	 *
	 * @param array<mixed> $data Object.
	 * @param string       $key  Field.
	 * @return string
	 */
	private static function str( array $data, string $key ): string {
		$value = $data[ $key ] ?? '';
		return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
	}

	/**
	 * A list field of a decoded JSON object: its objects only.
	 *
	 * @param array<mixed> $data Object.
	 * @param string       $key  Field.
	 * @return array<int|string, array<mixed>>
	 */
	private static function objects( array $data, string $key ): array {
		return isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? array_filter( $data[ $key ], 'is_array' ) : array();
	}

	/**
	 * Maps one post.
	 *
	 * @param array<mixed>         $tweet A tweet object from tweets.js.
	 * @param array<string, mixed> $ctx   { network_key, account_id, user_id, screen_name }.
	 * @return array<string, mixed>|null { item, media, quoted_media, link_url, self_parent, ref, notes, videos }, or
	 *                                   { empty: true, ref } for a post with nothing in it; null when it cannot be imported
	 *                                   (no id or date; the caller lists it).
	 * @phpstan-param Context $ctx
	 */
	public static function map_tweet( array $tweet, array $ctx ): ?array {
		$id   = self::str( $tweet, 'id_str' );
		$date = self::parse_date( self::str( $tweet, 'created_at' ) );
		if ( '' === $id || '' === $date ) {
			return null;
		}

		$raw      = self::str( $tweet, 'full_text' );
		$entities = isset( $tweet['entities'] ) && is_array( $tweet['entities'] ) ? $tweet['entities'] : array();
		$item     = array(
			'network_key'     => $ctx['network_key'],
			'account_id'      => $ctx['account_id'],
			'origin'          => 'import',
			'kind'            => 'post',
			'published_gmt'   => $date,
			'status'          => 'publish',
			'remote_post_id'  => $id,
			'remote_post_url' => self::status_url( $ctx['screen_name'], $id ),
			'stats_snapshot'  => array(
				'likes'   => (int) self::str( $tweet, 'favorite_count' ),
				'reposts' => (int) self::str( $tweet, 'retweet_count' ),
			),
		);
		$language = self::language( self::str( $tweet, 'lang' ) );
		if ( '' !== $language ) {
			$item['language'] = $language;
		}
		// A protected account's posts were for its followers only.
		if ( self::protected_at( $ctx['protection'] ?? array(), $date ) ) {
			$item['status'] = 'private';
			// Stored for Flaghoist Log as data: not translated.
			$item['audience'] = self::PROTECTED;
		}

		// The pictures, GIFs and videos of the post (the archive has the files).
		$extended = isset( $tweet['extended_entities'] ) && is_array( $tweet['extended_entities'] ) ? self::objects( $tweet['extended_entities'], 'media' ) : array();
		$found    = $extended ? $extended : self::objects( $entities, 'media' );
		$media    = array();
		foreach ( $found as $m ) {
			$type = '' !== self::str( $m, 'type' ) ? self::str( $m, 'type' ) : 'photo';
			if ( 'photo' === $type && '' !== self::str( $m, 'media_url_https' ) ) {
				$media[] = array(
					'file' => $id . '-' . basename( (string) wp_parse_url( self::str( $m, 'media_url_https' ), PHP_URL_PATH ) ),
					'alt'  => self::str( $m, 'ext_alt_text' ),
				);
			}
		}
		$videos = count( $found ) - count( $media );
		$notes  = $videos ? array( __( 'It had a video or an animated GIF. The timeline does not play uploaded videos yet, so it is not imported (the file stays in your archive).', 'flaghoist-log-import' ) ) : array();
		$entry  = array(
			'item'         => $item,
			'media'        => $media,
			'quoted_media' => array(),
			'link_url'     => '',
			'self_parent'  => '',
			'ref'          => $id,
			'notes'        => $notes,
			'videos'       => $videos,
		);

		// A retweet: the original's author and what the archive kept of its text.
		if ( preg_match( '/^RT @([A-Za-z0-9_]{1,15}):\s?(.*)$/su', $raw, $rt ) ) {
			$entry['item']         = self::retweet( $item, $rt[1], $rt[2], $entities, $found );
			$entry['media']        = array();
			$entry['quoted_media'] = $media;
			return $entry;
		}

		// A status address in the text that is not a reply: the post is a quote of it.
		$reply_to  = self::str( $tweet, 'in_reply_to_status_id_str' );
		$to_user   = self::str( $tweet, 'in_reply_to_user_id_str' );
		$quote_url = '';
		$strip     = array();
		foreach ( self::objects( $entities, 'urls' ) as $u ) {
			if ( '' === $reply_to && '' === $to_user && '' === $quote_url && preg_match( self::STATUS_URL, self::str( $u, 'expanded_url' ), $q ) ) {
				$quote_url             = self::status_url( $q[1], $q[2] );
				$strip[]               = self::str( $u, 'url' );
				$item['kind']          = 'quote';
				$item['reference_url'] = $quote_url;
				$item['quoted']        = array(
					'url'           => $quote_url,
					'author_handle' => $q[1],
					'author_url'    => self::status_url( $q[1], '' ),
				);
			}
		}

		$entry['link_url'] = self::shared_link( $entities, $strip );
		if ( '' !== $reply_to || '' !== $to_user ) {
			$entry['self_parent'] = self::reply( $item, $tweet, $ctx );
		}

		$item['content_html'] = self::text_to_blocks( self::clean_text( $raw, $entities, $strip ) );
		$entry['item']        = $item;
		if ( '' === $item['content_html'] && ! $media && '' === $quote_url && '' === $entry['link_url'] ) {
			return array(
				'empty' => true,
				'ref'   => $id,
			);
		}
		return $entry;
	}

	/**
	 * A retweet's item: kind `repost`, the original's author and what the archive kept of its text.
	 *
	 * @param array<string, mixed>            $item     The post's item so far.
	 * @param string                          $handle   The original's author.
	 * @param string                          $text     The text after "RT @handle: ".
	 * @param array<mixed>                    $entities The post's entities.
	 * @param array<int|string, array<mixed>> $media    The post's media entities (they name the original's id).
	 * @return array<string, mixed>
	 */
	private static function retweet( array $item, string $handle, string $text, array $entities, array $media ): array {
		$name = '';
		foreach ( self::objects( $entities, 'user_mentions' ) as $mention ) {
			if ( 0 === strcasecmp( self::str( $mention, 'screen_name' ), $handle ) ) {
				$name = self::str( $mention, 'name' );
				break;
			}
		}
		$status_id = '';
		foreach ( $media as $m ) {
			if ( '' !== self::str( $m, 'source_status_id' ) ) {
				$status_id = self::str( $m, 'source_status_id' );
				break;
			}
		}
		$orig_url              = self::status_url( $handle, $status_id );
		$item['kind']          = 'repost';
		$item['reference_url'] = $orig_url;
		$item['quoted']        = array(
			'url'           => $orig_url,
			'author_name'   => $name,
			'author_handle' => $handle,
			'author_url'    => self::status_url( $handle, '' ),
			'content_html'  => self::text_to_blocks( self::clean_text( $text, $entities, array() ) ),
		);
		$item['content_html']  = '';
		return $item;
	}

	/**
	 * The first address a post shared that is not X's own (nor the quoted post's).
	 *
	 * @param array<mixed> $entities The post's entities.
	 * @param string[]     $strip    t.co addresses already used (the quoted post's).
	 * @return string
	 */
	private static function shared_link( array $entities, array $strip ): string {
		foreach ( self::objects( $entities, 'urls' ) as $u ) {
			$expanded = self::str( $u, 'expanded_url' );
			if ( '' !== $expanded && ! in_array( self::str( $u, 'url' ), $strip, true ) && ! preg_match( '#^https?://(?:www\.|mobile\.)?(?:twitter|x)\.com/#i', $expanded ) ) {
				return $expanded;
			}
		}
		return '';
	}

	/**
	 * Makes an item a reply to the post it answered, as far as the archive knows it: its address when it has both the
	 * screen name and the id; else the best address it can make (the author's profile when the post's id was lost, the
	 * id alone when the author's name was).
	 *
	 * @param array<string, mixed> $item  The item.
	 * @param array<mixed>         $tweet The tweet.
	 * @param array<string, mixed> $ctx   { network_key, account_id, user_id, screen_name }.
	 * @return string The id of the post answered when it is one of your own (a thread), else ''.
	 * @phpstan-param Context $ctx
	 */
	private static function reply( array &$item, array $tweet, array $ctx ): string {
		$reply_to  = self::str( $tweet, 'in_reply_to_status_id_str' );
		$to_user   = self::str( $tweet, 'in_reply_to_user_id_str' );
		$to_screen = self::str( $tweet, 'in_reply_to_screen_name' );
		$mine      = ( '' !== $ctx['user_id'] && $to_user === $ctx['user_id'] ) || ( '' !== $ctx['screen_name'] && 0 === strcasecmp( $to_screen, $ctx['screen_name'] ) );
		$to_screen = $mine && '' === $to_screen ? $ctx['screen_name'] : $to_screen;
		if ( '' !== $to_screen ) {
			$reply_url = self::status_url( $to_screen, $reply_to );
		} elseif ( '' !== $reply_to ) {
			$reply_url = 'https://x.com/i/web/status/' . $reply_to;
		} else {
			return '';
		}
		$item['kind']          = 'reply';
		$item['reference_url'] = $reply_url;
		$item['quoted']        = array( 'url' => $reply_url );
		if ( '' !== $to_screen ) {
			$item['quoted']['author_handle'] = $to_screen;
			$item['quoted']['author_url']    = self::status_url( $to_screen, '' );
		}
		return $mine ? $reply_to : '';
	}

	/**
	 * The text of a post as people wrote it: the t.co addresses replaced by the real ones, the picture/video addresses X
	 * appended removed, the quoted post's address removed, X's character escapes undone. Plain text only.
	 *
	 * @param string       $text     full_text (a retweet: the part after "RT @name: ").
	 * @param array<mixed> $entities The post's entities.
	 * @param string[]     $strip    t.co addresses to remove (the quoted post's).
	 * @return string
	 */
	public static function clean_text( string $text, array $entities, array $strip ): string {
		foreach ( self::objects( $entities, 'media' ) as $m ) {
			if ( '' !== self::str( $m, 'url' ) ) {
				$text = str_replace( self::str( $m, 'url' ), '', $text );
			}
		}
		foreach ( self::objects( $entities, 'urls' ) as $u ) {
			$short = self::str( $u, 'url' );
			if ( '' !== $short ) {
				$text = str_replace( $short, in_array( $short, $strip, true ) ? '' : self::str( $u, 'expanded_url' ), $text );
			}
		}
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// An address cut in half by the 140-character limit of a retweet cannot be completed: it is dropped.
		$text = (string) preg_replace( '~\s*https?://t\.co/\w*…?~u', '', $text );
		return trim( (string) preg_replace( '/[ \t]+\n/', "\n", $text ) );
	}

	/**
	 * Maps every post, oldest first.
	 *
	 * @param array<int, array<mixed>> $tweets From open().
	 * @param array<string, mixed>     $ctx    { network_key, account_id, user_id, screen_name }.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array{ref: string, kind: string, text: string}>}
	 * @phpstan-param Context $ctx
	 */
	public static function map_all( array $tweets, array $ctx ): array {
		$entries  = array();
		$problems = array();
		foreach ( $tweets as $tweet ) {
			$m = self::map_tweet( $tweet, $ctx );
			if ( null !== $m && ! isset( $m['empty'] ) ) {
				$entries[] = $m;
				continue;
			}
			$problems[] = array(
				'ref'  => '' !== self::str( $tweet, 'id_str' ) ? self::str( $tweet, 'id_str' ) : '?',
				'kind' => 'skipped',
				'text' => null === $m
					? __( 'No believable date or id, so it is not imported (an import never dates a post "now").', 'flaghoist-log-import' )
					: __( 'Nothing in it: no text, no picture, no link.', 'flaghoist-log-import' ),
			);
		}
		usort(
			$entries,
			static fn( array $a, array $b ): int => array( $a['item']['published_gmt'], strlen( $a['ref'] ), $a['ref'] ) <=> array( $b['item']['published_gmt'], strlen( $b['ref'] ), $b['ref'] )
		);
		return array(
			'entries'  => $entries,
			'problems' => $problems,
		);
	}
}
