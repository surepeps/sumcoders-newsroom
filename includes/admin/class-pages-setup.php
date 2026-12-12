<?php
/**
 * Setup wizard: six short steps on one form. With JavaScript the steps show one at a time;
 * without it they are all visible and one button saves everything.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Homepage;
use EditorialOS\Newsroom\Plugin;
use EditorialOS\Newsroom\Seo;
use EditorialOS\Newsroom\Settings;
use EditorialOS\Newsroom\Sitepages;

defined( 'ABSPATH' ) || exit;

final class Pages_Setup {

	const STEPS = array(
		'brand'    => array( 'Your publication', 'The name, tagline, logo and colour readers see everywhere.', array( 'brand_name', 'brand_tagline', 'brand_logo', 'accent', 'city_name', 'timezone_label' ) ),
		'look'     => array( 'Look & layout', 'The homepage template sets the skin for the whole site. You can preview each one.', array( 'home_template', 'typography', 'header_layout', 'footer_layout', 'dark_mode' ) ),
		'features' => array( 'Features', 'Switch off what you will not use; you can turn anything back on later.', array() ),
		'newsroom' => array( 'Newsroom rules', 'How stories move from draft to published, and how the newsroom is told about it.', array( 'require_approval', 'notify_email', 'departments' ) ),
		'readers'  => array( 'Readers & newsletter', 'Newsletter lists readers can join, and a page where they manage their account.', array( 'nl_lists', 'nl_double_optin' ) ),
		'finish'   => array( 'Ready', 'Save, then fill the site with your first stories — or with demo content to see the template at work.', array() ),
	);

	/** Settings keys the wizard may change. */
	public static function keys() {
		$k = array();
		foreach ( self::STEPS as $s ) {
			$k = array_merge( $k, $s[2] );
		}
		return $k;
	}

	public static function render() {
		$done = get_option( 'editorialos_setup_done' );
		Admin::head( 'Setup wizard', $done ? 'You finished the setup ' . esc_html( human_time_diff( (int) $done ) ) . ' ago. Run through it again any time; it shows your current choices.' : 'Six short steps. Everything here can be changed later under Settings.' );
		echo '<section class="fna-card fna-wizard" data-wizard>';
		echo '<ol class="fna-wiz-steps" aria-label="Steps">';
		$i = 0;
		foreach ( self::STEPS as $k => $s ) {
			printf( '<li data-wiz-dot="%d"><span>%d</span> %s</li>', (int) $i, (int) ++$i, esc_html( $s[0] ) );
		}
		echo '</ol>';
		Admin::form_open( 'setup', 'class="fna-wiz-form"' );
		$i = 0;
		foreach ( self::STEPS as $k => $s ) {
			echo '<fieldset class="fna-wiz-step" data-wiz-step="' . (int) $i++ . '"><legend><h2>' . esc_html( $s[0] ) . '</h2></legend><p class="fna-muted">' . esc_html( $s[1] ) . '</p>';
			if ( $s[2] ) {
				Admin::fields( '', $s[2] );
			}
			if ( 'look' === $k ) {
				echo '<p class="fna-muted">Preview: ';
				foreach ( Homepage::TEMPLATES as $tk => $t ) {
					echo '<a href="' . esc_url( add_query_arg( 'editorialos_template', $tk, home_url( '/' ) ) ) . '" target="_blank" rel="noopener">' . esc_html( $t[0] ) . ' ↗</a> ';
				}
				echo '</p>';
			}
			if ( 'features' === $k ) {
				$off = (array) Settings::get( 'modules_off', array() );
				echo '<input type="hidden" name="modules_sent" value="1"><div class="fna-modules">';
				foreach ( Plugin::modules() as $mk => $m ) {
					printf( '<label class="fna-module"><span class="fna-switch"><input type="checkbox" name="on[]" value="%1$s" %2$s><span></span></span><span><strong>%3$s</strong><em>%4$s</em></span></label>', esc_attr( $mk ), checked( ! in_array( $mk, $off, true ), true, false ), esc_html( $m['label'] ), esc_html( $m['desc'] ) );
				}
				echo '</div>';
			}
			if ( 'readers' === $k ) {
				if ( Settings::get( 'account_page' ) ) {
					echo '<p class="fna-muted">The reader account page exists.</p>';
				} elseif ( current_user_can( 'publish_pages' ) ) {
					echo '<label class="fna-check"><input type="checkbox" name="account_page" value="1"> Create a “My account” page where readers sign in, see premium access and choose newsletters</label>';
				}
			}
			if ( 'finish' === $k ) {
				echo '<ul class="fna-feed"><li><span class="fna-dot fna-dot--ok"></span><div><a href="' . esc_url( admin_url( 'post-new.php' ) ) . '" target="_blank" rel="noopener">Write your first story</a><small>The Sumcoders Newsroom boxes on the right set its kicker, flags, workflow and SEO.</small></div></li>';
				if ( current_user_can( 'editorialos_manage_demo' ) ) {
					echo '<li><span class="fna-dot fna-dot--info"></span><div><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-demo' ) ) . '" target="_blank" rel="noopener">Import demo content</a><small>See the template filled in, then remove it in one click.</small></div></li>';
				}
				echo '<li><span class="fna-dot fna-dot--info"></span><div><a href="#fna-pages">Create the standard pages</a><small>About, Contact, Privacy, Terms, Newsletter and more — below this wizard.</small></div></li><li><span class="fna-dot fna-dot--info"></span><div><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-staff&view=new' ) ) . '" target="_blank" rel="noopener">Invite your newsroom</a><small>Reporters, editors and the rest get their own roles.</small></div></li><li><span class="fna-dot fna-dot--info"></span><div><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-help' ) ) . '" target="_blank" rel="noopener">Read the guide</a><small>How each part of Sumcoders Newsroom works.</small></div></li></ul>';
			}
			echo '</fieldset>';
		}
		echo '<div class="fna-savebar fna-wiz-nav"><button type="button" class="fna-btn" data-wiz-back hidden>← Back</button><button type="button" class="fna-btn fna-btn--accent" data-wiz-next hidden>Next →</button><button class="fna-btn fna-btn--accent" data-wiz-save>Save and finish</button></div></form></section>';

		self::pages_card();
		echo '<div class="fna-grid">';
		self::system_card();
		self::plugins_card();
		echo '</div>';
	}

	/* ------------------------------------------------------------------ Standard pages */

	private static function pages_card() {
		if ( ! class_exists( '\\EditorialOS\\Newsroom\\Sitepages' ) || ! current_user_can( 'publish_pages' ) || ! current_user_can( 'editorialos_manage' ) ) {
			return;
		}
		echo '<section class="fna-card" id="fna-pages"><div class="fna-card-head"><h2>Standard pages</h2><span class="fna-muted">Created only if missing; existing pages are never changed</span></div>';
		echo '<p class="fna-muted">Every news site needs these. Each page starts with sensible text and the right Sumcoders Newsroom form or list — edit the words to make them yours.</p>';
		Admin::action_form( 'editorialos_site_pages', 'editorialos_site_pages' );
		echo '<table class="fna-table"><thead><tr><th style="width:32px"></th><th>Page</th><th>Status</th></tr></thead><tbody>';
		foreach ( Sitepages::PAGES as $slug => $def ) {
			$id    = Sitepages::page_id( $slug );
			$avail = Sitepages::available( $slug );
			if ( $id ) {
				$st   = get_post_status( $id );
				$badge = 'publish' === $st ? '<span class="fna-badge fna-badge--ok">Published</span> <a href="' . esc_url( (string) get_permalink( $id ) ) . '" target="_blank" rel="noopener">View</a> · <a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">Edit</a>' : '<span class="fna-badge fna-badge--warn">' . esc_html( ucfirst( (string) $st ) ) . '</span> <a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">Edit</a>' . ( 'privacy-policy' === $slug && 'draft' === $st ? ' <span class="fna-muted">— ticking it publishes WordPress’s draft</span>' : '' );
				$box  = 'privacy-policy' === $slug && 'draft' === $st ? '<input type="checkbox" name="pages[]" value="' . esc_attr( $slug ) . '" checked>' : '';
			} elseif ( ! $avail ) {
				$badge = '<span class="fna-badge fna-badge--off">Needs the ' . esc_html( 'corrections' === $slug ? 'Fact-checks & corrections' : 'Newsletter' ) . ' module</span>';
				$box   = '';
			} else {
				$badge = '<span class="fna-badge fna-badge--info">Not created</span>';
				$box   = '<input type="checkbox" name="pages[]" value="' . esc_attr( $slug ) . '"' . checked( $def[1], true, false ) . '>';
			}
			echo '<tr><td>' . $box . '</td><td><strong>' . esc_html( $def[0] ) . '</strong></td><td>' . $badge . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
		}
		echo '</tbody></table>';
		if ( current_user_can( 'edit_theme_options' ) ) {
			$locs = get_nav_menu_locations();
			echo '<p><label class="fna-check"><input type="checkbox" name="menu" value="1" checked> Add them to the footer links' . ( empty( $locs['footer'] ) ? ' (a “Footer links” menu is created for the footer)' : '' ) . '</label></p>';
		}
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Create ticked pages</button></div></form></section>';
	}

	/* ------------------------------------------------------------------ System check */

	/** @return array of [label, tone ok|warn|bad|info, detail] */
	public static function checks() {
		global $wp_version;
		$out = array();

		$php = PHP_VERSION;
		$out[] = array( 'PHP ' . $php, version_compare( $php, '8.2', '>=' ) ? 'ok' : ( version_compare( $php, '8.1', '>=' ) ? 'warn' : 'bad' ), version_compare( $php, '8.2', '>=' ) ? 'Recommended version.' : ( version_compare( $php, '8.1', '>=' ) ? 'Works; PHP 8.2 or newer is recommended.' : 'Sumcoders Newsroom needs PHP 8.1 or newer. Ask your host to upgrade.' ) );
		$out[] = array( 'WordPress ' . $wp_version, version_compare( $wp_version, '6.5', '>=' ) ? 'ok' : 'bad', version_compare( $wp_version, '6.5', '>=' ) ? 'Supported.' : 'Sumcoders Newsroom needs WordPress 6.5 or newer.' );

		$mem   = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$mem   = $mem < 0 ? PHP_INT_MAX : $mem;
		$out[] = array( 'Memory limit ' . ( PHP_INT_MAX === $mem ? 'unlimited' : size_format( $mem ) ), $mem >= 256 * MB_IN_BYTES ? 'ok' : ( $mem >= 128 * MB_IN_BYTES ? 'warn' : 'bad' ), $mem >= 256 * MB_IN_BYTES ? 'Enough for imports and large pages.' : '256 MB is recommended for demo imports and image processing.' );
		$up    = (int) wp_max_upload_size();
		$out[] = array( 'Uploads up to ' . size_format( $up ), $up >= 32 * MB_IN_BYTES ? 'ok' : 'warn', $up >= 32 * MB_IN_BYTES ? 'Large photos and audio files will upload.' : 'Raise upload_max_filesize and post_max_size to 32 MB or more for audio, video and PDF editions.' );
		$out[] = array( 'Permalinks', get_option( 'permalink_structure' ) ? 'ok' : 'bad', get_option( 'permalink_structure' ) ? 'Pretty links are on.' : 'Plain links break sections, editions and sitemaps. Choose “Post name” in Settings › Permalinks.' );
		$https = is_ssl() || str_starts_with( (string) home_url(), 'https://' );
		$out[] = array( 'HTTPS', $https ? 'ok' : 'bad', $https ? 'The site is served securely.' : 'Install an SSL certificate: browsers, push alerts and the installable app need HTTPS.' );
		$out[] = array( 'Object cache', wp_using_ext_object_cache() ? 'ok' : 'info', wp_using_ext_object_cache() ? 'A persistent object cache (Redis/Memcached) is active.' : 'Optional: a Redis or Memcached object cache makes busy sites faster.' );

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$out[] = array( 'Scheduled tasks', 'info', 'WP-Cron is switched off: make sure the server runs wp-cron.php every few minutes.' );
		}
		$next = (int) wp_next_scheduled( 'editorialos_hourly' );
		$late = $next && $next < time() - 2 * HOUR_IN_SECONDS;
		$out[] = array( 'Sumcoders Newsroom hourly tasks', $next ? ( $late ? 'warn' : 'ok' ) : 'warn', $next ? ( $late ? 'Overdue since ' . human_time_diff( $next ) . ' — scheduled tasks are not running. Check WP-Cron or the server cron.' : 'Running on time.' ) : 'Not scheduled yet; it appears after the next page load.' );

		$ec = function_exists( 'openssl_pkey_new' ) && function_exists( 'openssl_pkey_derive' ) && function_exists( 'openssl_get_curve_names' ) && in_array( 'prime256v1', (array) openssl_get_curve_names(), true );
		$out[] = array( 'OpenSSL elliptic curves', $ec ? 'ok' : 'warn', $ec ? 'Browser push alerts can be signed and encrypted.' : 'Push alerts need PHP’s OpenSSL extension with P-256 curve support.' );
		$img = extension_loaded( 'imagick' ) ? 'Imagick' : ( extension_loaded( 'gd' ) ? 'GD' : '' );
		$webp = $img && wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
		$out[] = array( 'Image processing', $img ? 'ok' : 'bad', $img ? $img . ' is available' . ( $webp ? ', with WebP.' : '; WebP is not supported.' ) : 'Neither GD nor Imagick is installed: WordPress cannot make image sizes.' );
		$out[] = array( 'Multibyte strings', function_exists( 'mb_substr' ) ? 'ok' : 'bad', function_exists( 'mb_substr' ) ? 'Yorùbá, Hausa and Igbo text is handled correctly.' : 'Install the PHP mbstring extension.' );

		$seo   = Seo::seo_plugin();
		$out[] = array( 'SEO', 'info', $seo ? $seo . ' is active: it prints titles, descriptions and schema; Sumcoders Newsroom keeps its news sitemap, editions and data out of its way.' : ( Plugin::on( 'seo' ) ? 'No SEO plugin: Sumcoders Newsroom prints descriptions, Open Graph and NewsArticle schema itself.' : 'No SEO plugin and the Sumcoders Newsroom SEO module is off: stories have no descriptions or schema.' ) );
		$woo   = class_exists( 'WooCommerce' );
		$out[] = array( 'WooCommerce', $woo ? 'ok' : 'info', $woo ? 'Active: subscription products can grant premium access.' : ( Plugin::on( 'paywall' ) ? 'Not active: premium access can only be given by hand on a reader’s profile.' : 'Not needed while premium content is switched off.' ) );
		return $out;
	}

	private static function system_card() {
		if ( ! current_user_can( 'editorialos_manage' ) ) {
			return;
		}
		echo '<section class="fna-card fna-span-2"><h2>System check</h2><ul class="fna-feed">';
		foreach ( self::checks() as $c ) {
			$dot = array( 'ok' => 'ok', 'warn' => 'info', 'bad' => 'bad', 'info' => 'off' )[ $c[1] ];
			printf( '<li><span class="fna-dot fna-dot--%s"></span><div><strong>%s</strong> <span class="fna-badge fna-badge--%s">%s</span><small>%s</small></div></li>', esc_attr( $dot ), esc_html( $c[0] ), esc_attr( 'info' === $c[1] ? 'off' : $c[1] ), esc_html( array( 'ok' => 'OK', 'warn' => 'Check', 'bad' => 'Fix', 'info' => 'Info' )[ $c[1] ] ), esc_html( $c[2] ) );
		}
		echo '</ul></section>';
	}

	/* ------------------------------------------------------------------ Recommended plugins */

	/** [name, why, search term, active?, plugin file to activate when installed but off] */
	public static function recommended() {
		$cache = ( defined( 'WP_CACHE' ) && WP_CACHE ) || defined( 'LSCWP_V' ) || defined( 'WP_ROCKET_VERSION' ) || defined( 'W3TC' ) || defined( 'WPCACHEHOME' ) || class_exists( 'WpFastestCache' );
		return array(
			array( 'WooCommerce', 'Sell subscriptions: buying a subscription product gives readers premium access.', 'woocommerce', class_exists( 'WooCommerce' ), 'woocommerce/woocommerce.php' ),
			array( 'Yoast SEO or Rank Math', 'Optional. Sumcoders Newsroom has its own SEO fallback; a full SEO plugin adds XML sitemaps, redirects and content analysis. Sumcoders Newsroom steps aside when one is active.', 'yoast seo', '' !== Seo::seo_plugin(), '' ),
			array( 'A page cache', 'Serves pages to readers without running WordPress each time. Use your host’s server cache if it has one; otherwise LiteSpeed Cache, WP Super Cache or similar.', 'page cache', $cache, '' ),
			array( 'UpdraftPlus (or your host’s backups)', 'Daily backups of the database and uploads, stored off the server.', 'updraftplus', class_exists( 'UpdraftPlus' ) || defined( 'UPDRAFTPLUS_DIR' ), 'updraftplus/updraftplus.php' ),
			array( 'Akismet Anti-spam', 'Filters spam comments before they reach the moderation queue.', 'akismet', defined( 'AKISMET_VERSION' ), 'akismet/akismet.php' ),
			array( 'Two Factor', 'Two-step login for every newsroom account.', 'two factor', class_exists( 'Two_Factor_Core' ), 'two-factor/two-factor.php' ),
		);
	}

	private static function plugins_card() {
		if ( ! current_user_can( 'editorialos_manage' ) ) {
			return;
		}
		echo '<section class="fna-card fna-span-2"><h2>Recommended plugins</h2><p class="fna-muted">Sumcoders Newsroom works on its own; these add what it deliberately leaves to specialists.</p><ul class="fna-feed">';
		foreach ( self::recommended() as $r ) {
			if ( $r[3] ) {
				$act = '<span class="fna-badge fna-badge--ok">Active</span>';
			} elseif ( $r[4] && file_exists( WP_PLUGIN_DIR . '/' . $r[4] ) && current_user_can( 'activate_plugins' ) ) {
				$act = '<span class="fna-badge fna-badge--warn">Installed, not active</span> <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">Activate in Plugins</a>';
			} elseif ( current_user_can( 'install_plugins' ) ) {
				$act = '<a class="fna-btn fna-btn--sm" href="' . esc_url( admin_url( 'plugin-install.php?s=' . rawurlencode( $r[2] ) . '&tab=search&type=term' ) ) . '">Find &amp; install</a>';
			} else {
				$act = '<span class="fna-badge fna-badge--off">Not installed</span>';
			}
			printf( '<li><span class="fna-dot fna-dot--%s"></span><div><strong>%s</strong> %s<small>%s</small></div></li>', $r[3] ? 'ok' : 'off', esc_html( $r[0] ), $act, esc_html( $r[1] ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- $act built from escaped parts
		}
		echo '</ul></section>';
	}
}
