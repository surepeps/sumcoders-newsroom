<?php
/**
 * Performance and security switches from Settings › Performance / Security.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Hardening {

	public static function init() {
		if ( Settings::get( 'perf_emoji', true ) ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'admin_print_styles', 'print_emoji_styles' );
			remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
			remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
			remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
			add_filter( 'emoji_svg_url', '__return_false' );
		}
		if ( Settings::get( 'perf_embeds', false ) ) {
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
			add_action( 'wp_enqueue_scripts', static fn() => wp_deregister_script( 'wp-embed' ), 100 );
		}
		if ( Settings::get( 'sec_hide_version', false ) ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
		}
		if ( Settings::get( 'sec_xmlrpc', false ) ) {
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'xmlrpc_methods', static fn() => array() );
			remove_action( 'wp_head', 'rsd_link' );
			add_filter( 'wp_headers', static function ( $h ) {
				unset( $h['X-Pingback'] );
				return $h;
			} );
		}
		if ( Settings::get( 'sec_user_enum', false ) ) {
			add_filter( 'rest_endpoints', array( __CLASS__, 'hide_users_api' ) );
			add_action( 'template_redirect', array( __CLASS__, 'block_author_scan' ), 1 );
		}
		if ( Settings::get( 'sec_login_errors', false ) ) {
			add_filter( 'login_errors', array( __CLASS__, 'login_error' ) );
		}
	}

	/** The public users endpoint lists every author's login slug; keep it for logged-in staff only. */
	public static function hide_users_api( $endpoints ) {
		if ( is_user_logged_in() && current_user_can( 'list_users' ) ) {
			return $endpoints;
		}
		foreach ( array( '/wp/v2/users', '/wp/v2/users/(?P<id>[\d]+)' ) as $route ) {
			unset( $endpoints[ $route ] );
		}
		return $endpoints;
	}

	/** ?author=N scans redirect to the author's slug URL and reveal it; answer them with the homepage instead. */
	public static function block_author_scan() {
		if ( ! is_admin() && isset( $_GET['author'] ) && ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	}

	public static function login_error( $msg ) {
		global $errors;
		$codes = is_wp_error( $errors ) ? $errors->get_error_codes() : array();
		if ( array_intersect( $codes, array( 'invalid_username', 'invalid_email', 'incorrect_password' ) ) ) {
			return '<strong>Error:</strong> The username or password is not right.';
		}
		return $msg;
	}
}
