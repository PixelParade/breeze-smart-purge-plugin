<?php

use PHPUnit\Framework\TestCase;

/**
 * Stand-in for Breeze 2.6.8's Breeze_CloudFlare_Helper: same private per-request dedup map
 * and the same key (sha256 of the serialized home URL list, before any rewriting).
 */
if (!class_exists('Breeze_CloudFlare_Helper')) {
	final class Breeze_CloudFlare_Helper {
		private static $processed_home_urls = array();

		/** @var array[] URL lists actually sent to the microservice. */
		public static $requests = array();

		/** @var bool CDN_SITE_ID / CDN_SITE_TOKEN present on a Cloudways server. */
		public static $enabled = true;

		public static function is_cloudflare_enabled(): bool {
			return self::$enabled;
		}

		public static function reset_all_cache(array $home_url = array()) {
			if (false === self::is_cloudflare_enabled()) {
				return false;
			}
			if (empty($home_url)) {
				$home_url[] = trailingslashit(home_url());
			}
			$home_url_key = hash('sha256', serialize($home_url));
			if (isset(self::$processed_home_urls[$home_url_key])) {
				return true;
			}
			self::$processed_home_urls[$home_url_key] = true;
			self::$requests[]                         = $home_url;
			return 200;
		}

		/** Test helper: start a new PHP request. */
		public static function new_request() {
			self::$processed_home_urls = array();
			self::$requests            = array();
		}
	}
}

require_once dirname(__DIR__) . '/includes/edge-cache.php';

/**
 * Edge Page Caching detection and the Breeze Cloudflare reset gate — no WordPress bootstrap.
 */
class EdgeCacheTest extends TestCase {

	protected function setUp(): void {
		ppspb_test_reset();
		Breeze_CloudFlare_Helper::new_request();
		Breeze_CloudFlare_Helper::$enabled = true;
		unset($_GET['breeze_purge'], $_GET['breeze_purge_cloudflare']);
	}

	/**
	 * Simulate one Breeze action the way WordPress runs our hooks around Breeze's own.
	 *
	 * @param string $action breeze_clear_all_cache|breeze_purge_cache
	 */
	private function run_breeze_action($action) {
		$GLOBALS['ppspb_test']['current_action'] = $action;
		ppspb_edge_gate_open(); // PHP_INT_MIN.
		if ('breeze_clear_all_cache' === $action) {
			// Breeze_Admin::breeze_clear_all_cache() (priority 10), single site.
			$list_of_urls   = array();
			$list_of_urls[] = trailingslashit(home_url());
			Breeze_CloudFlare_Helper::reset_all_cache($list_of_urls);
			ppspb_force_cloudflare_flush(); // Priority 20.
		} else {
			// Breeze_PurgeCacheTime::schedule_varnish() (priority 10).
			Breeze_CloudFlare_Helper::reset_all_cache();
		}
		ppspb_edge_gate_close(); // PHP_INT_MAX.
		$GLOBALS['ppspb_test']['current_action'] = '';
	}

	private function set_state(array $state) {
		update_option(PPSPB_EDGE_STATE_OPTION, $state, true);
	}

	// ---------------------------------------------------------------- pure helpers

	public function test_normalize_mode() {
		$this->assertSame('auto', ppspb_edge_normalize_mode(''));
		$this->assertSame('auto', ppspb_edge_normalize_mode('bogus'));
		$this->assertSame('auto', ppspb_edge_normalize_mode(null));
		$this->assertSame('on', ppspb_edge_normalize_mode(' ON '));
		$this->assertSame('off', ppspb_edge_normalize_mode('off'));
	}

	public function test_request_signals() {
		$this->assertSame(
			array('edge' => true, 'cf' => true, 'get' => true),
			ppspb_edge_request_signals(array('HTTP_X_CF_EDGE' => '1', 'HTTP_CF_RAY' => 'abc-ORD', 'REQUEST_METHOD' => 'GET'))
		);
		$this->assertSame(
			array('edge' => false, 'cf' => true, 'get' => false),
			ppspb_edge_request_signals(array('HTTP_CF_RAY' => 'abc-ORD', 'REQUEST_METHOD' => 'POST'))
		);
		$this->assertFalse(ppspb_edge_request_signals(array('HTTP_X_CF_EDGE' => '  '))['edge']);
		$this->assertTrue(ppspb_edge_request_signals(array('REQUEST_METHOD' => 'head'))['get']);
	}

	public function test_next_state_writes_first_sighting_then_throttles_hourly() {
		$now   = 1700000000;
		$state = ppspb_edge_next_state(array(), $now, true, false);
		$this->assertSame(array('edge' => $now), $state);

		$this->assertNull(ppspb_edge_next_state($state, $now + 3599, true, false));
		$this->assertSame($now + 3600, ppspb_edge_next_state($state, $now + 3600, true, false)['edge']);
	}

	public function test_next_state_records_plain_cloudflare_requests_separately() {
		$now   = 1700000000;
		$state = ppspb_edge_next_state(array('edge' => $now - 7200), $now, false, true);
		$this->assertSame(array('edge' => $now - 7200, 'noedge' => $now), $state);

		// Neither signal: nothing to write.
		$this->assertNull(ppspb_edge_next_state(array(), $now, false, false));
		// Edge header wins over the plain-request signal.
		$this->assertSame(array('edge' => $now), ppspb_edge_next_state(array(), $now, true, true));
	}

	public function test_next_state_flips_to_edge_immediately_after_off_period() {
		$now   = 1700000000;
		$state = array('noedge' => $now - 60);
		$this->assertSame($now, ppspb_edge_next_state($state, $now, true, false)['edge']);
	}

	public function test_evaluate_modes_and_window() {
		$now    = 1700000000;
		$window = 172800;

		$this->assertSame('forced_on', ppspb_edge_evaluate(array('noedge' => $now), $now, 'on', $window)['reason']);
		$off = ppspb_edge_evaluate(array('edge' => $now), $now, 'off', $window);
		$this->assertFalse($off['active']);
		$this->assertSame('forced_off', $off['reason']);

		$seen = ppspb_edge_evaluate(array('edge' => $now - $window, 'noedge' => $now), $now, 'auto', $window);
		$this->assertTrue($seen['active']);
		$this->assertSame('header_seen', $seen['reason']);

		$absent = ppspb_edge_evaluate(array('edge' => $now - $window - 1, 'noedge' => $now - 10), $now, 'auto', $window);
		$this->assertFalse($absent['active']);
		$this->assertSame('header_absent', $absent['reason']);

		// No evidence, or only stale evidence: safe default is ON.
		$this->assertSame(array('active' => true, 'reason' => 'unknown'), ppspb_edge_evaluate(array(), $now, 'auto', $window));
		$this->assertSame('unknown', ppspb_edge_evaluate(array('noedge' => $now - $window - 1), $now, 'auto', $window)['reason']);
	}

	public function test_purge_decision_table() {
		$now = 1700000000;
		$this->assertSame('allow', ppspb_edge_purge_decision(false, true, null, $now, 120));
		$this->assertSame('suppress', ppspb_edge_purge_decision(false, false, null, $now, 120));
		$this->assertSame('allow', ppspb_edge_purge_decision(true, false, null, $now, 120));
		$this->assertSame('defer', ppspb_edge_purge_decision(true, false, $now - 30, $now, 120));
		$this->assertSame('allow', ppspb_edge_purge_decision(true, false, $now - 120, $now, 120));
		$this->assertSame('allow', ppspb_edge_purge_decision(true, false, $now - 30, $now, 0));
	}

	public function test_domain_key_matches_breeze_key() {
		$expected = hash('sha256', serialize(array('https://example.test/')));
		$this->assertSame($expected, ppspb_breeze_cf_domain_key('https://example.test'));
		$this->assertSame($expected, ppspb_breeze_cf_domain_key('https://example.test/'));
	}

	public function test_gate_reaches_breeze_internals() {
		$this->assertTrue(ppspb_breeze_cf_gate_supported());
	}

	// ---------------------------------------------------------------- gate

	public function test_edge_off_suppresses_clear_all_reset_and_unmarks_afterwards() {
		$this->set_state(array('noedge' => time() - 60));

		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertSame(array(), Breeze_CloudFlare_Helper::$requests, 'No Cloudflare reset when edge is off.');
		$this->assertFalse(get_option(PPSPB_EDGE_LAST_PURGE_OPTION, false));

		// Our mark is gone: a later explicit "Purge Cloudflare" in the same request still works.
		$this->assertSame(200, Breeze_CloudFlare_Helper::reset_all_cache());
		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests);
	}

	public function test_edge_off_suppresses_breeze_timed_purge() {
		$this->set_state(array('noedge' => time() - 60));

		$this->run_breeze_action('breeze_purge_cache');
		$this->assertSame(array(), Breeze_CloudFlare_Helper::$requests);

		$gate = end($GLOBALS['ppspb_test']['actions']);
		$this->assertSame('ppspb_edge_purge_gate', $gate[0]);
		$this->assertSame(array('suppress', 'breeze_purge_cache'), array($gate[1][0], $gate[1][2]));
	}

	public function test_edge_on_allows_one_reset_per_request() {
		$this->set_state(array('edge' => time() - 60));

		$this->run_breeze_action('breeze_clear_all_cache');
		$this->run_breeze_action('breeze_clear_all_cache');

		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests, 'Breeze + our flush + a second clear-all = one reset.');
		$this->assertEqualsWithDelta(time(), get_option(PPSPB_EDGE_LAST_PURGE_OPTION), 2);
		$this->assertFalse(wp_next_scheduled(PPSPB_EDGE_TRAILING_HOOK), 'Same-request repeat must not schedule a trailing reset.');
	}

	public function test_edge_on_flush_covers_requests_where_breeze_admin_is_not_loaded() {
		$this->set_state(array('edge' => time() - 60));

		$GLOBALS['ppspb_test']['current_action'] = 'breeze_clear_all_cache';
		ppspb_edge_gate_open();
		ppspb_force_cloudflare_flush(); // Breeze_Admin absent (MainWP child / front-end request).
		ppspb_edge_gate_close();

		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests);
	}

	public function test_edge_on_debounces_next_request_and_schedules_trailing_reset() {
		$this->set_state(array('edge' => time() - 60));
		$last = time() - 30;
		update_option(PPSPB_EDGE_LAST_PURGE_OPTION, $last, false);

		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertSame(array(), Breeze_CloudFlare_Helper::$requests);
		$this->assertSame($last + 121, wp_next_scheduled(PPSPB_EDGE_TRAILING_HOOK));

		// Cron runs the trailing reset later, in its own request.
		Breeze_CloudFlare_Helper::new_request();
		ppspb_edge_trailing_purge();
		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests);
	}

	public function test_allowed_reset_clears_pending_trailing_reset() {
		$this->set_state(array('edge' => time() - 60));
		wp_schedule_single_event(time() + 60, PPSPB_EDGE_TRAILING_HOOK);
		update_option(PPSPB_EDGE_LAST_PURGE_OPTION, time() - 600, false);

		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests);
		$this->assertFalse(wp_next_scheduled(PPSPB_EDGE_TRAILING_HOOK));
	}

	public function test_trailing_reset_skips_when_edge_turned_off_meanwhile() {
		$this->set_state(array('noedge' => time() - 60));
		ppspb_edge_trailing_purge();
		$this->assertSame(array(), Breeze_CloudFlare_Helper::$requests);
	}

	public function test_unknown_state_keeps_old_behaviour() {
		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests);
	}

	public function test_explicit_purge_is_never_suppressed() {
		$this->set_state(array('noedge' => time() - 60));

		ppspb_edge_mark_explicit_purge();
		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests);

		// Flag resets when the action ends.
		Breeze_CloudFlare_Helper::new_request();
		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertCount(0, Breeze_CloudFlare_Helper::$requests);

		// Breeze's own Purge All link.
		$_GET['breeze_purge'] = '1';
		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests);
	}

	public function test_setting_and_filter_override_detection() {
		$this->set_state(array('edge' => time() - 60));

		update_option('ppspb_settings', array('edge_mode' => 'off'));
		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertCount(0, Breeze_CloudFlare_Helper::$requests);

		update_option('ppspb_settings', array('edge_mode' => 'auto'));
		$GLOBALS['ppspb_test']['filters']['ppspb_edge_page_caching_active'] = static function () {
			return false;
		};
		$status = ppspb_edge_page_caching_status();
		$this->assertFalse($status['active']);
		$this->assertSame('filter', $status['reason']);
		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertCount(0, Breeze_CloudFlare_Helper::$requests);

		$GLOBALS['ppspb_test']['filters']['ppspb_edge_page_caching_active'] = static function () {
			return true;
		};
		update_option('ppspb_settings', array('edge_mode' => 'off'));
		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertCount(1, Breeze_CloudFlare_Helper::$requests, 'Filter wins over the setting.');
	}

	public function test_cloudflare_disabled_does_nothing() {
		Breeze_CloudFlare_Helper::$enabled = false;
		$this->run_breeze_action('breeze_clear_all_cache');
		$this->assertSame(array(), Breeze_CloudFlare_Helper::$requests);
		$this->assertFalse(get_option(PPSPB_EDGE_LAST_PURGE_OPTION, false));
		$this->assertSame(array(), $GLOBALS['ppspb_test']['actions']);
	}

	// ---------------------------------------------------------------- observation

	public function test_record_observation_from_edge_request() {
		$_SERVER['HTTP_X_CF_EDGE'] = '1';
		$_SERVER['HTTP_CF_RAY']    = 'abc-ORD';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		ppspb_edge_record_observation();
		$state = get_option(PPSPB_EDGE_STATE_OPTION);
		$this->assertEqualsWithDelta(time(), $state['edge'], 2);
		$this->assertTrue($GLOBALS['ppspb_test']['autoload'][PPSPB_EDGE_STATE_OPTION]);

		unset($_SERVER['HTTP_X_CF_EDGE'], $_SERVER['HTTP_CF_RAY']);
	}

	public function test_record_observation_ignores_logged_in_and_direct_requests() {
		unset($_SERVER['HTTP_X_CF_EDGE']);
		$_SERVER['REQUEST_METHOD'] = 'GET';

		// Direct to origin (no CF-Ray): not evidence either way.
		unset($_SERVER['HTTP_CF_RAY']);
		ppspb_edge_record_observation();
		$this->assertFalse(get_option(PPSPB_EDGE_STATE_OPTION, false));

		// Logged in through Cloudflare: the edge bypasses these, so no evidence.
		$_SERVER['HTTP_CF_RAY']                 = 'abc-ORD';
		$GLOBALS['ppspb_test']['logged_in'] = true;
		ppspb_edge_record_observation();
		$this->assertFalse(get_option(PPSPB_EDGE_STATE_OPTION, false));

		// Anonymous GET through Cloudflare without the header: edge-off evidence.
		$GLOBALS['ppspb_test']['logged_in'] = false;
		ppspb_edge_record_observation();
		$this->assertArrayHasKey('noedge', get_option(PPSPB_EDGE_STATE_OPTION));

		unset($_SERVER['HTTP_CF_RAY']);
	}
}
