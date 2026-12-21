<?php

use PHPUnit\Framework\TestCase;

if (!defined('BREEZE_VERSION')) {
	define('BREEZE_VERSION', '2.6.8');
}

/** Stand-in for Breeze's config writer. */
if (!class_exists('Breeze_ConfigCache')) {
	class Breeze_ConfigCache {
		public static $writes = 0;

		public static function write_config_cache($create_root_config = false) {
			self::$writes++;
			return true;
		}
	}
}

require_once dirname(__DIR__) . '/includes/breeze-lifetime.php';

/**
 * Breeze "Purge Cache After" advice and the one-click 7-day change.
 */
class BreezeLifetimeTest extends TestCase {

	protected function setUp(): void {
		ppspb_test_reset();
		Breeze_ConfigCache::$writes = 0;
	}

	public function test_lifetime_reads_b_ttl_then_legacy_ttl_then_default() {
		$this->assertSame(1440, ppspb_breeze_lifetime_minutes(null));
		$this->assertSame(1440, ppspb_breeze_lifetime_minutes(array()));
		$this->assertSame(60, ppspb_breeze_lifetime_minutes(array('breeze-ttl' => '60')));
		$this->assertSame(10080, ppspb_breeze_lifetime_minutes(array('breeze-b-ttl' => 10080, 'breeze-ttl' => 1440)));
		$this->assertSame(0, ppspb_breeze_lifetime_minutes(array('breeze-b-ttl' => '0')));
	}

	public function test_notice_threshold() {
		$this->assertFalse(ppspb_breeze_lifetime_needs_notice(0), 'Timed purge off: nothing to advise.');
		$this->assertTrue(ppspb_breeze_lifetime_needs_notice(60));
		$this->assertTrue(ppspb_breeze_lifetime_needs_notice(1440));
		$this->assertFalse(ppspb_breeze_lifetime_needs_notice(1441));
		$this->assertFalse(ppspb_breeze_lifetime_needs_notice(10080));
	}

	public function test_kept_lifetime_hides_advice_until_it_changes() {
		$this->assertFalse(ppspb_breeze_lifetime_needs_notice(720, 720), 'Kept on purpose: no advice.');
		$this->assertTrue(ppspb_breeze_lifetime_needs_notice(1440, 720), 'Lifetime changed since: advice returns.');
		$this->assertFalse(ppspb_breeze_lifetime_needs_notice(0, 0), 'Nothing kept and timed purge off.');
	}

	public function test_keep_lifetime_stores_current_value_and_leaves_breeze_alone() {
		update_option('breeze_basic_settings', array('breeze-b-ttl' => 720));
		$this->assertSame(0, ppspb_breeze_lifetime_kept());

		$this->assertTrue(ppspb_breeze_keep_lifetime());

		$this->assertSame(720, ppspb_breeze_lifetime_kept());
		$this->assertFalse($GLOBALS['ppspb_test']['autoload']['ppspb_breeze_ttl_kept']);
		$this->assertSame(array('breeze-b-ttl' => 720), get_option('breeze_basic_settings'));
		$this->assertSame(0, Breeze_ConfigCache::$writes);
		$this->assertFalse(wp_next_scheduled('breeze_purge_cache'), 'Keeping schedules nothing.');
		$this->assertFalse(ppspb_breeze_lifetime_needs_notice(ppspb_breeze_current_lifetime(), ppspb_breeze_lifetime_kept()));

		update_option('breeze_basic_settings', array('breeze-b-ttl' => 60));
		$this->assertTrue(ppspb_breeze_lifetime_needs_notice(ppspb_breeze_current_lifetime(), ppspb_breeze_lifetime_kept()));
	}

	public function test_keep_lifetime_refuses_timed_purge_off() {
		update_option('breeze_basic_settings', array('breeze-b-ttl' => 0));
		$this->assertFalse(ppspb_breeze_keep_lifetime());
		$this->assertSame(0, ppspb_breeze_lifetime_kept());
	}

	public function test_duplicate_purge_events_keep_the_earliest() {
		$crons = array(
			1000 => array('breeze_purge_cache' => array('40cd750bba9870f18aada2478b24840a' => array('schedule' => 'breeze_varnish_time', 'args' => array()))),
			1002 => array(
				'breeze_purge_cache' => array('40cd750bba9870f18aada2478b24840a' => array('schedule' => 'breeze_varnish_time', 'args' => array())),
				'wp_version_check'   => array('x' => array('schedule' => 'twicedaily', 'args' => array())),
			),
			500  => array('wp_version_check' => array('x' => array('schedule' => 'twicedaily', 'args' => array()))),
			'version' => 2,
		);
		$this->assertSame(array(array(1002, array())), ppspb_breeze_duplicate_purge_events($crons));

		unset($crons[1002]['breeze_purge_cache']);
		$this->assertSame(array(), ppspb_breeze_duplicate_purge_events($crons), 'One event: nothing to remove.');
		$this->assertSame(array(), ppspb_breeze_duplicate_purge_events(false));
	}

	public function test_apply_lifetime_sets_every_key_breeze_reads() {
		list($basic, $varnish) = ppspb_breeze_apply_lifetime(
			array('breeze-active' => '1', 'breeze-b-ttl' => 1440, 'breeze-ttl' => 1440),
			array('auto-purge-varnish' => '1', 'breeze-ttl' => 1440),
			10080
		);
		$this->assertSame(array('breeze-active' => '1', 'breeze-b-ttl' => 10080, 'breeze-ttl' => 10080), $basic);
		$this->assertSame(array('auto-purge-varnish' => '1', 'breeze-ttl' => 10080), $varnish);

		// breeze-ttl is not added to basic settings that never had it.
		list($basic) = ppspb_breeze_apply_lifetime(array('breeze-b-ttl' => 1440), false, 10080);
		$this->assertSame(array('breeze-b-ttl' => 10080), $basic);
	}

	public function test_set_lifetime_updates_options_config_and_defers_next_purge() {
		update_option('breeze_basic_settings', array('breeze-b-ttl' => 1440, 'breeze-ttl' => 1440));
		update_option('breeze_varnish_cache', array('breeze-ttl' => 1440));
		wp_schedule_event(time() + 60, 'breeze_varnish_time', 'breeze_purge_cache');

		$this->assertTrue(ppspb_breeze_set_lifetime(PPSPB_BREEZE_RECOMMENDED_TTL));

		$this->assertSame(10080, get_option('breeze_basic_settings')['breeze-b-ttl']);
		$this->assertSame(10080, get_option('breeze_basic_settings')['breeze-ttl']);
		$this->assertSame(10080, get_option('breeze_varnish_cache')['breeze-ttl']);
		$this->assertSame(1, Breeze_ConfigCache::$writes);
		$this->assertEqualsWithDelta(time() + 10080 * 60, wp_next_scheduled('breeze_purge_cache'), 2, 'Next purge a full lifetime away, not now.');
		$this->assertSame('breeze_varnish_time', $GLOBALS['ppspb_test']['recurrence']['breeze_purge_cache']);
	}

	public function test_set_lifetime_rejects_zero() {
		$this->assertFalse(ppspb_breeze_set_lifetime(0));
		$this->assertSame(0, Breeze_ConfigCache::$writes);
	}

	public function test_nothing_changes_without_the_button() {
		update_option('breeze_basic_settings', array('breeze-b-ttl' => 1440));
		$this->assertSame(1440, ppspb_breeze_current_lifetime());
		$this->assertSame(1440, get_option('breeze_basic_settings')['breeze-b-ttl']);
		$this->assertSame(0, Breeze_ConfigCache::$writes);
	}
}
