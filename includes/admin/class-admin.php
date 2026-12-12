<?php
/**
 * Sumcoders Newsroom admin shell: one menu, a collapsible sidebar app, toasts, notification centre,
 * light/dark mode, confirmation dialogs, and the shared form helpers the pages use.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Homepage;
use EditorialOS\Newsroom\Market;
use EditorialOS\Newsroom\Notify;
use EditorialOS\Newsroom\Plugin;
use EditorialOS\Newsroom\Settings;
use EditorialOS\Newsroom\Audit;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const GROUPS = array(
		'newsroom' => 'Newsroom',
		'content'  => 'Content',
		'site'     => 'Site',
		'revenue'  => 'Audience & revenue',
		'insights' => 'Insights',
		'system'   => 'System',
	);

	/**
	 * slug => [title, capability, renderer (Class::method or a wp-admin URL), module ('' = always; 'a|b' = any of), group, dashicon]
	 */
	public static function pages() {
		static $pages = null;
		if ( null === $pages ) {
			$pages = (array) apply_filters( 'editorialos_admin_pages', self::base_pages() );
			if ( isset( $pages['editorialos-media'] ) ) {
				unset( $pages['upload.php'] ); // the newsroom's own Media Library replaces the plain link
			}
		}
		return $pages;
	}

	private static function base_pages() {
		return array(
			'editorialos'               => array( 'Overview', 'edit_posts', 'Pages_Newsroom::overview', '', 'newsroom', 'dashboard' ),
			'editorialos-newsroom'      => array( 'Newsroom', 'edit_posts', 'Pages_Newsroom::board', '', 'newsroom', 'layout' ),
			'editorialos-articles'      => array( 'All Articles', 'edit_posts', 'Pages_Articles::render', '', 'newsroom', 'media-document' ),
			'editorialos-compose'       => array( 'Add New', 'edit_posts', 'Pages_Compose::render', '', 'newsroom', 'plus-alt2' ),
			'editorialos-workflow'      => array( 'Editorial Workflow', 'edit_posts', 'Pages_Newsroom::workflow', '', 'newsroom', 'yes-alt' ),
			'editorialos-live'          => array( 'Live Coverage', 'editorialos_run_live', 'Pages_Desk::live', 'breaking', 'newsroom', 'controls-play' ),
			'editorialos-breaking'      => array( 'Breaking News', 'editorialos_publish_breaking', 'Pages_Desk::breaking', 'breaking', 'newsroom', 'warning' ),
			'editorialos-taxonomies'    => array( 'Categories & Topics', 'manage_categories', 'Pages_Content::taxonomies_render', '', 'content', 'category' ),
			'editorialos-staff'         => array( 'Authors & Staff', 'editorialos_manage_staff', 'Pages_Staff::render', '', 'content', 'groups' ),
			'upload.php'             => array( 'Media Library', 'upload_files', 'upload.php', '', 'content', 'format-gallery' ),
			'editorialos-homepage'      => array( 'Homepage Builder', 'editorialos_manage', 'Pages_Site::homepage', '', 'site', 'admin-home' ),
			'editorialos-templates'     => array( 'Frontend Templates', 'editorialos_manage_templates', 'Pages_Site::templates', '', 'site', 'admin-appearance' ),
			'editorialos-city'          => array( 'City Intelligence', 'editorialos_publish_breaking', 'Pages_Site::city', 'city|market', 'site', 'location-alt' ),
			'editorialos-ads'           => array( 'Advertisements', 'editorialos_manage_ads', 'Pages_Ads::render', 'ads', 'revenue', 'megaphone' ),
			'editorialos-subscribers'   => array( 'Subscribers', 'editorialos_manage_subscribers', 'Pages_Site::subscribers', 'newsletter', 'revenue', 'id' ),
			'editorialos-newsletters'   => array( 'Newsletters', 'editorialos_manage_newsletters', 'Pages_Site::newsletters', 'newsletter', 'revenue', 'email-alt' ),
			'editorialos-analytics'     => array( 'Analytics', 'editorialos_view_analytics', 'Pages_Insights::analytics', 'analytics', 'insights', 'chart-area' ),
			'editorialos-notifications' => array( 'Notifications', 'edit_posts', 'Pages_Insights::notifications', '', 'insights', 'bell' ),
			'editorialos-integrations'  => array( 'Integrations', 'editorialos_manage', 'Pages_Site::integrations', '', 'system', 'admin-plugins' ),
			'editorialos-network'       => array( 'Connected sites', 'manage_options', 'Pages_Network::render', '', 'system', 'networking' ),
			'editorialos-demo'          => array( 'Demo Manager', 'editorialos_manage_demo', 'Pages_Site::demo', '', 'system', 'database-import' ),
			'editorialos-settings'      => array( 'Settings', 'editorialos_manage', 'Pages_Settings::render', '', 'system', 'admin-settings' ),
			'editorialos-setup'         => array( 'Setup wizard', 'editorialos_manage', 'Pages_Setup::render', '', 'system', 'flag' ),
			'editorialos-help'          => array( 'Help & docs', 'edit_posts', 'Pages_Help::render', '', 'system', 'editor-help' ),
		);
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_editorialos_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'list_css' ) );
		add_action( 'admin_notices', array( __CLASS__, 'wp_notices' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'setup_dismiss' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 80 );
		Pages_Settings::init();
		Pages_Content::init();
		Pages_Compose::init();
		\EditorialOS\Newsroom\Articles::init();
	}

	public static function visible( array $p ) {
		if ( $p[3] ) {
			$any = false;
			foreach ( explode( '|', $p[3] ) as $m ) {
				$any = $any || Plugin::on( $m );
			}
			if ( ! $any ) {
				return false;
			}
		}
		return current_user_can( $p[1] );
	}

	private static function is_link( array $p ) {
		return str_ends_with( $p[2], '.php' );
	}

	public static function menu() {
		$unread = Notify::unread();
		add_menu_page( 'Sumcoders Newsroom', 'Sumcoders Newsroom' . ( $unread ? ' <span class="awaiting-mod count-' . (int) $unread . '"><span class="pending-count">' . (int) $unread . '</span></span>' : '' ), 'edit_posts', 'editorialos', array( __CLASS__, 'render' ), 'dashicons-megaphone', 58 );
		foreach ( self::pages() as $slug => $p ) {
			if ( $p[3] && ! self::visible( array( '', 'exist', '', $p[3] ) ) ) {
				continue;
			}
			if ( self::is_link( $p ) ) {
				add_submenu_page( 'editorialos', $p[0], $p[0], $p[1], $slug );
			} else {
				add_submenu_page( 'editorialos', $p[0] . ' — Sumcoders Newsroom', $p[0], $p[1], $slug, array( __CLASS__, 'render' ) );
			}
		}
	}

	public static function body_class( $classes ) {
		if ( ! self::on_editorialos_screen() ) {
			return $classes;
		}
		$page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- isset checked in on_editorialos_screen
		return $classes . ' editorialos-admin editorialos-page-' . $page;
	}

	private static function on_editorialos_screen() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return '' !== $page && isset( self::pages()[ $page ] );
	}

	/** "New story" and the unread count in the admin bar, on every screen. */
	public static function admin_bar( $bar ) {
		if ( ! current_user_can( 'edit_posts' ) || ! is_admin_bar_showing() ) {
			return;
		}
		$n = Notify::unread();
		$bar->add_node(
			array(
				'id'    => 'editorialos-notifications',
				'title' => '<span class="ab-icon dashicons dashicons-bell" style="margin-top:2px"></span><span class="ab-label">' . ( $n ? (int) $n : '' ) . '</span><span class="screen-reader-text">' . sprintf( '%d unread newsroom notifications', (int) $n ) . '</span>',
				'href'  => admin_url( 'admin.php?page=editorialos-notifications' ),
			)
		);
	}

	public static function assets( $hook ) {
		wp_register_style( 'editorialos-admin', EDITORIALOS_NEWSROOM_URL . 'assets/admin.css', array( 'dashicons' ), EDITORIALOS_NEWSROOM_VERSION );
		if ( ! self::on_editorialos_screen() ) {
			return;
		}
		wp_enqueue_style( 'editorialos-admin' );
		// Queued first, so the saved theme is applied before the charts read their colours.
		\EditorialOS\Newsroom\Assets::script( 'shell-theme' );
		wp_enqueue_script( 'editorialos-chart', EDITORIALOS_NEWSROOM_URL . 'assets/chart.js', array(), EDITORIALOS_NEWSROOM_VERSION, true );
		wp_enqueue_script( 'editorialos-admin', EDITORIALOS_NEWSROOM_URL . 'assets/admin.js', array( 'editorialos-chart' ), EDITORIALOS_NEWSROOM_VERSION, true );
		wp_localize_script(
			'editorialos-admin',
			'EditorialOSAdmin',
			array(
				'rest'  => esc_url_raw( rest_url( 'editorialos/v1/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'all'   => admin_url( 'admin.php?page=editorialos-notifications' ),
			)
		);
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'editorialos-compose' === $page ) {
			wp_enqueue_script( 'editorialos-compose', EDITORIALOS_NEWSROOM_URL . 'assets/compose.js', array( 'editorialos-admin' ), EDITORIALOS_NEWSROOM_VERSION, true );
		}
		if ( in_array( $page, array( 'editorialos-settings', 'editorialos-staff', 'editorialos-templates', 'editorialos-setup', 'editorialos-ads', 'editorialos-compose' ), true ) ) {
			wp_enqueue_media();
		}
		if ( 'editorialos' === $page ) {
			wp_enqueue_script( 'editorialos-dashboard', EDITORIALOS_NEWSROOM_URL . 'assets/dashboard.js', array( 'editorialos-admin' ), EDITORIALOS_NEWSROOM_VERSION, true );
		}
		if ( 'editorialos-live' === $page ) {
			wp_enqueue_editor();
		}
	}

	public static function list_css() {
			\EditorialOS\Newsroom\Assets::style( 'admin-lists' );
	}

	/* ------------------------------------------------------------------ Toasts */

	/** Queue a message for the next screen this user sees. */
	public static function toast( $type, $msg ) {
		$key  = 'editorialos_toast_' . get_current_user_id();
		$list = get_transient( $key );
		$list = is_array( $list ) ? $list : array();
		$list[] = array( in_array( $type, array( 'success', 'error', 'warn', 'info' ), true ) ? $type : 'info', (string) $msg );
		set_transient( $key, array_slice( $list, -5 ), 5 * MINUTE_IN_SECONDS );
	}

	private static function take_toasts() {
		$uid  = get_current_user_id();
		$list = get_transient( 'editorialos_toast_' . $uid );
		$list = is_array( $list ) ? $list : array();
		delete_transient( 'editorialos_toast_' . $uid );
		$demo = get_transient( 'editorialos_demo_msg_' . $uid );
		if ( $demo ) {
			delete_transient( 'editorialos_demo_msg_' . $uid );
			$list[] = $demo;
		}
		$legacy = array(
			'saved'   => array( 'success', 'Saved.' ),
			'deleted' => array( 'success', 'Deleted.' ),
			'reset'   => array( 'success', 'Layout reset to the template’s default.' ),
			'bad'     => array( 'error', 'That could not be saved — the data was not valid.' ),
		);
		$key = isset( $_GET['editorialos_msg'] ) ? sanitize_key( wp_unslash( $_GET['editorialos_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $legacy[ $key ] ) ) {
			$list[] = $legacy[ $key ];
		}
		return $list;
	}

	/** Outside the Sumcoders Newsroom screens (e.g. back on the story editor after a workflow action) toasts show as WordPress notices. */
	public static function wp_notices() {
		if ( self::on_editorialos_screen() ) {
			return;
		}
		foreach ( self::take_toasts() as $t ) {
			$cls = array( 'success' => 'success', 'error' => 'error', 'warn' => 'warning' )[ $t[0] ] ?? 'info';
			printf( '<div class="notice notice-%s is-dismissible fna-wp"><p><strong>Sumcoders Newsroom:</strong> %s</p></div>', esc_attr( $cls ), esc_html( $t[1] ) );
		}
	}

	/** Until the wizard is finished or dismissed, remind people who can configure Sumcoders Newsroom. */
	public static function setup_notice() {
		if ( get_option( 'editorialos_setup_done' ) || ! current_user_can( 'editorialos_manage' ) || get_user_meta( get_current_user_id(), 'editorialos_setup_dismissed', true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return; // only the Dashboard and Plugins screens; our own pages use setup_card
		}
		$dismiss = wp_nonce_url( add_query_arg( 'editorialos_setup_dismiss', 1 ), 'editorialos_setup_dismiss' );
		echo '<div class="notice notice-info fna-wp"><p><strong>Welcome to Sumcoders Newsroom.</strong> A five-minute setup wizard walks you through your publication’s name and look, the features you need, the newsroom rules and the newsletter.</p><p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=editorialos-setup' ) ) . '">Start the setup wizard</a> <a href="' . esc_url( $dismiss ) . '">Not now</a></p></div>';
	}

	/** The setup reminder as a card inside Sumcoders Newsroom pages. */
	private static function setup_card( $page ) {
		if ( 'editorialos-setup' === $page || 'editorialos-compose' === $page || get_option( 'editorialos_setup_done' ) || ! current_user_can( 'editorialos_manage' ) || get_user_meta( get_current_user_id(), 'editorialos_setup_dismissed', true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( add_query_arg( 'editorialos_setup_dismiss', 1 ), 'editorialos_setup_dismiss' );
		echo '<section class="fna-welcome" role="region" aria-label="Set up Sumcoders Newsroom"><span class="fna-welcome__icon dashicons dashicons-flag" aria-hidden="true"></span><div class="fna-welcome__text"><strong>Welcome to Sumcoders Newsroom.</strong><p>A five-minute setup wizard walks you through your publication’s name and look, the features you need, the newsroom rules and the newsletter.</p></div><div class="fna-welcome__actions"><a class="fna-btn fna-btn--accent" href="' . esc_url( admin_url( 'admin.php?page=editorialos-setup' ) ) . '">Start the setup wizard</a><a class="fna-btn fna-btn--ghost" href="' . esc_url( $dismiss ) . '">Not now</a></div></section>';
	}

	public static function setup_dismiss() {
		if ( isset( $_GET['editorialos_setup_dismiss'] ) && check_admin_referer( 'editorialos_setup_dismiss' ) ) {
			update_user_meta( get_current_user_id(), 'editorialos_setup_dismissed', 1 );
			wp_safe_redirect( remove_query_arg( array( 'editorialos_setup_dismiss', '_wpnonce' ) ) );
			exit;
		}
	}

	/* ------------------------------------------------------------------ Shell */

	private static function current() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'editorialos'; // phpcs:ignore WordPress.Security.NonceVerification
		return isset( self::pages()[ $page ] ) ? $page : 'editorialos';
	}

	public static function render() {
		$page = self::current();
		$def  = self::pages()[ $page ];
		if ( ! self::visible( $def ) ) {
			wp_die( esc_html__( 'You do not have access to this page, or its module is switched off.', 'sumcoders-newsroom' ), 403 );
		}
		$name   = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
		$user   = wp_get_current_user();
		$unread = Notify::unread();

		echo '<div class="fna" id="fna"' . ( 'editorialos-compose' === $page ? ' data-collapsed="1"' : '' ) . '>';

		// Sidebar: brand, new-story button, jump-to search, collapsible groups with live counts, user card.
		$counts = self::nav_counts();
		$roles  = wp_roles()->role_names;
		$role   = $user->roles ? translate_user_role( $roles[ $user->roles[0] ] ?? $user->roles[0] ) : '';
		echo '<aside class="fna-side" id="fna-side" aria-label="Sumcoders Newsroom"><div class="fna-side-top"><a class="fna-brand" href="' . esc_url( admin_url( 'admin.php?page=editorialos' ) ) . '"><span class="fna-logo" aria-hidden="true">S</span><span class="fna-brand-txt"><strong>Sumcoders Newsroom</strong><span>' . esc_html( $name ) . '</span></span></a>';
		echo '<button type="button" class="fna-side-pin" data-fna-collapse aria-expanded="true" title="Collapse menu"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><span class="screen-reader-text">Collapse menu</span></button></div>';
		if ( current_user_can( 'edit_posts' ) ) {
			echo '<a class="fna-side-new" href="' . esc_url( admin_url( 'post-new.php' ) ) . '" data-tip="New story"><span class="dashicons dashicons-edit" aria-hidden="true"></span><span class="fna-nav-label">New story</span><kbd class="fna-nav-label">N</kbd></a>';
		}
		echo '<div class="fna-side-search"><span class="dashicons dashicons-search" aria-hidden="true"></span><input type="search" placeholder="Jump to…" aria-label="Find a Sumcoders Newsroom page" data-fna-navsearch><kbd>/</kbd></div>';
		echo '<nav class="fna-nav" data-fna-nav>';
		foreach ( self::GROUPS as $g => $glabel ) {
			$items  = '';
			$has_on = false;
			foreach ( self::pages() as $slug => $p ) {
				if ( $p[4] !== $g || ! self::visible( $p ) ) {
					continue;
				}
				$url    = self::is_link( $p ) ? admin_url( $p[2] ) : admin_url( 'admin.php?page=' . $slug );
				$active = $slug === $page;
				$has_on = $has_on || $active;
				$n      = $counts[ $slug ] ?? array( 0, '' );
				$badge  = $n[0] ? '<em class="fna-count' . ( $n[1] ? ' fna-count--' . esc_attr( $n[1] ) : '' ) . '" data-count-for="' . esc_attr( $slug ) . '">' . (int) $n[0] . '</em>' : '';
				$items .= sprintf( '<a href="%s" class="%s"%s data-tip="%s" data-label="%s"><span class="dashicons dashicons-%s" aria-hidden="true"></span><span class="fna-nav-label">%s</span>%s</a>', esc_url( $url ), $active ? 'is-active' : '', $active ? ' aria-current="page"' : '', esc_attr( $p[0] ), esc_attr( strtolower( $p[0] . ' ' . $glabel ) ), esc_attr( $p[5] ), esc_html( $p[0] ), $badge );
			}
			if ( $items ) {
				echo '<div class="fna-nav-group' . ( $has_on ? ' has-active' : '' ) . '" data-group="' . esc_attr( $g ) . '"><button type="button" class="fna-nav-head" aria-expanded="true"><span>' . esc_html( $glabel ) . '</span><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button><div class="fna-nav-items">' . $items . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above
			}
		}
		echo '<p class="fna-nav-empty" hidden>No page matches.</p></nav>';
		echo '<div class="fna-side-foot"><a class="fna-side-user" href="' . esc_url( admin_url( 'profile.php' ) ) . '" data-tip="' . esc_attr( $user->display_name ) . '">' . get_avatar( $user->ID, 32 ) . '<span class="fna-nav-label"><strong>' . esc_html( $user->display_name ) . '</strong><small>' . esc_html( $role ) . '</small></span></a><div class="fna-side-tools fna-nav-label"><a href="' . esc_url( home_url( '/' ) ) . '" target="_blank" rel="noopener" title="View site"><span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text">View site</span></a><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-help' ) ) . '" title="Help & docs"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span><span class="screen-reader-text">Help</span></a></div></div></aside>'; // phpcs:ignore WordPress.Security.EscapeOutput -- get_avatar
		echo '<div class="fna-side-scrim" data-fna-scrim hidden></div>';

		// Top bar.
		echo '<div class="fna-body"><header class="fna-top"><button type="button" class="fna-icon-btn fna-menu-btn" data-fna-collapse aria-label="Toggle menu"><span class="dashicons dashicons-menu" aria-hidden="true"></span></button><div class="fna-crumb"><span>' . esc_html( self::GROUPS[ $def[4] ] ) . '</span> / <strong>' . esc_html( $def[0] ) . '</strong></div><div class="fna-top-tools">';
		if ( current_user_can( 'edit_posts' ) ) {
			echo '<a class="fna-btn fna-btn--accent fna-btn--sm" href="' . esc_url( admin_url( 'post-new.php' ) ) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> New story</a>';
		}
		echo '<a class="fna-icon-btn" href="' . esc_url( home_url( '/' ) ) . '" target="_blank" rel="noopener" title="View site"><span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text">View site</span></a>';
		echo '<button type="button" class="fna-icon-btn" data-fna-theme aria-pressed="false" title="Light / dark mode"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span><span class="screen-reader-text">Switch light / dark mode</span></button>';
		echo '<div class="fna-pop" data-fna-notify><button type="button" class="fna-icon-btn" aria-expanded="false" aria-haspopup="true" title="Notifications"><span class="dashicons dashicons-bell" aria-hidden="true"></span><em class="fna-dot-count"' . ( $unread ? '' : ' hidden' ) . '>' . (int) $unread . '</em><span class="screen-reader-text">Notifications</span></button><div class="fna-pop-panel" hidden><div class="fna-pop-head"><strong>Notifications</strong><button type="button" class="fna-link" data-fna-readall>Mark all read</button></div><ul class="fna-pop-list"><li class="fna-muted">Loading…</li></ul><a class="fna-pop-foot" href="' . esc_url( admin_url( 'admin.php?page=editorialos-notifications' ) ) . '">See all notifications</a></div></div>';
		echo '<div class="fna-pop" data-fna-user><button type="button" class="fna-user-btn" aria-expanded="false" aria-haspopup="true">' . get_avatar( $user->ID, 28 ) . '<span>' . esc_html( $user->display_name ) . '</span></button><div class="fna-pop-panel fna-pop-panel--menu" hidden><a href="' . esc_url( admin_url( 'profile.php' ) ) . '">Your profile</a><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-workflow' ) ) . '">Your assignments</a><a href="' . esc_url( wp_logout_url() ) . '">Log out</a></div></div>';
		echo '</div></header><main class="fna-main">';

		$toasts = self::take_toasts();
		echo '<div class="fna-toasts" aria-live="polite">';
		foreach ( $toasts as $t ) {
			printf( '<div class="fna-toast fna-toast--%s" role="status"><span>%s</span><button type="button" class="fna-toast-x" aria-label="Dismiss">×</button></div>', esc_attr( $t[0] ), esc_html( $t[1] ) );
		}
		echo '</div>';

		self::setup_card( $page );
		list( $class, $method ) = explode( '::', $def[2] );
		call_user_func( array( __NAMESPACE__ . '\\' . $class, $method ) );
		echo '</main></div>';
		echo '<dialog class="fna-modal" id="fna-confirm"><form method="dialog"><h2>Please confirm</h2><p data-msg></p><div class="fna-modal-btns"><button class="fna-btn" value="cancel">Cancel</button><button class="fna-btn fna-btn--danger" value="ok" data-ok>Continue</button></div></form></dialog>';
		echo '</div>';
	}

	/** Live counts beside sidebar items: slug => [count, tone]. Cached for a minute. */
	private static function nav_counts() {
		$uid = get_current_user_id();
		$key = 'editorialos_navc_' . $uid;
		$c   = get_transient( $key );
		if ( false === $c ) {
			$c     = array();
			$queue = 0;
			foreach ( get_posts( array( 'post_type' => \EditorialOS\Newsroom\Content::story_types(), 'post_status' => 'pending', 'posts_per_page' => 200, 'no_found_rows' => true ) ) as $p ) {
				$queue += in_array( \EditorialOS\Newsroom\Workflow::state( $p ), array( 'pending', 'review' ), true ) ? 1 : 0;
			}
			if ( $queue && ( current_user_can( 'editorialos_approve' ) || current_user_can( 'editorialos_review' ) ) ) {
				$c['editorialos-workflow'] = array( $queue, 'warn' );
			}
			if ( Plugin::on( 'breaking' ) ) {
				$live = count( \EditorialOS\Newsroom\Live::running( 20 ) );
				$brk  = count( \EditorialOS\Newsroom\Live::breaking( 20 ) );
				if ( $live ) {
					$c['editorialos-live'] = array( $live, 'live' );
				}
				if ( $brk ) {
					$c['editorialos-breaking'] = array( $brk, 'live' );
				}
			}
			$mine = get_posts( array( 'post_type' => \EditorialOS\Newsroom\Content::story_types(), 'post_status' => array( 'draft', 'pending' ), 'posts_per_page' => 100, 'fields' => 'ids', 'no_found_rows' => true, 'meta_query' => array( array( 'key' => '_editorialos_assignee', 'value' => (string) $uid ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			if ( $mine ) {
				$c['editorialos-newsroom'] = array( count( $mine ), '' );
			}
			set_transient( $key, $c, MINUTE_IN_SECONDS );
		}
		$unread = Notify::unread();
		if ( $unread ) {
			$c['editorialos-notifications'] = array( $unread, 'accent' );
		}
		if ( current_user_can( 'edit_others_posts' ) && method_exists( '\\EditorialOS\\Newsroom\\Sitepages', 'unread_count' ) ) {
			$inbox = (int) \EditorialOS\Newsroom\Sitepages::unread_count();
			if ( $inbox ) {
				$c['editorialos-messages'] = array( $inbox, 'accent' );
			}
		}
		return $c;
	}

	/* ------------------------------------------------------------------ UI helpers for pages */

	public static function head( $title, $desc = '', $actions = '' ) {
		echo '<div class="fna-head"><div><h1>' . esc_html( $title ) . '</h1>' . ( $desc ? '<p>' . wp_kses_post( $desc ) . '</p>' : '' ) . '</div>' . ( $actions ? '<div class="fna-actions">' . $actions . '</div>' : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $actions is built by callers from escaped parts
	}

	public static function stat( $label, $value, $url = '', $sub = '' ) {
		$inner = '<span>' . esc_html( $label ) . '</span><strong>' . esc_html( is_numeric( $value ) ? number_format_i18n( (float) $value ) : (string) $value ) . '</strong>' . ( $sub ? '<small>' . esc_html( $sub ) . '</small>' : '' );
		if ( $url ) {
			echo '<a class="fna-stat" href="' . esc_url( $url ) . '">' . $inner . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
		} else {
			echo '<div class="fna-stat">' . $inner . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	public static function form_open( $section, $extra = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $extra . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $extra is a literal from the calling page
		echo '<input type="hidden" name="action" value="editorialos_save"><input type="hidden" name="section" value="' . esc_attr( $section ) . '">';
		wp_nonce_field( 'editorialos_save_' . $section );
	}

	/** A post form to any admin-post action, with its nonce. */
	public static function action_form( $action, $nonce, array $hidden = array(), $extra = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $extra . '><input type="hidden" name="action" value="' . esc_attr( $action ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput
		foreach ( $hidden as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		wp_nonce_field( $nonce );
	}

	public static function pager( $total, $per, $paged, array $args ) {
		$pages = (int) ceil( $total / max( 1, $per ) );
		if ( $pages < 2 ) {
			return;
		}
		echo '<nav class="fna-pager" aria-label="Pages">';
		$show = array_unique( array_filter( array( 1, $paged - 2, $paged - 1, $paged, $paged + 1, $paged + 2, $pages ), static fn( $i ) => $i >= 1 && $i <= $pages ) );
		sort( $show );
		$prev = 0;
		foreach ( $show as $i ) {
			if ( $prev && $i > $prev + 1 ) {
				echo '<span>…</span>';
			}
			printf( '<a class="%s" href="%s"%s>%d</a>', $i === $paged ? 'is-active' : '', esc_url( add_query_arg( array_merge( $args, array( 'paged' => $i ) ), admin_url( 'admin.php' ) ) ), $i === $paged ? ' aria-current="page"' : '', (int) $i );
			$prev = $i;
		}
		echo '</nav>';
	}

	/** <select> of staff who hold a capability. */
	public static function user_select( $name, $selected = 0, $cap = 'edit_posts', $empty = '—', $attrs = '' ) {
		echo '<select name="' . esc_attr( $name ) . '" ' . $attrs . '><option value="">' . esc_html( $empty ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput
		foreach ( get_users( array( 'orderby' => 'display_name', 'number' => 300, 'role__not_in' => array( 'subscriber', 'editorialos_suspended' ) ) ) as $u ) {
			if ( user_can( $u, $cap ) ) {
				printf( '<option value="%d" %s>%s</option>', (int) $u->ID, selected( (int) $selected, (int) $u->ID, false ), esc_html( $u->display_name ) );
			}
		}
		echo '</select>';
	}

	public static function cat_select( $name, $selected = 0, $empty = 'All categories', $attrs = '' ) {
		wp_dropdown_categories(
			array(
				'name'            => $name,
				'selected'        => (int) $selected,
				'show_option_all' => $empty,
				'hide_empty'      => false,
				'hierarchical'    => true,
				'orderby'         => 'name',
				'class'           => '',
			)
		);
	}

	public static function state_badge( $state ) {
		$tone = array( 'draft' => 'off', 'pending' => 'info', 'review' => 'info', 'approved' => 'ok', 'scheduled' => 'info', 'published' => 'ok', 'rejected' => 'bad', 'archived' => 'off' );
		return '<span class="fna-badge fna-badge--' . esc_attr( $tone[ $state ] ?? 'off' ) . '">' . esc_html( \EditorialOS\Newsroom\Workflow::STATES[ $state ] ?? $state ) . '</span>';
	}

	/** Data for a chart.js line/bar chart, drawn by admin.js. */
	public static function chart( $id, $type, array $labels, array $series, $label = '' ) {
		echo '<div class="fna-chart"><canvas id="' . esc_attr( $id ) . '" role="img" aria-label="' . esc_attr( $label ) . '"></canvas>';
		wp_print_inline_script_tag( wp_json_encode( array( 'type' => $type, 'labels' => array_values( $labels ), 'series' => $series ), JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/json', 'data-fna-chart' => $id ) );
		echo '</div>';
	}

	/** Settings fields for one schema group. */
	public static function fields( $group, array $only = array() ) {
		foreach ( Settings::schema() as $key => $def ) {
			if ( $only ? ! in_array( $key, $only, true ) : $def[2] !== $group ) {
				continue;
			}
			$val = Settings::get( $key );
			$id  = 'fn-' . $key;
			echo '<div class="fna-row"><label for="' . esc_attr( $id ) . '">' . esc_html( $def[3] ) . '</label><div>';
			switch ( $def[0] ) {
				case 'bool':
					echo '<label class="fna-switch"><input type="hidden" name="s[' . esc_attr( $key ) . ']" value="0"><input type="checkbox" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="1" ' . checked( (bool) $val, true, false ) . '><span></span></label>';
					break;
				case 'textarea':
					echo '<textarea id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" rows="3">' . esc_textarea( (string) $val ) . '</textarea>';
					break;
				case 'html':
					echo '<textarea id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" rows="4" class="fna-code" spellcheck="false">' . esc_textarea( (string) $val ) . '</textarea>';
					break;
				case 'select':
					echo '<select id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']">';
					foreach ( $def[4] as $k => $label ) {
						printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $val, $k, false ), esc_html( $label ) );
					}
					echo '</select>';
					break;
				case 'list':
					echo '<input type="hidden" name="s[' . esc_attr( $key ) . '][]" value=""><div class="fna-chips">';
					foreach ( $def[4] as $k => $label ) {
						printf( '<label class="fna-chip"><input type="checkbox" name="s[%s][]" value="%s" %s> %s</label>', esc_attr( $key ), esc_attr( $k ), checked( in_array( $k, (array) $val, true ), true, false ), esc_html( $label ) );
					}
					echo '</div>';
					break;
				case 'secret':
					echo '<input type="password" autocomplete="new-password" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="" placeholder="' . esc_attr( $val ? 'Saved — type a new one to replace it' : 'Not set' ) . '">';
					if ( $val ) {
						echo ' <label class="fna-check"><input type="checkbox" name="s[' . esc_attr( $key ) . ']" value="__clear__"> Remove</label>';
					}
					break;
				case 'color':
					echo '<input type="color" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $val ) . '"> <code>' . esc_html( (string) $val ) . '</code>';
					break;
				case 'int':
					if ( str_starts_with( $key, 'brand_logo' ) ) {
						$img = $val ? wp_get_attachment_image_url( (int) $val, 'medium' ) : '';
						echo '<div class="fna-media" data-media><input type="hidden" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="' . (int) $val . '"><span class="fna-media-preview">' . ( $img ? '<img src="' . esc_url( $img ) . '" alt="">' : 'No image' ) . '</span><button type="button" class="fna-btn" data-media-pick>Choose…</button><button type="button" class="fna-link" data-media-clear' . ( $val ? '' : ' hidden' ) . '>Remove</button></div>';
					} elseif ( 'flash_until' === $key ) {
						echo '<input type="hidden" name="s[flash_until]" value="' . (int) $val . '"><span class="fna-muted">' . ( $val ? esc_html( wp_date( 'j M Y H:i', (int) $val ) ) : 'No expiry' ) . ' — set on the Breaking News page.</span>';
					} else {
						echo '<input type="number" min="0" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="' . (int) $val . '">';
					}
					break;
				default:
					echo '<input type="' . ( 'url' === $def[0] ? 'url' : 'text' ) . '" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $val ) . '">';
			}
			echo '</div></div>';
		}
	}

	/* ------------------------------------------------------------------ Save */

	/** Settings groups and who may change them. */
	public static function group_cap( $group ) {
		$caps = array(
			'ads'        => 'editorialos_manage_ads',
			'newsletter' => 'editorialos_manage_newsletters',
			'breaking'   => 'editorialos_publish_breaking',
			'home'       => 'editorialos_manage_templates',
			'layout'     => 'editorialos_manage_templates',
			'brand'      => 'editorialos_manage',
			'account'    => 'editorialos_manage',
			'uninstall'  => 'activate_plugins',
		);
		return (string) apply_filters( 'editorialos_settings_group_cap', $caps[ $group ] ?? 'editorialos_manage', $group );
	}

	public static function save() {
		$section = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : '';
		check_admin_referer( 'editorialos_save_' . $section );
		$back = wp_get_referer() ? remove_query_arg( 'editorialos_msg', wp_get_referer() ) : admin_url( 'admin.php?page=editorialos' );
		switch ( $section ) {
			case 'template':
				self::need( 'editorialos_manage_templates' );
				Settings::update( array( 'home_template' => isset( $_POST['home_template'] ) ? sanitize_key( wp_unslash( $_POST['home_template'] ) ) : '' ) );
				Audit::log( 'template_changed', (string) Settings::get( 'home_template' ) );
				self::toast( 'success', 'Homepage template is now ' . Homepage::TEMPLATES[ Settings::get( 'home_template' ) ][0] . '.' );
				break;
			case 'homepage':
				self::need( 'editorialos_manage' );
				$tpl = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : '';
				if ( ! empty( $_POST['reset'] ) ) {
					Homepage::reset( $tpl );
					self::toast( 'success', 'Layout reset to the template’s default.' );
					break;
				}
				$raw  = isset( $_POST['sections'] ) ? wp_unslash( $_POST['sections'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- JSON, cleaned per field in Homepage::clean_section
				$list = map_deep( json_decode( (string) $raw, true ), static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
				if ( is_array( $list ) && false !== Homepage::save( $tpl, $list ) ) {
					Audit::log( 'homepage_saved', $tpl, count( $list ) . ' sections' );
					self::toast( 'success', 'Homepage layout saved.' );
					if ( ! empty( $_POST['preview'] ) ) {
						$back = add_query_arg( 'fna_preview', $tpl, $back );
					}
				} else {
					self::toast( 'error', 'The layout could not be saved — the data was not valid.' );
				}
				break;
			case 'market':
				self::need( 'editorialos_publish_breaking' );
				$raw  = isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- JSON, cleaned in Market::clean
				$list = map_deep( json_decode( (string) $raw, true ), static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
				if ( is_array( $list ) ) {
					Market::save( $list );
					self::toast( 'success', 'Market data saved.' );
				} else {
					self::toast( 'error', 'The market data was not valid.' );
				}
				break;
			case 'settings':
				$tab = isset( $_POST['tab'] ) ? sanitize_text_field( wp_unslash( $_POST['tab'] ) ) : '';
				$in  = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Settings::clean per field
				$groups = array_filter( array_map( 'sanitize_key', explode( ',', $tab ) ) );
				$ok     = array();
				foreach ( $groups as $g ) {
					self::need( self::group_cap( $g ) );
				}
				foreach ( Settings::schema() as $key => $def ) {
					if ( in_array( $def[2], $groups, true ) && array_key_exists( $key, $in ) ) {
						$v = $in[ $key ];
						if ( 'list' === $def[0] ) {
							$v = array_values( array_filter( (array) $v, 'strlen' ) );
						} elseif ( 'bool' === $def[0] && is_array( $v ) ) {
							$v = end( $v );
						}
						$ok[ $key ] = $v;
					}
				}
				Settings::update( $ok );
				Audit::log( 'settings_saved', implode( ',', $groups ), implode( ', ', array_keys( $ok ) ) );
				self::toast( 'success', 'Settings saved.' );
				break;
			case 'setup':
				self::need( 'editorialos_manage' );
				$in   = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Settings::clean per field
				$keys = Pages_Setup::keys();
				$ok   = array_intersect_key( $in, array_flip( $keys ) );
				if ( isset( $_POST['on'] ) || ! empty( $_POST['modules_sent'] ) ) {
					$on              = isset( $_POST['on'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['on'] ) ) : array();
					$ok['modules_off'] = array_values( array_diff( array_keys( Plugin::modules() ), $on ) );
				}
				Settings::update( $ok );
				if ( ! empty( $_POST['account_page'] ) && ! Settings::get( 'account_page' ) && current_user_can( 'publish_pages' ) ) {
					$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'My account', 'post_name' => 'account', 'post_content' => '<!-- wp:shortcode -->[editorialos_account]<!-- /wp:shortcode -->' ) );
					if ( ! is_wp_error( $id ) ) {
						Settings::update( array( 'account_page' => $id ) );
					}
				}
				update_option( 'editorialos_setup_done', time(), false );
				Audit::log( 'setup_completed', '', implode( ', ', array_keys( $ok ) ) );
				self::toast( 'success', 'Setup saved. Your publication is ready — every choice can be changed later under Settings.' );
				$back = admin_url( 'admin.php?page=editorialos' );
				break;
			case 'modules':
				self::need( 'editorialos_manage' );
				$on  = isset( $_POST['on'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['on'] ) ) : array();
				$off = array_values( array_diff( array_keys( Plugin::modules() ), $on ) );
				Settings::update( array( 'modules_off' => $off ) );
				Audit::log( 'modules_saved', '', $off ? 'off: ' . implode( ', ', $off ) : 'all on' );
				self::toast( 'success', 'Modules saved.' );
				break;
			default:
				/* A module's own form: it checks its capability, saves and sets a toast; returning a URL changes the redirect. */
				if ( has_filter( 'editorialos_save_' . $section ) ) {
					$to   = apply_filters( 'editorialos_save_' . $section, null );
					$back = is_string( $to ) && $to ? $to : $back;
					break;
				}
				wp_die( esc_html__( 'Unknown form.', 'sumcoders-newsroom' ), 400 );
		}
		wp_safe_redirect( $back );
		exit;
	}

	public static function need( $cap ) {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
	}
}
