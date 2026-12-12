<?php
/**
 * Newsroom staff: profiles (department, beats, title, photo, social links), suspension, statistics.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Staff {

	const FIELDS = array(
		'editorialos_job_title'       => 'Job title',
		'editorialos_department'      => 'Department',
		'editorialos_beats'           => 'Beats (comma-separated)',
		'editorialos_social_x'        => 'X (Twitter) URL',
		'editorialos_social_linkedin' => 'LinkedIn URL',
		'editorialos_social_instagram' => 'Instagram URL',
	);

	public static function init() {
		add_filter( 'pre_get_avatar_data', array( __CLASS__, 'avatar' ), 10, 2 );
		add_filter( 'wp_authenticate_user', array( __CLASS__, 'block_suspended' ) );
		add_filter( 'editable_roles', array( __CLASS__, 'editable_roles' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'guard_accounts' ), 10, 4 );
		add_action( 'show_user_profile', array( __CLASS__, 'profile' ), 5 );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile' ), 5 );
		add_action( 'personal_options_update', array( __CLASS__, 'profile_save' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'profile_save' ) );
		add_action( 'admin_post_editorialos_staff_create', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_editorialos_staff_suspend', array( __CLASS__, 'handle_suspend' ) );
		add_action( 'admin_post_editorialos_staff_bulk', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_editorialos_staff_update', array( __CLASS__, 'handle_update' ) );
	}

	/** Departments from Settings › Newsroom: key => name. */
	public static function departments() {
		$out = array();
		foreach ( explode( ',', (string) Settings::get( 'departments', '' ) ) as $pair ) {
			$b = array_map( 'trim', explode( ':', $pair, 2 ) );
			$k = sanitize_key( $b[0] );
			if ( $k ) {
				$out[ $k ] = $b[1] ?? $k;
			}
		}
		return $out;
	}

	/** Roles shown in staff screens (everything that can write, plus Sumcoders Newsroom roles). */
	public static function roles() {
		$out = array();
		foreach ( wp_roles()->roles as $slug => $r ) {
			if ( 'subscriber' === $slug || 'editorialos_suspended' === $slug ) {
				continue;
			}
			if ( ! empty( $r['capabilities']['edit_posts'] ) || str_starts_with( $slug, 'fn_' ) || 'administrator' === $slug ) {
				$out[ $slug ] = translate_user_role( $r['name'] );
			}
		}
		return $out;
	}

	/** Roles the current user may hand out (never more than they have). */
	public static function assignable_roles() {
		$editable = function_exists( 'get_editable_roles' ) ? get_editable_roles() : wp_roles()->roles;
		return self::limit_roles( array_intersect_key( self::roles(), $editable ) );
	}

	/** Capabilities of a set of roles, ignoring the old level_N flags. */
	private static function role_caps( array $roles ) {
		$caps = array();
		foreach ( $roles as $slug ) {
			$role = get_role( $slug );
			if ( $role ) {
				$caps += array_filter( $role->capabilities );
			}
		}
		return array_filter( $caps, static fn( $cap ) => ! str_starts_with( (string) $cap, 'level_' ), ARRAY_FILTER_USE_KEY );
	}

	/** Newsroom staff who are not site administrators are limited to their own level. */
	private static function limited( $user ) {
		return $user && empty( $user->allcaps['manage_options'] ) && ! is_super_admin( $user->ID )
			&& array_filter( (array) $user->roles, static fn( $r ) => str_starts_with( $r, 'editorialos_' ) );
	}

	private static function limit_roles( array $roles, $actor = null ) {
		$actor = $actor ? $actor : wp_get_current_user();
		if ( ! self::limited( $actor ) ) {
			return $roles;
		}
		return array_filter( $roles, static fn( $slug ) => ! array_diff_key( self::role_caps( array( $slug ) ), $actor->allcaps ), ARRAY_FILTER_USE_KEY );
	}

	/** True when the account can do something the person acting on it cannot. */
	public static function outranks( $target_id, $actor_id = 0 ) {
		$actor  = get_userdata( $actor_id ? $actor_id : get_current_user_id() );
		$target = get_userdata( $target_id );
		if ( ! $actor || ! $target || (int) $actor->ID === (int) $target->ID || ! self::limited( $actor ) ) {
			return false;
		}
		if ( is_super_admin( $target->ID ) ) {
			return true;
		}
		// A suspended account is judged by the roles it will get back.
		$roles = array_merge( (array) $target->roles, array_filter( (array) get_user_meta( $target->ID, 'editorialos_prev_roles', true ) ) );
		$own   = array_filter( (array) $target->caps );
		$own   = array_diff_key( $own, wp_roles()->roles );
		return (bool) array_diff_key( self::role_caps( $roles ) + $own, $actor->allcaps );
	}

	/** Also applies on the core Users screens, not only on Authors & Staff. */
	public static function editable_roles( $roles ) {
		return self::limit_roles( $roles );
	}

	public static function guard_accounts( $caps, $cap, $user_id, $args ) {
		if ( in_array( $cap, array( 'edit_user', 'delete_user', 'remove_user', 'promote_user' ), true ) && ! empty( $args[0] ) && self::outranks( (int) $args[0], (int) $user_id ) ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	}

	public static function is_suspended( $user_id ) {
		return (bool) get_user_meta( $user_id, 'editorialos_suspended', true );
	}

	public static function avatar( $args, $id_or_email ) {
		$uid = 0;
		if ( is_numeric( $id_or_email ) ) {
			$uid = (int) $id_or_email;
		} elseif ( $id_or_email instanceof \WP_User ) {
			$uid = $id_or_email->ID;
		} elseif ( $id_or_email instanceof \WP_Post ) {
			$uid = (int) $id_or_email->post_author;
		} elseif ( $id_or_email instanceof \WP_Comment ) {
			$uid = (int) $id_or_email->user_id;
		}
		$photo = $uid ? (int) get_user_meta( $uid, 'editorialos_photo', true ) : 0;
		if ( $photo ) {
			$url = wp_get_attachment_image_url( $photo, $args['size'] > 150 ? 'medium' : 'thumbnail' );
			if ( $url ) {
				$args['url']          = $url;
				$args['found_avatar'] = true;
			}
		}
		return $args;
	}

	public static function block_suspended( $user ) {
		if ( $user instanceof \WP_User && get_user_meta( $user->ID, 'editorialos_demo', true ) ) {
			return new \WP_Error( 'editorialos_demo_user', __( 'This is a demo profile from the Sumcoders Newsroom Demo Manager and cannot log in.', 'sumcoders-newsroom' ) );
		}
		if ( $user instanceof \WP_User && self::is_suspended( $user->ID ) ) {
			return new \WP_Error( 'editorialos_suspended', __( 'This account is suspended. Contact the newsroom administrator.', 'sumcoders-newsroom' ) );
		}
		return $user;
	}

	public static function profile( $user ) {
		if ( ! user_can( $user, 'edit_posts' ) && ! self::is_suspended( $user->ID ) ) {
			return;
		}
		wp_nonce_field( 'editorialos_staff_profile_' . $user->ID, 'editorialos_staff_nonce' );
		$depts = self::departments();
		$photo = (int) get_user_meta( $user->ID, 'editorialos_photo', true );
		wp_enqueue_media();
		?>
		<h2>Newsroom profile</h2>
		<table class="form-table" role="presentation">
			<tr><th>Staff photo</th><td><div class="fn-media" data-media><input type="hidden" name="editorialos_photo" value="<?php echo (int) $photo; ?>"><span class="fn-media-preview"><?php echo $photo ? wp_get_attachment_image( $photo, 'thumbnail' ) : 'Uses Gravatar'; ?></span> <button type="button" class="button" data-media-pick>Choose…</button> <button type="button" class="button-link" data-media-clear <?php echo $photo ? '' : 'hidden'; ?>>Remove</button></div></td></tr>
			<?php foreach ( self::FIELDS as $k => $label ) : ?>
				<tr><th><label for="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></label></th><td>
				<?php if ( 'editorialos_department' === $k ) : ?>
					<select id="<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( $k ); ?>"><option value="">—</option>
						<?php foreach ( $depts as $dk => $dn ) : ?>
							<option value="<?php echo esc_attr( $dk ); ?>" <?php selected( get_user_meta( $user->ID, $k, true ), $dk ); ?>><?php echo esc_html( $dn ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php else : ?>
					<input type="<?php echo str_starts_with( $k, 'editorialos_social' ) ? 'url' : 'text'; ?>" class="regular-text" id="<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( (string) get_user_meta( $user->ID, $k, true ) ); ?>">
				<?php endif; ?>
				</td></tr>
			<?php endforeach; ?>
			<tr><th>Email notifications</th><td><label><input type="checkbox" name="editorialos_email_notify" value="1" <?php checked( 'off' !== get_user_meta( $user->ID, 'editorialos_email_notify', true ) ); ?>> Email me newsroom notifications (assignments, reviews, deadlines)</label></td></tr>
		</table>
		<?php \EditorialOS\Newsroom\Assets::script( 'staff-photo' ); ?>
		<?php
	}

	public static function profile_save( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) || ! isset( $_POST['editorialos_staff_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['editorialos_staff_nonce'] ) ), 'editorialos_staff_profile_' . $user_id ) ) {
			return;
		}
		self::save_fields( $user_id, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitised per field
	}

	public static function save_fields( $user_id, array $in ) {
		foreach ( self::FIELDS as $k => $label ) {
			if ( ! array_key_exists( $k, $in ) ) {
				continue;
			}
			$v = str_starts_with( $k, 'editorialos_social' ) ? esc_url_raw( (string) $in[ $k ] ) : mb_substr( sanitize_text_field( (string) $in[ $k ] ), 0, 200 );
			if ( 'editorialos_department' === $k && $v && ! isset( self::departments()[ $v ] ) ) {
				$v = '';
			}
			'' === $v ? delete_user_meta( $user_id, $k ) : update_user_meta( $user_id, $k, $v );
		}
		if ( array_key_exists( 'editorialos_photo', $in ) ) {
			$p = absint( $in['editorialos_photo'] );
			$p && wp_attachment_is_image( $p ) ? update_user_meta( $user_id, 'editorialos_photo', $p ) : delete_user_meta( $user_id, 'editorialos_photo' );
		}
		if ( array_key_exists( 'editorialos_staff_nonce', $in ) || array_key_exists( 'editorialos_email_notify_sent', $in ) ) {
			empty( $in['editorialos_email_notify'] ) ? update_user_meta( $user_id, 'editorialos_email_notify', 'off' ) : delete_user_meta( $user_id, 'editorialos_email_notify' );
		}
	}

	/** Publishing statistics for one person over N days. */
	public static function stats( $user_id, $days = 30 ) {
		global $wpdb;
		$types = Content::story_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$from  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$pub   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author = %d AND post_status = 'publish' AND post_type IN ($in) AND post_date_gmt >= %s", array_merge( array( $user_id ), $types, array( $from ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the values array is built to match the placeholders
		$open  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_editorialos_assignee' AND m.meta_value = %s AND p.post_status IN ('draft','pending')", (string) $user_id ) );
		$views = 0;
		if ( Plugin::on( 'analytics' ) ) {
			$t     = Install::table( 'metrics' );
			$views = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(m.views),0) FROM $t m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_author = %d AND m.day >= %s", $user_id, gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		}
		return array( 'published' => $pub, 'open' => $open, 'views' => $views, 'total' => (int) count_user_posts( $user_id, $types, true ) );
	}

	private static function back( $type, $msg, $url = '' ) {
		Admin\Admin::toast( $type, $msg );
		wp_safe_redirect( $url ? $url : admin_url( 'admin.php?page=editorialos-staff' ) );
		exit;
	}

	public static function handle_create() {
		check_admin_referer( 'editorialos_staff_create' );
		if ( ! current_user_can( 'editorialos_manage_staff' ) || ! current_user_can( 'create_users' ) ) {
			wp_die( esc_html__( 'You cannot create staff accounts.', 'sumcoders-newsroom' ), 403 );
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$login = isset( $_POST['login'] ) ? sanitize_user( wp_unslash( $_POST['login'] ), true ) : '';
		$name  = isset( $_POST['display_name'] ) ? sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) : '';
		$role  = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : '';
		if ( ! is_email( $email ) || '' === $login || '' === $name ) {
			self::back( 'error', 'Name, username and a valid email are required.', admin_url( 'admin.php?page=editorialos-staff&view=new' ) );
		}
		if ( ! isset( self::assignable_roles()[ $role ] ) ) {
			self::back( 'error', 'You cannot give that role.', admin_url( 'admin.php?page=editorialos-staff&view=new' ) );
		}
		$parts = explode( ' ', $name, 2 );
		$uid   = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 24 ),
				'display_name' => $name,
				'first_name'   => $parts[0],
				'last_name'    => $parts[1] ?? '',
				'role'         => $role,
				'description'  => isset( $_POST['bio'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bio'] ) ) : '',
			)
		);
		if ( is_wp_error( $uid ) ) {
			self::back( 'error', $uid->get_error_message(), admin_url( 'admin.php?page=editorialos-staff&view=new' ) );
		}
		self::save_fields( $uid, wp_unslash( $_POST ) + array( 'editorialos_email_notify_sent' => 1, 'editorialos_email_notify' => 1 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! empty( $_POST['send_invite'] ) ) {
			wp_new_user_notification( $uid, null, 'user' );
		}
		Audit::log( 'staff_created', 'user ' . $uid, $login . ' as ' . $role );
		self::back( 'success', sprintf( '%s was added%s.', $name, ! empty( $_POST['send_invite'] ) ? ' and emailed a link to set a password' : '' ), admin_url( 'admin.php?page=editorialos-staff&user=' . $uid ) );
	}

	/** Edit a staff profile from Authors & Staff. */
	public static function handle_update() {
		$uid = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		check_admin_referer( 'editorialos_staff_update_' . $uid );
		$back = admin_url( 'admin.php?page=editorialos-staff&user=' . $uid );
		if ( ! current_user_can( 'editorialos_manage_staff' ) || ! current_user_can( 'edit_user', $uid ) ) {
			wp_die( esc_html__( 'You cannot edit this account.', 'sumcoders-newsroom' ), 403 );
		}
		$u    = get_userdata( $uid );
		$data = array( 'ID' => $uid );
		if ( isset( $_POST['display_name'] ) && '' !== trim( sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) ) ) {
			$data['display_name'] = sanitize_text_field( wp_unslash( $_POST['display_name'] ) );
		}
		if ( isset( $_POST['email'] ) ) {
			$email = sanitize_email( wp_unslash( $_POST['email'] ) );
			if ( ! is_email( $email ) ) {
				self::back( 'error', 'That email address is not valid.', $back );
			}
			$other = email_exists( $email );
			if ( $other && (int) $other !== $uid ) {
				self::back( 'error', 'Another account already uses that email address.', $back );
			}
			$data['user_email'] = $email;
		}
		if ( isset( $_POST['bio'] ) ) {
			$data['description'] = sanitize_textarea_field( wp_unslash( $_POST['bio'] ) );
		}
		$r = wp_update_user( $data );
		if ( is_wp_error( $r ) ) {
			self::back( 'error', $r->get_error_message(), $back );
		}
		$role = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : '';
		if ( $role && $u && ! in_array( $role, $u->roles, true ) && ! self::is_suspended( $uid ) && $uid !== get_current_user_id() && current_user_can( 'promote_user', $uid ) && isset( self::assignable_roles()[ $role ] ) ) {
			$u->set_role( $role );
		}
		self::save_fields( $uid, wp_unslash( $_POST ) + array( 'editorialos_email_notify_sent' => 1 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitised per field
		Audit::log( 'staff_updated', 'user ' . $uid, $u ? $u->user_login : '' );
		self::back( 'success', 'Profile saved.', $back );
	}

	/** Suspend keeps the account and its stories; the person cannot log in and loses all capabilities. */
	public static function suspend( $user_id, $on ) {
		$u = get_userdata( $user_id );
		if ( ! $u || $user_id === get_current_user_id() || user_can( $u, 'manage_options' ) || self::outranks( $user_id ) || ( ! current_user_can( 'promote_user', $user_id ) && ! current_user_can( 'editorialos_manage_staff' ) ) ) {
			return new \WP_Error( 'editorialos_staff', 'You cannot suspend this account.' );
		}
		if ( $on && ! self::is_suspended( $user_id ) ) {
			update_user_meta( $user_id, 'editorialos_prev_roles', $u->roles );
			update_user_meta( $user_id, 'editorialos_suspended', time() );
			$u->set_role( 'editorialos_suspended' );
			\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
			Audit::log( 'staff_suspended', 'user ' . $user_id, $u->user_login );
		} elseif ( ! $on && self::is_suspended( $user_id ) ) {
			$prev = (array) get_user_meta( $user_id, 'editorialos_prev_roles', true );
			$u->set_role( '' );
			foreach ( $prev ? $prev : array( 'contributor' ) as $r ) {
				if ( get_role( $r ) ) {
					$u->add_role( $r );
				}
			}
			delete_user_meta( $user_id, 'editorialos_suspended' );
			delete_user_meta( $user_id, 'editorialos_prev_roles' );
			Audit::log( 'staff_reactivated', 'user ' . $user_id, $u->user_login );
		}
		return true;
	}

	public static function handle_suspend() {
		$uid = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		check_admin_referer( 'editorialos_staff_suspend_' . $uid );
		if ( ! current_user_can( 'editorialos_manage_staff' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$on = ! empty( $_POST['suspend'] );
		$r  = self::suspend( $uid, $on );
		self::back( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? $r->get_error_message() : ( $on ? 'Account suspended. Their stories stay published.' : 'Account reactivated.' ), wp_get_referer() );
	}

	/** Bulk: change role, department or suspend. */
	public static function handle_bulk() {
		check_admin_referer( 'editorialos_staff_bulk' );
		if ( ! current_user_can( 'editorialos_manage_staff' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$ids  = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', (array) $_POST['ids'] ) ) : array();
		$do   = isset( $_POST['bulk'] ) ? sanitize_text_field( wp_unslash( $_POST['bulk'] ) ) : '';
		$done = 0;
		foreach ( $ids as $uid ) {
			if ( $uid === get_current_user_id() || user_can( $uid, 'manage_options' ) || self::outranks( $uid ) ) {
				continue;
			}
			if ( 'suspend' === $do || 'reactivate' === $do ) {
				$done += true === self::suspend( $uid, 'suspend' === $do ) ? 1 : 0;
			} elseif ( str_starts_with( $do, 'role:' ) && current_user_can( 'promote_user', $uid ) ) {
				$role = substr( $do, 5 );
				if ( isset( self::assignable_roles()[ $role ] ) && ! self::is_suspended( $uid ) ) {
					( new \WP_User( $uid ) )->set_role( $role );
					++$done;
				}
			} elseif ( str_starts_with( $do, 'dept:' ) ) {
				$dept = sanitize_key( substr( $do, 5 ) );
				if ( '' === $dept || isset( self::departments()[ $dept ] ) ) {
					'' === $dept ? delete_user_meta( $uid, 'editorialos_department' ) : update_user_meta( $uid, 'editorialos_department', $dept );
					++$done;
				}
			}
		}
		Audit::log( 'staff_bulk', $do, implode( ',', $ids ) );
		self::back( 'success', sprintf( 'Updated %d account(s).', $done ), wp_get_referer() );
	}
}
