<?php
/**
 * Overview, Newsroom board and Editorial Workflow screens.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Content;
use EditorialOS\Newsroom\Install;
use EditorialOS\Newsroom\Live;
use EditorialOS\Newsroom\Metrics;
use EditorialOS\Newsroom\Newsletter;
use EditorialOS\Newsroom\Plugin;
use EditorialOS\Newsroom\Workflow;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Pages_Newsroom {

	/** Stories by workflow state (work in progress only). */
	private static function board_items( array $filter = array() ) {
		$args = array(
			'post_type'      => Content::story_types(),
			'post_status'    => array( 'draft', 'pending', 'future' ),
			'posts_per_page' => 200,
			'orderby'        => 'modified',
			'no_found_rows'  => true,
		);
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['author'] = get_current_user_id();
		}
		if ( ! empty( $filter['cat'] ) ) {
			$args['cat'] = (int) $filter['cat'];
		}
		if ( ! empty( $filter['assignee'] ) ) {
			$args['meta_query'] = array( array( 'key' => '_editorialos_assignee', 'value' => (string) (int) $filter['assignee'] ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$board = array_fill_keys( Workflow::BOARD, array() );
		foreach ( get_posts( $args ) as $p ) {
			$s = Workflow::state( $p );
			if ( isset( $board[ $s ] ) ) {
				$board[ $s ][] = $p;
			}
		}
		return $board;
	}

	private static function overdue() {
		return get_posts(
			array(
				'post_type'      => Content::story_types(),
				'post_status'    => array( 'draft', 'pending' ),
				'posts_per_page' => 20,
				'no_found_rows'  => true,
				'meta_key'       => '_editorialos_deadline', // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => 'meta_value',
				'order'          => 'ASC',
				'meta_query'     => array( array( 'key' => '_editorialos_deadline', 'value' => current_time( 'Y-m-d H:i' ), 'compare' => '<', 'type' => 'CHAR' ), array( 'key' => '_editorialos_deadline', 'value' => '', 'compare' => '!=' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	/** The dashboard: drawn by admin.js from Dashboard::data(), refreshed live, widgets arranged per user. */
	public static function overview() {
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 7; // phpcs:ignore WordPress.Security.NonceVerification
		$data = \EditorialOS\Newsroom\Dashboard::data( $days );
		$user = wp_get_current_user();
		$hour = (int) current_time( 'G' );
		echo '<div class="fnd" id="fnd">';
		echo '<div class="fna-head fnd-head"><div><h1>Good ' . ( $hour < 12 ? 'morning' : ( $hour < 17 ? 'afternoon' : 'evening' ) ) . ', ' . esc_html( $user->display_name ) . '</h1><p>' . esc_html( wp_date( 'l j F Y' ) ) . ' · <span class="fnd-status"><span class="fnd-pulse" aria-hidden="true"></span><span data-fnd-updated>Live</span></span></p></div><div class="fna-actions">';
		echo '<div class="fnd-seg" role="group" aria-label="Period">';
		foreach ( \EditorialOS\Newsroom\Dashboard::RANGES as $d ) {
			printf( '<button type="button" data-fnd-days="%1$d" aria-pressed="%2$s">%1$d days</button>', (int) $d, $d === $data['days'] ? 'true' : 'false' );
		}
		echo '</div><button type="button" class="fna-btn" data-fnd-refresh title="Refresh now"><span class="dashicons dashicons-update" aria-hidden="true"></span><span class="screen-reader-text">Refresh now</span></button><button type="button" class="fna-btn" data-fnd-pause aria-pressed="false" title="Pause live updates"><span class="dashicons dashicons-controls-pause" aria-hidden="true"></span><span class="screen-reader-text">Pause live updates</span></button><button type="button" class="fna-btn" data-fnd-customize aria-pressed="false"><span class="dashicons dashicons-screenoptions" aria-hidden="true"></span> Customise</button></div></div>';
		echo '<div class="fnd-custom" data-fnd-panel hidden><p><strong>Customise your dashboard.</strong> Show or hide widgets, change their width, and drag them into the order you like. Saved for your account only.</p><ul class="fnd-custom-list" data-fnd-list></ul><div class="fna-savebar"><button type="button" class="fna-btn fna-btn--accent" data-fnd-save>Done</button><button type="button" class="fna-btn fna-btn--ghost" data-fnd-reset>Reset to default</button></div></div>';
		echo '<div class="fnd-grid" data-fnd-grid aria-live="polite"></div>';
		echo '<noscript><div class="fna-notice fna-notice--warn">The dashboard needs JavaScript. Use the Newsroom, All Articles and Analytics pages instead.</div></noscript>';
		wp_print_inline_script_tag( wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/json', 'id' => 'fnd-data' ) );
		echo '</div>';
	}

	public static function feed( $rows ) {
		if ( ! $rows ) {
			echo '<p class="fna-empty">Submissions, reviews, approvals, publishing and live updates will appear here.</p>';
			return;
		}
		echo '<ul class="fna-feed">';
		foreach ( $rows as $r ) {
			$u    = get_userdata( $r->user_id );
			$tone = array( 'published' => 'ok', 'approved' => 'ok', 'rejected' => 'bad', 'expired' => 'off', 'archived' => 'off', 'submitted' => 'info', 'review_started' => 'info' )[ $r->action ] ?? 'off';
			printf(
				'<li><span class="fna-dot fna-dot--%s"></span><div><strong>%s</strong> %s <a href="%s">%s</a>%s<small>%s ago</small></div></li>',
				esc_attr( $tone ),
				esc_html( $u ? $u->display_name : 'System' ),
				esc_html( str_replace( '_', ' ', $r->action ) ),
				esc_url( (string) get_edit_post_link( $r->post_id ) ),
				esc_html( get_the_title( $r->post_id ) ? get_the_title( $r->post_id ) : '(deleted story)' ),
				$r->note ? ' — <em>' . esc_html( $r->note ) . '</em>' : '',
				esc_html( human_time_diff( strtotime( $r->created_at . ' UTC' ) ) )
			);
		}
		echo '</ul>';
	}

	/** Compact table of stories with state, assignee and deadline. */
	public static function story_table( array $posts, $empty, $assign = false ) {
		if ( ! $posts ) {
			echo '<p class="fna-empty">' . esc_html( $empty ) . '</p>';
			return;
		}
		echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Story</th><th>State</th><th>Writer</th><th>Assigned</th><th>Deadline</th><th></th></tr></thead><tbody>';
		foreach ( $posts as $p ) {
			$a  = get_userdata( (int) $p->post_author );
			$as = get_userdata( (int) Content::meta( $p->ID, 'assignee' ) );
			$dl = Content::meta( $p->ID, 'deadline' );
			$late = $dl && $dl < current_time( 'Y-m-d H:i' );
			echo '<tr><td><a class="fna-strong" href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '">' . esc_html( get_the_title( $p ) ? get_the_title( $p ) : '(no title)' ) . '</a></td><td>' . Admin::state_badge( Workflow::state( $p ) ) . '</td><td>' . esc_html( $a ? $a->display_name : '' ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			if ( $assign && current_user_can( 'editorialos_assign' ) ) {
				Admin::action_form( 'editorialos_articles_bulk', 'editorialos_articles_bulk', array( 'ids[]' => $p->ID, 'bulk' => 'assign' ), 'class="fna-mini-form"' );
				Admin::user_select( 'bulk_value', $as ? $as->ID : 0, 'edit_posts', 'Unassigned', 'aria-label="Assign to" data-autosubmit' );
				echo '<noscript><button class="fna-btn fna-btn--sm">Assign</button></noscript></form>';
			} else {
				echo esc_html( $as ? $as->display_name : '—' );
			}
			echo '</td><td' . ( $late ? ' class="fna-late"' : '' ) . '>' . esc_html( $dl ? $dl : '—' ) . '</td><td class="fna-right fna-row-actions">';
			foreach ( Workflow::actions_for( $p ) as $do => $label ) {
				if ( 'reject' === $do || 'duplicate' === $do ) {
					continue; // a rejection needs a note: done from the story editor
				}
				echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( Workflow::action_url( $p->ID, $do ) ) . '">' . esc_html( $label ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function board() {
		$cat      = isset( $_GET['cat'] ) ? absint( $_GET['cat'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$assignee = isset( $_GET['assignee'] ) ? absint( $_GET['assignee'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$board    = self::board_items( array( 'cat' => $cat, 'assignee' => $assignee ) );
		$actions  = '<a class="fna-btn fna-btn--accent" href="' . esc_url( admin_url( 'post-new.php' ) ) . '">New story</a>';
		if ( post_type_exists( 'editorialos_brief' ) ) {
			$actions .= '<a class="fna-btn" href="' . esc_url( admin_url( 'post-new.php?post_type=brief' ) ) . '">New brief</a>';
		}
		Admin::head( 'Newsroom', 'Every story in progress, by where it is in the editorial workflow. Use the buttons on a card to move it on; rejecting needs a note, so do that from the story.', $actions );

		echo '<form method="get" class="fna-inline fna-filters"><input type="hidden" name="page" value="editorialos-newsroom"><label class="fna-field"><span>Category</span>';
		Admin::cat_select( 'cat', $cat );
		echo '</label><label class="fna-field"><span>Assigned to</span>';
		Admin::user_select( 'assignee', $assignee, 'edit_posts', 'Anyone' );
		echo '</label><div class="fna-inline-btns"><button class="fna-btn">Filter</button>' . ( $cat || $assignee ? '<a class="fna-btn fna-btn--ghost" href="' . esc_url( admin_url( 'admin.php?page=editorialos-newsroom' ) ) . '">Clear</a>' : '' ) . '</div></form>';

		echo '<div class="fna-board">';
		foreach ( Workflow::BOARD as $k ) {
			echo '<div class="fna-col fna-col--' . esc_attr( $k ) . '"><h3>' . esc_html( Workflow::STATES[ $k ] ) . ' <span>' . count( $board[ $k ] ) . '</span></h3>';
			if ( ! $board[ $k ] ) {
				echo '<p class="fna-empty">Nothing here.</p>';
			}
			foreach ( array_slice( $board[ $k ], 0, 25 ) as $p ) {
				$a   = get_userdata( (int) $p->post_author );
				$as  = get_userdata( (int) Content::meta( $p->ID, 'assignee' ) );
				$dl  = Content::meta( $p->ID, 'deadline' );
				$cat_names = wp_list_pluck( get_the_category( $p->ID ), 'name' );
				echo '<div class="fna-story"><a href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '"><strong>' . esc_html( get_the_title( $p ) ? get_the_title( $p ) : '(no title)' ) . '</strong></a>';
				echo '<span>' . esc_html( implode( ', ', array_slice( $cat_names, 0, 2 ) ) . ( $cat_names ? ' · ' : '' ) . ( $a ? $a->display_name : '' ) ) . '</span>';
				if ( $as || $dl ) {
					echo '<span class="fna-story-meta">' . ( $as ? '<span class="dashicons dashicons-admin-users" aria-hidden="true"></span>' . esc_html( $as->display_name ) . ' ' : '' ) . ( $dl ? '<span class="' . ( $dl < current_time( 'Y-m-d H:i' ) ? 'fna-late' : '' ) . '"><span class="dashicons dashicons-clock" aria-hidden="true"></span>' . esc_html( mysql2date( 'j M H:i', $dl ) ) . '</span>' : '' ) . '</span>';
				}
				if ( 'scheduled' === $k ) {
					echo '<span class="fna-story-meta">Publishes ' . esc_html( mysql2date( 'j M H:i', $p->post_date ) ) . '</span>';
				}
				$acts = array_diff_key( Workflow::actions_for( $p ), array( 'reject' => 1, 'duplicate' => 1 ) );
				if ( $acts ) {
					echo '<div class="fna-story-acts">';
					foreach ( $acts as $do => $label ) {
						echo '<a href="' . esc_url( Workflow::action_url( $p->ID, $do ) ) . '"' . ( 'archive' === $do ? ' data-confirm="Archive this story? It leaves the site but is kept."' : '' ) . '>' . esc_html( $label ) . '</a>';
					}
					echo '</div>';
				}
				echo '</div>';
			}
			if ( count( $board[ $k ] ) > 25 ) {
				echo '<a class="fna-more" href="' . esc_url( admin_url( 'admin.php?page=editorialos-articles&state=' . $k ) ) . '">' . ( count( $board[ $k ] ) - 25 ) . ' more →</a>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	public static function workflow() {
		$tabs = array( 'mine' => 'Assigned to me' );
		if ( current_user_can( 'editorialos_approve' ) || current_user_can( 'editorialos_review' ) ) {
			$tabs['queue'] = 'Review queue';
		}
		$tabs['deadlines'] = 'Deadlines';
		$tabs['rejected']  = 'Sent back';
		$tabs['approved']  = 'Approved, not published';
		if ( current_user_can( 'editorialos_assign' ) ) {
			$tabs['unassigned'] = 'Unassigned';
		}
		$tabs['activity'] = 'Activity';
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'mine'; // phpcs:ignore WordPress.Security.NonceVerification
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'mine';

		$approval = \EditorialOS\Newsroom\Settings::get( 'require_approval', false );
		Admin::head( 'Editorial workflow', 'Draft → Pending review → In editorial review → Approved → Scheduled or Published. ' . ( $approval ? 'Stories must be approved before they can be published.' : 'Approval is optional: anyone with publishing rights can publish directly (change this in Settings › Newsroom).' ) );
		echo '<nav class="fna-subtabs">';
		foreach ( $tabs as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=editorialos-workflow&tab=' . $k ) ), $k === $tab ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav><section class="fna-card">';
		$base = array( 'post_type' => Content::story_types(), 'posts_per_page' => 100, 'no_found_rows' => true, 'orderby' => 'modified' );
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$base['author'] = get_current_user_id();
		}
		switch ( $tab ) {
			case 'mine':
				unset( $base['author'] );
				$posts = get_posts( $base + array( 'post_status' => array( 'draft', 'pending', 'future' ), 'meta_query' => array( array( 'key' => '_editorialos_assignee', 'value' => (string) get_current_user_id() ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				self::story_table( $posts, 'Nothing is assigned to you.' );
				break;
			case 'queue':
				$posts = array_filter( get_posts( $base + array( 'post_status' => array( 'pending', 'draft' ), 'order' => 'ASC' ) ), static fn( $p ) => in_array( Workflow::state( $p ), array( 'pending', 'review' ), true ) );
				self::story_table( array_values( $posts ), 'The review queue is empty.', true );
				break;
			case 'deadlines':
				$posts = get_posts( $base + array( 'post_status' => array( 'draft', 'pending' ), 'meta_key' => '_editorialos_deadline', 'orderby' => 'meta_value', 'order' => 'ASC', 'meta_query' => array( array( 'key' => '_editorialos_deadline', 'value' => '', 'compare' => '!=' ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				self::story_table( $posts, 'No open story has a deadline. Set one in the Workflow box on a story.', true );
				break;
			case 'rejected':
			case 'approved':
				$posts = array_filter( get_posts( $base + array( 'post_status' => array( 'draft', 'pending' ), 'meta_query' => array( array( 'key' => '_editorialos_stage', 'value' => $tab ) ) ) ), static fn( $p ) => Workflow::state( $p ) === $tab ); // phpcs:ignore WordPress.DB.SlowDBQuery
				self::story_table( array_values( $posts ), 'rejected' === $tab ? 'Nothing has been sent back.' : 'Nothing is waiting to be published.', true );
				break;
			case 'unassigned':
				$posts = get_posts( $base + array( 'post_status' => array( 'draft', 'pending' ), 'meta_query' => array( 'relation' => 'OR', array( 'key' => '_editorialos_assignee', 'compare' => 'NOT EXISTS' ), array( 'key' => '_editorialos_assignee', 'value' => '' ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				self::story_table( $posts, 'Every open story has someone assigned.', true );
				break;
			case 'activity':
				global $wpdb;
				$t    = Install::table( 'activity' );
				$rows = $wpdb->get_results( "SELECT post_id, user_id, action, note, created_at FROM $t ORDER BY id DESC LIMIT 100" ); // phpcs:ignore WordPress.DB.PreparedSQL
				self::feed( $rows );
				break;
		}
		echo '</section>';
	}
}
