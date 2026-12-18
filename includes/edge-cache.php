<?php
/**
 * Cloudflare Edge Page Caching awareness for Breeze "clear all" purges.
 *
 * Breeze resets the whole Cloudflare cache (Breeze_CloudFlare_Helper::reset_all_cache(),
 * microservice endpoint `purge-fpc-domain`) on every `breeze_clear_all_cache` (plugin-update
 * batches, settings saves) and on its timed `breeze_purge_cache` cron. That reset empties
 * images, CSS, JS and fonts too. It is only needed when Cloudflare holds HTML, i.e. when
 * Cloudways "Edge Page Caching" is on.
 *
 * Detection: with Edge Page Caching on, requests from the Cloudflare edge carry `X-CF-EDGE`
 * (Cloudways' Varnish VCL pipes such requests straight to Apache), so PHP sees
 * `$_SERVER['HTTP_X_CF_EDGE']`. With it off, requests still arrive through Cloudflare
 * (`CF-Ray`) but without that header. Last-seen times live in one small autoloaded option,
 * written at most once an hour. No recent evidence = treat edge as ON (old behaviour).
 *
 * Gate: Breeze's reset_all_cache() skips a request when its private per-request map
 * `$processed_home_urls` already holds the key for this home URL. Around automatic purges we
 * pre-mark that key (edge off, or edge on but purged moments ago) and remove our mark when
 * the action ends. If a Breeze version drops that map, the gate cannot suppress anything and
 * Breeze purges exactly as before.
 *
 * All functions are side-effect free on load; hooks are added by ppspb_edge_register_hooks().
 *
 * @package Breeze_Smart_Purge
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!defined('PPSPB_EDGE_STATE_OPTION')) {
	define('PPSPB_EDGE_STATE_OPTION', 'ppspb_edge_state');
}
if (!defined('PPSPB_EDGE_LAST_PURGE_OPTION')) {
	define('PPSPB_EDGE_LAST_PURGE_OPTION', 'ppspb_edge_last_purge');
}
if (!defined('PPSPB_EDGE_TRAILING_HOOK')) {
	define('PPSPB_EDGE_TRAILING_HOOK', 'ppspb_edge_trailing_purge');
}

// --------------------------------------------------------------------
// Pure helpers (unit-tested without WordPress)
// --------------------------------------------------------------------

/**
 * Normalize the edge mode setting.
 *
 * @param mixed $mode Raw value.
 * @return string auto|on|off
 */
function ppspb_edge_normalize_mode($mode) {
	$mode = is_string($mode) ? strtolower(trim($mode)) : '';
	return in_array($mode, array('auto', 'on', 'off'), true) ? $mode : 'auto';
}

/**
 * Read the request signals that matter for edge detection.
 *
 * @param array $server $_SERVER-shaped array.
 * @return array{edge:bool,cf:bool,get:bool}
 */
function ppspb_edge_request_signals(array $server) {
	$edge = isset($server['HTTP_X_CF_EDGE']) && '' !== trim((string) $server['HTTP_X_CF_EDGE']);
	$cf   = isset($server['HTTP_CF_RAY']) && '' !== trim((string) $server['HTTP_CF_RAY']);
	$verb = isset($server['REQUEST_METHOD']) ? strtoupper((string) $server['REQUEST_METHOD']) : 'GET';

	return array(
		'edge' => $edge,
		'cf'   => $cf,
		'get'  => in_array($verb, array('GET', 'HEAD'), true),
	);
}

/**
 * Next observation state, or null when nothing needs writing.
 *
 * @param array $state                 Stored state: edge / noedge unix times.
 * @param int   $now                   Current unix time.
 * @param bool  $has_edge_header       Request carried X-CF-EDGE.
 * @param bool  $is_cf_anonymous_get   Anonymous front-end GET that came through Cloudflare.
 * @param int   $throttle              Minimum seconds between writes of the same field.
 * @return array|null
 */
function ppspb_edge_next_state(array $state, $now, $has_edge_header, $is_cf_anonymous_get, $throttle = 3600) {
	if ($has_edge_header) {
		$field = 'edge';
	} elseif ($is_cf_anonymous_get) {
		$field = 'noedge';
	} else {
		return null;
	}

	$last = isset($state[$field]) ? (int) $state[$field] : 0;
	if ($last > 0 && ($now - $last) < $throttle) {
		return null;
	}

	$state[$field] = (int) $now;
	return $state;
}

/**
 * Decide whether Edge Page Caching is active.
 *
 * @param array  $state  Stored state.
 * @param int    $now    Current unix time.
 * @param string $mode   auto|on|off.
 * @param int    $window Seconds a sighting stays valid.
 * @return array{active:bool,reason:string}
 */
function ppspb_edge_evaluate(array $state, $now, $mode, $window) {
	$mode = ppspb_edge_normalize_mode($mode);
	if ('on' === $mode) {
		return array('active' => true, 'reason' => 'forced_on');
	}
	if ('off' === $mode) {
		return array('active' => false, 'reason' => 'forced_off');
	}

	$edge   = isset($state['edge']) ? (int) $state['edge'] : 0;
	$noedge = isset($state['noedge']) ? (int) $state['noedge'] : 0;

	if ($edge > 0 && ($now - $edge) <= $window) {
		return array('active' => true, 'reason' => 'header_seen');
	}
	if ($noedge > 0 && ($now - $noedge) <= $window) {
		return array('active' => false, 'reason' => 'header_absent');
	}

	// No recent evidence either way: keep purging the edge (safe, pre-1.1.18 behaviour).
	return array('active' => true, 'reason' => 'unknown');
}

/**
 * What to do with Breeze's full Cloudflare reset for one automatic purge.
 *
 * @param bool     $edge_active Edge Page Caching active.
 * @param bool     $explicit    A person asked for this purge (toolbar / Purge All).
 * @param int|null $last_purge  Unix time of the last allowed reset, or null.
 * @param int      $now         Current unix time.
 * @param int      $debounce    Seconds within which a repeat reset is deferred.
 * @return string allow|suppress|defer
 */
function ppspb_edge_purge_decision($edge_active, $explicit, $last_purge, $now, $debounce) {
	if ($explicit) {
		return 'allow';
	}
	if (!$edge_active) {
		return 'suppress';
	}
	if (null !== $last_purge && $debounce > 0 && ($now - (int) $last_purge) < $debounce) {
		return 'defer';
	}
	return 'allow';
}

/**
 * Breeze's dedup key for a domain reset of one home URL.
 *
 * Mirrors Breeze_CloudFlare_Helper::reset_all_cache(): hash('sha256', serialize($home_url))
 * computed on array( trailingslashit( home_url() ) ) before any URL rewriting.
 *
 * @param string $home Home URL.
 * @return string
 */
function ppspb_breeze_cf_domain_key($home) {
	$home = rtrim((string) $home, '/\\') . '/';
	return hash('sha256', serialize(array($home)));
}

// --------------------------------------------------------------------
// Breeze internals bridge
// --------------------------------------------------------------------

/**
 * Read or change Breeze_CloudFlare_Helper's private per-request dedup map.
 *
 * @param string $op  has|add|remove
 * @param string $key Dedup key.
 * @return bool|null Null when the Breeze internals are not available.
 */
function ppspb_breeze_cf_dedup($op, $key) {
	static $accessor = null;

	if (null === $accessor) {
		$accessor = false;
		if (class_exists('Breeze_CloudFlare_Helper')) {
			try {
				$prop = new ReflectionProperty('Breeze_CloudFlare_Helper', 'processed_home_urls');
				if ($prop->isStatic()) {
					$accessor = Closure::bind(
						static function ($op, $key) {
							if ('has' === $op) {
								return isset(self::$processed_home_urls[$key]);
							}
							if ('add' === $op) {
								self::$processed_home_urls[$key] = true;
								return true;
							}
							if ('remove' === $op) {
								unset(self::$processed_home_urls[$key]);
								return true;
							}
							return null;
						},
						null,
						'Breeze_CloudFlare_Helper'
					);
				}
			} catch (Throwable $e) {
				$accessor = false;
			}
		}
	}

	if (!$accessor) {
		return null;
	}

	try {
		return $accessor($op, $key);
	} catch (Throwable $e) {
		return null;
	}
}

/**
 * Whether this Breeze version lets the gate suppress a reset.
 *
 * @return bool
 */
function ppspb_breeze_cf_gate_supported() {
	return null !== ppspb_breeze_cf_dedup('has', '');
}

/**
 * Breeze Cloudflare integration is present and configured (Cloudways CDN constants).
 *
 * @return bool
 */
function ppspb_breeze_cf_enabled() {
	return class_exists('Breeze_CloudFlare_Helper')
		&& method_exists('Breeze_CloudFlare_Helper', 'is_cloudflare_enabled')
		&& Breeze_CloudFlare_Helper::is_cloudflare_enabled();
}

// --------------------------------------------------------------------
// WordPress glue
// --------------------------------------------------------------------

/**
 * Seconds a header sighting counts as current (default 48 h).
 *
 * @return int
 */
function ppspb_edge_window_seconds() {
	return max(3600, (int) apply_filters('ppspb_edge_detection_window', 2 * 86400));
}

/**
 * Seconds within which a second automatic edge reset is deferred (default 120).
 *
 * @return int
 */
function ppspb_edge_debounce_seconds() {
	return max(0, (int) apply_filters('ppspb_edge_purge_debounce_seconds', 120));
}

/**
 * Edge mode from settings.
 *
 * @return string auto|on|off
 */
function ppspb_edge_get_mode() {
	$settings = get_option('ppspb_settings', array());
	$mode     = is_array($settings) && isset($settings['edge_mode']) ? $settings['edge_mode'] : 'auto';
	return ppspb_edge_normalize_mode($mode);
}

/**
 * Stored observation state.
 *
 * @return array
 */
function ppspb_edge_get_state() {
	$state = get_option(PPSPB_EDGE_STATE_OPTION, array());
	return is_array($state) ? $state : array();
}

/**
 * Full detection status (for the gate and the settings screen).
 *
 * @return array{active:bool,reason:string,mode:string,edge:int,noedge:int}
 */
function ppspb_edge_page_caching_status() {
	$state  = ppspb_edge_get_state();
	$mode   = ppspb_edge_get_mode();
	$result = ppspb_edge_evaluate($state, time(), $mode, ppspb_edge_window_seconds());

	/**
	 * Force Edge Page Caching detection either way.
	 *
	 * @param bool  $active Detected state.
	 * @param array $result active + reason (header_seen|header_absent|unknown|forced_on|forced_off).
	 */
	$filtered = (bool) apply_filters('ppspb_edge_page_caching_active', $result['active'], $result);
	if ($filtered !== $result['active']) {
		$result = array('active' => $filtered, 'reason' => 'filter');
	}

	$result['mode']   = $mode;
	$result['edge']   = isset($state['edge']) ? (int) $state['edge'] : 0;
	$result['noedge'] = isset($state['noedge']) ? (int) $state['noedge'] : 0;
	return $result;
}

/**
 * Edge Page Caching active for this site.
 *
 * @return bool
 */
function ppspb_edge_page_caching_active() {
	$status = ppspb_edge_page_caching_status();
	return $status['active'];
}

/**
 * Record whether front-end requests carry X-CF-EDGE (template_redirect, cheap).
 */
function ppspb_edge_record_observation() {
	if (!isset($_SERVER) || !is_array($_SERVER)) {
		return;
	}
	// Only presence of two headers and the request verb are read; nothing is stored or echoed.
	$signals = ppspb_edge_request_signals($_SERVER); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

	$anonymous_cf_get = $signals['cf'] && $signals['get']
		&& !is_admin()
		&& !(function_exists('wp_doing_ajax') && wp_doing_ajax())
		&& !(function_exists('wp_doing_cron') && wp_doing_cron())
		&& !is_user_logged_in();

	$next = ppspb_edge_next_state(ppspb_edge_get_state(), time(), $signals['edge'], $anonymous_cf_get);
	if (null !== $next) {
		update_option(PPSPB_EDGE_STATE_OPTION, $next, true);
	}
}

/**
 * Per-request gate frames (one per running breeze_clear_all_cache / breeze_purge_cache).
 *
 * @return array
 */
function &ppspb_edge_gate_context() {
	static $ctx = array('explicit' => false, 'stack' => array());
	return $ctx;
}

/**
 * Mark the coming clear-all as a purge a person asked for (never suppressed).
 *
 * @param bool $explicit Flag.
 */
function ppspb_edge_mark_explicit_purge($explicit = true) {
	$ctx             = &ppspb_edge_gate_context();
	$ctx['explicit'] = (bool) $explicit;
}

/**
 * Whether the current purge was asked for by a person.
 *
 * @return bool
 */
function ppspb_edge_purge_is_explicit() {
	$ctx      = &ppspb_edge_gate_context();
	$explicit = $ctx['explicit']
		// Breeze's own "Purge All" / "Purge Cloudflare" links (admin bar, settings screen); Breeze
		// verifies their nonces. A spoofed flag only restores the old always-reset behaviour.
		|| isset($_GET['breeze_purge']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		|| isset($_GET['breeze_purge_cloudflare']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	return (bool) apply_filters('ppspb_edge_purge_is_explicit', $explicit, current_action());
}

/**
 * Open the gate before Breeze's clear-all / timed purge runs (priority PHP_INT_MIN).
 */
function ppspb_edge_gate_open() {
	$ctx   = &ppspb_edge_gate_context();
	$frame = array('decision' => 'none', 'added' => false, 'key' => '');

	if (ppspb_breeze_cf_enabled()) {
		$key = ppspb_breeze_cf_domain_key(home_url());

		if (true === ppspb_breeze_cf_dedup('has', $key)) {
			// Breeze already reset Cloudflare in this request; its own dedup skips repeats.
			$frame['decision'] = 'already';
		} else {
			$status   = ppspb_edge_page_caching_status();
			$now      = time();
			$last     = (int) get_option(PPSPB_EDGE_LAST_PURGE_OPTION, 0);
			$debounce = ppspb_edge_debounce_seconds();
			$decision = ppspb_edge_purge_decision(
				$status['active'],
				ppspb_edge_purge_is_explicit(),
				$last > 0 ? $last : null,
				$now,
				$debounce
			);

			if ('allow' !== $decision) {
				if (true === ppspb_breeze_cf_dedup('add', $key)) {
					$frame['added'] = true;
					$frame['key']   = $key;
				} else {
					// Breeze internals changed: cannot suppress, so purge as before.
					$decision = 'allow';
				}
			}

			if ('allow' === $decision) {
				update_option(PPSPB_EDGE_LAST_PURGE_OPTION, $now, false);
				wp_clear_scheduled_hook(PPSPB_EDGE_TRAILING_HOOK);
			} elseif ('defer' === $decision && !wp_next_scheduled(PPSPB_EDGE_TRAILING_HOOK)) {
				wp_schedule_single_event($last + $debounce + 1, PPSPB_EDGE_TRAILING_HOOK);
			}

			$frame['decision'] = $decision;

			/**
			 * Fires after the gate decided what to do with Breeze's Cloudflare reset.
			 *
			 * @param string $decision allow|suppress|defer
			 * @param array  $status   Edge detection status.
			 * @param string $action   breeze_clear_all_cache|breeze_purge_cache
			 */
			do_action('ppspb_edge_purge_gate', $decision, $status, current_action());
		}
	}

	$ctx['stack'][] = $frame;
}

/**
 * Close the gate after the action ran (priority PHP_INT_MAX): drop our dedup mark.
 */
function ppspb_edge_gate_close() {
	$ctx   = &ppspb_edge_gate_context();
	$frame = array_pop($ctx['stack']);

	if (is_array($frame) && !empty($frame['added'])) {
		ppspb_breeze_cf_dedup('remove', $frame['key']);
	}
	if (empty($ctx['stack'])) {
		$ctx['explicit'] = false;
	}
}

/**
 * Decision of the innermost running gate frame.
 *
 * @return string
 */
function ppspb_edge_current_decision() {
	$ctx = &ppspb_edge_gate_context();
	if (empty($ctx['stack'])) {
		return 'none';
	}
	$frame = end($ctx['stack']);
	return isset($frame['decision']) ? $frame['decision'] : 'none';
}

/**
 * Edge on: make sure the edge is reset after a clear-all even where Breeze_Admin (which
 * resets Cloudflare itself) is not loaded, e.g. MainWP child or front-end requests.
 * Breeze's per-request dedup makes this free when Breeze already did it.
 */
function ppspb_force_cloudflare_flush() {
	if ('allow' !== ppspb_edge_current_decision()) {
		return;
	}
	if (class_exists('Breeze_CloudFlare_Helper')) {
		Breeze_CloudFlare_Helper::reset_all_cache();
	}
}

/**
 * Trailing reset for edge-on sites after a burst of clear-alls (cron).
 */
function ppspb_edge_trailing_purge() {
	if (!ppspb_breeze_cf_enabled() || !ppspb_edge_page_caching_active()) {
		return;
	}
	update_option(PPSPB_EDGE_LAST_PURGE_OPTION, time(), false);
	Breeze_CloudFlare_Helper::reset_all_cache();
}

/**
 * One-line status for the settings screen.
 *
 * @param array $status ppspb_edge_page_caching_status().
 * @return string
 */
function ppspb_edge_status_text(array $status) {
	if (!ppspb_breeze_cf_enabled()) {
		return __('Cloudflare not detected; nothing to gate. Breeze\'s Cloudways Cloudflare integration is not active on this site, so neither Breeze nor Smart Purge resets Cloudflare here and this setting has no effect.', 'smart-purge-for-breeze-cache');
	}

	$ago = static function ($ts) {
		return $ts > 0 ? sprintf(/* translators: %s: time span */ __('%s ago', 'smart-purge-for-breeze-cache'), human_time_diff($ts, time())) : __('never', 'smart-purge-for-breeze-cache');
	};

	$reasons = array(
		'header_seen'   => __('detected ON (Cloudflare edge requests seen)', 'smart-purge-for-breeze-cache'),
		'header_absent' => __('detected OFF (Cloudflare requests without the edge header)', 'smart-purge-for-breeze-cache'),
		'unknown'       => __('not detected yet, treated as ON', 'smart-purge-for-breeze-cache'),
		'forced_on'     => __('forced ON by this setting', 'smart-purge-for-breeze-cache'),
		'forced_off'    => __('forced OFF by this setting', 'smart-purge-for-breeze-cache'),
		'filter'        => __('set by the ppspb_edge_page_caching_active filter', 'smart-purge-for-breeze-cache'),
	);
	$reason = isset($reasons[$status['reason']]) ? $reasons[$status['reason']] : $status['reason'];

	$text = sprintf(
		/* translators: 1: detection state, 2: time edge header last seen, 3: time a plain Cloudflare request last seen */
		__('Status: %1$s. Edge header last seen: %2$s; plain Cloudflare request last seen: %3$s.', 'smart-purge-for-breeze-cache'),
		$reason,
		$ago($status['edge']),
		$ago($status['noedge'])
	);

	$text .= ' ' . ($status['active']
		? __('Automatic Purge All resets the whole Cloudflare cache; repeats within 2 minutes are merged into one trailing reset.', 'smart-purge-for-breeze-cache')
		: __('Automatic Purge All, settings saves and Breeze\'s timed purge leave Cloudflare alone (Breeze disk cache and Varnish are still purged).', 'smart-purge-for-breeze-cache'));

	if (!ppspb_breeze_cf_gate_supported()) {
		$text .= ' ' . __('Warning: this Breeze version cannot be gated, so Breeze still resets Cloudflare on every Purge All.', 'smart-purge-for-breeze-cache');
	}

	return $text;
}

/**
 * Register hooks (called from the main plugin file when Breeze is active).
 */
function ppspb_edge_register_hooks() {
	add_action('template_redirect', 'ppspb_edge_record_observation', 0);

	foreach (array('breeze_clear_all_cache', 'breeze_purge_cache') as $hook) {
		add_action($hook, 'ppspb_edge_gate_open', PHP_INT_MIN);
		add_action($hook, 'ppspb_edge_gate_close', PHP_INT_MAX);
	}

	add_action('breeze_clear_all_cache', 'ppspb_force_cloudflare_flush', 20);
	add_action(PPSPB_EDGE_TRAILING_HOOK, 'ppspb_edge_trailing_purge');
}
