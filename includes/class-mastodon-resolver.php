<?php
/**
 * Looks up the posts a Mastodon archive only gives the address of: what a boost shared, what a reply answered, what a
 * quote quoted. Public, read-only GETs through Http (wp_safe_remote_get), never a credential.
 *
 * A Mastodon-shaped address (`/users/{name}/statuses/{id}` or `/@{name}/{id}`) is asked of its server's public API
 * first (`/api/v1/statuses/{id}`: one request gives the text, the author's name and the link card); any other address,
 * or a server that refuses its API, is read as ActivityPub (`Accept: application/activity+json`) plus its author's
 * actor document. Measured on archives (October 2026): both ways answer without logging in on the big servers; some
 * small servers are gone.
 *
 * Three kinds of answer: a copy; false when the post is gone, not public or not a post (for good); an error when it
 * cannot be told now. A server that does not answer (no answer, or a 5xx) is remembered for the job (`$down`) and not
 * asked again; "slow down" (429) is never remembered: the job pauses and asks again later.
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
 * Fediverse originals.
 */
final class Mastodon_Resolver {

	/** The ActivityPub Accept header. */
	public const ACCEPT = 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"';

	/** Error code: the server is down for this job (data: host). */
	public const DOWN = 'flaghoist_log_import_down';

	/** Error code: the server asked us to slow down (data: retry_after). */
	public const RATE_LIMITED = 'flaghoist_log_import_rate_limited';

	/** Seconds waited before asking a server that did not answer again (WP-CLI only: $tries > 1). */
	private const RETRY_WAIT = 2;

	/**
	 * The server and status id of a Mastodon-shaped post address.
	 *
	 * @param string $url Address.
	 * @return array{base: string, id: string}|null
	 */
	public static function mastodon_parts( string $url ): ?array {
		if ( 1 === preg_match( '#^(https?://[^/]+)/(?:users/[^/]+/statuses|@[^/]+)/(\d+)/?$#i', $url, $m ) ) {
			return array(
				'base' => $m[1],
				'id'   => $m[2],
			);
		}
		return null;
	}

	/**
	 * The copy of an original post (the shape of Log's quoted_from_* parsers: url, author_name, author_handle,
	 * author_url, published_gmt, text, content_html, images[{url,alt}], link).
	 *
	 * @param string       $uri    The original's address (ActivityPub id or web address).
	 * @param array<mixed> $actors Actor documents already read, by id; null for one that cannot be read (a job keeps them).
	 * @param array<mixed> $down   Servers that did not answer in this job: host => reason (a job keeps them).
	 * @param int          $tries  Attempts for a server that does not answer: 1 on the web, more on the command line.
	 * @return array<string, mixed>|false|WP_Error The copy; false when the post is gone, private or not a post; an
	 *                                             error with code RATE_LIMITED (pause, data retry_after) or DOWN.
	 */
	public static function original( string $uri, array &$actors, array &$down, int $tries = 1 ) {
		$parts = self::mastodon_parts( $uri );
		if ( $parts ) {
			$status = self::ask( $parts['base'] . '/api/v1/statuses/' . $parts['id'], array(), $down, $tries );
			if ( ! is_wp_error( $status ) ) {
				$copy = Wall::quoted_from_mastodon_status( $status );
				if ( ! empty( $copy['url'] ) && '' !== (string) ( $copy['author_handle'] ?? '' ) ) {
					return $copy;
				}
			} elseif ( in_array( $status->get_error_code(), array( self::RATE_LIMITED, self::DOWN ), true ) ) {
				return $status;
			} elseif ( 'flaghoist_log_import_gone' === $status->get_error_code() ) {
				// The API says it does not exist: deleted.
				return false;
			}
			// Otherwise refused (a server that hides its API): ActivityPub may still answer.
		}

		$note = self::ask( $uri, array( 'Accept' => self::ACCEPT ), $down, $tries );
		if ( is_wp_error( $note ) ) {
			// Anything but "slow down" or "no answer" is the server saying no: gone, not public, or not a post.
			return in_array( $note->get_error_code(), array( self::RATE_LIMITED, self::DOWN ), true ) ? $note : false;
		}
		if ( 'Create' === ( $note['type'] ?? '' ) && isset( $note['object'] ) && is_array( $note['object'] ) ) {
			$note = $note['object'];
		}
		if ( 'Tombstone' === ( $note['type'] ?? '' ) ) {
			return false;
		}
		$by = is_string( $note['attributedTo'] ?? null ) ? $note['attributedTo'] : '';
		if ( '' !== $by && ! array_key_exists( $by, $actors ) ) {
			$read = self::ask( $by, array( 'Accept' => self::ACCEPT ), $down, $tries );
			if ( is_wp_error( $read ) && self::RATE_LIMITED === $read->get_error_code() ) {
				// Never remembered: the copy is made again, with its author, once the server lets us.
				return $read;
			}
			if ( ! is_wp_error( $read ) ) {
				$actors[ $by ] = array_intersect_key( $read, array_flip( array( 'id', 'preferredUsername', 'name', 'url' ) ) );
			} elseif ( self::DOWN !== $read->get_error_code() ) {
				// The server said no: the author cannot be read, for good.
				$actors[ $by ] = null;
			}
		}
		$actor = '' !== $by && is_array( $actors[ $by ] ?? null ) ? self::string_keys( $actors[ $by ] ) : null;
		$copy  = Wall::quoted_from_activitypub_note( $note, $actor );
		return $copy ? $copy : false;
	}

	/**
	 * An array with its string keys only.
	 *
	 * @param array<mixed> $data Array.
	 * @return array<string, mixed>
	 */
	private static function string_keys( array $data ): array {
		return array_filter( $data, 'is_string', ARRAY_FILTER_USE_KEY );
	}

	/**
	 * GETs JSON from a server that is not known to be down; a server that does not answer is remembered as down.
	 *
	 * @param string                $url     Address.
	 * @param array<string, string> $headers Request headers.
	 * @param array<mixed>          $down    Servers down in this job: host => reason.
	 * @param int                   $tries   Attempts.
	 * @return array<mixed>|WP_Error
	 */
	private static function ask( string $url, array $headers, array &$down, int $tries ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( isset( $down[ $host ] ) ) {
			return new WP_Error( self::DOWN, (string) $down[ $host ], array( 'host' => $host ) );
		}
		$answer = Http::get_json( $url, $headers );
		$asked  = 1;
		while ( $asked < $tries && self::no_answer( $answer ) ) {
			sleep( self::RETRY_WAIT );
			$answer = Http::get_json( $url, $headers );
			++$asked;
		}
		if ( is_wp_error( $answer ) && self::no_answer( $answer ) ) {
			$down[ $host ] = $answer->get_error_message();
			return new WP_Error( self::DOWN, $answer->get_error_message(), array( 'host' => $host ) );
		}
		return $answer;
	}

	/**
	 * Whether an answer means the server did not answer (not reached, or a server error), rather than that it said no.
	 *
	 * @param array<mixed>|WP_Error $answer Answer.
	 * @return bool
	 */
	private static function no_answer( $answer ): bool {
		if ( ! is_wp_error( $answer ) || 'flaghoist_log_import_http' !== $answer->get_error_code() ) {
			return false;
		}
		$data = $answer->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
			// It answered, with something that is not the data expected.
			return false;
		}
		$status = (int) $data['status'];
		return 0 === $status || $status >= 500;
	}
}
