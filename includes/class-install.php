<?php
/**
 * Tables, roles, capabilities and versioned migrations.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Install {

	/** Newsroom capabilities: granted to administrators and the newsroom roles below. */
	const CAPS = array(
		'editorialos_manage'             => 'Manage Sumcoders Newsroom settings and modules',
		'editorialos_manage_templates'   => 'Switch frontend templates and edit the homepage',
		'editorialos_manage_demo'        => 'Install and remove demo content',
		'editorialos_manage_staff'       => 'Create, edit and suspend newsroom staff',
		'editorialos_approve'            => 'Approve or reject stories in review',
		'editorialos_assign'             => 'Assign stories, reviewers and deadlines',
		'editorialos_review'             => 'Review stories, fact-check and legal clearance',
		'editorialos_publish_breaking'   => 'Mark stories as breaking and push the flash banner',
		'editorialos_run_live'           => 'Post updates to live coverage',
		'editorialos_view_analytics'     => 'See newsroom analytics',
		'editorialos_manage_subscribers' => 'View and export newsletter subscribers',
		'editorialos_manage_newsletters' => 'Configure newsletters and email integrations',
		'editorialos_manage_ads'         => 'Manage advertisements, campaigns and advertisers',
		'editorialos_manage_media'       => 'Manage the media library, credits and media categories',
		'editorialos_moderate'           => 'Moderate comments, reader reports and contributor submissions',
		'editorialos_send_push'          => 'Send push alerts to readers',
		'editorialos_manage_data'        => 'Update data widgets (fuel prices, election results, scores)',
	);

	public static function tables() {
		global $wpdb;
		return array(
			'demo'     => $wpdb->prefix . 'editorialos_demo_registry',
			'metrics'  => $wpdb->prefix . 'editorialos_article_metrics',
			'live'     => $wpdb->prefix . 'editorialos_live_updates',
			'activity' => $wpdb->prefix . 'editorialos_editorial_activity',
			'subs'     => $wpdb->prefix . 'editorialos_subscribers',
			'notify'   => $wpdb->prefix . 'editorialos_notifications',
			'audit'    => $wpdb->prefix . 'editorialos_audit_log',
			'adev'     => $wpdb->prefix . 'editorialos_ad_events',
			'vstats'   => $wpdb->prefix . 'editorialos_view_stats',
		) + (array) apply_filters( 'editorialos_tables', array() );
	}

	public static function table( $key ) {
		return self::tables()[ $key ];
	}

	public static function activate() {
		self::migrate();
		self::roles();
		// Modules are not loaded during activation, so their tables (editorialos_migrate / editorialos_tables)
		// were skipped above: leave the schema unfinished and let the next normal request, with every
		// module booted, run the full migration (Install::maybe_upgrade). All steps are safe to repeat.
		update_option( 'editorialos_newsroom_db', 0, true );
		update_option( 'editorialos_newsroom_activated', time(), false );
		flush_rewrite_rules( false );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'editorialos_daily' );
		wp_clear_scheduled_hook( 'editorialos_hourly' );
		flush_rewrite_rules( false );
	}

	public static function maybe_upgrade() {
		if ( (int) get_option( 'editorialos_newsroom_db', 0 ) < 5 && (int) get_option( 'editorialos_newsroom_db', 0 ) > 0 ) {
			Homepage::merge_new_sections(); // 1.6: new homepage sections into layouts saved before them
		}
		if ( (int) get_option( 'editorialos_newsroom_db', 0 ) < EDITORIALOS_NEWSROOM_DB_VERSION ) {
			self::migrate();
			self::roles();
			update_option( 'editorialos_flush_rules', 1, false );
		}
		if ( ! wp_next_scheduled( 'editorialos_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'editorialos_daily' );
		}
		if ( ! wp_next_scheduled( 'editorialos_hourly' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'editorialos_hourly' );
		}
	}

	/** dbDelta keeps this idempotent; numbered steps for anything dbDelta cannot do. */
	public static function migrate() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$t = self::tables();

		dbDelta(
			"CREATE TABLE {$t['demo']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  profile varchar(32) NOT NULL,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY obj (object_type,object_id),
  KEY profile (profile)
) $c;"
		);
		dbDelta(
			"CREATE TABLE {$t['metrics']} (
  post_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  views int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (post_id,day),
  KEY day (day)
) $c;"
		);
		dbDelta(
			"CREATE TABLE {$t['live']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  headline varchar(255) NOT NULL DEFAULT '',
  body longtext NOT NULL,
  pinned tinyint(1) NOT NULL DEFAULT 0,
  verified tinyint(1) NOT NULL DEFAULT 0,
  kind varchar(20) NOT NULL DEFAULT 'update',
  media_id bigint(20) unsigned NOT NULL DEFAULT 0,
  video_url varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY post (post_id,created_at)
) $c;"
		);
		dbDelta(
			"CREATE TABLE {$t['activity']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(40) NOT NULL,
  note varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY post (post_id),
  KEY created (created_at)
) $c;"
		);
		dbDelta(
			"CREATE TABLE {$t['subs']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email varchar(190) NOT NULL,
  name varchar(120) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'pending',
  lists varchar(255) NOT NULL DEFAULT '',
  source varchar(60) NOT NULL DEFAULT '',
  token varchar(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  confirmed_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email (email),
  KEY status (status)
) $c;"
		);
		dbDelta(
			"CREATE TABLE {$t['notify']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  type varchar(40) NOT NULL,
  title varchar(255) NOT NULL,
  url varchar(500) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  is_read tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_read (user_id,is_read),
  KEY created (created_at)
) $c;"
		);
		dbDelta(
			"CREATE TABLE {$t['audit']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(60) NOT NULL,
  object varchar(120) NOT NULL DEFAULT '',
  details varchar(500) NOT NULL DEFAULT '',
  ip varchar(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created (created_at),
  KEY user (user_id)
) $c;"
		);
		dbDelta(
			"CREATE TABLE {$t['adev']} (
  ad_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (ad_id,day),
  KEY day (day)
) $c;"
		);
		dbDelta(
			"CREATE TABLE {$t['vstats']} (
  day date NOT NULL,
  dim varchar(16) NOT NULL,
  dkey varchar(100) NOT NULL,
  views int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,dim,dkey),
  KEY dim (dim,day)
) $c;"
		);
		/** Modules create their own tables here (dbDelta is loaded; $c is the charset collate). */
		do_action( 'editorialos_migrate', $c );
		update_option( 'editorialos_newsroom_db', EDITORIALOS_NEWSROOM_DB_VERSION, true );
	}

	/** Newsroom roles. Re-running only adds missing caps; it never strips caps someone granted. */
	public static function roles() {
		$all = array_keys( self::CAPS );
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( $all as $cap ) {
				$admin->add_cap( $cap );
			}
		}
		$editor = get_role( 'editor' );
		if ( $editor ) {
			foreach ( array( 'editorialos_publish_breaking', 'editorialos_run_live', 'editorialos_review', 'editorialos_approve', 'editorialos_assign', 'editorialos_view_analytics', 'editorialos_moderate', 'editorialos_send_push', 'editorialos_manage_data', 'editorialos_manage_media' ) as $cap ) {
				$editor->add_cap( $cap );
			}
		}

		$base_editor = $editor ? $editor->capabilities : array( 'read' => true );
		$base_author = get_role( 'author' ) ? get_role( 'author' )->capabilities : array( 'read' => true );
		$base_contrib = get_role( 'contributor' ) ? get_role( 'contributor' )->capabilities : array( 'read' => true );

		$desk   = array( 'editorialos_publish_breaking', 'editorialos_run_live', 'editorialos_review', 'editorialos_approve', 'editorialos_assign', 'editorialos_view_analytics', 'editorialos_moderate', 'editorialos_send_push', 'editorialos_manage_data' );
		$editor_caps = $base_editor;
		$roles = array(
			'editorialos_publication_admin' => array( 'Publication Administrator', $base_editor + array( 'list_users' => true, 'create_users' => true, 'edit_users' => true, 'promote_users' => true, 'edit_theme_options' => true ), $all ),
			'editorialos_editor_in_chief'   => array( 'Editor-in-Chief', $base_editor + array( 'list_users' => true ), array_diff( $all, array( 'editorialos_manage_demo' ) ) ),
			'editorialos_managing_editor'   => array( 'Managing Editor', $base_editor + array( 'list_users' => true ), array_merge( $desk, array( 'editorialos_manage_staff', 'editorialos_manage_templates' ) ) ),
			'editorialos_news_editor'       => array( 'News Editor', $editor_caps, $desk ),
			'editorialos_desk_editor'       => array( 'Section Editor', $editor_caps, $desk ),
			'editorialos_copy_editor'       => array( 'Copy Editor', $base_contrib + array( 'edit_others_posts' => true, 'edit_published_posts' => true, 'upload_files' => true ), array( 'editorialos_review' ) ),
			'editorialos_fact_checker'      => array( 'Fact Checker', $base_contrib + array( 'edit_others_posts' => true, 'edit_published_posts' => true ), array( 'editorialos_review' ) ),
			'editorialos_journalist'        => array( 'Journalist', $base_author, array( 'editorialos_run_live' ) ),
			'editorialos_reporter'          => array( 'Reporter', $base_author, array( 'editorialos_run_live' ) ),
			'editorialos_correspondent'     => array( 'Correspondent', $base_contrib + array( 'upload_files' => true ), array() ),
			'editorialos_photographer'      => array( 'Photographer', array( 'read' => true, 'upload_files' => true, 'edit_posts' => true ), array( 'editorialos_manage_media' ) ),
			'editorialos_video_editor'      => array( 'Video Editor', array( 'read' => true, 'upload_files' => true, 'edit_posts' => true ), array( 'editorialos_manage_media' ) ),
			'editorialos_social_manager'    => array( 'Social Media Manager', array( 'read' => true, 'edit_posts' => true ), array( 'editorialos_view_analytics', 'editorialos_send_push', 'editorialos_moderate' ) ),
			'editorialos_ad_manager'        => array( 'Advertising Manager', array( 'read' => true ), array( 'editorialos_manage_ads', 'editorialos_view_analytics' ) ),
			'editorialos_analyst'           => array( 'Analyst', array( 'read' => true ), array( 'editorialos_view_analytics' ) ),
			'editorialos_suspended'         => array( 'Suspended (Sumcoders Newsroom)', array(), array() ),
		);
		foreach ( $roles as $slug => $def ) {
			$role = get_role( $slug );
			if ( ! $role ) {
				add_role( $slug, $def[0], $def[1] );
				$role = get_role( $slug );
			}
			if ( ! $role ) {
				continue;
			}
			foreach ( $def[2] as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}
}
