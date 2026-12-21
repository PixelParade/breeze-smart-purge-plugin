<?php
/**
 * Plugin Name: PP MainWP Dashboard Lock Redirect
 * Description: Applies Dashboard Lock frontend redirect on public requests (MainWP extension skips init for logged-out visitors).
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'pp_mainwp_dashboard_lock_redirect', 0 );
add_action( 'init', 'pp_mainwp_dashboard_lock_fix_redirect_url', -1 );

/**
 * One-time correction: dashboard was saved as pixelparade.com instead of pixelparade.co.
 */
function pp_mainwp_dashboard_lock_fix_redirect_url() {
	$options = get_option( 'mainwp_cal_options', array() );
	if ( ! is_array( $options ) ) {
		return;
	}
	$url = isset( $options['redirect_url'] ) ? trim( (string) $options['redirect_url'] ) : '';
	if ( 'https://pixelparade.com' === $url || 'https://pixelparade.com/' === $url || 'http://pixelparade.com' === $url ) {
		$options['redirect_url'] = 'https://pixelparade.co/';
		update_option( 'mainwp_cal_options', $options );
	}
}

/**
 * Mirror MainWP Dashboard Lock Extension frontend redirect (mainwp_cal_options.redirect_url).
 */
function pp_mainwp_dashboard_lock_redirect() {
	if ( defined( 'WP_CLI' ) || defined( 'DOING_CRON' ) || defined( 'DOING_AJAX' ) ) {
		return;
	}

	$options = get_option( 'mainwp_cal_options', array() );
	if ( ! is_array( $options ) ) {
		return;
	}

	$redirect_url = isset( $options['redirect_url'] ) ? trim( (string) $options['redirect_url'] ) : '';
	if ( '' === $redirect_url ) {
		return;
	}

	$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	if ( is_admin() || '' === $uri ) {
		return;
	}

	if (
		false !== strpos( $uri, $redirect_url )
		|| false !== strpos( $uri, 'wp-login.php' )
		|| false !== strpos( $uri, 'favicon.ico' )
		|| false !== strpos( $uri, '/wp-json' )
		|| false !== strpos( $uri, 'cron' )
		|| isset( $_POST['action'] )
	) {
		return;
	}

	$exclude_slugs = isset( $options['exclude_slugs'] ) ? (string) $options['exclude_slugs'] : '';
	if ( '' !== $exclude_slugs ) {
		$slugs = explode( "\n", $exclude_slugs );
		if ( '/' === $uri && in_array( '/', $slugs, true ) ) {
			return;
		}
		foreach ( $slugs as $excl ) {
			$excl = trim( $excl );
			if ( '' === $excl || '/' === $excl ) {
				continue;
			}
			if ( false !== strpos( $uri, $excl ) ) {
				return;
			}
		}
	}

	header( 'Location: ' . esc_url_raw( $redirect_url ), true, 301 );
	exit;
}
