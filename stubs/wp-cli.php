<?php
/**
 * The WP-CLI methods this plugin calls (class-cli.php), for PHPStan.
 *
 * @package Flaghoist\Log_Import
 */

namespace {
	class WP_CLI {
		/**
		 * @param string               $name     Command name.
		 * @param callable|string      $callable Command class.
		 * @param array<string, mixed> $args     Options.
		 */
		/**
	 * @param string $question
	 * @param array<string, mixed> $assoc_args
	 * @return void
	 */
	public static function confirm( $question, $assoc_args = array() ) {}

	public static function add_command( $name, $callable, $args = array() ): bool {}
		public static function success( string $message ): void {}
		public static function warning( string $message ): void {}
		public static function log( string $message ): void {}
		public static function line( string $message = '' ): void {}
		/**
		 * @return never
		 */
		public static function error( string $message, bool $exit = true ): void {}
	}
}

namespace WP_CLI\Utils {
	/**
	 * @param string                    $format Format.
	 * @param array<int, array<string, mixed>> $items  Rows.
	 * @param array<int, string>|string $fields Fields.
	 */
	function format_items( $format, $items, $fields ): void {}
}
