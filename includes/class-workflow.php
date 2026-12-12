<?php
/**
 * Editorial workflow.
 *
 * States: Draft, Pending review, In editorial review, Approved, Scheduled, Published, Rejected, Archived.
 * Draft/Pending/Scheduled/Published are WordPress statuses; Archived is the editorialos_archived status;
 * In review/Approved/Rejected are a stage kept in story meta on top of draft/pending, so the block
 * editor's own status controls keep working.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Workflow {

	const STATES = array(
		'draft'     => 'Draft',
		'pending'   => 'Pending review',
		'review'    => 'In editorial review',
		'approved'  => 'Approved',
		'scheduled' => 'Scheduled',
		'published' => 'Published',
		'rejected'  => 'Rejected',
		'archived'  => 'Archived',
	);

	/** Board columns on the Newsroom page (states that are still work in progress). */
	const BOARD = array( 'draft', 'pending', 'review', 'approved', 'rejected', 'scheduled' );

	const ARCHIVED = 'editorialos_archived';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'statuses' ), 6 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'boxes' ) );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'gate_publish' ), 20, 2 );
		add_action( 'admin_post_editorialos_wf', array( __CLASS__, 'handle' ) );
		add_action( 'editorialos_hourly', array( __CLASS__, 'hourly' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'post_states' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		foreach ( Content::story_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'column' ), 10, 2 );
		}
	}

	public static function statuses() {
		register_post_status(
			self::ARCHIVED,
			array(
				'label'                     => 'Archived',
				'public'                    => false,
				'internal'                  => false,
				'protected'                 => true,
				'exclude_from_search'       => true,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => true,
				/* translators: %s: count */
				'label_count'               => _n_noop( 'Archived <span class="count">(%s)</span>', 'Archived <span class="count">(%s)</span>', 'sumcoders-newsroom' ),
			)
		);
	}

	/** The workflow state of a story. */
	public static function state( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return 'draft';
		}
		switch ( $post->post_status ) {
			case 'publish':
				return 'published';
			case 'future':
				return 'scheduled';
			case self::ARCHIVED:
				return 'archived';
		}
		$stage = (string) get_post_meta( $post->ID, '_editorialos_stage', true );
		if ( in_array( $stage, array( 'review', 'approved', 'rejected' ), true ) ) {
			return $stage;
		}
		return 'pending' === $post->post_status ? 'pending' : 'draft';
	}

	public static function log( $post_id, $action, $note = '' ) {
		global $wpdb;
		$wpdb->insert(
			Install::table( 'activity' ),
			array(
				'post_id'    => (int) $post_id,
				'user_id'    => get_current_user_id(),
				'action'     => substr( sanitize_key( $action ), 0, 40 ),
				'note'       => mb_substr( sanitize_textarea_field( $note ), 0, 500 ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/** Activity for a story; $notes_only gives internal notes. */
	public static function history( $post_id, $limit = 20, $notes_only = false ) {
		global $wpdb;
		$t = Install::table( 'activity' );
		$w = $notes_only ? "AND action = 'note'" : '';
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, action, note, created_at FROM $t WHERE post_id = %d $w ORDER BY id DESC LIMIT %d", $post_id, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Which actions the current user may take on a story right now. action => label */
	public static function actions_for( $post ) {
		$post = get_post( $post );
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return array();
		}
		$s   = self::state( $post );
		$out = array();
		if ( in_array( $s, array( 'draft', 'rejected' ), true ) ) {
			$out['submit'] = 'Submit for review';
		}
		if ( 'pending' === $s && current_user_can( 'editorialos_review' ) ) {
			$out['review'] = 'Start review';
		}
		if ( in_array( $s, array( 'pending', 'review' ), true ) && current_user_can( 'editorialos_approve' ) ) {
			$out['approve'] = 'Approve';
			$out['reject']  = 'Reject';
		}
		if ( 'approved' === $s && current_user_can( 'publish_post', $post->ID ) ) {
			$out['publish'] = 'Publish now';
		}
		if ( in_array( $s, array( 'published', 'scheduled' ), true ) && current_user_can( 'edit_others_posts' ) ) {
			$out['archive'] = 'Archive';
		}
		if ( 'archived' === $s && current_user_can( 'edit_others_posts' ) ) {
			$out['restore'] = 'Restore';
		}
		if ( current_user_can( 'edit_posts' ) ) {
			$out['duplicate'] = 'Duplicate';
		}
		return $out;
	}

	/**
	 * Run a workflow action.
	 *
	 * @return true|\WP_Error|int  int = new post ID for duplicate
	 */
	public static function run( $post_id, $action, $note = '' ) {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, Content::story_types(), true ) ) {
			return new \WP_Error( 'editorialos_wf', 'Story not found.' );
		}
		if ( ! isset( self::actions_for( $post )[ $action ] ) ) {
			return new \WP_Error( 'editorialos_wf', 'That action is not available for this story or your role.' );
		}
		$title  = get_the_title( $post ) ? get_the_title( $post ) : '(no title)';
		$edit   = (string) get_edit_post_link( $post->ID, 'raw' );
		$people = array( (int) $post->post_author, (int) Content::meta( $post->ID, 'assignee' ) );
		switch ( $action ) {
			case 'submit':
				delete_post_meta( $post->ID, '_editorialos_stage' );
				wp_update_post( array( 'ID' => $post->ID, 'post_status' => 'pending' ) );
				self::log( $post->ID, 'submitted', $note );
				$to = array_merge( Notify::users_with( 'editorialos_approve' ), array( (int) Content::meta( $post->ID, 'reviewer' ) ) );
				Notify::send( $to, 'review_requested', sprintf( 'Ready for review: %s', $title ), $edit, $post->ID );
				break;
			case 'review':
				update_post_meta( $post->ID, '_editorialos_stage', 'review' );
				if ( ! Content::meta( $post->ID, 'reviewer' ) ) {
					update_post_meta( $post->ID, '_editorialos_reviewer', (string) get_current_user_id() );
				}
				self::log( $post->ID, 'review_started', $note );
				Notify::send( $people, 'in_review', sprintf( '%s is reviewing “%s”', wp_get_current_user()->display_name, $title ), $edit, $post->ID );
				break;
			case 'approve':
				update_post_meta( $post->ID, '_editorialos_stage', 'approved' );
				if ( 'draft' === $post->post_status ) {
					wp_update_post( array( 'ID' => $post->ID, 'post_status' => 'pending' ) );
				}
				self::log( $post->ID, 'approved', $note );
				Notify::send( $people, 'approved', sprintf( 'Approved: %s', $title ), $edit, $post->ID );
				break;
			case 'reject':
				if ( '' === trim( $note ) ) {
					return new \WP_Error( 'editorialos_wf', 'Say why the story is rejected, so the writer knows what to fix.' );
				}
				update_post_meta( $post->ID, '_editorialos_stage', 'rejected' );
				wp_update_post( array( 'ID' => $post->ID, 'post_status' => 'draft' ) );
				self::log( $post->ID, 'rejected', $note );
				Notify::send( $people, 'rejected', sprintf( 'Sent back: %s — %s', $title, $note ), $edit, $post->ID );
				break;
			case 'publish':
				wp_publish_post( $post->ID );
				break;
			case 'archive':
				wp_update_post( array( 'ID' => $post->ID, 'post_status' => self::ARCHIVED ) );
				self::log( $post->ID, 'archived', $note );
				break;
			case 'restore':
				wp_update_post( array( 'ID' => $post->ID, 'post_status' => 'publish' ) );
				self::log( $post->ID, 'restored', $note );
				break;
			case 'duplicate':
				return self::duplicate( $post );
		}
		clean_post_cache( $post->ID );
		return true;
	}

	/** Copy a story (content, terms, story meta, featured image) as a new draft. */
	public static function duplicate( $post ) {
		$new = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $post->post_type,
					'post_title'   => $post->post_title . ' (copy)',
					'post_content' => $post->post_content,
					'post_excerpt' => $post->post_excerpt,
					'post_status'  => 'draft',
					'post_author'  => get_current_user_id(),
				)
			),
			true
		);
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			$ids = wp_get_object_terms( $post->ID, $tax, array( 'fields' => 'ids' ) );
			if ( $ids && ! is_wp_error( $ids ) ) {
				wp_set_object_terms( $new, $ids, $tax );
			}
		}
		$skip = array( 'live', 'live_closed', 'breaking', 'stage', 'expires', 'deadline', 'breaking_until' );
		foreach ( array_keys( Content::META ) as $k ) {
			if ( ! in_array( $k, $skip, true ) ) {
				$v = get_post_meta( $post->ID, '_editorialos_' . $k, true );
				if ( '' !== $v ) {
					update_post_meta( $new, '_editorialos_' . $k, $v );
				}
			}
		}
		$thumb = get_post_thumbnail_id( $post );
		if ( $thumb ) {
			set_post_thumbnail( $new, $thumb );
		}
		self::log( $new, 'duplicated', 'from #' . $post->ID );
		return (int) $new;
	}

	/** admin-post.php?action=editorialos_wf&do=…&post=…&_wpnonce=… (links and forms). */
	public static function handle() {
		$post_id = isset( $_REQUEST['post'] ) ? absint( $_REQUEST['post'] ) : 0;
		$do      = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		check_admin_referer( 'editorialos_wf_' . $post_id );
		$note = isset( $_REQUEST['note'] ) ? sanitize_textarea_field( wp_unslash( $_REQUEST['note'] ) ) : '';
		$r    = self::run( $post_id, $do, $note );
		$back = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-articles' );
		if ( is_int( $r ) ) {
			wp_safe_redirect( get_edit_post_link( $r, 'raw' ) );
			exit;
		}
		Admin\Admin::toast( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? $r->get_error_message() : ucfirst( self::actions_label( $do ) ) . ' — done.' );
		wp_safe_redirect( $back );
		exit;
	}

	private static function actions_label( $do ) {
		$l = array( 'submit' => 'submitted for review', 'review' => 'review started', 'approve' => 'approved', 'reject' => 'rejected', 'publish' => 'published', 'archive' => 'archived', 'restore' => 'restored' );
		return $l[ $do ] ?? $do;
	}

	public static function action_url( $post_id, $do ) {
		return wp_nonce_url( add_query_arg( array( 'action' => 'editorialos_wf', 'do' => $do, 'post' => (int) $post_id ), admin_url( 'admin-post.php' ) ), 'editorialos_wf_' . (int) $post_id );
	}

	/** Without approval rights, a story can only be published once it is approved (when the setting is on). */
	public static function gate_publish( $data, $arr ) {
		if ( ! in_array( $data['post_type'], Content::story_types(), true ) || ! in_array( $data['post_status'], array( 'publish', 'future' ), true ) ) {
			return $data;
		}
		if ( ! Settings::get( 'require_approval', false ) || current_user_can( 'editorialos_approve' ) || ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return $data;
		}
		$id = (int) ( $arr['ID'] ?? 0 );
		if ( $id && 'publish' === get_post_status( $id ) ) {
			return $data; // already live: editing a published story
		}
		if ( ! $id || 'approved' !== get_post_meta( $id, '_editorialos_stage', true ) ) {
			$data['post_status'] = 'pending';
		}
		return $data;
	}

	public static function on_status( $new, $old, $post ) {
		if ( $new === $old || ! in_array( $post->post_type, Content::story_types(), true ) ) {
			return;
		}
		if ( 'publish' === $new ) {
			self::log( $post->ID, 'published' );
			delete_post_meta( $post->ID, '_editorialos_stage' );
			Notify::send( array( (int) $post->post_author, (int) Content::meta( $post->ID, 'assignee' ) ), 'published', sprintf( 'Published: %s', get_the_title( $post ) ), get_permalink( $post ), $post->ID );
		} elseif ( 'future' === $new ) {
			self::log( $post->ID, 'scheduled', get_the_date( 'j M Y H:i', $post ) );
		} elseif ( 'publish' === $old && self::ARCHIVED !== $new ) {
			self::log( $post->ID, 'unpublished', $new );
		}
	}

	/** Expiry, deadline reminders, breaking expiry. */
	public static function hourly() {
		$now = current_time( 'Y-m-d H:i' );
		$exp = get_posts(
			array(
				'post_type'      => Content::story_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'meta_query'     => array( array( 'key' => '_editorialos_expires', 'value' => $now, 'compare' => '<=', 'type' => 'CHAR' ), array( 'key' => '_editorialos_expires', 'value' => '', 'compare' => '!=' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $exp as $p ) {
			wp_update_post( array( 'ID' => $p->ID, 'post_status' => self::ARCHIVED ) );
			self::log( $p->ID, 'expired' );
			Notify::send( array( (int) $p->post_author ), 'expired', sprintf( 'Archived after its expiry date: %s', get_the_title( $p ) ), (string) get_edit_post_link( $p->ID, 'raw' ), $p->ID );
		}
		$days = (int) Settings::get( 'archive_after', 0 );
		if ( $days > 0 ) {
			$old = get_posts(
				array(
					'post_type'      => Content::story_types(),
					'post_status'    => 'publish',
					'posts_per_page' => 50,
					'orderby'        => 'date',
					'order'          => 'ASC',
					'date_query'     => array( array( 'before' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), 'column' => 'post_date_gmt' ) ),
				)
			);
			foreach ( $old as $p ) {
				if ( Content::meta( $p->ID, 'evergreen' ) ) {
					continue;
				}
				wp_update_post( array( 'ID' => $p->ID, 'post_status' => self::ARCHIVED ) );
				self::log( $p->ID, 'expired', sprintf( 'older than %d days', $days ) );
			}
		}
		$soon = current_time( 'timestamp' ) + DAY_IN_SECONDS; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$due  = get_posts(
			array(
				'post_type'      => Content::story_types(),
				'post_status'    => array( 'draft', 'pending' ),
				'posts_per_page' => 100,
				'meta_query'     => array( array( 'key' => '_editorialos_deadline', 'value' => gmdate( 'Y-m-d H:i', $soon ), 'compare' => '<=', 'type' => 'CHAR' ), array( 'key' => '_editorialos_deadline', 'value' => '', 'compare' => '!=' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $due as $p ) {
			$dl = Content::meta( $p->ID, 'deadline' );
			if ( get_post_meta( $p->ID, '_editorialos_deadline_reminded', true ) === $dl ) {
				continue;
			}
			update_post_meta( $p->ID, '_editorialos_deadline_reminded', $dl );
			$late = strtotime( $dl ) < current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
			Notify::send( array( (int) Content::meta( $p->ID, 'assignee' ), (int) $p->post_author ), 'deadline', sprintf( $late ? 'Deadline passed (%2$s): %1$s' : 'Due by %2$s: %1$s', get_the_title( $p ), $dl ), (string) get_edit_post_link( $p->ID, 'raw' ), $p->ID );
		}
	}

	/* ------------------------------------------------------------------ Editor box */

	public static function boxes() {
		foreach ( Content::story_types() as $type ) {
			add_meta_box( 'editorialos-workflow', 'Editorial workflow', array( __CLASS__, 'render_workflow' ), $type, 'side', 'high' );
			add_meta_box( 'editorialos-story', 'Sumcoders Newsroom story', array( __CLASS__, 'render' ), $type, 'side', 'default' );
			add_meta_box( 'editorialos-seo', 'SEO & sharing', array( __CLASS__, 'render_seo' ), $type, 'normal', 'default' );
		}
	}

	private static function staff_options( $selected, $cap = 'edit_posts' ) {
		$out = '<option value="">— Nobody —</option>';
		foreach ( get_users( array( 'role__not_in' => array( 'subscriber', 'editorialos_suspended' ), 'orderby' => 'display_name', 'number' => 300 ) ) as $u ) {
			if ( user_can( $u, $cap ) ) {
				$out .= sprintf( '<option value="%d" %s>%s</option>', (int) $u->ID, selected( (int) $selected, (int) $u->ID, false ), esc_html( $u->display_name ) );
			}
		}
		return $out;
	}

	public static function render_workflow( $post ) {
		wp_nonce_field( 'editorialos_story_' . $post->ID, 'editorialos_story_nonce' );
		$state = self::state( $post );
		echo '<div class="fn-box"><p><span class="fn-state fn-state--' . esc_attr( $state ) . '">' . esc_html( self::STATES[ $state ] ) . '</span></p>';
		$acts = self::actions_for( $post );
		unset( $acts['duplicate'] );
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p class="description">Save the draft first to use the workflow.</p>';
		} elseif ( $acts ) {
			echo '<p class="fn-wf-actions">';
			foreach ( $acts as $k => $label ) {
				printf( '<a class="button%s" href="%s"%s>%s</a> ', 'approve' === $k || 'publish' === $k ? ' button-primary' : '', esc_url( self::action_url( $post->ID, $k ) ), 'reject' === $k ? ' data-fn-reason="Why is this story rejected? The writer will see this."' : ( 'archive' === $k ? ' data-fn-confirm="Archive this story? It will be taken off the site but kept."' : '' ), esc_html( $label ) );
			}
			echo '</p><p class="description">Save your changes before using these buttons.</p>';
		}
		$can_assign = current_user_can( 'editorialos_assign' );
		?>
		<p><label for="editorialos_assignee"><strong>Assigned to</strong></label><br>
			<select id="editorialos_assignee" name="fn[assignee]" class="widefat" <?php disabled( ! $can_assign ); ?>><?php echo self::staff_options( Content::meta( $post->ID, 'assignee' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select></p>
		<p><label for="editorialos_reviewer"><strong>Reviewer</strong></label><br>
			<select id="editorialos_reviewer" name="fn[reviewer]" class="widefat" <?php disabled( ! $can_assign ); ?>><?php echo self::staff_options( Content::meta( $post->ID, 'reviewer' ), 'editorialos_review' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select></p>
		<p><label for="editorialos_deadline"><strong>Deadline</strong></label><br>
			<input type="datetime-local" id="editorialos_deadline" name="fn[deadline]" value="<?php echo esc_attr( str_replace( ' ', 'T', Content::meta( $post->ID, 'deadline' ) ) ); ?>" class="widefat" <?php disabled( ! $can_assign ); ?>></p>
		<p><label for="editorialos_expires"><strong>Take off the site on</strong></label><br>
			<input type="datetime-local" id="editorialos_expires" name="fn[expires]" value="<?php echo esc_attr( str_replace( ' ', 'T', Content::meta( $post->ID, 'expires' ) ) ); ?>" class="widefat">
			<span class="description">Optional. The story is archived (not deleted) at this time.</span></p>
		<p><label for="editorialos_note"><strong>Internal note</strong></label><br>
			<textarea id="editorialos_note" name="editorialos_note" rows="2" class="widefat" maxlength="500" placeholder="Only the newsroom sees this"></textarea></p>
		<?php
		$rows = self::history( $post->ID, 12 );
		if ( $rows ) {
			echo '<details' . ( self::history( $post->ID, 1, true ) ? ' open' : '' ) . '><summary><strong>Notes & history</strong></summary><ul class="fn-hist">';
			foreach ( $rows as $r ) {
				$u = get_userdata( $r->user_id );
				printf(
					'<li class="%s"><small>%s · %s</small><br>%s%s</li>',
					'note' === $r->action ? 'is-note' : '',
					esc_html( $u ? $u->display_name : 'System' ),
					esc_html( human_time_diff( strtotime( $r->created_at . ' UTC' ) ) . ' ago' ),
					'note' === $r->action ? '' : '<em>' . esc_html( str_replace( '_', ' ', $r->action ) ) . '</em>',
					$r->note ? ( 'note' === $r->action ? '' : ': ' ) . esc_html( $r->note ) : ''
				);
			}
			echo '</ul></details>';
		}
		echo '</div>';
		self::box_style();
	}

	private static function box_style() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		?>
		<?php \EditorialOS\Newsroom\Assets::style( 'story-box' ); ?>
		<?php \EditorialOS\Newsroom\Assets::script( 'story-actions' ); ?>
		<?php
	}

	public static function render( $post ) {
		$m = static function ( $k ) use ( $post ) {
			return Content::meta( $post->ID, $k );
		};
		$can_break = current_user_can( 'editorialos_publish_breaking' );
		$words     = str_word_count( wp_strip_all_tags( $post->post_content ) );
		?>
		<div class="fn-box">
			<p class="description"><?php echo esc_html( sprintf( '%s words · about %d min read (as last saved)', number_format_i18n( $words ), max( 1, (int) ceil( $words / 230 ) ) ) ); ?></p>
			<p><label for="editorialos_kicker"><strong>Kicker</strong></label><br>
				<input type="text" id="editorialos_kicker" name="fn[kicker]" value="<?php echo esc_attr( $m( 'kicker' ) ); ?>" class="widefat" maxlength="40" placeholder="e.g. EXCLUSIVE, MARKETS"></p>
			<p><label for="editorialos_subtitle"><strong>Standfirst</strong></label><br>
				<textarea id="editorialos_subtitle" name="fn[subtitle]" rows="3" class="widefat" maxlength="300"><?php echo esc_textarea( $m( 'subtitle' ) ); ?></textarea></p>
			<p><label for="editorialos_format"><strong>Format</strong></label><br>
				<select id="editorialos_format" name="fn[format]" class="widefat">
					<?php foreach ( Content::FORMATS as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $m( 'format' ) ? $m( 'format' ) : 'news', $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></p>
			<p><label for="editorialos_layout"><strong>Article layout</strong></label><br>
				<select id="editorialos_layout" name="fn[layout]" class="widefat">
					<option value=""><?php echo esc_html( 'Site default (' . strtok( Content::LAYOUTS[ Settings::get( 'single_layout', 'standard' ) ] ?? 'Classic', ' ' ) . ')' ); ?></option>
					<?php foreach ( Content::LAYOUTS as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( (string) $m( 'layout' ), $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></p>
			<p><label for="editorialos_dateline"><strong>Dateline</strong></label><br>
				<input type="text" id="editorialos_dateline" name="fn[dateline]" value="<?php echo esc_attr( $m( 'dateline' ) ); ?>" class="widefat" placeholder="LAGOS"></p>
			<fieldset><legend><strong>Placement</strong></legend>
				<?php
				$flags = array( 'lead' => 'Lead story', 'editors_pick' => 'Editor’s pick', 'exclusive' => 'Exclusive', 'trending' => 'Trending', 'evergreen' => 'Evergreen' );
				if ( Plugin::on( 'paywall' ) ) {
					$flags['premium'] = 'Premium (subscribers only)';
				}
				foreach ( $flags as $k => $label ) :
					?>
					<label class="fn-check"><input type="checkbox" name="fn[<?php echo esc_attr( $k ); ?>]" value="1" <?php checked( $m( $k ) ); ?>> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
			</fieldset>
			<?php if ( $can_break ) : ?>
			<fieldset><legend><strong>Breaking news</strong></legend>
				<label class="fn-check"><input type="checkbox" name="fn[breaking]" value="1" <?php checked( $m( 'breaking' ) ); ?>> Breaking</label>
				<select name="fn[priority]" class="widefat" aria-label="Priority">
					<?php foreach ( Live::PRIORITIES as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $m( 'priority' ) ? $m( 'priority' ) : 'normal', $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<label for="editorialos_breaking_until" style="display:block;margin-top:4px">Stays breaking until</label>
				<input type="datetime-local" id="editorialos_breaking_until" name="fn[breaking_until]" value="<?php echo esc_attr( str_replace( ' ', 'T', $m( 'breaking_until' ) ) ); ?>" class="widefat">
				<span class="description">Blank: the ticker’s default (Settings › Breaking).</span>
			</fieldset>
			<?php elseif ( $m( 'breaking' ) ) : ?>
				<p class="description">Marked breaking by an editor.</p>
			<?php endif; ?>
			<fieldset><legend><strong>Sponsorship</strong></legend>
				<label class="fn-check"><input type="checkbox" name="fn[sponsored]" value="1" <?php checked( $m( 'sponsored' ) ); ?>> Sponsored content</label>
				<input type="text" name="fn[sponsor_name]" value="<?php echo esc_attr( $m( 'sponsor_name' ) ); ?>" class="widefat" placeholder="Sponsor name" aria-label="Sponsor name">
			</fieldset>
			<?php if ( Plugin::on( 'breaking' ) && current_user_can( 'editorialos_run_live' ) ) : ?>
			<fieldset><legend><strong>Live coverage</strong></legend>
				<label class="fn-check"><input type="checkbox" name="fn[live]" value="1" <?php checked( $m( 'live' ) ); ?>> This is a live blog</label>
				<label class="fn-check"><input type="checkbox" name="fn[live_closed]" value="1" <?php checked( $m( 'live_closed' ) ); ?>> Coverage has ended</label>
				<?php if ( $m( 'live' ) && 'publish' === $post->post_status ) : ?>
					<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=editorialos-live&post=' . $post->ID ) ); ?>">Post live updates →</a></p>
				<?php endif; ?>
			</fieldset>
			<?php endif; ?>
			<fieldset><legend><strong>Media</strong></legend>
				<input type="url" name="fn[video_url]" value="<?php echo esc_attr( $m( 'video_url' ) ); ?>" class="widefat" placeholder="Video URL (YouTube, Vimeo…)" aria-label="Video URL">
				<input type="url" name="fn[audio_url]" value="<?php echo esc_attr( $m( 'audio_url' ) ); ?>" class="widefat" placeholder="Audio or podcast URL (.mp3)" aria-label="Audio URL" style="margin-top:4px">
				<input type="text" name="fn[audio_length]" value="<?php echo esc_attr( $m( 'audio_length' ) ); ?>" class="widefat" placeholder="Audio length, e.g. 4:12" aria-label="Audio length" style="margin-top:4px">
			</fieldset>
			<fieldset><legend><strong>Standards</strong></legend>
				<?php if ( current_user_can( 'editorialos_review' ) ) : ?>
					<label class="fn-check"><input type="checkbox" name="fn[fact_checked]" value="1" <?php checked( $m( 'fact_checked' ) ); ?>> Fact-check cleared</label>
					<input type="text" name="fn[legal_by]" value="<?php echo esc_attr( $m( 'legal_by' ) ); ?>" class="widefat" placeholder="Legal clearance by" aria-label="Legal clearance by">
				<?php else : ?>
					<p class="description">Fact-check: <?php echo $m( 'fact_checked' ) ? 'cleared' : 'not yet'; ?>.</p>
				<?php endif; ?>
				<textarea name="fn[correction]" rows="2" class="widefat" placeholder="Correction or update note shown on the story" aria-label="Correction note" style="margin-top:4px"><?php echo esc_textarea( $m( 'correction' ) ); ?></textarea>
			</fieldset>
		</div>
		<?php
		do_action( 'editorialos_story_box', $post ); // modules add their per-story fields (inside the Sumcoders Newsroom story box form)
		self::box_style();
	}

	public static function render_seo( $post ) {
		$m       = static fn( $k ) => Content::meta( $post->ID, $k );
		$plugin  = Seo::seo_plugin();
		$img     = (int) $m( 'social_image' );
		?>
		<div class="fn-box">
			<?php if ( $plugin ) : ?>
				<p class="description"><?php echo esc_html( $plugin ); ?> is active: it controls the search title, description and canonical. The share message below still applies to Sumcoders Newsroom share buttons.</p>
			<?php else : ?>
				<p><label for="editorialos_seo_title"><strong>Search title</strong> <span class="fn-count" data-fn-count="editorialos_seo_title" data-max="60"></span></label>
					<input type="text" id="editorialos_seo_title" name="fn[seo_title]" value="<?php echo esc_attr( $m( 'seo_title' ) ); ?>" class="widefat" maxlength="120" placeholder="<?php echo esc_attr( get_the_title( $post ) ); ?>"></p>
				<p><label for="editorialos_seo_desc"><strong>Meta description</strong> <span class="fn-count" data-fn-count="editorialos_seo_desc" data-max="155"></span></label>
					<textarea id="editorialos_seo_desc" name="fn[seo_desc]" rows="2" class="widefat" maxlength="300" placeholder="Blank: the standfirst"><?php echo esc_textarea( $m( 'seo_desc' ) ); ?></textarea></p>
				<div class="fn-seo-preview" aria-label="Search result preview"><i><?php echo esc_html( preg_replace( '#^https?://#', '', (string) get_permalink( $post ) ) ); ?></i><b data-fn-prev="title"><?php echo esc_html( $m( 'seo_title' ) ? $m( 'seo_title' ) : get_the_title( $post ) ); ?></b><span data-fn-prev="desc"><?php echo esc_html( $m( 'seo_desc' ) ? $m( 'seo_desc' ) : $m( 'subtitle' ) ); ?></span></div>
				<p><label for="editorialos_canonical"><strong>Canonical URL</strong></label>
					<input type="url" id="editorialos_canonical" name="fn[canonical]" value="<?php echo esc_attr( $m( 'canonical' ) ); ?>" class="widefat" placeholder="Blank: this story’s own address"></p>
				<label class="fn-check"><input type="checkbox" name="fn[noindex]" value="1" <?php checked( $m( 'noindex' ) ); ?>> Ask search engines not to index this story</label>
			<?php endif; ?>
			<hr>
			<p><label for="editorialos_social_title"><strong>Social title</strong></label>
				<input type="text" id="editorialos_social_title" name="fn[social_title]" value="<?php echo esc_attr( $m( 'social_title' ) ); ?>" class="widefat" maxlength="120" placeholder="Blank: the headline"></p>
			<p><label for="editorialos_social_message"><strong>Share message</strong></label>
				<textarea id="editorialos_social_message" name="fn[social_message]" rows="2" class="widefat" maxlength="240" placeholder="Text pre-filled when readers share on X, WhatsApp or Telegram"><?php echo esc_textarea( $m( 'social_message' ) ); ?></textarea></p>
			<p><strong>Social image</strong> <span class="description">(blank: the featured image)</span></p>
			<div class="fn-media" data-media><input type="hidden" name="fn[social_image]" value="<?php echo (int) $img; ?>"><span class="fn-media-preview"><?php echo $img ? wp_get_attachment_image( $img, 'thumbnail' ) : 'None'; ?></span> <button type="button" class="button" data-media-pick>Choose…</button> <button type="button" class="button-link" data-media-clear <?php echo $img ? '' : 'hidden'; ?>>Remove</button></div>
			<?php if ( Settings::get( 'social_auto', false ) ) : ?>
				<p><label><input type="checkbox" name="fn[social_skip]" value="1" <?php checked( (bool) $m( 'social_skip' ) ); ?>> Don’t send this story to the social webhooks when it is published</label></p>
			<?php endif; ?>
		</div>
		<?php \EditorialOS\Newsroom\Assets::script( 'story-fields' ); ?>
		<?php
	}

	public static function save( $post_id, $post ) {
		if ( ! in_array( $post->post_type, Content::story_types(), true ) || wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( ! isset( $_POST['editorialos_story_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['editorialos_story_nonce'] ) ), 'editorialos_story_' . $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$in = isset( $_POST['fn'] ) && is_array( $_POST['fn'] ) ? wp_unslash( $_POST['fn'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field sanitised below

		$text = array( 'kicker' => 40, 'subtitle' => 300, 'dateline' => 60, 'sponsor_name' => 80, 'audio_length' => 12, 'correction' => 500, 'seo_title' => 120, 'seo_desc' => 300, 'social_title' => 120, 'social_message' => 240 );
		if ( current_user_can( 'editorialos_review' ) ) {
			$text['legal_by'] = 80;
		}
		foreach ( $text as $k => $max ) {
			if ( array_key_exists( $k, $in ) ) {
				Content::set_meta( $post_id, $k, mb_substr( sanitize_text_field( $in[ $k ] ), 0, $max ) );
			}
		}
		foreach ( array( 'video_url', 'audio_url', 'canonical' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				Content::set_meta( $post_id, $k, esc_url_raw( $in[ $k ] ) );
			}
		}
		if ( array_key_exists( 'social_image', $in ) ) {
			$img = absint( $in['social_image'] );
			Content::set_meta( $post_id, 'social_image', $img && wp_attachment_is_image( $img ) ? (string) $img : '' );
		}
		$format = sanitize_key( $in['format'] ?? 'news' );
		Content::set_meta( $post_id, 'format', isset( Content::FORMATS[ $format ] ) ? $format : 'news' );
		$layout = sanitize_key( $in['layout'] ?? 'standard' );
		Content::set_meta( $post_id, 'layout', isset( Content::LAYOUTS[ $layout ] ) ? $layout : '' ); // '' = the site default
		Content::set_meta( $post_id, 'expires', self::clean_dt( $in['expires'] ?? '' ) );

		$flags = array( 'lead', 'editors_pick', 'exclusive', 'evergreen', 'sponsored', 'trending' );
		if ( Settings::get( 'social_auto', false ) ) {
			$flags[] = 'social_skip';
		}
		if ( ! Seo::seo_plugin() ) {
			$flags[] = 'noindex';
		}
		if ( current_user_can( 'editorialos_publish_breaking' ) ) {
			$was     = Content::meta( $post_id, 'breaking' );
			$flags[] = 'breaking';
			if ( ! $was && ! empty( $in['breaking'] ) ) {
				self::log( $post_id, 'marked_breaking', ucfirst( sanitize_key( $in['priority'] ?? 'normal' ) ) );
				update_post_meta( $post_id, '_editorialos_breaking_at', time() );
			}
			$prio = sanitize_key( $in['priority'] ?? 'normal' );
			Content::set_meta( $post_id, 'priority', isset( Live::PRIORITIES[ $prio ] ) && 'normal' !== $prio ? $prio : '' );
			Content::set_meta( $post_id, 'breaking_until', self::clean_dt( $in['breaking_until'] ?? '' ) );
		}
		if ( Plugin::on( 'paywall' ) ) {
			$flags[] = 'premium';
		}
		if ( current_user_can( 'editorialos_run_live' ) ) {
			$flags[] = 'live';
			$flags[] = 'live_closed';
		}
		if ( current_user_can( 'editorialos_review' ) ) {
			if ( ! Content::meta( $post_id, 'fact_checked' ) && ! empty( $in['fact_checked'] ) ) {
				self::log( $post_id, 'fact_check_cleared' );
			}
			$flags[] = 'fact_checked';
		}
		foreach ( $flags as $k ) {
			Content::set_meta( $post_id, $k, ! empty( $in[ $k ] ) );
		}

		if ( current_user_can( 'editorialos_assign' ) ) {
			foreach ( array( 'assignee', 'reviewer' ) as $k ) {
				$new = absint( $in[ $k ] ?? 0 );
				$old = (int) Content::meta( $post_id, $k );
				if ( $new !== $old ) {
					$u = $new ? get_userdata( $new ) : null;
					Content::set_meta( $post_id, $k, $u ? (string) $new : '' );
					if ( $u ) {
						self::log( $post_id, 'assignee' === $k ? 'assigned' : 'reviewer_set', $u->display_name );
						Notify::send( array( $new ), 'assignee' === $k ? 'assigned' : 'reviewer', sprintf( 'assignee' === $k ? 'You were assigned: %s' : 'You are the reviewer of: %s', get_the_title( $post ) ? get_the_title( $post ) : '(no title)' ), (string) get_edit_post_link( $post_id, 'raw' ), $post_id );
					}
				}
			}
			$dl = self::clean_dt( $in['deadline'] ?? '' );
			if ( $dl !== Content::meta( $post_id, 'deadline' ) ) {
				Content::set_meta( $post_id, 'deadline', $dl );
				if ( $dl ) {
					self::log( $post_id, 'deadline_set', $dl );
				}
			}
		}
		$note = isset( $_POST['editorialos_note'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['editorialos_note'] ) ) ) : '';
		if ( '' !== $note ) {
			self::log( $post_id, 'note', $note );
			$to = array( (int) $post->post_author, (int) Content::meta( $post_id, 'assignee' ), (int) Content::meta( $post_id, 'reviewer' ) );
			Notify::send( $to, 'note', sprintf( '%s left a note on “%s”: %s', wp_get_current_user()->display_name, get_the_title( $post ), mb_substr( $note, 0, 120 ) ), (string) get_edit_post_link( $post_id, 'raw' ), $post_id );
		}
		/** Modules save their own fields from the same fn[] input (nonce and edit_post already checked). */
		do_action( 'editorialos_story_save', $post_id, $in, $post );
	}

	/** "2026-12-05T14:30" → "2026-12-05 14:30", anything else → ''. */
	public static function clean_dt( $v ) {
		$v = str_replace( 'T', ' ', trim( (string) $v ) );
		return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v ) ? $v : '';
	}

	public static function post_states( $states, $post ) {
		if ( ! in_array( $post->post_type, Content::story_types(), true ) ) {
			return $states;
		}
		$s = self::state( $post );
		if ( in_array( $s, array( 'review', 'approved', 'rejected' ), true ) ) {
			$states['editorialos_state'] = self::STATES[ $s ];
		}
		return $states;
	}

	public static function row_actions( $actions, $post ) {
		if ( in_array( $post->post_type, Content::story_types(), true ) && current_user_can( 'edit_posts' ) ) {
			$actions['editorialos_duplicate'] = '<a href="' . esc_url( self::action_url( $post->ID, 'duplicate' ) ) . '">Duplicate</a>';
		}
		return $actions;
	}

	public static function columns( $cols ) {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'title' === $k ) {
				$out['editorialos_stage'] = 'Workflow';
			}
		}
		return $out;
	}

	public static function column( $col, $post_id ) {
		if ( 'editorialos_stage' !== $col ) {
			return;
		}
		$bits = array( '<span class="fn-pill">' . esc_html( self::STATES[ self::state( $post_id ) ] ) . '</span>' );
		foreach ( array( 'breaking' => 'Breaking', 'live' => 'Live', 'premium' => 'Premium', 'lead' => 'Lead' ) as $k => $label ) {
			if ( Content::meta( $post_id, $k ) ) {
				$bits[] = '<span class="fn-pill fn-pill-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</span>';
			}
		}
		echo wp_kses_post( implode( ' ', $bits ) );
	}
}
