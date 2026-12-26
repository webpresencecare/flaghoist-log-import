<?php
/**
 * The one place that talks to Flaghoist Log. Everything the importer needs from the timeline (`wall` in the code, of
 * Flaghoist Log and here: this class has its name) goes through here: the archive API (Log's public functions) and the
 * helpers Log already has for reading posts, link cards, pictures and LinkedIn pages (Log's public classes). A change
 * in Log means editing this file only.
 *
 * The importer never writes the timeline's data directly and never creates a network or an account.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Archive_Api;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Link_Preview;
use Flaghoist\Log\Linkedin_Page;
use Flaghoist\Log\Media_Cleanup;
use Flaghoist\Log\Networks;
use Flaghoist\Log\Post_Fetcher;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Quoted;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log\Urls;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapter to Flaghoist Log.
 */
final class Wall {

	/** The archive API version this plugin is written for. */
	public const API_VERSION = 1;

	/**
	 * The oldest Flaghoist Log this plugin works with. 0.2.0 has the Flaghoist menu and Log settings; 0.2.1 keeps
	 * connection details encrypted itself (earlier versions used a WordPress API that no longer exists); 0.2.3 attaches
	 * copied pictures to their entry, so the pictures of private entries stay away from visitors.
	 */
	public const MIN_LOG_VERSION = '0.2.3';

	/** Value of the copied-picture marker for what an import copies. */
	public const COPIED = 'import';

	/** The duplicate error code of the archive API. */
	public const DUPLICATE = 'flaghoist_log_duplicate';

	/**
	 * Whether Flaghoist Log is active, recent enough and with a compatible archive API.
	 *
	 * @param string|null $log_version Flaghoist Log's version; null for the one that is loaded.
	 * @return bool
	 */
	public static function available( ?string $log_version = null ): bool {
		return function_exists( 'flaghoist_log_archive_api_version' )
			&& self::API_VERSION === flaghoist_log_archive_api_version()
			&& defined( 'FLAGHOIST_LOG_VERSION' )
			&& version_compare( $log_version ?? (string) constant( 'FLAGHOIST_LOG_VERSION' ), self::MIN_LOG_VERSION, '>=' );
	}

	// The archive API.

	/**
	 * Puts a post on the timeline.
	 *
	 * @param array<string, mixed> $item Archive item (Log's docs/developer/archive-api.md).
	 * @return int|WP_Error Post id.
	 */
	public static function insert( array $item ) {
		return flaghoist_log_insert_archived_post( $item );
	}

	/**
	 * Changes an imported entry.
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $fields  Fields (content_html, status, media_ids, link, video, quoted, remote_post_url, audience).
	 * @return true|WP_Error
	 */
	public static function update( int $post_id, array $fields ) {
		return flaghoist_log_update_archived_post( $post_id, $fields );
	}

	/**
	 * The entry holding a platform id.
	 *
	 * @param string $network_key Network key.
	 * @param string $remote_id   Platform id.
	 * @return int Post id, 0 when none.
	 */
	public static function find( string $network_key, string $remote_id ): int {
		return flaghoist_log_find_post_by_remote( $network_key, $remote_id );
	}

	/**
	 * Starts a batch (term counts wait).
	 *
	 * @return void
	 */
	public static function begin_batch(): void {
		flaghoist_log_archive_begin_batch();
	}

	/**
	 * Ends a batch.
	 *
	 * @return void
	 */
	public static function end_batch(): void {
		flaghoist_log_archive_end_batch();
	}

	/**
	 * Tells the timeline its entries changed outside an insert or update (its year counts are cleared).
	 *
	 * @return void
	 */
	public static function changed(): void {
		Archive_Api::changed();
	}

	// Accounts and networks.

	/**
	 * An account (Log's shape: id, label, network_id, workspace_id, handle, profile_url, retired, network_key, network_label).
	 *
	 * @param int $id Account id.
	 * @return array<string, mixed>|null
	 */
	public static function account( int $id ): ?array {
		return $id > 0 ? Accounts::get( $id ) : null;
	}

	/**
	 * A network (Log's shape: id, network_key, label, publisher, handle_style, url_template, content_style...).
	 *
	 * @param int $id Network id.
	 * @return array<string, mixed>|null
	 */
	public static function network( int $id ): ?array {
		return $id > 0 ? Networks::get( $id ) : null;
	}

	/**
	 * Every account with its network, retired ones last.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function accounts(): array {
		$all = Accounts::get_all();
		usort( $all, static fn( array $a, array $b ): int => (int) $a['retired'] <=> (int) $b['retired'] );
		return $all;
	}

	/**
	 * An account's network, or null.
	 *
	 * @param array<string, mixed> $account Account.
	 * @return array<string, mixed>|null
	 */
	public static function network_of( array $account ): ?array {
		return self::network( (int) ( $account['network_id'] ?? 0 ) );
	}

	/**
	 * The address of Flaghoist Log's accounts screen.
	 *
	 * @return string
	 */
	public static function accounts_screen_url(): string {
		return \Flaghoist\Log\Admin::settings_url( 'accounts' );
	}

	// Links and pictures.

	/**
	 * A link card for an address (Log's cache, the Wayback Machine for dead links).
	 *
	 * @param string $url   Address.
	 * @param string $as_of The post's date (Y-m-d), for the Wayback Machine.
	 * @return array{url: string, title: string, description: string, image_id: int}|WP_Error
	 */
	public static function link_card( string $url, string $as_of = '' ) {
		$card = Link_Preview::get( $url, '' !== $as_of ? array( 'as_of' => $as_of ) : array() );
		if ( is_wp_error( $card ) ) {
			return $card;
		}
		return array(
			'url'         => (string) ( $card['url'] ?? $url ),
			'title'       => (string) ( $card['title'] ?? '' ),
			'description' => (string) ( $card['description'] ?? '' ),
			'image_id'    => (int) ( $card['image_id'] ?? 0 ),
		);
	}

	/**
	 * Copies a picture from the web into the Media Library, marked as an import copy (copied once per address).
	 *
	 * @param string $url   Picture address.
	 * @param string $title Attachment title.
	 * @param string $alt   Alt text.
	 * @return int|WP_Error Attachment id.
	 */
	public static function copy_picture( string $url, string $title, string $alt = '' ) {
		return Link_Preview::sideload_image( $url, $title, $alt, self::COPIED );
	}

	/**
	 * Marks an attachment the importer made itself (from bytes in an export) as an import copy.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return void
	 */
	public static function mark_copied( int $attachment_id ): void {
		update_post_meta( $attachment_id, Entry::META_COPIED, self::COPIED );
	}

	/**
	 * Deletes pictures an import copied that nothing uses (an entry, a page, a network icon).
	 *
	 * @param array<int|string> $ids Attachment ids.
	 * @return list<int> Deleted ids.
	 */
	public static function delete_unused_pictures( array $ids ): array {
		return array_values( Media_Cleanup::delete_unused( array_map( 'intval', $ids ) ) );
	}

	/**
	 * An http(s) address without its fragment, or ''.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function normalize_url( string $url ): string {
		return Urls::normalize( $url );
	}

	// Reading posts (Log's parsers, shared with its Log a post screen).

	/**
	 * A date as ISO 8601 UTC, or ''.
	 *
	 * @param mixed $date Date.
	 * @return string
	 */
	public static function normalize_date( $date ): string {
		return Post_Fetcher::normalize_date( $date );
	}

	/**
	 * Plain text of HTML, paragraphs separated by blank lines (partner of text_to_blocks()).
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function html_to_text( string $html ): string {
		return Post_Fetcher::html_to_text( $html );
	}

	/**
	 * Block markup from HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function html_to_blocks( string $html ): string {
		return Post_Fetcher::html_to_blocks( $html );
	}

	/**
	 * Block markup from plain text (links made clickable).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function text_to_blocks( string $text ): string {
		return Post_Fetcher::text_to_blocks( $text );
	}

	/**
	 * Block markup from a Bluesky post's text and facets.
	 *
	 * @param string $text   Text.
	 * @param mixed  $facets Facets.
	 * @return string
	 */
	public static function bluesky_text_to_blocks( string $text, $facets ): string {
		return Post_Fetcher::bluesky_text_to_blocks( $text, $facets );
	}

	/**
	 * A Bluesky post's web address from its AT URI.
	 *
	 * @param string $at_uri AT URI.
	 * @param string $actor  Handle, when known.
	 * @return string
	 */
	public static function bluesky_web_url( string $at_uri, string $actor = '' ): string {
		return Post_Fetcher::bluesky_web_url( $at_uri, $actor );
	}

	/**
	 * The copy of a Bluesky post (from the AppView).
	 *
	 * @param mixed $post Post view.
	 * @return array<string, mixed>
	 */
	public static function bluesky_quoted_from_post( $post ): array {
		return Post_Fetcher::bluesky_quoted_from_post( $post );
	}

	/**
	 * An ActivityPub note read as an archive item.
	 *
	 * @param mixed $note Note.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse_activitypub_note( $note ) {
		return Post_Fetcher::parse_activitypub_note( $note );
	}

	/**
	 * The copy of an ActivityPub note.
	 *
	 * @param mixed                     $note  Note.
	 * @param array<string, mixed>|null $actor Its author.
	 * @return array<string, mixed>
	 */
	public static function quoted_from_activitypub_note( $note, ?array $actor = null ): array {
		return Post_Fetcher::quoted_from_activitypub_note( $note, $actor );
	}

	/**
	 * The copy of a Mastodon API status.
	 *
	 * @param mixed $status Status.
	 * @return array<string, mixed>
	 */
	public static function quoted_from_mastodon_status( $status ): array {
		return Post_Fetcher::quoted_from_mastodon_status( $status );
	}

	/**
	 * An entry's copy of another post.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>
	 */
	public static function quoted( int $post_id ): array {
		return Quoted::read( $post_id );
	}

	// LinkedIn public pages (Log's parser).

	/**
	 * Whether an address is a LinkedIn short link (lnkd.in).
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function linkedin_is_short_link( string $url ): bool {
		return Linkedin_Page::is_short_link( $url );
	}

	/**
	 * Where a LinkedIn short link page points.
	 *
	 * @param string $html Page.
	 * @return string
	 */
	public static function linkedin_short_link_target( string $html ): string {
		return Linkedin_Page::parse_short_link_page( $html );
	}

	/**
	 * A LinkedIn public post page read.
	 *
	 * @param string $html Page.
	 * @return array<string, mixed>|null
	 */
	public static function linkedin_post_page( string $html ): ?array {
		return Linkedin_Page::parse_post_page( $html );
	}

	/**
	 * The activity a LinkedIn page shares.
	 *
	 * @param string $html Page.
	 * @param string $url  Its address.
	 * @return string
	 */
	public static function linkedin_shared_activity( string $html, string $url ): string {
		return Linkedin_Page::shared_activity( $html, $url );
	}

	/**
	 * A LinkedIn redirect's target.
	 *
	 * @param string $location Location header.
	 * @return string
	 */
	public static function linkedin_redirect_target( string $location ): string {
		return Linkedin_Page::redirect_target( $location );
	}

	// The timeline's stored names, for reading entries (Facebook address matching).

	/**
	 * The timeline's post type.
	 *
	 * @return string
	 */
	public static function post_type(): string {
		return Post_Type::NAME;
	}

	/**
	 * A stored field's meta key: remote_url, remote_id, network_key, origin, audience, audience_released,
	 * audience_reviewed, reference_url, quoted.
	 *
	 * @param string $field Field.
	 * @return string
	 */
	public static function meta_key( string $field ): string {
		return match ( $field ) {
			'remote_url'    => Entry::META_REMOTE_URL,
			'remote_id'     => Entry::META_REMOTE_ID,
			'network_key'   => Entry::META_NETWORK_KEY,
			'origin'        => Entry::META_ORIGIN,
			'audience'          => Entry::META_AUDIENCE,
			'audience_released' => Entry::META_AUDIENCE_RELEASED,
			'audience_reviewed' => Entry::META_AUDIENCE_REVIEWED,
			'reference_url' => Entry::META_REFERENCE_URL,
			'quoted'        => Quoted::META,
			default         => '',
		};
	}

	/**
	 * The kind taxonomy and an entry's kind.
	 *
	 * @return string
	 */
	public static function kind_taxonomy(): string {
		return Taxonomies::KIND;
	}

	/**
	 * The account taxonomy (an entry's account is its term there).
	 *
	 * @return string
	 */
	public static function account_taxonomy(): string {
		return Taxonomies::ACCOUNT;
	}

	/**
	 * The network taxonomy.
	 *
	 * @return string
	 */
	public static function network_taxonomy(): string {
		return Taxonomies::NETWORK;
	}
}
