<?php

use PHPUnit\Framework\TestCase;

// Minimal WordPress stand-ins for the updater file (hooks are only recorded, never run).
if (!function_exists('add_filter')) {
	function add_filter($hook, $callback, $priority = 10, $args = 1) {
		return true;
	}
}
if (!function_exists('add_action')) {
	function add_action($hook, $callback, $priority = 10, $args = 1) {
		return true;
	}
}
if (!function_exists('plugin_basename')) {
	function plugin_basename($file) {
		$file = str_replace('\\', '/', (string) $file);
		return '' === $file ? '' : basename(dirname($file)) . '/' . basename($file);
	}
}
if (!function_exists('plugin_dir_path')) {
	function plugin_dir_path($file) {
		return trailingslashit(dirname($file));
	}
}
if (!function_exists('plugins_url')) {
	function plugins_url($path = '', $plugin = '') {
		return 'https://example.test/wp-content/plugins/smart-purge-for-breeze-cache/' . ltrim($path, '/');
	}
}
if (!function_exists('get_bloginfo')) {
	function get_bloginfo($show = '') {
		return '7.2';
	}
}
if (!function_exists('get_transient')) {
	function get_transient($name) {
		return isset($GLOBALS['ppspb_test']['transients'][ $name ]) ? $GLOBALS['ppspb_test']['transients'][ $name ] : false;
	}
}

/**
 * Load the updater the way WP-CLI does: from inside a function, so a bare top-level assignment would stay local.
 */
function ppspb_test_load_updater_in_function_scope() {
	require_once dirname(__DIR__) . '/includes/github-updater.php';
}
ppspb_test_load_updater_in_function_scope();

/**
 * Agency GitHub updater: offers the release even when the plugin is loaded inside a function (WP-CLI).
 */
class GithubUpdaterTest extends TestCase {

	private $key = '';

	protected function setUp(): void {
		ppspb_test_reset();
		// Folder name differs between a checkout and an installed plugin; the key is whatever WordPress would derive.
		$this->key = plugin_basename(isset($GLOBALS['ppspb_main_plugin']) ? $GLOBALS['ppspb_main_plugin'] : '');
		$GLOBALS['ppspb_test']['transients']['ppspb_github_release'] = array(
			'version' => '1.1.20',
			'package' => 'https://github.com/PixelParade/breeze-smart-purge-plugin/releases/download/v1.1.20/smart-purge-for-breeze-cache.zip',
			'url'     => 'https://github.com/PixelParade/breeze-smart-purge-plugin/releases/tag/v1.1.20',
			'notes'   => '',
		);
	}

	public function test_main_file_is_global_when_loaded_in_function_scope() {
		$this->assertTrue(isset($GLOBALS['ppspb_main_plugin']), 'Set as a real global even when loaded inside a function.');
		$this->assertSame('smart-purge-for-breeze-cache.php', basename($this->key));
		$this->assertTrue(false !== strpos($this->key, '/'), 'A folder/file key, not an empty one.');
	}

	public function test_newer_release_is_offered_and_replaces_the_directory_no_update_entry() {
		$t                          = new stdClass();
		$t->checked                 = array($this->key => '1.1.19');
		$t->response                = array();
		$t->no_update               = array($this->key => (object) array('slug' => 'pixelparade-smart-purge-for-breeze-cache', 'new_version' => '1.0.0'));

		$t = ppspb_pre_set_github_plugin_update($t);

		$this->assertSame('1.1.20', $t->response[ $this->key ]->new_version);
		$this->assertFalse(isset($t->no_update[ $this->key ]), 'The wordpress.org 1.0.0 entry must not sit beside the offer.');
		$this->assertFalse(isset($t->response['']), 'Never filed under an empty plugin key.');
	}

	public function test_same_version_is_no_update() {
		$t           = new stdClass();
		$t->checked  = array($this->key => '1.1.20');
		$t->response = array($this->key => (object) array('new_version' => '1.1.20'));

		$t = ppspb_pre_set_github_plugin_update($t);

		$this->assertFalse(isset($t->response[ $this->key ]));
		$this->assertSame('1.1.20', $t->no_update[ $this->key ]->new_version);
	}
}
