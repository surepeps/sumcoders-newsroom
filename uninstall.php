<?php
/**
 * Sumcoders Newsroom uninstall. Runs only when the plugin is deleted from Plugins.
 *
 * Always: unschedules Sumcoders Newsroom tasks. Deletes Sumcoders Newsroom data only when the administrator ticked
 * "delete all Sumcoders Newsroom data" (Settings › Import / export). Stories, pages, media and users are never deleted.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

foreach ( array( 'editorialos_daily', 'editorialos_hourly' ) as $editorialos_hook ) {
	wp_clear_scheduled_hook( $editorialos_hook );
}

$editorialos_settings = get_option( 'editorialos_settings', array() );
if ( empty( $editorialos_settings['uninstall_delete'] ) ) {
	return; // keep everything: reinstalling the plugin picks up where it left off
}

global $wpdb;

// Tables.
foreach ( array( 'editorialos_demo_registry', 'editorialos_article_metrics', 'editorialos_live_updates', 'editorialos_editorial_activity', 'editorialos_subscribers', 'editorialos_notifications', 'editorialos_audit_log', 'editorialos_ad_events', 'editorialos_view_stats', 'editorialos_corrections', 'editorialos_push_subs', 'editorialos_votes', 'editorialos_reactions', 'editorialos_searches', 'editorialos_ab' ) as $editorialos_t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$editorialos_t}" ); // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.DirectDatabaseQuery.SchemaChange
}

// Ads (the editorialos_ad post type) and their meta.
$editorialos_ads = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'editorialos_ad'" ); // phpcs:ignore WordPress.DB.PreparedSQL
foreach ( $editorialos_ads as $editorialos_id ) {
	wp_delete_post( (int) $editorialos_id, true );
}

// Options and transients.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'editorialos\\_%' OR option_name LIKE '\\_transient\\_editorialos\\_%' OR option_name LIKE '\\_transient\\_timeout\\_editorialos\\_%' OR option_name LIKE '\\_transient\\_fn\\_%' OR option_name LIKE '\\_transient\\_timeout\\_fn\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL

// Demo profiles from the Demo Manager are fictional: delete them, handing anything they wrote to an administrator.
require_once ABSPATH . 'wp-admin/includes/user.php';
$editorialos_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
foreach ( get_users( array( 'meta_key' => 'editorialos_demo', 'fields' => 'ids' ) ) as $editorialos_uid ) { // phpcs:ignore WordPress.DB.SlowDBQuery
	wp_delete_user( (int) $editorialos_uid, $editorialos_admins ? (int) $editorialos_admins[0] : null );
}

// Suspended accounts stay locked: they lose every role rather than becoming Contributors.
$editorialos_locked = get_users( array( 'meta_key' => 'editorialos_suspended', 'fields' => 'ids' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery

// User meta written by Sumcoders Newsroom (profiles, layout, premium access, notification preferences).
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key IN ('editorialos_job_title','editorialos_department','editorialos_beats','editorialos_social_x','editorialos_social_linkedin','editorialos_social_instagram','editorialos_photo','editorialos_email_notify','editorialos_suspended','editorialos_prev_roles','editorialos_demo','editorialos_dashboard_layout','editorialos_setup_dismissed','editorialos_nocore_dismissed','_editorialos_premium_until')" ); // phpcs:ignore WordPress.DB.PreparedSQL

// Roles: newsroom staff become Contributors (never more rights than before), then the roles and caps go.
$editorialos_roles = array( 'editorialos_publication_admin', 'editorialos_editor_in_chief', 'editorialos_managing_editor', 'editorialos_news_editor', 'editorialos_desk_editor', 'editorialos_copy_editor', 'editorialos_fact_checker', 'editorialos_journalist', 'editorialos_reporter', 'editorialos_correspondent', 'editorialos_photographer', 'editorialos_video_editor', 'editorialos_social_manager', 'editorialos_ad_manager', 'editorialos_analyst', 'editorialos_suspended' );
foreach ( get_users( array( 'role__in' => $editorialos_roles, 'fields' => 'all' ) ) as $editorialos_user ) {
	foreach ( $editorialos_roles as $editorialos_r ) {
		$editorialos_user->remove_role( $editorialos_r );
	}
	if ( ! $editorialos_user->roles && ! in_array( $editorialos_user->ID, array_map( 'intval', $editorialos_locked ), true ) ) {
		$editorialos_user->add_role( 'contributor' );
	}
}
foreach ( $editorialos_roles as $editorialos_r ) {
	remove_role( $editorialos_r );
}
foreach ( wp_roles()->role_objects as $editorialos_role ) {
	foreach ( array_keys( $editorialos_role->capabilities ) as $editorialos_cap ) {
		if ( str_starts_with( $editorialos_cap, 'editorialos_' ) ) {
			$editorialos_role->remove_cap( $editorialos_cap );
		}
	}
}

// Story fields (_editorialos_*) stay on the posts: the theme and a reinstalled plugin read them, and they are harmless otherwise.
flush_rewrite_rules( false );
