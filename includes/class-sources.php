<?php
/**
 * Import sources: a registry. Each source has a key, a label, the protocol (network `publisher`) that selects it (or
 * none: chosen explicitly, onto a network whose protocol is "Other"), its runner class, the file types it takes, help
 * texts, and whether a path on the server is accepted. Other plugins add sources with `flaghoist_log_import_sources`
 * (docs/developer/adding-a-source.md).
 *
 * A runner has five static methods: prepare( $path, $account_id, $owns_file, $options ) → job id, dry_run( $id ),
 * run( $id, $budget, $wait_on_limit ), cancel( $id ), summary( $state, $queue ).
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
 * The source registry.
 *
 * @phpstan-type Source array{key: string, label: string, publisher: string|null, runner: class-string, extensions: list<string>, file_help: string, what: string, path: bool}
 */
final class Sources {

	/** Methods every runner has. */
	public const RUNNER_METHODS = array( 'prepare', 'dry_run', 'run', 'cancel', 'summary' );

	/**
	 * Every source: the built-in ones, then valid ones from other plugins (which never replace a built-in one).
	 *
	 * @return array<string, Source>
	 */
	public static function all(): array {
		$sources = self::built_in();
		/**
		 * Filters the import sources: add one keyed by a 2 to 30 character `[a-z0-9_]` key.
		 *
		 * @param array<string, array<string, mixed>> $sources Key → source.
		 */
		$extra = apply_filters( 'flaghoist_log_import_sources', $sources );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $key => $source ) {
				if ( isset( $sources[ $key ] ) ) {
					continue;
				}
				$valid = self::valid_extra( $key, $source );
				if ( $valid ) {
					$sources[ $valid['key'] ] = $valid;
				}
			}
		}
		return $sources;
	}

	/**
	 * A source another plugin added, checked (null when unusable).
	 *
	 * @param mixed $key    Key.
	 * @param mixed $source Source.
	 * @return Source|null
	 */
	private static function valid_extra( $key, $source ): ?array {
		if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]{2,30}$/', $key ) || ! is_array( $source ) ) {
			return null;
		}
		$runner = $source['runner'] ?? null;
		if ( empty( $source['label'] ) || ! is_string( $runner ) || ! class_exists( $runner ) ) {
			return null;
		}
		foreach ( self::RUNNER_METHODS as $method ) {
			if ( ! method_exists( $runner, $method ) ) {
				return null;
			}
		}
		return array(
			'key'        => $key,
			'label'      => (string) $source['label'],
			'publisher'  => is_string( $source['publisher'] ?? null ) && '' !== $source['publisher'] ? $source['publisher'] : null,
			'runner'     => $runner,
			'extensions' => array_values( array_filter( array_map( static fn( $ext ): string => strtolower( (string) $ext ), (array) ( $source['extensions'] ?? array() ) ) ) ),
			'file_help'  => (string) ( $source['file_help'] ?? '' ),
			'what'       => (string) ( $source['what'] ?? '' ),
			'path'       => ! empty( $source['path'] ),
		);
	}

	/**
	 * The built-in sources.
	 *
	 * @return array<string, Source>
	 */
	private static function built_in(): array {
		return array(
			'bluesky'           => array(
				'key'        => 'bluesky',
				'label'      => __( 'Bluesky', 'flaghoist-log-import' ),
				'publisher'  => 'bluesky',
				'runner'     => Bluesky_Runner::class,
				'extensions' => array( 'car' ),
				'file_help'  => __( 'the repo.car file from Bluesky’s export (Settings, Privacy and security, Export my data)', 'flaghoist-log-import' ),
				'what'       => __( 'posts, replies, quotes, threads and reposts', 'flaghoist-log-import' ),
				'path'       => false,
			),
			'linkedin'          => array(
				'key'        => 'linkedin',
				'label'      => __( 'LinkedIn', 'flaghoist-log-import' ),
				'publisher'  => 'linkedin',
				'runner'     => Linkedin_Runner::class,
				'extensions' => array( 'zip', 'csv' ),
				'file_help'  => __( 'the .zip from LinkedIn’s data export (Settings, Data privacy, Download your data), or its Shares.csv / Comments.csv', 'flaghoist-log-import' ),
				'what'       => __( 'posts, reshares and your comments on other people’s posts', 'flaghoist-log-import' ),
				'path'       => true,
			),
			'facebook'          => array(
				'key'        => 'facebook',
				'label'      => __( 'Facebook', 'flaghoist-log-import' ),
				'publisher'  => 'facebook',
				'runner'     => Facebook_Runner::class,
				'extensions' => array( 'zip' ),
				'file_help'  => __( 'the .zip from Facebook’s "Download your information" (JSON format, with your posts and comments): on this server, by its path', 'flaghoist-log-import' ),
				'what'       => __( 'your posts, the pictures in them, and your comments on other people’s posts (as replies)', 'flaghoist-log-import' ),
				'path'       => true,
			),
			'facebook_activity' => array(
				'key'        => 'facebook_activity',
				'label'      => __( 'Facebook Page (Activity log file)', 'flaghoist-log-import' ),
				'publisher'  => 'facebook',
				'runner'     => Facebook_Activity_Runner::class,
				'extensions' => array( 'json' ),
				'file_help'  => __( 'a .json file the link collector (tools/facebook-link-collector.js) saved from the Page’s Activity log, one file per Page and list (posts, or comments)', 'flaghoist-log-import' ),
				'what'       => __( 'when a Page has no data export: its posts and the comments it wrote, as text with their real address and date (no pictures; likes are left out)', 'flaghoist-log-import' ),
				'path'       => true,
			),
			'mastodon'          => array(
				'key'        => 'mastodon',
				'label'      => __( 'Mastodon (ActivityPub archive)', 'flaghoist-log-import' ),
				'publisher'  => 'fediverse',
				'runner'     => Mastodon_Runner::class,
				'extensions' => array( 'zip', 'json' ),
				'file_help'  => __( 'the .zip from Mastodon (Preferences, Import and export, Request your archive), or its unzipped folder or outbox.json on this server; other servers that write the same ActivityPub archive are read the same way', 'flaghoist-log-import' ),
				'what'       => __( 'posts, replies (threads of your own too), quotes and boosts with your pictures; the posts you boosted or answered are looked up on their servers; followers-only posts become private, direct messages are left out', 'flaghoist-log-import' ),
				'path'       => true,
			),
			'friendica'         => array(
				'key'        => 'friendica',
				'label'      => __( 'Friendica (account backup)', 'flaghoist-log-import' ),
				'publisher'  => 'fediverse',
				'runner'     => Friendica_Runner::class,
				'extensions' => array( 'backup', 'json' ),
				'file_help'  => __( 'the account backup from Friendica (Settings, Export personal data), a .backup file; on this server by its path, as it is usually large. The account’s handle (profile-name@server.example) must be filled in', 'flaghoist-log-import' ),
				'what'       => __( 'your posts, comments and boosts, with the posts you boosted or answered taken from the backup itself; likes and deleted posts are left out, private posts stay private', 'flaghoist-log-import' ),
				'path'       => true,
			),
			'x'                 => array(
				'key'        => 'x',
				'label'      => __( 'X / Twitter', 'flaghoist-log-import' ),
				'publisher'  => null,
				'runner'     => X_Runner::class,
				'extensions' => array( 'zip', 'js' ),
				'file_help'  => __( 'the archive from X (Settings, Your account, Download an archive of your data): the .zip, or its folder or tweets.js on this server', 'flaghoist-log-import' ),
				'what'       => __( 'posts, replies to other people and to yourself (threads), quotes and retweets, with your pictures', 'flaghoist-log-import' ),
				'path'       => true,
			),
		);
	}

	/**
	 * A source by key.
	 *
	 * @param string $key Key.
	 * @return Source|null
	 */
	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * The source a protocol selects by itself (the first one with it).
	 *
	 * @param string $publisher Protocol.
	 * @return Source|null
	 */
	public static function for_publisher( string $publisher ): ?array {
		foreach ( self::all() as $source ) {
			if ( null !== $source['publisher'] && $source['publisher'] === $publisher ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * Whether a source can import onto a network.
	 *
	 * @param array<string, mixed> $source  Source.
	 * @param array<string, mixed> $network Network.
	 * @return bool
	 */
	public static function accepts( array $source, array $network ): bool {
		$protocol = (string) ( $network['publisher'] ?? '' );
		return null === $source['publisher'] ? '' === $protocol : $source['publisher'] === $protocol;
	}

	/**
	 * Sources that can import onto a network.
	 *
	 * @param array<string, mixed> $network Network.
	 * @return list<string> Keys.
	 */
	public static function for_network( array $network ): array {
		$keys = array();
		foreach ( self::all() as $key => $source ) {
			if ( self::accepts( $source, $network ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * A path on the server, if it is inside a folder an import may read (the folder that holds WordPress's folder, and
	 * the uploads folder; filter `flaghoist_log_import_allowed_roots`).
	 *
	 * @param string $path Path.
	 * @return string|WP_Error The real path.
	 */
	public static function allowed_path( string $path ) {
		// One message for "missing" and "not allowed": the answer never tells which files exist on the server.
		$refused = new WP_Error( 'flaghoist_log_import_path', __( 'That path cannot be read: it must exist inside the folder that holds WordPress’s folder, or inside the uploads folder.', 'flaghoist-log-import' ) );
		$real    = realpath( trim( $path ) );
		if ( false === $real ) {
			return $refused;
		}
		$uploads = wp_upload_dir( null, false );
		/**
		 * Filters the folders a server path given to an import must be inside.
		 *
		 * @param string[] $roots Folders.
		 */
		$roots = (array) apply_filters( 'flaghoist_log_import_allowed_roots', array( dirname( untrailingslashit( ABSPATH ) ), (string) $uploads['basedir'] ) );
		foreach ( $roots as $root ) {
			$root = realpath( (string) $root );
			if ( false !== $root && ( $real === $root || str_starts_with( $real, rtrim( $root, '/' ) . '/' ) ) ) {
				return $real;
			}
		}
		return $refused;
	}

	/**
	 * Whether the current person may import from a path on the server: on a network, only network administrators (a
	 * site's administrator must not read other sites' files); on a single site, administrators.
	 *
	 * @return bool
	 */
	public static function may_use_paths(): bool {
		return is_multisite() ? current_user_can( 'manage_network_options' ) : current_user_can( 'manage_options' );
	}

	/**
	 * The runner of a job's source.
	 *
	 * @param string $job_id Job id.
	 * @return class-string|null
	 */
	public static function runner_for_job( string $job_id ): ?string {
		$state  = Job::read( $job_id, 'state' );
		$source = $state ? self::get( (string) ( $state['source'] ?? '' ) ) : null;
		return $source ? $source['runner'] : null;
	}
}
