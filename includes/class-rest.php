<?php
/**
 * The Import screen's REST routes (namespace `flaghoist-log-import/v1`). Every route asks for `manage_options` on the
 * current site; nonces are core's (`wp_rest`, sent by api-fetch).
 *
 * - `sources` (GET): the sources whose runner is there, with their file types and the options that apply.
 * - `accounts` (GET): Flaghoist Log's accounts that a source can import onto, each with those sources.
 * - `jobs` (GET): every import of this site, with the bytes its folder holds (uploads whose preparation died are
 *   swept first, Job::sweep()). `jobs` (POST, multipart): prepares an import from an uploaded export (saved as
 *   `export.<ext>` in a new folder of its own, `owns_file` true) or, for those Sources::may_use_paths() allows, from a
 *   path on this server (Sources::allowed_path()), and answers with the dry run.
 * - `jobs/<id>` (GET): an import with its report (and its dry run while it waits to start); (DELETE): Job::remove(),
 *   which cancels an unfinished import, then deletes every file it holds, the uploaded export included. Timeline
 *   entries stay.
 * - `jobs/<id>/run` (POST): runs one step of about 20 seconds and answers with the summary (a paused import says until
 *   when). `jobs/<id>/cancel` (POST): stops an import and removes the pictures it copied that nothing uses. Both, and
 *   the delete, hold the job's lock (Job::lock(), shared with WP-CLI): two steps of one import never run together.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's REST routes.
 */
final class Rest {

	/** Namespace. */
	public const REST_NAMESPACE = 'flaghoist-log-import/v1';

	/** Seconds one step may import for (the runner stops after the post it is on). */
	public const BUDGET = 20;

	/** Seconds PHP may run a step for: well under the lock's timeout, so a step that dies frees its import first. */
	public const TIME_LIMIT = Job::LOCK_TIMEOUT - 60;

	/** Statuses of an import that has ended. */
	public const ENDED = array( 'done', 'failed', 'cancelled' );

	/** A job id in a route. */
	private const ID = '(?P<id>[a-f0-9]{16})';

	/**
	 * The options each built-in source takes (the runners' `$options`). A source added by another plugin gets none:
	 * its runner's defaults apply.
	 */
	private const SOURCE_OPTIONS = array(
		'bluesky'           => array( 'reposts' ),
		'x'                 => array( 'link_cards' ),
		'facebook'          => array( 'link_cards' ),
		'facebook_activity' => array( 'link_cards', 'timezone', 'before', 'page', 'update_text' ),
		'linkedin'          => array( 'link_cards', 'linkedin_pages' ),
		'mastodon'          => array( 'reposts', 'link_cards', 'include_direct' ),
		'friendica'         => array( 'reposts', 'link_cards' ),
	);

	/** Yes-or-no options and their value when not given. */
	private const FLAGS = array(
		'reposts'        => true,
		'link_cards'     => true,
		'linkedin_pages' => true,
		'update_text'    => false,
		'include_direct' => false,
	);

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$can = array( __CLASS__, 'can_manage' );
		$id  = array(
			'id' => array(
				'type'     => 'string',
				'pattern'  => '^[a-f0-9]{16}$',
				'required' => true,
			),
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/sources',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'list_sources' ),
					'permission_callback' => $can,
				),
				'schema' => array( __CLASS__, 'source_schema' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'list_accounts' ),
					'permission_callback' => $can,
				),
				'schema' => array( __CLASS__, 'account_schema' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/jobs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'list_jobs' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'prepare' ),
					'permission_callback' => $can,
					'args'                => self::prepare_args(),
				),
				'schema' => array( __CLASS__, 'job_schema' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/jobs/' . self::ID,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_job' ),
					'permission_callback' => $can,
					'args'                => $id,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'delete_job' ),
					'permission_callback' => $can,
					'args'                => $id,
				),
				'schema' => array( __CLASS__, 'job_schema' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/jobs/' . self::ID . '/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'run_step' ),
				'permission_callback' => $can,
				'args'                => $id,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/jobs/' . self::ID . '/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'cancel_job' ),
				'permission_callback' => $can,
				'args'                => $id,
			)
		);
	}

	/**
	 * Every route: the site's administrators.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return current_user_can( Admin::CAPABILITY );
	}

	// Schemas.

	/**
	 * The arguments of `jobs` (POST). Every value of a multipart request arrives as text: the schema turns it into its
	 * type. Missing account or source is answered by prepare() itself, with a clearer message (a request larger than
	 * PHP's post_max_size arrives empty).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function prepare_args(): array {
		$args = array(
			'account_id' => array(
				'description' => __( 'The Flaghoist Log account to import onto.', 'flaghoist-log-import' ),
				'type'        => 'integer',
				'minimum'     => 0,
				'default'     => 0,
			),
			'source'     => array(
				'description' => __( 'The source key.', 'flaghoist-log-import' ),
				'type'        => 'string',
				'pattern'     => '^([a-z0-9_]{1,30})?$',
				'default'     => '',
			),
			'path'       => array(
				'description' => __( 'A path on this server, instead of an upload.', 'flaghoist-log-import' ),
				'type'        => 'string',
				'maxLength'   => 4096,
				'default'     => '',
			),
			'timezone'   => array(
				'description' => __( 'Facebook Page (Activity log file): the named time zone of the browser that collected it.', 'flaghoist-log-import' ),
				'type'        => 'string',
				'maxLength'   => 64,
				'default'     => '',
			),
			'before'     => array(
				'description' => __( 'Facebook Page (Activity log file): only what was posted before this day (YYYY-MM-DD).', 'flaghoist-log-import' ),
				'type'        => 'string',
				'pattern'     => '^(\d{4}-\d{2}-\d{2})?$',
				'default'     => '',
			),
			'page'       => array(
				'description' => __( 'Facebook Page (Activity log file): the Page’s name as the file writes it, when it cannot be read from it.', 'flaghoist-log-import' ),
				'type'        => 'string',
				'maxLength'   => 200,
				'default'     => '',
			),
		);
		foreach ( self::FLAGS as $flag => $default ) {
			$args[ $flag ] = array(
				'type'    => 'boolean',
				'default' => $default,
			);
		}
		return $args;
	}

	/**
	 * A read-only property.
	 *
	 * @param string|list<string> $type        Type.
	 * @param string              $description Description.
	 * @return array<string, mixed>
	 */
	private static function read_only( $type, string $description ): array {
		return array(
			'description' => $description,
			'type'        => $type,
			'readonly'    => true,
		);
	}

	/**
	 * A source, as the form sees it.
	 *
	 * @return array<string, mixed>
	 */
	public static function source_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'flaghoist-log-import-source',
			'type'       => 'object',
			'properties' => array(
				'key'        => self::read_only( 'string', __( 'Source key.', 'flaghoist-log-import' ) ),
				'label'      => self::read_only( 'string', __( 'Source name.', 'flaghoist-log-import' ) ),
				'what'       => self::read_only( 'string', __( 'What it imports.', 'flaghoist-log-import' ) ),
				'file_help'  => self::read_only( 'string', __( 'Which file to give.', 'flaghoist-log-import' ) ),
				'extensions' => self::read_only( 'array', __( 'File extensions it takes.', 'flaghoist-log-import' ) ),
				'path'       => self::read_only( 'boolean', __( 'Whether a path on this server is accepted.', 'flaghoist-log-import' ) ),
				'options'    => self::read_only( 'array', __( 'The options that apply to it.', 'flaghoist-log-import' ) ),
			),
		);
	}

	/**
	 * An account, as the form sees it.
	 *
	 * @return array<string, mixed>
	 */
	public static function account_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'flaghoist-log-import-account',
			'type'       => 'object',
			'properties' => array(
				'id'      => self::read_only( 'integer', __( 'Account id.', 'flaghoist-log-import' ) ),
				'label'   => self::read_only( 'string', __( 'Network, account and handle.', 'flaghoist-log-import' ) ),
				'retired' => self::read_only( 'boolean', __( 'Whether the account is retired.', 'flaghoist-log-import' ) ),
				'sources' => self::read_only( 'array', __( 'The sources that can import onto it.', 'flaghoist-log-import' ) ),
			),
		);
	}

	/**
	 * An import.
	 *
	 * @return array<string, mixed>
	 */
	public static function job_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'flaghoist-log-import-job',
			'type'       => 'object',
			'properties' => array(
				'id'            => self::read_only( 'string', __( 'Import id.', 'flaghoist-log-import' ) ),
				'source'        => self::read_only( 'string', __( 'Source key.', 'flaghoist-log-import' ) ),
				'source_label'  => self::read_only( 'string', __( 'Source name.', 'flaghoist-log-import' ) ),
				'account_id'    => self::read_only( 'integer', __( 'Account id.', 'flaghoist-log-import' ) ),
				'account_label' => self::read_only( 'string', __( 'Account name.', 'flaghoist-log-import' ) ),
				'status'        => self::read_only( 'string', __( 'ready, running, paused, done, failed or cancelled.', 'flaghoist-log-import' ) ),
				'created'       => self::read_only( 'string', __( 'When it was prepared (ISO 8601, UTC).', 'flaghoist-log-import' ) ),
				'total'         => self::read_only( 'integer', __( 'Posts to go through.', 'flaghoist-log-import' ) ),
				'cursor'        => self::read_only( 'integer', __( 'Posts gone through.', 'flaghoist-log-import' ) ),
				'imported'      => self::read_only( 'integer', __( 'Posts imported.', 'flaghoist-log-import' ) ),
				'size'          => self::read_only( 'integer', __( 'Bytes its files take in the uploads folder.', 'flaghoist-log-import' ) ),
				'file'          => self::read_only( 'string', __( 'Name of the export file or folder.', 'flaghoist-log-import' ) ),
				'owns_file'     => self::read_only( 'boolean', __( 'Whether the export was uploaded (and is deleted with the import).', 'flaghoist-log-import' ) ),
			),
		);
	}

	// Sources and accounts.

	/**
	 * Sources whose runner is there.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function sources(): array {
		return array_filter( Sources::all(), static fn( array $source ): bool => class_exists( $source['runner'] ) );
	}

	/**
	 * GET sources.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_sources(): WP_REST_Response {
		$out = array();
		foreach ( self::sources() as $key => $source ) {
			$out[] = array(
				'key'        => (string) $key,
				'label'      => (string) $source['label'],
				'what'       => (string) $source['what'],
				'file_help'  => (string) $source['file_help'],
				'extensions' => array_values( (array) $source['extensions'] ),
				// A path on the server only for those who may give one (network administrators on a network).
				'path'       => (bool) $source['path'] && Sources::may_use_paths(),
				'options'    => self::SOURCE_OPTIONS[ $key ] ?? array(),
			);
		}
		return new WP_REST_Response( $out );
	}

	/**
	 * GET accounts: the accounts at least one source can import onto, retired ones last.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_accounts(): WP_REST_Response {
		$sources = self::sources();
		$out     = array();
		foreach ( Wall::accounts() as $account ) {
			$network = Wall::network_of( $account );
			if ( ! $network ) {
				continue;
			}
			$keys = array_values( array_filter( Sources::for_network( $network ), static fn( string $key ): bool => isset( $sources[ $key ] ) ) );
			if ( ! $keys ) {
				continue;
			}
			$out[] = array(
				'id'      => (int) $account['id'],
				'label'   => self::account_label( $account ),
				'retired' => ! empty( $account['retired'] ),
				'sources' => $keys,
			);
		}
		return new WP_REST_Response( $out );
	}

	/**
	 * An account's name for a list: "Network: Account (@handle)", "(retired)" added.
	 *
	 * @param array<string, mixed> $account Account (Wall::account()).
	 * @return string
	 */
	public static function account_label( array $account ): string {
		$label   = (string) ( $account['label'] ?? '' );
		$network = (string) ( $account['network_label'] ?? '' );
		if ( '' !== $network ) {
			/* translators: 1: network name, 2: account name. */
			$label = sprintf( _x( '%1$s: %2$s', 'network and account', 'flaghoist-log-import' ), $network, $label );
		}
		$handle = ltrim( trim( (string) ( $account['handle'] ?? '' ) ), '@' );
		if ( '' !== $handle && ! preg_match( '/[\s\/]/', $handle ) ) {
			/* translators: 1: account name, 2: its handle (@name). */
			$label = sprintf( _x( '%1$s (%2$s)', 'account and handle', 'flaghoist-log-import' ), $label, '@' . $handle );
		}
		if ( ! empty( $account['retired'] ) ) {
			/* translators: %s: account name. */
			$label = sprintf( __( '%s (retired)', 'flaghoist-log-import' ), $label );
		}
		return $label;
	}

	// Jobs.

	/**
	 * GET jobs.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_jobs(): WP_REST_Response {
		// An upload whose preparation died (memory, time) has no job to list it: it goes after an hour.
		Job::sweep();
		$out = array();
		foreach ( Job::all() as $job ) {
			$out[] = self::job_row( $job['id'], $job['state'] );
		}
		return new WP_REST_Response( $out );
	}

	/**
	 * An import as the screen lists it.
	 *
	 * @param string       $id    Job id.
	 * @param array<mixed> $state State.
	 * @return array<string, mixed>
	 */
	public static function job_row( string $id, array $state ): array {
		$key     = (string) ( $state['source'] ?? '' );
		$source  = '' !== $key ? Sources::get( $key ) : null;
		$account = Wall::account( (int) ( $state['account_id'] ?? 0 ) );
		$stats   = (array) ( $state['stats'] ?? array() );
		$file    = (string) ( $state['file'] ?? '' );
		return array(
			'id'            => $id,
			'source'        => $key,
			'source_label'  => $source ? $source['label'] : $key,
			'account_id'    => (int) ( $state['account_id'] ?? 0 ),
			'account_label' => $account ? self::account_label( $account ) : '',
			'status'        => (string) ( $state['status'] ?? '' ),
			'created'       => gmdate( 'Y-m-d\TH:i:s\Z', (int) ( $state['created'] ?? 0 ) ),
			'total'         => self::total( $id, $state ),
			'cursor'        => (int) ( $state['cursor'] ?? 0 ),
			'imported'      => (int) ( $stats['imported'] ?? 0 ),
			'size'          => self::size( $id, $state ),
			'file'          => '' !== $file ? wp_basename( $file ) : '',
			'owns_file'     => ! empty( $state['owns_file'] ),
		);
	}

	/**
	 * Posts an import goes through: stored in its state when it is prepared; counted from its queue for a job whose
	 * runner did not store it.
	 *
	 * @param string       $id    Job id.
	 * @param array<mixed> $state State.
	 * @return int
	 */
	public static function total( string $id, array $state ): int {
		if ( isset( $state['total'] ) ) {
			return (int) $state['total'];
		}
		$queue = Job::read( $id, 'queue' ) ?? array();
		return count( (array) ( $queue['items'] ?? array() ) );
	}

	/**
	 * Bytes an import takes in the uploads folder: its folder, and the folder of its uploaded export.
	 *
	 * @param string       $id    Job id.
	 * @param array<mixed> $state State.
	 * @return int
	 */
	public static function size( string $id, array $state ): int {
		$upload = Job::upload_folder( $id, $state );
		return Job::size( $id ) + ( '' !== $upload ? Job::size( $upload ) : 0 );
	}


	/**
	 * POST jobs: prepares an import, then answers with its dry run. Nothing is imported yet.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function prepare( WP_REST_Request $request ) {
		$account_id = (int) $request->get_param( 'account_id' );
		$key        = (string) $request->get_param( 'source' );
		$path       = trim( (string) $request->get_param( 'path' ) );
		$files      = $request->get_file_params();
		$upload     = isset( $files['export'] ) && is_array( $files['export'] ) ? $files['export'] : null;

		if ( $account_id < 1 && '' === $key && null === $upload && (int) $request->get_header( 'content_length' ) > 0 ) {
			// PHP drops a request larger than post_max_size: nothing arrives but its length.
			return self::too_large();
		}
		$account = Wall::account( $account_id );
		if ( ! $account ) {
			return new WP_Error( 'flaghoist_log_import_account', __( 'Choose the account the posts belong to.', 'flaghoist-log-import' ), array( 'status' => 400 ) );
		}
		$source = '' !== $key ? ( self::sources()[ $key ] ?? null ) : null;
		if ( ! $source ) {
			return new WP_Error( 'flaghoist_log_import_source', __( 'Choose what you are importing from.', 'flaghoist-log-import' ), array( 'status' => 400 ) );
		}
		$network = Wall::network_of( $account );
		if ( ! $network || ! Sources::accepts( $source, $network ) ) {
			return new WP_Error(
				'flaghoist_log_import_account',
				/* translators: %s: source name. */
				sprintf( __( 'That account cannot take a %s import: its network’s protocol does not match. Bluesky, LinkedIn, Facebook and the Fediverse need a network with that protocol, X / Twitter one with the protocol “Other”.', 'flaghoist-log-import' ), $source['label'] ),
				array( 'status' => 400 )
			);
		}
		$options = self::options( $request, $key );

		if ( '' !== $path ) {
			$real = self::server_path( $path, $source );
			if ( is_wp_error( $real ) ) {
				return $real;
			}
			return self::prepare_job( $source['runner'], $real, $account_id, $options, '' );
		}

		$saved = self::save_upload( $upload, $source );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return self::prepare_job( $source['runner'], $saved['file'], $account_id, $options, $saved['folder'] );
	}

	/**
	 * Prepares the job, then reads its dry run. On failure nothing stays: neither the job nor the uploaded export.
	 *
	 * @param class-string         $runner     Runner.
	 * @param string               $file       Export path.
	 * @param int                  $account_id Account id.
	 * @param array<string, mixed> $options    Options.
	 * @param string               $upload     Id of the uploaded export's folder ('' for a server path).
	 * @return WP_REST_Response|WP_Error
	 */
	private static function prepare_job( string $runner, string $file, int $account_id, array $options, string $upload ) {
		$id = $runner::prepare( $file, $account_id, '' !== $upload, $options );
		if ( ! is_string( $id ) || ! Job::valid_id( $id ) ) {
			if ( '' !== $upload ) {
				Job::delete( $upload );
			}
			return is_wp_error( $id ) ? self::error( $id ) : new WP_Error( 'flaghoist_log_import_prepare', __( 'The import could not be prepared.', 'flaghoist-log-import' ), array( 'status' => 500 ) );
		}
		// The total, once: the list and each step then never decode the queue to count it.
		$state = Job::read( $id, 'state' ) ?? array();
		if ( $state && ! isset( $state['total'] ) ) {
			$state['total'] = self::total( $id, $state );
			Job::write( $id, 'state', $state );
		}
		$report = $runner::dry_run( $id );
		if ( ! is_array( $report ) ) {
			Job::delete( $id );
			if ( '' !== $upload ) {
				Job::delete( $upload );
			}
			return is_wp_error( $report ) ? self::error( $report ) : new WP_Error( 'flaghoist_log_import_prepare', __( 'The file could not be read.', 'flaghoist-log-import' ), array( 'status' => 500 ) );
		}
		$state    = Job::read( $id, 'state' ) ?? array();
		$response = new WP_REST_Response(
			array(
				'job'    => self::job_row( $id, $state ),
				'report' => $report,
			),
			201
		);
		return $response;
	}

	/**
	 * The options that apply to a source, checked.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $key     Source key.
	 * @return array<string, mixed>
	 */
	private static function options( WP_REST_Request $request, string $key ): array {
		$options = array();
		foreach ( self::SOURCE_OPTIONS[ $key ] ?? array() as $name ) {
			if ( isset( self::FLAGS[ $name ] ) ) {
				$options[ $name ] = (bool) $request->get_param( $name );
				continue;
			}
			$value = sanitize_text_field( (string) $request->get_param( $name ) );
			// Only a named zone: "UTC+2" style offsets know no summer time.
			if ( 'timezone' === $name && ! in_array( $value, timezone_identifiers_list(), true ) ) {
				$value = '';
			}
			if ( 'before' === $name && '' !== $value ) {
				$day   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
				$value = $day && $day->format( 'Y-m-d' ) === $value ? $value : '';
			}
			$options[ $name ] = $value;
		}
		return $options;
	}

	/**
	 * A path given for a source, checked: inside the folders an import may read, and a file of the source's type (or
	 * a folder: unzipped archives).
	 *
	 * @param string               $path   Path.
	 * @param array<string, mixed> $source Source.
	 * @return string|WP_Error The real path.
	 */
	private static function server_path( string $path, array $source ) {
		if ( ! Sources::may_use_paths() ) {
			return new WP_Error( 'flaghoist_log_import_path', __( 'Only network administrators can import from a path on the server: upload the file.', 'flaghoist-log-import' ), array( 'status' => 403 ) );
		}
		if ( empty( $source['path'] ) ) {
			return new WP_Error( 'flaghoist_log_import_path', __( 'A path on the server is not offered for this source: upload the file.', 'flaghoist-log-import' ), array( 'status' => 400 ) );
		}
		$real = Sources::allowed_path( $path );
		if ( is_wp_error( $real ) ) {
			return self::error( $real );
		}
		if ( is_file( $real ) && ! in_array( strtolower( pathinfo( $real, PATHINFO_EXTENSION ) ), (array) $source['extensions'], true ) ) {
			return self::wrong_type( $source );
		}
		return $real;
	}

	/**
	 * Saves an uploaded export in a new folder of its own (an unguessable name, an index file). Checked: an upload
	 * that really arrived, the extension against the source's list, the real size against the server's limit. The
	 * type the browser claims is never read.
	 *
	 * @param array<string, mixed>|null $upload The `export` entry of $_FILES.
	 * @param array<string, mixed>      $source Source.
	 * @return array{file: string, folder: string}|WP_Error
	 */
	private static function save_upload( ?array $upload, array $source ) {
		$error = null === $upload ? UPLOAD_ERR_NO_FILE : (int) ( $upload['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			return self::too_large();
		}
		if ( UPLOAD_ERR_NO_FILE === $error || null === $upload ) {
			return new WP_Error( 'flaghoist_log_import_upload', __( 'Choose the export file to upload.', 'flaghoist-log-import' ), array( 'status' => 400 ) );
		}
		if ( UPLOAD_ERR_OK !== $error ) {
			return new WP_Error( 'flaghoist_log_import_upload', __( 'The file did not arrive whole. Try again.', 'flaghoist-log-import' ), array( 'status' => 400 ) );
		}
		$name      = wp_basename( (string) ( $upload['name'] ?? '' ) );
		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( '' === $extension || ! in_array( $extension, (array) $source['extensions'], true ) ) {
			return self::wrong_type( $source );
		}
		$tmp = (string) ( $upload['tmp_name'] ?? '' );
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return new WP_Error( 'flaghoist_log_import_upload', __( 'That is not a file uploaded with this request.', 'flaghoist-log-import' ), array( 'status' => 400 ) );
		}
		$size = (int) filesize( $tmp );
		if ( $size < 1 ) {
			return new WP_Error( 'flaghoist_log_import_upload', __( 'That file is empty.', 'flaghoist-log-import' ), array( 'status' => 400 ) );
		}
		if ( $size > (int) wp_max_upload_size() ) {
			return self::too_large();
		}

		$folder = Job::create();
		if ( is_wp_error( $folder ) ) {
			return self::error( $folder );
		}
		$file = Job::dir( $folder ) . '/' . self::upload_name( $extension );
		if ( ! move_uploaded_file( $tmp, $file ) ) {
			Job::delete( $folder );
			return new WP_Error( 'flaghoist_log_import_upload', __( 'The file could not be saved in the uploads folder.', 'flaghoist-log-import' ), array( 'status' => 500 ) );
		}
		// The permissions core gives an uploaded file (wp_handle_upload()).
		$stat = stat( dirname( $file ) );
		if ( is_array( $stat ) ) {
			chmod( $file, $stat['mode'] & 0000666 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- as core does for uploads.
		}
		return array(
			'file'   => $file,
			'folder' => $folder,
		);
	}

	/**
	 * The name an uploaded export is saved under: `export.<ext>`. The person's file name is not needed, and a double
	 * extension (`shell.php.zip`) never reaches the disk, where some Apache set-ups would run it.
	 *
	 * @param string $extension Extension, already checked against the source's list.
	 * @return string
	 */
	public static function upload_name( string $extension ): string {
		return 'export.' . $extension;
	}

	/**
	 * The error of a file of the wrong type.
	 *
	 * @param array<string, mixed> $source Source.
	 * @return WP_Error
	 */
	private static function wrong_type( array $source ): WP_Error {
		return new WP_Error(
			'flaghoist_log_import_upload',
			/* translators: 1: source name, 2: which file to give. */
			sprintf( __( 'That is not a %1$s export file. Choose %2$s.', 'flaghoist-log-import' ), (string) $source['label'], (string) $source['file_help'] ),
			array( 'status' => 400 )
		);
	}

	/**
	 * The error of a file larger than the server takes.
	 *
	 * @return WP_Error
	 */
	private static function too_large(): WP_Error {
		$limit = size_format( wp_max_upload_size() );
		if ( Sources::may_use_paths() ) {
			/* translators: %s: the server's upload size limit, such as 64 MB. */
			$message = __( 'That file is larger than this server accepts (%s). Copy it to the server and give its path instead, or use the command line.', 'flaghoist-log-import' );
		} else {
			/* translators: %s: the server's upload size limit, such as 64 MB. */
			$message = __( 'That file is larger than this server accepts (%s). A network administrator can import it from the server or with the command line.', 'flaghoist-log-import' );
		}
		return new WP_Error( 'flaghoist_log_import_too_large', sprintf( $message, $limit ), array( 'status' => 413 ) );
	}


	/**
	 * A job's state and runner, or why not.
	 *
	 * @param string $id Job id.
	 * @return array{0: array<mixed>, 1: class-string}|WP_Error
	 */
	private static function job( string $id ) {
		$state  = Job::valid_id( $id ) ? Job::read( $id, 'state' ) : null;
		$runner = $state ? Sources::runner_for_job( $id ) : null;
		if ( ! $state || ! $runner || ! class_exists( $runner ) ) {
			return new WP_Error( 'flaghoist_log_import_job', __( 'That import was not found.', 'flaghoist-log-import' ), array( 'status' => 404 ) );
		}
		return array( $state, $runner );
	}

	/**
	 * A job's summary, by its runner.
	 *
	 * @param string       $id     Job id.
	 * @param array<mixed> $state  State.
	 * @param class-string $runner Runner.
	 * @return array<string, mixed>
	 */
	private static function summary( string $id, array $state, string $runner ): array {
		return self::with_wait( (array) $runner::summary( $state, Job::read( $id, 'queue' ) ?? array() ) );
	}

	/**
	 * A summary with the seconds a paused import waits, by the server's clock (the browser's may differ).
	 *
	 * @param array<mixed> $summary Summary.
	 * @return array<mixed>
	 */
	private static function with_wait( array $summary ): array {
		$until                  = (int) ( $summary['paused_until'] ?? 0 );
		$summary['retry_after'] = 'paused' === ( $summary['status'] ?? '' ) ? max( 0, $until - time() ) : 0;
		return $summary;
	}

	/**
	 * GET jobs/<id>: the import, its summary, and its dry run while it waits to start.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_job( WP_REST_Request $request ) {
		$id  = (string) $request['id'];
		$job = self::job( $id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		[ $state, $runner ] = $job;
		$report             = null;
		if ( 'ready' === ( $state['status'] ?? '' ) ) {
			$report = $runner::dry_run( $id );
			if ( is_wp_error( $report ) ) {
				return self::error( $report );
			}
		}
		return new WP_REST_Response(
			array(
				'job'     => self::job_row( $id, $state ),
				'summary' => self::summary( $id, $state, $runner ),
				'report'  => $report,
			)
		);
	}

	/**
	 * POST jobs/<id>/run: one step, then the summary. An ended import is not run again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function run_step( WP_REST_Request $request ) {
		$id  = (string) $request['id'];
		$job = self::job( $id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		[ $state, $runner ] = $job;
		if ( in_array( $state['status'] ?? '', self::ENDED, true ) ) {
			return new WP_REST_Response( self::summary( $id, $state, $runner ) );
		}
		if ( ! Job::lock( $id ) ) {
			return self::busy();
		}
		try {
			// A closed tab must not stop a step half way; a step can include slow downloads.
			ignore_user_abort( true );
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( self::TIME_LIMIT ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- the step itself stops after BUDGET seconds.
			}
			$result = $runner::run( $id, self::BUDGET, false );
		} finally {
			Job::unlock( $id );
		}
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		// The runner answers with its summary: the queue is not read again to count it.
		if ( is_array( $result ) && isset( $result['status'] ) ) {
			return new WP_REST_Response( self::with_wait( $result ) );
		}
		$state = Job::read( $id, 'state' ) ?? $state;
		return new WP_REST_Response( self::summary( $id, $state, $runner ) );
	}

	/**
	 * POST jobs/<id>/cancel.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel_job( WP_REST_Request $request ) {
		$id  = (string) $request['id'];
		$job = self::job( $id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		[ $state, $runner ] = $job;
		if ( ! Job::lock( $id ) ) {
			return self::busy();
		}
		try {
			$result = in_array( $state['status'] ?? '', self::ENDED, true ) ? array() : $runner::cancel( $id );
		} finally {
			Job::unlock( $id );
		}
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		$removed = is_array( $result ) ? (int) ( $result['removed_pictures'] ?? 0 ) : 0;
		$state   = Job::read( $id, 'state' ) ?? $state;
		return new WP_REST_Response(
			array(
				'job'              => self::job_row( $id, $state ),
				'summary'          => self::summary( $id, $state, $runner ),
				'removed_pictures' => $removed,
			)
		);
	}

	/**
	 * DELETE jobs/<id>: Job::remove(), as WP-CLI does: an unfinished import is cancelled first (the pictures it copied
	 * that nothing uses go), then its folder and its uploaded export. Timeline entries stay.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_job( WP_REST_Request $request ) {
		$id     = (string) $request['id'];
		$result = Job::remove( $id );
		if ( is_wp_error( $result ) ) {
			$status = match ( $result->get_error_code() ) {
				'flaghoist_log_import_job'  => 404,
				'flaghoist_log_import_busy' => 409,
				default                     => 500,
			};
			$result->add_data( array( 'status' => $status ) );
			return $result;
		}
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * The answer while a step runs.
	 *
	 * @return WP_Error
	 */
	private static function busy(): WP_Error {
		return new WP_Error( 'flaghoist_log_import_busy', __( 'A step of this import is running (in another tab?). Try again in a minute.', 'flaghoist-log-import' ), array( 'status' => 409 ) );
	}

	/**
	 * An error with an HTTP status: 404 for an import not found, 400 otherwise.
	 *
	 * @param WP_Error $error Error.
	 * @return WP_Error
	 */
	public static function error( WP_Error $error ): WP_Error {
		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['status'] ) ) {
			return $error;
		}
		$status = 'flaghoist_log_import_job' === $error->get_error_code() ? 404 : 400;
		$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'status' => $status ) ) );
		return $error;
	}
}
