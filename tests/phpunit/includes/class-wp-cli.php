<?php
/**
 * A stand-in for WP-CLI's class, for the tests of the WP-CLI commands (WP-CLI itself is not loaded under PHPUnit). It
 * keeps what a command prints, and error() stops the command, as WP-CLI's does, with an exception a test can catch.
 * Loaded only by the tests that need it.
 *
 * @package Flaghoist\Log_Import
 */

class WP_CLI {

	/**
	 * What the command printed.
	 *
	 * @var list<string>
	 */
	public static array $lines = array();

	public static function log( string $message = '' ): void {
		self::$lines[] = $message;
	}

	public static function warning( string $message ): void {
		self::$lines[] = 'Warning: ' . $message;
	}

	public static function success( string $message ): void {
		self::$lines[] = 'Success: ' . $message;
	}

	/**
	 * @throws RuntimeException Always: the command stops here.
	 */
	public static function error( string $message ): void {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Read by the test, never printed.
	}
}
