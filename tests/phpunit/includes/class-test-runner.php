<?php
/**
 * A runner for a source added in a test (the registry only checks that the five methods exist).
 *
 * @package Flaghoist\Log_Import
 */

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- the runner contract's signatures, unused here.
/**
 * A runner for a test source.
 */
final class Test_Runner {
	public static function prepare( string $path, int $account_id, bool $owns_file = false, array $options = array() ) {
		return '';
	}
	public static function dry_run( string $id ) {
		return array();
	}
	public static function run( string $id, int $budget = 20, bool $wait_on_limit = false ) {
		return array();
	}
	public static function cancel( string $id ) {
		return array();
	}
	public static function summary( array $state, array $queue ): array {
		return array();
	}
}
