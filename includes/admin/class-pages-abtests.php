<?php
/**
 * Headline tests: running and finished tests with their numbers.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Abtest;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;

final class Pages_Abtests {

	public static function render() {
		$view = isset( $_GET['view'] ) && 'finished' === $_GET['view'] ? 'finished' : 'running'; // phpcs:ignore WordPress.Security.NonceVerification
		Admin::head(
			'Headline tests',
			'Story cards show readers different headlines; the one more people click can win. Add alternative headlines in a story’s “Sumcoders Newsroom story” box and tick “Run the test”. A test finishes by itself once every headline was seen ' . number_format_i18n( (int) Settings::get( 'ab_min_impressions', 500 ) ) . ' times and one is clearly better, or after ' . ( (int) Settings::get( 'ab_max_hours', 72 ) ? (int) Settings::get( 'ab_max_hours', 72 ) . ' hours' : 'you stop it' ) . '. Rules are under <a href="' . esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=abtest' ) ) . '">Settings › Headline tests</a>.'
		);
		echo '<nav class="fna-subtabs">';
		foreach ( array( 'running' => 'Running', 'finished' => 'Finished' ) as $k => $l ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=editorialos-abtests&view=' . $k ) ), $k === $view ? 'is-active' : '', esc_html( $l ) );
		}
		echo '</nav>';

		$posts = get_posts(
			array(
				'post_type'      => \EditorialOS\Newsroom\Content::story_types(),
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => 100,
				'meta_key'       => '_editorialos_ab_state', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => 'running' === $view ? 'running' : array( 'done', 'stopped' ), // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare'   => 'running' === $view ? '=' : 'IN',
				'orderby'        => 'modified',
			)
		);
		if ( ! $posts ) {
			echo '<section class="fna-card"><p class="fna-empty">' . ( 'running' === $view ? 'No headline test is running.' : 'No finished tests yet.' ) . '</p></section>';
			return;
		}
		foreach ( $posts as $p ) {
			$state  = Abtest::state( $p->ID );
			$stats  = Abtest::stats( $p->ID );
			$vars   = Abtest::variants( $p->ID );
			$winner = 'done' === $state ? (int) get_post_meta( $p->ID, '_editorialos_ab_winner', true ) : -1;
			$start  = (int) get_post_meta( $p->ID, '_editorialos_ab_started', true );
			$best   = 0;
			foreach ( $stats as $v => $s ) {
				if ( Abtest::ctr( $s ) > Abtest::ctr( $stats[ $best ] ) ) {
					$best = $v;
				}
			}
			echo '<section class="fna-card"><div class="fna-card-head"><h2><a href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '">' . esc_html( get_the_title( $p ) ) . '</a></h2>';
			$badge = array( 'running' => array( 'info', 'Running' ), 'done' => array( 'ok', 'Finished' ), 'stopped' => array( 'off', 'Stopped' ) )[ $state ] ?? array( 'off', $state );
			echo '<span><span class="fna-badge fna-badge--' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>' . ( $start ? ' <span class="fna-muted">started ' . esc_html( human_time_diff( $start ) ) . ' ago</span>' : '' ) . ( 'publish' !== $p->post_status ? ' <span class="fna-muted">(not published — no readers yet)</span>' : '' ) . '</span></div>';
			echo '<table class="fna-table"><thead><tr><th>Headline</th><th>Seen</th><th>Clicks</th><th>Click rate</th><th>Against the current headline</th><th></th></tr></thead><tbody>';
			foreach ( $stats as $v => $s ) {
				$z    = $v ? Abtest::z( $s, $stats[0] ) : 0;
				$conf = '';
				if ( $v ) {
					$conf = abs( $z ) >= Abtest::Z_CRIT ? ( $z > 0 ? 'Clearly better' : 'Clearly worse' ) : ( $s['i'] < 100 ? 'Too early to tell' : 'No clear difference yet' );
				}
				echo '<tr><td>' . ( 0 === $v ? '<em>Current</em> · ' : 'Alternative ' . (int) $v . ' · ' ) . esc_html( $vars[ $v ] ?? '' ) . ( $v === $winner ? ' <span class="fna-badge fna-badge--ok">Winner</span>' : ( 'running' === $state && $v === $best && $s['i'] ? ' <span class="fna-badge fna-badge--info">Leading</span>' : '' ) ) . '</td>';
				echo '<td>' . esc_html( number_format_i18n( $s['i'] ) ) . '</td><td>' . esc_html( number_format_i18n( $s['c'] ) ) . '</td><td>' . esc_html( number_format_i18n( Abtest::ctr( $s ) * 100, 2 ) ) . '%</td><td>' . esc_html( $conf ) . '</td><td class="fna-row-actions">';
				if ( $v > 0 && current_user_can( 'edit_post', $p->ID ) ) {
					Admin::action_form( 'editorialos_ab_apply', 'editorialos_ab', array( 'post' => $p->ID, 'variant' => $v ), 'style="display:inline" data-confirm="Make this the story’s headline? The current headline is kept as an alternative."' );
					echo '<button class="fna-btn fna-btn--sm">Use this headline</button></form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
			if ( 'running' === $state && current_user_can( 'edit_post', $p->ID ) ) {
				echo '<p style="margin-top:12px">';
				Admin::action_form( 'editorialos_ab_stop', 'editorialos_ab', array( 'post' => $p->ID ), 'style="display:inline" data-confirm="Stop this test and keep the current headline?"' );
				echo '<button class="fna-btn fna-btn--danger fna-btn--sm">Stop test, keep current headline</button></form></p>';
			}
			echo '</section>';
		}
	}
}
