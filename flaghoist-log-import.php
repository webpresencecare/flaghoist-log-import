<?php
/**
 * Plugin Name:       Flaghoist Log Import - Social Media Exports
 * Plugin URI:        https://www.webpresencecare.com/plugins
 * Description:       Brings the posts you already made on social networks onto your Flaghoist Log timeline, from the export files the platforms give you.
 * Version:           0.1.13
 * Requires at least: 7.2
 * Requires PHP:      8.4
 * Requires Plugins:  flaghoist-log
 * Author:            Patricia BT
 * Author URI:        https://patriciabt.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       flaghoist-log-import
 * Domain Path:       /languages
 * Update URI:        https://github.com/webpresencecare/flaghoist-log-import
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FLAGHOIST_LOG_IMPORT_VERSION', '0.1.13' );
define( 'FLAGHOIST_LOG_IMPORT_FILE', __FILE__ );
define( 'FLAGHOIST_LOG_IMPORT_DIR', __DIR__ );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		$file = __DIR__ . '/includes/class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( ! str_contains( $name, '\\' ) && is_readable( $file ) ) {
			require_once $file;
		}
	}
);

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
