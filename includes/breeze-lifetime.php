<?php
/**
 * Breeze "Purge Cache After" (cache lifetime) advice.
 *
 * Breeze's default lifetime is 1440 minutes. Every day its `breeze_purge_cache` cron then empties the Breeze disk
 * cache and Varnish (and Cloudflare, see edge-cache.php), so every page is cold the next morning. A cold page costs a
 * full WordPress build (measured on a Cloudways server: 2.75 s / 210 MB) against 13-42 ms / 4 MB for a Breeze disk
 * hit. Content saves still purge their own URL plus Smart Purge hub pages, so a longer lifetime only stops the
 * blanket timed wipe.
 *
 * The plugin only advises: a notice on its settings screen, a Site Health recommendation, and a one-click button.
 * It never changes the lifetime by itself.
 *
 * @package Breeze_Smart_Purge
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!defined('PPSPB_BREEZE_RECOMMENDED_TTL')) {
	define('PPSPB_BREEZE_RECOMMENDED_TTL', 10080); // 7 days, in minutes.
}

// --------------------------------------------------------------------
// Pure helpers (unit-tested without WordPress)
// --------------------------------------------------------------------

/**
 * Breeze timed-purge lifetime in minutes from the breeze_basic_settings array.
 *
 * Breeze reads `breeze-b-ttl` (older installs only had `breeze-ttl`); missing means Breeze's default 1440.
 *
 * @param mixed $basic breeze_basic_settings option value.
 * @return int Minutes; 0 means the timed purge is off.
 */
function ppspb_breeze_lifetime_minutes($basic) {
	if (!is_array($basic)) {
		return 1440;
	}
	foreach (array('breeze-b-ttl', 'breeze-ttl') as $key) {
		if (isset($basic[$key]) && '' !== $basic[$key] && is_numeric($basic[$key])) {
			return max(0, (int) $basic[$key]);
		}
	}
	return 1440;
}

/**
 * Whether the lifetime is short enough to recommend a longer one.
 *
 * @param int $minutes Lifetime in minutes.
 * @param int $kept    Lifetime an admin chose to keep ("Keep N minutes"), 0 when none.
 * @return bool
 */
function ppspb_breeze_lifetime_needs_notice($minutes, $kept = 0) {
	$minutes = (int) $minutes;
	if ($minutes > 0 && (int) $kept === $minutes) {
		return false;
	}
	return $minutes > 0 && $minutes <= 1440;
}

/**
 * Apply a lifetime to Breeze's two option arrays (same keys Breeze's settings screen writes).
 *
 * @param mixed $basic   breeze_basic_settings.
 * @param mixed $varnish breeze_varnish_cache.
 * @param int   $minutes Lifetime in minutes.
 * @return array{0:array,1:array} New basic and varnish arrays.
 */
function ppspb_breeze_apply_lifetime($basic, $varnish, $minutes) {
	$basic   = is_array($basic) ? $basic : array();
	$varnish = is_array($varnish) ? $varnish : array();
	$minutes = (int) $minutes;

	$basic['breeze-b-ttl'] = $minutes;
	if (array_key_exists('breeze-ttl', $basic)) {
		$basic['breeze-ttl'] = $minutes;
	}
	$varnish['breeze-ttl'] = $minutes;

	return array($basic, $varnish);
}

// --------------------------------------------------------------------
// WordPress glue
// --------------------------------------------------------------------

/**
 * Current Breeze lifetime on this site, or null when Breeze is not active.
 *
 * @return int|null
 */
function ppspb_breeze_current_lifetime() {
	if (!defined('BREEZE_VERSION')) {
		return null;
	}
	return ppspb_breeze_lifetime_minutes(get_option('breeze_basic_settings', array()));
}

/**
 * Lifetime an admin chose to keep on purpose, 0 when none. A different lifetime brings the advice back.
 *
 * @return int
 */
function ppspb_breeze_lifetime_kept() {
	return (int) get_option('ppspb_breeze_ttl_kept', 0);
}

/**
 * Remember the current lifetime as kept on purpose, so the advice stops showing for it.
 *
 * @return bool
 */
function ppspb_breeze_keep_lifetime() {
	$minutes = ppspb_breeze_current_lifetime();
	if (null === $minutes || $minutes <= 0) {
		return false;
	}
	update_option('ppspb_breeze_ttl_kept', $minutes, false);
	return true;
}

/**
 * The one-click change is offered only on single sites (Breeze multisite inherits network settings).
 *
 * @return bool
 */
function ppspb_breeze_lifetime_can_set() {
	return defined('BREEZE_VERSION') && !is_multisite() && current_user_can('manage_options');
}

/**
 * Set Breeze's lifetime, rewrite Breeze's config file and push the next timed purge out by one full lifetime, so
 * nothing is purged now.
 *
 * @param int $minutes Lifetime in minutes.
 * @return bool
 */
function ppspb_breeze_set_lifetime($minutes) {
	$minutes = (int) $minutes;
	if ($minutes <= 0 || !defined('BREEZE_VERSION')) {
		return false;
	}

	list($basic, $varnish) = ppspb_breeze_apply_lifetime(
		get_option('breeze_basic_settings', array()),
		get_option('breeze_varnish_cache', array()),
		$minutes
	);
	update_option('breeze_basic_settings', $basic);
	update_option('breeze_varnish_cache', $varnish);

	if (class_exists('Breeze_ConfigCache') && method_exists('Breeze_ConfigCache', 'write_config_cache')) {
		Breeze_ConfigCache::write_config_cache();
	}

	// Breeze only schedules breeze_purge_cache when none is pending, so replace it here.
	wp_clear_scheduled_hook('breeze_purge_cache');
	wp_schedule_event(time() + $minutes * 60, 'breeze_varnish_time', 'breeze_purge_cache');

	return true;
}

/**
 * Notice HTML for the Smart Purge settings screen (empty when nothing to say).
 *
 * @return string
 */
function ppspb_breeze_lifetime_notice_html() {
	$minutes = ppspb_breeze_current_lifetime();
	if (null === $minutes) {
		return '';
	}

	$html = '';
	if (isset($_GET['ppspb_ttl'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$result = sanitize_key(wp_unslash($_GET['ppspb_ttl'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ok     = in_array($result, array('set', 'kept'), true);
		if ('kept' === $result) {
			/* translators: %d: minutes */
			$message = sprintf(__('Breeze "Purge Cache After" stays at %d minutes. This advice is hidden until the lifetime changes; nothing was purged.', 'smart-purge-for-breeze-cache'), $minutes);
		} elseif ($ok) {
			/* translators: %d: minutes */
			$message = sprintf(__('Breeze "Purge Cache After" is now %d minutes (7 days). The next timed purge is 7 days from now; nothing was purged.', 'smart-purge-for-breeze-cache'), $minutes);
		} else {
			$message = __('Breeze lifetime was not changed.', 'smart-purge-for-breeze-cache');
		}
		$html .= '<div class="notice ' . ($ok ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
	}

	if (!ppspb_breeze_lifetime_needs_notice($minutes, ppspb_breeze_lifetime_kept())) {
		return $html;
	}

	$html .= '<div class="notice notice-warning"><p><strong>'
		. esc_html(sprintf(/* translators: %d: minutes */ __('Breeze purges the whole page cache every %d minutes.', 'smart-purge-for-breeze-cache'), $minutes))
		. '</strong> '
		. esc_html__('Each timed purge empties the Breeze disk cache and Varnish, so every page is cold until someone visits it again, and each cold page costs a full WordPress build. Smart Purge already clears the edited page and its hub pages on every save, so a 7-day lifetime (10080 minutes) is recommended. Keep a shorter one if pages show content that changes without a post save, such as upcoming-event lists, external feeds or live availability, or if cached pages carry a form with a WordPress security token (nonce): nonces expire after 12 to 24 hours, so a form on an older cached copy can fail to submit.', 'smart-purge-for-breeze-cache')
		. '</p>';

	if (ppspb_breeze_lifetime_can_set()) {
		$url   = wp_nonce_url(admin_url('admin-post.php?action=ppspb_breeze_ttl_7d'), 'ppspb_breeze_ttl_7d');
		$keep  = wp_nonce_url(admin_url('admin-post.php?action=ppspb_breeze_ttl_keep'), 'ppspb_breeze_ttl_keep');
		$html .= '<p><a class="button button-primary" href="' . esc_url($url) . '">'
			. esc_html__('Set to 7 days', 'smart-purge-for-breeze-cache')
			. '</a> <a class="button" href="' . esc_url($keep) . '">'
			/* translators: %d: minutes */
			. esc_html(sprintf(__('Keep %d minutes', 'smart-purge-for-breeze-cache'), $minutes))
			. '</a> <span class="description">'
			. esc_html__('Updates Breeze\'s "Purge Cache After" and Varnish lifetime and moves the next timed purge to 7 days from now. Nothing is purged now.', 'smart-purge-for-breeze-cache')
			. '</span></p>';
	} else {
		$html .= '<p class="description">' . esc_html__('Change it under Settings > Breeze > Basic Options > Purge Cache After.', 'smart-purge-for-breeze-cache') . '</p>';
	}

	return $html . '</div>';
}

/**
 * admin-post handler for the "Set to 7 days" button.
 */
function ppspb_breeze_ttl_7d_handler() {
	check_admin_referer('ppspb_breeze_ttl_7d');
	if (!ppspb_breeze_lifetime_can_set()) {
		wp_die(esc_html__('Sorry, you are not allowed to change this.', 'smart-purge-for-breeze-cache'), '', array('response' => 403));
	}

	$ok = ppspb_breeze_set_lifetime(PPSPB_BREEZE_RECOMMENDED_TTL);

	wp_safe_redirect(add_query_arg('ppspb_ttl', $ok ? 'set' : 'failed', admin_url('options-general.php?page=' . PPSPB_PLUGIN_SLUG)));
	exit;
}

/**
 * admin-post handler for the "Keep N minutes" button: stores the choice only, Breeze is not touched.
 */
function ppspb_breeze_ttl_keep_handler() {
	check_admin_referer('ppspb_breeze_ttl_keep');
	if (!current_user_can('manage_options')) {
		wp_die(esc_html__('Sorry, you are not allowed to change this.', 'smart-purge-for-breeze-cache'), '', array('response' => 403));
	}

	$ok = ppspb_breeze_keep_lifetime();

	wp_safe_redirect(add_query_arg('ppspb_ttl', $ok ? 'kept' : 'failed', admin_url('options-general.php?page=' . PPSPB_PLUGIN_SLUG)));
	exit;
}

/**
 * Site Health recommendation.
 *
 * @param array $tests Site Health tests.
 * @return array
 */
function ppspb_breeze_lifetime_site_health_tests($tests) {
	$tests['direct']['ppspb_breeze_lifetime'] = array(
		'label' => __('Breeze cache lifetime', 'smart-purge-for-breeze-cache'),
		'test'  => 'ppspb_breeze_lifetime_site_health_result',
	);
	return $tests;
}

/**
 * Site Health result for the Breeze lifetime.
 *
 * @return array
 */
function ppspb_breeze_lifetime_site_health_result() {
	$minutes = ppspb_breeze_current_lifetime();
	$short   = null !== $minutes && ppspb_breeze_lifetime_needs_notice($minutes, ppspb_breeze_lifetime_kept());
	$kept    = !$short && null !== $minutes && ppspb_breeze_lifetime_needs_notice($minutes);

	if ($kept) {
		$good = __('Breeze cache lifetime kept on purpose', 'smart-purge-for-breeze-cache');
	} else {
		$good = __('Breeze cache lifetime is longer than a day', 'smart-purge-for-breeze-cache');
	}

	return array(
		'label'       => $short
			? __('Breeze purges the whole page cache at least once a day', 'smart-purge-for-breeze-cache')
			: $good,
		'status'      => $short ? 'recommended' : 'good',
		'badge'       => array(
			'label' => __('Performance', 'smart-purge-for-breeze-cache'),
			'color' => 'blue',
		),
		'description' => '<p>' . esc_html($short
			? sprintf(/* translators: %d: minutes */ __('Breeze "Purge Cache After" is %d minutes, so every page goes cold at least daily. With Smart Purge clearing edited pages and their hub pages, 7 days (10080 minutes) is recommended, unless pages show content that changes without a post save (event lists, external feeds, live availability) or carry forms with a nonce, which expires after 12 to 24 hours.', 'smart-purge-for-breeze-cache'), $minutes)
			: ($kept
				? __('An administrator chose to keep this lifetime in Smart Purge settings. The advice comes back if the lifetime changes.', 'smart-purge-for-breeze-cache')
				: __('Pages stay cached between edits instead of being wiped every day.', 'smart-purge-for-breeze-cache'))) . '</p>',
		'actions'     => $short
			? '<p><a href="' . esc_url(admin_url('options-general.php?page=' . PPSPB_PLUGIN_SLUG)) . '">' . esc_html__('Review in Smart Purge settings', 'smart-purge-for-breeze-cache') . '</a></p>'
			: '',
		'test'        => 'ppspb_breeze_lifetime',
	);
}

/**
 * Extra breeze_purge_cache events in a WordPress cron array: every one but the earliest.
 *
 * Breeze schedules its timed purge on init when none is pending, with no lock, so two requests at once can each add
 * one and the site gets two full purges per lifetime (seen on a live site, 2026-12-21).
 *
 * @param mixed $crons Cron array as _get_cron_array() returns it.
 * @return array<int,array{0:int,1:array}> Timestamp and args of each event to remove.
 */
function ppspb_breeze_duplicate_purge_events($crons) {
	$found = array();
	if (!is_array($crons)) {
		return $found;
	}
	foreach ($crons as $timestamp => $hooks) {
		if (!is_array($hooks) || empty($hooks['breeze_purge_cache']) || !is_array($hooks['breeze_purge_cache'])) {
			continue;
		}
		foreach ($hooks['breeze_purge_cache'] as $event) {
			$found[] = array((int) $timestamp, isset($event['args']) && is_array($event['args']) ? $event['args'] : array());
		}
	}
	if (count($found) < 2) {
		return array();
	}
	usort($found, function ($a, $b) {
		return $a[0] - $b[0];
	});
	return array_slice($found, 1);
}

/**
 * Remove duplicate breeze_purge_cache events, keeping the earliest. Runs in admin and cron requests only.
 *
 * @return int Number removed.
 */
function ppspb_breeze_dedupe_purge_events() {
	if (!function_exists('_get_cron_array')) {
		return 0;
	}
	$removed = 0;
	foreach (ppspb_breeze_duplicate_purge_events(_get_cron_array()) as $event) {
		if (wp_unschedule_event($event[0], 'breeze_purge_cache', $event[1])) {
			$removed++;
		}
	}
	return $removed;
}

/**
 * init callback for the duplicate guard.
 */
function ppspb_breeze_maybe_dedupe_purge_events() {
	if (defined('BREEZE_VERSION') && (is_admin() || wp_doing_cron())) {
		ppspb_breeze_dedupe_purge_events();
	}
}

/**
 * Register hooks.
 */
function ppspb_breeze_lifetime_register_hooks() {
	add_action('admin_post_ppspb_breeze_ttl_7d', 'ppspb_breeze_ttl_7d_handler');
	add_action('admin_post_ppspb_breeze_ttl_keep', 'ppspb_breeze_ttl_keep_handler');
	add_filter('site_status_tests', 'ppspb_breeze_lifetime_site_health_tests');
	add_action('init', 'ppspb_breeze_maybe_dedupe_purge_events', 99);
}
