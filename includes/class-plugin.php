<?php
/**
 * Start-up: hooks every part, once Flaghoist Log is there.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots the plugin.
 */
final class Plugin {

	/**
	 * Hooks everything (on plugins_loaded, after Flaghoist Log's priority 5). Without Flaghoist Log only a notice runs:
	 * WordPress's `Requires Plugins` normally prevents that case, but a must-use copy or a broken update could cause it.
	 *
	 * @return void
	 */
	public static function boot(): void {
		Updater::init();
		if ( ! Wall::available() ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_log_notice' ) );
			return;
		}
		Rest::init();
		Privacy::init();
		Cli::init();
		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * Says why nothing happens, to the people who could fix it.
	 *
	 * @return void
	 */
	public static function missing_log_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		wp_admin_notice(
			esc_html(
				sprintf(
					/* translators: %s: version number. */
					__( 'Flaghoist Log Import needs Flaghoist Log %s or later, active on this site: it imports onto its timeline.', 'flaghoist-log-import' ),
					Wall::MIN_LOG_VERSION
				)
			),
			array( 'type' => 'warning' )
		);
	}
}
