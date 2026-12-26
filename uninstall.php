<?php
/**
 * Uninstall: the job folders (uploaded exports, caches) and transients go on every site; imported entries stay on
 * Flaghoist Log's timeline. See includes/class-uninstall.php.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/flaghoist-log-import.php';

Flaghoist\Log_Import\Uninstall::run();
