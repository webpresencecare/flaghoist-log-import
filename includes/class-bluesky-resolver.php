<?php
/**
 * What a Bluesky import needs from the network, from public Bluesky services only: the account's identity document
 * (its handle and the server that holds its data, its PDS), the pictures (blobs) a post points to, and the posts that
 * quotes, replies and reposts refer to. Every request goes through Http (safe GET only); no account's connection
 * details are used.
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
 * Bluesky network lookups for the importer.
 */
final class Bluesky_Resolver {

	/** The PLC directory (did:plc documents). */
	public const DIRECTORY = 'https://plc.directory/';

	/** Bluesky's public AppView. */
	public const API = 'https://public.api.bsky.app';

	/**
	 * Attachment meta holding the blob CID a picture was made from, so a later job reuses it. The picture is also marked
	 * as an import copy (Wall::mark_copied()), which is what Flaghoist Log's cleanup looks at.
	 */
	public const BLOB_META = '_flaghoist_log_import_blob';

	/** Addresses per getPosts request (the AppView's limit). */
	public const BATCH = 25;

	/** The self-label of an author who asked apps not to show their account to logged-out visitors. */
	public const NO_UNAUTHENTICATED = '!no-unauthenticated';

	/**
	 * Whether an error may go away by itself (a time-out, a server error, a rate limit), so asking again later makes
	 * sense. Anything else (a 4xx, "gone", an answer that is not what was expected) is permanent.
	 *
	 * @param WP_Error $error Error from Http.
	 * @return bool
	 */
	public static function is_temporary( WP_Error $error ): bool {
		$code = $error->get_error_code();
		if ( 'flaghoist_log_import_rate_limited' === $code ) {
			return true;
		}
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : -1;
		return 'flaghoist_log_import_http' === $code && ( 0 === $status || $status >= 500 );
	}

	/**
	 * An account's identity document (did:plc from the PLC directory, did:web from its own domain).
	 *
	 * @param string $did did:plc:... or did:web:...
	 * @return array<mixed>|WP_Error
	 */
	public static function did_document( string $did ): array|WP_Error {
		if ( 1 === preg_match( '/^did:plc:[a-z2-7]{24}$/', $did ) ) {
			return Http::get_json( self::DIRECTORY . $did );
		}
		if ( 1 === preg_match( '/^did:web:([a-z0-9.-]+)$/i', $did, $m ) ) {
			return Http::get_json( 'https://' . $m[1] . '/.well-known/did.json' );
		}
		return new WP_Error( 'flaghoist_log_import_did', __( 'That is not an account identifier (DID) this importer understands.', 'flaghoist-log-import' ) );
	}

	/**
	 * The data server (PDS) an identity document names.
	 *
	 * @param array<mixed> $doc Identity document.
	 * @return string Base address, '' when none.
	 */
	public static function pds_from( array $doc ): string {
		foreach ( is_array( $doc['service'] ?? null ) ? $doc['service'] : array() as $service ) {
			if ( is_array( $service ) && '#atproto_pds' === ( $service['id'] ?? '' ) && is_string( $service['serviceEndpoint'] ?? null ) ) {
				$endpoint = Wall::normalize_url( $service['serviceEndpoint'] );
				if ( '' !== $endpoint ) {
					return untrailingslashit( $endpoint );
				}
			}
		}
		return '';
	}

	/**
	 * The handle an identity document names (`alsoKnownAs: at://handle`), lowercase.
	 *
	 * @param array<mixed> $doc Identity document.
	 * @return string '' when none.
	 */
	public static function handle_from( array $doc ): string {
		foreach ( is_array( $doc['alsoKnownAs'] ?? null ) ? $doc['alsoKnownAs'] : array() as $aka ) {
			if ( is_string( $aka ) && str_starts_with( $aka, 'at://' ) && strlen( $aka ) > 5 ) {
				return strtolower( substr( $aka, 5 ) );
			}
		}
		return '';
	}

	/**
	 * Whether a text is a blob CID this importer can check (raw codec, SHA-256: `bafkrei...`).
	 *
	 * @param string $cid Text CID.
	 * @return bool
	 */
	public static function valid_blob_cid( string $cid ): bool {
		return 1 === preg_match( '/^bafkrei[a-z2-7]{52}$/', $cid );
	}

	/**
	 * Downloads a blob (a picture) from the account's PDS and checks it is exactly the file its CID names and a real
	 * picture.
	 *
	 * @param string $pds PDS base address.
	 * @param string $did The account's DID.
	 * @param string $cid The blob's CID.
	 * @return array{bytes: string, mime: string}|WP_Error
	 */
	public static function fetch_blob( string $pds, string $did, string $cid ): array|WP_Error {
		if ( ! self::valid_blob_cid( $cid ) ) {
			return new WP_Error( 'flaghoist_log_import_cid', __( 'That picture’s identifier is not one this importer understands.', 'flaghoist-log-import' ) );
		}

		$answer = Http::get( $pds . '/xrpc/com.atproto.sync.getBlob?did=' . rawurlencode( $did ) . '&cid=' . rawurlencode( $cid ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		if ( ! hash_equals( $cid, (string) Cid::of_raw( $answer['body'] ) ) ) {
			return new WP_Error( 'flaghoist_log_import_corrupt', __( 'The picture that was downloaded is not the one it should be (its fingerprint does not match), so it was refused.', 'flaghoist-log-import' ) );
		}

		$mime = Common::image_mime( $answer['body'] );
		if ( ! isset( Common::PICTURE_TYPES[ $mime ] ) ) {
			return new WP_Error( 'flaghoist_log_import_not_image', __( 'What was downloaded is not a picture this site can keep.', 'flaghoist-log-import' ) );
		}

		return array(
			'bytes' => $answer['body'],
			'mime'  => $mime,
		);
	}

	/**
	 * The Media Library picture that is already a copy of a blob, if any.
	 *
	 * @param string $cid Blob CID.
	 * @return int Attachment id, 0 for none.
	 */
	public static function existing_image( string $cid ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::BLOB_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a handful of imported pictures per run; meta keys are indexed.
				'meta_value'     => $cid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
			)
		);
		return isset( $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * Puts a downloaded picture in the Media Library (Common::store_picture(): marked as an import copy, with its alt
	 * text as the author wrote it), with the blob's CID so a later job reuses it. Call existing_image() first.
	 *
	 * @param string $bytes File content (checked by fetch_blob()).
	 * @param string $cid   Blob CID.
	 * @param string $title Attachment title.
	 * @param string $alt   Alt text, '' for none.
	 * @return int|WP_Error Attachment id.
	 */
	public static function store_image( string $bytes, string $cid, string $title, string $alt ): int|WP_Error {
		$id = Common::store_picture( $bytes, 'bluesky-' . substr( $cid, -12 ), $title, $alt );
		if ( ! is_wp_error( $id ) ) {
			update_post_meta( $id, self::BLOB_META, $cid );
		}
		return $id;
	}

	/**
	 * Looks posts up on Bluesky's public API (the originals that quotes, replies and reposts refer to), 25 per request.
	 * A post that is deleted, blocked or from a private account is simply not in the answer. When the service refuses a
	 * whole request (one address it does not accept), each address of it is asked for alone.
	 *
	 * @param string[] $uris at:// post addresses.
	 * @return array<string, array<string, mixed>|false>|WP_Error Address → copy (Wall::bluesky_quoted_from_post()), or false
	 *                                                            for a post that is gone. An error only when it may
	 *                                                            go away (is_temporary()): ask again later.
	 */
	public static function fetch_originals( array $uris ): array|WP_Error {
		$result = array();
		foreach ( array_chunk( array_values( array_unique( $uris ) ), self::BATCH ) as $batch ) {
			$found = self::get_posts( $batch );
			if ( is_wp_error( $found ) && ! self::is_temporary( $found ) && count( $batch ) > 1 ) {
				$found = array();
				foreach ( $batch as $uri ) {
					$one = self::get_posts( array( $uri ) );
					if ( is_wp_error( $one ) && self::is_temporary( $one ) ) {
						return $one;
					}
					$found += is_wp_error( $one ) ? array( $uri => false ) : $one;
				}
			}
			if ( is_wp_error( $found ) ) {
				if ( self::is_temporary( $found ) ) {
					return $found;
				}
				$found = array_fill_keys( $batch, false );
			}
			$result += $found;
		}
		return $result;
	}

	/**
	 * One getPosts request.
	 *
	 * @param string[] $batch Up to 25 at:// addresses.
	 * @return array<string, array<string, mixed>|false>|WP_Error
	 */
	private static function get_posts( array $batch ): array|WP_Error {
		$query = implode( '&', array_map( static fn( string $uri ): string => 'uris=' . rawurlencode( $uri ), $batch ) );
		$data  = Http::get_json( self::API . '/xrpc/app.bsky.feed.getPosts?' . $query );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$result = array_fill_keys( $batch, false );
		foreach ( is_array( $data['posts'] ?? null ) ? $data['posts'] : array() as $post ) {
			$uri = is_array( $post ) && is_string( $post['uri'] ?? null ) ? $post['uri'] : '';
			if ( '' === $uri || ! array_key_exists( $uri, $result ) ) {
				continue;
			}
			if ( self::withheld( $post ) ) {
				// Only the address, without the handle, marked as not available; `withheld` is for the runner's note.
				$result[ $uri ] = array(
					'url'         => Wall::bluesky_web_url( $uri ),
					'unavailable' => true,
					'withheld'    => true,
				);
				continue;
			}
			$snapshot       = Wall::bluesky_quoted_from_post( $post );
			$result[ $uri ] = $snapshot ? $snapshot : false;
		}
		return $result;
	}

	/**
	 * Whether a post's author asked apps not to show their account to logged-out visitors (the `!no-unauthenticated`
	 * self-label on the author or the post, not negated).
	 *
	 * @param array<mixed> $post Post view.
	 * @return bool
	 */
	public static function withheld( array $post ): bool {
		$labels = array_merge(
			is_array( $post['author']['labels'] ?? null ) ? $post['author']['labels'] : array(),
			is_array( $post['labels'] ?? null ) ? $post['labels'] : array()
		);
		foreach ( $labels as $label ) {
			if ( is_array( $label ) && self::NO_UNAUTHENTICATED === ( $label['val'] ?? '' ) && empty( $label['neg'] ) ) {
				return true;
			}
		}
		return false;
	}
}
