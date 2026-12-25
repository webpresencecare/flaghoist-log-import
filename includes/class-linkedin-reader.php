<?php
/**
 * Reads LinkedIn's PUBLIC pages, the ones anybody sees without logging in, for what the export leaves out: the post a
 * comment answered or a repost shared (author, text, picture), your own post's picture and the original it quoted, and
 * the real address behind a `lnkd.in` short link. Nothing is ever sent but a plain GET; no login, no cookie.
 *
 * The pages are parsed by Flaghoist Log (through Wall), so the Log a post screen and this importer read LinkedIn alike.
 *
 * Polite by design: requests to LinkedIn are spaced (DELAY). A refusal or a temporary failure (429, 403, 999, a server
 * error, no answer) is never remembered: the reader answers "later" (code LATER, with `retry_after`) and the runner
 * pauses the job on that post. After MAX_REFUSALS of them in a row the job stops asking LinkedIn and imports the rest
 * with the export's data only. Lasting answers (a post, "not public", "gone", a short link's target) are kept in the
 * job cache, so a re-run asks nothing twice; your own posts' pages are not kept (each is read once).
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
 * LinkedIn public page reader.
 */
final class Linkedin_Reader {

	/** Seconds between two requests to LinkedIn. */
	public const DELAY = 1.5;

	/** Refusals in a row after which the job stops asking LinkedIn. */
	public const MAX_REFUSALS = 5;

	/** Largest page read (a post page is about 150 KB). */
	public const MAX_BYTES = 2097152;

	/** Error code: ask again later (data: retry_after, in seconds); the job pauses. */
	public const LATER = 'flaghoist_log_import_linkedin_later';

	/** Error code: the job stopped asking LinkedIn. */
	public const STOPPED = 'flaghoist_log_import_linkedin_stopped';

	/** Error code: LinkedIn shows no post without logging in (deleted, or not public). */
	public const NOT_PUBLIC = 'flaghoist_log_import_linkedin_not_public';

	/** Seconds a pause lasts when LinkedIn does not say, per refusal in a row. */
	private const PAUSE = 60;

	/**
	 * Reads a public post page (once per address when `$remember`: the job cache keeps every lasting answer, errors with
	 * their code).
	 *
	 * @param string               $url      The post's address.
	 * @param array<mixed>         $cache    Job cache.
	 * @param array<string, mixed> $state    Job state (pacing and refusals).
	 * @param bool                 $remember Whether to keep the answer in the job cache (not for a page read only once).
	 * @return array<string, mixed>|WP_Error What Wall::linkedin_post_page() gives, plus `via` when a repost's page led to
	 *                                       the post it shared. Errors: LATER, STOPPED, NOT_PUBLIC, or why it is gone.
	 */
	public static function post( string $url, array &$cache, array &$state, bool $remember = true ) {
		$key = 'url:' . $url;
		if ( isset( $cache['li_posts'][ $key ] ) && is_array( $cache['li_posts'][ $key ] ) ) {
			$hit = $cache['li_posts'][ $key ];
			return isset( $hit['_error'] ) ? new WP_Error( (string) $hit['_error'], (string) ( $hit['_message'] ?? '' ) ) : $hit;
		}
		$post = self::read_post( $url, $state );
		if ( $remember && ( ! is_wp_error( $post ) || ! in_array( $post->get_error_code(), array( self::LATER, self::STOPPED ), true ) ) ) {
			$cache['li_posts'][ $key ] = is_wp_error( $post ) ? array(
				'_error'   => $post->get_error_code(),
				'_message' => $post->get_error_message(),
			) : $post;
		}
		return $post;
	}

	/**
	 * Reads a post page, following a repost's page to the post it shared.
	 *
	 * @param string               $url   The post's address.
	 * @param array<string, mixed> $state Job state.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function read_post( string $url, array &$state ) {
		$page = self::request( $url, $state );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$post = Wall::linkedin_post_page( $page );
		if ( null !== $post ) {
			return $post;
		}
		// A repost's own page (an InstantReposts.csv link, or a comment on somebody's repost) shows no post, only the
		// activity it shared: follow that one, once.
		$other = Wall::linkedin_shared_activity( $page, $url );
		if ( '' !== $other ) {
			$shared = self::request( $other, $state );
			if ( is_wp_error( $shared ) ) {
				return $shared;
			}
			$post = Wall::linkedin_post_page( $shared );
			if ( null !== $post ) {
				$post['via'] = $other;
				return $post;
			}
		}
		return new WP_Error( self::NOT_PUBLIC, __( 'LinkedIn did not show it without logging in (deleted, or not public).', 'flaghoist-log-import' ) );
	}

	/**
	 * The real address behind a `lnkd.in` link (once per link: the job cache keeps every lasting answer). Short codes
	 * are case-sensitive, so the cache keeps their case.
	 *
	 * @param string               $short The short link.
	 * @param array<mixed>         $cache Job cache.
	 * @param array<string, mixed> $state Job state.
	 * @return string|WP_Error '' when it cannot be found; LATER or STOPPED.
	 */
	public static function expand( string $short, array &$cache, array &$state ) {
		$key = rtrim( $short, '/' );
		if ( isset( $cache['li_short'][ $key ] ) ) {
			return (string) $cache['li_short'][ $key ];
		}
		$page = self::request_short( $short, $state );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$real                      = is_array( $page ) ? Wall::linkedin_redirect_target( $page['location'] ) : Wall::linkedin_short_link_target( $page );
		$cache['li_short'][ $key ] = $real;
		return $real;
	}

	/**
	 * Plain text with every `lnkd.in` link replaced by its real address (a link that cannot be expanded stays as it was).
	 *
	 * @param string               $text  Plain text.
	 * @param array<mixed>         $cache Job cache.
	 * @param array<string, mixed> $state Job state.
	 * @return string|WP_Error LATER when LinkedIn asked to wait (nothing is replaced then).
	 */
	public static function expand_text( string $text, array &$cache, array &$state ) {
		$later = null;
		$out   = (string) preg_replace_callback(
			'#https?://lnkd\.in/[A-Za-z0-9_-]+#i',
			static function ( array $m ) use ( &$cache, &$state, &$later ): string {
				$real = null === $later ? self::expand( $m[0], $cache, $state ) : '';
				if ( is_wp_error( $real ) ) {
					$later = self::LATER === $real->get_error_code() ? $real : null;
					return $m[0];
				}
				return '' !== $real ? $real : $m[0];
			},
			$text
		);
		return $later instanceof WP_Error ? $later : $out;
	}

	/**
	 * Waits until DELAY has passed since the job's last request to LinkedIn.
	 *
	 * @param array<string, mixed> $state Job state (`li_last`).
	 * @return void
	 */
	private static function pace( array $state ): void {
		$wait = self::DELAY - ( microtime( true ) - (float) ( $state['li_last'] ?? 0.0 ) );
		if ( $wait > 0 ) {
			usleep( (int) ( $wait * 1000000 ) );
		}
	}

	/**
	 * The error of a job that stopped asking LinkedIn.
	 *
	 * @return WP_Error
	 */
	private static function stopped(): WP_Error {
		return new WP_Error( self::STOPPED, __( 'LinkedIn refused several requests in a row, so the import stopped asking it.', 'flaghoist-log-import' ) );
	}

	/**
	 * Whether an HTTP status is a refusal or a failure that passes by itself (no answer, 403, 429, 999, a server error).
	 *
	 * @param int $status Status (0: no answer).
	 * @return bool
	 */
	private static function temporary( int $status ): bool {
		return 0 === $status || in_array( $status, array( 403, 429, 999 ), true ) || $status >= 500;
	}

	/**
	 * Counts a refusal: LATER (pause the job), or STOPPED with a note after MAX_REFUSALS in a row.
	 *
	 * @param array<string, mixed> $state       Job state.
	 * @param int                  $retry_after Seconds LinkedIn asked for (0: not said).
	 * @param string               $message     What happened.
	 * @return WP_Error
	 */
	private static function refused( array &$state, int $retry_after, string $message ): WP_Error {
		$state['li_refusals'] = (int) ( $state['li_refusals'] ?? 0 ) + 1;
		if ( $state['li_refusals'] >= self::MAX_REFUSALS ) {
			$state['li_stopped'] = true;
			Common::note( $state, '', __( 'LinkedIn refused several requests in a row, even after waiting: the rest is imported from the export only (no copies of the originals, no pictures from the pages, short links kept).', 'flaghoist-log-import' ) );
			return self::stopped();
		}
		return new WP_Error( self::LATER, $message, array( 'retry_after' => $retry_after > 0 ? $retry_after : self::PAUSE * (int) $state['li_refusals'] ) );
	}

	/**
	 * One paced GET of a short link that does not follow a redirect.
	 *
	 * @param string               $url   Address.
	 * @param array<string, mixed> $state Job state (`li_last`, `li_refusals`, `li_stopped`, `requests`).
	 * @return string|array{location: string}|WP_Error The page, { location } for a redirect, '' for an answer that has no
	 *                                                 target (it is not asked again); LATER or STOPPED.
	 */
	private static function request_short( string $url, array &$state ) {
		if ( ! empty( $state['li_stopped'] ) ) {
			return self::stopped();
		}
		self::pace( $state );
		$raw               = Http::get_unfollowed( $url, self::MAX_BYTES );
		$state['li_last']  = microtime( true );
		$state['requests'] = (int) ( $state['requests'] ?? 0 ) + 1;
		$code              = is_wp_error( $raw ) ? 0 : (int) wp_remote_retrieve_response_code( $raw );
		if ( is_wp_error( $raw ) || self::temporary( $code ) ) {
			$retry = is_wp_error( $raw ) ? 0 : (int) wp_remote_retrieve_header( $raw, 'retry-after' );
			/* translators: %d: HTTP status code (0: no answer). */
			return self::refused( $state, $retry, sprintf( __( 'LinkedIn did not answer a short link (HTTP %d): the import waits and asks again.', 'flaghoist-log-import' ), $code ) );
		}
		$state['li_refusals'] = 0;
		if ( $code >= 300 && $code < 400 ) {
			$location = wp_remote_retrieve_header( $raw, 'location' );
			return array( 'location' => is_array( $location ) ? (string) reset( $location ) : $location );
		}
		return 200 === $code ? wp_remote_retrieve_body( $raw ) : '';
	}

	/**
	 * One paced GET to LinkedIn.
	 *
	 * @param string               $url   Address.
	 * @param array<string, mixed> $state Job state (`li_last`, `li_refusals`, `li_stopped`, `requests`).
	 * @return string|WP_Error The page; LATER, STOPPED, or a lasting error (gone, too big, another HTTP error).
	 */
	private static function request( string $url, array &$state ) {
		if ( ! empty( $state['li_stopped'] ) ) {
			return self::stopped();
		}
		self::pace( $state );
		$answer            = Http::get( $url, self::MAX_BYTES );
		$state['li_last']  = microtime( true );
		$state['requests'] = (int) ( $state['requests'] ?? 0 ) + 1;
		if ( ! is_wp_error( $answer ) ) {
			$state['li_refusals'] = 0;
			return $answer['body'];
		}
		$data   = $answer->get_error_data();
		$data   = is_array( $data ) ? $data : array();
		$limit  = 'flaghoist_log_import_rate_limited' === $answer->get_error_code();
		$status = $limit ? 429 : (int) ( $data['status'] ?? -1 );
		if ( 'flaghoist_log_import_http' === $answer->get_error_code() || $limit ) {
			if ( self::temporary( $status ) ) {
				return self::refused( $state, (int) ( $data['retry_after'] ?? 0 ), $answer->get_error_message() );
			}
		}
		return $answer;
	}
}
