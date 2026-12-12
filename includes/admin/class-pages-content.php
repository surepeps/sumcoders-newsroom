<?php
/**
 * Categories & Topics: every newsroom taxonomy in one place, with quick add.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Audit;
use EditorialOS\Newsroom\Content;

defined( 'ABSPATH' ) || exit;

final class Pages_Content {

	public static function init() {
		add_action( 'admin_post_editorialos_term_add', array( __CLASS__, 'handle_add' ) );
	}

	private static function taxonomies() {
		$out = array( 'category' => array( 'Categories', 'Category', true ), 'post_tag' => array( 'Tags', 'Tag', false ) );
		foreach ( Content::TAXONOMIES as $tax => $d ) {
			if ( taxonomy_exists( $tax ) ) {
				$out[ $tax ] = array( $d[0], $d[1], $d[2] );
			}
		}
		return $out;
	}

	public static function taxonomies_render() {
		$all = self::taxonomies();
		$tax = isset( $_GET['tax'] ) ? sanitize_key( wp_unslash( $_GET['tax'] ) ) : 'category'; // phpcs:ignore WordPress.Security.NonceVerification
		$tax = isset( $all[ $tax ] ) ? $tax : 'category';
		Admin::head( 'Categories & topics', 'Desks (categories) organise the site; topics, locations, industries, companies, people, events and series connect stories across desks and each get their own page.', '<a class="fna-btn" href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=' . $tax ) ) . '">Full editor for ' . esc_html( strtolower( $all[ $tax ][0] ) ) . '</a>' );
		echo '<nav class="fna-subtabs">';
		foreach ( $all as $k => $d ) {
			$n = wp_count_terms( array( 'taxonomy' => $k, 'hide_empty' => false ) );
			printf( '<a href="%s" class="%s">%s <span class="fna-muted">%s</span></a>', esc_url( admin_url( 'admin.php?page=editorialos-taxonomies&tax=' . $k ) ), $k === $tax ? 'is-active' : '', esc_html( $d[0] ), esc_html( is_wp_error( $n ) ? '' : (string) $n ) );
		}
		echo '</nav><div class="fna-grid"><section class="fna-card fna-span-3"><h2>' . esc_html( $all[ $tax ][0] ) . '</h2>';
		$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'orderby' => 'count', 'order' => 'DESC', 'number' => 200 ) );
		if ( is_wp_error( $terms ) || ! $terms ) {
			echo '<p class="fna-empty">None yet — add the first one on the right.</p>';
		} else {
			echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Name</th>' . ( $all[ $tax ][2] ? '<th>Parent</th>' : '' ) . ( 'editorialos_location' === $tax ? '<th>Type</th>' : '' ) . '<th class="fna-right">Stories</th><th></th></tr></thead><tbody>';
			foreach ( $terms as $t ) {
				$parent = $t->parent ? get_term( $t->parent, $tax ) : null;
				echo '<tr><td><a class="fna-strong" href="' . esc_url( (string) get_edit_term_link( $t, $tax ) ) . '">' . esc_html( $t->name ) . '</a><br><small class="fna-muted">' . esc_html( $t->slug ) . '</small></td>';
				if ( $all[ $tax ][2] ) {
					echo '<td>' . esc_html( $parent && ! is_wp_error( $parent ) ? $parent->name : '—' ) . '</td>';
				}
				if ( 'editorialos_location' === $tax ) {
					echo '<td>' . esc_html( Content::LOCATION_TYPES[ Content::location_type( $t->term_id ) ] ) . '</td>';
				}
				$link = get_term_link( $t );
				echo '<td class="fna-right"><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-articles' . ( 'category' === $tax ? '&cat=' . $t->term_id : '' ) ) ) . '">' . (int) $t->count . '</a></td><td class="fna-right"><a href="' . esc_url( (string) get_edit_term_link( $t, $tax ) ) . '">Edit</a>' . ( is_wp_error( $link ) ? '' : ' · <a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">View</a>' ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section><section class="fna-card"><h2>Add ' . esc_html( strtolower( $all[ $tax ][1] ) ) . '</h2>';
		Admin::action_form( 'editorialos_term_add', 'editorialos_term_add', array( 'taxonomy' => $tax ) );
		echo '<label class="fna-field"><span>Name</span><input type="text" name="name" required maxlength="190"></label>';
		if ( $all[ $tax ][2] ) {
			echo '<label class="fna-field"><span>Parent</span>';
			wp_dropdown_categories( array( 'taxonomy' => $tax, 'name' => 'parent', 'hide_empty' => false, 'hierarchical' => true, 'show_option_none' => 'None (top level)', 'option_none_value' => 0 ) );
			echo '</label>';
		}
		if ( 'editorialos_location' === $tax ) {
			echo '<label class="fna-field"><span>Location type</span><select name="loc_type"><option value="">Automatic</option>';
			foreach ( Content::LOCATION_TYPES as $k => $l ) {
				printf( '<option value="%s">%s</option>', esc_attr( $k ), esc_html( $l ) );
			}
			echo '</select></label>';
		}
		echo '<label class="fna-field"><span>Description (shown on its page)</span><textarea name="description" rows="3"></textarea></label><button class="fna-btn fna-btn--accent">Add</button></form></section></div>';
	}

	public static function handle_add() {
		check_admin_referer( 'editorialos_term_add' );
		$tax  = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		$back = admin_url( 'admin.php?page=editorialos-taxonomies&tax=' . $tax );
		$obj  = get_taxonomy( $tax );
		if ( ! $obj || ! isset( self::taxonomies()[ $tax ] ) || ! current_user_can( $obj->cap->edit_terms ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$r    = wp_insert_term(
			$name,
			$tax,
			array(
				'parent'      => isset( $_POST['parent'] ) && $obj->hierarchical ? max( 0, (int) $_POST['parent'] ) : 0,
				'description' => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '',
			)
		);
		if ( is_wp_error( $r ) ) {
			Admin::toast( 'error', $r->get_error_message() );
		} else {
			$type = isset( $_POST['loc_type'] ) ? sanitize_key( wp_unslash( $_POST['loc_type'] ) ) : '';
			if ( 'editorialos_location' === $tax && isset( Content::LOCATION_TYPES[ $type ] ) ) {
				update_term_meta( $r['term_id'], 'editorialos_loc_type', $type );
			}
			Audit::log( 'term_added', $tax, $name );
			Admin::toast( 'success', sprintf( '“%s” added.', $name ) );
		}
		wp_safe_redirect( $back );
		exit;
	}
}
