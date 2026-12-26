<?php
/**
 * Turns the files of a LinkedIn data export into the items Flaghoist Log's archive API takes. Pure: no HTTP, no
 * database (the one lookup it needs, the account and network, comes in as the context).
 *
 * LinkedIn gives two kinds of export. The **complete archive** ("Get a copy of your data", all data, ready after about
 * a day) has `Shares.csv` (your posts and reshares: Date, ShareLink, ShareCommentary, SharedUrl, MediaUrl, Visibility),
 * `Comments.csv` (your comments on other people's posts: Date, Link, Message), `Reactions.csv` (Date, Type, Link) and
 * `InstantReposts.csv` (reposts without words of your own: Date, Link). The **quick (basic) export** only has
 * `Rich_Media.csv`, the list of what you uploaded, which for a feed photo carries the text of its post. All are read:
 * Rich_Media only when there is no Shares.csv (otherwise it lists the same photos again).
 *
 * What the files look like (exports of October 2026): names carry the member id (`Shares_12345678.csv`);
 * Comments.csv escapes a quote as `\"` (not the CSV way); Shares.csv writes each line break inside a post as `"` +
 * break + `"`; every post's Visibility is MEMBER_NETWORK, which is "Anyone" (checked: such posts open without logging
 * in); dates are UTC (they equal the time inside the post's own id); texts are whole, but links are LinkedIn short links
 * (`lnkd.in`, expanded by the runner, which has the network).
 *
 * Rules (the same as for every importer): a comment you made on somebody else's post is imported as a `reply` that
 * points at it, exactly like a Bluesky reply; a post that was not public on LinkedIn is imported as PRIVATE, never
 * published by the import, with LinkedIn's visibility as the reason (`audience`); nothing is ever dated "now"; every
 * record that cannot be imported is listed with its reason.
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
 * LinkedIn export reader and mapper.
 *
 * An entry of the queue: { item, media_urls, link_url, ref, notes, text?, fetch?, own_page? }.
 *
 * @phpstan-type Context array{network_key: string, account_id: int}
 */
final class Linkedin_Mapper {

	/** Largest file read from an archive (a CSV of posts is a few hundred KB; this guards against a bomb). */
	public const MAX_FILE_BYTES = 20971520;

	/**
	 * LinkedIn's reaction types → Flaghoist Log reactions (LinkedIn's own names: EMPATHY is "Love", PRAISE "Celebrate",
	 * APPRECIATION "Support", INTEREST "Insightful", ENTERTAINMENT "Funny", MAYBE "Curious").
	 */
	public const REACTIONS = array(
		'LIKE'          => 'like',
		'EMPATHY'       => 'love',
		'PRAISE'        => 'celebrate',
		'APPRECIATION'  => 'support',
		'INTEREST'      => 'insightful',
		'ENTERTAINMENT' => 'funny',
		'MAYBE'         => 'curious',
	);

	/** The files of an export that are read (never messages, connections or anything else it holds). */
	public const FILES = array( 'shares.csv', 'comments.csv', 'reactions.csv', 'instantreposts.csv', 'rich_media.csv' );

	/**
	 * The CSV files of an export, from a .zip (an archive, or a single CSV given directly): only the five it maps.
	 *
	 * @param string   $path      File path.
	 * @param int|null $max_bytes Most bytes read in all (default: a fifth of the memory still free).
	 * @return array<string, string>|WP_Error Name (lower case, no folder) → content.
	 */
	public static function read_files( string $path, ?int $max_bytes = null ) {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'flaghoist_log_import_file', __( 'That file could not be read.', 'flaghoist-log-import' ) );
		}
		$max_bytes = $max_bytes ?? self::read_limit();

		$head = (string) file_get_contents( $path, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file, 4 bytes.
		if ( str_starts_with( $head, 'PK' ) ) {
			$files = self::read_zip( $path, $max_bytes );
		} else {
			if ( filesize( $path ) > self::MAX_FILE_BYTES ) {
				return new WP_Error( 'flaghoist_log_import_file', __( 'That file is too large to be a LinkedIn CSV.', 'flaghoist-log-import' ) );
			}
			if ( filesize( $path ) > $max_bytes ) {
				return self::too_big( (int) filesize( $path ), $max_bytes );
			}
			$content = (string) Files::read( $path );
			$files   = array( self::guess_name( $content ) => $content );
		}

		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$files = array_intersect_key( $files, array_flip( self::FILES ) );
		if ( ! $files ) {
			return new WP_Error( 'flaghoist_log_import_not_linkedin', __( 'No LinkedIn data was found in that file.', 'flaghoist-log-import' ) );
		}
		return $files;
	}

	/**
	 * Most bytes an export may bring into memory in this request: a fifth of what is still free (a CSV costs several
	 * times its size once read), no limit when PHP has none (the command line, usually).
	 *
	 * @return int
	 */
	private static function read_limit(): int {
		return Common::read_limit();
	}

	/**
	 * The error of an export too large for this request.
	 *
	 * @param int $size      Its size.
	 * @param int $max_bytes Most bytes allowed.
	 * @return WP_Error
	 */
	private static function too_big( int $size, int $max_bytes ): WP_Error {
		return new WP_Error(
			'flaghoist_log_import_too_big',
			sprintf(
				/* translators: 1: size of the export's files, 2: most this server can read in one step. */
				__( 'That export is too large to read in one step on this server (%1$s; at most %2$s here). Import it on the command line instead: wp flaghoist-log-import run <path> --account=<id>', 'flaghoist-log-import' ),
				size_format( $size ),
				size_format( $max_bytes )
			)
		);
	}

	/**
	 * The CSV files of an export given as a .zip: only the five it maps, their declared sizes checked before reading.
	 *
	 * @param string $path      The .zip.
	 * @param int    $max_bytes Most bytes read in all.
	 * @return array<string, string>|WP_Error Name → content.
	 */
	private static function read_zip( string $path, int $max_bytes ) {
		if ( ! class_exists( ZipArchive::class ) ) {
			return new WP_Error( 'flaghoist_log_import_zip', __( 'This server cannot open .zip files (the PHP zip extension is missing). Unzip the export and give the Shares.csv file instead.', 'flaghoist-log-import' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'flaghoist_log_import_zip', __( 'That .zip file could not be opened.', 'flaghoist-log-import' ) );
		}
		$wanted = array();
		$size   = 0;
		for ( $i = 0, $count = $zip->count(); $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			$name = is_array( $stat ) ? self::file_key( (string) $stat['name'] ) : '';
			if ( ! is_array( $stat ) || ! in_array( $name, self::FILES, true ) || (int) $stat['size'] > self::MAX_FILE_BYTES || isset( $wanted[ $name ] ) ) {
				continue;
			}
			$wanted[ $name ] = $i;
			$size           += (int) $stat['size'];
		}
		if ( $size > $max_bytes ) {
			$zip->close();
			return self::too_big( $size, $max_bytes );
		}
		$files = array();
		foreach ( $wanted as $name => $i ) {
			$content = $zip->getFromIndex( $i );
			if ( false !== $content ) {
				$files[ $name ] = $content;
			}
		}
		$zip->close();
		return $files;
	}

	/**
	 * The name a file of the export is known by: lower case, no folder, without the member id LinkedIn adds
	 * (`Shares_12345678.csv` is `shares.csv`).
	 *
	 * @param string $name Name inside the archive.
	 * @return string
	 */
	public static function file_key( string $name ): string {
		return (string) preg_replace( '/_\d{3,}(\.csv)$/', '$1', strtolower( basename( $name ) ) );
	}

	/**
	 * Which LinkedIn file a lone CSV is, from its header.
	 *
	 * @param string $content CSV text.
	 * @return string `shares.csv`, `comments.csv`, `reactions.csv`, `instantreposts.csv`, `rich_media.csv` or `unknown.csv`.
	 */
	private static function guess_name( string $content ): string {
		$first = strtolower( (string) strtok( self::without_bom( $content ), "\n" ) );
		$cols  = array_map( 'trim', explode( ',', trim( $first ) ) );
		if ( str_contains( $first, 'sharecommentary' ) || str_contains( $first, 'sharelink' ) ) {
			return 'shares.csv';
		}
		if ( str_contains( $first, 'message' ) && str_contains( $first, 'link' ) ) {
			return 'comments.csv';
		}
		if ( array( 'date', 'type', 'link' ) === $cols ) {
			return 'reactions.csv';
		}
		if ( array( 'date', 'link' ) === $cols ) {
			return 'instantreposts.csv';
		}
		if ( str_contains( $first, 'media description' ) ) {
			return 'rich_media.csv';
		}
		return 'unknown.csv';
	}

	/**
	 * Text without a UTF-8 byte order mark.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function without_bom( string $text ): string {
		return str_starts_with( $text, "\xEF\xBB\xBF" ) ? substr( $text, 3 ) : $text;
	}

	/**
	 * Reads CSV text into rows keyed by the header's names (trimmed, lower case). Handles a BOM, quoted fields with line
	 * breaks and doubled quotes, with no escape character: a backslash is text (Shares.csv: a post may end in one).
	 * Comments.csv alone writes a quote as `\"`: with `$backslash_quotes`, those become doubled quotes first (a comment
	 * ending in a backslash cannot be told apart there).
	 *
	 * @param string $text             CSV text.
	 * @param bool   $backslash_quotes Whether `\"` is a quote (Comments.csv).
	 * @return list<array<string, string>>
	 */
	public static function csv_rows( string $text, bool $backslash_quotes = false ): array {
		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory stream to parse text.
		if ( false === $stream ) {
			return array();
		}
		fwrite( $stream, $backslash_quotes ? str_replace( '\\"', '""', self::without_bom( $text ) ) : self::without_bom( $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- same.
		rewind( $stream );

		$header = null;
		$rows   = array();
		while ( true ) {
			$cells = fgetcsv( $stream, 0, ',', '"', '' );
			if ( false === $cells ) {
				break;
			}
			// A blank line.
			if ( array( null ) === $cells ) {
				continue;
			}
			if ( null === $header ) {
				$header = array_map( static fn( $name ): string => strtolower( trim( (string) $name ) ), $cells );
				continue;
			}
			$row = array();
			foreach ( $header as $i => $name ) {
				$row[ $name ] = isset( $cells[ $i ] ) ? (string) $cells[ $i ] : '';
			}
			$rows[] = $row;
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same.
		return $rows;
	}

	/**
	 * Whether a date was read without warnings.
	 *
	 * @param DateTimeImmutable|false $date The date read.
	 * @return bool
	 */
	private static function clean_date( $date ): bool {
		$err = DateTimeImmutable::getLastErrors();
		return false !== $date && ( false === $err || ( 0 === $err['warning_count'] && 0 === $err['error_count'] ) );
	}

	/**
	 * A date from Shares.csv / Comments.csv ("2024-05-14 09:21:33", UTC) as ISO 8601 UTC.
	 *
	 * @param string $value Date text.
	 * @return string '' when it is not a real date.
	 */
	public static function parse_utc( string $value ): string {
		$value = trim( $value );
		foreach ( array( 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s\Z', 'Y-m-d' ) as $format ) {
			$date = DateTimeImmutable::createFromFormat( '!' . $format, $value, new DateTimeZone( 'UTC' ) );
			if ( self::clean_date( $date ) && $date && $date->format( $format ) === $value ) {
				return $date->format( 'Y-m-d\TH:i:s\Z' );
			}
		}
		return '';
	}

	/**
	 * The date of a Rich_Media row: "You uploaded a feed photo on February 16, 2026 at 11:01 AM (GMT)".
	 *
	 * @param string $text The row's first column.
	 * @return string ISO 8601 UTC, '' when none.
	 */
	public static function parse_rich_media_date( string $text ): string {
		if ( ! preg_match( '/on ([A-Za-z]+ \d{1,2}, \d{4}) at (\d{1,2}:\d{2} [AP]M)/', $text, $m ) ) {
			return '';
		}
		$date = DateTimeImmutable::createFromFormat( '!F j, Y g:i A', $m[1] . ' ' . $m[2], new DateTimeZone( 'UTC' ) );
		return self::clean_date( $date ) && $date ? $date->format( 'Y-m-d\TH:i:s\Z' ) : '';
	}

	/**
	 * The id a post is known by: the LinkedIn URN found in its address when there is one (so a re-import, or a post the
	 * timeline already holds, is recognized), else a stable hash.
	 *
	 * @param string $link Address of the post.
	 * @param string $seed What to hash when the address has no URN.
	 * @return string
	 */
	public static function remote_id( string $link, string $seed ): string {
		if ( preg_match( '/urn:li:(?:share|ugcPost|activity|groupPost|comment):[A-Za-z0-9_,()\-]+/', rawurldecode( $link ), $m ) ) {
			return $m[0];
		}
		if ( preg_match( '/activity-(\d{10,})/', $link, $m ) ) {
			return 'urn:li:activity:' . $m[1];
		}
		return 'linkedin:' . sha1( $seed );
	}

	/**
	 * Whether an address is a post on LinkedIn itself (a reshare, or a comment's target).
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_linkedin_post( string $url ): bool {
		return (bool) preg_match( '#^https?://([a-z0-9-]+\.)?linkedin\.com/(feed/update|posts|pulse)/#i', trim( $url ) );
	}

	/**
	 * A plain address, or ''.
	 *
	 * @param string $url Text.
	 * @return string
	 */
	private static function clean_url( string $url ): string {
		$url = trim( $url );
		return ( '' !== $url && preg_match( '#^https?://#i', $url ) ) ? esc_url_raw( $url ) : '';
	}

	/**
	 * A skipped record.
	 *
	 * @param string $ref  The record.
	 * @param string $text Why.
	 * @return array{ref: string, kind: string, text: string}
	 */
	private static function problem( string $ref, string $text ): array {
		return array(
			'ref'  => $ref,
			'kind' => 'skipped',
			'text' => $text,
		);
	}

	/**
	 * The problem of a record without a believable date.
	 *
	 * @param string $ref The record.
	 * @return array{ref: string, kind: string, text: string}
	 */
	private static function no_date( string $ref ): array {
		return self::problem( $ref, __( 'No believable date, so it is not imported (an import never dates a post "now").', 'flaghoist-log-import' ) );
	}

	/**
	 * Maps the rows of one file: each row gives an entry (it has an `item`), a problem, or nothing (a row that is not a
	 * post).
	 *
	 * @param array<int, array<string, string>> $rows Rows from csv_rows().
	 * @param string                            $file File name, for the report (`Shares.csv row 2`: the header is line 1).
	 * @param callable                          $map  Maps a row and its reference.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, mixed>>, ignored: int}
	 * @phpstan-param callable(array<string, string>, string): array<string, mixed> $map
	 */
	private static function collect( array $rows, string $file, callable $map ): array {
		$out = array(
			'entries'  => array(),
			'problems' => array(),
			'ignored'  => 0,
		);
		foreach ( array_values( $rows ) as $n => $row ) {
			$mapped = $map( $row, $file . ' row ' . ( $n + 2 ) );
			if ( isset( $mapped['item'] ) ) {
				$out['entries'][] = $mapped;
			} elseif ( $mapped ) {
				$out['problems'][] = $mapped;
			} else {
				++$out['ignored'];
			}
		}
		return $out;
	}

	/**
	 * The fields every item of an export starts with.
	 *
	 * @param array<string, mixed> $ctx  { network_key, account_id }.
	 * @param string               $kind Kind.
	 * @param string               $date ISO 8601 UTC.
	 * @return array<string, mixed>
	 * @phpstan-param Context $ctx
	 */
	private static function base_item( array $ctx, string $kind, string $date ): array {
		return array(
			'network_key'   => $ctx['network_key'],
			'account_id'    => $ctx['account_id'],
			'origin'        => 'import',
			'kind'          => $kind,
			'content_html'  => '',
			'published_gmt' => $date,
			'status'        => 'publish',
		);
	}

	/**
	 * Maps Shares.csv (your posts and reshares).
	 *
	 * @param array<int, array<string, string>> $rows Rows from csv_rows().
	 * @param array<string, mixed>              $ctx  { network_key, account_id }.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, mixed>>, ignored: int}
	 * @phpstan-param Context $ctx
	 */
	public static function map_shares( array $rows, array $ctx ): array {
		return self::collect( $rows, 'Shares.csv', static fn( array $row, string $ref ): array => self::share( $row, $ref, $ctx ) );
	}

	/**
	 * One row of Shares.csv.
	 *
	 * @param array<string, string> $row Row.
	 * @param string                $ref Its reference.
	 * @param array<string, mixed>  $ctx { network_key, account_id }.
	 * @return array<string, mixed> An entry or a problem.
	 * @phpstan-param Context $ctx
	 */
	private static function share( array $row, string $ref, array $ctx ): array {
		$date = self::parse_utc( $row['date'] ?? '' );
		// Shares.csv writes a line break inside a post as `"` + break + `"`.
		$text  = str_replace( "\"\n\"", "\n", str_replace( "\r\n", "\n", $row['sharecommentary'] ?? '' ) );
		$link  = self::clean_url( $row['sharelink'] ?? '' );
		$url   = self::clean_url( $row['sharedurl'] ?? '' );
		$media = self::clean_url( $row['mediaurl'] ?? '' );
		$vis   = strtoupper( trim( $row['visibility'] ?? '' ) );
		if ( '' === $date ) {
			return self::no_date( $ref );
		}
		if ( '' === trim( $text ) && '' === $url && '' === $media && '' === $link ) {
			return self::problem( $ref, __( 'Nothing in it: no text, no link, no picture.', 'flaghoist-log-import' ) );
		}

		$item                    = self::base_item( $ctx, 'post', $date );
		$item['content_html']    = Common::text_to_blocks( $text );
		$item['status']          = self::status_for( $vis );
		$item['remote_post_id']  = self::remote_id( $link, $date . '|' . $text . '|' . $url );
		$item['remote_post_url'] = $link;
		if ( 'private' === $item['status'] ) {
			// Stored for Flaghoist Log in the platform's own words, as data: not translated.
			$item['audience'] = 'LinkedIn visibility: ' . $vis;
		}
		$link_url = '';
		$fetch    = '';
		if ( '' !== $url && self::is_linkedin_post( $url ) ) {
			// A reshare of a LinkedIn post: its copy is read from its public page at run time (the address is kept if it
			// cannot be).
			$item['kind']          = '' !== trim( $text ) ? 'quote' : 'repost';
			$item['reference_url'] = $url;
			$item['quoted']        = array( 'url' => $url );
			$fetch                 = 'original';
		} elseif ( '' !== $url ) {
			$link_url = $url;
		} elseif ( '' === trim( $text ) && '' === $media ) {
			// Nothing but its own address: a repost the export does not say of what (the post's own page names the
			// original).
			$item['kind'] = 'repost';
		}
		return array(
			'item'       => $item,
			'media_urls' => '' !== $media ? array( $media ) : array(),
			'link_url'   => $link_url,
			'ref'        => $ref,
			'notes'      => array(),
			'text'       => $text,
			'fetch'      => $fetch,
			// Your own post's public page has what the export leaves out: its picture, the post it quoted, whether it
			// showed a link card.
			'own_page'   => '' !== $link && 'publish' === $item['status'],
		);
	}

	/**
	 * Maps Comments.csv: your comments on other people's posts become replies.
	 *
	 * @param array<int, array<string, string>> $rows Rows from csv_rows().
	 * @param array<string, mixed>              $ctx  { network_key, account_id }.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, mixed>>, ignored: int}
	 * @phpstan-param Context $ctx
	 */
	public static function map_comments( array $rows, array $ctx ): array {
		return self::collect( $rows, 'Comments.csv', static fn( array $row, string $ref ): array => self::comment( $row, $ref, $ctx ) );
	}

	/**
	 * One row of Comments.csv.
	 *
	 * @param array<string, string> $row Row.
	 * @param string                $ref Its reference.
	 * @param array<string, mixed>  $ctx { network_key, account_id }.
	 * @return array<string, mixed> An entry or a problem.
	 * @phpstan-param Context $ctx
	 */
	private static function comment( array $row, string $ref, array $ctx ): array {
		$date    = self::parse_utc( $row['date'] ?? '' );
		$message = $row['message'] ?? '';
		$link    = self::clean_url( $row['link'] ?? '' );
		if ( '' === $date ) {
			return self::no_date( $ref );
		}
		if ( '' === trim( $message ) ) {
			return self::problem( $ref, __( 'A comment with no text.', 'flaghoist-log-import' ) );
		}
		$item                 = self::base_item( $ctx, 'reply', $date );
		$item['content_html'] = Common::text_to_blocks( $message );
		// A comment has no address of its own in the export: it is known by what it says, when and where.
		$item['remote_post_id']  = 'linkedin-comment:' . sha1( $date . '|' . $link . '|' . $message );
		$item['remote_post_url'] = $link;
		if ( '' !== $link ) {
			$item['reference_url'] = $link;
			$item['quoted']        = array( 'url' => $link );
		}
		return array(
			'item'       => $item,
			'media_urls' => array(),
			'link_url'   => '',
			'ref'        => $ref,
			'notes'      => array(),
			'text'       => $message,
			'fetch'      => self::is_linkedin_post( $link ) ? 'original' : '',
		);
	}

	/**
	 * The comment a reaction was given to, from its address (`...?commentUrn=urn:li:comment:(activity:1,2)`).
	 *
	 * @param string $link Address.
	 * @return string The comment's URN, '' when the reaction was given to the post itself.
	 */
	public static function comment_urn( string $link ): string {
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $args );
		$urn = isset( $args['commentUrn'] ) && is_string( $args['commentUrn'] ) ? $args['commentUrn'] : '';
		return preg_match( '/^urn:li:comment:\([A-Za-z]+:\d+,\d+\)$/', $urn ) ? $urn : '';
	}

	/**
	 * Maps Reactions.csv: each reaction to somebody's post becomes a `reaction` entry pointing at it.
	 *
	 * @param array<int, array<string, string>> $rows Rows from csv_rows().
	 * @param array<string, mixed>              $ctx  { network_key, account_id }.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, mixed>>, ignored: int}
	 * @phpstan-param Context $ctx
	 */
	public static function map_reactions( array $rows, array $ctx ): array {
		return self::collect( $rows, 'Reactions.csv', static fn( array $row, string $ref ): array => self::reaction( $row, $ref, $ctx ) );
	}

	/**
	 * One row of Reactions.csv.
	 *
	 * @param array<string, string> $row Row.
	 * @param string                $ref Its reference.
	 * @param array<string, mixed>  $ctx { network_key, account_id }.
	 * @return array<string, mixed> An entry or a problem.
	 * @phpstan-param Context $ctx
	 */
	private static function reaction( array $row, string $ref, array $ctx ): array {
		$date = self::parse_utc( $row['date'] ?? '' );
		$link = self::clean_url( $row['link'] ?? '' );
		$type = strtoupper( trim( $row['type'] ?? '' ) );
		if ( '' === $date ) {
			return self::no_date( $ref );
		}
		if ( '' === $link ) {
			return self::problem( $ref, __( 'A reaction without the address of the post it was given to.', 'flaghoist-log-import' ) );
		}
		$notes = array();
		if ( ! isset( self::REACTIONS[ $type ] ) ) {
			/* translators: %s: LinkedIn's name of the reaction. */
			$notes[] = sprintf( __( 'LinkedIn reaction "%s" is not known here: imported as a like.', 'flaghoist-log-import' ), $type );
		}
		$comment          = self::comment_urn( $link );
		$item             = self::base_item( $ctx, 'reaction', $date );
		$item['reaction'] = self::REACTIONS[ $type ] ?? 'like';
		// One reaction per post or comment: known by what it was given to (changing it on LinkedIn keeps the same entry).
		$item['remote_post_id']  = 'linkedin-reaction:' . ( '' !== $comment ? $comment : self::remote_id( $link, $link ) );
		$item['remote_post_url'] = $link;
		$item['reference_url']   = $link;
		$item['quoted']          = array( 'url' => $link );
		if ( '' !== $comment ) {
			$item['reaction_target'] = 'comment';
		}
		return array(
			'item'       => $item,
			'media_urls' => array(),
			'link_url'   => '',
			'ref'        => $ref,
			'notes'      => $notes,
		);
	}

	/**
	 * Maps InstantReposts.csv: a repost without words of your own, pointing at the original.
	 *
	 * @param array<int, array<string, string>> $rows Rows from csv_rows().
	 * @param array<string, mixed>              $ctx  { network_key, account_id }.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, mixed>>, ignored: int}
	 * @phpstan-param Context $ctx
	 */
	public static function map_instant_reposts( array $rows, array $ctx ): array {
		return self::collect( $rows, 'InstantReposts.csv', static fn( array $row, string $ref ): array => self::instant_repost( $row, $ref, $ctx ) );
	}

	/**
	 * One row of InstantReposts.csv.
	 *
	 * @param array<string, string> $row Row.
	 * @param string                $ref Its reference.
	 * @param array<string, mixed>  $ctx { network_key, account_id }.
	 * @return array<string, mixed> An entry or a problem.
	 * @phpstan-param Context $ctx
	 */
	private static function instant_repost( array $row, string $ref, array $ctx ): array {
		$date = self::parse_utc( $row['date'] ?? '' );
		$link = self::clean_url( $row['link'] ?? '' );
		if ( '' === $date ) {
			return self::no_date( $ref );
		}
		if ( '' === $link ) {
			return self::problem( $ref, __( 'A repost without the address of the original.', 'flaghoist-log-import' ) );
		}
		$item = self::base_item( $ctx, 'repost', $date );
		// A repost has no address of its own in the export: the original's, plus when.
		$item['remote_post_id']  = 'linkedin-repost:' . self::remote_id( $link, $link ) . '@' . $date;
		$item['remote_post_url'] = $link;
		$item['reference_url']   = $link;
		$item['quoted']          = array( 'url' => $link );
		return array(
			'item'       => $item,
			'media_urls' => array(),
			'link_url'   => '',
			'ref'        => $ref,
			'notes'      => array(),
			'fetch'      => self::is_linkedin_post( $link ) ? 'original' : '',
		);
	}

	/**
	 * Maps Rich_Media.csv of the quick export: only the feed photos that carry the text of a post. (Documents, profile
	 * and background photos, and photos with no text are not posts.)
	 *
	 * @param array<int, array<string, string>> $rows Rows from csv_rows().
	 * @param array<string, mixed>              $ctx  { network_key, account_id }.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, mixed>>, ignored: int}
	 * @phpstan-param Context $ctx
	 */
	public static function map_rich_media( array $rows, array $ctx ): array {
		return self::collect( $rows, 'Rich_Media.csv', static fn( array $row, string $ref ): array => self::rich_media( $row, $ref, $ctx ) );
	}

	/**
	 * One row of Rich_Media.csv.
	 *
	 * @param array<string, string> $row Row.
	 * @param string                $ref Its reference.
	 * @param array<string, mixed>  $ctx { network_key, account_id }.
	 * @return array<string, mixed> An entry, a problem, or nothing (not a post: a document, a profile or background photo).
	 * @phpstan-param Context $ctx
	 */
	private static function rich_media( array $row, string $ref, array $ctx ): array {
		$what = $row['date/time'] ?? '';
		if ( false === stripos( $what, 'feed photo' ) && false === stripos( $what, 'feed video' ) ) {
			return array();
		}
		$date  = self::parse_rich_media_date( $what );
		$text  = trim( $row['media description'] ?? '', " \t\n\r\0\x0B-" );
		$media = self::clean_url( $row['media link'] ?? '' );
		if ( '' === $date ) {
			return self::no_date( $ref );
		}
		if ( '' === $text ) {
			return self::problem( $ref, __( 'A photo with no text: the quick export does not say which post it belonged to. Ask LinkedIn for the complete archive to get it.', 'flaghoist-log-import' ) );
		}
		$item                    = self::base_item( $ctx, 'post', $date );
		$item['content_html']    = Common::text_to_blocks( $text );
		$item['remote_post_id']  = 'linkedin:' . sha1( $date . '|' . $text );
		$item['remote_post_url'] = '';
		return array(
			'item'       => $item,
			'media_urls' => '' !== $media ? array( $media ) : array(),
			'link_url'   => '',
			'ref'        => $ref,
			'notes'      => '' === $media ? array( __( 'The quick export does not include the picture of this post.', 'flaghoist-log-import' ) ) : array(),
		);
	}

	/**
	 * What status a post gets from the visibility it had on LinkedIn: only what anyone could see there becomes public
	 * here. MEMBER_NETWORK is what the export writes for an "Anyone" post (checked in October 2026: such posts open without
	 * logging in); anything else (connections only, a group...) is private.
	 *
	 * @param string $visibility LinkedIn's visibility word ('' when the column is absent).
	 * @return string `publish` or `private` (the import says so in its report, in words).
	 */
	private static function status_for( string $visibility ): string {
		return in_array( $visibility, array( '', 'PUBLIC', 'MEMBER_NETWORK' ), true ) ? 'publish' : 'private';
	}

	/**
	 * Everything an export holds, mapped, oldest first.
	 *
	 * @param array<string, string> $files Name → content, from read_files().
	 * @param array<string, mixed>  $ctx   { network_key, account_id }.
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, mixed>>, notes: list<string>, ignored: int}
	 * @phpstan-param Context $ctx
	 */
	public static function map_export( array $files, array $ctx ): array {
		$entries  = array();
		$problems = array();
		$notes    = array();
		$ignored  = 0;
		$parts    = array();
		if ( isset( $files['shares.csv'] ) ) {
			$parts[] = self::map_shares( self::csv_rows( $files['shares.csv'] ), $ctx );
		} elseif ( isset( $files['rich_media.csv'] ) ) {
			$part    = self::map_rich_media( self::csv_rows( $files['rich_media.csv'] ), $ctx );
			$parts[] = $part;
			$ignored = $part['ignored'];
			$notes[] = __( 'This is the quick export: it has no list of your posts (Shares.csv), only what you uploaded. Only the photos that carry a post’s text can be imported. Ask LinkedIn for the complete archive (Settings, Data privacy, Get a copy of your data, "Want something in particular?" and choose Posts and Comments, or the full archive) to import all of your posts and comments.', 'flaghoist-log-import' );
		}
		if ( isset( $files['comments.csv'] ) ) {
			$parts[] = self::map_comments( self::csv_rows( $files['comments.csv'], true ), $ctx );
		} elseif ( isset( $files['shares.csv'] ) ) {
			$notes[] = __( 'There is no Comments.csv in this export, so the comments you made on other people’s posts are not included.', 'flaghoist-log-import' );
		}
		if ( isset( $files['instantreposts.csv'] ) ) {
			$parts[] = self::map_instant_reposts( self::csv_rows( $files['instantreposts.csv'] ), $ctx );
		}
		if ( isset( $files['reactions.csv'] ) ) {
			$parts[] = self::map_reactions( self::csv_rows( $files['reactions.csv'] ), $ctx );
		}
		foreach ( $parts as $part ) {
			$entries  = array_merge( $entries, $part['entries'] );
			$problems = array_merge( $problems, $part['problems'] );
		}
		if ( ! $parts ) {
			$notes[] = __( 'There is no Shares.csv, Comments.csv, Reactions.csv, InstantReposts.csv or Rich_Media.csv in this export.', 'flaghoist-log-import' );
		}

		usort(
			$entries,
			static fn( array $a, array $b ): int => array( $a['item']['published_gmt'], $a['item']['remote_post_id'] ) <=> array( $b['item']['published_gmt'], $b['item']['remote_post_id'] )
		);
		return array(
			'entries'  => $entries,
			'problems' => $problems,
			'notes'    => $notes,
			'ignored'  => $ignored,
		);
	}
}
