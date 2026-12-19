<?php
/**
 * Edge Page Caching health: warn when Cloudflare cannot cache HTML because of the origin's Cache-Control.
 *
 * With Cloudways Edge Page Caching on, Cloudflare caches HTML only when the origin allows shared caching. Breeze's
 * "Browser Cache" .htaccess block sets `ExpiresByType text/html "access plus 0 seconds"` (mod_expires), which sends
 * `Cache-Control: max-age=0`. Older Breeze blocks also sent `s-maxage`; current Breeze (2.6.x) does not, so once
 * the block is rewritten every page is BYPASSed at the edge and every visit reaches PHP. Sites that send no
 * Cache-Control at all for HTML are still cached.
 *
 * That header comes from Apache, so PHP's headers_list() never sees it. Detection therefore:
 *  1. reads the site's .htaccess (cheap, on the settings screen and in Site Health): an HTML max-age=0 rule with no
 *     s-maxage anywhere = at risk;
 *  2. on request, fetches the home page twice through Cloudflare and reports CF-Cache-Status (the real symptom).
 *
 * Fix used on the fleet (outside Breeze's markers so Breeze does not rewrite it):
 *   # BEGIN PP edge s-maxage
 *   <IfModule mod_headers.c>
 *   Header append Cache-Control "s-maxage=86400"
 *   </IfModule>
 *   # END PP edge s-maxage
 *
 * The plugin only warns and shows that snippet; it never edits .htaccess.
 *
 * @package Breeze_Smart_Purge
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!defined('PPSPB_EDGE_LIVE_CHECK_TRANSIENT')) {
	define('PPSPB_EDGE_LIVE_CHECK_TRANSIENT', 'ppspb_edge_live_check');
}

// --------------------------------------------------------------------
// Pure helpers (unit-tested without WordPress)
// --------------------------------------------------------------------

/**
 * Non-comment lines of an .htaccess file.
 *
 * @param string $text File contents.
 * @return string[]
 */
function ppspb_htaccess_active_lines($text) {
	$lines = preg_split('/\r\n|\r|\n/', (string) $text);
	$out   = array();
	foreach ($lines as $line) {
		$trim = trim($line);
		if ('' === $trim || '#' === $trim[0]) {
			continue;
		}
		$out[] = $trim;
	}
	return $out;
}

/**
 * What an .htaccess file does to HTML caching.
 *
 * @param string $text File contents.
 * @return array{html_max_age_zero:bool,s_maxage:bool,at_risk:bool}
 */
function ppspb_htaccess_html_cache_rules($text) {
	$zero = false;
	$smax = false;
	foreach (ppspb_htaccess_active_lines($text) as $line) {
		if (preg_match('#^ExpiresByType\s+text/html\s+"?(?:access|now|modification|A|M)\s*(?:plus\s+)?0\s*(?:seconds?)?"?\s*$#i', $line)
			|| preg_match('#^ExpiresByType\s+text/html\s+"?[AM]0"?\s*$#i', $line)
			|| preg_match('#^Header\s+(?:always\s+)?(?:set|append|merge)\s+Cache-Control\s+"[^"]*\b(?:max-age=0|no-cache|no-store|private)\b#i', $line)) {
			$zero = true;
		}
		if (preg_match('#s-maxage\s*=\s*[1-9]#i', $line)) {
			$smax = true;
		}
	}
	return array(
		'html_max_age_zero' => $zero,
		's_maxage'          => $smax,
		'at_risk'           => $zero && !$smax,
	);
}

/**
 * Whether a Cache-Control value lets a shared cache (Cloudflare) store the page.
 *
 * @param string $cache_control Header value ('' = header absent).
 * @return bool
 */
function ppspb_cache_control_allows_edge($cache_control) {
	$cc = strtolower((string) $cache_control);
	if ('' === trim($cc)) {
		return true; // No header: the Cloudways edge caches it.
	}
	// private / no-store / no-cache win over s-maxage (Breeze's Hybrid block appends s-maxage to every response,
	// private pages included).
	if (preg_match('/\b(?:no-cache|no-store|private)\b/', $cc)) {
		return false;
	}
	if (preg_match('/\bs-maxage\s*=\s*[1-9]/', $cc)) {
		return true;
	}
	return !preg_match('/(?<![-\w])max-age\s*=\s*0\b/', $cc);
}

/**
 * How long a browser may keep a response without asking again, from its Cache-Control and Expires headers.
 *
 * s-maxage is for shared caches and is ignored; max-age wins over Expires (RFC 9111).
 *
 * @param array    $probe cache_control, expires, date (header values; '' or missing = absent).
 * @param int|null $now   Fallback for a missing Date header.
 * @return int|null Seconds (0 = must revalidate), or null when neither header says.
 */
function ppspb_browser_ttl_seconds(array $probe, $now = null) {
	$cc = strtolower(isset($probe['cache_control']) ? (string) $probe['cache_control'] : '');
	if (preg_match('/\b(?:no-store|no-cache)\b/', $cc)) {
		return 0;
	}
	if (preg_match('/(?<![-\w])max-age\s*=\s*"?(\d+)/', $cc, $m)) {
		return (int) $m[1];
	}
	$expires = isset($probe['expires']) ? trim((string) $probe['expires']) : '';
	if ('' === $expires) {
		return null;
	}
	$exp_ts = strtotime($expires);
	if (false === $exp_ts) {
		return 0; // Invalid Expires (e.g. "0") means already expired.
	}
	$date_ts = isset($probe['date']) && '' !== (string) $probe['date'] ? strtotime((string) $probe['date']) : false;
	$base    = false !== $date_ts ? $date_ts : (null === $now ? time() : (int) $now);
	return max(0, $exp_ts - $base);
}

/**
 * Longest browser lifetime the live check saw on the home page, or null when it could not tell.
 *
 * Only probes that came back 200 count.
 *
 * @param array|null $live Stored live check (first, second).
 * @return int|null
 */
function ppspb_edge_live_browser_ttl($live) {
	if (!is_array($live)) {
		return null;
	}
	$ttl = null;
	foreach (array('first', 'second') as $k) {
		if (empty($live[$k]) || !is_array($live[$k]) || !empty($live[$k]['error'])) {
			continue;
		}
		if (isset($live[$k]['status']) && 200 !== (int) $live[$k]['status']) {
			continue;
		}
		$t = ppspb_browser_ttl_seconds($live[$k], isset($live['time']) ? (int) $live['time'] : null);
		if (null !== $t && (null === $ttl || $t > $ttl)) {
			$ttl = $t;
		}
	}
	return $ttl;
}

/**
 * Longest browser lifetime for HTML before the plugin warns (seconds).
 *
 * @return int
 */
function ppspb_edge_browser_ttl_limit() {
	return (int) apply_filters('ppspb_edge_browser_ttl_limit', 3600);
}

/**
 * Verdict from two consecutive requests to the home page through Cloudflare.
 *
 * @param array $first  status, cf_cache_status, cache_control, cf_mitigated, cf_ray, error.
 * @param array $second Same keys.
 * @return string caching|bypass|challenged|no_cloudflare|inconclusive|error
 */
function ppspb_edge_live_verdict(array $first, array $second) {
	foreach (array($first, $second) as $r) {
		if (!empty($r['error'])) {
			return 'error';
		}
		if (!empty($r['cf_mitigated'])) {
			return 'challenged';
		}
	}
	$statuses = array(
		strtoupper((string) (isset($first['cf_cache_status']) ? $first['cf_cache_status'] : '')),
		strtoupper((string) (isset($second['cf_cache_status']) ? $second['cf_cache_status'] : '')),
	);
	if ('' === $statuses[0] && '' === $statuses[1] && empty($first['cf_ray'])) {
		return 'no_cloudflare';
	}
	if (in_array('HIT', $statuses, true) || in_array('REVALIDATED', $statuses, true) || in_array('UPDATING', $statuses, true) || in_array('STALE', $statuses, true)) {
		return 'caching';
	}
	if (in_array('BYPASS', $statuses, true) || in_array('DYNAMIC', $statuses, true)) {
		return 'bypass';
	}
	// MISS twice: Cloudflare looked but stored nothing; decide from what the origin sent.
	$cc = isset($second['cache_control']) ? $second['cache_control'] : '';
	return ppspb_cache_control_allows_edge($cc) ? 'inconclusive' : 'bypass';
}

// --------------------------------------------------------------------
// WordPress glue
// --------------------------------------------------------------------

/**
 * Path of the site's root .htaccess.
 *
 * @return string
 */
function ppspb_htaccess_path() {
	$root = function_exists('get_home_path') ? get_home_path() : ABSPATH;
	return trailingslashit($root) . '.htaccess';
}

/**
 * .htaccess HTML caching rules on this site, or null when the file cannot be read.
 *
 * @return array|null
 */
function ppspb_htaccess_rules_on_site() {
	$path = ppspb_htaccess_path();
	if (!is_readable($path)) {
		return null;
	}
	$text = file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file read.
	return false === $text ? null : ppspb_htaccess_html_cache_rules($text);
}

/**
 * Edge on by evidence or by choice (not merely "unknown, treated as on").
 *
 * @param array $status ppspb_edge_page_caching_status().
 * @return bool
 */
function ppspb_edge_confirmed_on(array $status) {
	return $status['active'] && in_array($status['reason'], array('header_seen', 'forced_on', 'filter'), true);
}

/**
 * Whether to warn that Cloudflare is not caching HTML.
 *
 * warn: edge on but HTML not cached. browser_warn: the home page reached a browser with a long lifetime (seen by
 * the live check), so visitors keep it and a purge cannot reach them.
 *
 * @return array{warn:bool,browser_warn:bool,browser_ttl:int|null,rules:array|null,live:array|null}
 */
function ppspb_edge_header_health() {
	$status = ppspb_edge_page_caching_status();
	$rules  = ppspb_htaccess_rules_on_site();
	$live   = get_transient(PPSPB_EDGE_LIVE_CHECK_TRANSIENT);
	$live   = is_array($live) ? $live : null;

	$warn = false;
	if (ppspb_breeze_cf_enabled() && ppspb_edge_confirmed_on($status)) {
		$warn = ($rules && $rules['at_risk']) || ($live && 'bypass' === $live['verdict']);
		if ($live && 'caching' === $live['verdict']) {
			$warn = false; // Real evidence wins over the file reading.
		}
	}

	$browser_ttl  = ppspb_edge_live_browser_ttl($live);
	$browser_warn = ppspb_breeze_cf_enabled() && null !== $browser_ttl && $browser_ttl > ppspb_edge_browser_ttl_limit();

	return array(
		'warn'         => $warn,
		'browser_warn' => $browser_warn,
		'browser_ttl'  => $browser_ttl,
		'rules'        => $rules,
		'live'         => $live,
	);
}

/**
 * One request to the home page through Cloudflare, reduced to the headers that matter.
 *
 * @return array
 */
function ppspb_edge_live_probe() {
	$resp = wp_remote_get(
		home_url('/'),
		array(
			'timeout'     => 20,
			'redirection' => 3,
			'user-agent'  => 'PixelParade-Smart-Purge-Edge-Check/' . PPSPB_VERSION,
		)
	);
	if (is_wp_error($resp)) {
		return array('error' => $resp->get_error_message());
	}
	return array(
		'status'          => (int) wp_remote_retrieve_response_code($resp),
		'cf_cache_status' => (string) wp_remote_retrieve_header($resp, 'cf-cache-status'),
		'cache_control'   => (string) wp_remote_retrieve_header($resp, 'cache-control'),
		'cf_mitigated'    => (string) wp_remote_retrieve_header($resp, 'cf-mitigated'),
		'cf_ray'          => (string) wp_remote_retrieve_header($resp, 'cf-ray'),
		'expires'         => (string) wp_remote_retrieve_header($resp, 'expires'),
		'date'            => (string) wp_remote_retrieve_header($resp, 'date'),
		'error'           => '',
	);
}

/**
 * admin-post: run the live check (two requests) and store the result for a day.
 */
function ppspb_edge_live_check_handler() {
	check_admin_referer('ppspb_edge_live_check');
	if (!current_user_can('manage_options')) {
		wp_die(esc_html__('Sorry, you are not allowed to do this.', 'smart-purge-for-breeze-cache'), '', array('response' => 403));
	}

	$first  = ppspb_edge_live_probe();
	$second = ppspb_edge_live_probe();
	set_transient(
		PPSPB_EDGE_LIVE_CHECK_TRANSIENT,
		array(
			'time'    => time(),
			'verdict' => ppspb_edge_live_verdict($first, $second),
			'first'   => $first,
			'second'  => $second,
		),
		DAY_IN_SECONDS
	);

	wp_safe_redirect(admin_url('options-general.php?page=' . PPSPB_PLUGIN_SLUG . '#ppspb-edge-health'));
	exit;
}

/**
 * Settings-screen block: warning (with the fix snippet), live check result and button.
 *
 * @return string HTML.
 */
function ppspb_edge_header_health_html() {
	if (!ppspb_breeze_cf_enabled()) {
		return '';
	}
	$health = ppspb_edge_header_health();
	$html   = '<div id="ppspb-edge-health" style="margin: 0 0 15px 0;">';

	if ($health['warn']) {
		$snippet = "# BEGIN PP edge s-maxage\n<IfModule mod_headers.c>\nHeader append Cache-Control \"s-maxage=86400\"\n</IfModule>\n# END PP edge s-maxage";
		$html   .= '<div class="notice notice-error inline" style="margin: 0 0 8px 0;"><p><strong>'
			. esc_html__('Edge Page Caching is on, but pages send no s-maxage: Cloudflare is not caching HTML.', 'smart-purge-for-breeze-cache')
			. '</strong> '
			. esc_html__('Breeze\'s browser-cache rules send "Cache-Control: max-age=0" for HTML, so every visit skips the edge and builds the page in PHP. Add this block to the site\'s .htaccess, outside Breeze\'s own markers so Breeze does not rewrite it:', 'smart-purge-for-breeze-cache')
			. '</p><pre style="background:#f6f7f7; padding:8px; overflow:auto;">' . esc_html($snippet) . '</pre></div>';
	}

	if ($health['browser_warn']) {
		$html .= '<div class="notice notice-error inline" style="margin: 0 0 8px 0;"><p><strong>'
			. esc_html(sprintf(
				/* translators: %s: time span such as "30 days" */
				__('Cloudflare served the home page with a browser cache lifetime of %s.', 'smart-purge-for-breeze-cache'),
				human_time_diff(0, (int) $health['browser_ttl'])
			))
			. '</strong> '
			. esc_html__('Visitors\' browsers keep that copy without asking again, and no purge can reach them. Make sure the origin sends HTML with "max-age=0" (Breeze\'s browser-cache rules), then purge Cloudflare so the edge drops the long-lived copy, and run this check again.', 'smart-purge-for-breeze-cache')
			. '</p></div>';
	}

	$live = $health['live'];
	if ($live) {
		$labels = array(
			'caching'       => __('Cloudflare is caching HTML', 'smart-purge-for-breeze-cache'),
			'bypass'        => __('Cloudflare is NOT caching HTML (BYPASS/DYNAMIC)', 'smart-purge-for-breeze-cache'),
			'challenged'    => __('Cloudflare challenged the check (bot protection); result unknown', 'smart-purge-for-breeze-cache'),
			'no_cloudflare' => __('the home page did not come through Cloudflare', 'smart-purge-for-breeze-cache'),
			'inconclusive'  => __('Cloudflare missed twice; run the check again in a minute', 'smart-purge-for-breeze-cache'),
			'error'         => __('the check failed', 'smart-purge-for-breeze-cache'),
		);
		$verdict = isset($labels[$live['verdict']]) ? $labels[$live['verdict']] : $live['verdict'];
		$detail  = isset($live['second']['cf_cache_status']) ? sprintf(
			' (CF-Cache-Status %s then %s; Cache-Control "%s"%s)',
			isset($live['first']['cf_cache_status']) && '' !== $live['first']['cf_cache_status'] ? $live['first']['cf_cache_status'] : '-',
			'' !== $live['second']['cf_cache_status'] ? $live['second']['cf_cache_status'] : '-',
			isset($live['second']['cache_control']) ? $live['second']['cache_control'] : '',
			!empty($live['second']['expires']) ? '; Expires "' . $live['second']['expires'] . '"' : ''
		) : '';
		$html .= '<p class="description" style="margin:0 0 6px 0;">' . esc_html(sprintf(
			/* translators: 1: time span, 2: verdict */
			__('Last Cloudflare check %1$s ago: %2$s', 'smart-purge-for-breeze-cache'),
			human_time_diff((int) $live['time'], time()),
			$verdict
		) . $detail) . '</p>';
	}

	$url   = wp_nonce_url(admin_url('admin-post.php?action=ppspb_edge_live_check'), 'ppspb_edge_live_check');
	$html .= '<a class="button button-secondary" href="' . esc_url($url) . '">' . esc_html__('Check Cloudflare now', 'smart-purge-for-breeze-cache') . '</a> '
		. '<span class="description">' . esc_html__('Requests the home page twice through Cloudflare and reports whether HTML is cached.', 'smart-purge-for-breeze-cache') . '</span>';

	return $html . '</div>';
}

/**
 * Site Health tests.
 *
 * @param array $tests Tests.
 * @return array
 */
function ppspb_edge_header_site_health_tests($tests) {
	$tests['direct']['ppspb_edge_html_caching'] = array(
		'label' => __('Cloudflare edge caching of HTML', 'smart-purge-for-breeze-cache'),
		'test'  => 'ppspb_edge_header_site_health_result',
	);
	return $tests;
}

/**
 * Site Health result.
 *
 * @return array
 */
function ppspb_edge_header_site_health_result() {
	$health = ppspb_edge_header_health();
	$bad    = $health['warn'] || $health['browser_warn'];
	$desc   = array();
	if ($health['warn']) {
		$desc[] = __('Pages send "Cache-Control: max-age=0" without s-maxage, so Cloudflare bypasses them and every visit is built in PHP.', 'smart-purge-for-breeze-cache');
	}
	if ($health['browser_warn']) {
		$desc[] = sprintf(
			/* translators: %s: time span such as "30 days" */
			__('The last Cloudflare check saw the home page with a browser cache lifetime of %s: visitors keep that copy and a purge cannot reach them.', 'smart-purge-for-breeze-cache'),
			human_time_diff(0, (int) $health['browser_ttl'])
		);
	}
	if (!$bad) {
		$desc[] = __('Either Edge Page Caching is off, or the origin lets Cloudflare cache HTML.', 'smart-purge-for-breeze-cache');
	}
	return array(
		'label'       => $health['warn']
			? __('Edge Page Caching is on but Cloudflare is not caching HTML', 'smart-purge-for-breeze-cache')
			: ($health['browser_warn']
				? __('Cloudflare is serving HTML that browsers keep for a long time', 'smart-purge-for-breeze-cache')
				: __('No Cloudflare HTML caching problem found', 'smart-purge-for-breeze-cache')),
		'status'      => $bad ? 'critical' : 'good',
		'badge'       => array(
			'label' => __('Performance', 'smart-purge-for-breeze-cache'),
			'color' => $bad ? 'red' : 'blue',
		),
		'description' => '<p>' . esc_html(implode(' ', $desc)) . '</p>',
		'actions'     => $bad
			? '<p><a href="' . esc_url(admin_url('options-general.php?page=' . PPSPB_PLUGIN_SLUG . '#ppspb-edge-health')) . '">' . esc_html__('See the fix in Smart Purge settings', 'smart-purge-for-breeze-cache') . '</a></p>'
			: '',
		'test'        => 'ppspb_edge_html_caching',
	);
}

/**
 * Register hooks.
 */
function ppspb_edge_header_register_hooks() {
	add_action('admin_post_ppspb_edge_live_check', 'ppspb_edge_live_check_handler');
	add_filter('site_status_tests', 'ppspb_edge_header_site_health_tests');
}
