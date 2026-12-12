<?php
/**
 * Ad networks for unsold space: Google Ad Manager (GPT, with optional Prebid header bidding) or AdSense,
 * filling Sumcoders Newsroom ad slots that no direct-sold ad or fallback code fills (filter editorialos_ad_html).
 * Also serves /ads.txt and /app-ads.txt from settings.
 *
 * Slot markup carries only data attributes (no IDs): the homepage is cached and the in-story slot can
 * repeat, so assets/front/gam.js gives each slot its own ID and defines the ad units in the browser.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Gam {

	const RULES = 1;

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_group_cap', static fn( $cap, $group ) => 'gam' === $group ? 'editorialos_manage_ads' : $cap, 10, 2 );
		add_filter( 'editorialos_admin_pages', static fn( $p ) => $p + array( 'editorialos-admanager' => array( 'Ad networks & ads.txt', 'editorialos_manage_ads', 'Pages_Admanager::render', 'gam', 'revenue', 'networking' ) ) );
		add_filter( 'editorialos_save_gam', array( __CLASS__, 'save' ) );

		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( 'editorialos_adstxt' ) ) );
		add_action( 'template_redirect', array( __CLASS__, 'serve_txt' ), 0 );

		add_filter( 'editorialos_ad_html', array( __CLASS__, 'slot_html' ), 10, 3 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'wp_resource_hints', array( __CLASS__, 'hints' ), 10, 2 );
	}

	public static function schema( $s ) {
		return $s + array(
			'gam_provider'    => array( 'select', 'none', 'gam', 'Fill unsold ad slots with', array( 'none' => 'Nothing — only my own ads', 'gam' => 'Google Ad Manager', 'adsense' => 'Google AdSense' ) ),
			'gam_network'     => array( 'text', '', 'gam', 'Ad Manager network code (the number in your Ad Manager URL)' ),
			'gam_units'       => array( 'textarea', '', 'gam', 'Ad Manager units, one slot per line: slot = /network/unit | desktop sizes | phone sizes (e.g. header = /1234567/lagos_header | 728x90,970x90 | 320x50)' ),
			'gam_lazy'        => array( 'bool', true, 'gam', 'Load ads only as readers scroll near them (lazy loading)' ),
			'gam_single'      => array( 'bool', true, 'gam', 'Request all ads on a page together (single request)' ),
			'gam_collapse'    => array( 'bool', true, 'gam', 'Hide slots that come back empty' ),
			'gam_npa'         => array( 'bool', false, 'gam', 'Serve non-personalised ads only (no interest-based targeting)' ),
			'gam_staff_off'   => array( 'bool', true, 'gam', 'Don’t load network ads for logged-in staff' ),
			'adsense_client'  => array( 'text', '', 'gam', 'AdSense publisher ID (ca-pub-…)' ),
			'adsense_auto'    => array( 'bool', false, 'gam', 'Load AdSense Auto ads (Google places extra ads; switch Auto ads on in AdSense too)' ),
			'adsense_slots'   => array( 'textarea', '', 'gam', 'AdSense ad units, one slot per line: slot = ad slot ID (e.g. sidebar = 1234567890)' ),
			'prebid_on'       => array( 'bool', false, 'gam', 'Use Prebid header bidding with Ad Manager' ),
			'prebid_url'      => array( 'url', '', 'gam', 'Your Prebid.js file, hosted on this site (other addresses are not loaded)' ),
			'prebid_timeout'  => array( 'int', 1000, 'gam', 'Prebid timeout (milliseconds)' ),
			'prebid_config'   => array( 'textarea', '', 'gam', 'Prebid bidders (JSON: {"bidders": {"header": [{"bidder": "…", "params": {…}}], "*": […]}, "config": {…}})' ),
			'ads_txt'         => array( 'textarea', '', 'gam', 'ads.txt (served at /ads.txt)' ),
			'app_ads_txt'     => array( 'textarea', '', 'gam', 'app-ads.txt (served at /app-ads.txt; blank = not served)' ),
		);
	}

	/* ------------------------------------------------------------------ parsing & validation */

	/** "728x90,970x250" → [[728,90],[970,250]] */
	public static function sizes( $text ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', strtolower( str_replace( '×', 'x', (string) $text ) ) ) as $s ) {
			if ( preg_match( '/^(\d{1,4})x(\d{1,4})$/', $s, $m ) && (int) $m[1] > 0 && (int) $m[2] > 0 ) {
				$out[] = array( (int) $m[1], (int) $m[2] );
			} elseif ( 'fluid' === $s ) {
				$out[] = 'fluid';
			}
		}
		return $out;
	}

	/** slot => [path, desk sizes, mobile sizes] plus problems [line, text, message]. */
	public static function units( $text = null ) {
		$text  = null === $text ? (string) Settings::get( 'gam_units', '' ) : $text;
		$units = array();
		$bad   = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $n => $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			if ( ! preg_match( '/^([a-z_0-9]+)\s*=\s*(.+)$/i', $line, $m ) ) {
				$bad[] = array( $n + 1, $line, 'Write it as: slot = /network/unit | sizes | phone sizes' );
				continue;
			}
			$slot = strtolower( $m[1] );
			$bits = array_map( 'trim', explode( '|', $m[2] ) );
			if ( ! isset( Ads::SLOTS[ $slot ] ) ) {
				$bad[] = array( $n + 1, $line, 'Unknown slot “' . $slot . '”. Slots: ' . implode( ', ', array_keys( Ads::SLOTS ) ) );
				continue;
			}
			if ( ! preg_match( '#^/\d+(/[A-Za-z0-9_.\-]+)+$#', $bits[0] ) ) {
				$bad[] = array( $n + 1, $line, 'The ad unit path must look like /1234567/unit_name' );
				continue;
			}
			$desk = self::sizes( $bits[1] ?? '' );
			if ( ! $desk ) {
				$desk = self::sizes( Ads::SIZES[ $slot ] ?? '300x250' );
			}
			$mob = self::sizes( $bits[2] ?? '' );
			if ( ! $mob ) {
				$mob = array_values( array_filter( $desk, static fn( $s ) => 'fluid' === $s || $s[0] <= 336 ) );
				$mob = $mob ? $mob : array( array( 300, 250 ), array( 320, 100 ), array( 320, 50 ) );
			}
			$units[ $slot ] = array( 'path' => $bits[0], 'desk' => $desk, 'mob' => $mob );
		}
		return array( $units, $bad );
	}

	/** slot => AdSense ad slot ID, plus problems. */
	public static function adsense_slots( $text = null ) {
		$text = null === $text ? (string) Settings::get( 'adsense_slots', '' ) : $text;
		$out  = array();
		$bad  = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $n => $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			if ( preg_match( '/^([a-z_0-9]+)\s*=\s*(\d{6,20})$/i', $line, $m ) && isset( Ads::SLOTS[ strtolower( $m[1] ) ] ) ) {
				$out[ strtolower( $m[1] ) ] = $m[2];
			} else {
				$bad[] = array( $n + 1, $line, 'Write it as: slot = 1234567890 (slots: ' . implode( ', ', array_keys( Ads::SLOTS ) ) . ')' );
			}
		}
		return array( $out, $bad );
	}

	public static function client() {
		$c = trim( (string) Settings::get( 'adsense_client', '' ) );
		if ( preg_match( '/^(ca-)?pub-\d{10,20}$/', $c ) ) {
			return str_starts_with( $c, 'ca-' ) ? $c : 'ca-' . $c;
		}
		return '';
	}

	/** Check ads.txt lines: [[line no, text, ok, message], …] */
	public static function check_txt( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $n => $raw ) {
			$line = trim( preg_replace( '/#.*$/', '', $raw ) );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^(contact|subdomain|ownerdomain|managerdomain|inventorypartnerdomain)\s*=\s*\S+/i', $line ) ) {
				$out[] = array( $n + 1, $raw, true, 'Variable' );
				continue;
			}
			$f = array_map( 'trim', explode( ',', $line ) );
			if ( count( $f ) < 3 || count( $f ) > 4 ) {
				$out[] = array( $n + 1, $raw, false, 'A record needs 3 or 4 comma-separated fields: domain, publisher ID, DIRECT or RESELLER, optional certification ID' );
			} elseif ( ! preg_match( '/^([a-z0-9-]+\.)+[a-z]{2,}$/i', $f[0] ) ) {
				$out[] = array( $n + 1, $raw, false, '“' . $f[0] . '” is not a domain name' );
			} elseif ( '' === $f[1] || preg_match( '/\s/', $f[1] ) ) {
				$out[] = array( $n + 1, $raw, false, 'The publisher ID is missing' );
			} elseif ( ! in_array( strtoupper( $f[2] ), array( 'DIRECT', 'RESELLER' ), true ) ) {
				$out[] = array( $n + 1, $raw, false, 'The third field must be DIRECT or RESELLER' );
			} elseif ( isset( $f[3] ) && ! preg_match( '/^[A-Za-z0-9]+$/', $f[3] ) ) {
				$out[] = array( $n + 1, $raw, false, 'The certification ID may only contain letters and digits' );
			} else {
				$out[] = array( $n + 1, $raw, true, 'OK' );
			}
		}
		return $out;
	}

	/** Only a copy of Prebid.js hosted on this site may be loaded. */
	public static function own_file( $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		return $host && 0 === strcasecmp( $host, (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) && str_ends_with( strtolower( $path ), '.js' );
	}

	/** Prebid JSON, decoded, or null. */
	public static function prebid() {
		if ( ! Settings::get( 'prebid_on', false ) || ! self::own_file( Settings::get( 'prebid_url', '' ) ) ) {
			return null;
		}
		$j = json_decode( (string) Settings::get( 'prebid_config', '' ), true );
		return is_array( $j ) && isset( $j['bidders'] ) && is_array( $j['bidders'] ) ? $j : null;
	}

	/* ------------------------------------------------------------------ saving */

	public static function save( $back ) {
		Admin\Admin::need( 'editorialos_manage_ads' );
		$in = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce checked by Admin::save; Settings::clean per field
		$ok = array();
		foreach ( self::schema( array() ) as $key => $def ) {
			if ( array_key_exists( $key, $in ) ) {
				$v          = $in[ $key ];
				$ok[ $key ] = 'bool' === $def[0] && is_array( $v ) ? end( $v ) : $v;
			}
		}
		$msg = 'Ad network settings saved.';
		if ( ! empty( $ok['prebid_url'] ) && ! self::own_file( $ok['prebid_url'] ) ) {
			unset( $ok['prebid_url'] );
			$msg = 'Saved, except the Prebid.js address: it must be a .js file on this site.';
		}
		if ( isset( $ok['prebid_config'] ) && '' !== trim( (string) $ok['prebid_config'] ) ) {
			$j = map_deep( json_decode( (string) $ok['prebid_config'], true ), static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
			if ( ! is_array( $j ) || ! isset( $j['bidders'] ) || ! is_array( $j['bidders'] ) ) {
				unset( $ok['prebid_config'] );
				$msg = 'Saved, except the Prebid bidders: that is not valid JSON with a "bidders" object, so the previous value was kept.';
			} else {
				$ok['prebid_config'] = wp_json_encode( $j ); // store the cleaned copy, not what was typed
			}
		}
		if ( isset( $ok['gam_network'] ) ) {
			$ok['gam_network'] = preg_replace( '/\D/', '', (string) $ok['gam_network'] );
		}
		if ( isset( $ok['prebid_timeout'] ) ) {
			$ok['prebid_timeout'] = min( 5000, max( 200, (int) $ok['prebid_timeout'] ) );
		}
		Settings::update( $ok );
		Audit::log( 'ad_networks_saved', (string) Settings::get( 'gam_provider' ), implode( ', ', array_keys( $ok ) ) );
		Admin\Admin::toast( isset( $ok['prebid_config'] ) || ! isset( $in['prebid_config'] ) || '' === trim( (string) $in['prebid_config'] ) ? 'success' : 'warn', $msg );
		return $back;
	}

	/* ------------------------------------------------------------------ ads.txt */

	public static function rewrite() {
		add_rewrite_rule( '^ads\.txt$', 'index.php?editorialos_adstxt=ads', 'top' );
		add_rewrite_rule( '^app-ads\.txt$', 'index.php?editorialos_adstxt=app', 'top' );
		if ( (int) get_option( 'editorialos_gam_rules', 0 ) < self::RULES ) {
			update_option( 'editorialos_gam_rules', self::RULES, true );
			update_option( 'editorialos_flush_rules', 1, false );
		}
	}

	public static function serve_txt() {
		$which = get_query_var( 'editorialos_adstxt' );
		if ( ! $which ) {
			return;
		}
		$text = trim( (string) Settings::get( 'app' === $which ? 'app_ads_txt' : 'ads_txt', '' ) );
		if ( '' === $text ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			return;
		}
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: public, max-age=3600' );
		header( 'X-Robots-Tag: noindex' );
		echo str_replace( array( "\r\n", "\r" ), "\n", $text ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text file
		exit;
	}

	/* ------------------------------------------------------------------ front end */

	private static function active() {
		static $on = null;
		if ( null === $on ) {
			$p  = (string) Settings::get( 'gam_provider', 'none' );
			$on = ! is_admin() && ! is_feed() && ! ( Settings::get( 'gam_staff_off', true ) && is_user_logged_in() && current_user_can( 'edit_posts' ) );
			if ( $on && 'gam' === $p ) {
				$on = (bool) self::units()[0];
			} elseif ( $on && 'adsense' === $p ) {
				$on = '' !== self::client() && ( Settings::get( 'adsense_auto', false ) || self::adsense_slots()[0] );
			} else {
				$on = false;
			}
		}
		return $on;
	}

	public static function slot_html( $out, $slot, $wrap = null ) {
		if ( '' !== $out || ! is_callable( $wrap ) || ! self::active() ) {
			return $out; // a direct-sold ad or fallback code wins
		}
		if ( is_singular() && Content::meta( get_queried_object_id(), 'sponsored' ) ) {
			return $out; // no network ads around sponsored content
		}
		$p = (string) Settings::get( 'gam_provider', 'none' );
		if ( 'gam' === $p ) {
			$u = self::units()[0][ $slot ] ?? null;
			if ( ! $u ) {
				return $out;
			}
			$h = 0;
			foreach ( $u['desk'] as $s ) {
				$h = is_array( $s ) ? max( $h, $s[1] ) : $h;
			}
			return $wrap( '<div class="fn-gam" data-fn-gam="' . esc_attr( $slot ) . '" data-path="' . esc_attr( $u['path'] ) . '" data-sizes="' . esc_attr( wp_json_encode( $u['desk'] ) ) . '" data-msizes="' . esc_attr( wp_json_encode( $u['mob'] ) ) . '"></div>', 'fn-ad--network' );
		}
		if ( 'adsense' === $p ) {
			$id = self::adsense_slots()[0][ $slot ] ?? '';
			if ( ! $id ) {
				return $out;
			}
			return $wrap( '<ins class="adsbygoogle" style="display:block" data-ad-client="' . esc_attr( self::client() ) . '" data-ad-slot="' . esc_attr( $id ) . '" data-ad-format="auto" data-full-width-responsive="true"></ins>', 'fn-ad--network' );
		}
		return $out;
	}

	/** Page-level key-values for Ad Manager. */
	private static function targeting() {
		$t = array( 'editorialos_page' => is_front_page() ? 'home' : ( is_singular() ? 'story' : ( is_search() ? 'search' : ( is_archive() ? 'archive' : 'other' ) ) ) );
		if ( is_singular() ) {
			$id          = get_queried_object_id();
			$t['editorialos_id']  = (string) $id;
			$cats        = get_the_category( $id );
			$t['editorialos_sec'] = $cats ? array_slice( wp_list_pluck( $cats, 'slug' ), 0, 5 ) : array();
			$tags        = get_the_tags( $id );
			$t['editorialos_tag'] = $tags && ! is_wp_error( $tags ) ? array_slice( wp_list_pluck( $tags, 'slug' ), 0, 10 ) : array();
			if ( taxonomy_exists( 'editorialos_location' ) ) {
				$loc = get_the_terms( $id, 'editorialos_location' );
				if ( $loc && ! is_wp_error( $loc ) ) {
					$t['editorialos_loc'] = array_slice( wp_list_pluck( $loc, 'slug' ), 0, 5 );
				}
			}
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term        = get_queried_object();
			$t['editorialos_sec'] = array( $term->slug );
		}
		return array_filter( $t, static fn( $v ) => array() !== $v && '' !== $v );
	}

	public static function assets() {
		if ( ! self::active() ) {
			return;
		}
		$p = (string) Settings::get( 'gam_provider', 'none' );
		if ( 'adsense' === $p ) {
			wp_enqueue_script( 'editorialos-adsense', 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' . rawurlencode( self::client() ), array(), null, array( 'strategy' => 'async', 'in_footer' => false ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's own versioned loader
			Assets::script( 'adsense-fill' );
			if ( Settings::get( 'gam_npa', false ) ) {
				wp_add_inline_script( 'editorialos-adsense', '(window.adsbygoogle=window.adsbygoogle||[]).requestNonPersonalizedAds=1;', 'before' );
			}
			// Google asks for crossorigin="anonymous" on the loader.
			add_filter(
				'script_loader_tag',
				static function ( $tag, $handle ) {
					return 'editorialos-adsense' === $handle && false === strpos( $tag, 'crossorigin' ) ? str_replace( ' src=', ' crossorigin="anonymous" src=', $tag ) : $tag;
				},
				10,
				2
			);
			return;
		}
		$pb = self::prebid();
		wp_enqueue_script( 'editorialos-gpt', 'https://securepubads.g.doubleclick.net/tag/js/gpt.js', array(), null, array( 'strategy' => 'async', 'in_footer' => false ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's own versioned loader
		if ( $pb ) {
			wp_enqueue_script( 'editorialos-prebid', esc_url_raw( (string) Settings::get( 'prebid_url' ) ), array(), null, array( 'strategy' => 'async', 'in_footer' => false ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the publisher's own build
		}
		wp_enqueue_script( 'editorialos-gam', EDITORIALOS_NEWSROOM_URL . 'assets/front/gam.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
		wp_localize_script(
			'editorialos-gam',
			'EditorialOSGAM',
			array(
				'lazy'      => (bool) Settings::get( 'gam_lazy', true ) && ! $pb,
				'single'    => (bool) Settings::get( 'gam_single', true ),
				'collapse'  => (bool) Settings::get( 'gam_collapse', true ),
				'npa'       => (bool) Settings::get( 'gam_npa', false ),
				'targeting' => self::targeting(),
				'prebid'    => $pb ? array( 'timeout' => (int) Settings::get( 'prebid_timeout', 1000 ), 'bidders' => $pb['bidders'], 'config' => isset( $pb['config'] ) && is_array( $pb['config'] ) ? $pb['config'] : new \stdClass() ) : null,
			)
		);
	}

	public static function hints( $urls, $type ) {
		if ( 'preconnect' === $type && self::active() ) {
			$urls[] = 'gam' === Settings::get( 'gam_provider' ) ? 'https://securepubads.g.doubleclick.net' : 'https://pagead2.googlesyndication.com';
		}
		return $urls;
	}
}
