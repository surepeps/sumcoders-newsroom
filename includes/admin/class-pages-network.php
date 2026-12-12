<?php
/**
 * Connected sites: pair Sumcoders Newsroom sites and share stories between them.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Sync;

defined( 'ABSPATH' ) || exit;

final class Pages_Network {

	public static function render() {
		$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
		Admin::head( 'Connected sites', 'Connect another Sumcoders Newsroom site and every story published here appears there too — same headline, text, desk, tags, topics, Sumcoders Newsroom fields, picture and byline — and the other way round. Updates follow; unpublishing or deleting follows too.' );
		if ( ! Sync::available() || ! $https ) {
			echo '<div class="fna-notice fna-notice--error">Connecting needs HTTPS on this site and the OpenSSL PHP extension.</div>';
			return;
		}
		$code = get_transient( 'editorialos_sync_code_' . get_current_user_id() );
		if ( isset( $_GET['code'] ) && $code ) { // phpcs:ignore WordPress.Security.NonceVerification
			delete_transient( 'editorialos_sync_code_' . get_current_user_id() );
			echo '<section class="fna-card fns-code"><h2>Your connection code</h2><p class="fna-muted">Paste this on the other Sumcoders Newsroom site under <strong>Sumcoders Newsroom › Connected sites › Paste a code</strong>. It works once, for the next <strong data-fna-countdown="900">15:00</strong> minutes, and is shown only now. Treat it like a password.</p><div class="fns-code__box"><code data-fna-code>' . esc_html( $code ) . '</code><button type="button" class="fna-btn fna-btn--accent" data-fna-copy>Copy</button></div></section>';
		}
		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2><span class="fna-step">1</span> On the site that shares first</h2><p>Make a one-time code here, then paste it on the other site.</p>';
		Admin::action_form( 'editorialos_sync_code', 'editorialos_sync_code' );
		echo '<button class="fna-btn fna-btn--accent">Create a connection code</button></form></section>';
		echo '<section class="fna-card fna-span-2"><h2><span class="fna-step">2</span> On the other site: paste a code</h2>';
		Admin::action_form( 'editorialos_sync_pair', 'editorialos_sync_pair' );
		echo '<label class="fna-field"><span>Connection code (starts with FNSYNC1.)</span><input type="text" name="code" required autocomplete="off" spellcheck="false" placeholder="FNSYNC1.…"></label><button class="fna-btn fna-btn--accent" data-busy="Connecting…">Connect</button></form></section></div>';

		$all = Sync::connections();
		echo '<h2 class="fna-h2">Connections <span class="fna-muted">(' . count( $all ) . ')</span></h2>';
		if ( ! $all ) {
			echo '<section class="fna-card"><p class="fna-empty">No site is connected yet.</p></section>';
		}
		foreach ( $all as $id => $c ) {
			$on = 'active' === $c['status'];
			echo '<section class="fna-card fns-conn' . ( $on ? '' : ' is-off' ) . '"><div class="fns-conn__head"><div><h3><span class="fna-dot fna-dot--' . ( ! $on ? 'off' : ( $c['last_error'] ? 'bad' : 'ok' ) ) . '"></span> ' . esc_html( $c['name'] ) . '</h3><a href="' . esc_url( $c['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $c['url'] ) . ' ↗</a></div><div class="fns-conn__stats"><span><strong>' . (int) $c['sent'] . '</strong> sent</span><span><strong>' . (int) $c['received'] . '</strong> received</span><span>' . ( $c['last_ok'] ? 'Last sync ' . esc_html( human_time_diff( (int) $c['last_ok'] ) ) . ' ago' : 'No sync yet' ) . '</span></div></div>';
			if ( ! $on ) {
				echo '<p class="fna-notice fna-notice--warn">The other site disconnected. Remove this entry and pair again to reconnect.</p>';
			} elseif ( $c['last_error'] ) {
				echo '<p class="fna-notice fna-notice--error">Last problem: ' . esc_html( $c['last_error'] ) . '</p>';
			}
			if ( $on ) {
				Admin::action_form( 'editorialos_sync_save', 'editorialos_sync_save_' . $id, array( 'conn' => $id ), 'class="fns-conn__form"' );
				$opts = array( 'send' => 'Send stories published here to this site', 'receive' => 'Accept stories from this site', 'updates' => 'Send updates to stories already shared', 'deletes' => 'When a shared story is unpublished or deleted here, do the same there', 'authors' => 'Keep the byline when the author already has an account here (no accounts are created)', 'images' => 'Copy featured images' );
				echo '<div class="fns-conn__opts">';
				foreach ( $opts as $k => $l ) {
					printf( '<label class="fna-check"><span class="fna-switch"><input type="checkbox" name="%s" value="1" %s><span></span></span> %s</label>', esc_attr( $k ), checked( ! empty( $c[ $k ] ), true, false ), esc_html( $l ) );
				}
				echo '</div><label class="fna-field fns-conn__incoming"><span>Stories arriving from this site</span><select name="incoming"><option value="publish" ' . selected( $c['incoming'] ?? 'publish', 'publish', false ) . '>Publish straight away (as on the other site)</option><option value="review" ' . selected( $c['incoming'] ?? 'publish', 'review', false ) . '>Hold for review here first</option></select></label><div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form>';
			}
			echo '<div class="fna-toolbar">';
			if ( $on ) {
				Admin::action_form( 'editorialos_sync_test', 'editorialos_sync_row_' . $id, array( 'conn' => $id ), 'class="fna-inline-form"' );
				echo '<button class="fna-btn">Test the connection</button></form>';
				Admin::action_form( 'editorialos_sync_backfill', 'editorialos_sync_row_' . $id, array( 'conn' => $id ), 'class="fna-inline-form fns-backfill" data-confirm="Send recent stories from this site to ' . esc_attr( $c['name'] ) . '? Stories it already has are updated, not duplicated."' );
				echo '<select name="n" aria-label="How many"><option value="10">Last 10</option><option value="25">Last 25</option><option value="50">Last 50</option><option value="100">Last 100</option></select><button class="fna-btn">Send recent stories</button></form>';
			}
			Admin::action_form( 'editorialos_sync_disconnect', 'editorialos_sync_row_' . $id, array( 'conn' => $id ), 'class="fna-inline-form" data-confirm="Disconnect ' . esc_attr( $c['name'] ) . '? Stories already shared stay on both sites."' );
			echo '<button class="fna-btn fna-btn--danger">' . ( $on ? 'Disconnect' : 'Remove' ) . '</button></form></div></section>';
		}

		$log = Sync::recent_log();
		echo '<section class="fna-card"><h2>Sync log</h2>';
		if ( ! $log ) {
			echo '<p class="fna-empty">Every story sent or received, and every problem, is listed here.</p>';
		} else {
			echo '<ul class="fna-feed">';
			foreach ( array_slice( $log, 0, 40 ) as $l ) {
				$cn = $all[ $l['c'] ]['name'] ?? '';
				echo '<li><span class="fna-dot fna-dot--' . ( $l['ok'] ? 'ok' : 'bad' ) . '"></span><div>' . esc_html( $l['m'] ) . '<small>' . esc_html( human_time_diff( (int) $l['t'] ) ) . ' ago' . ( $cn ? ' · ' . esc_html( $cn ) : '' ) . '</small></div></li>';
			}
			echo '</ul>';
		}
		echo '</section><section class="fna-card"><h2>How it stays secure</h2><ul class="fna-sec-list"><li>Connection codes work once and expire after 15 minutes.</li><li>Each connection has its own 256-bit secret, stored encrypted; it never travels again after pairing.</li><li>Every request is signed (HMAC-SHA256) with a timestamp and a one-time nonce: forged, altered, old or replayed requests are refused.</li><li>Both sites must use HTTPS. Pictures are only downloaded from the connected site itself, and story HTML is cleaned before it is saved.</li><li>Only administrators can connect, change or disconnect sites; every change is in the audit log.</li></ul></section>';
	}
}
