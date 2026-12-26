<?php
/**
 * The Import screen: a submenu of Flaghoist Log's menu (the timeline's post type), for site administrators. A React
 * screen (src/admin/import/) drives the plugin's REST routes (Rest): the form (DataForm), the dry run, the import in
 * steps with a progress bar, the report, and the list of imports (DataViews).
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu entry, page and script.
 */
final class Admin {

	/** Page slug. */
	public const PAGE = 'flaghoist-log-import';

	/** Script and style handle. */
	public const HANDLE = 'flaghoist-log-import-import';

	/** Capability of the screen and of every route. */
	public const CAPABILITY = 'manage_options';

	/**
	 * Hook suffix of the page, once added.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		// The Flaghoist menu, shared with the other Flaghoist plugins: made here when missing (priority 9); Import comes
		// right after All log posts (Flaghoist Log's list, priority 10) and before the settings pages (20 and later).
		add_action( 'init', array( __CLASS__, 'register_icon' ) );
		add_action( 'admin_menu', array( __CLASS__, 'flaghoist_menu' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'site_menu' ), 11 );
		add_action( 'admin_menu', array( __CLASS__, 'tidy_menu' ), 999 );
		add_filter( 'plugin_action_links_' . plugin_basename( FLAGHOIST_LOG_IMPORT_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * The Flaghoist menu (same slug and title in every Flaghoist plugin).
	 *
	 * @return string
	 * @phpstan-return non-falsy-string
	 */
	public static function parent_slug(): string {
		return 'flaghoist';
	}

	/**
	 * The screen's address.
	 *
	 * @return string
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * The Flaghoist menu, when no other Flaghoist plugin made it yet.
	 *
	 * @return void
	 */
	public static function flaghoist_menu(): void {
		if ( empty( $GLOBALS['admin_page_hooks'][ self::parent_slug() ] ) ) {
			// The family's name is not translated.
			add_menu_page( 'Flaghoist', 'Flaghoist', 'edit_posts', self::parent_slug(), '__return_empty_string', 'flaghoist/flag', 26 );
		}
	}

	/**
	 * The Flaghoist icon (a private collection: the menu uses it, the editor's icon picker does not list it), unless
	 * another Flaghoist plugin registered it first.
	 *
	 * @return void
	 */
	public static function register_icon(): void {
		if ( ! \WP_Icon_Collections_Registry::get_instance()->is_registered( 'flaghoist' ) ) {
			wp_register_icon_collection(
				'flaghoist',
				array(
					'label'  => 'Flaghoist',
					'public' => false,
				)
			);
		}
		if ( ! \WP_Icons_Registry::get_instance()->is_registered( 'flaghoist/flag' ) ) {
			wp_register_icon(
				'flaghoist/flag',
				array(
					'label'     => __( 'Signal flags on a halyard', 'flaghoist-log-import' ),
					'file_path' => FLAGHOIST_LOG_IMPORT_DIR . '/assets/icons/flag.svg',
				)
			);
		}
	}

	/**
	 * Without the entry WordPress adds by itself (the menu's own page, first).
	 *
	 * @return void
	 */
	public static function tidy_menu(): void {
		remove_submenu_page( self::parent_slug(), self::parent_slug() );
	}

	/**
	 * The page's hook suffix ('' before the menu is built, or for someone without the capability).
	 *
	 * @return string
	 */
	public static function hook(): string {
		return self::$hook;
	}

	/**
	 * Import, in the Flaghoist menu.
	 *
	 * @return void
	 */
	public static function site_menu(): void {
		$title      = __( 'Import posts', 'flaghoist-log-import' );
		$hook       = add_submenu_page( self::parent_slug(), $title, __( 'Import', 'flaghoist-log-import' ), self::CAPABILITY, self::PAGE, array( __CLASS__, 'render' ) );
		self::$hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * An Import link on the site's Plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( self::CAPABILITY ) ) {
			array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url() ), esc_html__( 'Import', 'flaghoist-log-import' ) ) );
		}
		return $links;
	}

	/**
	 * The page: a heading and the root the React screen fills.
	 *
	 * @return void
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		echo '<div id="flaghoist-log-import-import" class="flaghoist-log-import-admin"><noscript><p>' . esc_html__( 'This screen needs JavaScript.', 'flaghoist-log-import' ) . '</p></noscript></div></div>';
	}

	/**
	 * Loads the screen's script and styles on its page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== (string) $hook_suffix ) {
			return;
		}
		$asset = self::asset( 'import' );
		wp_enqueue_script( self::HANDLE, plugins_url( 'build/admin/import.js', FLAGHOIST_LOG_IMPORT_FILE ), $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'flaghoist-log-import', FLAGHOIST_LOG_IMPORT_DIR . '/languages' );
		wp_add_inline_script( self::HANDLE, 'window.flaghoistLogImport = ' . wp_json_encode( self::config() ) . ';', 'before' );
		if ( is_readable( FLAGHOIST_LOG_IMPORT_DIR . '/build/admin/import.css' ) ) {
			wp_enqueue_style( self::HANDLE, plugins_url( 'build/admin/import.css', FLAGHOIST_LOG_IMPORT_FILE ), array( 'wp-components' ), $asset['version'] );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
	}

	/**
	 * What the screen needs to start (never a secret). Sources, accounts and imports come from the REST routes.
	 *
	 * @return array<string, mixed>
	 */
	public static function config(): array {
		$zone = wp_timezone_string();
		return array(
			'maxUpload'    => (int) wp_max_upload_size(),
			'timezones'    => timezone_identifiers_list(),
			// Only a named zone: an offset such as +02:00 knows no summer time, so the runner's own default applies.
			'siteTimezone' => in_array( $zone, timezone_identifiers_list(), true ) ? $zone : '',
			'entriesUrl'   => admin_url( 'edit.php?post_type=' . Wall::post_type() ),
			'wallUrl'      => (string) get_post_type_archive_link( Wall::post_type() ),
			// Flaghoist Log's Networks and accounts screen.
			'accountsUrl'  => Wall::accounts_screen_url(),
			// A path on the server instead of an upload: network administrators only, on a network.
			'mayUsePaths'  => Sources::may_use_paths(),
		);
	}

	/**
	 * Dependencies and version of a built admin script (build/admin/<name>.asset.php).
	 *
	 * @param string $name Entry name.
	 * @return array{dependencies: array<int, non-falsy-string>, version: string}
	 */
	public static function asset( string $name ): array {
		$file  = FLAGHOIST_LOG_IMPORT_DIR . '/build/admin/' . $name . '.asset.php';
		$asset = is_readable( $file ) ? require $file : array();
		return array(
			'dependencies' => is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? array_values( array_filter( array_map( 'strval', $asset['dependencies'] ) ) ) : array(),
			'version'      => is_array( $asset ) && isset( $asset['version'] ) ? (string) $asset['version'] : FLAGHOIST_LOG_IMPORT_VERSION,
		);
	}
}
