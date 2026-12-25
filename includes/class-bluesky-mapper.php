<?php
/**
 * Turns Bluesky records (as read from a repo.car) into the item Flaghoist Log's archive API takes. Pure: no HTTP, no
 * database. What needs the network (the pictures, the quoted or replied-to posts) is returned as a to-do list for the
 * resolver, so the mapping can be tested on records without any request.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bluesky record → archive item.
 *
 * @phpstan-type Context array{did: string, handle: string, network_key: string, account_id: int}
 * @phpstan-type Blob array{cid: string, mime: string, size: int, role: string, alt: string}
 * @phpstan-type Mapped array{item: array<string, mixed>, text: string, blobs: array<string, Blob>, originals: array<string, string>, self_parent: string, notes: list<string>}
 */
final class Bluesky_Mapper {

	/** Bluesky's public launch was in 2023 (the private beta in 2022): a `createdAt` before this is not believable. */
	public const EARLIEST = '2022-01-01T00:00:00Z';

	/** The sortable base32 alphabet of record keys (TIDs). */
	public const TID_ALPHABET = '234567abcdefghijklmnopqrstuvwxyz';

	/** Most pictures a post has (Bluesky's own limit). */
	private const MAX_IMAGES = 4;

	/**
	 * A TID record key's timestamp.
	 *
	 * A post's key (`3kaaaaaaaaa2a`) is a TID: 13 base32-sortable characters encoding 64 bits, the top bit 0, then 53
	 * bits of microseconds since 1970, then a 10-bit clock id. The key is assigned when the record is created, so it is
	 * a second opinion on `createdAt`, which a client may set to anything.
	 *
	 * @param string $rkey Record key.
	 * @return int|null Unix seconds, or null when the key is not a TID.
	 */
	public static function tid_to_time( string $rkey ): ?int {
		if ( 1 !== preg_match( '/^[2-7a-z]{13}$/', $rkey ) ) {
			return null;
		}
		$value = 0;
		for ( $i = 0; $i < 13; $i++ ) {
			$value = ( $value << 5 ) | (int) strpos( self::TID_ALPHABET, $rkey[ $i ] );
		}
		// The top bit must be 0.
		if ( $value < 0 ) {
			return null;
		}
		return intdiv( $value >> 10, 1000000 );
	}

	/**
	 * The publication date to use: the record's own `createdAt` when it is believable, else the key's.
	 *
	 * @param string $rkey       Record key.
	 * @param string $created_at The record's createdAt.
	 * @param int    $now        Current time (a parameter so the tests are deterministic).
	 * @return array{0: string, 1: string} ISO 8601 UTC date ('' if none), and a note ('' when createdAt was used as it is).
	 */
	public static function date_for( string $rkey, string $created_at, int $now = 0 ): array {
		$now      = $now > 0 ? $now : time();
		$declared = '' !== $created_at ? Wall::normalize_date( $created_at ) : '';
		$earliest = (int) strtotime( self::EARLIEST );
		$tid      = self::tid_to_time( $rkey );

		$declared_ts = '' !== $declared ? strtotime( $declared ) : false;
		if ( false !== $declared_ts && $declared_ts >= $earliest && $declared_ts <= $now + 300 ) {
			return array( $declared, '' );
		}

		if ( null !== $tid && $tid >= $earliest && $tid <= $now + 300 ) {
			$from_key = gmdate( 'Y-m-d\TH:i:s\Z', $tid );
			return array(
				$from_key,
				sprintf(
					/* translators: 1: the date written in the record, 2: the date used instead. */
					__( 'The record says it was created %1$s, which is not believable; its key says %2$s, which was used.', 'flaghoist-log-import' ),
					'' === $created_at ? __( '(no date)', 'flaghoist-log-import' ) : $created_at,
					$from_key
				),
			);
		}

		return array( '', __( 'No believable date (neither the record’s nor its key’s).', 'flaghoist-log-import' ) );
	}

	/**
	 * The `at://` address of a record.
	 *
	 * @param string $did        The account's DID.
	 * @param string $collection Collection.
	 * @param string $rkey       Record key.
	 * @return string
	 */
	public static function at_uri( string $did, string $collection, string $rkey ): string {
		return 'at://' . $did . '/' . $collection . '/' . $rkey;
	}

	/**
	 * Whether a value is the `at://` address of a post.
	 *
	 * @param mixed $uri Value.
	 * @return bool
	 */
	private static function is_post_uri( mixed $uri ): bool {
		return is_string( $uri ) && str_starts_with( $uri, 'at://' ) && str_contains( $uri, '/app.bsky.feed.post/' );
	}

	/**
	 * Maps a post record.
	 *
	 * @param string               $rkey   Record key.
	 * @param mixed                $record Decoded app.bsky.feed.post record.
	 * @param array<string, mixed> $ctx    The account: did, handle, network_key, account_id.
	 * @return array<string, mixed> Empty when it is not a post.
	 * @phpstan-param Context $ctx
	 * @phpstan-return Mapped|array{}
	 */
	public static function map_post( string $rkey, mixed $record, array $ctx ): array {
		if ( ! is_array( $record ) || 'app.bsky.feed.post' !== ( $record['$type'] ?? '' ) ) {
			return array();
		}

		$did                      = $ctx['did'];
		$notes                    = array();
		list( $date, $date_note ) = self::date_for( $rkey, is_string( $record['createdAt'] ?? null ) ? $record['createdAt'] : '' );
		if ( '' !== $date_note ) {
			$notes[] = $date_note;
		}

		$text   = is_string( $record['text'] ?? null ) ? $record['text'] : '';
		$facets = is_array( $record['facets'] ?? null ) ? $record['facets'] : array();
		$langs  = is_array( $record['langs'] ?? null ) ? $record['langs'] : array();
		$uri    = self::at_uri( $did, 'app.bsky.feed.post', $rkey );

		$item = array(
			'network_key'     => $ctx['network_key'],
			'account_id'      => $ctx['account_id'],
			'origin'          => 'import',
			'kind'            => 'post',
			'content_html'    => Wall::bluesky_text_to_blocks( $text, $facets ),
			'published_gmt'   => $date,
			'status'          => 'publish',
			'remote_post_id'  => $uri,
			'remote_post_url' => Wall::bluesky_web_url( $uri, $ctx['handle'] ),
			'language'        => is_string( $langs[0] ?? null ) ? strtolower( $langs[0] ) : '',
			'hashtags'        => self::hashtags( $record ),
		);

		$blobs       = array();
		$originals   = array();
		$self_parent = '';

		// Reply: to your own earlier post it chains into a thread (kind post and parent), else it is a reply with the
		// original kept. Whether the parent is already in the importer's hands is the runner's call: it needs the
		// original either way when the parent turns out not to be imported (deleted, or not in this export).
		$parent = $record['reply']['parent']['uri'] ?? null;
		if ( is_string( $parent ) && '' !== $parent ) {
			if ( str_starts_with( $parent, 'at://' . $did . '/app.bsky.feed.post/' ) ) {
				$self_parent = $parent;
			}
			$item['kind']          = 'reply';
			$item['reference_url'] = Wall::bluesky_web_url( $parent );
			$originals[ $parent ]  = 'reply_parent';
		}

		// Embeds.
		$embed = is_array( $record['embed'] ?? null ) ? $record['embed'] : array();
		$type  = is_string( $embed['$type'] ?? null ) ? $embed['$type'] : '';
		$media = $embed;
		if ( 'app.bsky.embed.recordWithMedia' === $type ) {
			$media     = is_array( $embed['media'] ?? null ) ? $embed['media'] : array();
			$type      = is_string( $media['$type'] ?? null ) ? $media['$type'] : '';
			$quoted    = $embed['record']['record'] ?? ( $embed['record'] ?? array() );
			$quote_uri = is_array( $quoted ) ? ( $quoted['uri'] ?? '' ) : '';
		} else {
			$quote_uri = 'app.bsky.embed.record' === $type ? ( $embed['record']['uri'] ?? '' ) : '';
		}

		if ( self::is_post_uri( $quote_uri ) ) {
			$quote_uri = (string) $quote_uri;
			// A quote is the post's reference unless it is already a reply (then the reply parent is).
			if ( 'reply' !== $item['kind'] ) {
				$item['kind']          = 'quote';
				$item['reference_url'] = Wall::bluesky_web_url( $quote_uri );
			}
			$originals[ $quote_uri ] = 'quote';
		}

		if ( 'app.bsky.embed.images' === $type && ! empty( $media['images'] ) && is_array( $media['images'] ) ) {
			foreach ( $media['images'] as $i => $image ) {
				// A malformed entry skipped below does not use up a place.
				if ( count( $blobs ) >= self::MAX_IMAGES ) {
					break;
				}
				$blob = is_array( $image ) ? self::blob( $image['image'] ?? null ) : null;
				if ( $blob ) {
					$blobs[ 'image-' . $i ] = array_merge(
						$blob,
						array(
							'role' => 'image',
							'alt'  => is_string( $image['alt'] ?? null ) ? $image['alt'] : '',
						)
					);
				}
			}
			$listed = min( count( $media['images'] ), self::MAX_IMAGES );
			if ( count( $blobs ) < $listed ) {
				$notes[] = sprintf(
					/* translators: 1: pictures read, 2: pictures the post lists. */
					__( 'Only %1$d of the %2$d pictures this post lists could be read from the export; the others are not imported.', 'flaghoist-log-import' ),
					count( $blobs ),
					$listed
				);
			}
		} elseif ( 'app.bsky.embed.external' === $type && is_array( $media['external'] ?? null ) && is_string( $media['external']['uri'] ?? null ) && '' !== $media['external']['uri'] ) {
			$external     = $media['external'];
			$item['link'] = array(
				'url'         => $external['uri'],
				'title'       => is_string( $external['title'] ?? null ) ? $external['title'] : '',
				'description' => is_string( $external['description'] ?? null ) ? $external['description'] : '',
			);
			$thumb        = self::blob( $external['thumb'] ?? null );
			if ( $thumb ) {
				$blobs['link-thumb'] = array_merge(
					$thumb,
					array(
						'role' => 'link_thumb',
						'alt'  => '',
					)
				);
			}
		} elseif ( 'app.bsky.embed.video' === $type ) {
			$notes[] = __( 'This post had a video, which is not imported (the post itself is).', 'flaghoist-log-import' );
		}//end if

		return array(
			'item'        => $item,
			'text'        => $text,
			'blobs'       => $blobs,
			'originals'   => $originals,
			'self_parent' => $self_parent,
			'notes'       => $notes,
		);
	}

	/**
	 * Maps a repost record: a repost of someone's post, with no text of its own, the original kept as the copy.
	 *
	 * @param string               $rkey   Record key.
	 * @param mixed                $record Decoded app.bsky.feed.repost record.
	 * @param array<string, mixed> $ctx    As for map_post().
	 * @return array<string, mixed> Empty when it is not a usable repost.
	 * @phpstan-param Context $ctx
	 * @phpstan-return Mapped|array{}
	 */
	public static function map_repost( string $rkey, mixed $record, array $ctx ): array {
		if ( ! is_array( $record ) || 'app.bsky.feed.repost' !== ( $record['$type'] ?? '' ) ) {
			return array();
		}
		$subject = $record['subject']['uri'] ?? null;
		if ( ! self::is_post_uri( $subject ) ) {
			return array();
		}
		$subject = (string) $subject;

		$notes                    = array();
		list( $date, $date_note ) = self::date_for( $rkey, is_string( $record['createdAt'] ?? null ) ? $record['createdAt'] : '' );
		if ( '' !== $date_note ) {
			$notes[] = $date_note;
		}

		return array(
			'item'        => array(
				'network_key'    => $ctx['network_key'],
				'account_id'     => $ctx['account_id'],
				'origin'         => 'import',
				'kind'           => 'repost',
				'content_html'   => '',
				'published_gmt'  => $date,
				'status'         => 'publish',
				'remote_post_id' => self::at_uri( $ctx['did'], 'app.bsky.feed.repost', $rkey ),
				'reference_url'  => Wall::bluesky_web_url( $subject ),
				'language'       => '',
				'hashtags'       => array(),
			),
			'text'        => '',
			'blobs'       => array(),
			'originals'   => array( $subject => 'repost' ),
			'self_parent' => '',
			'notes'       => $notes,
		);
	}

	/**
	 * Hashtags of a post: its tag facets and its `tags` field, de-duplicated case-insensitively.
	 *
	 * @param array<mixed> $record Post record.
	 * @return list<string>
	 */
	public static function hashtags( array $record ): array {
		$tags = array();
		foreach ( is_array( $record['facets'] ?? null ) ? $record['facets'] : array() as $facet ) {
			foreach ( is_array( $facet['features'] ?? null ) ? $facet['features'] : array() as $feature ) {
				if ( is_array( $feature ) && 'app.bsky.richtext.facet#tag' === ( $feature['$type'] ?? '' ) && is_string( $feature['tag'] ?? null ) ) {
					$tags[] = trim( $feature['tag'] );
				}
			}
		}
		foreach ( is_array( $record['tags'] ?? null ) ? $record['tags'] : array() as $tag ) {
			if ( is_string( $tag ) ) {
				$tags[] = trim( $tag );
			}
		}

		$seen = array();
		$out  = array();
		foreach ( $tags as $tag ) {
			$key = mb_strtolower( $tag );
			if ( '' !== $tag && ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $tag;
			}
		}
		return $out;
	}

	/**
	 * A blob reference as { cid, mime, size }, or null when it is not one: the current form (`$type: blob`, a `ref`
	 * link) or the early one (records from before about March 2023: a text `cid` and `mimeType`).
	 *
	 * @param mixed $blob Decoded `blob` object.
	 * @return array{cid: string, mime: string, size: int}|null
	 */
	public static function blob( mixed $blob ): ?array {
		if ( ! is_array( $blob ) ) {
			return null;
		}
		if ( 'blob' === ( $blob['$type'] ?? '' ) && ( $blob['ref'] ?? null ) instanceof Cid ) {
			$cid = (string) $blob['ref'];
		} elseif ( ! isset( $blob['$type'] ) && is_string( $blob['cid'] ?? null ) && Bluesky_Resolver::valid_blob_cid( $blob['cid'] ) ) {
			$cid = $blob['cid'];
		} else {
			return null;
		}
		return array(
			'cid'  => $cid,
			'mime' => is_string( $blob['mimeType'] ?? null ) ? $blob['mimeType'] : '',
			'size' => is_int( $blob['size'] ?? null ) ? $blob['size'] : 0,
		);
	}
}
