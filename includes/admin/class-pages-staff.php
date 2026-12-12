<?php
/**
 * Authors & Staff: directory with stats, new accounts, profiles, suspension and bulk changes.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Content;
use EditorialOS\Newsroom\Staff;
use EditorialOS\Newsroom\Workflow;

defined( 'ABSPATH' ) || exit;

final class Pages_Staff {

	public static function render() {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$uid  = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'new' === $view ) {
			self::create();
		} elseif ( $uid && get_userdata( $uid ) ) {
			self::profile( get_userdata( $uid ) );
		} else {
			self::directory();
		}
	}

	private static function directory() {
		$role   = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$dept   = isset( $_GET['dept'] ) ? sanitize_key( wp_unslash( $_GET['dept'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$roles  = Staff::roles();
		$args   = array(
			'number'   => 30,
			'paged'    => $paged,
			'orderby'  => 'display_name',
			'role__in' => $role ? array( $role ) : array_merge( array_keys( $roles ), array( 'editorialos_suspended' ) ),
		);
		if ( 'editorialos_suspended' === $role ) {
			$args['role__in'] = array( 'editorialos_suspended' );
		}
		if ( $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
		}
		if ( $dept ) {
			$args['meta_query'] = array( array( 'key' => 'editorialos_department', 'value' => $dept ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$q     = new \WP_User_Query( $args );
		$depts = Staff::departments();
		Admin::head( 'Authors & staff', sprintf( '%d people in the newsroom. Suspending someone keeps their account and published stories but stops them logging in.', (int) $q->get_total() ), current_user_can( 'create_users' ) ? '<a class="fna-btn fna-btn--accent" href="' . esc_url( admin_url( 'admin.php?page=editorialos-staff&view=new' ) ) . '">Add staff member</a>' : '' );

		echo '<form method="get" class="fna-card fna-filters"><input type="hidden" name="page" value="editorialos-staff"><div class="fna-inline"><label class="fna-field fna-grow"><span>Search</span><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="Name, username or email"></label><label class="fna-field"><span>Role</span><select name="role"><option value="">All roles</option>';
		foreach ( $roles + array( 'editorialos_suspended' => 'Suspended' ) as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $role, $k, false ), esc_html( $l ) );
		}
		echo '</select></label><label class="fna-field"><span>Department</span><select name="dept"><option value="">All</option>';
		foreach ( $depts as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $dept, $k, false ), esc_html( $l ) );
		}
		echo '</select></label><div class="fna-inline-btns"><button class="fna-btn">Filter</button></div></div></form>';

		echo '<section class="fna-card">';
		if ( ! $q->get_results() ) {
			echo '<p class="fna-empty">Nobody matches.</p></section>';
			return;
		}
		Admin::action_form( 'editorialos_staff_bulk', 'editorialos_staff_bulk' );
		echo '<div class="fna-bulkbar"><label class="fna-field"><span>Bulk action</span><select name="bulk"><option value="">Choose…</option><option value="suspend">Suspend</option><option value="reactivate">Reactivate</option><optgroup label="Change role to">';
		foreach ( Staff::assignable_roles() as $k => $l ) {
			printf( '<option value="role:%s">%s</option>', esc_attr( $k ), esc_html( $l ) );
		}
		echo '</optgroup><optgroup label="Move to department"><option value="dept:">No department</option>';
		foreach ( $depts as $k => $l ) {
			printf( '<option value="dept:%s">%s</option>', esc_attr( $k ), esc_html( $l ) );
		}
		echo '</optgroup></select></label><div class="fna-inline-btns"><button class="fna-btn" data-confirm="Apply this to the selected people?">Apply to selected</button></div><span class="fna-muted" data-selected-count>0 selected</span></div>';
		echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th class="fna-cb"><input type="checkbox" data-check-all aria-label="Select all"></th><th>Person</th><th>Role</th><th>Department</th><th class="fna-right">Published 30d</th><th class="fna-right">Open assignments</th><th class="fna-right">Views 30d</th><th>Last story</th></tr></thead><tbody>';
		foreach ( $q->get_results() as $u ) {
			$st   = Staff::stats( $u->ID, 30 );
			$last = get_posts( array( 'post_type' => Content::story_types(), 'author' => $u->ID, 'posts_per_page' => 1, 'no_found_rows' => true, 'fields' => 'ids' ) );
			$sus  = Staff::is_suspended( $u->ID );
			$rn   = array_map( static fn( $r ) => $roles[ $r ] ?? ( 'editorialos_suspended' === $r ? 'Suspended' : $r ), $u->roles );
			echo '<tr' . ( $sus ? ' class="is-muted"' : '' ) . '><td class="fna-cb"><input type="checkbox" name="ids[]" value="' . (int) $u->ID . '" aria-label="' . esc_attr( 'Select ' . $u->display_name ) . '"' . ( $u->ID === get_current_user_id() ? ' disabled' : '' ) . '></td>';
			echo '<td><a class="fna-person" href="' . esc_url( admin_url( 'admin.php?page=editorialos-staff&user=' . $u->ID ) ) . '">' . get_avatar( $u->ID, 36 ) . '<span><strong>' . esc_html( $u->display_name ) . '</strong><small>' . esc_html( get_user_meta( $u->ID, 'editorialos_job_title', true ) ? get_user_meta( $u->ID, 'editorialos_job_title', true ) : $u->user_email ) . '</small></span></a></td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- get_avatar
			echo '<td>' . ( $sus ? '<span class="fna-badge fna-badge--bad">Suspended</span>' : esc_html( implode( ', ', $rn ) ) ) . '</td><td>' . esc_html( $depts[ get_user_meta( $u->ID, 'editorialos_department', true ) ] ?? '—' ) . '</td>';
			echo '<td class="fna-right">' . (int) $st['published'] . '</td><td class="fna-right">' . (int) $st['open'] . '</td><td class="fna-right">' . esc_html( number_format_i18n( $st['views'] ) ) . '</td><td>' . ( $last ? esc_html( human_time_diff( (int) get_post_time( 'U', true, $last[0] ) ) . ' ago' ) : '—' ) . '</td></tr>';
		}
		echo '</tbody></table></div></form>';
		Admin::pager( $q->get_total(), 30, $paged, array_filter( array( 'page' => 'editorialos-staff', 'role' => $role, 'dept' => $dept, 's' => $search ) ) );
		echo '</section>';
	}

	private static function create() {
		if ( ! current_user_can( 'create_users' ) ) {
			echo '<div class="fna-notice fna-notice--warn">Your role cannot create accounts.</div>';
			return;
		}
		echo '<a class="fna-back" href="' . esc_url( admin_url( 'admin.php?page=editorialos-staff' ) ) . '">← Authors & staff</a>';
		Admin::head( 'Add a staff member', 'They get a newsroom role straight away. Tick “email an invitation” to send them a link to set their own password.' );
		echo '<section class="fna-card fna-narrow">';
		Admin::action_form( 'editorialos_staff_create', 'editorialos_staff_create' );
		echo '<div class="fna-cols"><label class="fna-field"><span>Full name</span><input type="text" name="display_name" required></label><label class="fna-field"><span>Username</span><input type="text" name="login" required autocomplete="off"></label></div>';
		echo '<div class="fna-cols"><label class="fna-field"><span>Email</span><input type="email" name="email" required></label><label class="fna-field"><span>Role</span><select name="role" required>';
		foreach ( Staff::assignable_roles() as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( 'editorialos_reporter', $k, false ), esc_html( $l ) );
		}
		echo '</select></label></div>';
		self::profile_fields( 0 );
		echo '<label class="fna-field"><span>Short bio (shown on their author page)</span><textarea name="bio" rows="3"></textarea></label><label class="fna-check"><input type="checkbox" name="send_invite" value="1" checked> Email an invitation to set a password</label><div class="fna-savebar"><button class="fna-btn fna-btn--accent">Create account</button></div></form></section>';
	}

	private static function profile_fields( $uid ) {
		$depts = Staff::departments();
		$photo = $uid ? (int) get_user_meta( $uid, 'editorialos_photo', true ) : 0;
		echo '<div class="fna-field"><span>Staff photo</span><div class="fna-media" data-media><input type="hidden" name="editorialos_photo" value="' . (int) $photo . '"><span class="fna-media-preview">' . ( $photo ? wp_get_attachment_image( $photo, 'thumbnail' ) : 'Uses Gravatar' ) . '</span><button type="button" class="fna-btn" data-media-pick>Choose…</button><button type="button" class="fna-link" data-media-clear' . ( $photo ? '' : ' hidden' ) . '>Remove</button></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- wp_get_attachment_image
		echo '<div class="fna-cols">';
		foreach ( Staff::FIELDS as $k => $label ) {
			$v = $uid ? (string) get_user_meta( $uid, $k, true ) : '';
			echo '<label class="fna-field"><span>' . esc_html( $label ) . '</span>';
			if ( 'editorialos_department' === $k ) {
				echo '<select name="editorialos_department"><option value="">—</option>';
				foreach ( $depts as $dk => $dn ) {
					printf( '<option value="%s" %s>%s</option>', esc_attr( $dk ), selected( $v, $dk, false ), esc_html( $dn ) );
				}
				echo '</select>';
			} else {
				echo '<input type="' . ( str_starts_with( $k, 'editorialos_social' ) ? 'url' : 'text' ) . '" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
			echo '</label>';
		}
		echo '</div><label class="fna-check"><input type="checkbox" name="editorialos_email_notify" value="1" ' . checked( ! $uid || 'off' !== get_user_meta( $uid, 'editorialos_email_notify', true ), true, false ) . '> Email newsroom notifications (assignments, reviews, deadlines)</label>';
	}

	private static function profile( \WP_User $u ) {
		$roles = Staff::roles();
		$sus   = Staff::is_suspended( $u->ID );
		$st    = Staff::stats( $u->ID, 30 );
		$self  = $u->ID === get_current_user_id();
		echo '<a class="fna-back" href="' . esc_url( admin_url( 'admin.php?page=editorialos-staff' ) ) . '">← Authors & staff</a>';
		$actions = '<a class="fna-btn" href="' . esc_url( get_author_posts_url( $u->ID ) ) . '" target="_blank" rel="noopener">Author page ↗</a>';
		echo '<div class="fna-profile-head">' . get_avatar( $u->ID, 72 ) . '<div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		Admin::head( $u->display_name, esc_html( trim( get_user_meta( $u->ID, 'editorialos_job_title', true ) . ' · ' . implode( ', ', array_map( static fn( $r ) => $roles[ $r ] ?? $r, $u->roles ) ), ' ·' ) ) . ( $sus ? ' <span class="fna-badge fna-badge--bad">Suspended</span>' : '' ), $actions );
		echo '</div></div><div class="fna-stats">';
		Admin::stat( 'Published, 30 days', $st['published'], admin_url( 'admin.php?page=editorialos-articles&state=published&author=' . $u->ID ) );
		Admin::stat( 'Open assignments', $st['open'], admin_url( 'admin.php?page=editorialos-articles&assignee=' . $u->ID ) );
		Admin::stat( 'Views, 30 days', $st['views'] );
		Admin::stat( 'All published', $st['total'], admin_url( 'admin.php?page=editorialos-articles&author=' . $u->ID ) );
		echo '</div><div class="fna-grid"><section class="fna-card fna-span-2"><h2>Profile</h2>';
		Admin::action_form( 'editorialos_staff_update', 'editorialos_staff_update_' . $u->ID, array( 'user' => $u->ID ) );
		echo '<div class="fna-cols"><label class="fna-field"><span>Display name</span><input type="text" name="display_name" value="' . esc_attr( $u->display_name ) . '" required></label><label class="fna-field"><span>Email</span><input type="email" name="email" value="' . esc_attr( $u->user_email ) . '" required></label></div>';
		if ( ! $sus && ! $self && current_user_can( 'promote_user', $u->ID ) ) {
			echo '<label class="fna-field"><span>Role</span><select name="role">';
			foreach ( Staff::assignable_roles() as $k => $l ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( in_array( $k, $u->roles, true ), true, false ), esc_html( $l ) );
			}
			echo '</select></label>';
		}
		self::profile_fields( $u->ID );
		echo '<label class="fna-field"><span>Bio</span><textarea name="bio" rows="4">' . esc_textarea( $u->description ) . '</textarea></label><div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save profile</button><a class="fna-btn fna-btn--ghost" href="' . esc_url( get_edit_user_link( $u->ID ) ) . '">WordPress profile (password, sessions)</a></div></form></section>';

		echo '<section class="fna-card fna-span-2"><h2>Recent stories</h2>';
		$posts = get_posts( array( 'post_type' => Content::story_types(), 'author' => $u->ID, 'post_status' => array( 'publish', 'draft', 'pending', 'future' ), 'posts_per_page' => 10, 'no_found_rows' => true ) );
		if ( ! $posts ) {
			echo '<p class="fna-empty">No stories yet.</p>';
		} else {
			echo '<ul class="fna-feed">';
			foreach ( $posts as $p ) {
				echo '<li><div><a href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '">' . esc_html( get_the_title( $p ) ? get_the_title( $p ) : '(no title)' ) . '</a> ' . Admin::state_badge( Workflow::state( $p ) ) . '<small>' . esc_html( get_the_date( 'j M Y', $p ) ) . '</small></div></li>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</ul>';
		}
		echo '</section>';
		if ( ! $self && ! user_can( $u, 'manage_options' ) ) {
			echo '<section class="fna-card fna-span-2 fna-danger-zone"><h2>' . ( $sus ? 'Reactivate account' : 'Suspend account' ) . '</h2><p class="fna-muted">' . ( $sus ? 'Gives back the roles they had before and lets them log in again.' : 'Logs them out everywhere and blocks logging in. Their stories stay published and keep their byline.' ) . '</p>';
			Admin::action_form( 'editorialos_staff_suspend', 'editorialos_staff_suspend_' . $u->ID, array( 'user' => $u->ID, 'suspend' => $sus ? '' : '1' ), $sus ? '' : 'data-confirm="Suspend ' . esc_attr( $u->display_name ) . '? They are logged out immediately."' );
			echo '<button class="fna-btn ' . ( $sus ? 'fna-btn--accent' : 'fna-btn--danger' ) . '">' . ( $sus ? 'Reactivate' : 'Suspend' ) . '</button></form></section>';
		}
		echo '</div>';
	}
}
