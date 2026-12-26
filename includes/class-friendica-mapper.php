<?php
/**
 * Reads a Friendica account backup (Settings, "Export personal data"): newline-delimited JSON in Friendica's OWN
 * format, not ActivityPub. Line 1 is the account (with `baseurl`, and a `user` part that holds the password hash and
 * e-mail: that line is never decoded here, only `baseurl` and `version` are read from it as text); every other line is
 * `{"item":[...]}`, a chunk of the account's whole stream (other people's posts too), so the file is read line by line,
 * never whole.
 *
 * Measured on a large backup (Friendica 2026.01): `gravity` 0 = a post, 6 = a
 * comment, 3 = an activity (like, or `verb` Announce = a boost); `origin` 1 = written on this server by the account;
 * `rendered-html` is Friendica's own HTML of the BBCode `body` (shortened link texts, hashtags linked to the server's
 * search); the link card is only in the body's `[attachment]`; `private` 0 public, 1 private, 2 unlisted; the posts a
 * boost or a reply refers to are items of the same file (`thr-parent` = their `uri`).
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use WP_Error;
use WP_HTML_Tag_Processor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Friendica backup reader and mapper.
 *
 * @phpstan-type Read array{baseurl: string, version: string, own: list<array<string, mixed>>, parents: array<string, array<string, mixed>>, likes: int, deleted: list<string>, items: int}
 */
final class Friendica_Mapper {

	/** The Announce verb (a boost). */
	public const ANNOUNCE = 'https://www.w3.org/ns/activitystreams#Announce';

	/** Audience note of a private item sent to chosen people or circles (stored on the entry). */
	public const AUDIENCE_SELECTED = 'Selected people or circles';

	/** Audience note of any other private item (stored on the entry). */
	public const AUDIENCE_PRIVATE = 'Private';

	/** The item columns kept (the rest of each item is dropped as soon as it is read). */
	private const KEEP = array( 'uri', 'plink', 'created', 'gravity', 'verb', 'thr-parent', 'parent-uri', 'body', 'rendered-html', 'language', 'title', 'content-warning', 'quote-uri', 'private', 'allow_cid', 'allow_gid', 'deny_cid', 'deny_gid', 'deleted', 'author-link', 'author-name', 'network', 'post-type' );

	/**
	 * The server address and version from the first line, read as text (the line also holds the password hash: it is
	 * never decoded).
	 *
	 * @param string $line First line of the file.
	 * @return array{baseurl: string, version: string}|null
	 */
	public static function header( string $line ): ?array {
		if ( 1 !== preg_match( '/"baseurl"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $line, $m ) ) {
			return null;
		}
		$baseurl = json_decode( '"' . $m[1] . '"' );
		if ( ! is_string( $baseurl ) || 1 !== preg_match( '#^https?://[^/\s]+#i', $baseurl ) ) {
			return null;
		}
		$version = 1 === preg_match( '/"version"\s*:\s*"([^"]*)"/', $line, $v ) ? $v[1] : '';
		return array(
			'baseurl' => untrailingslashit( $baseurl ),
			'version' => $version,
		);
	}

	/**
	 * Reads the file: the account's own items (likes and deleted ones counted, not kept) and the items they refer to.
	 *
	 * @param string $path    The backup file.
	 * @param string $profile The account's profile address (`{baseurl}/profile/{nickname}`).
	 * @return Read|WP_Error
	 */
	public static function read( string $path, string $profile ) {
		$handle = is_file( $path ) && is_readable( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming the person's own (large) file line by line.
		if ( ! $handle ) {
			return new WP_Error( 'flaghoist_log_import_file', __( 'That file could not be read.', 'flaghoist-log-import' ) );
		}
		$header = self::header( (string) fgets( $handle ) );
		if ( ! $header ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same.
			return new WP_Error( 'flaghoist_log_import_not_friendica', __( 'That does not look like a Friendica account backup (its first line names no server).', 'flaghoist-log-import' ) );
		}

		$out   = array(
			'baseurl' => $header['baseurl'],
			'version' => $header['version'],
			'own'     => array(),
			'parents' => array(),
			'likes'   => 0,
			'deleted' => array(),
			'items'   => 0,
		);
		$keep  = array_flip( self::KEEP );
		$wants = array();
		$pos   = (int) ftell( $handle );
		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the usual line loop.
			foreach ( self::chunk( $line ) as $item ) {
				++$out['items'];
				if ( ! is_array( $item ) || ( $item['author-link'] ?? null ) !== $profile || empty( $item['origin'] ) ) {
					continue;
				}
				if ( false !== stripos( (string) ( $item['verb'] ?? '' ), 'like' ) ) {
					++$out['likes'];
					continue;
				}
				$item = self::string_keys( array_intersect_key( $item, $keep ) );
				if ( ! empty( $item['deleted'] ) ) {
					$out['deleted'][] = (string) ( $item['uri'] ?? '' );
					continue;
				}
				$out['own'][] = $item;
				foreach ( array( 'thr-parent', 'quote-uri' ) as $field ) {
					if ( ! empty( $item[ $field ] ) && is_string( $item[ $field ] ) && ( $item['uri'] ?? '' ) !== $item[ $field ] ) {
						$wants[ $item[ $field ] ] = true;
					}
				}
			}//end foreach
		}//end while
		// Second pass: only the items the account's own ones refer to (boosted, answered, quoted). Of one its author
		// deleted, or that is not public, only who wrote it is kept: its words are never copied (withheld()).
		if ( $wants ) {
			fseek( $handle, $pos );
			$withheld_keep = array_flip( array( 'uri', 'author-link', 'deleted', 'private' ) );
			while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- same.
				foreach ( self::chunk( $line ) as $item ) {
					if ( is_array( $item ) && is_string( $item['uri'] ?? null ) && isset( $wants[ $item['uri'] ] ) ) {
						$parent                         = self::string_keys( array_intersect_key( $item, $keep ) );
						$out['parents'][ $item['uri'] ] = self::withheld( $parent ) ? array_intersect_key( $parent, $withheld_keep ) : $parent;
					}
				}
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same.
		if ( 0 === $out['items'] ) {
			return new WP_Error( 'flaghoist_log_import_not_friendica', __( 'No posts were found in that file: it does not look like a Friendica account backup.', 'flaghoist-log-import' ) );
		}
		return $out;
	}

	/**
	 * Whether an item the account referred to must not be copied: its author deleted it, or it is not public.
	 *
	 * @param array<string, mixed> $item Item.
	 * @return bool
	 */
	public static function withheld( array $item ): bool {
		return ! empty( $item['deleted'] ) || 1 === (int) ( $item['private'] ?? 0 );
	}

	/**
	 * The items of one line of the file (none for a line that is not an item chunk).
	 *
	 * @param string $line Line.
	 * @return array<mixed>
	 */
	private static function chunk( string $line ): array {
		$chunk = json_decode( $line, true );
		return is_array( $chunk ) && isset( $chunk['item'] ) && is_array( $chunk['item'] ) ? $chunk['item'] : array();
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
	 * Friendica's rendered HTML as the timeline's blocks, read and changed with the HTML API: a shortened link text
	 * ("example.org/2026/…") becomes the full address, a hashtag linked to the server's search becomes plain "#tag" (the
	 * timeline links hashtags to its own archive), then Log's own converter.
	 *
	 * @param string $html Rendered HTML.
	 * @return string Block markup.
	 */
	public static function html_to_blocks( string $html ): string {
		// First pass: decide what each link becomes (a hashtag, the full address shown, or unchanged).
		$plan      = array();
		$processor = new WP_HTML_Tag_Processor( $html );
		$prev_text = '';
		$current   = null;
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#text' === $type ) {
				$text = $processor->get_modifiable_text();
				if ( null !== $current ) {
					$current['texts'][] = $text;
				}
				$prev_text = $text;
				continue;
			}
			if ( '#tag' !== $type ) {
				$prev_text = '';
				continue;
			}
			$tag = (string) $processor->get_tag();
			if ( 'A' === $tag && ! $processor->is_tag_closer() ) {
				if ( null !== $current ) {
					// A link opened inside another one: the outer one is left as it is.
					$plan[] = 'keep';
				}
				$href    = $processor->get_attribute( 'href' );
				$current = array(
					'href'    => is_string( $href ) ? $href : '',
					'after'   => str_ends_with( $prev_text, '#' ),
					'texts'   => array(),
					'element' => false,
				);
			} elseif ( 'A' === $tag && null !== $current ) {
				$plan[]  = self::link_plan( $current['href'], $current['after'], $current['texts'], $current['element'] );
				$current = null;
			} elseif ( null !== $current ) {
				$current['element'] = true;
			}
			$prev_text = '';
		}//end while
		if ( null !== $current ) {
			// A link left open: unchanged.
			$plan[] = 'keep';
		}

		// Second pass: apply the plan.
		$processor = new WP_HTML_Tag_Processor( $html );
		$index     = 0;
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$action = $plan[ $index ] ?? 'keep';
			++$index;
			if ( 'hashtag' === $action ) {
				$processor->add_class( 'hashtag' );
			} elseif ( 'expand' === $action ) {
				$href = (string) $processor->get_attribute( 'href' );
				if ( $processor->next_token() && '#text' === $processor->get_token_type() ) {
					$processor->set_modifiable_text( $href );
				}
			}
		}
		return Wall::html_to_blocks( $processor->get_updated_html() );
	}

	/**
	 * What one link of Friendica's HTML becomes.
	 *
	 * @param string   $href    Its address.
	 * @param bool     $after   Whether "#" comes right before it.
	 * @param string[] $texts   Its text nodes.
	 * @param bool     $element Whether it holds an element.
	 * @return string hashtag (a link to the server's tag search after "#"), expand (its text is the address
	 *                shortened), or keep.
	 */
	private static function link_plan( string $href, bool $after, array $texts, bool $element ): string {
		$query = (string) wp_parse_url( $href, PHP_URL_QUERY );
		parse_str( $query, $args );
		if ( $after && isset( $args['tag'] ) ) {
			return 'hashtag';
		}
		if ( $element || count( $texts ) > 1 || 1 !== preg_match( '#^https?://#i', $href ) ) {
			return 'keep';
		}
		$bare  = (string) preg_replace( '#^https?://(www\.)?#i', '', $href );
		$shown = (string) preg_replace( '#^(https?://)?(www\.)?#i', '', trim( $texts[0] ?? '' ) );
		// Shortened at the end ("example.org/2026/…") or in the middle ("example.org/…/page/"): the shown parts must start and
		// end the address.
		$parts = preg_split( '/…|\.\.\./u', $shown, 2 );
		$parts = is_array( $parts ) ? $parts : array( $shown );
		$head  = rtrim( $parts[0] );
		$tail  = isset( $parts[1] ) ? ltrim( $parts[1] ) : null;
		$cut   = null !== $tail && '' !== $head && str_starts_with( $bare, $head ) && ( '' === $tail || ( strlen( $tail ) < strlen( $bare ) && str_ends_with( $bare, $tail ) ) );
		$same  = '' !== $shown && in_array( $shown, array( $bare, rtrim( $bare, '/' ) ), true );
		return $cut || $same ? 'expand' : 'keep';
	}

	/**
	 * BBCode body as HTML, for an item Friendica left without `rendered-html`: links, hashtags, bold and italic kept,
	 * pictures removed (they are taken apart), the link card removed (it is a card), other tags dropped. The BBCode is
	 * read as text, token by token; every piece of output is escaped.
	 *
	 * @param string $body BBCode.
	 * @return string HTML.
	 */
	public static function bbcode_to_html( string $body ): string {
		$text   = (string) preg_replace( '~\[attachment[^\]]*\].*?\[/attachment\]~is', '', $body );
		$text   = trim( (string) preg_replace( '~\[img(=[^\]]*)?\].*?\[/img\]~is', '', $text ) );
		$tokens = preg_split( '~(\[/?[a-z]+(?:=[^\]]*)?\])~i', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$html   = '';
		// Open tags: b, i, a (a link), tag (a hashtag link: its text only), url (a bare [url]address[/url]).
		$open = array();
		$prev = '';
		foreach ( is_array( $tokens ) ? $tokens : array() as $token ) {
			if ( 1 !== preg_match( '~^\[(/?)([a-z]+)(?:=([^\]]*))?\]$~i', $token, $m ) ) {
				$top = $open ? $open[ count( $open ) - 1 ] : '';
				if ( 'url' === $top ) {
					$href  = esc_url( $token );
					$html .= '' === $href ? esc_html( $token ) : '<a href="' . $href . '">' . esc_html( $token ) . '</a>';
				} else {
					$html .= nl2br( esc_html( $token ), false );
				}
				$prev = $token;
				continue;
			}
			$closing = '/' === $m[1];
			$name    = strtolower( $m[2] );
			$value   = $m[3] ?? '';
			$prev_is = $prev;
			$prev    = '';
			if ( ! $closing ) {
				if ( 'b' === $name || 'i' === $name ) {
					$html  .= 'b' === $name ? '<strong>' : '<em>';
					$open[] = $name;
				} elseif ( 'url' === $name && '' !== $value ) {
					if ( str_ends_with( $prev_is, '#' ) ) {
						$open[] = 'tag';
						continue;
					}
					$href   = esc_url( $value );
					$html  .= '' === $href ? '' : '<a href="' . $href . '">';
					$open[] = '' === $href ? 'tag' : 'a';
				} elseif ( 'url' === $name ) {
					$open[] = 'url';
				}
				continue;
			}
			$want = match ( $name ) {
				'b', 'i' => $name,
				'url'    => array( 'a', 'tag', 'url' ),
				default  => '',
			};
			$top = $open ? $open[ count( $open ) - 1 ] : '';
			if ( '' === $top || ( is_array( $want ) ? ! in_array( $top, $want, true ) : $top !== $want ) ) {
				// A closing tag that closes nothing open: dropped.
				continue;
			}
			array_pop( $open );
			$html .= self::close_tag( $top );
		}//end foreach
		while ( $open ) {
			$html .= self::close_tag( (string) array_pop( $open ) );
		}
		return $html;
	}

	/**
	 * The HTML that closes a BBCode element opened by bbcode_to_html().
	 *
	 * @param string $open b, i, a, tag or url.
	 * @return string
	 */
	private static function close_tag( string $open ): string {
		return match ( $open ) {
			'b'     => '</strong>',
			'i'     => '</em>',
			'a'     => '</a>',
			default => '',
		};
	}

	/**
	 * An item's text as blocks (its rendered HTML when Friendica kept one).
	 *
	 * @param array<string, mixed> $item Item.
	 * @return string
	 */
	public static function content_of( array $item ): string {
		$html = ! empty( $item['rendered-html'] ) ? (string) $item['rendered-html'] : self::bbcode_to_html( (string) ( $item['body'] ?? '' ) );
		return self::html_to_blocks( $html );
	}

	/**
	 * The hashtags of a BBCode body (`#[url=...]tag[/url]`).
	 *
	 * @param string $body BBCode.
	 * @return list<string>
	 */
	public static function hashtags( string $body ): array {
		preg_match_all( '~#\[url=[^\]]*\]([^\[]+)\[/url\]~i', $body, $m );
		$tags = array();
		foreach ( $m[1] as $tag ) {
			$tag                        = trim( html_entity_decode( $tag, ENT_QUOTES, 'UTF-8' ) );
			$tags[ strtolower( $tag ) ] = $tag;
		}
		return array_values( array_filter( $tags ) );
	}

	/**
	 * The link card a BBCode body carries (`[attachment type='link' url='...']`), else the first web link of its text.
	 *
	 * @param string $body BBCode.
	 * @return string '' for none.
	 */
	public static function link_of( string $body ): string {
		if ( 1 === preg_match( "~\[attachment[^\]]*\burl='([^']+)'~i", $body, $m ) || 1 === preg_match( '~\[attachment[^\]]*\burl="([^"]+)"~i', $body, $m ) ) {
			return html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
		}
		$text = (string) preg_replace( '~[#@]\[url=[^\]]*\].*?\[/url\]~is', '', $body );
		if ( 1 === preg_match( '~\[url=(https?://[^\]]+)\]|\[url\](https?://[^\[]+)\[/url\]~i', $text, $m ) ) {
			return html_entity_decode( '' !== $m[1] ? $m[1] : (string) ( $m[2] ?? '' ), ENT_QUOTES, 'UTF-8' );
		}
		return '';
	}

	/**
	 * The pictures of a BBCode body (`[img]url[/img]`, `[img=url]alt[/img]`).
	 *
	 * @param string $body BBCode.
	 * @return list<array{url: string, alt: string}>
	 */
	public static function pictures( string $body ): array {
		$out = array();
		preg_match_all( '~\[img(?:=([^\]]+))?\](.*?)\[/img\]~is', $body, $m, PREG_SET_ORDER );
		foreach ( $m as $img ) {
			$url = '' !== $img[1] ? $img[1] : $img[2];
			$alt = '' !== $img[1] ? $img[2] : '';
			if ( 1 === preg_match( '#^https?://#i', $url ) ) {
				$out[] = array(
					'url' => html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ),
					'alt' => html_entity_decode( $alt, ENT_QUOTES, 'UTF-8' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The language Friendica detected with the best score (`{"en":0.41,"es":0.31}`).
	 *
	 * @param mixed $value The item's `language`.
	 * @return string
	 */
	public static function language_of( $value ): string {
		$scores = is_string( $value ) ? json_decode( $value, true ) : null;
		if ( ! is_array( $scores ) || ! $scores ) {
			return '';
		}
		arsort( $scores );
		$code = strtolower( (string) key( $scores ) );
		return 1 === preg_match( '/^[a-z]{2,3}(-[a-z0-9]+)?$/', $code ) ? $code : '';
	}

	/**
	 * A date of the file ("Y-m-d H:i:s", UTC) as ISO 8601 UTC, '' when it is not one.
	 *
	 * @param mixed $value Date text.
	 * @return string
	 */
	public static function date_of( $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/', $value, $m ) || str_starts_with( $value, '0001' ) ) {
			return '';
		}
		return $m[1] . 'T' . $m[2] . 'Z';
	}

	/**
	 * `user@server` of a profile address (`/users/x`, `/profile/x`, `/@x`, or the last part of the path).
	 *
	 * @param string $url Profile address.
	 * @return string
	 */
	public static function handle_of( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' === $host || '' === $path ) {
			return '';
		}
		$parts = explode( '/', $path );
		$user  = ltrim( (string) end( $parts ), '@' );
		return '' !== $user ? strtolower( $user . '@' . $host ) : '';
	}

	/**
	 * The copy of an original kept with a boost, reply or quote (the shape Common::quoted_for_api() takes).
	 *
	 * @param array<string, mixed> $item The original item.
	 * @return array<string, mixed>
	 */
	public static function copy_of( array $item ): array {
		$html   = self::content_of( $item );
		$author = (string) ( $item['author-link'] ?? '' );
		return array(
			'url'           => ! empty( $item['plink'] ) ? (string) $item['plink'] : (string) ( $item['uri'] ?? '' ),
			'author_name'   => (string) ( $item['author-name'] ?? '' ),
			'author_handle' => self::handle_of( $author ),
			'author_url'    => $author,
			'published_gmt' => self::date_of( $item['created'] ?? '' ),
			'text'          => Wall::html_to_text( $html ),
			'content_html'  => $html,
			'images'        => self::pictures( (string) ( $item['body'] ?? '' ) ),
			'link'          => array(),
		);
	}

	/**
	 * Maps the account's own items, oldest first.
	 *
	 * @param array<string, mixed> $read From read().
	 * @param array<string, mixed> $ctx  { network_key, account_id, profile }.
	 * @phpstan-param Read $read
	 * @return array{entries: list<array<string, mixed>>, problems: list<array<string, string>>}
	 */
	public static function map_all( array $read, array $ctx ): array {
		$entries  = array();
		$problems = array();
		foreach ( $read['own'] as $item ) {
			$mapped = self::map_item( $item, $read['parents'], $ctx );
			if ( isset( $mapped['problem'] ) && is_array( $mapped['problem'] ) ) {
				$problems[] = $mapped['problem'];
			} else {
				$entries[] = $mapped;
			}
		}
		foreach ( $read['deleted'] as $uri ) {
			$problems[] = array(
				'ref'  => $uri,
				'kind' => 'skipped',
				'text' => __( 'Deleted on the server: not imported.', 'flaghoist-log-import' ),
			);
		}
		usort( $entries, static fn( array $a, array $b ): int => strcmp( (string) $a['item']['published_gmt'], (string) $b['item']['published_gmt'] ) );
		return array(
			'entries'  => $entries,
			'problems' => $problems,
		);
	}

	/**
	 * A problem entry (the item is listed, not imported).
	 *
	 * @param string $ref  The item.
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
	 * Maps one of the account's items.
	 *
	 * @param array<string, mixed>                $item    Item.
	 * @param array<string, array<string, mixed>> $parents uri => item (what the account's items refer to).
	 * @param array<string, mixed>                $ctx     Context.
	 * @return array<string, mixed> An entry { ref, item, media, link_url, self_parent, original, copy, withheld, audience, notes }, or { problem }.
	 */
	public static function map_item( array $item, array $parents, array $ctx ): array {
		$ref  = is_string( $item['uri'] ?? null ) && '' !== $item['uri'] ? $item['uri'] : '?';
		$date = self::date_of( $item['created'] ?? '' );
		if ( '' === $date || '?' === $ref ) {
			return self::problem( $ref, __( 'It has no believable date or no address.', 'flaghoist-log-import' ) );
		}
		$gravity = (int) ( $item['gravity'] ?? 0 );
		$verb    = (string) ( $item['verb'] ?? '' );
		$boost   = 3 === $gravity && ( self::ANNOUNCE === $verb || false !== stripos( $verb, 'share' ) || false !== stripos( $verb, 'announce' ) );
		if ( 3 === $gravity && ! $boost ) {
			return self::problem( $ref, __( 'An activity that is not a post (not imported).', 'flaghoist-log-import' ) );
		}

		$private  = (int) ( $item['private'] ?? 0 );
		$status   = 1 === $private ? 'private' : 'publish';
		$audience = '';
		if ( 1 === $private ) {
			$audience = ( ! empty( $item['allow_cid'] ) || ! empty( $item['allow_gid'] ) ) ? self::AUDIENCE_SELECTED : self::AUDIENCE_PRIVATE;
		}

		$parent_uri = ! empty( $item['thr-parent'] ) && $item['thr-parent'] !== $ref ? (string) $item['thr-parent'] : '';
		$quote_uri  = ! empty( $item['quote-uri'] ) ? (string) $item['quote-uri'] : '';
		$entry      = array(
			'ref'         => $ref,
			'item'        => array(),
			'media'       => array(),
			'link_url'    => '',
			'self_parent' => '',
			'original'    => '',
			'copy'        => array(),
			'withheld'    => false,
			'audience'    => $audience,
			'notes'       => array(),
		);

		if ( $boost ) {
			if ( '' === $parent_uri ) {
				return self::problem( $ref, __( 'A boost whose original has no address.', 'flaghoist-log-import' ) );
			}
			if ( isset( $parents[ $parent_uri ]['author-link'] ) && $ctx['profile'] === $parents[ $parent_uri ]['author-link'] ) {
				return self::problem( $ref, __( 'A boost of your own post: the post itself is imported, the boost adds nothing.', 'flaghoist-log-import' ) );
			}
			$entry['item']     = array(
				'network_key'    => (string) $ctx['network_key'],
				'account_id'     => (int) $ctx['account_id'],
				'origin'         => 'import',
				'kind'           => 'repost',
				'content_html'   => '',
				'published_gmt'  => $date,
				'status'         => $status,
				'remote_post_id' => $ref,
				'reference_url'  => $parent_uri,
				'language'       => '',
				'hashtags'       => array(),
			);
			$entry['original'] = $parent_uri;
		} else {
			$kind = 'post';
			if ( '' !== $quote_uri ) {
				$kind              = 'quote';
				$entry['original'] = $quote_uri;
			} elseif ( 6 === $gravity && '' !== $parent_uri ) {
				$kind              = 'reply';
				$entry['original'] = $parent_uri;
				if ( isset( $parents[ $parent_uri ]['author-link'] ) && $ctx['profile'] === $parents[ $parent_uri ]['author-link'] ) {
					$entry['self_parent'] = $parent_uri;
				}
			}
			$body    = (string) ( $item['body'] ?? '' );
			$content = self::content_of( $item );
			if ( ! empty( $item['title'] ) ) {
				$content = '<!-- wp:paragraph --><p><strong>' . esc_html( (string) $item['title'] ) . '</strong></p><!-- /wp:paragraph -->' . $content;
			}
			$entry['media'] = self::pictures( $body );
			if ( '' === trim( Wall::html_to_text( $content ) ) && ! $entry['media'] ) {
				return self::problem( $ref, __( 'Nothing to keep: no text and no picture.', 'flaghoist-log-import' ) );
			}
			if ( ! empty( $item['content-warning'] ) ) {
				/* translators: %s: the content warning. */
				$entry['notes'][] = sprintf( __( 'It had a content warning ("%s"); it is not kept.', 'flaghoist-log-import' ), Wall::html_to_text( (string) $item['content-warning'] ) );
			}
			$entry['link_url'] = self::link_of( $body );
			$entry['item']     = array(
				'network_key'     => (string) $ctx['network_key'],
				'account_id'      => (int) $ctx['account_id'],
				'origin'          => 'import',
				'kind'            => $kind,
				'content_html'    => $content,
				'published_gmt'   => $date,
				'status'          => $status,
				'remote_post_id'  => $ref,
				'remote_post_url' => ! empty( $item['plink'] ) ? (string) $item['plink'] : $ref,
				'language'        => self::language_of( $item['language'] ?? '' ),
				'hashtags'        => self::hashtags( $body ),
			);
			if ( '' !== $entry['original'] ) {
				$entry['item']['reference_url'] = $entry['original'];
			}
		}//end if

		// The copy comes from the file (for a reply to the account's own post too: used when that post is not on the
		// timeline); a deleted or non-public original is never copied, only its address kept.
		$parent = '' !== $entry['original'] ? ( $parents[ $entry['original'] ] ?? null ) : null;
		if ( is_array( $parent ) && self::withheld( $parent ) ) {
			$entry['withheld'] = true;
		} elseif ( is_array( $parent ) ) {
			$entry['copy'] = self::copy_of( $parent );
			if ( '' !== $entry['copy']['url'] ) {
				$entry['item']['reference_url'] = $entry['copy']['url'];
			}
		}
		return $entry;
	}
}
