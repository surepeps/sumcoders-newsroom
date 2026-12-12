<?php
/**
 * Language editions overview: story counts per edition and the English stories still waiting for a translation.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Editions;

defined( 'ABSPATH' ) || exit;

final class Pages_Editions {

	public static function render() {
		$enabled = Editions::enabled();
		Admin::head(
			'Language editions',
			'Stories in Pidgin, Yorùbá, Hausa and Igbo. Set a story’s language and the story it translates in its Story box; translations link to each other and tell search engines which version suits which reader.',
			current_user_can( 'editorialos_manage' ) ? '<a class="fna-btn" href="' . esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=editions' ) ) . '">Edition settings</a>' : ''
		);
		if ( ! $enabled ) {
			echo '<div class="fna-notice fna-notice--warn">No edition is switched on. Choose the languages you publish in under Settings › Editions.</div>';
			return;
		}
		echo '<div class="fna-stats">';
		foreach ( $enabled as $code ) {
			$term  = get_term_by( 'slug', $code, Editions::TAX );
			$count = $term ? (int) $term->count : 0;
			Admin::stat( Editions::LANGS[ $code ][1], $count, Editions::front_url( $code ), $count ? 'published stories — view edition' : 'nothing published yet' );
		}
		echo '</div>';

		echo '<section class="fna-card"><div class="fna-card-head"><h2>Waiting for translation</h2><span class="fna-muted">English stories from the last 7 days, most read first</span></div>';
		$rows = Editions::untranslated( 15 );
		if ( ! $rows ) {
			echo '<p class="fna-empty">Every recent English story has a version in each edition, or nothing was published this week.</p></section>';
			return;
		}
		echo '<table class="fna-table"><thead><tr><th>Story</th><th>Published</th><th>Start a translation</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$p = get_post( $r['id'] );
			if ( ! $p ) {
				continue;
			}
			echo '<tr><td><a href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '"><strong>' . esc_html( get_the_title( $p ) ) . '</strong></a></td><td>' . esc_html( human_time_diff( (int) get_post_time( 'U', true, $p ) ) ) . ' ago</td><td class="fna-row-actions">';
			foreach ( $r['missing'] as $code ) {
				Admin::action_form( 'editorialos_edition_draft', 'editorialos_edition_draft', array( 'post' => $p->ID, 'lang' => $code ), 'style="display:inline"' );
				echo '<button class="fna-btn fna-btn--sm" title="Create a draft copy for a translator">' . esc_html( Editions::LANGS[ $code ][0] ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table><p class="fna-muted">Each button makes a draft copy of the story in that edition, linked to the original and assigned to you. Translate the text, then send it through review as usual. If a draft already exists you are taken to it.</p></section>';
	}
}
