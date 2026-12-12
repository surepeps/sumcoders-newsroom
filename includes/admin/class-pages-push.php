<?php
/**
 * Push alerts: audience, compose & send, recent sends.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Audit;
use EditorialOS\Newsroom\Content;
use EditorialOS\Newsroom\Push;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;

final class Pages_Push {

	const STATES = array( 'queued' => array( 'Waiting', 'info' ), 'sending' => array( 'Sending', 'info' ), 'done' => array( 'Sent', 'ok' ) );

	public static function render() {
		Push::kick(); // deliver now if WP-Cron has not run the queue
		$c = Push::counts();
		Admin::head( 'Push alerts', 'Browser notifications to readers who turned on alerts. Breaking stories are sent automatically when they are published' . ( Settings::get( 'push_auto', true ) ? '' : ' (switched off)' ) . '; send anything else here.', '<a class="fna-btn" href="' . esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=app' ) ) . '">Settings</a>' );

		if ( ! Push::supported() ) {
			echo '<div class="fna-notice fna-notice--error">This server’s PHP cannot encrypt push messages (OpenSSL with elliptic-curve support and PHP 7.3+ are needed). Ask your host to enable them.</div>';
		}
		if ( ! Settings::get( 'push_enabled', true ) ) {
			echo '<div class="fna-notice fna-notice--warn">Push alerts are switched off, so readers cannot subscribe. Turn them on under <a href="' . esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=app' ) ) . '">Settings › App & alerts</a>.</div>';
		}
		if ( ! is_ssl() && ! str_starts_with( home_url(), 'https://' ) ) {
			echo '<div class="fna-notice fna-notice--warn">Browsers only allow notifications on HTTPS sites.</div>';
		}

		echo '<div class="fna-stats">';
		Admin::stat( 'Subscribed browsers', $c['all'] );
		foreach ( Push::TOPICS as $k => $label ) {
			Admin::stat( $label, $c[ $k ] );
		}
		echo '</div>';

		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2>Send an alert</h2>';
		Admin::form_open( 'push', 'data-confirm="Send this alert to every subscribed reader in the audience you chose?"' );
		$stories = get_posts( array( 'post_type' => Content::story_types(), 'post_status' => 'publish', 'posts_per_page' => 30, 'no_found_rows' => true ) );
		echo '<label class="fna-field"><span>Story (fills in the text and link)</span><select name="push[post]" data-fna-push-story><option value="">— None, write my own —</option>';
		foreach ( $stories as $p ) {
			$sub = (string) Content::meta( $p->ID, 'subtitle' );
			printf( '<option value="%d" data-title="%s" data-body="%s" data-url="%s">%s</option>', (int) $p->ID, esc_attr( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ), esc_attr( $sub ), esc_attr( get_permalink( $p ) ), esc_html( wp_trim_words( get_the_title( $p ), 14, '…' ) ) );
		}
		echo '</select></label>';
		echo '<label class="fna-field"><span>Title</span><input type="text" name="push[title]" maxlength="120" required data-fna-push-title></label>';
		echo '<label class="fna-field"><span>Text</span><textarea name="push[body]" rows="2" maxlength="240" data-fna-push-body></textarea></label>';
		echo '<label class="fna-field"><span>Link</span><input type="url" name="push[url]" placeholder="' . esc_attr( home_url( '/' ) ) . '" data-fna-push-url></label>';
		echo '<label class="fna-field"><span>Audience</span><select name="push[topic]" data-fna-push-topic><option value="all">Everyone subscribed (' . (int) $c['all'] . ')</option>';
		foreach ( Push::TOPICS as $k => $label ) {
			printf( '<option value="%s">%s (%d)</option>', esc_attr( $k ), esc_html( $label ), (int) $c[ $k ] );
		}
		echo '</select></label>';
		$cities = Push::cities();
		echo '<label class="fna-field" data-fna-push-city hidden><span>City (blank: every “Your city” subscriber)</span><select name="push[city]"><option value="">Any city</option>';
		foreach ( $cities as $row ) {
			printf( '<option value="%s">%s (%d)</option>', esc_attr( $row->city ), esc_html( ucwords( str_replace( '-', ' ', $row->city ) ) ), (int) $row->n );
		}
		echo '</select></label>';
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent"' . ( Push::supported() ? '' : ' disabled' ) . '>Send alert</button></div></form>';
		\EditorialOS\Newsroom\Assets::script( 'push-story' );
		echo '</section>';

		echo '<section class="fna-card fna-span-2"><h2>Recent alerts</h2>';
		$jobs = Push::jobs();
		if ( ! $jobs ) {
			echo '<p class="fna-empty">No alerts sent yet.</p>';
		} else {
			echo '<table class="fna-table"><thead><tr><th>Alert</th><th>Audience</th><th>Status</th><th>Delivered</th><th>Failed</th></tr></thead><tbody>';
			foreach ( $jobs as $j ) {
				$st = self::STATES[ $j['state'] ] ?? array( $j['state'], 'off' );
				$by = $j['by'] ? get_userdata( (int) $j['by'] ) : null;
				printf(
					'<tr><td><strong>%s</strong><div class="fna-row-links">%s · %s</div></td><td>%s</td><td><span class="fna-badge fna-badge--%s">%s</span></td><td>%d</td><td>%d%s</td></tr>',
					esc_html( $j['title'] ),
					esc_html( wp_date( 'j M H:i', (int) $j['created'] ) ),
					esc_html( 'auto' === $j['source'] ? 'automatic (breaking)' : ( $by ? $by->display_name : '—' ) ),
					esc_html( 'all' === $j['topic'] ? 'Everyone' : ( Push::TOPICS[ $j['topic'] ] ?? $j['topic'] ) . ( $j['city'] ? ' · ' . $j['city'] : '' ) ),
					esc_attr( $st[1] ),
					esc_html( $st[0] ),
					(int) $j['sent'],
					(int) $j['failed'],
					$j['removed'] ? ' <span class="fna-muted">(' . (int) $j['removed'] . ' expired removed)</span>' : ''
				);
			}
			echo '</tbody></table>';
		}
		echo '</section></div>';
	}

	/** editorialos_save_push */
	public static function save( $back ) {
		Admin::need( 'editorialos_send_push' );
		$in    = isset( $_POST['push'] ) && is_array( $_POST['push'] ) ? wp_unslash( $_POST['push'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce checked by Admin::save; fields cleaned below / in Push::queue
		$topic = sanitize_key( $in['topic'] ?? 'all' );
		$post  = absint( $in['post'] ?? 0 );
		$r     = Push::queue(
			sanitize_text_field( (string) ( $in['title'] ?? '' ) ),
			sanitize_textarea_field( (string) ( $in['body'] ?? '' ) ),
			esc_url_raw( (string) ( $in['url'] ?? '' ) ),
			$topic,
			'city' === $topic ? sanitize_title( (string) ( $in['city'] ?? '' ) ) : '',
			$post && get_post( $post ) ? $post : 0
		);
		if ( is_wp_error( $r ) ) {
			Admin::toast( 'error', $r->get_error_message() );
		} else {
			if ( $post ) {
				update_post_meta( $post, '_editorialos_pushed', time() );
			}
			Audit::log( 'push_sent', $topic, sanitize_text_field( (string) ( $in['title'] ?? '' ) ) );
			Admin::toast( 'success', 'Alert queued — it is being delivered now. Delivery counts appear below.' );
		}
		return $back;
	}
}
