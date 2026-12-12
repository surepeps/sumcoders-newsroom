<?php
/**
 * Settings centre: every settings group, modules, import/export and the audit log.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Audit;
use EditorialOS\Newsroom\Homepage;
use EditorialOS\Newsroom\Market;
use EditorialOS\Newsroom\Plugin;
use EditorialOS\Newsroom\Seo;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Pages_Settings {

	const TABS = array(
		'brand'       => 'Brand',
		'layout'      => 'Header & footer',
		'social'      => 'Social',
		'article'     => 'Articles',
		'breaking'    => 'Breaking',
		'paywall'     => 'Premium',
		'newsroom'    => 'Newsroom',
		'performance' => 'Performance',
		'security'    => 'Security',
		'modules'     => 'Modules',
		'tools'       => 'Import / export',
		'audit'       => 'Audit log',
	);

	const EXPORT_VERSION = 1;

	public static function init() {
		add_action( 'admin_post_editorialos_settings_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_editorialos_settings_import', array( __CLASS__, 'import' ) );
	}

	/** Tabs, extensible with editorialos_settings_tabs (insert before Modules). */
	public static function tabs() {
		$base  = self::TABS;
		$extra = (array) apply_filters( 'editorialos_settings_tabs', array() );
		$pos   = array_search( 'modules', array_keys( $base ), true );
		return array_slice( $base, 0, $pos, true ) + $extra + array_slice( $base, $pos, null, true );
	}

	public static function render() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'brand'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs = self::tabs();
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'brand';
		Admin::head( 'Settings', 'How the publication looks and behaves. Changes apply straight away.' );
		echo '<nav class="fna-subtabs">';
		foreach ( $tabs as $k => $label ) {
			if ( ( 'paywall' === $k && ! Plugin::on( 'paywall' ) ) || ( 'breaking' === $k && ! Plugin::on( 'breaking' ) ) ) {
				continue;
			}
			printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=' . $k ) ), $k === $tab ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		if ( 'modules' === $tab ) {
			self::modules();
			return;
		}
		if ( 'tools' === $tab ) {
			self::tools();
			return;
		}
		if ( 'audit' === $tab ) {
			self::audit();
			return;
		}
		echo '<section class="fna-card">';
		if ( 'brand' === $tab ) {
			echo '<div class="fna-notice fna-notice--info">The browser-tab icon (favicon) is the WordPress Site Icon: <a href="' . esc_url( admin_url( 'customize.php?autofocus[section]=title_tagline' ) ) . '">set it in the Customizer</a>.</div>';
		}
		if ( 'security' === $tab ) {
			echo '<div class="fna-notice fna-notice--info">These switches harden WordPress itself. Keep WordPress, themes and plugins updated, use strong passwords and two-factor login for every staff account.</div>';
		}
		if ( 'newsroom' === $tab ) {
			echo '<p class="fna-muted">Roles and what they can do are listed under <a href="' . esc_url( admin_url( 'admin.php?page=editorialos-staff' ) ) . '">Authors & staff</a>. Departments are used to group staff.</p>';
		}
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		Admin::fields( $tab );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save settings</button></div></form></section>';
		if ( 'newsroom' === $tab ) {
			self::roles_table();
		}
		if ( 'article' === $tab ) {
			$seo = Seo::seo_plugin();
			echo '<div class="fna-notice fna-notice--' . ( $seo ? 'ok' : 'info' ) . '">' . ( $seo ? esc_html( $seo ) . ' is active, so Sumcoders Newsroom leaves meta tags and schema to it; the SEO fields on stories are not used.' : ( Plugin::on( 'seo' ) ? 'No SEO plugin is active: Sumcoders Newsroom prints the meta description, Open Graph, Twitter card and NewsArticle schema, using each story’s SEO fields when they are filled in.' : 'The SEO fallback module is off.' ) ) . '</div>';
		}
	}

	private static function roles_table() {
		$caps = \EditorialOS\Newsroom\Install::CAPS;
		echo '<section class="fna-card"><h2>Roles</h2><div class="fna-table-wrap"><table class="fna-table fna-roles"><thead><tr><th>Role</th><th>Publish</th>';
		foreach ( array( 'editorialos_review' => 'Review', 'editorialos_approve' => 'Approve', 'editorialos_assign' => 'Assign', 'editorialos_publish_breaking' => 'Breaking', 'editorialos_run_live' => 'Live', 'editorialos_manage_staff' => 'Staff', 'editorialos_manage_ads' => 'Ads', 'editorialos_view_analytics' => 'Analytics', 'editorialos_manage' => 'Settings' ) as $c => $l ) {
			echo '<th title="' . esc_attr( $caps[ $c ] ?? $c ) . '">' . esc_html( $l ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( wp_roles()->roles as $slug => $r ) {
			if ( 'subscriber' === $slug || ( empty( $r['capabilities']['edit_posts'] ) && ! str_starts_with( $slug, 'fn_' ) ) ) {
				continue;
			}
			$has = static fn( $c ) => ! empty( $r['capabilities'][ $c ] ) ? '<span class="fna-yes" aria-label="yes">✓</span>' : '<span class="fna-no" aria-label="no">·</span>';
			echo '<tr><td>' . esc_html( translate_user_role( $r['name'] ) ) . '</td><td>' . $has( 'publish_posts' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			foreach ( array( 'editorialos_review', 'editorialos_approve', 'editorialos_assign', 'editorialos_publish_breaking', 'editorialos_run_live', 'editorialos_manage_staff', 'editorialos_manage_ads', 'editorialos_view_analytics', 'editorialos_manage' ) as $c ) {
				echo '<td>' . $has( $c ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tr>';
		}
		echo '</tbody></table></div></section>';
	}

	private static function modules() {
		$off = (array) Settings::get( 'modules_off', array() );
		echo '<p class="fna-muted">Switch off what this publication does not use. A switched-off module hides its screens and front-end output; its data is kept.</p>';
		Admin::form_open( 'modules' );
		echo '<div class="fna-modules">';
		foreach ( Plugin::modules() as $k => $m ) {
			printf(
				'<label class="fna-module"><span class="fna-switch"><input type="checkbox" name="on[]" value="%1$s" %2$s><span></span></span><span><strong>%3$s</strong><em>%4$s</em></span></label>',
				esc_attr( $k ),
				checked( ! in_array( $k, $off, true ), true, false ),
				esc_html( $m['label'] ),
				esc_html( $m['desc'] )
			);
		}
		echo '</div><div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save modules</button></div></form>';
	}

	private static function tools() {
		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2>Export</h2><p class="fna-muted">Downloads Sumcoders Newsroom settings, the three homepage layouts and the market data as one JSON file — to copy them to another site or keep as a backup. Stories, users, subscribers, ads and API keys are not included.</p>';
		Admin::action_form( 'editorialos_settings_export', 'editorialos_settings_export' );
		echo '<button class="fna-btn fna-btn--accent">Download settings</button></form></section>';
		echo '<section class="fna-card fna-span-2"><h2>Import</h2><p class="fna-muted">Replaces the settings, layouts and market data that are in the file. Anything not in the file is left as it is.' . ( current_user_can( 'unfiltered_html' ) ? '' : ' Ad code with scripts is filtered because your account cannot save scripts.' ) . '</p>';
		Admin::action_form( 'editorialos_settings_import', 'editorialos_settings_import', array(), 'enctype="multipart/form-data" data-confirm="Import these settings? Current values for anything in the file are replaced."' );
		echo '<label class="fna-field"><span>Sumcoders Newsroom settings file (.json)</span><input type="file" name="file" accept=".json,application/json" required></label><button class="fna-btn">Import</button></form></section></div>';
		self::system_check();
		echo '<section class="fna-card"><h2>When the plugin is deleted</h2>';
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="uninstall">';
		Admin::fields( 'uninstall' );
		echo '<p class="fna-muted">Deactivating never deletes anything. Deleting the plugin removes its settings and data only when this is ticked; newsroom staff then become Contributors.</p><div class="fna-savebar"><button class="fna-btn">Save</button></div></form></section>';
	}

	/** @return array[] [status ok|warn|bad|info, label, detail] */
	public static function checks() {
		global $wpdb, $wp_version;
		$c   = array();
		$c[] = version_compare( PHP_VERSION, '8.1', '>=' ) ? array( 'ok', 'PHP', PHP_VERSION ) : array( 'bad', 'PHP', PHP_VERSION . ' — Sumcoders Newsroom needs 8.1 or newer.' );
		$c[] = version_compare( $wp_version, '6.5', '>=' ) ? array( 'ok', 'WordPress', $wp_version ) : array( 'bad', 'WordPress', $wp_version . ' — Sumcoders Newsroom needs 6.5 or newer.' );
		$missing = array();
		foreach ( \EditorialOS\Newsroom\Install::tables() as $k => $t ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
				$missing[] = $t;
			}
		}
		$c[] = $missing ? array( 'bad', 'Database tables', 'Missing: ' . implode( ', ', $missing ) . '. Deactivate and activate the plugin to create them.' ) : array( 'ok', 'Database tables', count( \EditorialOS\Newsroom\Install::tables() ) . ' tables, schema version ' . (int) get_option( 'editorialos_newsroom_db' ) );
		$cron = array();
		foreach ( array( 'editorialos_hourly' => HOUR_IN_SECONDS, 'editorialos_daily' => DAY_IN_SECONDS ) as $hook => $every ) {
			$next = wp_next_scheduled( $hook );
			if ( ! $next ) {
				$cron[] = $hook . ' is not scheduled';
			} elseif ( $next < time() - 2 * HOUR_IN_SECONDS ) {
				$cron[] = $hook . ' is ' . human_time_diff( $next ) . ' late';
			}
		}
		$c[] = $cron ? array( 'warn', 'Scheduled tasks', implode( '; ', $cron ) . '. Expiry, deadline reminders and clean-up run from WP-Cron, which needs visitors or a server cron job.' ) : array( 'ok', 'Scheduled tasks', 'Hourly and daily tasks are on time' . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? ' (run by a server cron job).' : '.' ) );
		$c[] = get_option( 'permalink_structure' ) ? array( 'ok', 'Permalinks', (string) get_option( 'permalink_structure' ) ) : array( 'warn', 'Permalinks', 'Plain links: /breaking/ and /news-sitemap.xml need pretty permalinks (Settings › Permalinks).' );
		$c[] = \EditorialOS\Newsroom\Plugin::theme_active() ? array( 'ok', 'Theme', 'Sumcoders Gazette is active.' ) : array( 'info', 'Theme', 'The active theme is ' . wp_get_theme()->get( 'Name' ) . '. Templates, ads and the reader-facing features appear once Sumcoders Gazette is activated.' );
		$r   = wp_remote_get( rest_url( 'editorialos/v1/breaking' ), array( 'timeout' => 8, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter
		$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
		$c[] = 200 === $code ? array( 'ok', 'REST API', 'Reachable — live updates, suggestions and the dashboard can load.' ) : array( 'warn', 'REST API', ( is_wp_error( $r ) ? $r->get_error_message() : 'HTTP ' . $code ) . ' from ' . rest_url( 'editorialos/v1/breaking' ) . '. A security plugin or firewall may be blocking it; readers’ live updates and search suggestions need it.' );
		$up  = wp_upload_dir();
		$c[] = empty( $up['error'] ) && wp_is_writable( $up['basedir'] ) ? array( 'ok', 'Uploads folder', 'Writable.' ) : array( 'bad', 'Uploads folder', 'Not writable: images and the demo import will fail.' );
		$c[] = wp_using_ext_object_cache() ? array( 'ok', 'Object cache', 'A persistent object cache is active.' ) : array( 'info', 'Object cache', 'None. Sumcoders Newsroom works without one; Redis or Memcached makes busy sites faster.' );
		$seo = \EditorialOS\Newsroom\Seo::seo_plugin();
		$c[] = array( 'info', 'SEO', $seo ? $seo . ' handles meta tags and schema; Sumcoders Newsroom stays out of its way.' : ( \EditorialOS\Newsroom\Plugin::on( 'seo' ) ? 'Sumcoders Newsroom prints meta tags and schema (no SEO plugin found).' : 'No SEO plugin and the Sumcoders Newsroom SEO module is off — stories have no meta description.' ) );
		$c[] = \EditorialOS\Newsroom\Discovery::enabled() ? array( 'ok', 'Google News sitemap', home_url( '/news-sitemap.xml' ) ) : array( 'info', 'Google News sitemap', \EditorialOS\Newsroom\Discovery::other_news_sitemap() ? 'Provided by your news-sitemap add-on.' : 'Switched off.' );
		return $c;
	}

	private static function system_check() {
		$icons = array( 'ok' => '✓', 'warn' => '!', 'bad' => '✕', 'info' => 'i' );
		echo '<section class="fna-card"><h2>System check</h2><ul class="fna-checks">';
		foreach ( self::checks() as $ck ) {
			echo '<li class="is-' . esc_attr( $ck[0] ) . '"><span class="fna-ck" aria-label="' . esc_attr( $ck[0] ) . '">' . esc_html( $icons[ $ck[0] ] ) . '</span><strong>' . esc_html( $ck[1] ) . '</strong><span>' . esc_html( $ck[2] ) . '</span></li>';
		}
		echo '</ul><p class="fna-muted">Plugin ' . esc_html( EDITORIALOS_NEWSROOM_VERSION ) . ' · theme ' . esc_html( (string) wp_get_theme( get_template() )->get( 'Version' ) ) . '</p></section>';
	}

	private static function audit() {
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$action = isset( $_GET['act'] ) ? sanitize_key( wp_unslash( $_GET['act'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		list( $rows, $total ) = Audit::page( $paged, 50, $action );
		echo '<section class="fna-card"><p class="fna-muted">Sensitive changes: settings, staff accounts and roles, bulk actions, exports, demo content, breaking news, plugins and themes. Kept for one year.' . ( $action ? ' Showing <strong>' . esc_html( str_replace( '_', ' ', $action ) ) . '</strong> — <a href="' . esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=audit' ) ) . '">show all</a>.' : '' ) . '</p>';
		if ( ! $rows ) {
			echo '<p class="fna-empty">Nothing logged yet.</p></section>';
			return;
		}
		echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>When</th><th>Who</th><th>Action</th><th>Object</th><th>Details</th><th>IP</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$u = get_userdata( (int) $r->user_id );
			printf(
				'<tr><td><span title="%s">%s ago</span></td><td>%s</td><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td><code>%s</code></td></tr>',
				esc_attr( get_date_from_gmt( $r->created_at, 'j M Y H:i' ) ),
				esc_html( human_time_diff( strtotime( $r->created_at . ' UTC' ) ) ),
				esc_html( $u ? $u->display_name : ( $r->user_id ? '#' . $r->user_id : 'System' ) ),
				esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=audit&act=' . $r->action ) ),
				esc_html( str_replace( '_', ' ', $r->action ) ),
				esc_html( $r->object ),
				esc_html( $r->details ),
				esc_html( $r->ip )
			);
		}
		echo '</tbody></table></div>';
		Admin::pager( $total, 50, $paged, array_filter( array( 'page' => 'editorialos-settings', 'tab' => 'audit', 'act' => $action ) ) );
		echo '</section>';
	}

	public static function export() {
		check_admin_referer( 'editorialos_settings_export' );
		Admin::need( 'editorialos_manage' );
		$data = array(
			'editorialos' => self::EXPORT_VERSION,
			'site'     => home_url( '/' ),
			'date'     => gmdate( 'c' ),
			'settings' => array_diff_key( (array) get_option( Settings::OPTION, array() ), array_filter( Settings::schema(), static fn( $d ) => 'secret' === $d[0] ) ),
			'homepage' => array(),
			'market'   => Market::data()['items'],
		);
		foreach ( array_keys( Homepage::TEMPLATES ) as $t ) {
			$saved = get_option( Homepage::option( $t ), null );
			if ( is_array( $saved ) ) {
				$data['homepage'][ $t ] = $saved;
			}
		}
		Audit::log( 'settings_exported', 'json' );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="editorialos-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput -- JSON download
		exit;
	}

	public static function import() {
		check_admin_referer( 'editorialos_settings_import' );
		Admin::need( 'editorialos_manage' );
		$back = admin_url( 'admin.php?page=editorialos-settings&tab=tools' );
		$file = isset( $_FILES['file']['tmp_name'] ) ? (string) $_FILES['file']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$size = isset( $_FILES['file']['size'] ) ? (int) $_FILES['file']['size'] : 0;
		if ( ! $file || ! is_uploaded_file( $file ) || $size > 2 * MB_IN_BYTES ) {
			Admin::toast( 'error', 'Choose a Sumcoders Newsroom settings file (up to 2 MB).' );
			wp_safe_redirect( $back );
			exit;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $data ) || empty( $data['editorialos'] ) || (int) $data['editorialos'] > self::EXPORT_VERSION ) {
			Admin::toast( 'error', 'That is not a Sumcoders Newsroom settings file, or it comes from a newer version.' );
			wp_safe_redirect( $back );
			exit;
		}
		$done = array();
		if ( isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			Settings::update( $data['settings'] );
			$done[] = count( array_intersect_key( $data['settings'], Settings::schema() ) ) . ' settings';
		}
		foreach ( (array) ( $data['homepage'] ?? array() ) as $tpl => $sections ) {
			if ( is_array( $sections ) && false !== Homepage::save( sanitize_key( $tpl ), $sections ) ) {
				$done[] = Homepage::TEMPLATES[ sanitize_key( $tpl ) ][0] . ' layout';
			}
		}
		if ( isset( $data['market'] ) && is_array( $data['market'] ) ) {
			Market::save( $data['market'] );
			$done[] = 'market data';
		}
		Audit::log( 'settings_imported', (string) ( $data['site'] ?? '' ), implode( ', ', $done ) );
		Admin::toast( $done ? 'success' : 'warn', $done ? 'Imported: ' . implode( ', ', $done ) . '.' : 'The file had nothing to import.' );
		wp_safe_redirect( $back );
		exit;
	}
}
