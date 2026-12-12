<?php
/**
 * Shared abuse guard for public endpoints and forms: per-IP rate limits and a few small input helpers.
 *
 * The client is identified by a salted hash of REMOTE_ADDR only (proxy headers are not trusted), so no
 * address is ever stored in clear. Counters use the object cache when a persistent one is present and
 * transients otherwise.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Guard {

	/** Salted, one-way id for the client's IP address. */
	public static function client() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash( 'sha256', $ip . '|' . wp_salt( 'nonce' ) ), 0, 24 );
	}

	/**
	 * Count one hit for $bucket from this client.
	 *
	 * @param string $bucket Short name of the action (e.g. 'subscribe').
	 * @param int    $max    Hits allowed per window.
	 * @param int    $window Window in seconds.
	 * @return bool True while the client is under the limit (the hit is counted), false once over it.
	 */
	public static function rate( $bucket, $max, $window = HOUR_IN_SECONDS ) {
		$bucket = substr( sanitize_key( (string) $bucket ), 0, 40 );
		$key    = 'editorialos_g_' . $bucket . '_' . self::client();
		$max    = max( 1, (int) $max );
		$window = max( 1, (int) $window );
		if ( wp_using_ext_object_cache() ) {
			if ( wp_cache_add( $key, 1, 'editorialos_guard', $window ) ) {
				return true;
			}
			$n = (int) wp_cache_incr( $key, 1, 'editorialos_guard' );
			return $n > 0 && $n <= $max;
		}
		$n = (int) get_transient( $key );
		if ( $n >= $max ) {
			return false;
		}
		set_transient( $key, $n + 1, $window );
		return true;
	}

	/** True when a hidden honeypot field was filled in (a bot). */
	public static function honeypot( $field = 'editorialos_hp' ) {
		return ! empty( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.NonceVerification -- only checks that a trap field is empty
	}

	/** True when a form came back faster than a person could fill it in (timestamp field set when the form was drawn). */
	public static function too_fast( $field = 'editorialos_ts', $min = 3 ) {
		$ts = isset( $_POST[ $field ] ) ? absint( $_POST[ $field ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- timing trap only
		return $ts && ( time() - $ts ) < (int) $min;
	}

	/** Strip CR/LF so a value can go into a mail header or subject safely. */
	public static function header_safe( $v ) {
		return trim( str_replace( array( "\r", "\n", '%0a', '%0d', '%0A', '%0D' ), ' ', (string) $v ) );
	}
	/** HTML typed by a user: post-safe markup only. Script and style blocks are removed together with their contents. */
	public static function html( $html ) {
		$html = preg_replace( '#<(script|style)\b[^>]*>.*?(</\1\s*>|$)#is', '', (string) $html );
		return trim( wp_kses_post( (string) $html ) );
	}
}
