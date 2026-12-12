<?php
/**
 * Fragment cache for logged-out readers. Every cached fragment carries the current "cache version";
 * publishing, editing or deleting a story, saving settings, the homepage layout, market data, ads or a
 * live update bumps the version, so readers never see a stale homepage for longer than one request.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Cache {

	const VER = 'editorialos_cache_ver';

	public static function init() {
		foreach ( array( 'save_post', 'deleted_post', 'trashed_post', 'edited_term', 'created_term', 'delete_term', 'update_option_' . Settings::OPTION, 'update_option_' . Market::OPTION, 'editorialos_live_added' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'bump' ) );
		}
		foreach ( array_keys( Homepage::TEMPLATES ) as $t ) {
			add_action( 'update_option_' . Homepage::option( $t ), array( __CLASS__, 'bump' ) );
			add_action( 'add_option_' . Homepage::option( $t ), array( __CLASS__, 'bump' ) );
			add_action( 'delete_option_' . Homepage::option( $t ), array( __CLASS__, 'bump' ) );
		}
	}

	public static function bump() {
		static $done = false;
		if ( ! $done ) {
			update_option( self::VER, (int) get_option( self::VER, 1 ) + 1, true );
			$done = true;
		}
	}

	public static function enabled() {
		return Settings::get( 'cache_home', true ) && ! is_user_logged_in() && ! is_customize_preview() && empty( $_GET ) && ( ! defined( 'DONOTCACHEPAGE' ) || ! DONOTCACHEPAGE ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/** Print a cached fragment, or render it with $fn, cache and print it. */
	public static function fragment( $name, callable $fn ) {
		if ( ! self::enabled() ) {
			$fn();
			return;
		}
		$ttl = max( 30, min( 3600, (int) Settings::get( 'cache_ttl', 180 ) ) );
		$key = 'editorialos_frag_' . md5( $name . '|' . (int) get_option( self::VER, 1 ) . '|' . determine_locale() );
		$html = get_transient( $key );
		if ( false !== $html ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- our own rendered and escaped output
			echo "\n<!-- Sumcoders Newsroom: served from cache -->\n";
			return;
		}
		ob_start();
		$fn();
		$html = (string) ob_get_clean();
		set_transient( $key, $html, $ttl );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
