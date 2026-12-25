<?php
/**
 * Updates for this plugin from its GitHub releases (until it is on wordpress.org, which updates plugins itself).
 * This plugin's own copy: it answers for this plugin only and shares nothing with any other plugin.
 *
 * The main file declares `Update URI: https://github.com/webpresencecare/<slug>`. WordPress then asks the
 * `update_plugins_github.com` filter about it, and never sends it to wordpress.org. This class answers from the latest
 * GitHub release of that public repository, and only when the release is usable:
 *
 * - not a draft or prerelease, tag `vX.Y.Z`;
 * - an asset named `<slug>.zip` in state `uploaded`, with the sha256 `digest` GitHub publishes for it;
 * - asset addresses inside the same repository.
 *
 * Before WordPress unpacks anything (`upgrader_pre_download`), the package is downloaded here, its size and sha256 are
 * compared with the release, and every file in the zip must sit in a `<slug>/` folder. Anything else stops the update.
 *
 * A release says which WordPress and PHP it needs in the first lines of its notes (`Requires at least: X.Y` and
 * `Requires PHP: X.Y`, written by the release workflow from the plugin's headers). They go into the update offer as
 * `requires` and `requires_php`, the fields WordPress reads: it then refuses the update by itself on a site that is too
 * old, where it checks (updates started from its screens). It does not check everywhere (automatic updates look at PHP
 * only, and the plain update link at neither), so the download is also refused here, in `upgrader_pre_download`, when
 * the site's WordPress or PHP is older than the release needs. The offer stays, so the new version still shows. Nothing
 * else is taken from the notes. For the same release no automatic update is started (`auto_update_plugin`): it would put
 * the site in maintenance mode, be refused here, and be tried again on every background run.
 *
 * Requests: GitHub's API and its download host only, the plugin's name as User-Agent, no site data. Results are cached
 * 12 hours (1 hour when nothing usable was found). A plugin folder that is a git working copy (has a `.git` folder) is
 * never checked or updated: an update would replace the code being worked on. Filter: `flaghoist_log_import_update_checks`.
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
 * This plugin's update channel.
 *
 * @phpstan-type Release array{status: string, code: int, checked: int, version: string, tag: string, package: string, digest: string, size: int, notes: string, requires: string, requires_php: string}
 */
final class Updater {

	/** GitHub owner of the repository. */
	public const OWNER = 'webpresencecare';

	/** Site transient holding the cached release. */
	public const CACHE = 'flaghoist_log_import_release';

	/** A line of a release's notes that gives a version: its label (%s), then `X.Y` or `X.Y.Z`, alone on the line. */
	private const REQUIREMENT = '/^%s:\s*([0-9]+(?:\.[0-9]+){1,2})\s*$/m';

	/** Hosts GitHub redirects release downloads to. */
	private const DOWNLOAD_HOSTS = array(
		'objects.githubusercontent.com',
		'release-assets.githubusercontent.com',
		'github-releases.githubusercontent.com',
	);

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'filter_update' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'pre_download' ), 10, 4 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_information' ), 10, 3 );
	}

	/**
	 * The plugin's file, relative to the plugins folder (`<slug>/<slug>.php`).
	 *
	 * @return string
	 */
	public static function plugin_file(): string {
		return plugin_basename( FLAGHOIST_LOG_IMPORT_FILE );
	}

	/**
	 * The plugin's folder name, which is also its repository's name.
	 *
	 * @return string
	 */
	public static function slug(): string {
		return dirname( self::plugin_file() );
	}

	/**
	 * The repository address (the plugin's Update URI).
	 *
	 * @return string
	 */
	public static function repository_url(): string {
		return 'https://github.com/' . self::OWNER . '/' . self::slug();
	}

	/**
	 * Whether this site checks GitHub for this plugin.
	 *
	 * @return bool
	 */
	public static function checks_enabled(): bool {
		$enabled = ! is_dir( FLAGHOIST_LOG_IMPORT_DIR . '/.git' );

		/**
		 * Filters whether the plugin is checked for updates on GitHub.
		 *
		 * @param bool $enabled False when the plugin folder is a git working copy, true otherwise.
		 */
		return (bool) apply_filters( 'flaghoist_log_import_update_checks', $enabled );
	}

	/**
	 * Answers WordPress's update check (`update_plugins_github.com`) for this plugin only.
	 *
	 * @param mixed $update      The update data so far (false when none).
	 * @param mixed $plugin_data Plugin headers.
	 * @param mixed $plugin_file Plugin file, relative to the plugins folder.
	 * @return mixed
	 */
	public static function filter_update( $update, $plugin_data, $plugin_file ) {
		if ( self::plugin_file() !== $plugin_file || ! is_array( $plugin_data ) || ( $plugin_data['UpdateURI'] ?? '' ) !== self::repository_url() || ! self::checks_enabled() ) {
			return $update;
		}
		$release = self::release();
		if ( 'ok' !== $release['status'] ) {
			return $update;
		}
		return array(
			'id'           => self::repository_url(),
			'slug'         => self::slug(),
			'version'      => $release['version'],
			'url'          => self::repository_url(),
			'package'      => $release['package'],
			// What the release needs ('' when it does not say, which WordPress reads as no requirement).
			'requires'     => $release['requires'],
			'requires_php' => $release['requires_php'],
		);
	}

	/**
	 * The latest usable release, from the cache unless forced.
	 *
	 * @param bool $force Skip the cache.
	 * @return array<string, int|string>
	 * @phpstan-return Release
	 */
	public static function release( bool $force = false ): array {
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE );
			if ( is_array( $cached ) && isset( $cached['status'] ) ) {
				return self::normalize( $cached );
			}
		}
		$release = self::fetch();
		set_site_transient( self::CACHE, $release, 'ok' === $release['status'] ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $release;
	}

	/**
	 * Asks GitHub for the latest release.
	 *
	 * @return array<string, int|string>
	 * @phpstan-return Release
	 */
	private static function fetch(): array {
		$result   = self::empty_release( 'error' );
		$response = wp_safe_remote_get(
			'https://api.github.com/repos/' . self::OWNER . '/' . self::slug() . '/releases/latest',
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'Flaghoist Log Import',
				'headers'     => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $result;
		}
		$code           = (int) wp_remote_retrieve_response_code( $response );
		$result['code'] = $code;
		if ( 404 === $code ) {
			// No published release yet, or the repository cannot be read.
			$result['status'] = 'none';
			return $result;
		}
		$data = 200 === $code ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		return is_array( $data ) ? self::parse_release( $data ) : $result;
	}

	/**
	 * Turns GitHub's release answer into a usable release, or says why it is not usable.
	 *
	 * @param array<string, mixed> $data Decoded answer of GET /repos/{owner}/{repo}/releases/latest.
	 * @return array<string, int|string>
	 * @phpstan-return Release
	 */
	public static function parse_release( array $data ): array {
		$result         = self::empty_release( 'invalid' );
		$result['code'] = 200;
		if ( ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return $result;
		}
		$tag = is_string( $data['tag_name'] ?? null ) ? $data['tag_name'] : '';
		if ( ! preg_match( '/^v(\d+\.\d+\.\d+)$/', $tag, $version ) ) {
			return $result;
		}
		$repository = self::OWNER . '/' . self::slug();
		foreach ( is_array( $data['assets'] ?? null ) ? $data['assets'] : array() as $asset ) {
			if ( ! is_array( $asset ) || ( $asset['name'] ?? '' ) !== self::slug() . '.zip' || 'uploaded' !== ( $asset['state'] ?? '' ) ) {
				continue;
			}
			$digest  = is_string( $asset['digest'] ?? null ) ? $asset['digest'] : '';
			$api_url = is_string( $asset['url'] ?? null ) ? $asset['url'] : '';
			$browser = is_string( $asset['browser_download_url'] ?? null ) ? $asset['browser_download_url'] : '';
			$size    = is_int( $asset['size'] ?? null ) ? $asset['size'] : 0;
			if (
				! preg_match( '/^sha256:([0-9a-f]{64})$/', $digest, $sha256 )
				|| ! preg_match( '#^https://api\.github\.com/repos/' . preg_quote( $repository, '#' ) . '/releases/assets/\d+$#', $api_url )
				|| ! str_starts_with( $browser, 'https://github.com/' . $repository . '/releases/download/' . $tag . '/' )
				|| $size <= 0
			) {
				continue;
			}
			$notes = mb_substr( is_string( $data['body'] ?? null ) ? $data['body'] : '', 0, 20000 );
			return array(
				'status'       => 'ok',
				'code'         => 200,
				'checked'      => time(),
				'version'      => $version[1],
				'tag'          => $tag,
				'package'      => $api_url,
				'digest'       => $sha256[1],
				'size'         => $size,
				'notes'        => $notes,
				'requires'     => self::required_version( 'Requires at least', $notes ),
				'requires_php' => self::required_version( 'Requires PHP', $notes ),
			);
		}//end foreach
		return $result;
	}

	/**
	 * A version number a release's notes give on a line of its own (the notes are plain text, never HTML here).
	 *
	 * @param string $label The words before the colon (`Requires at least`, `Requires PHP`).
	 * @param string $notes The release's notes.
	 * @return string The version (`X.Y` or `X.Y.Z`), or '' when the line is missing or malformed.
	 */
	private static function required_version( string $label, string $notes ): string {
		return 1 === preg_match( sprintf( self::REQUIREMENT, preg_quote( $label, '/' ) ), $notes, $found ) ? $found[1] : '';
	}

	/**
	 * Downloads and verifies this plugin's package before WordPress unpacks it (`upgrader_pre_download`).
	 *
	 * @param mixed $reply      False, or what an earlier filter returned.
	 * @param mixed $package    The package address from the update data.
	 * @param mixed $upgrader   The upgrader (unused).
	 * @param mixed $hook_extra Extra arguments: `plugin` is the plugin being updated.
	 * @return mixed Path of the verified file, a WP_Error, or $reply untouched for other packages.
	 */
	public static function pre_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		unset( $upgrader );
		$prefix = 'https://api.github.com/repos/' . self::OWNER . '/' . self::slug() . '/releases/assets/';
		if ( false !== $reply || ! is_string( $package ) || ! str_starts_with( $package, $prefix ) ) {
			return $reply;
		}
		if ( is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) && self::plugin_file() !== $hook_extra['plugin'] ) {
			return new WP_Error( 'flaghoist_log_import_wrong_package', __( 'This update package belongs to another plugin. Update stopped.', 'flaghoist-log-import' ) );
		}
		$release = self::release();
		if ( 'ok' !== $release['status'] || $release['package'] !== $package ) {
			// The cache expired and a newer release replaced the one WordPress offered.
			$release = self::release( true );
		}
		if ( 'ok' !== $release['status'] || $release['package'] !== $package ) {
			return new WP_Error( 'flaghoist_log_import_unknown_package', __( 'This update package is not the latest release of the plugin. Check for updates again.', 'flaghoist-log-import' ) );
		}
		$unmet = self::unmet_requirement( $release );
		if ( null !== $unmet ) {
			return $unmet;
		}
		$file = self::fetch_asset( $release['package'] );
		if ( null === $file ) {
			return new WP_Error( 'flaghoist_log_import_download_failed', __( 'The update package could not be downloaded from GitHub.', 'flaghoist-log-import' ) );
		}
		$verified = self::verify_package( $file, $release );
		if ( is_wp_error( $verified ) ) {
			wp_delete_file( $file );
			return $verified;
		}
		return $file;
	}

	/**
	 * Keeps WordPress from starting an automatic update of this plugin to a release the site cannot take
	 * (`auto_update_plugin`). Only ever answers "no", and only for this plugin: every other answer is left as it came.
	 *
	 * @param mixed $update Whether to update automatically (true, false, or null when nobody decided yet).
	 * @param mixed $item   The update offer: `plugin` is the plugin's file, `requires` and `requires_php` what it needs.
	 * @return mixed
	 */
	public static function auto_update( $update, $item ) {
		// Null is WordPress asking whether code forces the setting (Plugins screen, Site Health): no answer there, so
		// the owner's own switch stays in sight. The automatic updater itself always asks with true or false.
		if ( null === $update || ! is_object( $item ) || ! isset( $item->plugin ) || self::plugin_file() !== $item->plugin ) {
			return $update;
		}
		$requires     = isset( $item->requires ) && is_string( $item->requires ) ? $item->requires : '';
		$requires_php = isset( $item->requires_php ) && is_string( $item->requires_php ) ? $item->requires_php : '';
		if ( ( '' !== $requires && ! is_wp_version_compatible( $requires ) ) || ( '' !== $requires_php && ! is_php_version_compatible( $requires_php ) ) ) {
			return false;
		}
		return $update;
	}

	/**
	 * Says why a release cannot be installed on this site: it needs a newer WordPress or PHP. WordPress checks this
	 * itself only on some of its update paths, so the download is refused here on all of them.
	 *
	 * @param array<string, int|string> $release The release.
	 * @phpstan-param Release $release
	 * @return WP_Error|null Null when the site has what the release needs, or the release does not say.
	 */
	private static function unmet_requirement( array $release ): ?WP_Error {
		if ( '' !== $release['requires'] && ! is_wp_version_compatible( $release['requires'] ) ) {
			return new WP_Error(
				'flaghoist_log_import_update_requirements',
				sprintf(
					/* translators: 1: version of the plugin, 2: WordPress version it needs, 3: WordPress version of the site. */
					__( 'Flaghoist Log Import %1$s needs WordPress %2$s or later, and this site runs WordPress %3$s. Update stopped: update WordPress first.', 'flaghoist-log-import' ),
					$release['version'],
					$release['requires'],
					wp_get_wp_version()
				)
			);
		}
		if ( '' !== $release['requires_php'] && ! is_php_version_compatible( $release['requires_php'] ) ) {
			return new WP_Error(
				'flaghoist_log_import_update_requirements',
				sprintf(
					/* translators: 1: version of the plugin, 2: PHP version it needs, 3: PHP version of the site. */
					__( 'Flaghoist Log Import %1$s needs PHP %2$s or later, and this site runs PHP %3$s. Update stopped: update PHP first.', 'flaghoist-log-import' ),
					$release['version'],
					$release['requires_php'],
					PHP_VERSION
				)
			);
		}
		return null;
	}

	/**
	 * Downloads a release asset (its api.github.com address) to a temporary file, without checking it.
	 *
	 * @param string $api_url Asset address on api.github.com.
	 * @return string|null Path, or null when the download failed.
	 */
	private static function fetch_asset( string $api_url ): ?string {
		// The API answers with a redirect to a signed download address on one of GitHub's download hosts.
		$first = wp_safe_remote_get(
			$api_url,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'user-agent'  => 'Flaghoist Log Import',
				'headers'     => array( 'Accept' => 'application/octet-stream' ),
			)
		);
		if ( is_wp_error( $first ) || ! in_array( (int) wp_remote_retrieve_response_code( $first ), array( 301, 302, 303, 307, 308 ), true ) ) {
			return null;
		}
		$location = wp_remote_retrieve_header( $first, 'location' );
		$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;
		$host     = strtolower( (string) wp_parse_url( $location, PHP_URL_HOST ) );
		if ( 'https' !== wp_parse_url( $location, PHP_URL_SCHEME ) || ! in_array( $host, self::DOWNLOAD_HOSTS, true ) ) {
			return null;
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file   = wp_tempnam( self::slug() . '.zip' );
		$second = wp_safe_remote_get(
			$location,
			array(
				'timeout'     => 300,
				'redirection' => 0,
				'user-agent'  => 'Flaghoist Log Import',
				'stream'      => true,
				'filename'    => $file,
			)
		);
		if ( is_wp_error( $second ) || 200 !== (int) wp_remote_retrieve_response_code( $second ) ) {
			wp_delete_file( $file );
			return null;
		}
		return $file;
	}

	/**
	 * Checks a downloaded package against its release: size, sha256, and a `<slug>/` root folder.
	 *
	 * @param string                    $file    Path of the downloaded file.
	 * @param array<string, int|string> $release The release.
	 * @phpstan-param Release $release
	 * @return true|WP_Error
	 */
	public static function verify_package( string $file, array $release ) {
		if ( ! is_readable( $file ) || filesize( $file ) !== $release['size'] || ! hash_equals( $release['digest'], (string) hash_file( 'sha256', $file ) ) ) {
			return new WP_Error( 'flaghoist_log_import_checksum', __( 'The update package does not match its published checksum. Update stopped.', 'flaghoist-log-import' ) );
		}
		if ( ! self::zip_has_root( $file ) ) {
			return new WP_Error( 'flaghoist_log_import_layout', __( 'The update package does not have the expected folder. Update stopped.', 'flaghoist-log-import' ) );
		}
		return true;
	}

	/**
	 * Whether every entry of a zip sits inside `<slug>/`.
	 *
	 * @param string $file Zip file path.
	 * @return bool
	 */
	public static function zip_has_root( string $file ): bool {
		if ( ! class_exists( 'ZipArchive' ) ) {
			// The checksum already proved the file is the published one.
			return true;
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			return false;
		}
		$count = $zip->count();
		$valid = $count > 0;
		for ( $i = 0; $valid && $i < $count; $i++ ) {
			$name  = (string) $zip->getNameIndex( $i );
			$valid = str_starts_with( $name, self::slug() . '/' ) && ! str_contains( $name, '..' ) && ! str_contains( $name, '\\' );
		}
		$zip->close();
		return $valid;
	}

	/**
	 * Plugin details for the "View details" window, so it never asks wordpress.org about this plugin.
	 *
	 * @param mixed $result Result so far.
	 * @param mixed $action The plugins_api action.
	 * @param mixed $args   Request arguments.
	 * @return mixed
	 */
	public static function plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || self::slug() !== $args->slug ) {
			return $result;
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$headers = get_plugin_data( FLAGHOIST_LOG_IMPORT_FILE, false, false );
		$release = self::checks_enabled() ? self::release() : self::empty_release( 'none' );
		return (object) array(
			'name'          => $headers['Name'],
			'slug'          => self::slug(),
			'version'       => 'ok' === $release['status'] ? $release['version'] : $headers['Version'],
			'author'        => esc_html( $headers['AuthorName'] ),
			'homepage'      => self::repository_url(),
			// What the release needs when it says so, else what the installed version needs.
			'requires'      => '' !== $release['requires'] ? $release['requires'] : $headers['RequiresWP'],
			'requires_php'  => '' !== $release['requires_php'] ? $release['requires_php'] : $headers['RequiresPHP'],
			'download_link' => 'ok' === $release['status'] ? $release['package'] : '',
			'external'      => true,
			'sections'      => array(
				'description' => '<p>' . esc_html( $headers['Description'] ) . '</p>',
				'changelog'   => '' !== $release['notes'] ? '<pre>' . esc_html( $release['notes'] ) . '</pre>' : '',
			),
		);
	}

	/**
	 * A release with no data.
	 *
	 * @param string $status Status.
	 * @return array<string, int|string>
	 * @phpstan-return Release
	 */
	private static function empty_release( string $status ): array {
		return array(
			'status'       => $status,
			'code'         => 0,
			'checked'      => time(),
			'version'      => '',
			'tag'          => '',
			'package'      => '',
			'digest'       => '',
			'size'         => 0,
			'notes'        => '',
			'requires'     => '',
			'requires_php' => '',
		);
	}

	/**
	 * A cached release with every key and type in place (an entry cached by an earlier version has no `requires` and
	 * `requires_php`: they read as empty).
	 *
	 * @param array<mixed> $cached Cached value.
	 * @return array<string, int|string>
	 * @phpstan-return Release
	 */
	private static function normalize( array $cached ): array {
		$release = self::empty_release( 'error' );
		foreach ( $release as $key => $default ) {
			if ( isset( $cached[ $key ] ) && is_scalar( $cached[ $key ] ) ) {
				$release[ $key ] = is_int( $default ) ? (int) $cached[ $key ] : (string) $cached[ $key ];
			}
		}
		return $release;
	}
}
