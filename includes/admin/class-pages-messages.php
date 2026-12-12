<?php
/**
 * Inbox: messages sent through the [editorialos_contact] form.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Sitepages;

defined( 'ABSPATH' ) || exit;

final class Pages_Messages {

	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only filters
		$subject = isset( $_GET['subject'] ) ? sanitize_key( wp_unslash( $_GET['subject'] ) ) : '';
		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$subject = isset( Sitepages::SUBJECTS[ $subject ] ) ? $subject : '';
		$contact = Sitepages::page_url( 'contact' );
		Admin::head(
			'Inbox',
			'Messages readers send through the contact form. News tips also notify editors; each message is emailed to the address set under Settings › Pages & contact.',
			$contact ? '<a class="fna-btn" href="' . esc_url( $contact ) . '" target="_blank" rel="noopener">View the contact page</a>' : ''
		);

		$unread = Sitepages::unread_count();
		echo '<nav class="fna-subtabs">';
		$tabs = array( '' => 'All', 'unread' => 'Unread' . ( $unread ? ' (' . $unread . ')' : '' ) );
		foreach ( $tabs as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( add_query_arg( array( 'page' => 'editorialos-messages', 'status' => $k ), admin_url( 'admin.php' ) ) ), ( $k === $status && ! $subject ) ? 'is-active' : '', esc_html( $label ) );
		}
		foreach ( Sitepages::SUBJECTS as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( add_query_arg( array( 'page' => 'editorialos-messages', 'subject' => $k ), admin_url( 'admin.php' ) ) ), $k === $subject ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav>';

		$meta = array();
		if ( $subject ) {
			$meta[] = array( 'key' => '_editorialos_msg_subject', 'value' => $subject );
		}
		if ( 'unread' === $status ) {
			$meta[] = array( 'key' => '_editorialos_msg_read', 'compare' => 'NOT EXISTS' );
		}
		$per = 25;
		$q   = new \WP_Query(
			array(
				'post_type'      => Sitepages::MSG_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => $per,
				'paged'          => $paged,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		echo '<section class="fna-card">';
		if ( ! $q->posts ) {
			echo '<p class="fna-empty">' . ( $contact ? 'No messages here.' : 'No messages yet. Create the Contact page under Setup › Standard pages so readers can write to you.' ) . '</p></section>';
			return;
		}
		echo '<table class="fna-table"><thead><tr><th>From</th><th>About</th><th>Message</th><th>Received</th><th></th></tr></thead><tbody>';
		foreach ( $q->posts as $p ) {
			$name  = (string) get_post_meta( $p->ID, '_editorialos_msg_name', true );
			$email = (string) get_post_meta( $p->ID, '_editorialos_msg_email', true );
			$subj  = (string) get_post_meta( $p->ID, '_editorialos_msg_subject', true );
			$read  = (bool) get_post_meta( $p->ID, '_editorialos_msg_read', true );
			$from  = (string) get_post_meta( $p->ID, '_editorialos_msg_page', true );
			$reply = 'mailto:' . rawurlencode( $email ) . '?subject=' . rawurlencode( 'Re: ' . ( Sitepages::SUBJECTS[ $subj ] ?? 'your message' ) );
			echo '<tr' . ( $read ? '' : ' style="font-weight:600"' ) . '><td>' . esc_html( $name ) . '<div class="fna-row-links">' . esc_html( $email ) . '</div></td>';
			echo '<td><span class="fna-badge fna-badge--' . ( 'tip' === $subj ? 'info' : ( 'corrections' === $subj ? 'bad' : 'off' ) ) . '">' . esc_html( Sitepages::SUBJECTS[ $subj ] ?? 'Message' ) . '</span>' . ( $read ? '' : ' <span class="fna-badge fna-badge--ok">New</span>' ) . '</td>';
			echo '<td style="font-weight:400"><details><summary>' . esc_html( wp_trim_words( $p->post_content, 14, '…' ) ) . '</summary><div style="white-space:pre-wrap;margin-top:8px">' . esc_html( $p->post_content ) . '</div>' . ( $from ? '<p class="fna-muted">Sent from <a href="' . esc_url( $from ) . '" target="_blank" rel="noopener">' . esc_html( preg_replace( '#^https?://#', '', $from ) ) . '</a></p>' : '' ) . '</details></td>';
			echo '<td>' . esc_html( human_time_diff( (int) get_post_time( 'U', true, $p ) ) ) . ' ago</td><td class="fna-row-actions">';
			echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( $reply ) . '">Reply</a>';
			Admin::action_form( 'editorialos_message', 'editorialos_message', array( 'id' => $p->ID, 'op' => $read ? 'unread' : 'read' ), 'style="display:inline"' );
			echo '<button class="fna-btn fna-btn--sm">' . ( $read ? 'Mark unread' : 'Mark read' ) . '</button></form>';
			Admin::action_form( 'editorialos_message', 'editorialos_message', array( 'id' => $p->ID, 'op' => 'delete' ), 'style="display:inline" data-confirm="Delete this message for good?"' );
			echo '<button class="fna-btn fna-btn--sm fna-btn--danger">Delete</button></form></td></tr>';
		}
		echo '</tbody></table>';
		Admin::pager( (int) $q->found_posts, $per, $paged, array_filter( array( 'page' => 'editorialos-messages', 'subject' => $subject, 'status' => $status ) ) );
		echo '</section>';
	}
}
