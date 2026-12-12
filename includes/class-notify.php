<?php
/**
 * Notification centre: per-user notifications (bell in the Sumcoders Newsroom admin) and optional emails.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Notify {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'editorialos_daily', array( __CLASS__, 'prune' ) );
	}

	/**
	 * Notify users. Never notifies the user who caused the event.
	 *
	 * @param int[]  $users
	 * @param string $type  e.g. review_requested, approved, rejected, assigned, published, deadline
	 */
	public static function send( array $users, $type, $title, $url = '', $object_id = 0 ) {
		global $wpdb;
		if ( Demo::$importing ) {
			return; // the demo import does not notify anyone
		}
		$me    = get_current_user_id();
		$users = array_unique( array_filter( array_map( 'intval', $users ), static fn( $u ) => $u && $u !== $me ) );
		$email = (bool) Settings::get( 'notify_email', true );
		foreach ( $users as $uid ) {
			$wpdb->insert(
				Install::table( 'notify' ),
				array(
					'user_id'    => $uid,
					'type'       => substr( sanitize_key( $type ), 0, 40 ),
					'title'      => mb_substr( wp_strip_all_tags( $title ), 0, 255 ),
					'url'        => esc_url_raw( $url ),
					'object_id'  => (int) $object_id,
					'created_at' => current_time( 'mysql', true ),
				)
			);
			$u = get_userdata( $uid );
			if ( $email && $u && $u->user_email && 'off' !== get_user_meta( $uid, 'editorialos_email_notify', true ) ) {
				$site = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
				wp_mail( $u->user_email, '[' . $site . '] ' . wp_strip_all_tags( $title ), wp_strip_all_tags( $title ) . ( $url ? "\n\n" . $url : '' ) . "\n\n— " . $site . " newsroom\n(You can turn these emails off on your profile page.)" );
			}
		}
	}

	/** Users holding a capability (for "notify the editors"). */
	public static function users_with( $cap ) {
		$ids = array();
		foreach ( get_users( array( 'fields' => array( 'ID' ), 'number' => 200, 'role__not_in' => array( 'subscriber', 'editorialos_suspended' ) ) ) as $u ) {
			if ( user_can( (int) $u->ID, $cap ) && ! get_user_meta( (int) $u->ID, 'editorialos_demo', true ) ) {
				$ids[] = (int) $u->ID;
			}
		}
		return $ids;
	}

	public static function unread( $user_id = 0 ) {
		global $wpdb;
		$t = Install::table( 'notify' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE user_id = %d AND is_read = 0", $user_id ? $user_id : get_current_user_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
	}

	public static function latest( $user_id = 0, $limit = 20, $offset = 0 ) {
		global $wpdb;
		$t = Install::table( 'notify' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, type, title, url, is_read, created_at FROM $t WHERE user_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", $user_id ? $user_id : get_current_user_id(), $limit, $offset ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
	}

	public static function mark_read( $ids = null ) {
		global $wpdb;
		$t   = Install::table( 'notify' );
		$uid = get_current_user_id();
		if ( null === $ids ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET is_read = 1 WHERE user_id = %d", $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
			return;
		}
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$wpdb->update( $t, array( 'is_read' => 1 ), array( 'id' => $id, 'user_id' => $uid ), array( '%d' ), array( '%d', '%d' ) );
		}
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/notifications',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => static fn() => is_user_logged_in() && current_user_can( 'edit_posts' ),
					'callback'            => static function () {
						return array(
							'unread' => self::unread(),
							'items'  => array_map(
								static fn( $r ) => array( 'id' => (int) $r->id, 'type' => $r->type, 'title' => $r->title, 'url' => $r->url, 'read' => (bool) $r->is_read, 'ago' => human_time_diff( strtotime( $r->created_at . ' UTC' ) ) ),
								self::latest( 0, 12 )
							),
						);
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => static fn() => is_user_logged_in() && current_user_can( 'edit_posts' ),
					'args'                => array( 'ids' => array( 'type' => 'array', 'default' => array() ), 'all' => array( 'type' => 'boolean', 'default' => false ) ),
					'callback'            => static function ( $req ) {
						self::mark_read( $req['all'] ? null : (array) $req['ids'] );
						return array( 'unread' => self::unread() );
					},
				),
			)
		);
	}

	/** Keep 90 days. */
	public static function prune() {
		global $wpdb;
		$t = Install::table( 'notify' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
	}
}
