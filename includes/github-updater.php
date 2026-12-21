<?php
/**
 * GitHub Releases update checker — agency / MainWP lane only.
 * Excluded from wordpress.org builds via .distignore.wporg.
 * Public repo: browser_download_url works without a token. Token is optional (private fork / rate limits).
 *
 * @package Breeze_Smart_Purge
 */

if (!defined('ABSPATH')) {
	exit;
}

// $GLOBALS, not a bare top-level variable: WP-CLI loads plugins inside a function, where a bare assignment stays local
// and the updater would file the release under an empty plugin key (no update offered under WP-CLI).
$GLOBALS['ppspb_main_plugin'] = dirname(__DIR__) . '/smart-purge-for-breeze-cache.php';

add_filter('pre_set_site_transient_update_plugins', 'ppspb_pre_set_github_plugin_update');
add_filter('plugins_api', 'ppspb_plugins_api_github_info', 20, 3);
add_filter('upgrader_pre_download', 'ppspb_github_authenticated_download', 10, 4);

function ppspb_get_github_repo() {
	if (defined('PPSPB_GITHUB_REPO') && PPSPB_GITHUB_REPO) {
		return PPSPB_GITHUB_REPO;
	}
	if (defined('BSP_GITHUB_REPO') && BSP_GITHUB_REPO) {
		return BSP_GITHUB_REPO;
	}
	return 'PixelParade/breeze-smart-purge-plugin';
}

function ppspb_get_github_token() {
	if (defined('PPSPB_GITHUB_TOKEN') && PPSPB_GITHUB_TOKEN) {
		return PPSPB_GITHUB_TOKEN;
	}
	if (defined('BSP_GITHUB_TOKEN') && BSP_GITHUB_TOKEN) {
		return BSP_GITHUB_TOKEN;
	}
	return '';
}

function ppspb_github_package_needs_auth($package) {
	return is_string($package) && false !== strpos($package, 'api.github.com/repos/');
}

function ppspb_github_request_args($args = array()) {
	$token = ppspb_get_github_token();
	if ($token) {
		$args['headers']['Authorization'] = 'Bearer ' . $token;
		$args['headers']['Accept']        = 'application/vnd.github+json';
	}
	if (empty($args['user-agent'])) {
		$args['user-agent'] = 'Smart-Purge-for-Breeze-Cache/' . ppspb_get_plugin_version() . '; ' . home_url('/');
	}
	return $args;
}

/**
 * Clear cached GitHub release metadata (e.g. when WordPress re-checks plugin updates).
 */
function ppspb_clear_github_release_cache() {
	delete_transient('ppspb_github_release');
}

add_action('delete_site_transient_update_plugins', 'ppspb_clear_github_release_cache');

function ppspb_get_plugin_version() {
	static $version = null;
	if (null !== $version) {
		return $version;
	}
	$main = dirname(__DIR__) . '/smart-purge-for-breeze-cache.php';
	if (!function_exists('get_plugin_data')) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$data    = get_plugin_data($main, false, false);
	$version = !empty($data['Version']) ? $data['Version'] : '0';
	return $version;
}

/**
 * Plugin icon and banner URLs for the Updates UI and View details modal.
 *
 * @return array{icons: array<string, string>, banners: array<string, string>}
 */
function ppspb_get_plugin_update_assets() {
	global $ppspb_main_plugin;

	$plugin_dir = plugin_dir_path($ppspb_main_plugin);
	$icon_1x_path = '';
	$icon_2x_path = '';

	if (file_exists($plugin_dir . 'assets/icon-512x512.png')) {
		$icon_1x_path = 'assets/icon-256x256.png';
		$icon_2x_path = 'assets/icon-512x512.png';
	} elseif (file_exists($plugin_dir . 'assets/icon-256x256.png')) {
		$icon_1x_path = 'assets/icon-128x128.png';
		$icon_2x_path = 'assets/icon-256x256.png';
	} elseif (file_exists($plugin_dir . 'assets/wporg/icon-256x256.png')) {
		$icon_1x_path = 'assets/wporg/icon-128x128.png';
		$icon_2x_path = 'assets/wporg/icon-256x256.png';
	}

	$icon_1x = $icon_1x_path ? plugins_url($icon_1x_path, $ppspb_main_plugin) : '';
	$icon_2x = $icon_2x_path ? plugins_url($icon_2x_path, $ppspb_main_plugin) : '';

	return array(
		'icons'   => array(
			'1x'      => $icon_1x,
			'2x'      => $icon_2x,
			'default' => $icon_2x ? $icon_2x : $icon_1x,
		),
		'banners' => array(
			'low'  => plugins_url('assets/wporg/banner-772x250.png', $ppspb_main_plugin),
			'high' => plugins_url('assets/wporg/banner-1544x500.png', $ppspb_main_plugin),
		),
	);
}

function ppspb_is_github_package_url($url) {
	return strpos($url, 'github.com') !== false || strpos($url, 'githubusercontent.com') !== false;
}

function ppspb_fetch_latest_github_release() {
	$cached = get_transient('ppspb_github_release');
	if (false !== $cached) {
		return $cached ? $cached : null;
	}

	$url      = 'https://api.github.com/repos/' . ppspb_get_github_repo() . '/releases/latest';
	$response = wp_remote_get($url, ppspb_github_request_args(array('timeout' => 15)));

	if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
		set_transient('ppspb_github_release', '', 15 * MINUTE_IN_SECONDS);
		return null;
	}

	$data = json_decode(wp_remote_retrieve_body($response), true);
	if (empty($data['tag_name'])) {
		set_transient('ppspb_github_release', '', 15 * MINUTE_IN_SECONDS);
		return null;
	}

	$package = '';
	if (!empty($data['assets']) && is_array($data['assets'])) {
		foreach ($data['assets'] as $asset) {
			if (!empty($asset['name']) && 'smart-purge-for-breeze-cache.zip' === $asset['name']) {
				// Public repo: browser_download_url. Private repo: API asset URL + Bearer token.
				if (!empty($asset['browser_download_url'])) {
					$package = $asset['browser_download_url'];
				} elseif (!empty($asset['url'])) {
					$package = $asset['url'];
				}
				break;
			}
		}
	}

	$release = array(
		'version' => ltrim($data['tag_name'], 'vV'),
		'package' => $package,
		'url'     => !empty($data['html_url']) ? $data['html_url'] : 'https://github.com/' . ppspb_get_github_repo(),
		'notes'   => !empty($data['body']) ? $data['body'] : '',
	);

	set_transient('ppspb_github_release', $release, HOUR_IN_SECONDS);
	return $release;
}

/**
 * Force WordPress to re-query GitHub Releases on the next update check.
 */
function ppspb_force_github_update_check() {
	ppspb_clear_github_release_cache();
	delete_site_transient('update_plugins');
}

function ppspb_pre_set_github_plugin_update($transient) {
	global $ppspb_main_plugin;

	if (!is_object($transient) || empty($transient->checked)) {
		return $transient;
	}

	$plugin_file     = plugin_basename($ppspb_main_plugin);
	$current_version = isset($transient->checked[ $plugin_file ]) ? $transient->checked[ $plugin_file ] : '';
	$release         = ppspb_fetch_latest_github_release();

	if (!$release || empty($release['version']) || empty($release['package'])) {
		return $transient;
	}

	$assets = ppspb_get_plugin_update_assets();

	$update = (object) array(
		'slug'         => 'smart-purge-for-breeze-cache',
		'plugin'       => $plugin_file,
		'new_version'  => $release['version'],
		'url'          => $release['url'],
		'package'      => $release['package'],
		'icons'        => $assets['icons'],
		'banners'      => $assets['banners'],
		'tested'       => get_bloginfo('version'),
		'requires'     => '6.0',
		'requires_php' => '7.4',
	);

	// The wordpress.org directory can match this plugin by name and list its own (older) version under no_update.
	if (version_compare($release['version'], $current_version, '>')) {
		$transient->response[ $plugin_file ] = $update;
		if (isset($transient->no_update[ $plugin_file ])) {
			unset($transient->no_update[ $plugin_file ]);
		}
	} else {
		$transient->no_update[ $plugin_file ] = $update;
		if (isset($transient->response[ $plugin_file ])) {
			unset($transient->response[ $plugin_file ]);
		}
	}

	return $transient;
}

function ppspb_plugins_api_github_info($result, $action, $args) {
	if ('plugin_information' !== $action) {
		return $result;
	}
	if (empty($args->slug) || 'smart-purge-for-breeze-cache' !== $args->slug) {
		return $result;
	}

	$release = ppspb_fetch_latest_github_release();
	if (!$release) {
		return $result;
	}

	$assets = ppspb_get_plugin_update_assets();

	return (object) array(
		'name'          => 'Smart Purge for Breeze Cache',
		'slug'          => 'smart-purge-for-breeze-cache',
		'version'       => $release['version'],
		'author'        => '<a href="https://pixelparade.co">PixelParade LLC</a>',
		'homepage'      => 'https://pixelparade.co',
		'requires'      => '6.0',
		'requires_php'  => '7.4',
		'download_link' => $release['package'],
		'icons'         => $assets['icons'],
		'banners'       => $assets['banners'],
		'sections'      => array(
			'description' => 'Intelligently purges CPT archives, taxonomies, and page-builder hub pages via Breeze and Cloudflare.',
			'changelog'   => !empty($release['notes']) ? wp_kses_post($release['notes']) : '',
		),
	);
}

function ppspb_github_authenticated_download($reply, $package, $upgrader, $hook_extra = null) {
	global $ppspb_main_plugin;

	if (false !== $reply) {
		return $reply;
	}
	if (!ppspb_is_github_package_url($package)) {
		return $reply;
	}

	$plugin_file = plugin_basename($ppspb_main_plugin);
	if (!empty($hook_extra['plugin']) && $hook_extra['plugin'] !== $plugin_file) {
		return $reply;
	}

	$token = ppspb_get_github_token();
	if (!$token || !ppspb_github_package_needs_auth($package)) {
		return $reply;
	}

	$response = wp_remote_get(
		$package,
		array(
			'timeout' => 300,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/octet-stream',
			),
		)
	);

	if (is_wp_error($response)) {
		return $response;
	}

	if (200 !== (int) wp_remote_retrieve_response_code($response)) {
		return new WP_Error(
			'ppspb_github_download_failed',
			__('GitHub release download failed. Check PPSPB_GITHUB_TOKEN in wp-config.php.', 'smart-purge-for-breeze-cache')
		);
	}

	$tmp = wp_tempnam($package);
	if (!$tmp) {
		return new WP_Error('ppspb_temp_file', __('Could not create a temporary file for the update.', 'smart-purge-for-breeze-cache'));
	}

	file_put_contents($tmp, wp_remote_retrieve_body($response));
	return $tmp;
}
