<?php
/**
 * Comments queue: held, reported and spam comments with approve / spam / trash / reply and bulk actions.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Moderation;

defined( 'ABSPATH' ) || exit;

final class Pages_Moderation {

	const VIEWS = array(
		'held'     => 'Waiting',
		'reported' => 'Reported',
		'spam'     => 'Spam',
	);

	public static function render() {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'held'; // phpcs:ignore WordPress.Security.NonceVerification
		$view = isset( self::VIEWS[ $view ] ) ? $view : 'held';
		$post = isset( $_GET['story'] ) ? absint( $_GET['story'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$per   = 30;
		$counts = Moderation::counts( $post );

		Admin::head( 'Comments', 'Comments waiting for a moderator, comments readers have reported, and spam. Rules for what is held are under <a href="' . esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=moderation' ) ) . '">Settings › Comments</a>.', '<a class="fna-btn" href="' . esc_url( admin_url( 'edit-comments.php' ) ) . '">All comments</a>' );
		echo '<nav class="fna-subtabs">';
		foreach ( self::VIEWS as $k => $label ) {
			printf( '<a href="%s" class="%s">%s <em class="fna-count">%d</em></a>', esc_url( add_query_arg( array_filter( array( 'page' => 'editorialos-moderation', 'view' => $k, 'story' => $post ) ), admin_url( 'admin.php' ) ) ), $k === $view ? 'is-active' : '', esc_html( $label ), (int) $counts[ $k ] );
		}
		echo '</nav>';

		$args = array( 'number' => $per, 'offset' => ( $paged - 1 ) * $per, 'orderby' => 'comment_date_gmt', 'order' => 'DESC', 'type' => 'comment' );
		if ( $post ) {
			$args['post_id'] = $post;
		}
		if ( 'held' === $view ) {
			$args['status'] = 'hold';
		} elseif ( 'spam' === $view ) {
			$args['status'] = 'spam';
		} else {
			$args['status']     = 'approve';
			$args['meta_query'] = array( array( 'key' => '_editorialos_reports', 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$list = get_comments( $args );

		echo '<section class="fna-card">';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="fna-filters"><input type="hidden" name="page" value="editorialos-moderation"><input type="hidden" name="view" value="' . esc_attr( $view ) . '"><label class="fna-field" style="flex-direction:row;align-items:center;gap:8px"><span>Story ID</span><input type="number" min="0" name="story" value="' . ( $post ? (int) $post : '' ) . '" style="width:110px"></label> <button class="fna-btn fna-btn--sm">Filter</button>';
		if ( $post ) {
			echo ' <a class="fna-link" href="' . esc_url( admin_url( 'admin.php?page=editorialos-moderation&view=' . $view ) ) . '">Show all stories</a> <span class="fna-muted">Showing: ' . esc_html( get_the_title( $post ) ) . '</span>';
		}
		echo '</form>';

		if ( ! $list ) {
			echo '<p class="fna-empty">' . esc_html( 'held' === $view ? 'Nothing is waiting. Well done.' : ( 'reported' === $view ? 'No reader reports.' : 'No spam.' ) ) . '</p></section>';
			return;
		}

		Admin::action_form( 'editorialos_mod', 'editorialos_mod', array(), 'id="fna-mod-bulk"' );
		echo '<div class="fna-bulk"><select name="do" aria-label="Bulk action"><option value="">Bulk action…</option>';
		$bulk = 'spam' === $view ? array( 'unspam' => 'Not spam (back to the queue)', 'approve' => 'Approve', 'trash' => 'Move to bin' ) : array( 'approve' => 'reported' === $view ? 'Keep (clear reports)' : 'Approve', 'hold' => 'Unpublish (back to the queue)', 'spam' => 'Mark as spam', 'trash' => 'Move to bin' );
		if ( 'held' === $view ) {
			unset( $bulk['hold'] );
		}
		foreach ( $bulk as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
		}
		echo '</select> <button class="fna-btn fna-btn--sm">Apply</button></div>';
		echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th class="fna-cb"><input type="checkbox" data-check-all aria-label="Select all"></th><th>Comment</th><th>Story</th><th>Reports</th><th>When</th><th></th></tr></thead><tbody>';
		foreach ( $list as $c ) {
			$reports = (int) get_comment_meta( $c->comment_ID, '_editorialos_reports', true );
			echo '<tr><td class="fna-cb"><input type="checkbox" name="ids[]" value="' . (int) $c->comment_ID . '" aria-label="Select"></td><td style="max-width:520px"><strong>' . esc_html( $c->comment_author ? $c->comment_author : 'Anonymous' ) . '</strong> <span class="fna-muted">' . esc_html( $c->comment_author_email ) . '</span><div>' . wp_kses_post( wpautop( $c->comment_content ) ) . '</div>';
			if ( $c->comment_parent ) {
				echo '<div class="fna-row-links">In reply to comment #' . (int) $c->comment_parent . '</div>';
			}
			echo '</td><td><a href="' . esc_url( (string) get_permalink( $c->comment_post_ID ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $c->comment_post_ID ) ) . '</a><div class="fna-row-links"><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-moderation&view=' . $view . '&story=' . $c->comment_post_ID ) ) . '">Only this story</a></div></td>';
			echo '<td>' . ( $reports ? '<span class="fna-badge fna-badge--bad">' . (int) $reports . '</span>' : '—' ) . '</td>';
			echo '<td>' . esc_html( human_time_diff( strtotime( $c->comment_date_gmt . ' UTC' ) ) ) . ' ago</td><td class="fna-row-actions">';
			$one = array( 'approve' => 'reported' === $view ? 'Keep' : 'Approve', 'spam' => 'Spam', 'trash' => 'Bin' );
			if ( 'spam' === $view ) {
				$one = array( 'unspam' => 'Not spam', 'trash' => 'Bin' );
			}
			foreach ( $one as $k => $l ) {
				printf( '<button class="fna-btn fna-btn--sm%s" form="fna-mod-one-%d" name="do" value="%s">%s</button>', 'trash' === $k || 'spam' === $k ? ' fna-btn--danger' : '', (int) $c->comment_ID, esc_attr( $k ), esc_html( $l ) );
			}
			if ( 'spam' !== $view ) {
				echo '<details style="margin-top:6px"><summary class="fna-link">Reply</summary><div data-fna-reply="' . (int) $c->comment_ID . '"></div></details>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div></form>';

		// Per-row forms live outside the bulk form (forms cannot nest); the buttons above point at them with form="…".
		foreach ( $list as $c ) {
			Admin::action_form( 'editorialos_mod', 'editorialos_mod', array( 'one' => $c->comment_ID ), 'id="fna-mod-one-' . (int) $c->comment_ID . '" hidden' );
			echo '</form>';
			if ( 'spam' !== $view ) {
				Admin::action_form( 'editorialos_mod_reply', 'editorialos_mod_reply_' . $c->comment_ID, array( 'parent' => $c->comment_ID ), 'class="fna-mod-replyform" data-fna-reply-for="' . (int) $c->comment_ID . '"' );
				echo '<label class="fna-field"><span>Your reply (published as ' . esc_html( wp_get_current_user()->display_name ) . ')</span><textarea name="reply" rows="3" required></textarea></label><button class="fna-btn fna-btn--accent fna-btn--sm">Publish reply</button></form>';
			}
		}
		$total = (int) $counts[ $view ];
		Admin::pager( $total, $per, $paged, array_filter( array( 'page' => 'editorialos-moderation', 'view' => $view, 'story' => $post ) ) );
		echo '</section>';
		// Move each reply form into its row's <details> (it was printed outside the bulk form).
		\EditorialOS\Newsroom\Assets::script( 'moderation-reply' ); // fields stay owned by their own form (form=""), so no form is nested inside the bulk form
	}
}
