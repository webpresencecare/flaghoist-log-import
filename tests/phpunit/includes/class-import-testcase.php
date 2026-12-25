<?php
/**
 * Shared helpers: a network and an account of Flaghoist Log, HTTP answered from fixtures, job folders removed after
 * each test.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Networks;
use Flaghoist\Log_Import\Job;

/**
 * Base test case.
 */
abstract class Import_TestCase extends WP_UnitTestCase {

	/**
	 * Answers to HTTP requests: address (exact, or a prefix ending in *) → [ code, body, headers ].
	 *
	 * @var array<string, array{0: int, 1: string, 2?: array<string, string>}>
	 */
	protected array $http = array();

	/**
	 * Requests made: address → arguments.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	protected array $requests = array();

	/**
	 * Job ids made during the test.
	 *
	 * @var list<string>
	 */
	protected array $jobs = array();

	public function set_up(): void {
		parent::set_up();
		$this->http     = array();
		$this->requests = array();
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
		foreach ( $this->jobs as $id ) {
			Job::delete( $id );
		}
		parent::tear_down();
	}

	/**
	 * Answers a request from $this->http; anything else fails the test (no real request ever leaves).
	 *
	 * @param mixed                $pre  Short-circuit.
	 * @param array<string, mixed> $args Arguments.
	 * @param string               $url  Address.
	 * @return array<string, mixed>
	 */
	public function answer( $pre, $args, $url ): array {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		$this->assertTrue( $args['reject_unsafe_urls'] ?? false, 'Every request is a safe request: ' . $url );
		$found = $this->http[ $url ] ?? null;
		if ( null === $found ) {
			foreach ( $this->http as $pattern => $answer ) {
				if ( str_ends_with( $pattern, '*' ) && str_starts_with( $url, substr( $pattern, 0, -1 ) ) ) {
					$found = $answer;
					break;
				}
			}
		}
		if ( null === $found ) {
			$found = array( 404, '' );
		}
		return array(
			'headers'  => $found[2] ?? array(),
			'body'     => $found[1],
			'response' => array(
				'code'    => $found[0],
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * A fixture file's path.
	 *
	 * @param string $name File name in tests/phpunit/fixtures.
	 * @return string
	 */
	protected function fixture( string $name ): string {
		return dirname( __DIR__ ) . '/fixtures/' . $name;
	}

	/**
	 * A network of Flaghoist Log (reused when its key exists).
	 *
	 * @param string               $key       Network key.
	 * @param string               $publisher Protocol: bluesky, fediverse, linkedin, facebook, or '' (X).
	 * @param array<string, mixed> $data      More fields.
	 * @return int Network id.
	 */
	protected function network( string $key, string $publisher, array $data = array() ): int {
		$existing = Networks::get_by_key( $key );
		if ( $existing ) {
			return $existing['id'];
		}
		$id = Networks::insert(
			array_merge(
				array(
					'network_key' => $key,
					'label'       => ucfirst( $key ),
					'publisher'   => $publisher,
				),
				$data
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * An account of Flaghoist Log on a network.
	 *
	 * @param string $key       Network key.
	 * @param string $publisher Protocol.
	 * @param string $handle    Handle.
	 * @return int Account id.
	 */
	protected function account( string $key, string $publisher, string $handle = 'me.example' ): int {
		$id = Accounts::insert(
			array(
				'label'      => 'Me on ' . $key,
				'network_id' => $this->network( $key, $publisher ),
				'handle'     => $handle,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Remembers a job id for removal after the test.
	 *
	 * @param mixed $id Job id (or an error, which fails the test).
	 * @return string
	 */
	protected function job( $id ): string {
		$this->assertIsString( $id, is_wp_error( $id ) ? $id->get_error_message() : 'A job id.' );
		$this->jobs[] = $id;
		return $id;
	}
}
