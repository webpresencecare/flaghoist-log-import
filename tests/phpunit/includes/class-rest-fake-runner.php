<?php
/**
 * A runner for the test source of RestTest (`restfake`): real job folders, two queued items, no timeline writes. It
 * records what it was given, and each step ends the job (or pauses it, when asked).
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log_Import\Job;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- the runner contract's signatures.
/**
 * Runner of the test source.
 */
final class Rest_Fake_Runner {

	/**
	 * Arguments of each prepare().
	 *
	 * @var list<array{path: string, account_id: int, owns_file: bool, options: array<string, mixed>}>
	 */
	public static array $calls = array();

	/** Steps run. */
	public static int $runs = 0;

	/** Budget of the last step. */
	public static int $budget = 0;

	/** Cancels. */
	public static int $cancels = 0;

	/** Status a step leaves the job in: done or paused. */
	public static string $next_status = 'done';

	public static function reset(): void {
		self::$calls       = array();
		self::$runs        = 0;
		self::$budget      = 0;
		self::$cancels     = 0;
		self::$next_status = 'done';
	}

	public static function prepare( string $path, int $account_id, bool $owns_file = false, array $options = array() ) {
		self::$calls[] = array(
			'path'       => $path,
			'account_id' => $account_id,
			'owns_file'  => $owns_file,
			'options'    => $options,
		);
		$id            = Job::create();
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		Job::write(
			$id,
			'state',
			array(
				'id'          => $id,
				'source'      => 'restfake',
				'file'        => $path,
				'owns_file'   => $owns_file,
				'account_id'  => $account_id,
				'created'     => time(),
				'status'      => 'ready',
				'cursor'      => 0,
				'stats'       => array(
					'imported'  => 0,
					'duplicate' => 0,
					'skipped'   => 0,
					'failed'    => 0,
					'pictures'  => 0,
				),
				'problems'    => array(),
				'notes'       => array(),
				'attachments' => array(),
				'options'     => $options,
			)
		);
		Job::write( $id, 'queue', array( 'items' => array( array( 'ref' => 'a' ), array( 'ref' => 'b' ) ) ) );
		Job::write( $id, 'cache', array() );
		return $id;
	}

	public static function dry_run( string $id ) {
		return array(
			'source'        => 'restfake',
			'total'         => 2,
			'by_kind'       => array( 'post' => 2 ),
			'duplicates'    => 0,
			'first'         => '2020-01-01T00:00:00Z',
			'last'          => '2020-01-02T00:00:00Z',
			'skipped_early' => 0,
			'notes'         => array(),
		);
	}

	public static function run( string $id, int $budget = 20, bool $wait_on_limit = false ) {
		++self::$runs;
		self::$budget = $budget;
		$state        = (array) Job::read( $id, 'state' );
		if ( 'paused' === self::$next_status ) {
			$state['status']       = 'paused';
			$state['paused_until'] = time() + 60;
			$state['pause_reason'] = 'Rate limit.';
		} else {
			$state['status']            = 'done';
			$state['cursor']            = 2;
			$state['stats']['imported'] = 2;
		}
		Job::write( $id, 'state', $state );
		return Job::summary( $state, (array) Job::read( $id, 'queue' ) );
	}

	public static function cancel( string $id ) {
		++self::$cancels;
		return Job::cancel( $id );
	}

	public static function summary( array $state, array $queue ): array {
		return Job::summary( $state, $queue );
	}
}
