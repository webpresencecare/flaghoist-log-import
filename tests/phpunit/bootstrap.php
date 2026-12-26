<?php
/**
 * PHPUnit bootstrap: the WordPress test library (multisite with phpunit.xml.dist, single site with
 * phpunit-single.xml.dist), with this plugin loaded as a must-use plugin would be.
 *
 * Environment:
 * - WP_TESTS_DIR: the test library (tests/phpunit of wordpress-develop). Default: /tmp/wp-tests/develop/tests/phpunit,
 *   where `bash bin/install-wp-tests.sh /tmp/wp-tests` installs it.
 * - WP_TESTS_CONFIG_FILE_PATH: its wp-tests-config.php. Default: the one bin/install-wp-tests.sh writes (three
 *   folders above the test library), else wherever the test library looks itself.
 * - WP_TESTS_PHPUNIT_POLYFILLS_PATH: the PHPUnit Polyfills, when this plugin's own vendor folder (composer install)
 *   does not hold them.
 *
 * The tests use their own WordPress copy and test database, never a site's data. On GitHub (ci.yml),
 * bin/install-wp-tests.sh installs them.
 *
 * @package Flaghoist\Log_Import
 */

$flaghoist_log_import_tests_dir = getenv( 'WP_TESTS_DIR' ) ? rtrim( (string) getenv( 'WP_TESTS_DIR' ), '/' ) : '/tmp/wp-tests/develop/tests/phpunit';
if ( ! is_readable( $flaghoist_log_import_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "The WordPress test library is not in {$flaghoist_log_import_tests_dir}: run `bash bin/install-wp-tests.sh /tmp/wp-tests`, or set WP_TESTS_DIR (README.md, Development).\n" );
	exit( 1 );
}

$flaghoist_log_import_tests_config = getenv( 'WP_TESTS_CONFIG_FILE_PATH' ) ? (string) getenv( 'WP_TESTS_CONFIG_FILE_PATH' ) : dirname( $flaghoist_log_import_tests_dir, 3 ) . '/wp-tests-config.php';
if ( getenv( 'WP_TESTS_CONFIG_FILE_PATH' ) || is_readable( $flaghoist_log_import_tests_config ) ) {
	define( 'WP_TESTS_CONFIG_FILE_PATH', $flaghoist_log_import_tests_config );
}

$flaghoist_log_import_polyfills = dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills';
if ( ! is_dir( $flaghoist_log_import_polyfills ) ) {
	$flaghoist_log_import_polyfills = (string) getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' );
}
if ( '' !== $flaghoist_log_import_polyfills ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $flaghoist_log_import_polyfills );
}

require_once $flaghoist_log_import_tests_dir . '/includes/functions.php';

// Flaghoist Log first (this plugin imports onto its timeline): the sibling clone locally, FLAGHOIST_LOG_DIR in CI.
$flaghoist_log_import_log_dir = getenv( 'FLAGHOIST_LOG_DIR' ) ? getenv( 'FLAGHOIST_LOG_DIR' ) : dirname( __DIR__, 3 ) . '/flaghoist-log';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $flaghoist_log_import_log_dir ) {
		require $flaghoist_log_import_log_dir . '/flaghoist-log.php';
		require dirname( __DIR__, 2 ) . '/flaghoist-log-import.php';
	}
);

require $flaghoist_log_import_tests_dir . '/includes/bootstrap.php';

require_once __DIR__ . '/includes/class-import-testcase.php';
require_once __DIR__ . '/includes/class-test-runner.php';
