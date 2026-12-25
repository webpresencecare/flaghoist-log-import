<?php
/**
 * The Import screen: its entry in Flaghoist Log's menu for site administrators only, its script and configuration
 * on its own page only, its root element, the Plugins screen link.
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log_Import\Admin;
use Flaghoist\Log_Import\Wall;

/**
 * @covers \Flaghoist\Log_Import\Admin
 */
class AdminTest extends Import_TestCase {

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		// A fresh admin menu for each test, as admin.php builds it.
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited
		global $submenu, $_wp_submenu_nopriv, $_registered_pages;
		$submenu            = array();
		$_wp_submenu_nopriv = array();
		$_registered_pages  = array();
		// phpcs:enable
	}

	public function tear_down(): void {
		wp_dequeue_script( Admin::HANDLE );
		wp_deregister_script( Admin::HANDLE );
		wp_dequeue_style( Admin::HANDLE );
		wp_deregister_style( Admin::HANDLE );
		parent::tear_down();
	}

	/**
	 * The slugs of the Flaghoist menu's entries.
	 *
	 * @return list<string>
	 */
	private function wall_menu(): array {
		global $submenu;
		return array_map( static fn( array $entry ): string => (string) $entry[2], $submenu[ Admin::parent_slug() ] ?? array() );
	}

	public function test_import_is_in_the_wall_menu_for_administrators(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Admin::site_menu();
		$this->assertContains( Admin::PAGE, $this->wall_menu() );
		$this->assertNotSame( '', Admin::hook() );
		$this->assertStringContainsString( 'admin.php?page=' . Admin::PAGE, Admin::url() );
	}

	public function test_editors_do_not_get_the_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		Admin::site_menu();
		$this->assertNotContains( Admin::PAGE, $this->wall_menu() );
		$this->assertSame( '', Admin::hook() );
		$this->assertSame( array( 'deactivate' => 'x' ), Admin::action_links( array( 'deactivate' => 'x' ) ) );
	}

	public function test_the_script_loads_on_its_page_only_with_its_configuration(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Admin::site_menu();

		Admin::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( Admin::HANDLE, 'enqueued' ) );

		Admin::enqueue( Admin::hook() );
		$this->assertTrue( wp_script_is( Admin::HANDLE, 'enqueued' ) );
		$inline = implode( "\n", (array) wp_scripts()->get_data( Admin::HANDLE, 'before' ) );
		$this->assertStringContainsString( 'window.flaghoistLogImport = ', $inline );

		$config = Admin::config();
		$this->assertSame( (int) wp_max_upload_size(), $config['maxUpload'] );
		$this->assertContains( 'Europe/Paris', $config['timezones'] );
		$this->assertTrue( '' === $config['siteTimezone'] || in_array( $config['siteTimezone'], $config['timezones'], true ) );
		$this->assertStringContainsString( 'edit.php?post_type=' . Wall::post_type(), $config['entriesUrl'] );
		$this->assertSame( ! is_multisite(), $config['mayUsePaths'], 'On a network, a site administrator gets no path choice.' );
		grant_super_admin( get_current_user_id() );
		$this->assertTrue( Admin::config()['mayUsePaths'] );
	}

	public function test_the_page_has_its_root_and_the_plugins_screen_a_link(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// The title core sets for the page being shown.
		$GLOBALS['title'] = 'Import posts'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what admin.php does before a page renders.
		ob_start();
		Admin::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="flaghoist-log-import-import"', $html );
		$this->assertStringContainsString( '<noscript>', $html );
		$this->assertStringContainsString( '<h1>Import posts</h1>', $html );
		unset( $GLOBALS['title'] );

		$links = Admin::action_links( array( 'deactivate' => 'x' ) );
		$this->assertCount( 2, $links );
		$this->assertStringContainsString( esc_url( Admin::url() ), (string) reset( $links ) );
	}
}
