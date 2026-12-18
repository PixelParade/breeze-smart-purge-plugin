<?php
/**
 * Pure scanner detection helpers — unit-testable without WordPress bootstrap.
 *
 * @package Breeze_Smart_Purge
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Normalize builder meta for regex scanning.
 *
 * @param mixed $meta Post meta value.
 * @return string
 */
function ppspb_normalize_builder_meta($meta) {
	if (empty($meta)) {
		return '';
	}
	if (is_string($meta)) {
		return stripslashes($meta);
	}
	if (is_array($meta) || is_object($meta)) {
		return wp_json_encode($meta);
	}
	return '';
}

/**
 * JSON pattern shared by Elementor, Bricks, Oxygen, and Beaver Builder scanners.
 *
 * @param string $post_type Post type slug.
 * @return string PCRE pattern (with delimiters).
 */
function ppspb_build_post_type_json_regex($post_type) {
	return '/"[a-zA-Z0-9_-]*(?:post_type|postType|source|query)"\s*:\s*(?:\[[^\]]*?)?"' . preg_quote($post_type, '/') . '"/i';
}

/**
 * Detect which page builders reference a post type on a hub page.
 *
 * @param array $context {
 *     @type string $post_type   Post type slug.
 *     @type string $content     Raw post_content.
 *     @type string $elementor   Normalized Elementor JSON.
 *     @type string $bricks      Normalized Bricks JSON.
 *     @type string $oxygen      Normalized Oxygen JSON.
 *     @type string $beaver      Normalized Beaver Builder JSON.
 * }
 * @return string[] Human-readable builder labels (may be empty).
 */
function ppspb_detect_post_type_hub_builders(array $context) {
	$post_type = isset($context['post_type']) ? (string) $context['post_type'] : '';
	if ('' === $post_type) {
		return array();
	}

	$content   = isset($context['content']) ? (string) $context['content'] : '';
	$elementor = isset($context['elementor']) ? (string) $context['elementor'] : '';
	$bricks    = isset($context['bricks']) ? (string) $context['bricks'] : '';
	$oxygen    = isset($context['oxygen']) ? (string) $context['oxygen'] : '';
	$beaver    = isset($context['beaver']) ? (string) $context['beaver'] : '';

	$found_builders = array();
	$json_regex     = ppspb_build_post_type_json_regex($post_type);
	$post_type_quoted = preg_quote($post_type, '/');

	// WPBakery / Visual Composer shortcodes in post_content.
	if (preg_match('/\[vc_[^\]]*post_type=[\'"]' . $post_type_quoted . '[\'"]/i', $content)) {
		$found_builders[] = 'WPBakery';
	}

	// Divi Builder shortcodes in post_content.
	if (preg_match('/\[et_pb_[^\]]*post_type=[\'"]' . $post_type_quoted . '[\'"]/i', $content)) {
		$found_builders[] = 'Divi';
	}

	if (empty($found_builders)
		&& (preg_match('/post_type=[\'"]' . $post_type_quoted . '[\'"]/i', $content)
		|| strpos($content, '"postType":"' . $post_type . '"') !== false)) {
		$found_builders[] = 'Gutenberg/Shortcode';
	}

	if (preg_match($json_regex, $elementor)) {
		$found_builders[] = 'Elementor';
	} elseif ('post' === $post_type
		&& preg_match('/"widgetType"\s*:\s*"[a-zA-Z0-9_-]*(?:post|loop|blog|magazine)[a-zA-Z0-9_-]*"/i', $elementor)) {
		$found_builders[] = 'Elementor (Implicit Posts)';
	}

	if (preg_match($json_regex, $bricks)) {
		$found_builders[] = 'Bricks';
	} elseif ('post' === $post_type
		&& strpos($bricks, '"hasLoop":true') !== false
		&& preg_match_all('/"query"\s*:\s*\{([^{}]*)\}/i', $bricks, $matches)) {
		foreach ($matches[1] as $query_settings) {
			if (strpos($query_settings, '"post_type"') === false && strpos($query_settings, '"postType"') === false) {
				$found_builders[] = 'Bricks (Implicit Posts)';
				break;
			}
		}
	}

	if (preg_match($json_regex, $oxygen)) {
		$found_builders[] = 'Oxygen';
	}

	if (preg_match($json_regex, $beaver)
		|| (strpos($beaver, '"' . $post_type . '"') !== false && strpos($beaver, 'post_type') !== false)) {
		$found_builders[] = 'Beaver Builder';
	}

	return $found_builders;
}


/**
 * Post meta keys SEO plugins use to mark a single page noindex.
 *
 * @return array<string,string[]> meta key => values that mean noindex ('*array*' = array list containing "noindex").
 */
function ppspb_scan_noindex_meta_keys() {
	return array(
		'_yoast_wpseo_meta-robots-noindex' => array('1'),            // Yoast SEO (2 = forced index).
		'_seopress_robots_index'           => array('yes'),          // SEOPress ("yes" = noindex on).
		'_genesis_noindex'                 => array('1'),            // The SEO Framework.
		'_aioseop_noindex'                 => array('on', '1'),      // All in One SEO (legacy meta).
		'rank_math_robots'                 => array('*array*'),      // Rank Math: list such as ["noindex","nofollow"].
	);
}

/**
 * Whether SEO plugin meta marks a page noindex.
 *
 * @param array $meta meta key => value (single value as get_post_meta( $id, $key, true ) returns it).
 * @return bool
 */
function ppspb_scan_meta_is_noindex(array $meta) {
	foreach (ppspb_scan_noindex_meta_keys() as $key => $values) {
		if (!isset($meta[$key]) || '' === $meta[$key]) {
			continue;
		}
		$value = $meta[$key];
		if (in_array('*array*', $values, true)) {
			// get_post_meta() already unserializes; a plain string is one robots value.
			if (!is_array($value)) {
				$value = array($value);
			}
			if (is_array($value) && in_array('noindex', array_map('strtolower', array_map('strval', $value)), true)) {
				return true;
			}
			continue;
		}
		if (in_array(strtolower((string) $value), $values, true)) {
			return true;
		}
	}
	return false;
}

/**
 * Why a page should not be mapped as a hub page ('' = map it).
 *
 * Only published pages without a password are mapped. Noindex pages ARE still mapped: visitors can still see them,
 * and skipping them would leave them stale, which is what this plugin exists to prevent. The scanner flags them in
 * its log instead (see ppspb_scan_page_flags()), so true copies can be moved to Ignored URLs.
 *
 * @param array $page status, password.
 * @return string ''|not_published|password
 */
function ppspb_scan_page_skip_reason(array $page) {
	if (!isset($page['status']) || 'publish' !== $page['status']) {
		return 'not_published';
	}
	if (!empty($page['password'])) {
		return 'password';
	}
	return '';
}

/**
 * Warnings for a mapped page, shown in the scan log.
 *
 * @param array $page meta (see ppspb_scan_meta_is_noindex()).
 * @return string[] e.g. array( 'NOINDEX' ).
 */
function ppspb_scan_page_flags(array $page) {
	$flags = array();
	if (!empty($page['meta']) && is_array($page['meta']) && ppspb_scan_meta_is_noindex($page['meta'])) {
		$flags[] = 'NOINDEX';
	}
	return $flags;
}

/**
 * Unix time of the last Smart Scan: the stored time, else parsed from the stored scan log
 * ("Scan initiated at YYYY-MM-DD HH:MM:SS", site time; good to within a day).
 *
 * @param mixed  $stored ppspb_last_scan option.
 * @param string $log    ppspb_scan_log option.
 * @return int 0 when unknown.
 */
function ppspb_scan_last_time($stored, $log) {
	if (is_numeric($stored) && (int) $stored > 0) {
		return (int) $stored;
	}
	if (is_string($log) && preg_match('/Scan initiated at (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $log, $m)) {
		$ts = strtotime($m[1] . ' UTC');
		return false === $ts ? 0 : (int) $ts;
	}
	return 0;
}

/**
 * Whether the last scan is old enough to suggest a rescan.
 *
 * @param int $last_scan Unix time, 0 = unknown.
 * @param int $now       Unix time.
 * @param int $days      Age threshold.
 * @return bool
 */
function ppspb_scan_is_stale($last_scan, $now, $days = 90) {
	return (int) $last_scan <= 0 || ((int) $now - (int) $last_scan) > (int) $days * 86400;
}
