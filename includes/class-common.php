<?php
/**
 * Helpers every source shares: notes, link cards, inserting through the timeline, copies of quoted posts, picture
 * types, text to blocks.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared helpers.
 */
final class Common {

	/**
	 * Adds a note to the report.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $ref   What it is about (a post's id or address).
	 * @param string               $text  Note.
	 * @return void
	 */
	public static function note( array &$state, string $ref, string $text ): void {
		Job::add(
			$state,
			'notes',
			array(
				'ref'  => $ref,
				'text' => $text,
			)
		);
	}

	/**
	 * Gives an item the link card of an address (kept even when no card can be built).
	 *
	 * @param array<string, mixed> $item  Item.
	 * @param string               $url   Address.
	 * @param array<string, mixed> $state State.
	 * @param string               $ref   Reference for the report.
	 * @return void
	 */
	public static function link_card( array &$item, string $url, array &$state, string $ref ): void {
		$card = Wall::link_card( $url, substr( (string) ( $item['published_gmt'] ?? '' ), 0, 10 ) );
		if ( is_wp_error( $card ) ) {
			$item['link'] = array(
				'url'         => $url,
				'title'       => '',
				'description' => '',
				'image_id'    => 0,
			);
			self::note( $state, $ref, __( 'No preview could be built for the link it shared; the link is kept.', 'flaghoist-log-import' ) );
			return;
		}
		$item['link'] = array(
			'url'         => $url,
			'title'       => $card['title'],
			'description' => $card['description'],
			'image_id'    => $card['image_id'],
		);
		if ( $card['image_id'] > 0 ) {
			$state['attachments'][] = $card['image_id'];
		}
	}

	/**
	 * Inserts an item, counting the outcome.
	 *
	 * @param array<string, mixed> $item     Item.
	 * @param array<string, mixed> $state    State.
	 * @param string               $ref      Reference for the report.
	 * @param int                  $pictures Pictures it brings.
	 * @return int Post id, 0 when not inserted.
	 */
	public static function insert( array $item, array &$state, string $ref, int $pictures ): int {
		$result = Wall::insert( $item );
		if ( is_wp_error( $result ) ) {
			if ( Wall::DUPLICATE === $result->get_error_code() ) {
				$state['stats']['duplicate'] = (int) ( $state['stats']['duplicate'] ?? 0 ) + 1;
				return 0;
			}
			$state['stats']['failed'] = (int) ( $state['stats']['failed'] ?? 0 ) + 1;
			Job::add(
				$state,
				'problems',
				array(
					'ref'  => $ref,
					'kind' => 'failed',
					'text' => $result->get_error_message(),
				)
			);
			return 0;
		}
		$kind                               = (string) ( $item['kind'] ?? 'post' );
		$state['stats']['imported']         = (int) ( $state['stats']['imported'] ?? 0 ) + 1;
		$state['stats']['pictures']         = (int) ( $state['stats']['pictures'] ?? 0 ) + $pictures;
		$state['stats']['by_kind'][ $kind ] = (int) ( $state['stats']['by_kind'][ $kind ] ?? 0 ) + 1;
		return $result;
	}

	/**
	 * A copy of another post, ready for the archive API: its pictures (`images`: url, alt) and its link card's
	 * picture copied, each once per job (cache).
	 *
	 * @param array<string, mixed> $snapshot The copy as read (author, content_html, images, link with image_url...).
	 * @param array<string, mixed> $cache    Job cache.
	 * @param array<int>           $created  Pictures made in this step.
	 * @param array<string, mixed> $state    State.
	 * @param string               $ref      Reference for the report.
	 * @return array<string, mixed>
	 */
	public static function quoted_for_api( array $snapshot, array &$cache, array &$created, array &$state, string $ref ): array {
		$fetch = static function ( string $url, string $alt ) use ( &$cache, &$created, &$state, $ref ): int {
			$key = 'url:' . $url;
			if ( ! empty( $cache['pictures'][ $key ] ) && 'attachment' === get_post_type( (int) $cache['pictures'][ $key ] ) ) {
				return (int) $cache['pictures'][ $key ];
			}
			$id = Wall::copy_picture( $url, '' !== $alt ? $alt : __( 'Picture from a quoted post', 'flaghoist-log-import' ), $alt );
			if ( is_wp_error( $id ) ) {
				self::note(
					$state,
					$ref,
					/* translators: %s: reason. */
					sprintf( __( 'A picture of the quoted post could not be imported (%s).', 'flaghoist-log-import' ), $id->get_error_message() )
				);
				return 0;
			}
			$cache['pictures'][ $key ] = $id;
			$created[]                 = $id;
			$state['attachments'][]    = $id;
			return $id;
		};

		$quoted              = $snapshot;
		$quoted['image_ids'] = array();
		foreach ( (array) ( $snapshot['images'] ?? array() ) as $image ) {
			if ( ! is_array( $image ) || empty( $image['url'] ) ) {
				continue;
			}
			$id = $fetch( (string) $image['url'], (string) ( $image['alt'] ?? '' ) );
			if ( $id ) {
				$quoted['image_ids'][] = $id;
			}
		}
		if ( ! empty( $snapshot['link']['url'] ) && is_array( $quoted['link'] ?? null ) ) {
			$quoted['link']['image_id'] = ! empty( $snapshot['link']['image_url'] ) ? $fetch( (string) $snapshot['link']['image_url'], '' ) : 0;
		}
		unset( $quoted['images'], $quoted['text'] );
		return $quoted;
	}

	/** Picture types an import keeps, with their file extension. */
	public const PICTURE_TYPES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
	);

	/**
	 * Stores picture bytes from an export as an attachment, marked as an import copy, with its alt text.
	 *
	 * @param string $bytes Picture bytes.
	 * @param string $name  File name without extension (sanitized here).
	 * @param string $title Attachment title.
	 * @param string $alt   Alt text.
	 * @return int|\WP_Error Attachment id.
	 */
	public static function store_picture( string $bytes, string $name, string $title, string $alt ) {
		$mime = self::image_mime( $bytes );
		if ( ! isset( self::PICTURE_TYPES[ $mime ] ) ) {
			return new \WP_Error( 'flaghoist_log_import_not_image', __( 'It is not a picture this site can keep.', 'flaghoist-log-import' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = wp_tempnam( 'flaghoist-log-import' );
		if ( ! $tmp || ! Files::write( $tmp, $bytes ) ) {
			return new \WP_Error( 'flaghoist_log_import_write', __( 'A temporary file could not be written.', 'flaghoist-log-import' ) );
		}
		$name = sanitize_file_name( $name );
		$id   = media_handle_sideload(
			array(
				'name'     => ( '' !== $name ? $name : md5( $bytes ) ) . '.' . self::PICTURE_TYPES[ $mime ],
				'tmp_name' => $tmp,
			),
			0,
			$title
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		Wall::mark_copied( (int) $id );
		$alt = sanitize_text_field( $alt );
		if ( '' !== $alt ) {
			update_post_meta( (int) $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
		}
		return (int) $id;
	}

	/**
	 * How many bytes a file read whole may have in this request: about a fifth of the memory still free (exports
	 * larger than that are for WP-CLI, which usually has more).
	 *
	 * @return int
	 */
	public static function read_limit(): int {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$bytes = $limit > 0 ? intdiv( max( 0, $limit - memory_get_usage() ), 5 ) : PHP_INT_MAX;
		/**
		 * Filters how many bytes a file read whole may have in this request.
		 *
		 * @param int $bytes About a fifth of the memory still free.
		 */
		return (int) apply_filters( 'flaghoist_log_import_read_limit', $bytes );
	}

	/**
	 * The image type of some bytes ('' when they are no image).
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	public static function image_mime( string $bytes ): string {
		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a non-image gives false, handled here.
		return is_array( $info ) && ! empty( $info['mime'] ) ? (string) $info['mime'] : '';
	}

	/**
	 * Block markup from a post's plain text: paragraphs at blank lines, line breaks kept, addresses made links, and the
	 * source's own patterns (mentions, hashtags) turned into markup by their callbacks. Works on plain text only.
	 *
	 * @param string                                   $text     Text.
	 * @param callable(): array<string, callable>|null $patterns Returns pattern → callback (gets the matched groups, returns HTML).
	 * @return string
	 */
	public static function text_to_blocks( string $text, ?callable $patterns = null ): string {
		$text = trim( str_replace( array( "\r\n", "\r" ), "\n", $text ) );
		if ( '' === $text ) {
			return '';
		}
		$extra = $patterns ? (array) $patterns() : array();
		$parts = array( '(https?://[^\s<>"]+)' );
		foreach ( array_keys( $extra ) as $own ) {
			$parts[] = '(?:' . $own . ')';
		}
		$regex  = '~' . implode( '|', $parts ) . '~u';
		$blocks = array();
		foreach ( (array) preg_split( '/\n{2,}/', $text ) as $paragraph ) {
			$paragraph = (string) $paragraph;
			preg_match_all( $regex, $paragraph, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
			$html = '';
			$pos  = 0;
			foreach ( $matches as $m ) {
				$start = (int) $m[0][1];
				$html .= nl2br( esc_html( substr( $paragraph, $pos, $start - $pos ) ), false );
				$pos   = $start + strlen( (string) $m[0][0] );
				if ( isset( $m[1] ) && '' !== $m[1][0] ) {
					$url      = (string) $m[1][0];
					$trailing = '';
					while ( '' !== $url && preg_match( '/[.,;:!?\'")\]}]$/', $url ) ) {
						$trailing = substr( $url, -1 ) . $trailing;
						$url      = substr( $url, 0, -1 );
					}
					$html .= '<a href="' . esc_url( $url ) . '" rel="nofollow ugc">' . esc_html( $url ) . '</a>' . esc_html( $trailing );
					continue;
				}
				foreach ( $extra as $own => $callback ) {
					if ( preg_match( '~^(?:' . $own . ')$~u', (string) $m[0][0], $groups ) ) {
						$html .= (string) $callback( $groups );
						break;
					}
				}
			}//end foreach
			$html    .= nl2br( esc_html( substr( $paragraph, $pos ) ), false );
			$blocks[] = '<!-- wp:paragraph --><p>' . $html . '</p><!-- /wp:paragraph -->';
		}//end foreach
		return implode( "\n\n", $blocks );
	}
}
