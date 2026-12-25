<?php
/**
 * Privacy: the suggested text for the site's privacy policy.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Suggests the privacy policy text.
 */
final class Privacy {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'policy_content' ) );
	}

	/**
	 * The suggested text.
	 *
	 * @return string HTML.
	 */
	public static function text(): string {
		$paragraphs = array(
			__( 'The site owner imports the posts they published on social networks from the export files the platforms gave them. An import’s files (the export, with private posts, and copies of the posts the owner answered, quoted or reposted, with their authors’ names) stay on this server until the owner deletes the import; they are not linked from the site. Posts that were not public on their platform are imported as private entries.', 'flaghoist-log-import' ),
		);
		return implode( '', array_map( static fn( string $text ): string => '<p>' . esc_html( $text ) . '</p>', $paragraphs ) );
	}

	/**
	 * Adds the text to core's privacy policy guide.
	 *
	 * @return void
	 */
	public static function policy_content(): void {
		wp_add_privacy_policy_content( 'Flaghoist Log Import', wp_kses_post( self::text() ) );
	}
}
