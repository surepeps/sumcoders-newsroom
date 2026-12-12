<?php
/**
 * Comment moderation: blocked words, link limits, minimum length, first-time commenters, a honeypot and
 * time trap against bots, and reader reports that send a comment back to the queue after N reports.
 * Staff with editorialos_moderate work the queue on Sumcoders Newsroom › Comments.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Moderation {

	/** @var string|null verdict decided in preprocess_comment for pre_comment_approved */
	private static $verdict = null;

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'moderation' => 'Comments' ) );
		add_filter( 'editorialos_settings_group_cap', static fn( $cap, $g ) => 'moderation' === $g ? 'editorialos_moderate' : $cap, 10, 2 );
		add_filter( 'editorialos_admin_pages', static fn( $p ) => $p + array( 'editorialos-moderation' => array( 'Comments', 'editorialos_moderate', 'Pages_Moderation::render', 'moderation', 'newsroom', 'admin-comments' ) ) );

		add_action( 'comment_form', array( __CLASS__, 'form_fields' ) );
		add_filter( 'preprocess_comment', array( __CLASS__, 'preprocess' ), 5 );
		add_filter( 'pre_comment_approved', array( __CLASS__, 'approve' ), 20, 2 );
		add_filter( 'comment_text', array( __CLASS__, 'report_link' ), 30, 3 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_editorialos_mod', array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_editorialos_mod_reply', array( __CLASS__, 'handle_reply' ) );
	}

	public static function schema( $s ) {
		return $s + array(
			'mod_blocked'        => array( 'textarea', '', 'moderation', 'Blocked words and phrases (one per line or comma-separated; matched anywhere, ignoring case)' ),
			'mod_blocked_action' => array( 'select', 'hold', 'moderation', 'A comment with a blocked word', array( 'hold' => 'Waits for a moderator', 'spam' => 'Goes straight to spam' ) ),
			'mod_max_links'      => array( 'int', 2, 'moderation', 'Hold comments with more links than this' ),
			'mod_min_length'     => array( 'int', 3, 'moderation', 'Shortest comment allowed (characters)' ),
			'mod_first_time'     => array( 'bool', false, 'moderation', 'A reader’s first comment waits for a moderator (later ones publish straight away)' ),
			'mod_bot_trap'       => array( 'bool', true, 'moderation', 'Catch bots with a hidden field and a time check (no CAPTCHA for readers)' ),
			'mod_reports'        => array( 'bool', true, 'moderation', 'Let readers report comments' ),
			'mod_report_limit'   => array( 'int', 3, 'moderation', 'Reports that send a comment back to the moderation queue' ),
		);
	}

	private static function ip_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash( 'sha256', $ip . wp_salt( 'nonce' ) ), 0, 32 );
	}

	/** Per-connection hourly rate limit. */
	private static function allow( $what, $max ) {
		$key = 'editorialos_rl_' . $what . '_' . substr( self::ip_hash(), 0, 20 );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return false;
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		return true;
	}

	/* ------------------------------------------------------------------ bot trap */

	private static function stamp( $t ) {
		return $t . '.' . substr( hash_hmac( 'sha256', 'editorialos_comment|' . $t, wp_salt( 'nonce' ) ), 0, 20 );
	}

	public static function form_fields() {
		if ( ! Settings::get( 'mod_bot_trap', true ) || is_user_logged_in() ) {
			return;
		}
		$t = time();
		echo '<p class="fn-mod-hp" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden"><label>' . esc_html__( 'Leave this empty', 'sumcoders-newsroom' ) . '<input type="text" name="editorialos_hp" value="" tabindex="-1" autocomplete="off"></label></p>';
		echo '<input type="hidden" name="editorialos_ts" value="' . esc_attr( self::stamp( $t ) ) . '">';
	}

	public static function preprocess( $data ) {
		self::$verdict = null;
		if ( is_user_logged_in() && current_user_can( 'moderate_comments' ) ) {
			return $data;
		}
		$type = (string) ( $data['comment_type'] ?? '' );
		if ( '' !== $type && 'comment' !== $type ) {
			return $data; // pingbacks, trackbacks, notes from other plugins
		}
		if ( Settings::get( 'mod_bot_trap', true ) && ! is_user_logged_in() ) {
			$hp = isset( $_POST['editorialos_hp'] ) ? (string) wp_unslash( $_POST['editorialos_hp'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- only compared with ''
			$ts = isset( $_POST['editorialos_ts'] ) ? sanitize_text_field( wp_unslash( $_POST['editorialos_ts'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			$t  = (int) strtok( $ts, '.' );
			$ok = '' === $hp && $t && hash_equals( self::stamp( $t ), $ts ) && time() - $t >= 3 && time() - $t < 7 * DAY_IN_SECONDS;
			if ( ! $ok && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				self::$verdict = 'spam';
				return $data;
			}
		}
		$text = trim( wp_strip_all_tags( (string) ( $data['comment_content'] ?? '' ) ) );
		$min  = (int) Settings::get( 'mod_min_length', 3 );
		if ( $min && mb_strlen( $text ) < $min ) {
			/* translators: %d: characters */
			wp_die( esc_html( sprintf( __( 'Your comment is too short. Please write at least %d characters.', 'sumcoders-newsroom' ), $min ) ), esc_html__( 'Comment not sent', 'sumcoders-newsroom' ), array( 'response' => 200, 'back_link' => true ) );
		}
		return $data;
	}

	/** The blocked words list. */
	public static function words() {
		$raw = preg_split( '/[\r\n,]+/', (string) Settings::get( 'mod_blocked', '' ) );
		return array_values( array_filter( array_map( static fn( $w ) => mb_strtolower( trim( $w ) ), $raw ), static fn( $w ) => mb_strlen( $w ) >= 2 ) );
	}

	public static function approve( $approved, $data ) {
		if ( 'spam' === $approved || 'trash' === $approved || is_wp_error( $approved ) ) {
			return $approved;
		}
		if ( 'spam' === self::$verdict ) {
			return 'spam';
		}
		if ( ! empty( $data['user_id'] ) && user_can( (int) $data['user_id'], 'moderate_comments' ) ) {
			return $approved;
		}
		$type = (string) ( $data['comment_type'] ?? '' );
		if ( '' !== $type && 'comment' !== $type ) {
			return $approved;
		}
		$hay = mb_strtolower( (string) ( $data['comment_content'] ?? '' ) . ' ' . ( $data['comment_author'] ?? '' ) . ' ' . ( $data['comment_author_email'] ?? '' ) . ' ' . ( $data['comment_author_url'] ?? '' ) );
		foreach ( self::words() as $w ) {
			if ( false !== mb_strpos( $hay, $w ) ) {
				return 'spam' === Settings::get( 'mod_blocked_action', 'hold' ) ? 'spam' : 0;
			}
		}
		$max   = (int) Settings::get( 'mod_max_links', 2 );
		$links = preg_match_all( '#(https?://|www\.)#i', (string) ( $data['comment_content'] ?? '' ) );
		if ( $links > $max ) {
			return 0;
		}
		if ( Settings::get( 'mod_first_time', false ) && 1 === (int) $approved ) {
			global $wpdb;
			$email = (string) ( $data['comment_author_email'] ?? '' );
			$known = $email ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_author_email = %s AND comment_approved = '1'", $email ) ) : 0;
			if ( ! $known ) {
				return 0;
			}
		}
		return $approved;
	}

	/* ------------------------------------------------------------------ reader reports */

	public static function report_link( $text, $comment = null, $args = array() ) {
		if ( is_admin() || ! $comment || ! Settings::get( 'mod_reports', true ) || '1' !== (string) $comment->comment_approved || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() ) {
			return $text;
		}
		return $text . '<p class="fn-mod-report"><button type="button" class="fn-mod-report__btn" data-fn-report="' . (int) $comment->comment_ID . '">' . esc_html__( 'Report', 'sumcoders-newsroom' ) . '</button></p>';
	}

	public static function assets() {
		if ( ! is_singular() || ! Settings::get( 'mod_reports', true ) || ! ( comments_open() || get_comments_number() ) ) {
			return;
		}
		wp_add_inline_style( 'editorialos', '.fn-mod-report{margin:4px 0 0}.fn-mod-report__btn{border:0;background:none;padding:0;color:var(--fn-muted);font:12px/1.4 var(--fn-sans);cursor:pointer;text-decoration:underline}.fn-mod-report__btn:hover{color:var(--fn-accent)}.fn-mod-report__btn[disabled]{text-decoration:none;cursor:default}' );
		wp_enqueue_script( 'editorialos-moderation', EDITORIALOS_NEWSROOM_URL . 'assets/front/moderation.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
		wp_localize_script(
			'editorialos-moderation',
			'EditorialOSMod',
			array(
				'rest' => esc_url_raw( rest_url( 'editorialos/v1/' ) ),
				'i18n' => array(
					'ask'    => __( 'Report this comment to the moderators?', 'sumcoders-newsroom' ),
					'done'   => __( 'Reported — thank you.', 'sumcoders-newsroom' ),
					'error'  => __( 'Could not send the report. Please try again later.', 'sumcoders-newsroom' ),
				),
			)
		);
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/comment/(?P<id>\d+)/report',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'report' ),
			)
		);
	}

	public static function report( $req ) {
		$c = get_comment( (int) $req['id'] );
		if ( ! Settings::get( 'mod_reports', true ) || ! $c || '1' !== (string) $c->comment_approved ) {
			return new \WP_Error( 'editorialos_report', 'Not found.', array( 'status' => 404 ) );
		}
		if ( ! self::allow( 'report', 20 ) ) {
			return new \WP_Error( 'editorialos_rate', __( 'Too many reports from your connection. Please try again later.', 'sumcoders-newsroom' ), array( 'status' => 429 ) );
		}
		$who  = self::ip_hash();
		$list = (array) get_comment_meta( $c->comment_ID, '_editorialos_reporters', true );
		if ( in_array( $who, $list, true ) ) {
			return array( 'ok' => true );
		}
		$list[] = $who;
		update_comment_meta( $c->comment_ID, '_editorialos_reporters', array_slice( $list, -100 ) );
		$n = (int) get_comment_meta( $c->comment_ID, '_editorialos_reports', true ) + 1;
		update_comment_meta( $c->comment_ID, '_editorialos_reports', $n );
		$reason = substr( sanitize_key( (string) $req->get_param( 'reason' ) ), 0, 40 );
		if ( $reason ) {
			add_comment_meta( $c->comment_ID, '_editorialos_report_reason', $reason );
		}
		$limit = max( 1, (int) Settings::get( 'mod_report_limit', 3 ) );
		if ( $n >= $limit ) {
			wp_set_comment_status( $c->comment_ID, 'hold' );
			$title = get_the_title( $c->comment_post_ID );
			/* translators: 1: commenter, 2: story */
			Notify::send( Notify::users_with( 'editorialos_moderate' ), 'comment_reported', sprintf( 'Readers reported a comment by %1$s on “%2$s” — it is waiting for review', $c->comment_author ? $c->comment_author : 'a reader', $title ? $title : '#' . $c->comment_post_ID ), admin_url( 'admin.php?page=editorialos-moderation&view=held' ), (int) $c->comment_post_ID );
		}
		return array( 'ok' => true );
	}

	/* ------------------------------------------------------------------ admin actions */

	public static function handle() {
		check_admin_referer( 'editorialos_mod' );
		if ( ! current_user_can( 'editorialos_moderate' ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
		if ( isset( $_POST['one'] ) ) {
			$ids = array( absint( $_POST['one'] ) );
		}
		$map = array( 'approve' => 'approve', 'spam' => 'spam', 'trash' => 'trash', 'unspam' => 'hold', 'hold' => 'hold', 'dismiss' => '' );
		$n   = 0;
		if ( isset( $map[ $do ] ) ) {
			foreach ( array_filter( $ids ) as $id ) {
				if ( ! get_comment( $id ) || ! current_user_can( 'edit_comment', $id ) ) {
					continue;
				}
				if ( 'approve' === $do || 'dismiss' === $do ) {
					delete_comment_meta( $id, '_editorialos_reports' );
					delete_comment_meta( $id, '_editorialos_reporters' );
					delete_comment_meta( $id, '_editorialos_report_reason' );
				}
				if ( $map[ $do ] ) {
					wp_set_comment_status( $id, $map[ $do ] );
				}
				++$n;
			}
		}
		if ( $n ) {
			Audit::log( 'comments_' . $do, 'comments', implode( ',', array_slice( $ids, 0, 20 ) ) );
			\EditorialOS\Newsroom\Admin\Admin::toast( 'success', sprintf( '%d comment%s updated.', $n, 1 === $n ? '' : 's' ) );
		} else {
			\EditorialOS\Newsroom\Admin\Admin::toast( 'error', 'Tick at least one comment and choose an action.' );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-moderation' ) );
		exit;
	}

	public static function handle_reply() {
		$parent = isset( $_POST['parent'] ) ? absint( $_POST['parent'] ) : 0;
		check_admin_referer( 'editorialos_mod_reply_' . $parent );
		$c = get_comment( $parent );
		if ( ! $c || ! current_user_can( 'editorialos_moderate' ) || ! current_user_can( 'edit_comment', $parent ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		$text = isset( $_POST['reply'] ) ? trim( wp_kses_post( wp_unslash( $_POST['reply'] ) ) ) : '';
		if ( '' === $text ) {
			\EditorialOS\Newsroom\Admin\Admin::toast( 'error', 'Write a reply first.' );
		} else {
			$u = wp_get_current_user();
			if ( '1' !== (string) $c->comment_approved ) {
				wp_set_comment_status( $parent, 'approve' ); // replying approves, as in WordPress
			}
			wp_insert_comment(
				array(
					'comment_post_ID'      => (int) $c->comment_post_ID,
					'comment_parent'       => $parent,
					'comment_content'      => $text,
					'user_id'              => $u->ID,
					'comment_author'       => $u->display_name,
					'comment_author_email' => $u->user_email,
					'comment_author_url'   => $u->user_url,
					'comment_approved'     => 1,
				)
			);
			\EditorialOS\Newsroom\Admin\Admin::toast( 'success', 'Reply published.' );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-moderation' ) );
		exit;
	}

	/** Counts for the queue tabs. */
	public static function counts( $post_id = 0 ) {
		$base = $post_id ? array( 'post_id' => $post_id ) : array();
		return array(
			'held'     => (int) get_comments( $base + array( 'status' => 'hold', 'count' => true ) ),
			'reported' => (int) get_comments( $base + array( 'status' => 'approve', 'count' => true, 'meta_query' => array( array( 'key' => '_editorialos_reports', 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC' ) ) ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			'spam'     => (int) get_comments( $base + array( 'status' => 'spam', 'count' => true ) ),
		);
	}
}

