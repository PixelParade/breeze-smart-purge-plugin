<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/includes/scanner-detection.php';

/**
 * Scanner maps only published, public, indexable pages; last-scan age.
 */
class ScanHygieneTest extends TestCase {

	public function test_noindex_meta_from_common_seo_plugins() {
		$this->assertTrue(ppspb_scan_meta_is_noindex(array('_yoast_wpseo_meta-robots-noindex' => '1')));
		$this->assertFalse(ppspb_scan_meta_is_noindex(array('_yoast_wpseo_meta-robots-noindex' => '2')));
		$this->assertTrue(ppspb_scan_meta_is_noindex(array('_seopress_robots_index' => 'yes')));
		$this->assertFalse(ppspb_scan_meta_is_noindex(array('_seopress_robots_index' => '')));
		$this->assertTrue(ppspb_scan_meta_is_noindex(array('_genesis_noindex' => '1')));
		$this->assertTrue(ppspb_scan_meta_is_noindex(array('_aioseop_noindex' => 'on')));
		$this->assertTrue(ppspb_scan_meta_is_noindex(array('rank_math_robots' => array('noindex', 'nofollow'))));
		$this->assertFalse(ppspb_scan_meta_is_noindex(array('rank_math_robots' => array('index', 'follow'))));
		$this->assertFalse(ppspb_scan_meta_is_noindex(array()));
	}

	public function test_skip_reason() {
		$this->assertSame('', ppspb_scan_page_skip_reason(array('status' => 'publish', 'password' => '', 'meta' => array())));
		$this->assertSame('not_published', ppspb_scan_page_skip_reason(array('status' => 'draft')));
		$this->assertSame('not_published', ppspb_scan_page_skip_reason(array('status' => 'private')));
		$this->assertSame('password', ppspb_scan_page_skip_reason(array('status' => 'publish', 'password' => 'x')));
		// Noindex pages are still mapped (visitors see them); they are only flagged.
		$noindex = array('status' => 'publish', 'meta' => array('_seopress_robots_index' => 'yes'));
		$this->assertSame('', ppspb_scan_page_skip_reason($noindex));
		$this->assertSame(array('NOINDEX'), ppspb_scan_page_flags($noindex));
		$this->assertSame(array(), ppspb_scan_page_flags(array('meta' => array('_seopress_robots_index' => ''))));
		$this->assertSame(array(), ppspb_scan_page_flags(array()));
	}

	public function test_last_scan_time_prefers_stored_value_then_log() {
		$this->assertSame(1700000000, ppspb_scan_last_time('1700000000', ''));
		$this->assertSame(
			strtotime('2026-03-02 09:15:00 UTC'),
			ppspb_scan_last_time(0, "Scan initiated at 2026-03-02 09:15:00\nTotal Pages to scan: 12\n")
		);
		$this->assertSame(0, ppspb_scan_last_time(false, "System ready. Click 'Run Smart Scan' to begin."));
	}

	public function test_stale_after_90_days_or_unknown() {
		$now = strtotime('2026-12-18 12:00:00 UTC');
		$this->assertTrue(ppspb_scan_is_stale(strtotime('2026-03-02 09:15:00 UTC'), $now));
		$this->assertFalse(ppspb_scan_is_stale($now - 89 * 86400, $now));
		$this->assertTrue(ppspb_scan_is_stale($now - 91 * 86400, $now));
		$this->assertTrue(ppspb_scan_is_stale(0, $now));
	}
}
