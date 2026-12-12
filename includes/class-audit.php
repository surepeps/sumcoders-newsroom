<?php
/**
 * Audit log for sensitive actions (settings, staff, demo, ads, exports, bulk actions).
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Audit {

	public static function init() {
		add_action( 'editorialos_daily', array( __CLASS__, 'prune' ) );
		add_action( 'set_user_role', static fn( $uid, $role, $old ) => self::log( 'user_role_changed', 'user ' . $uid, implode( ',', (array) $old ) . ' → ' . $role ), 10, 3 );
		add_action( 'activated_plugin', static fn( $p ) => self::log( 'plugin_activated', $p ) );
		add_action( 'deactivated_plugin', static fn( $p ) => self::log( 'plugin_deactivated', $p ) );
		add_action( 'switch_theme', static fn( $name ) => self::log( 'theme_switched', $name ) );
	}

	public static function log( $action, $object = '', $details = '' ) {
		global $wpdb;
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$wpdb->insert(
			Install::table( 'audit' ),
			array(
				'user_id'    => get_current_user_id(),
				'action'     => substr( sanitize_key( $action ), 0, 60 ),
				'object'     => mb_substr( sanitize_text_field( (string) $object ), 0, 120 ),
				'details'    => mb_substr( sanitize_text_field( (string) $details ), 0, 500 ),
				'ip'         => substr( $ip, 0, 64 ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	public static function page( $page = 1, $per = 50, $action = '' ) {
		global $wpdb;
		$t     = Install::table( 'audit' );
		$where = $action ? $wpdb->prepare( 'WHERE action = %s', $action ) : '';
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t $where" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t $where ORDER BY id DESC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array( $rows, $total );
	}

	/** Keep one year. */
	public static function prune() {
		global $wpdb;
		$t = Install::table( 'audit' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
	}
}
