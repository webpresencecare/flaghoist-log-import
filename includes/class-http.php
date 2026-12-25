<?php
/**
 * Every request the importer makes: safe requests only (export files point at any host), GET only, a size cap, the
 * importer's own user agent, errors turned into readable messages. A 429 becomes an error carrying how long to wait.
 * No account's connection details are ever used.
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
 * Safe GET requests.
 */
final class Http {

	/** Largest answer read, in bytes (20 MB). */
	public const MAX_BYTES = 20971520;

	/**
	 * The importer's user agent: its name and version, never the site's address.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'Flaghoist Log Import/' . FLAGHOIST_LOG_IMPORT_VERSION;
	}

	/**
	 * A safe GET.
	 *
	 * @param string                $url       Address.
	 * @param int                   $max_bytes Largest answer.
	 * @param array<string, string> $headers   Extra headers.
	 * @param int                   $timeout   Seconds to wait for an answer (shorter on the web, where a step has a budget).
	 * @return array{code: int, body: string, headers: mixed}|WP_Error Errors: flaghoist_log_import_http (data: status),
	 *                                                                  _rate_limited (data: retry_after), _gone, _too_big.
	 */
	public static function get( string $url, int $max_bytes = self::MAX_BYTES, array $headers = array(), int $timeout = 30 ) {
		$args = array(
			'timeout'             => max( 1, $timeout ),
			'redirection'         => 3,
			'limit_response_size' => $max_bytes,
			'user-agent'          => self::user_agent(),
		);
		if ( $headers ) {
			$args['headers'] = $headers;
		}
		$response = wp_safe_remote_get( $url, $args );
		$host     = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( is_wp_error( $response ) ) {
			/* translators: 1: host name, 2: technical error. */
			return new WP_Error( 'flaghoist_log_import_http', sprintf( __( 'Could not reach %1$s: %2$s', 'flaghoist-log-import' ), $host, $response->get_error_message() ), array( 'status' => 0 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $code ) {
			$retry = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			if ( $retry < 1 ) {
				$reset = (int) wp_remote_retrieve_header( $response, 'ratelimit-reset' );
				$retry = $reset > time() ? $reset - time() : 60;
			}
			/* translators: %s: host name. */
			return new WP_Error( 'flaghoist_log_import_rate_limited', sprintf( __( '%s asked us to slow down.', 'flaghoist-log-import' ), $host ), array( 'retry_after' => max( 1, min( 3600, $retry ) ) ) );
		}
		if ( 404 === $code || 410 === $code ) {
			/* translators: %s: host name. */
			return new WP_Error( 'flaghoist_log_import_gone', sprintf( __( '%s does not have it (any more).', 'flaghoist-log-import' ), $host ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			/* translators: 1: host name, 2: HTTP status code. */
			return new WP_Error( 'flaghoist_log_import_http', sprintf( __( '%1$s answered with an error (HTTP %2$d).', 'flaghoist-log-import' ), $host, $code ), array( 'status' => $code ) );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		$size = (int) wp_remote_retrieve_header( $response, 'content-length' );
		if ( strlen( $body ) >= $max_bytes || $size > $max_bytes ) {
			/* translators: %s: host name. */
			return new WP_Error( 'flaghoist_log_import_too_big', sprintf( __( 'What %s sent is larger than the limit.', 'flaghoist-log-import' ), $host ) );
		}
		return array(
			'code'    => $code,
			'body'    => $body,
			'headers' => $response['headers'],
		);
	}

	/**
	 * A safe GET that does not follow a redirect (for short links whose target is the answer's Location).
	 *
	 * @param string $url       Address.
	 * @param int    $max_bytes Largest answer.
	 * @return array<string, mixed>|WP_Error WordPress's raw answer (read it with wp_remote_retrieve_*()).
	 */
	public static function get_unfollowed( string $url, int $max_bytes = self::MAX_BYTES ) {
		return wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 30,
				'redirection'         => 0,
				'limit_response_size' => $max_bytes,
				'user-agent'          => self::user_agent(),
			)
		);
	}

	/**
	 * A safe GET answered with JSON.
	 *
	 * @param string                $url     Address.
	 * @param array<string, string> $headers Extra headers.
	 * @return array<mixed>|WP_Error
	 */
	public static function get_json( string $url, array $headers = array() ) {
		$answer = self::get( $url, 4194304, $headers );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$data = json_decode( $answer['body'], true );
		if ( ! is_array( $data ) ) {
			/* translators: %s: host name. */
			return new WP_Error( 'flaghoist_log_import_http', sprintf( __( '%s did not answer with the data expected here.', 'flaghoist-log-import' ), (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		}
		return $data;
	}
}
