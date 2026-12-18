<?php
/**
 * PHPUnit bootstrap — stub the WordPress helpers the plugin's pure include files use.
 *
 * No WordPress is loaded. Options, filters and cron live in $GLOBALS['ppspb_test'] so tests
 * can set them up and inspect them; call ppspb_test_reset() in setUp().
 */

if (!defined('ABSPATH')) {
	// The include files exit without ABSPATH; any value works for unit tests.
	define('ABSPATH', __DIR__ . '/');
}

/**
 * Reset the fake WordPress state.
 */
function ppspb_test_reset() {
	$GLOBALS['ppspb_test'] = array(
		'options'        => array(),
		'autoload'       => array(),
		'filters'        => array(),
		'actions'        => array(),
		'current_action' => '',
		'scheduled'      => array(),
		'home_url'       => 'https://example.test',
		'logged_in'      => false,
		'is_admin'       => false,
	);
}
ppspb_test_reset();

if (!function_exists('wp_json_encode')) {
	function wp_json_encode($data) {
		return json_encode($data);
	}
}

if (!function_exists('get_option')) {
	function get_option($name, $default = false) {
		return array_key_exists($name, $GLOBALS['ppspb_test']['options']) ? $GLOBALS['ppspb_test']['options'][$name] : $default;
	}
}

if (!function_exists('update_option')) {
	function update_option($name, $value, $autoload = null) {
		$GLOBALS['ppspb_test']['options'][$name]  = $value;
		$GLOBALS['ppspb_test']['autoload'][$name] = $autoload;
		return true;
	}
}

if (!function_exists('apply_filters')) {
	function apply_filters($hook, $value, ...$args) {
		if (isset($GLOBALS['ppspb_test']['filters'][$hook])) {
			return call_user_func($GLOBALS['ppspb_test']['filters'][$hook], $value, ...$args);
		}
		return $value;
	}
}

if (!function_exists('do_action')) {
	function do_action($hook, ...$args) {
		$GLOBALS['ppspb_test']['actions'][] = array($hook, $args);
	}
}

if (!function_exists('current_action')) {
	function current_action() {
		return $GLOBALS['ppspb_test']['current_action'];
	}
}

if (!function_exists('home_url')) {
	function home_url($path = '') {
		return $GLOBALS['ppspb_test']['home_url'] . $path;
	}
}

if (!function_exists('trailingslashit')) {
	function trailingslashit($value) {
		return rtrim($value, '/\\') . '/';
	}
}

if (!function_exists('wp_next_scheduled')) {
	function wp_next_scheduled($hook) {
		return isset($GLOBALS['ppspb_test']['scheduled'][$hook]) ? $GLOBALS['ppspb_test']['scheduled'][$hook] : false;
	}
}

if (!function_exists('wp_schedule_single_event')) {
	function wp_schedule_single_event($timestamp, $hook) {
		$GLOBALS['ppspb_test']['scheduled'][$hook] = (int) $timestamp;
		return true;
	}
}

if (!function_exists('wp_clear_scheduled_hook')) {
	function wp_clear_scheduled_hook($hook) {
		unset($GLOBALS['ppspb_test']['scheduled'][$hook]);
		return 1;
	}
}

if (!function_exists('is_admin')) {
	function is_admin() {
		return $GLOBALS['ppspb_test']['is_admin'];
	}
}

if (!function_exists('is_user_logged_in')) {
	function is_user_logged_in() {
		return $GLOBALS['ppspb_test']['logged_in'];
	}
}

if (!function_exists('wp_doing_ajax')) {
	function wp_doing_ajax() {
		return false;
	}
}

if (!function_exists('wp_doing_cron')) {
	function wp_doing_cron() {
		return false;
	}
}

if (!function_exists('wp_schedule_event')) {
	function wp_schedule_event($timestamp, $recurrence, $hook) {
		$GLOBALS['ppspb_test']['scheduled'][$hook]  = (int) $timestamp;
		$GLOBALS['ppspb_test']['recurrence'][$hook] = $recurrence;
		return true;
	}
}

if (!function_exists('is_multisite')) {
	function is_multisite() {
		return false;
	}
}

if (!function_exists('current_user_can')) {
	function current_user_can($capability) {
		return 'manage_options' === $capability;
	}
}
