<?php
/**
 * All Articles: search, filters, sorting, bulk actions and CSV export.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Articles;
use EditorialOS\Newsroom\Content;
use EditorialOS\Newsroom\Metrics;
use EditorialOS\Newsroom\Plugin;
use EditorialOS\Newsroom\Workflow;

defined( 'ABSPATH' ) || exit;

final class Pages_Articles {

	public static function render() {
		$f    = Articles::filter( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- read-only filter
		$q    = new \WP_Query( Articles::query_args( $f, 25 ) );
		$args = array_filter(
			array(
				'page'     => 'editorialos-articles',
				's'        => $f['s'],
				'state'    => $f['state'],
				'ptype'    => $f['type'],
				'cat'      => $f['cat'],
				'author'   => $f['author'],
				'assignee' => $f['assignee'],
				'flag'     => $f['flag'],
				'from'     => $f['from'],
				'to'       => $f['to'],
				'orderby'  => 'date' !== $f['orderby'] ? $f['orderby'] : '',
				'order'    => 'DESC' !== $f['order'] ? strtolower( $f['order'] ) : '',
			)
		);
		$export = wp_nonce_url( add_query_arg( array_merge( $args, array( 'action' => 'editorialos_articles_export' ) ), admin_url( 'admin-post.php' ) ), 'editorialos_articles_export' );
		Admin::head(
			'All articles',
			sprintf( '%s stor%s match.', number_format_i18n( $q->found_posts ), 1 === (int) $q->found_posts ? 'y' : 'ies' ),
			'<a class="fna-btn" href="' . esc_url( $export ) . '">Export CSV</a><a class="fna-btn fna-btn--accent" href="' . esc_url( admin_url( 'post-new.php' ) ) . '">Add new</a>'
		);

		// State tabs
		echo '<nav class="fna-subtabs">';
		$states = array( '' => 'All' ) + Workflow::STATES;
		foreach ( $states as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( add_query_arg( array_merge( $args, array( 'state' => $k, 'paged' => 1 ) ), admin_url( 'admin.php' ) ) ), $k === $f['state'] ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav>';

		// Filters
		echo '<form method="get" class="fna-card fna-filters"><input type="hidden" name="page" value="editorialos-articles"><input type="hidden" name="state" value="' . esc_attr( $f['state'] ) . '"><div class="fna-inline">';
		echo '<label class="fna-field fna-grow"><span>Search</span><input type="search" name="s" value="' . esc_attr( $f['s'] ) . '" placeholder="Headline or text"></label>';
		$types = Content::story_types();
		if ( count( $types ) > 1 ) {
			echo '<label class="fna-field"><span>Type</span><select name="ptype"><option value="">All types</option>';
			foreach ( $types as $t ) {
				$o = get_post_type_object( $t );
				printf( '<option value="%s" %s>%s</option>', esc_attr( $t ), selected( $f['type'], $t, false ), esc_html( $o ? $o->labels->name : $t ) );
			}
			echo '</select></label>';
		}
		echo '<label class="fna-field"><span>Category</span>';
		Admin::cat_select( 'cat', $f['cat'] );
		echo '</label>';
		if ( current_user_can( 'edit_others_posts' ) ) {
			echo '<label class="fna-field"><span>Author</span>';
			Admin::user_select( 'author', $f['author'], 'edit_posts', 'Anyone' );
			echo '</label>';
		}
		echo '<label class="fna-field"><span>Assigned to</span>';
		Admin::user_select( 'assignee', $f['assignee'], 'edit_posts', 'Anyone' );
		echo '</label><label class="fna-field"><span>Flag</span><select name="flag"><option value="">Any</option>';
		foreach ( Articles::FLAGS as $fl ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $fl ), selected( $f['flag'], $fl, false ), esc_html( ucwords( str_replace( '_', ' ', $fl ) ) ) );
		}
		echo '</select></label><label class="fna-field"><span>From</span><input type="date" name="from" value="' . esc_attr( $f['from'] ) . '"></label><label class="fna-field"><span>To</span><input type="date" name="to" value="' . esc_attr( $f['to'] ) . '"></label>';
		echo '<label class="fna-field"><span>Sort</span><select name="orderby">';
		foreach ( array( 'date' => 'Date', 'modified' => 'Last edited', 'title' => 'Headline', 'comment_count' => 'Comments' ) as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $f['orderby'], $k, false ), esc_html( $l ) );
		}
		echo '</select></label><label class="fna-field"><span>Order</span><select name="order"><option value="desc">Newest first</option><option value="asc" ' . selected( $f['order'], 'ASC', false ) . '>Oldest first</option></select></label>';
		echo '<div class="fna-inline-btns"><button class="fna-btn">Apply</button><a class="fna-btn fna-btn--ghost" href="' . esc_url( admin_url( 'admin.php?page=editorialos-articles' ) ) . '">Reset</a></div></div></form>';

		// Bulk form + table
		echo '<section class="fna-card">';
		if ( ! $q->posts ) {
			echo '<p class="fna-empty">No stories match. Try clearing a filter.</p></section>';
			return;
		}
		Admin::action_form( 'editorialos_articles_bulk', 'editorialos_articles_bulk', array(), 'data-bulk-form' );
		echo '<div class="fna-bulkbar"><label class="fna-field"><span>Bulk action</span><select name="bulk" data-bulk-action><option value="">Choose…</option>';
		foreach ( Articles::bulk_actions() as $k => $l ) {
			printf( '<option value="%s">%s</option>', esc_attr( $k ), esc_html( $l ) );
		}
		echo '</select></label>';
		// Second inputs, shown by admin.js for the actions that need a value.
		echo '<label class="fna-field" data-bulk-for="cat setcat" hidden><span>Category</span>';
		wp_dropdown_categories( array( 'name' => 'bulk_cat', 'hide_empty' => false, 'hierarchical' => true, 'id' => 'fna-bulk-cat' ) );
		echo '</label><label class="fna-field" data-bulk-for="author assign" hidden><span>Person</span>';
		Admin::user_select( 'bulk_user', 0, 'edit_posts', 'Choose…' );
		echo '</label><label class="fna-field" data-bulk-for="flag_on flag_off" hidden><span>Flag</span><select name="bulk_flag">';
		foreach ( Articles::FLAGS as $fl ) {
			if ( 'breaking' === $fl && ! current_user_can( 'editorialos_publish_breaking' ) ) {
				continue;
			}
			printf( '<option value="%s">%s</option>', esc_attr( $fl ), esc_html( ucwords( str_replace( '_', ' ', $fl ) ) ) );
		}
		echo '</select></label><div class="fna-inline-btns"><button class="fna-btn" data-confirm-if="trash" data-confirm="Move the selected stories to the bin?">Apply to selected</button></div><span class="fna-muted" data-selected-count>0 selected</span></div>';

		echo '<div class="fna-table-wrap"><table class="fna-table fna-articles"><thead><tr><th class="fna-cb"><input type="checkbox" data-check-all aria-label="Select all"></th><th>Headline</th><th>State</th><th>Author</th><th>Categories</th><th>Date</th>' . ( Plugin::on( 'analytics' ) && current_user_can( 'editorialos_view_analytics' ) ? '<th class="fna-right">Views 30d</th>' : '' ) . '</tr></thead><tbody>';
		$social = (bool) \EditorialOS\Newsroom\Social::hooks();
		foreach ( $q->posts as $p ) {
			$state = Workflow::state( $p );
			$flags = array_filter( Articles::FLAGS, static fn( $k ) => Content::meta( $p->ID, $k ) );
			$acts  = array();
			if ( current_user_can( 'edit_post', $p->ID ) ) {
				$acts[] = '<a href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '">Edit</a>';
			}
			if ( 'published' === $state ) {
				$acts[] = '<a href="' . esc_url( get_permalink( $p ) ) . '" target="_blank" rel="noopener">View</a>';
			} elseif ( current_user_can( 'edit_post', $p->ID ) ) {
				$acts[] = '<a href="' . esc_url( get_preview_post_link( $p ) ) . '" target="_blank" rel="noopener">Preview</a>';
			}
			foreach ( Workflow::actions_for( $p ) as $do => $label ) {
				if ( 'reject' !== $do ) {
					$acts[] = '<a href="' . esc_url( Workflow::action_url( $p->ID, $do ) ) . '"' . ( 'archive' === $do ? ' data-confirm="Archive this story? It leaves the site but is kept."' : '' ) . '>' . esc_html( $label ) . '</a>';
				}
			}
			if ( 'published' === $state && $social && ( current_user_can( 'editorialos_manage' ) || current_user_can( 'editorialos_publish_breaking' ) ) ) {
				$acts[] = '<a href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'editorialos_social_resend', 'post' => $p->ID ), admin_url( 'admin-post.php' ) ), 'editorialos_social_resend_' . $p->ID ) ) . '" data-confirm="Send this story to the social webhooks again?">Send to social</a>';
			}
			if ( wp_revisions_enabled( $p ) && current_user_can( 'edit_post', $p->ID ) ) {
				$revs = wp_get_post_revisions( $p->ID, array( 'fields' => 'ids', 'posts_per_page' => 1 ) );
				if ( $revs ) {
					$acts[] = '<a href="' . esc_url( admin_url( 'revision.php?revision=' . (int) reset( $revs ) ) ) . '">Revisions</a>';
				}
			}
			$a = get_userdata( (int) $p->post_author );
			echo '<tr><td class="fna-cb"><input type="checkbox" name="ids[]" value="' . (int) $p->ID . '" aria-label="' . esc_attr( 'Select ' . get_the_title( $p ) ) . '"></td><td><a class="fna-strong" href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '">' . esc_html( get_the_title( $p ) ? get_the_title( $p ) : '(no title)' ) . '</a>';
			foreach ( $flags as $fl ) {
				echo ' <span class="fn-pill fn-pill-' . esc_attr( $fl ) . '">' . esc_html( str_replace( '_', ' ', $fl ) ) . '</span>';
			}
			if ( 'post' !== $p->post_type ) {
				$o = get_post_type_object( $p->post_type );
				echo ' <span class="fn-pill">' . esc_html( $o ? $o->labels->singular_name : $p->post_type ) . '</span>';
			}
			echo '<div class="fna-row-links">' . implode( ' · ', $acts ) . '</div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
			echo '<td>' . Admin::state_badge( $state ) . '</td><td>' . esc_html( $a ? $a->display_name : '' ) . '</td><td>' . esc_html( implode( ', ', wp_list_pluck( get_the_category( $p->ID ), 'name' ) ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td><span title="' . esc_attr( $p->post_date ) . '">' . esc_html( mysql2date( 'j M Y', $p->post_date ) ) . '</span><br><small class="fna-muted">edited ' . esc_html( human_time_diff( Content::modified_ts( $p ) ) ) . ' ago</small></td>';
			if ( Plugin::on( 'analytics' ) && current_user_can( 'editorialos_view_analytics' ) ) {
				echo '<td class="fna-right">' . esc_html( number_format_i18n( Metrics::total( $p->ID, 30 ) ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div></form>';
		Admin::pager( $q->found_posts, 25, $f['paged'], $args );
		echo '</section>';
	}
}
