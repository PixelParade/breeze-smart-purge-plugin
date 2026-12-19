<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/includes/edge-headers.php';

/**
 * Edge on but HTML not cacheable at Cloudflare: .htaccess reading, header rules, live-check verdicts.
 */
class EdgeHeadersTest extends TestCase {

	/** Breeze's "Browser Cache" block as Breeze 2.x writes it (HTML part). */
	private function breeze_block() {
		return implode("\n", array(
			'#Begin GzipofBreezeWPCache',
			'#End GzipofBreezeWPCache',
			'#Expires headers configuration added by BREEZE WP CACHE plugin',
			'<IfModule mod_expires.c>',
			'    ExpiresActive On',
			'    # HTML no caching',
			'    ExpiresByType text/html "access plus 0 seconds"',
			'    ExpiresDefault "access plus 1 month"',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'    Header append Vary Accept-Encoding',
			'    <FilesMatch "\.(css|js)$">',
			'        Header set Cache-Control "max-age=2592000, public"',
			'    </FilesMatch>',
			'</IfModule>',
			'#End of expires headers configuration',
		));
	}

	private function pp_fix() {
		return "# BEGIN PP edge s-maxage\n<IfModule mod_headers.c>\nHeader append Cache-Control \"s-maxage=86400\"\n</IfModule>\n# END PP edge s-maxage";
	}

	public function test_breeze_block_without_s_maxage_is_at_risk() {
		$rules = ppspb_htaccess_html_cache_rules($this->breeze_block());
		$this->assertTrue($rules['html_max_age_zero']);
		$this->assertFalse($rules['s_maxage']);
		$this->assertTrue($rules['at_risk']);
	}

	public function test_pp_fix_block_clears_the_risk() {
		$rules = ppspb_htaccess_html_cache_rules($this->breeze_block() . "\n" . $this->pp_fix());
		$this->assertTrue($rules['s_maxage']);
		$this->assertFalse($rules['at_risk']);
	}

	public function test_commented_s_maxage_does_not_count() {
		$text  = $this->breeze_block() . "\n# Header append Cache-Control \"s-maxage=86400\"";
		$this->assertTrue(ppspb_htaccess_html_cache_rules($text)['at_risk']);
	}

	public function test_s_maxage_zero_does_not_count() {
		$text = $this->breeze_block() . "\nHeader append Cache-Control \"s-maxage=0\"";
		$this->assertTrue(ppspb_htaccess_html_cache_rules($text)['at_risk']);
	}

	public function test_no_html_rule_means_no_risk() {
		$rules = ppspb_htaccess_html_cache_rules("# BEGIN WordPress\nRewriteEngine On\n# END WordPress");
		$this->assertFalse($rules['html_max_age_zero']);
		$this->assertFalse($rules['at_risk']);
		$this->assertFalse(ppspb_htaccess_html_cache_rules('')['at_risk']);
	}

	public function test_other_html_zero_forms() {
		$this->assertTrue(ppspb_htaccess_html_cache_rules('ExpiresByType text/html A0')['at_risk']);
		$this->assertTrue(ppspb_htaccess_html_cache_rules('Header set Cache-Control "no-cache, must-revalidate"')['at_risk']);
		$this->assertFalse(ppspb_htaccess_html_cache_rules('ExpiresByType text/html "access plus 1 hour"')['at_risk']);
	}

	public function test_cache_control_allows_edge() {
		$this->assertTrue(ppspb_cache_control_allows_edge(''), 'No header: Cloudways edge caches it (fleet scan 2026-12-18).');
		$this->assertTrue(ppspb_cache_control_allows_edge('max-age=0, s-maxage=2592000'));
		$this->assertTrue(ppspb_cache_control_allows_edge('max-age=0, s-maxage=43200, max-age=0'));
		$this->assertTrue(ppspb_cache_control_allows_edge('public, max-age=600'));
		$this->assertFalse(ppspb_cache_control_allows_edge('max-age=0'));
		$this->assertFalse(ppspb_cache_control_allows_edge('no-cache, must-revalidate, max-age=0, no-store, private'));
		// Breeze's Hybrid block appends s-maxage to every response, private pages included (cleanhill /team/ 2026-12-18).
		$this->assertFalse(ppspb_cache_control_allows_edge('no-cache, must-revalidate, max-age=0, no-store, private, s-maxage=2592000'));
		$this->assertTrue(ppspb_cache_control_allows_edge('max-age=2592000, s-maxage=2592000'));
	}

	public function test_hybrid_breeze_block_with_appended_s_maxage_is_not_at_risk() {
		$text = $this->breeze_block() . "\n<IfModule mod_headers.c>\n    Header append Cache-Control \"s-maxage=2592000\"\n</IfModule>";
		$this->assertFalse(ppspb_htaccess_html_cache_rules($text)['at_risk']);
	}

	public function test_browser_ttl_seconds() {
		$this->assertSame(2592000, ppspb_browser_ttl_seconds(array('cache_control' => 'max-age=2592000, s-maxage=2592000')));
		$this->assertSame(0, ppspb_browser_ttl_seconds(array('cache_control' => 'max-age=0, s-maxage=2592000')));
		$this->assertSame(0, ppspb_browser_ttl_seconds(array('cache_control' => 'no-cache, max-age=600')));
		$this->assertNull(ppspb_browser_ttl_seconds(array('cache_control' => 's-maxage=86400')), 's-maxage alone says nothing to browsers.');
		$this->assertNull(ppspb_browser_ttl_seconds(array()));
		// Expires only: measured from Date.
		$this->assertSame(30 * 86400, ppspb_browser_ttl_seconds(array(
			'expires' => 'Mon, 18 Jan 2027 03:00:00 GMT',
			'date'    => 'Sat, 19 Dec 2026 03:00:00 GMT',
		)));
		// Expires in the past (Breeze "Expires 1984") and invalid Expires.
		$this->assertSame(0, ppspb_browser_ttl_seconds(array('expires' => 'Wed, 11 Jan 1984 05:00:00 GMT', 'date' => 'Sat, 19 Dec 2026 03:00:00 GMT')));
		$this->assertSame(0, ppspb_browser_ttl_seconds(array('expires' => '0')));
		// max-age wins over Expires.
		$this->assertSame(0, ppspb_browser_ttl_seconds(array('cache_control' => 'max-age=0', 'expires' => 'Mon, 18 Jan 2027 03:00:00 GMT', 'date' => 'Sat, 19 Dec 2026 03:00:00 GMT')));
	}

	public function test_live_browser_ttl_takes_longest_200() {
		$live = array(
			'time'   => strtotime('2026-12-19 03:00:00 UTC'),
			'first'  => array('status' => 200, 'cache_control' => 'max-age=0, s-maxage=2592000', 'error' => ''),
			'second' => array('status' => 200, 'cache_control' => 'max-age=2592000, s-maxage=2592000', 'error' => ''),
		);
		$this->assertSame(2592000, ppspb_edge_live_browser_ttl($live));
		$live['second']['status'] = 403;
		$this->assertSame(0, ppspb_edge_live_browser_ttl($live));
		$this->assertNull(ppspb_edge_live_browser_ttl(null));
		$this->assertNull(ppspb_edge_live_browser_ttl(array('first' => array('error' => 'timeout'))));
	}

	public function test_live_verdicts() {
		$r = static function ($cf, $cc = '', $extra = array()) {
			return array_merge(array('status' => 200, 'cf_cache_status' => $cf, 'cache_control' => $cc, 'cf_mitigated' => '', 'cf_ray' => 'x-ORD', 'error' => ''), $extra);
		};
		$this->assertSame('caching', ppspb_edge_live_verdict($r('MISS'), $r('HIT')));
		$this->assertSame('caching', ppspb_edge_live_verdict($r('HIT'), $r('HIT')));
		$this->assertSame('bypass', ppspb_edge_live_verdict($r('BYPASS', 'max-age=0'), $r('BYPASS', 'max-age=0')));
		$this->assertSame('bypass', ppspb_edge_live_verdict($r('DYNAMIC'), $r('DYNAMIC')));
		$this->assertSame('bypass', ppspb_edge_live_verdict($r('MISS', 'max-age=0'), $r('MISS', 'max-age=0')));
		$this->assertSame('inconclusive', ppspb_edge_live_verdict($r('MISS'), $r('MISS')));
		$this->assertSame('challenged', ppspb_edge_live_verdict($r('', '', array('status' => 403, 'cf_mitigated' => 'challenge')), $r('')));
		$this->assertSame('no_cloudflare', ppspb_edge_live_verdict($r('', '', array('cf_ray' => '')), $r('', '', array('cf_ray' => ''))));
		$this->assertSame('error', ppspb_edge_live_verdict(array('error' => 'timeout'), $r('HIT')));
	}

	public function test_confirmed_on_ignores_unknown() {
		$this->assertTrue(ppspb_edge_confirmed_on(array('active' => true, 'reason' => 'header_seen')));
		$this->assertTrue(ppspb_edge_confirmed_on(array('active' => true, 'reason' => 'forced_on')));
		$this->assertFalse(ppspb_edge_confirmed_on(array('active' => true, 'reason' => 'unknown')));
		$this->assertFalse(ppspb_edge_confirmed_on(array('active' => false, 'reason' => 'header_absent')));
	}
}
