<?php
/**
 * Analytics and the full notification list.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Install;
use EditorialOS\Newsroom\Metrics;
use EditorialOS\Newsroom\Notify;
use EditorialOS\Newsroom\Reports;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Pages_Insights {

	const RANGES = array( 7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '12 months' ); // kept for older links (?days=N)

	public static function analytics() {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only filters
		$args = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated in Reports::range()
		if ( ! isset( $args['range'] ) && isset( $args['days'] ) ) {
			$args['range'] = (string) absint( $args['days'] ); // older ?days=N links
		}
		// phpcs:enable
		$r      = Reports::range( (array) $args );
		$prevr  = Reports::previous( $r );
		$base   = admin_url( 'admin.php?page=editorialos-analytics' );
		$report = wp_nonce_url( add_query_arg( array( 'action' => 'editorialos_report_export' ) + Reports::args( $r ), admin_url( 'admin-post.php' ) ), 'editorialos_report_export' );
		$ga     = (string) Settings::get( 'ga4_id' );
		Admin::head(
			'Analytics',
			'<strong>Recorded by Sumcoders Newsroom:</strong> one view each time a reader opens a story — no cookies, no IP addresses, and the newsroom’s own visits are not counted. ' . ( $ga ? '<strong>Google Analytics</strong> (' . esc_html( $ga ) . ') measures separately with its own rules, so its numbers will differ; see them in Google Analytics.' : 'Traffic sources and devices are counted from the reader’s browser, without cookies. Add a Google Analytics 4 ID under Integrations to measure with Google as well.' ),
			'<a class="fna-btn fna-btn--accent" href="' . esc_url( $report ) . '"><span class="dashicons dashicons-download" aria-hidden="true"></span> Download report</a>'
		);

		echo '<nav class="fna-subtabs">';
		foreach ( Reports::RANGES as $k => $label ) {
			if ( 'custom' === $k ) {
				continue;
			}
			printf( '<a href="%s" class="%s">%s</a>', esc_url( add_query_arg( 'range', $k, $base ) ), (string) $k === $r['key'] ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="fna-card" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;padding:12px 16px"><input type="hidden" name="page" value="editorialos-analytics"><input type="hidden" name="range" value="custom">';
		printf( '<label class="fna-field" style="margin:0"><span>From</span><input type="date" name="from" value="%s" max="%s" required></label>', esc_attr( $r['from'] ), esc_attr( gmdate( 'Y-m-d', current_time( 'timestamp' ) ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		printf( '<label class="fna-field" style="margin:0"><span>To</span><input type="date" name="to" value="%s" max="%s" required></label>', esc_attr( $r['to'] ), esc_attr( gmdate( 'Y-m-d', current_time( 'timestamp' ) ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		echo '<button class="fna-btn' . ( 'custom' === $r['key'] ? ' fna-btn--accent' : '' ) . '">Show custom range</button><span class="fna-muted">Showing <strong>' . esc_html( $r['label'] ) . '</strong> (' . (int) $r['days'] . ' ' . ( 1 === $r['days'] ? 'day' : 'days' ) . '). Up to ' . (int) Reports::MAX_DAYS . ' days.</span></form>';
		if ( $r['error'] ) {
			echo '<div class="fna-notice fna-notice--warn">' . esc_html( $r['error'] ) . '</div>';
		}

		$days  = $r['days'];
		$total = Reports::total( $r );
		$prev  = Reports::total( $prevr );
		$read  = Reports::stories_read( $r );
		$pub   = Reports::published( $r );
		echo '<div class="fna-stats">';
		Admin::stat( 'Views', $total, '', $prev ? sprintf( '%+d%% on the %d %s before', round( ( $total - $prev ) / $prev * 100 ), $days, 1 === $days ? 'day' : 'days' ) : '' );
		Admin::stat( 'Average a day', round( $total / $days ) );
		Admin::stat( 'Stories read', $read );
		Admin::stat( 'Stories published', $pub );
		Admin::stat( 'Views per story read', $read ? round( $total / $read, 1 ) : 0 );
		echo '</div>';

		$series = Reports::series( $r );
		echo '<div class="fna-grid"><section class="fna-card fna-span-4"><h2>Views per day <small class="fna-muted">Recorded by Sumcoders Newsroom</small></h2>';
		if ( array_sum( $series ) ) {
			if ( $days > 90 ) {
				$w = array();
				$l = array();
				foreach ( array_chunk( $series, 7, true ) as $chunk ) {
					$w[] = array_sum( $chunk );
					$l[] = wp_date( 'j M', strtotime( (string) array_key_first( $chunk ) ) );
				}
				Admin::chart( 'fna-an-views', 'bar', $l, array( array( 'label' => 'Views per week', 'data' => $w ) ), 'Views per week' );
			} else {
				$labels = array_map( static fn( $d ) => wp_date( 'j M', strtotime( $d ) ), array_keys( $series ) );
				Admin::chart( 'fna-an-views', $days > 2 ? 'line' : 'bar', $labels, array( array( 'label' => 'Views', 'data' => array_values( $series ) ) ), 'Views per day' );
			}
		} else {
			echo '<p class="fna-empty">No views recorded in this period.</p>';
		}
		echo '</section>';

		$top = Reports::top_counts( $r, 15 );
		echo '<section class="fna-card fna-span-2"><h2>Top stories</h2>';
		if ( $top ) {
			echo '<ol class="fna-rank">';
			foreach ( $top as $row ) {
				printf( '<li><a href="%s" target="_blank" rel="noopener">%s</a><span>%s</span></li>', esc_url( get_permalink( (int) $row->post_id ) ), esc_html( get_the_title( (int) $row->post_id ) ), esc_html( number_format_i18n( (int) $row->views ) ) );
			}
			echo '</ol>';
		} else {
			echo '<p class="fna-empty">Nothing yet.</p>';
		}
		echo '</section>';

		echo '<section class="fna-card fna-span-2"><h2>By desk</h2>';
		self::bars( Reports::by_term( $r, 'category', 10 ), 'name' );
		echo '</section><section class="fna-card fna-span-2"><h2>By author</h2>';
		$rows = Reports::by_author( $r, 10 );
		foreach ( $rows as $row ) {
			$u         = get_userdata( (int) $row->user_id );
			$row->name = ( $u ? $u->display_name : 'Unknown' ) . ' (' . (int) $row->stories . ')';
		}
		self::bars( $rows, 'name' );
		echo '</section><section class="fna-card fna-span-2"><h2>By location</h2>';
		self::bars( taxonomy_exists( 'editorialos_location' ) ? Reports::by_term( $r, 'editorialos_location', 10 ) : array(), 'name' );
		$labels = array( 'direct' => 'Direct / apps', 'search' => 'Search engines', 'social' => 'Social media', 'referral' => 'Other websites', 'internal' => 'From your own pages', 'desktop' => 'Desktop', 'mobile' => 'Phone', 'tablet' => 'Tablet' );
		$named  = static function ( $rows ) use ( $labels ) {
			foreach ( $rows as $row ) {
				$row->name = $labels[ $row->name ] ?? $row->name;
			}
			return $rows;
		};
		echo '</section><section class="fna-card fna-span-2"><h2>Traffic sources</h2>';
		self::bars( $named( Reports::by_dim( $r, 'source', 6 ) ), 'name' );
		echo '</section><section class="fna-card fna-span-2"><h2>Devices</h2>';
		self::bars( $named( Reports::by_dim( $r, 'device', 3 ) ), 'name' );
		echo '</section><section class="fna-card fna-span-4"><h2>Top referrers</h2><p class="fna-muted">Search engines, social networks and other sites that sent readers, recorded by Sumcoders Newsroom from the day this was switched on.</p>';
		self::bars( Reports::by_dim( $r, 'ref', 15 ), 'name' );
		echo '</section></div>';
	}

	private static function bars( array $rows, $key ) {
		if ( ! $rows ) {
			echo '<p class="fna-empty">Nothing yet.</p>';
			return;
		}
		$max = max( 1, max( array_map( static fn( $r ) => (int) $r->views, $rows ) ) );
		echo '<ul class="fna-hbars">';
		foreach ( $rows as $r ) {
			printf( '<li><span class="fna-hbar-label">%s</span><span class="fna-hbar"><i style="width:%d%%"></i></span><span class="fna-hbar-n">%s</span></li>', esc_html( $r->$key ), (int) round( (int) $r->views / $max * 100 ), esc_html( number_format_i18n( (int) $r->views ) ) );
		}
		echo '</ul>';
	}

	public static function notifications() {
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['read'] ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'editorialos_notes_read' ) ) {
			Notify::mark_read();
		}
		global $wpdb;
		$t     = Install::table( 'notify' );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE user_id = %d", get_current_user_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rows  = Notify::latest( 0, 40, ( $paged - 1 ) * 40 );
		$read  = wp_nonce_url( admin_url( 'admin.php?page=editorialos-notifications&read=1' ), 'editorialos_notes_read' );
		Admin::head( 'Notifications', 'Assignments, review requests, approvals, rejections and deadline reminders for you. Kept for 90 days. ' . ( Settings::get( 'notify_email', true ) ? 'They are also emailed, unless you turned that off on your profile.' : '' ), Notify::unread() ? '<a class="fna-btn" href="' . esc_url( $read ) . '">Mark all read</a>' : '' );
		echo '<section class="fna-card">';
		if ( ! $rows ) {
			echo '<p class="fna-empty">No notifications.</p></section>';
			return;
		}
		echo '<ul class="fna-notes">';
		foreach ( $rows as $r ) {
			printf( '<li class="%s"><span class="fna-dot fna-dot--%s"></span><div>%s<small>%s ago · %s</small></div></li>', $r->is_read ? '' : 'is-unread', esc_attr( in_array( $r->type, array( 'rejected', 'deadline', 'expired' ), true ) ? 'bad' : ( in_array( $r->type, array( 'approved', 'published' ), true ) ? 'ok' : 'info' ) ), $r->url ? '<a href="' . esc_url( $r->url ) . '">' . esc_html( $r->title ) . '</a>' : esc_html( $r->title ), esc_html( human_time_diff( strtotime( $r->created_at . ' UTC' ) ) ), esc_html( str_replace( '_', ' ', $r->type ) ) );
		}
		echo '</ul>';
		Admin::pager( $total, 40, $paged, array( 'page' => 'editorialos-notifications' ) );
		echo '</section>';
		if ( Notify::unread() ) {
			Notify::mark_read();
		}
	}
}
