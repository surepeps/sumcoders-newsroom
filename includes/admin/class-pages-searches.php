<?php
/**
 * What readers search for: top searches, searches that found nothing (content gaps), CSV export.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Searchlog;

defined( 'ABSPATH' ) || exit;

final class Pages_Searches {

	const RANGES = array( 1 => 'Today', 7 => '7 days', 30 => '30 days', 90 => '90 days' );

	public static function render() {
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 7; // phpcs:ignore WordPress.Security.NonceVerification
		$days = isset( self::RANGES[ $days ] ) ? $days : 7;
		$csv  = wp_nonce_url( admin_url( 'admin-post.php?action=editorialos_searches_export&days=' . $days ), 'editorialos_searches_export' );
		Admin::head( 'Searches', 'What readers type into the search box (staff and bots are not counted). Searches that found nothing show stories readers want but cannot find. Popular searches appear on the search and 404 pages once a term has been searched ' . Searchlog::MIN . ' times in a week.', '<a class="fna-btn" href="' . esc_url( $csv ) . '">Export CSV</a>' );
		echo '<nav class="fna-subtabs">';
		foreach ( self::RANGES as $d => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=editorialos-searches&days=' . $d ) ), $d === $days ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		$top    = Searchlog::top( $days, 30 );
		$zero   = Searchlog::top( $days, 30, true );
		$hidden = (array) get_option( Searchlog::HIDDEN, array() );
		$total  = array_sum( array_map( static fn( $r ) => (int) $r['n'], Searchlog::top( $days, 5000 ) ) );
		echo '<div class="fna-stats">';
		Admin::stat( 'Searches', $total );
		Admin::stat( 'Different terms', count( Searchlog::top( $days, 5000 ) ) );
		Admin::stat( 'Found nothing', array_sum( array_map( static fn( $r ) => (int) $r['n'], Searchlog::top( $days, 5000, true ) ) ) );
		echo '</div><div class="fna-grid"><section class="fna-card fna-span-2"><h2>Top searches</h2>';
		self::table( $top, $hidden, true );
		echo '</section><section class="fna-card fna-span-2"><h2>Searches that found nothing</h2><p class="fna-muted">Ideas for stories, explainers or better tags.</p>';
		self::table( $zero, $hidden, false );
		echo '</section></div>';
	}

	private static function table( array $rows, array $hidden, $actions ) {
		if ( ! $rows ) {
			echo '<p class="fna-empty">No searches in this period.</p>';
			return;
		}
		$can = current_user_can( 'edit_others_posts' );
		echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Search</th><th>Times</th>' . ( $actions ? '<th>Results</th><th></th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$off = in_array( $r['term'], $hidden, true );
			echo '<tr><td><a href="' . esc_url( get_search_link( $r['term'] ) ) . '" target="_blank" rel="noopener">' . esc_html( $r['term'] ) . '</a>' . ( $off ? ' <span class="fna-badge fna-badge--off">Hidden</span>' : '' ) . '</td><td>' . esc_html( number_format_i18n( (int) $r['n'] ) ) . '</td>';
			if ( $actions ) {
				echo '<td>' . esc_html( number_format_i18n( (int) $r['r'] ) ) . '</td><td class="fna-row-actions">';
				if ( $can ) {
					Admin::action_form( 'editorialos_search_hide', 'editorialos_search_hide', array( 'term' => $r['term'] ), 'style="display:inline"' );
					echo '<button class="fna-btn fna-btn--sm" title="' . esc_attr( $off ? 'Show in the public popular-searches list again' : 'Keep this term out of the public popular-searches list' ) . '">' . ( $off ? 'Show' : 'Hide' ) . '</button></form>';
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}
}
