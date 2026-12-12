<?php
/**
 * Contributor submissions: new, taken on, declined.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Pages_Submissions {

	const VIEWS = array(
		'new'      => 'New',
		'accepted' => 'Taken on',
		'declined' => 'Declined',
	);

	public static function render() {
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'new'; // phpcs:ignore WordPress.Security.NonceVerification
		$view  = isset( self::VIEWS[ $view ] ) ? $view : 'new';
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$page  = self::find_form_page();
		Admin::head(
			'Contributor submissions',
			'Stories sent by readers and outside writers through the contributor form. Take one on to edit it in the story editor, or decline it.' . ( $page ? ' The form is on <a href="' . esc_url( (string) get_permalink( $page ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $page ) ) . '</a>.' : ' Add the shortcode <code>[editorialos_contribute]</code> to a page to publish the form.' ),
			'<a class="fna-btn" href="' . esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=contribute' ) ) . '">Form settings</a>'
		);
		$base = array(
			'post_type'      => 'post',
			'posts_per_page' => 25,
			'paged'          => $paged,
			'meta_query'     => array( array( 'key' => '_editorialos_contribution', 'value' => '1' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		$counts = array();
		foreach ( array_keys( self::VIEWS ) as $k ) {
			$counts[ $k ] = ( new \WP_Query( self::args( $base, $k ) + array( 'fields' => 'ids', 'posts_per_page' => 1 ) ) )->found_posts;
		}
		echo '<nav class="fna-subtabs">';
		foreach ( self::VIEWS as $k => $label ) {
			printf( '<a href="%s" class="%s">%s <em class="fna-count">%d</em></a>', esc_url( admin_url( 'admin.php?page=editorialos-submissions&view=' . $k ) ), $k === $view ? 'is-active' : '', esc_html( $label ), (int) $counts[ $k ] );
		}
		echo '</nav><section class="fna-card">';
		$q = new \WP_Query( self::args( $base, $view ) );
		if ( ! $q->posts ) {
			echo '<p class="fna-empty">' . esc_html( 'new' === $view ? 'No new submissions.' : 'Nothing here.' ) . '</p></section>';
			return;
		}
		echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th></th><th>Story</th><th>Contributor</th><th>Section</th><th>Sent</th><th></th></tr></thead><tbody>';
		foreach ( $q->posts as $p ) {
			$name  = (string) get_post_meta( $p->ID, '_editorialos_contributor_name', true );
			$email = (string) get_post_meta( $p->ID, '_editorialos_contributor_email', true );
			$phone = (string) get_post_meta( $p->ID, '_editorialos_contributor_phone', true );
			$cats  = wp_list_pluck( get_the_category( $p->ID ), 'name' );
			$words = str_word_count( wp_strip_all_tags( $p->post_content ) );
			echo '<tr><td style="width:72px">' . ( has_post_thumbnail( $p ) ? get_the_post_thumbnail( $p, 'thumbnail', array( 'style' => 'width:64px;height:64px;object-fit:cover;border-radius:6px' ) ) : '' ) . '</td>';
			echo '<td style="max-width:420px"><strong>' . esc_html( $p->post_title ) . '</strong><div class="fna-row-links">' . esc_html( number_format_i18n( $words ) ) . ' words · ' . esc_html( wp_trim_words( wp_strip_all_tags( $p->post_content ), 28, '…' ) ) . '</div></td>';
			echo '<td>' . esc_html( $name ) . '<div class="fna-row-links"><a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>' . ( $phone ? ' · ' . esc_html( $phone ) : '' ) . '</div></td>';
			echo '<td>' . esc_html( $cats ? implode( ', ', $cats ) : '—' ) . '</td><td>' . esc_html( human_time_diff( get_post_time( 'U', true, $p ) ) ) . ' ago</td><td class="fna-row-actions">';
			if ( 'declined' === $view ) {
				echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( wp_nonce_url( admin_url( 'post.php?post=' . $p->ID . '&action=untrash' ), 'untrash-post_' . $p->ID ) ) . '">Restore</a>';
			} else {
				if ( 'new' === $view ) {
					Admin::action_form( 'editorialos_contrib_accept', 'editorialos_contrib_accept_' . $p->ID, array( 'post_id' => $p->ID ), 'style="display:inline"' );
					echo '<button class="fna-btn fna-btn--sm fna-btn--accent">Take on &amp; edit</button></form>';
				} else {
					echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( admin_url( 'admin.php?page=editorialos-compose&post=' . $p->ID ) ) . '">Open</a>';
				}
				echo '<details style="display:inline-block;margin-left:4px"><summary class="fna-btn fna-btn--sm fna-btn--danger">Decline</summary><div style="margin-top:8px;min-width:260px">';
				Admin::action_form( 'editorialos_contrib_reject', 'editorialos_contrib_reject_' . $p->ID, array( 'post_id' => $p->ID ) );
				echo '<label class="fna-field"><span>Message to the contributor (optional)</span><textarea name="reason" rows="3"></textarea></label><label class="fna-check"><input type="checkbox" name="notify" value="1" checked> Email the contributor</label><p><button class="fna-btn fna-btn--sm fna-btn--danger">Decline submission</button></p></form></div></details>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		Admin::pager( (int) $q->found_posts, 25, $paged, array( 'page' => 'editorialos-submissions', 'view' => $view ) );
		echo '</section>';
	}

	private static function args( array $base, $view ) {
		if ( 'declined' === $view ) {
			$base['post_status'] = 'trash';
			return $base;
		}
		$base['post_status'] = array( 'pending', 'draft', 'future', 'publish' );
		if ( 'accepted' === $view ) {
			$base['meta_query'][] = array( 'key' => '_editorialos_contrib_state', 'value' => 'accepted' );
		} else {
			$base['post_status']  = array( 'pending' );
			$base['meta_query'][] = array( 'key' => '_editorialos_contrib_state', 'compare' => 'NOT EXISTS' );
		}
		return $base;
	}

	/** A published page that holds the form, if any (cached a day). */
	private static function find_form_page() {
		$id = get_transient( 'editorialos_contrib_page' );
		if ( false === $id ) {
			global $wpdb;
			$id = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE '%[editorialos_contribute%' LIMIT 1" );
			set_transient( 'editorialos_contrib_page', $id, DAY_IN_SECONDS );
		}
		return (int) $id;
	}
}
