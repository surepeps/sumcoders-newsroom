<?php
/**
 * Installable web app: manifest, service worker, offline page, "Save for offline" and the install button.
 *
 * URLs (served by WordPress; nginx passes unknown paths to index.php):
 *   /manifest.webmanifest  (also ?editorialos_manifest=1)
 *   /fn-sw.js              (also ?editorialos_sw=1) — sent with Service-Worker-Allowed: / so it controls the whole site
 *   /offline/              (also ?editorialos_offline=1) — fallback page, cached when the worker installs
 *
 * Logged-in pages are never stored by the worker: WordPress sends "X-FN-NoCache: 1" on every front-end response
 * for a logged-in user (the worker cannot read the httpOnly login cookie), and the worker skips any response that
 * carries it, any non-GET request, wp-admin, wp-login, the REST API, previews and URLs with a query string.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Pwa {

	const RULES = 1; // bump when the rewrite rules change

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'app' => 'App & alerts' ) );

		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( 'editorialos_manifest', 'editorialos_sw', 'editorialos_offline' ) ) );
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 0 );
		add_action( 'send_headers', array( __CLASS__, 'no_store_header' ) );
		if ( ! self::worker_needed() ) {
			return;
		}
		add_action( 'wp_head', array( __CLASS__, 'head' ), 4 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'editorialos_article_tools', array( __CLASS__, 'save_button' ), 20 );
	}

	public static function schema( $s ) {
		return $s + array(
			'pwa_enabled'    => array( 'bool', true, 'app', 'Installable app: readers can add the site to their home screen and read saved stories offline' ),
			'pwa_name'       => array( 'text', '', 'app', 'App name (blank: publication name)' ),
			'pwa_short_name' => array( 'text', '', 'app', 'Short name under the home-screen icon (12 characters or fewer; blank: publication name)' ),
			'pwa_install'    => array( 'bool', true, 'app', 'Show an “Install app” button to phone readers' ),
			'pwa_offline'    => array( 'textarea', 'You are offline. Stories you saved, and pages you opened recently, are still available below.', 'app', 'Offline page text' ),
			// Push alerts (class Push) — registered here so both classes of the module see them from the start.
			'push_enabled'   => array( 'bool', true, 'app', 'Push alerts: readers can turn on browser notifications' ),
			'push_auto'      => array( 'bool', true, 'app', 'Send a push alert automatically when a breaking story is published' ),
			'push_contact'   => array( 'text', '', 'app', 'Contact email given to push services (blank: the site admin email)' ),
		);
	}

	/** The worker is registered when the app or push alerts are on. */
	public static function worker_needed() {
		return Settings::get( 'pwa_enabled', true ) || Settings::get( 'push_enabled', true );
	}

	public static function rewrite() {
		add_rewrite_rule( '^manifest\.webmanifest$', 'index.php?editorialos_manifest=1', 'top' );
		add_rewrite_rule( '^fn-sw\.js$', 'index.php?editorialos_sw=1', 'top' );
		add_rewrite_rule( '^offline/?$', 'index.php?editorialos_offline=1', 'top' );
		if ( (int) get_option( 'editorialos_pwa_rules', 0 ) !== self::RULES ) {
			update_option( 'editorialos_pwa_rules', self::RULES, true );
			update_option( 'editorialos_flush_rules', 1, false );
		}
	}

	private static function pretty() {
		return (bool) get_option( 'permalink_structure' );
	}

	public static function manifest_url() {
		return self::pretty() ? home_url( '/manifest.webmanifest' ) : add_query_arg( 'editorialos_manifest', 1, home_url( '/' ) );
	}

	public static function sw_url() {
		return self::pretty() ? home_url( '/fn-sw.js' ) : add_query_arg( 'editorialos_sw', 1, home_url( '/' ) );
	}

	public static function offline_url() {
		return self::pretty() ? home_url( '/offline/' ) : add_query_arg( 'editorialos_offline', 1, home_url( '/' ) );
	}

	/** Path the worker controls: the site's home path. */
	public static function scope() {
		$p = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return $p ? trailingslashit( $p ) : '/';
	}

	public static function name() {
		$n = (string) Settings::get( 'pwa_name', '' );
		if ( '' === $n ) {
			$n = Settings::get( 'brand_name' ) ? (string) Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
		}
		return wp_strip_all_tags( html_entity_decode( $n, ENT_QUOTES ) );
	}

	public static function short_name() {
		$s = (string) Settings::get( 'pwa_short_name', '' );
		return '' !== $s ? $s : mb_substr( self::name(), 0, 12 );
	}

	/** Logged-in responses carry a marker the worker honours (see the file header). */
	public static function no_store_header() {
		if ( ! is_admin() && is_user_logged_in() && ! headers_sent() ) {
			header( 'X-FN-NoCache: 1' );
		}
	}

	public static function serve() {
		if ( get_query_var( 'editorialos_manifest' ) ) {
			if ( ! Settings::get( 'pwa_enabled', true ) ) {
				status_header( 404 );
				exit;
			}
			self::send_manifest();
		}
		if ( get_query_var( 'editorialos_sw' ) ) {
			if ( ! self::worker_needed() ) {
				// A worker that unregisters itself, so readers whose browser installed it earlier are released.
				self::js_headers();
				echo "self.addEventListener('install',function(){self.skipWaiting()});self.addEventListener('activate',function(){self.registration.unregister()});";
				exit;
			}
			self::send_worker();
		}
		if ( get_query_var( 'editorialos_offline' ) ) {
			self::offline_page();
		}
	}

	private static function js_headers() {
		status_header( 200 );
		header( 'Content-Type: application/javascript; charset=UTF-8' );
		header( 'Service-Worker-Allowed: ' . self::scope() );
		header( 'Cache-Control: no-cache, max-age=0' );
		header( 'X-Robots-Tag: noindex' );
	}

	private static function icon_url( $size ) {
		$u = get_site_icon_url( $size );
		return $u ? $u : add_query_arg( array( 'editorialos_manifest' => 1, 'icon' => (int) $size ), home_url( '/' ) );
	}

	private static function send_manifest() {
		// Generated fallback icon (SVG letter on the accent colour) when no Site Icon is set.
		if ( isset( $_GET['icon'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$letter = mb_strtoupper( mb_substr( self::name(), 0, 1 ) );
			status_header( 200 );
			header( 'Content-Type: image/svg+xml' );
			header( 'Cache-Control: public, max-age=86400' );
			printf(
				'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512"><rect width="512" height="512" fill="%s"/><text x="256" y="350" font-family="Georgia,serif" font-size="300" font-weight="700" fill="#fff" text-anchor="middle">%s</text></svg>',
				esc_attr( (string) Settings::get( 'accent', '#c8102e' ) ),
				esc_html( $letter )
			);
			exit;
		}
		$has_icon = (bool) get_site_icon_url( 512 );
		$icons    = array();
		foreach ( array( 192, 512 ) as $size ) {
			$icons[] = array_filter(
				array(
					'src'     => self::icon_url( $size ),
					'sizes'   => $has_icon ? $size . 'x' . $size : 'any',
					'type'    => $has_icon ? null : 'image/svg+xml',
					'purpose' => 'any',
				)
			);
		}
		if ( $has_icon ) {
			$icons[] = array( 'src' => self::icon_url( 512 ), 'sizes' => '512x512', 'purpose' => 'maskable' );
		}
		$m = array(
			'id'               => self::scope(),
			'name'             => self::name(),
			'short_name'       => self::short_name(),
			'description'      => wp_strip_all_tags( (string) Settings::get( 'brand_tagline', '' ) ),
			'start_url'        => add_query_arg( 'utm_source', 'app', home_url( '/' ) ),
			'scope'            => self::scope(),
			'display'          => 'standalone',
			'orientation'      => 'portrait-primary',
			'theme_color'      => (string) Settings::get( 'accent', '#c8102e' ),
			'background_color' => (string) Settings::get( 'paper', '#ffffff' ),
			'lang'             => str_replace( '_', '-', get_locale() ),
			'categories'       => array( 'news', 'business' ),
			'icons'            => $icons,
		);
		status_header( 200 );
		header( 'Content-Type: application/manifest+json; charset=UTF-8' );
		header( 'Cache-Control: public, max-age=3600' );
		echo wp_json_encode( $m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	private static function send_worker() {
		$src = (string) file_get_contents( EDITORIALOS_NEWSROOM_DIR . 'assets/front/sw.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$ver = EDITORIALOS_NEWSROOM_VERSION . '-' . substr( md5( (string) wp_json_encode( array( get_option( 'editorialos_pwa_rules' ), Settings::get( 'pwa_enabled' ), Settings::get( 'pwa_offline' ) ) ) ), 0, 6 );
		$cfg = array(
			'version' => $ver,
			'offline' => self::offline_url(),
			'scope'   => self::scope(),
			'cache'   => (bool) Settings::get( 'pwa_enabled', true ),
			'icon'    => self::icon_url( 192 ),
		);
		self::js_headers();
		echo str_replace( '__FN_SW_CONFIG__', wp_json_encode( $cfg, JSON_UNESCAPED_SLASHES ), $src ); // phpcs:ignore WordPress.Security.EscapeOutput -- JavaScript file with JSON config
		exit;
	}

	private static function offline_page() {
		status_header( 200 );
		nocache_headers();
		add_filter( 'pre_get_document_title', static fn() => __( 'Offline', 'sumcoders-newsroom' ) . ' — ' . self::name() );
		add_filter( 'wp_robots', static fn( $r ) => array( 'noindex' => true ) + $r );
		get_header();
		echo '<div class="fn-wrap fn-wrap--article fn-pwa-offline">';
		echo '<h1 class="fn-article__title">' . esc_html__( 'You are offline', 'sumcoders-newsroom' ) . '</h1>';
		echo '<p class="fn-article__dek">' . esc_html( (string) Settings::get( 'pwa_offline', '' ) ) . '</p>';
		echo '<button type="button" class="fn-btn fn-btn--accent" data-fn-retry>' . esc_html__( 'Try again', 'sumcoders-newsroom' ) . '</button>';
		echo '<h2 class="fn-pwa-offline__h">' . esc_html__( 'Saved stories', 'sumcoders-newsroom' ) . '</h2>';
		echo '<ul class="fn-pwa-saved" data-fn-saved-list><li class="fn-pwa-empty">' . esc_html__( 'Nothing saved yet. Use “Save for offline” on any story.', 'sumcoders-newsroom' ) . '</li></ul>';
		echo '</div>';
		get_footer();
		exit;
	}

	public static function head() {
		if ( Settings::get( 'pwa_enabled', true ) ) {
			printf( '<link rel="manifest" href="%s">' . "\n", esc_url( self::manifest_url() ) );
			printf( '<meta name="theme-color" content="%s">' . "\n", esc_attr( (string) Settings::get( 'accent', '#c8102e' ) ) );
			echo '<meta name="mobile-web-app-capable" content="yes">' . "\n";
			printf( '<meta name="apple-mobile-web-app-title" content="%s">' . "\n", esc_attr( self::short_name() ) );
			$touch = get_site_icon_url( 180 );
			if ( $touch && ! has_action( 'wp_head', 'wp_site_icon' ) ) {
				printf( '<link rel="apple-touch-icon" href="%s">' . "\n", esc_url( $touch ) );
			} elseif ( ! $touch ) {
				printf( '<link rel="apple-touch-icon" href="%s">' . "\n", esc_url( self::icon_url( 180 ) ) );
			}
		}
	}

	public static function assets() {
		wp_enqueue_style( 'editorialos-app', EDITORIALOS_NEWSROOM_URL . 'assets/front/app.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		wp_enqueue_script( 'editorialos-pwa', EDITORIALOS_NEWSROOM_URL . 'assets/front/pwa.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
		wp_localize_script(
			'editorialos-pwa',
			'EditorialOSApp',
			array(
				'sw'      => self::sw_url(),
				'scope'   => self::scope(),
				'pwa'     => (bool) Settings::get( 'pwa_enabled', true ),
				'install' => (bool) Settings::get( 'pwa_install', true ),
				'offline' => (bool) get_query_var( 'editorialos_offline' ),
				'i18n'    => array(
					'install'  => __( 'Install app', 'sumcoders-newsroom' ),
					'dismiss'  => __( 'Not now', 'sumcoders-newsroom' ),
					'save'     => __( 'Save for offline', 'sumcoders-newsroom' ),
					'saved'    => __( 'Saved for offline', 'sumcoders-newsroom' ),
					'saving'   => __( 'Saving…', 'sumcoders-newsroom' ),
					'remove'   => __( 'Remove', 'sumcoders-newsroom' ),
					'failed'   => __( 'Could not save this story.', 'sumcoders-newsroom' ),
					'noSaved'  => __( 'Nothing saved yet. Use “Save for offline” on any story.', 'sumcoders-newsroom' ),
					'savedOn'  => __( 'Saved', 'sumcoders-newsroom' ),
				),
			)
		);
	}

	/** "Save for offline" under the byline of stories. */
	public static function save_button( $id ) {
		if ( ! Settings::get( 'pwa_enabled', true ) || ! in_array( get_post_type( $id ), Content::story_types(), true ) ) {
			return;
		}
		echo '<button type="button" class="fn-pwa-save" data-fn-save-offline hidden data-title="' . esc_attr( wp_strip_all_tags( get_the_title( $id ) ) ) . '"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg><span data-fn-save-label>' . esc_html__( 'Save for offline', 'sumcoders-newsroom' ) . '</span></button>';
	}
}
