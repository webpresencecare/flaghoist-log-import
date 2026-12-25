<?php
/**
 * An import job: a folder `uploads/flaghoist-log-import/<16 hex>/` with an empty `index.php`, holding
 *
 * - `queue.json`: what to import, fixed when the job is prepared;
 * - `state.json`: source, account, options, cursor, counters, notes and problems, the pictures it copied;
 * - `cache.json`: what was fetched from the web (pictures stored, originals looked up), so a resume never asks twice;
 * - the uploaded export, when the job owns it.
 *
 * Everything stays until the person deletes the job: the Import screen warns that these files hold private data in the
 * uploads folder, which the web server can serve if an address is guessed. What protects them is the folder's random
 * name (64 bits) and the empty `index.php` (no listing). The `.htaccess` written here is an extra that not every server
 * reads: which ones, and the rule for each server, are in docs/user/getting-started.md, Server configuration.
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
 * Job folders and files.
 */
final class Job {

	/** Most entries kept in one of the state's lists (notes, problems); more are only counted. */
	public const MAX_LISTED = 2000;

	/** Files a job may hold besides the export. */
	private const FILES = array( 'state', 'queue', 'cache' );

	/**
	 * The folder of every job on this site.
	 *
	 * @return string
	 */
	public static function base_dir(): string {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( (string) $uploads['basedir'] ) . 'flaghoist-log-import';
	}

	/**
	 * Whether a job id has the right shape (16 hexadecimal characters).
	 *
	 * @param mixed $id Id.
	 * @return bool
	 */
	public static function valid_id( $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/^[a-f0-9]{16}$/', $id );
	}

	/**
	 * A job's folder ('' for a bad id).
	 *
	 * @param string $id Job id.
	 * @return string
	 */
	public static function dir( string $id ): string {
		return self::valid_id( $id ) ? self::base_dir() . '/' . $id : '';
	}

	/**
	 * Creates an empty job folder.
	 *
	 * @return string|WP_Error Job id.
	 */
	public static function create() {
		$id  = bin2hex( random_bytes( 8 ) );
		$dir = self::dir( $id );
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'flaghoist_log_import_dir', __( 'The import folder could not be created in the uploads folder.', 'flaghoist-log-import' ) );
		}
		// Nothing here is meant to be browsed: an index file stops a folder listing and the id cannot be guessed. This is
		// the real protection.
		foreach ( array( self::base_dir(), $dir ) as $folder ) {
			if ( ! file_exists( $folder . '/index.php' ) ) {
				Files::write( $folder . '/index.php', "<?php\n// Silence is golden.\n" );
			}
		}
		// An extra, where the server reads it (docs/user/getting-started.md, Server configuration).
		$htaccess = self::base_dir() . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			Files::write( $htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		return $id;
	}

	/**
	 * Reads one of a job's files.
	 *
	 * @param string $id   Job id.
	 * @param string $name state, queue or cache.
	 * @return array<mixed>|null
	 */
	public static function read( string $id, string $name ): ?array {
		$dir = self::dir( $id );
		if ( '' === $dir || ! in_array( $name, self::FILES, true ) || ! is_readable( "$dir/$name.json" ) ) {
			return null;
		}
		$data = json_decode( (string) Files::read( "$dir/$name.json" ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Writes one of a job's files atomically.
	 *
	 * @param string       $id   Job id.
	 * @param string       $name state, queue or cache.
	 * @param array<mixed> $data Data.
	 * @return bool
	 */
	public static function write( string $id, string $name, array $data ): bool {
		$dir = self::dir( $id );
		if ( '' === $dir || ! in_array( $name, self::FILES, true ) || ! is_dir( $dir ) ) {
			return false;
		}
		$tmp = "$dir/$name.json.tmp";
		if ( ! Files::write( $tmp, (string) wp_json_encode( $data ) ) ) {
			return false;
		}
		return rename( $tmp, "$dir/$name.json" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- an atomic replace; WP_Filesystem has none.
	}

	/**
	 * Adds an entry to one of the state's lists (notes, problems), counting what goes past MAX_LISTED.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $which List.
	 * @param array<string, mixed> $entry Entry.
	 * @return void
	 */
	public static function add( array &$state, string $which, array $entry ): void {
		if ( ! isset( $state[ $which ] ) || ! is_array( $state[ $which ] ) ) {
			$state[ $which ] = array();
		}
		if ( count( $state[ $which ] ) < self::MAX_LISTED ) {
			$state[ $which ][] = $entry;
		} else {
			$state[ $which . '_dropped' ] = (int) ( $state[ $which . '_dropped' ] ?? 0 ) + 1;
		}
	}

	/**
	 * Every job of this site, newest first.
	 *
	 * @return list<array{id: string, state: array<mixed>}>
	 */
	public static function all(): array {
		$dirs = glob( self::base_dir() . '/*', GLOB_ONLYDIR );
		$out  = array();
		foreach ( is_array( $dirs ) ? $dirs : array() as $dir ) {
			$id    = basename( $dir );
			$state = self::valid_id( $id ) ? self::read( $id, 'state' ) : null;
			if ( $state ) {
				$out[] = array(
					'id'    => $id,
					'state' => $state,
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => (int) ( $b['state']['created'] ?? 0 ) <=> (int) ( $a['state']['created'] ?? 0 ) );
		return $out;
	}

	/**
	 * Bytes a job's folder holds (for the warning).
	 *
	 * @param string $id Job id.
	 * @return int
	 */
	public static function size( string $id ): int {
		$dir   = self::dir( $id );
		$files = '' !== $dir ? glob( "$dir/*" ) : false;
		$total = 0;
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			$total += is_file( $file ) ? (int) filesize( $file ) : 0;
		}
		return $total;
	}

	/**
	 * The folder an uploaded export was saved in, when the job owns it and it is another folder of the importer's own
	 * (the Import screen saves the upload before the source prepares its job): '' otherwise.
	 *
	 * @param string               $id    Job id.
	 * @param array<string, mixed> $state Its state.
	 * @return string The upload folder's id.
	 */
	public static function upload_folder( string $id, array $state ): string {
		$file = (string) ( $state['file'] ?? '' );
		if ( empty( $state['owns_file'] ) || '' === $file ) {
			return '';
		}
		$folder = basename( dirname( $file ) );
		if ( $folder === $id || ! self::valid_id( $folder ) || self::dir( $folder ) !== dirname( $file ) || null !== self::read( $folder, 'state' ) ) {
			return '';
		}
		return $folder;
	}

	/**
	 * Deletes a job's folder and every file in it, with the uploaded export the job owns (and the folder it was saved
	 * in, when that is another of the importer's folders without a job of its own). Entries already imported stay.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	public static function delete( string $id ): bool {
		$dir = self::dir( $id );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return false;
		}
		$state  = self::read( $id, 'state' );
		$upload = $state ? self::upload_folder( $id, $state ) : '';
		if ( '' !== $upload ) {
			self::delete( $upload );
		}
		$files = glob( "$dir/{,.}*", GLOB_BRACE );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		return Files::direct()->rmdir( $dir );
	}

	/** How long a step's lock holds when its step dies without releasing it, in seconds. */
	public const LOCK_TIMEOUT = 300;

	/**
	 * The lock name of a job (an option `<name>.lock`, taken with core's atomic INSERT IGNORE).
	 *
	 * @param string $id Job id.
	 * @return string
	 */
	private static function lock_name( string $id ): string {
		return 'flaghoist_log_import_' . $id;
	}

	/**
	 * Takes a job's lock: one step at a time, from the screen or WP-CLI. False when a step holds it.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	public static function lock( string $id ): bool {
		if ( ! self::valid_id( $id ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		return \WP_Upgrader::create_lock( self::lock_name( $id ), self::LOCK_TIMEOUT );
	}

	/**
	 * Releases a job's lock.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	public static function unlock( string $id ): void {
		if ( self::valid_id( $id ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			\WP_Upgrader::release_lock( self::lock_name( $id ) );
		}
	}

	/**
	 * Whether a step of a job holds its lock now.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	public static function locked( string $id ): bool {
		$since = (int) get_option( self::lock_name( $id ) . '.lock', 0 );
		return $since > 0 && $since > time() - self::LOCK_TIMEOUT;
	}

	/**
	 * Removes a job for good, as the screen and WP-CLI both do: an unfinished one is cancelled first (pictures nothing
	 * uses go), then its folder and its uploaded export. Entries already imported stay.
	 *
	 * @param string $id Job id.
	 * @return true|WP_Error flaghoist_log_import_job (not found), _busy (a step is running), _delete (files remain).
	 */
	public static function remove( string $id ) {
		$state = self::read( $id, 'state' );
		if ( ! $state && ( '' === self::dir( $id ) || ! is_dir( self::dir( $id ) ) ) ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		if ( ! self::lock( $id ) ) {
			return new WP_Error( 'flaghoist_log_import_busy', __( 'A step of this import is running. Try again in a moment.', 'flaghoist-log-import' ) );
		}
		try {
			if ( $state && ! in_array( $state['status'] ?? '', array( 'done', 'cancelled', 'failed' ), true ) ) {
				$runner = Sources::runner_for_job( $id );
				if ( $runner ) {
					$runner::cancel( $id );
				} else {
					self::cancel( $id );
				}
			}
			$upload = $state ? self::upload_folder( $id, $state ) : '';
			self::delete( $id );
			if ( is_dir( self::dir( $id ) ) || ( '' !== $upload && is_dir( self::dir( $upload ) ) ) ) {
				return new WP_Error( 'flaghoist_log_import_delete', __( 'Some of the import’s files could not be deleted. Check the permissions of the uploads folder.', 'flaghoist-log-import' ) );
			}
			return true;
		} finally {
			self::unlock( $id );
		}
	}

	/**
	 * Deletes the importer's folders that are not jobs and are older than an hour (an upload whose preparation died):
	 * exports are private, and nothing would ever list them.
	 *
	 * @return int Folders removed.
	 */
	public static function sweep(): int {
		$folders = glob( self::base_dir() . '/*', GLOB_ONLYDIR );
		$named   = array();
		foreach ( self::all() as $job ) {
			$upload = self::upload_folder( $job['id'], $job['state'] );
			if ( '' !== $upload ) {
				$named[ $upload ] = true;
			}
		}
		$removed = 0;
		foreach ( is_array( $folders ) ? $folders : array() as $folder ) {
			$id = basename( $folder );
			if ( ! self::valid_id( $id ) || isset( $named[ $id ] ) || null !== self::read( $id, 'state' ) || (int) filemtime( $folder ) > time() - HOUR_IN_SECONDS ) {
				continue;
			}
			if ( self::delete( $id ) ) {
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * Stops a job and removes the pictures it copied that nothing uses. Entries already imported stay; the job's files
	 * stay until the job is deleted.
	 *
	 * @param string $id Job id.
	 * @return array{removed_pictures: int}|WP_Error
	 */
	public static function cancel( string $id ) {
		$state = self::read( $id, 'state' );
		if ( ! $state ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		$removed         = Wall::delete_unused_pictures( array_unique( array_map( 'intval', (array) ( $state['attachments'] ?? array() ) ) ) );
		$state['status'] = 'cancelled';
		self::write( $id, 'state', $state );
		return array( 'removed_pictures' => count( $removed ) );
	}

	/**
	 * A job's report: counts, notes, problems, pause.
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $queue Queue.
	 * @return array<string, mixed>
	 */
	public static function summary( array $state, array $queue ): array {
		return array(
			'id'           => (string) ( $state['id'] ?? '' ),
			'source'       => (string) ( $state['source'] ?? '' ),
			'status'       => (string) ( $state['status'] ?? '' ),
			'total'        => count( (array) ( $queue['items'] ?? array() ) ),
			'cursor'       => (int) ( $state['cursor'] ?? 0 ),
			'stats'        => (array) ( $state['stats'] ?? array() ),
			'problems'     => (array) ( $state['problems'] ?? array() ),
			'notes'        => (array) ( $state['notes'] ?? array() ),
			'paused_until' => (int) ( $state['paused_until'] ?? 0 ),
			'pause_reason' => (string) ( $state['pause_reason'] ?? '' ),
			'error'        => (string) ( $state['error'] ?? '' ),
		);
	}
}
