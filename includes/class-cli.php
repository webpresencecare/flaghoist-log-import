<?php
/**
 * WP-CLI: `wp flaghoist-log-import run <path> --account=<id> [--source=<key>]`, `resume`, `cancel`, `delete`, `jobs`,
 * `facebook-links`. For large exports, which the Import screen would take long to upload.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use DateTimeZone;
use Exception;
use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The commands.
 */
final class Cli {

	/**
	 * Registers the commands when WP-CLI runs.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'flaghoist-log-import', self::class );
		}
	}

	/**
	 * Imports an export file (or folder) on this server onto an account's timeline. Shows the dry run first and asks.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : The export: a file or folder inside the folder that holds WordPress's folder, or inside the uploads folder.
	 *
	 * --account=<id>
	 * : The Flaghoist Log account the posts belong to (Flaghoist, Log settings, Accounts).
	 *
	 * [--source=<key>]
	 * : bluesky, linkedin, facebook, facebook_activity, mastodon, friendica or x. Default: the one the account's network takes.
	 *
	 * [--dry-run]
	 * : Only show what would be imported.
	 *
	 * [--yes]
	 * : Do not ask before importing.
	 *
	 * [--[no-]reposts]
	 * : Import reposts (default). --no-reposts leaves them out.
	 *
	 * [--[no-]link-cards]
	 * : Build link cards (default). --no-link-cards builds none.
	 *
	 * [--[no-]linkedin-pages]
	 * : LinkedIn: read the public post pages (default). --no-linkedin-pages does not.
	 *
	 * [--timezone=<zone>]
	 * : The time zone the export's dates are in, when it gives none (for example Europe/Paris).
	 *
	 * [--before=<date>]
	 * : Only posts before this date (YYYY-MM-DD).
	 *
	 * [--page=<name>]
	 * : Facebook Page activity: the Page's name as in the file.
	 *
	 * [--update-text]
	 * : Update the text of entries already imported (not those edited by hand).
	 *
	 * [--include-direct]
	 * : Mastodon: import direct messages too (as private entries).
	 *
	 * ## EXAMPLES
	 *
	 *     wp flaghoist-log-import run /path/to/archive.zip --account=12 --dry-run
	 *     wp flaghoist-log-import run /path/to/twitter --account=15 --source=x --yes
	 *
	 * @param array<int, string>         $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return void
	 */
	public function run( array $args, array $assoc_args ): void {
		$account_id = (int) ( $assoc_args['account'] ?? 0 );
		$account    = Wall::account( $account_id );
		$network    = $account ? Wall::network_of( $account ) : null;
		if ( ! $account || ! $network ) {
			WP_CLI::error( __( 'Give --account=<id> of an account of Flaghoist Log.', 'flaghoist-log-import' ) );
		}
		$chosen = (string) ( $assoc_args['source'] ?? '' );
		$source = '' !== $chosen ? Sources::get( $chosen ) : Sources::for_publisher( (string) $network['publisher'] );
		if ( ! $source ) {
			WP_CLI::error(
				'' !== $chosen
					? __( 'Unknown --source. Use bluesky, linkedin, facebook, facebook_activity, mastodon, friendica or x.', 'flaghoist-log-import' )
					: __( 'That account’s network has no importer of its own: add --source=x for an X / Twitter archive.', 'flaghoist-log-import' )
			);
		}
		if ( ! Sources::accepts( $source, $network ) ) {
			/* translators: %s: source name, for example Bluesky. */
			WP_CLI::error( sprintf( __( 'That account cannot take a %s import: its network’s protocol does not match.', 'flaghoist-log-import' ), $source['label'] ) );
		}
		$path = Sources::allowed_path( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $path ) ) {
			WP_CLI::error( $path->get_error_message() );
		}
		$runner = $source['runner'];
		$id     = $runner::prepare(
			$path,
			$account_id,
			false,
			array(
				'reposts'        => self::flag( $assoc_args, 'reposts' ),
				'link_cards'     => self::flag( $assoc_args, 'link-cards' ),
				'linkedin_pages' => self::flag( $assoc_args, 'linkedin-pages' ),
				'timezone'       => (string) ( $assoc_args['timezone'] ?? '' ),
				'before'         => (string) ( $assoc_args['before'] ?? '' ),
				'page'           => (string) ( $assoc_args['page'] ?? '' ),
				'update_text'    => ! empty( $assoc_args['update-text'] ),
				'include_direct' => ! empty( $assoc_args['include-direct'] ),
			)
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		$report = $runner::dry_run( $id );
		if ( is_wp_error( $report ) ) {
			Job::delete( $id );
			WP_CLI::error( $report->get_error_message() );
		}
		$this->print_report( $report );
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			Job::delete( $id );
			WP_CLI::success( __( 'Dry run only: nothing was imported.', 'flaghoist-log-import' ) );
			return;
		}
		if ( empty( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( __( 'Import these posts onto the timeline?', 'flaghoist-log-import' ) );
		}
		/* translators: 1: job id, 2: the same job id. */
		WP_CLI::log( sprintf( __( 'Job %1$s (stop it any time; resume with: wp flaghoist-log-import resume %2$s)', 'flaghoist-log-import' ), $id, $id ) );
		$this->drive( $id );
	}

	/**
	 * Resumes a job.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job id (wp flaghoist-log-import jobs).
	 *
	 * @param array<int, string> $args Positional arguments.
	 * @return void
	 */
	public function resume( array $args ): void {
		$this->drive( (string) ( $args[0] ?? '' ) );
	}

	/**
	 * Cancels a job: stops it and removes the pictures it copied that nothing uses. Entries already imported stay; the
	 * job's files stay until `delete`.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job id.
	 *
	 * @param array<int, string> $args Positional arguments.
	 * @return void
	 */
	public function cancel( array $args ): void {
		$id     = (string) ( $args[0] ?? '' );
		$runner = Sources::runner_for_job( $id );
		if ( ! $runner ) {
			WP_CLI::error( __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		if ( ! Job::lock( $id ) ) {
			WP_CLI::error( __( 'A step of this import is running. Try again in a moment.', 'flaghoist-log-import' ) );
		}
		try {
			$result = $runner::cancel( $id );
		} finally {
			Job::unlock( $id );
		}
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		$removed = (int) ( $result['removed_pictures'] ?? 0 );
		/* translators: %d: number of pictures removed. */
		WP_CLI::success( sprintf( _n( 'Cancelled; %d unused picture removed. Posts already imported stay on the timeline.', 'Cancelled; %d unused pictures removed. Posts already imported stay on the timeline.', $removed, 'flaghoist-log-import' ), $removed ) );
	}

	/**
	 * Deletes a job's folder: the uploaded export and the caches (private data). Entries already imported stay.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job id.
	 *
	 * @param array<int, string> $args Positional arguments.
	 * @return void
	 */
	public function delete( array $args ): void {
		$result = Job::remove( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( __( 'The job and its files are deleted (an unfinished one was cancelled first). Posts already imported stay on the timeline.', 'flaghoist-log-import' ) );
	}

	/**
	 * Lists the jobs of this site, with the size of their files.
	 *
	 * @return void
	 */
	public function jobs(): void {
		$rows = array();
		foreach ( Job::all() as $job ) {
			$state  = $job['state'];
			$stats  = (array) ( $state['stats'] ?? array() );
			$rows[] = array(
				'job'      => $job['id'],
				'source'   => (string) ( $state['source'] ?? '' ),
				'status'   => (string) ( $state['status'] ?? '' ),
				'progress' => (int) ( $state['cursor'] ?? 0 ),
				'imported' => (int) ( $stats['imported'] ?? 0 ),
				'problems' => (int) ( $stats['failed'] ?? 0 ) + (int) ( $stats['skipped'] ?? 0 ),
				'created'  => gmdate( 'Y-m-d H:i', (int) ( $state['created'] ?? 0 ) ),
				'size'     => size_format( Job::size( $job['id'] ) ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'job', 'source', 'status', 'progress', 'imported', 'problems', 'created', 'size' ) );
		if ( $rows ) {
			WP_CLI::warning( __( 'Job folders keep the uploaded exports and caches (private data) in the uploads folder: delete them once the import is checked.', 'flaghoist-log-import' ) );
		}
	}

	/**
	 * Facebook: writes the real post addresses (from link collector files) onto entries imported without one, and makes
	 * entries private whose audience was not plain "Public". A dry run unless --apply.
	 *
	 * ## OPTIONS
	 *
	 * <file>...
	 * : One or more .json files saved by the link collector.
	 *
	 * [--account=<id>]
	 * : The Facebook account (Flaghoist, Log settings, Accounts) whose entries the files describe. Without it, every entry
	 * of the network is considered; --unseen-private needs it.
	 *
	 * [--comments]
	 * : The files list comments (matched to reply entries).
	 *
	 * [--timezone=<zone>]
	 * : The time zone the browser showed the times in; then times are trusted. Without it, the time zone the files
	 * record is used (the site's when they record none, or not the same one).
	 *
	 * [--[no-]privacy]
	 * : Make private the entries whose audience was not plain "Public" (default). --no-privacy changes no privacy.
	 *
	 * [--unseen-private]
	 * : Also make private the published entries never seen in these files.
	 *
	 * [--report=<file>]
	 * : Write the full result as JSON (inside the folder that holds WordPress's folder, or inside the uploads folder).
	 *
	 * [--apply]
	 * : Write the addresses and privacy changes.
	 *
	 * @subcommand facebook-links
	 * @param array<int, string>         $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return void
	 */
	public function facebook_links( array $args, array $assoc_args ): void {
		$items = array();
		$zones = array();
		foreach ( $args as $file ) {
			$path = Sources::allowed_path( $file );
			if ( is_wp_error( $path ) ) {
				WP_CLI::error( $path->get_error_message() );
			}
			$recorded = '';
			$more     = Facebook_Links::read_file( $path, $recorded );
			if ( is_wp_error( $more ) ) {
				WP_CLI::error( basename( $file ) . ': ' . $more->get_error_message() );
			}
			$items   = array_merge( $items, $more );
			$zones[] = $recorded;
		}
		$comments   = ! empty( $assoc_args['comments'] );
		$account_id = (int) ( $assoc_args['account'] ?? 0 );
		$network    = 'facebook';
		if ( $account_id > 0 ) {
			$account = Wall::account( $account_id );
			if ( ! $account ) {
				WP_CLI::error( __( 'That account does not exist.', 'flaghoist-log-import' ) );
			}
			$network = (string) $account['network_key'];
		}
		if ( ! empty( $assoc_args['unseen-private'] ) && $account_id < 1 ) {
			WP_CLI::error( __( '--unseen-private needs --account=<id>: only that account’s entries may be made private.', 'flaghoist-log-import' ) );
		}
		$posts   = Facebook_Links::wall_posts( $network, $comments ? 'reply' : 'post', $account_id );
		$zone    = (string) ( $assoc_args['timezone'] ?? '' );
		$options = array( 'comments' => $comments );
		if ( '' !== $zone ) {
			try {
				$options['timezone']   = new DateTimeZone( $zone );
				$options['trust_time'] = true;
			} catch ( Exception $e ) {
				/* translators: %s: time zone name. */
				WP_CLI::error( sprintf( __( 'Unknown time zone: %s', 'flaghoist-log-import' ), $zone ) );
			}
		} else {
			// The files say in which time zone their rows show the time. It is used, and checked as the site's own
			// zone is (times count only when the surest matches agree with them): only --timezone is trusted outright.
			$recorded = Facebook_Links::common_zone( $zones );
			if ( null !== $recorded ) {
				$options['timezone'] = $recorded;
				/* translators: %s: time zone name, for example Europe/Paris. */
				WP_CLI::log( sprintf( __( 'Time zone of the files: %s.', 'flaghoist-log-import' ), $recorded->getName() ) );
			} else {
				WP_CLI::warning( __( 'The files do not record one common time zone, so the site’s time zone is used. Give --timezone, or run the command once for the files of each time zone.', 'flaghoist-log-import' ) );
			}
		}
		$result = Facebook_Links::match( $posts, $items, Facebook_Links::existing_urls( $comments ), $options );
		WP_CLI::log(
			sprintf(
				/* translators: 1: rows collected, 2: rows without an address, 3: timeline entries considered. */
				__( 'Collected: %1$d items (%2$d without a usable post address). Timeline: %3$d Facebook entries with text and no address.', 'flaghoist-log-import' ),
				count( $items ),
				(int) $result['ignored'],
				count( $posts )
			)
		);
		WP_CLI::log(
			sprintf(
				/* translators: 1: matched, 2: ambiguous, 3: not found. */
				__( 'Matched: %1$d. Ambiguous (left alone): %2$d. Not found in the files: %3$d.', 'flaghoist-log-import' ),
				count( $result['matched'] ),
				count( $result['ambiguous'] ),
				count( $result['unmatched'] )
			)
		);
		if ( ! empty( $options['trust_time'] ) ) {
			WP_CLI::log( __( 'Times: used, with the time zone you gave.', 'flaghoist-log-import' ) );
		} elseif ( null === $result['time_agreement'] ) {
			WP_CLI::log( __( 'Times: not enough rows with a time to check them, so they were not used.', 'flaghoist-log-import' ) );
		} else {
			WP_CLI::log(
				sprintf(
					/* translators: 1: percentage, 2: "used" or "not used" explanation. */
					__( 'Times: the minutes agree with the timeline in %1$d%% of the surest matches (%2$s).', 'flaghoist-log-import' ),
					(int) round( 100 * (float) $result['time_agreement'] ),
					$result['time_used'] ? __( 'used', 'flaghoist-log-import' ) : __( 'NOT used: is --timezone right?', 'flaghoist-log-import' )
				)
			);
		}
		$plan = null;
		if ( self::flag( $assoc_args, 'privacy' ) ) {
			$plan = Facebook_Links::privacy_plan( $result['matched'], Facebook_Links::audiences( $items, $comments ), $comments, $network, $account_id );
			WP_CLI::log(
				sprintf(
					/* translators: 1: entries to make private, 2: already private, 3: staying public. */
					__( 'Privacy: %1$d entries would become private (%2$d already are, %3$d stay public).', 'flaghoist-log-import' ),
					count( $plan['private'] ),
					(int) $plan['already'],
					(int) $plan['public']
				)
			);
			if ( ! empty( $assoc_args['unseen-private'] ) ) {
				$plan['unseen'] = Facebook_Links::unseen_entries( $comments, $plan['known'], $network, $account_id );
				/* translators: %d: number of entries. */
				WP_CLI::log( sprintf( __( 'Never seen in these files: %d published entries would become private as well.', 'flaghoist-log-import' ), count( $plan['unseen'] ) ) );
			}
			$result['privacy'] = $plan;
		}
		$report = (string) ( $assoc_args['report'] ?? '' );
		if ( '' !== $report ) {
			$dir = Sources::allowed_path( dirname( $report ) );
			if ( is_wp_error( $dir ) ) {
				WP_CLI::error( $dir->get_error_message() );
			}
			if ( ! Files::write( $dir . '/' . basename( $report ), (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) ) ) {
				WP_CLI::error( __( 'The report could not be written.', 'flaghoist-log-import' ) );
			}
			/* translators: %s: file path. */
			WP_CLI::log( sprintf( __( 'Report written to %s', 'flaghoist-log-import' ), $dir . '/' . basename( $report ) ) );
		}
		if ( empty( $assoc_args['apply'] ) ) {
			WP_CLI::success( __( 'Dry run: nothing was changed. Add --apply to write the matched addresses and the privacy changes.', 'flaghoist-log-import' ) );
			return;
		}
		$written = Facebook_Links::apply( $result['matched'] );
		$private = $plan ? Facebook_Links::apply_privacy( $plan['private'] ) : 0;
		if ( $plan && ! empty( $plan['unseen'] ) ) {
			$private += Facebook_Links::apply_privacy( $plan['unseen'] );
		}
		/* translators: 1: addresses written, 2: entries made private. */
		WP_CLI::success( sprintf( __( 'Wrote %1$d addresses and made %2$d entries private.', 'flaghoist-log-import' ), $written, $private ) );
	}

	/**
	 * Runs a job to its end, printing progress.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	private function drive( string $id ): void {
		$runner = Sources::runner_for_job( $id );
		if ( ! $runner ) {
			WP_CLI::error( __( 'That import was not found.', 'flaghoist-log-import' ) );
		}
		if ( ! Job::lock( $id ) ) {
			WP_CLI::error( __( 'A step of this import is running (on the Import screen?). Stop it there first.', 'flaghoist-log-import' ) );
		}
		try {
			$summary = $this->steps( $runner, $id );
		} finally {
			Job::unlock( $id );
		}
		$this->print_summary( $summary );
	}

	/**
	 * Runs steps until the job ends, printing progress, renewing the lock between steps.
	 *
	 * @param class-string $runner Runner.
	 * @param string       $id     Job id.
	 * @return array<string, mixed> The last summary.
	 */
	private function steps( string $runner, string $id ): array {
		$last = -1;
		do {
			Job::unlock( $id );
			Job::lock( $id );
			$summary = $runner::run( $id, 15, true );
			if ( is_wp_error( $summary ) ) {
				WP_CLI::error( $summary->get_error_message() );
			}
			$stats = (array) ( $summary['stats'] ?? array() );
			if ( (int) $summary['cursor'] !== $last ) {
				$last = (int) $summary['cursor'];
				WP_CLI::log(
					sprintf(
						/* translators: 1: done, 2: total, 3: imported, 4: already there, 5: skipped, 6: failed. */
						__( '%1$d / %2$d  (imported %3$d, already there %4$d, skipped %5$d, failed %6$d)', 'flaghoist-log-import' ),
						$last,
						(int) $summary['total'],
						(int) ( $stats['imported'] ?? 0 ),
						(int) ( $stats['duplicate'] ?? 0 ),
						(int) ( $stats['skipped'] ?? 0 ),
						(int) ( $stats['failed'] ?? 0 )
					)
				);
			}
		} while ( in_array( $summary['status'], array( 'running', 'paused', 'ready' ), true ) );
		return $summary;
	}

	/**
	 * A yes/no option that is on by default (`--x`, `--no-x`: WP-CLI reads the latter as x=false).
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 * @param string                     $name       Option name.
	 * @return bool
	 */
	private static function flag( array $assoc_args, string $name ): bool {
		if ( ! array_key_exists( $name, $assoc_args ) ) {
			return ! array_key_exists( 'no-' . $name, $assoc_args );
		}
		return ! in_array( $assoc_args[ $name ], array( false, 'false', '0', 'no' ), true );
	}

	/**
	 * Prints a dry run's report.
	 *
	 * @param array<string, mixed> $report Report.
	 * @return void
	 */
	private function print_report( array $report ): void {
		/* translators: 1: number of posts, 2: first date, 3: last date. */
		WP_CLI::log( sprintf( __( 'In the file: %1$d posts and reposts, %2$s to %3$s.', 'flaghoist-log-import' ), (int) ( $report['total'] ?? 0 ), substr( (string) ( $report['first'] ?? '' ), 0, 10 ), substr( (string) ( $report['last'] ?? '' ), 0, 10 ) ) );
		/* translators: %d: number of posts. */
		WP_CLI::log( sprintf( __( 'Already on the timeline (will be skipped): %d.', 'flaghoist-log-import' ), (int) ( $report['duplicates'] ?? 0 ) ) );
		foreach ( (array) ( $report['by_kind'] ?? array() ) as $kind => $count ) {
			/* translators: 1: kind (post, reply...), 2: number. */
			WP_CLI::log( sprintf( __( '  to import, %1$s: %2$d', 'flaghoist-log-import' ), (string) $kind, (int) $count ) );
		}
		WP_CLI::log(
			sprintf(
				/* translators: 1: pictures, 2: picture files, 3: link cards, 4: originals to look up, 5: web requests. */
				__( 'Pictures: %1$d (%2$d files); link cards: %3$d; originals to look up: %4$d; about %5$d web requests.', 'flaghoist-log-import' ),
				(int) ( $report['pictures'] ?? 0 ),
				(int) ( $report['blob_count'] ?? 0 ),
				(int) ( $report['link_cards'] ?? 0 ),
				(int) ( $report['originals_count'] ?? 0 ),
				(int) ( $report['requests'] ?? 0 )
			)
		);
		if ( ! empty( $report['linkedin_pages'] ) ) {
			/* translators: 1: number of pages, 2: minutes. */
			WP_CLI::log( sprintf( __( 'LinkedIn public pages to read: about %1$d (spaced out: roughly %2$d minutes).', 'flaghoist-log-import' ), (int) $report['linkedin_pages'], (int) ceil( (int) $report['linkedin_pages'] * 2 / 60 ) ) );
		}
		if ( ! empty( $report['skipped_early'] ) ) {
			/* translators: %d: number of records. */
			WP_CLI::warning( sprintf( __( '%d record(s) will not be imported (no believable date, nothing to keep, or not readable): each is listed with its reason at the end.', 'flaghoist-log-import' ), (int) $report['skipped_early'] ) );
		}
		foreach ( (array) ( $report['notes'] ?? array() ) as $note ) {
			/* translators: %s: note. */
			WP_CLI::log( sprintf( __( '  note: %s', 'flaghoist-log-import' ), is_string( $note ) ? $note : (string) wp_json_encode( $note ) ) );
		}
	}

	/**
	 * Prints a finished job's report.
	 *
	 * @param array<string, mixed> $summary Summary.
	 * @return void
	 */
	private function print_summary( array $summary ): void {
		foreach ( (array) ( $summary['problems'] ?? array() ) as $problem ) {
			WP_CLI::warning( sprintf( '%s %s: %s', (string) ( $problem['kind'] ?? '' ), (string) ( $problem['ref'] ?? '' ), (string) ( $problem['text'] ?? '' ) ) );
		}
		foreach ( (array) ( $summary['notes'] ?? array() ) as $note ) {
			/* translators: 1: what the note is about, 2: note. */
			WP_CLI::log( sprintf( __( 'note %1$s: %2$s', 'flaghoist-log-import' ), (string) ( $note['ref'] ?? '' ), (string) ( $note['text'] ?? '' ) ) );
		}
		$stats = (array) ( $summary['stats'] ?? array() );
		$line  = sprintf(
			/* translators: 1: imported, 2: already on the timeline, 3: skipped, 4: failed, 5: pictures. */
			__( 'Imported %1$d, already on the timeline %2$d, skipped %3$d, failed %4$d, pictures %5$d.', 'flaghoist-log-import' ),
			(int) ( $stats['imported'] ?? 0 ),
			(int) ( $stats['duplicate'] ?? 0 ),
			(int) ( $stats['skipped'] ?? 0 ),
			(int) ( $stats['failed'] ?? 0 ),
			(int) ( $stats['pictures'] ?? 0 )
		);
		if ( ! empty( $stats['updated'] ) || ! empty( $stats['edited'] ) ) {
			/* translators: 1: entries whose text was updated, 2: entries left alone. */
			$line .= ' ' . sprintf( __( 'Text updated %1$d, left alone (edited by hand?) %2$d.', 'flaghoist-log-import' ), (int) ( $stats['updated'] ?? 0 ), (int) ( $stats['edited'] ?? 0 ) );
		}
		$line .= ' ' . __( 'The job’s files (the export and caches, private data) stay in the uploads folder until you delete the job.', 'flaghoist-log-import' );
		if ( 'done' === $summary['status'] ) {
			WP_CLI::success( $line );
		} else {
			/* translators: 1: report line, 2: status. */
			WP_CLI::warning( sprintf( __( '%1$s Status: %2$s.', 'flaghoist-log-import' ), $line, (string) $summary['status'] ) );
		}
	}
}
