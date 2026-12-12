<?php
/**
 * Ad manager: ads with placement, device and category targeting, a schedule, advertiser and campaign,
 * plus impression and click tracking. When no managed ad fits a placement, the placement's fallback HTML
 * (Advertisements › Placements) is shown; when that is empty too, nothing is printed.
 *
 * Impressions are counted by the browser when at least half the ad has been on screen for a moment.
 * Clicks on image ads go through /?editorialos_adclick=ID, which counts and redirects. Clicks inside third-party
 * code (AdSense, Ad Manager) cannot be seen and are reported by that network instead.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Ads {

	const CPT = 'editorialos_ad';

	const SLOTS = array(
		'header'     => 'Header leaderboard (728×90)',
		'home_mid'   => 'Homepage position 1 (billboard)',
		'home_2'     => 'Homepage position 2',
		'home_3'     => 'Homepage position 3',
		'article_top' => 'Story: above the text',
		'article_end' => 'Story: after the text',
		'sidebar'    => 'Article sidebar (300×250)',
		'in_article' => 'Inside articles (after paragraph N)',
		'footer'     => 'Footer banner',
		'archive'    => 'Inside story lists (archives & search)',
		'anchor'     => 'Phone anchor bar (bottom of the screen)',
	);

	/** Typical creative size for each placement (for the editor preview). */
	const SIZES = array( 'home_2' => '970×250', 'home_3' => '970×250', 'article_top' => '728×90', 'article_end' => '728×90', 'header' => '728×90', 'home_mid' => '970×250', 'sidebar' => '300×250', 'in_article' => '640×360', 'footer' => '728×90', 'archive' => '640×200', 'anchor' => '320×50' );

	const DAYS = array( 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun' );

	const DEVICES = array( 'all' => 'All devices', 'desktop' => 'Desktop & tablet only', 'mobile' => 'Phones only' );

	/** meta key (without _editorialos_ad_) => default */
	const FIELDS = array(
		'placement'  => 'header',
		'kind'       => 'image',
		'image'      => 0,
		'url'        => '',
		'alt'        => '',
		'html'       => '',
		'advertiser' => '',
		'campaign'   => '',
		'devices'    => 'all',
		'start'      => '',
		'end'        => '',
		'cats'       => array(),
		'weight'     => 1,
		'days'       => array(),
		'hour_from'  => '',
		'hour_to'    => '',
		'goal_imp'   => 0,
		'goal_clk'   => 0,
		'note'       => '',
		'pos'        => 0,
		'repeat'     => 0,
	);

	/** Homepage positions an "Ad slot" section can show. */
	const HOME_SLOTS = array( 'home_mid', 'home_2', 'home_3' );

	/** @var array picks per placement for this request, so position and creative always match */
	private static $picked = array();

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'the_content', array( __CLASS__, 'in_article' ), 30 );
		add_action( 'template_redirect', array( __CLASS__, 'click' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'admin_routes' ) );
		add_action( 'admin_post_editorialos_ad_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_editorialos_ad_status', array( __CLASS__, 'handle_status' ) );
		add_action( 'admin_post_editorialos_ad_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_editorialos_ads_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_editorialos_ad_duplicate', array( __CLASS__, 'handle_duplicate' ) );
		add_action( 'admin_post_editorialos_ads_bulk', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'editorialos_hourly', array( __CLASS__, 'check_goals' ) );
		add_action( 'save_post_' . self::CPT, static fn() => delete_transient( 'editorialos_ads' ) );
		add_action( 'deleted_post', static fn() => delete_transient( 'editorialos_ads' ) );
	}

	public static function register() {
		register_post_type(
			self::CPT,
			array(
				'label'           => 'Ads',
				'public'          => false,
				'show_ui'         => false,
				'show_in_rest'    => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
				'rewrite'         => false,
				'query_var'       => false,
			)
		);
	}

	/* ------------------------------------------------------------------ Data */

	public static function get( $id ) {
		$p = get_post( $id );
		if ( ! $p || self::CPT !== $p->post_type ) {
			return null;
		}
		$ad = array( 'id' => $p->ID, 'name' => $p->post_title, 'active' => 'publish' === $p->post_status );
		foreach ( self::FIELDS as $k => $def ) {
			$v        = get_post_meta( $p->ID, '_editorialos_ad_' . $k, true );
			$ad[ $k ] = '' === $v || null === $v ? $def : $v;
		}
		$ad['cats']   = array_map( 'intval', (array) $ad['cats'] );
		$ad['days']   = array_map( 'intval', (array) $ad['days'] );
		$ad['weight'] = max( 1, (int) $ad['weight'] );
		$ad['goal_imp'] = (int) $ad['goal_imp'];
		$ad['goal_clk'] = (int) $ad['goal_clk'];
		return $ad;
	}

	/** All active ads (cached for 5 minutes; cleared whenever an ad is saved). */
	public static function active() {
		$list = get_transient( 'editorialos_ads' );
		if ( false === $list ) {
			$list = array();
			foreach ( get_posts( array( 'post_type' => self::CPT, 'post_status' => 'publish', 'posts_per_page' => 300, 'fields' => 'ids', 'no_found_rows' => true ) ) as $id ) {
				$list[] = self::get( $id );
			}
			set_transient( 'editorialos_ads', $list, 5 * MINUTE_IN_SECONDS );
		}
		return $list;
	}

	/** Is the ad inside its schedule right now? */
	public static function running( array $ad ) {
		$now = current_time( 'Y-m-d H:i' );
		if ( ! ( ( '' === $ad['start'] || $ad['start'] <= $now ) && ( '' === $ad['end'] || $ad['end'] > $now ) ) ) {
			return false;
		}
		if ( ! empty( $ad['days'] ) && ! in_array( (int) current_time( 'w' ), array_map( 'intval', (array) $ad['days'] ), true ) ) {
			return false;
		}
		if ( '' !== (string) ( $ad['hour_from'] ?? '' ) && '' !== (string) ( $ad['hour_to'] ?? '' ) ) {
			$h    = (int) current_time( 'G' );
			$from = (int) $ad['hour_from'];
			$to   = (int) $ad['hour_to'];
			$in   = $from <= $to ? ( $h >= $from && $h < $to ) : ( $h >= $from || $h < $to ); // overnight windows wrap
			if ( ! $in ) {
				return false;
			}
		}
		return true;
	}

	/** Why an ad is not showing right now ('' when it is). */
	public static function status( array $ad ) {
		if ( ! $ad['active'] ) {
			return 'goal' === get_post_meta( $ad['id'], '_editorialos_ad_paused_by', true ) ? 'Goal reached' : 'Paused';
		}
		$now = current_time( 'Y-m-d H:i' );
		if ( $ad['end'] && $ad['end'] <= $now ) {
			return 'Ended';
		}
		if ( $ad['start'] && $ad['start'] > $now ) {
			return 'Scheduled';
		}
		return self::running( $ad ) ? '' : 'Outside its days/hours';
	}

	/** All-time totals for one ad: [impressions, clicks]. */
	public static function lifetime( $ad_id ) {
		global $wpdb;
		$t = Install::table( 'adev' );
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(impressions),0) AS i, COALESCE(SUM(clicks),0) AS c FROM $t WHERE ad_id = %d", $ad_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array( (int) $r->i, (int) $r->c );
	}

	/** Hourly: pause ads that reached their impression or click goal, and tell the ad managers. */
	public static function check_goals() {
		foreach ( self::active() as $ad ) {
			if ( ! $ad || ( ! $ad['goal_imp'] && ! $ad['goal_clk'] ) ) {
				continue;
			}
			list( $i, $c ) = self::lifetime( $ad['id'] );
			if ( ( $ad['goal_imp'] && $i >= $ad['goal_imp'] ) || ( $ad['goal_clk'] && $c >= $ad['goal_clk'] ) ) {
				wp_update_post( array( 'ID' => $ad['id'], 'post_status' => 'draft' ) );
				update_post_meta( $ad['id'], '_editorialos_ad_paused_by', 'goal' );
				delete_transient( 'editorialos_ads' );
				Audit::log( 'ad_goal_reached', 'ad ' . $ad['id'], sprintf( '%s: %d impressions, %d clicks', $ad['name'], $i, $c ) );
				Notify::send( Notify::users_with( 'editorialos_manage_ads' ), 'ad_goal', sprintf( 'Goal reached — paused: %s (%s impressions, %s clicks)', $ad['name'], number_format_i18n( $i ), number_format_i18n( $c ) ), admin_url( 'admin.php?page=editorialos-ads&view=edit&ad=' . $ad['id'] ), $ad['id'] );
			}
		}
	}

	/** Per-ad daily impressions for sparklines: ad_id => [n, …] oldest first. */
	public static function sparks( array $ids, $days = 14 ) {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$t    = Install::table( 'adev' );
		$now  = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$from = gmdate( 'Y-m-d', $now - ( $days - 1 ) * DAY_IN_SECONDS );
		$in   = implode( ',', array_map( 'intval', $ids ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ad_id, day, impressions FROM $t WHERE day >= %s AND ad_id IN ($in)", $from ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$map  = array();
		foreach ( $rows as $r ) {
			$map[ (int) $r->ad_id ][ $r->day ] = (int) $r->impressions;
		}
		$out = array();
		foreach ( $ids as $id ) {
			for ( $i = $days - 1; $i >= 0; $i-- ) {
				$out[ $id ][] = $map[ $id ][ gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS ) ] ?? 0;
			}
		}
		return $out;
	}

	/** What each placement serves right now: slot => [running ads, fallback HTML?]. */
	public static function fill() {
		$out = array();
		foreach ( array_keys( self::SLOTS ) as $slot ) {
			$out[ $slot ] = array( 0, '' !== self::fallback( $slot ) );
		}
		foreach ( self::active() as $ad ) {
			if ( $ad && isset( $out[ $ad['placement'] ] ) && self::running( $ad ) ) {
				++$out[ $ad['placement'] ][0];
			}
		}
		return $out;
	}

	/** Categories of the page being shown (a story's categories, or the category archive with its ancestors). */
	private static function context_cats() {
		if ( is_singular() ) {
			return wp_list_pluck( get_the_category( get_queried_object_id() ), 'term_id' );
		}
		if ( is_category() ) {
			$id = get_queried_object_id();
			return array_merge( array( $id ), get_ancestors( $id, 'category' ) );
		}
		return array();
	}

	private static function weighted( array $ads ) {
		if ( ! $ads ) {
			return null;
		}
		$total = array_sum( array_column( $ads, 'weight' ) );
		$r     = wp_rand( 1, max( 1, $total ) );
		foreach ( $ads as $ad ) {
			$r -= $ad['weight'];
			if ( $r <= 0 ) {
				return $ad;
			}
		}
		return end( $ads );
	}

	/** Pick ads for a placement: [desktop ad, mobile ad] (the same ad when it targets all devices). */
	public static function pick( $slot ) {
		if ( isset( self::$picked[ $slot ] ) ) {
			return self::$picked[ $slot ];
		}
		self::$picked[ $slot ] = self::pick_fresh( $slot );
		return self::$picked[ $slot ];
	}

	/** Where an ad goes inside stories (paragraph) or lists (story number): the picked ad's own choice, else the site setting. @return array [position, repeat every] */
	public static function position( $slot, $default ) {
		list( $d, $m ) = self::pick( $slot );
		$ad = $d ? $d : $m;
		$pos = $ad && (int) $ad['pos'] > 0 ? (int) $ad['pos'] : max( 1, (int) $default );
		$rep = $ad && (int) $ad['repeat'] > 0 ? (int) $ad['repeat'] : ( 'in_article' === $slot ? (int) Settings::get( 'ad_in_article_every', 0 ) : 0 );
		return array( $pos, max( 0, $rep ) );
	}

	private static function pick_fresh( $slot ) {
		$cats = self::context_cats();
		$fit  = array();
		foreach ( self::active() as $ad ) {
			if ( ! $ad || $ad['placement'] !== $slot || ! self::running( $ad ) ) {
				continue;
			}
			if ( $ad['cats'] && ! array_intersect( $ad['cats'], $cats ) ) {
				continue;
			}
			if ( 'image' === $ad['kind'] && ! $ad['image'] ) {
				continue;
			}
			if ( 'html' === $ad['kind'] && '' === Guard::html( $ad['html'] ) ) {
				continue;
			}
			$fit[] = $ad;
		}
		// Targeted ads win over run-of-site ads.
		$targeted = array_filter( $fit, static fn( $a ) => (bool) $a['cats'] );
		$pool     = $targeted ? $targeted : $fit;
		$desk     = self::weighted( array_values( array_filter( $pool, static fn( $a ) => 'mobile' !== $a['devices'] ) ) );
		$mob      = $desk && 'all' === $desk['devices'] ? $desk : self::weighted( array_values( array_filter( $pool, static fn( $a ) => 'desktop' !== $a['devices'] ) ) );
		return array( $desk, $mob );
	}

	public static function has( $slot ) {
		list( $d, $m ) = self::pick( $slot );
		return $d || $m || '' !== self::fallback( $slot );
	}

	/** The placement's own HTML, shown when no ad fits it. */
	private static function fallback( $slot ) {
		return Guard::html( Settings::get( 'ad_' . $slot, '' ) );
	}

	private static function creative( array $ad ) {
		if ( 'html' === $ad['kind'] ) {
			return Guard::html( $ad['html'] ); // filtered again on output
		}
		$img = wp_get_attachment_image( (int) $ad['image'], 'full', false, array( 'alt' => $ad['alt'] ? $ad['alt'] : $ad['advertiser'], 'loading' => 'lazy', 'class' => 'fn-ad__img' ) );
		return $ad['url'] ? '<a href="' . esc_url( add_query_arg( 'editorialos_adclick', $ad['id'], home_url( '/' ) ) ) . '" target="_blank" rel="sponsored noopener">' . $img . '</a>' : $img;
	}

	public static function render( $slot ) {
		if ( ! isset( self::SLOTS[ $slot ] ) ) {
			return '';
		}
		list( $desk, $mob ) = self::pick( $slot );
		$label = (string) Settings::get( 'ads_label', 'Advertisement' );
		$cls   = 'fn-ad fn-ad--' . str_replace( '_', '-', $slot );
		$wrap  = static function ( $inner, $extra = '', $ad = null ) use ( $label, $cls ) {
			return '<aside class="' . esc_attr( trim( $cls . ' ' . $extra ) ) . '" aria-label="' . esc_attr( $label ? $label : 'Advertisement' ) . '"' . ( $ad ? ' data-fn-ad="' . (int) $ad['id'] . '"' : '' ) . '>'
				. ( $label ? '<span class="fn-ad__label">' . esc_html( $label ) . ( $ad && $ad['advertiser'] ? ' · ' . esc_html( $ad['advertiser'] ) : '' ) . '</span>' : '' )
				. '<div class="fn-ad__slot">' . $inner . '</div></aside>';
		};
		$out = '';
		if ( $desk && $mob && $desk['id'] === $mob['id'] ) {
			$out = $wrap( self::creative( $desk ), '', $desk );
		} else {
			$fallback = self::fallback( $slot );
			$d_html   = $desk ? $wrap( self::creative( $desk ), 'fn-ad--desktop-only', $desk ) : ( '' !== trim( $fallback ) ? $wrap( $fallback, 'fn-ad--desktop-only' ) : '' );
			$m_html   = $mob ? $wrap( self::creative( $mob ), 'fn-ad--mobile-only', $mob ) : ( '' !== trim( $fallback ) ? $wrap( $fallback, 'fn-ad--mobile-only' ) : '' );
			if ( ! $desk && ! $mob ) {
				$out = '' !== trim( $fallback ) ? $wrap( $fallback ) : '';
			} else {
				$out = $d_html . $m_html;
			}
		}
		/**
		 * Final HTML for a slot. $out is '' when no direct-sold ad or fallback HTML fills it, so
		 * networks (Ad Manager, AdSense) can fill unsold space. $wrap( $inner, $extra_class ) adds the label wrapper.
		 */
		return (string) apply_filters( 'editorialos_ad_html', $out, $slot, $wrap );
	}

	public static function in_article( $content ) {
		if ( ! is_singular( Content::story_types() ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( Content::meta( get_the_ID(), 'sponsored' ) ) {
			return $content; // no third-party ads inside sponsored content
		}
		$top = self::render( 'article_top' );
		$end = self::render( 'article_end' );
		$ad  = self::render( 'in_article' );
		if ( '' !== $ad ) {
			list( $after, $every ) = self::position( 'in_article', (int) Settings::get( 'ad_in_article_after', 4 ) );
			$parts = explode( '</p>', $content );
			$last  = count( $parts ) - 1;
			if ( $last > $after ) {
				$out   = '';
				$count = 0;
				foreach ( $parts as $i => $part ) {
					$out .= $part . ( $i < $last ? '</p>' : '' );
					$n    = $i + 1;
					if ( $i < $last - 1 && ( $n === $after || ( $every && $n > $after && 0 === ( $n - $after ) % $every ) ) && $count < 6 ) {
						$out .= $ad;
						++$count;
					}
				}
				$content = $out;
			}
		}
		return $top . $content . $end;
	}

	/* ------------------------------------------------------------------ Tracking */

	private static function countable() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $ua || preg_match( '/bot|crawl|spider|slurp|preview|monitor|headless|facebookexternalhit|whatsapp/i', $ua ) ) {
			return false;
		}
		return ! ( is_user_logged_in() && current_user_can( 'edit_posts' ) );
	}

	public static function count( $ad_id, $field, $n = 1 ) {
		global $wpdb;
		$t   = Install::table( 'adev' );
		$col = 'clicks' === $field ? 'clicks' : 'impressions';
		$wpdb->query( $wpdb->prepare( "INSERT INTO $t (ad_id, day, $col) VALUES (%d, %s, %d) ON DUPLICATE KEY UPDATE $col = $col + VALUES($col)", $ad_id, current_time( 'Y-m-d' ), $n ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $col is one of two literals
	}

	/** /?editorialos_adclick=ID — count the click and go to the advertiser. */
	public static function click() {
		if ( empty( $_GET['editorialos_adclick'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$ad = self::get( absint( $_GET['editorialos_adclick'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $ad || ! $ad['url'] ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		if ( $ad['active'] && self::countable() && Guard::rate( 'ad_click', 30, HOUR_IN_SECONDS ) ) {
			self::count( $ad['id'], 'clicks' );
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		wp_redirect( $ad['url'], 302, 'Sumcoders Newsroom' ); // phpcs:ignore WordPress.Security.SafeRedirect -- advertiser URL stored by an ad manager
		exit;
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/ad-events',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'args'                => array( 'ids' => array( 'type' => 'string', 'required' => true, 'maxLength' => 200 ) ),
				'callback'            => static function ( $req ) {
					if ( ! self::countable() || ! Guard::rate( 'ad_events', 300, HOUR_IN_SECONDS ) ) {
						return array( 'ok' => false );
					}
					$ids    = array_slice( array_unique( array_filter( array_map( 'absint', explode( ',', (string) $req['ids'] ) ) ) ), 0, 10 );
					$active = wp_list_pluck( array_filter( self::active() ), 'id' );
					$n      = 0;
					foreach ( $ids as $id ) {
						if ( in_array( $id, $active, true ) ) {
							self::count( $id, 'impressions' );
							++$n;
						}
					}
					return array( 'ok' => true, 'counted' => $n );
				},
			)
		);
	}

	public static function handle_duplicate() {
		$id = isset( $_POST['ad'] ) ? absint( $_POST['ad'] ) : 0;
		check_admin_referer( 'editorialos_ad_row_' . $id );
		self::need();
		$ad = self::get( $id );
		if ( ! $ad ) {
			wp_safe_redirect( admin_url( 'admin.php?page=editorialos-ads&view=list' ) );
			exit;
		}
		$new = wp_insert_post( array( 'post_type' => self::CPT, 'post_title' => $ad['name'] . ' (copy)', 'post_status' => 'draft' ) );
		foreach ( self::FIELDS as $k => $def ) {
			update_post_meta( $new, '_editorialos_ad_' . $k, $ad[ $k ] );
		}
		Audit::log( 'ad_duplicated', 'ad ' . $id, 'as ad ' . $new );
		Admin\Admin::toast( 'success', 'Copied as a paused ad. Change what you need and switch it on.' );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-ads&view=edit&ad=' . $new ) );
		exit;
	}

	public static function handle_bulk() {
		global $wpdb;
		check_admin_referer( 'editorialos_ads_bulk' );
		self::need();
		$ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', (array) $_POST['ids'] ) ) : array();
		$do  = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
		$n   = 0;
		foreach ( $ids as $id ) {
			if ( get_post_type( $id ) !== self::CPT ) {
				continue;
			}
			if ( 'run' === $do || 'pause' === $do ) {
				wp_update_post( array( 'ID' => $id, 'post_status' => 'run' === $do ? 'publish' : 'draft' ) );
				delete_post_meta( $id, '_editorialos_ad_paused_by' );
				++$n;
			} elseif ( 'delete' === $do ) {
				wp_delete_post( $id, true );
				$wpdb->delete( Install::table( 'adev' ), array( 'ad_id' => $id ), array( '%d' ) );
				++$n;
			}
		}
		delete_transient( 'editorialos_ads' );
		Audit::log( 'ads_bulk', $do, implode( ',', $ids ) );
		Admin\Admin::toast( $n ? 'success' : 'error', $n ? sprintf( '%d ad(s) updated.', $n ) : 'Choose an action and at least one ad.' );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-ads&view=list' ) );
		exit;
	}

	/** REST for the ads screens: instant run/pause, and the overview figures for live refresh. */
	public static function admin_routes() {
		$can = static fn() => current_user_can( 'editorialos_manage_ads' );
		register_rest_route(
			'editorialos/v1',
			'/ads/(?P<id>\d+)/toggle',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'callback'            => static function ( $req ) {
					$ad = self::get( (int) $req['id'] );
					if ( ! $ad ) {
						return new \WP_Error( 'editorialos_ad', 'Ad not found.', array( 'status' => 404 ) );
					}
					wp_update_post( array( 'ID' => $ad['id'], 'post_status' => $ad['active'] ? 'draft' : 'publish' ) );
					delete_post_meta( $ad['id'], '_editorialos_ad_paused_by' );
					delete_transient( 'editorialos_ads' );
					Audit::log( $ad['active'] ? 'ad_paused' : 'ad_activated', 'ad ' . $ad['id'], $ad['name'] );
					$now = self::get( $ad['id'] );
					return array( 'active' => $now['active'], 'status' => self::status( $now ) );
				},
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/ads/overview',
			array(
				'methods'             => 'GET',
				'permission_callback' => $can,
				'callback'            => static fn() => self::overview(),
			)
		);
	}

	/** Figures for the Advertising overview. */
	public static function overview() {
		$today = self::totals( 1 );
		$week  = self::totals( 7 );
		$prev  = self::totals( 14 );
		$sum   = static fn( $t, $k ) => array_sum( array_column( $t, $k ) );
		$ser   = self::series( 14 );
		$ads   = array();
		foreach ( get_posts( array( 'post_type' => self::CPT, 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 300, 'fields' => 'ids' ) ) as $id ) {
			$ad = self::get( $id );
			list( $i, $c ) = $week[ $id ] ?? array( 0, 0 );
			$life = self::lifetime( $id );
			$ads[] = array( 'id' => $id, 'name' => $ad['name'], 'advertiser' => $ad['advertiser'], 'placement' => $ad['placement'], 'kind' => $ad['kind'], 'status' => self::status( $ad ), 'active' => $ad['active'], 'i' => $i, 'c' => $c, 'end' => $ad['end'], 'goal' => $ad['goal_imp'] ? array( $life[0], $ad['goal_imp'], 'impressions' ) : ( $ad['goal_clk'] ? array( $life[1], $ad['goal_clk'], 'clicks' ) : null ), 'url' => admin_url( 'admin.php?page=editorialos-ads&view=edit&ad=' . $id ) );
		}
		$w_i = $sum( $week, 0 );
		$w_c = $sum( $week, 1 );
		return array(
			'generated' => time(),
			'kpi'       => array(
				'today_i' => $sum( $today, 0 ),
				'today_c' => $sum( $today, 1 ),
				'week_i'  => $w_i,
				'week_c'  => $w_c,
				'prev_i'  => $sum( $prev, 0 ) - $w_i,
				'ctr'     => self::ctr( $w_i, $w_c ),
				'running' => count( array_filter( $ads, static fn( $a ) => '' === $a['status'] ) ),
				'total'   => count( $ads ),
			),
			'labels'    => array_map( static fn( $d ) => wp_date( 'j M', strtotime( $d ) ), array_keys( $ser ) ),
			'imp'       => array_column( array_values( $ser ), 0 ),
			'clk'       => array_column( array_values( $ser ), 1 ),
			'fill'      => self::fill(),
			'slots'     => self::SLOTS,
			'ads'       => $ads,
		);
	}

	/* ------------------------------------------------------------------ Reports */

	/** Per-ad totals: ad_id => [impressions, clicks] since N days ago. */
	public static function totals( $days = 30 ) {
		global $wpdb;
		$t    = Install::table( 'adev' );
		$from = gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $days - 1 ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$out  = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT ad_id, SUM(impressions) AS i, SUM(clicks) AS c FROM $t WHERE day >= %s GROUP BY ad_id", $from ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ (int) $r->ad_id ] = array( (int) $r->i, (int) $r->c );
		}
		return $out;
	}

	/** Daily impressions and clicks for all ads (or one): [day => [i, c]]. */
	public static function series( $days = 30, $ad_id = 0 ) {
		global $wpdb;
		$t    = Install::table( 'adev' );
		$now  = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$from = gmdate( 'Y-m-d', $now - ( $days - 1 ) * DAY_IN_SECONDS );
		$rows = $ad_id
			? $wpdb->get_results( $wpdb->prepare( "SELECT day, SUM(impressions) AS i, SUM(clicks) AS c FROM $t WHERE day >= %s AND ad_id = %d GROUP BY day", $from, $ad_id ), OBJECT_K ) // phpcs:ignore WordPress.DB.PreparedSQL
			: $wpdb->get_results( $wpdb->prepare( "SELECT day, SUM(impressions) AS i, SUM(clicks) AS c FROM $t WHERE day >= %s GROUP BY day", $from ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$d         = gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS );
			$out[ $d ] = isset( $rows[ $d ] ) ? array( (int) $rows[ $d ]->i, (int) $rows[ $d ]->c ) : array( 0, 0 );
		}
		return $out;
	}

	public static function ctr( $i, $c ) {
		return $i ? round( $c / $i * 100, 2 ) . '%' : '—';
	}

	/* ------------------------------------------------------------------ Admin actions */

	private static function need() {
		if ( ! current_user_can( 'editorialos_manage_ads' ) ) {
			wp_die( esc_html__( 'You cannot manage ads.', 'sumcoders-newsroom' ), 403 );
		}
	}

	private static function clean_dt( $v ) {
		$v = str_replace( 'T', ' ', trim( (string) $v ) );
		return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v ) ? $v : '';
	}

	public static function handle_save() {
		$id = isset( $_POST['ad'] ) ? absint( $_POST['ad'] ) : 0;
		check_admin_referer( 'editorialos_ad_save_' . $id );
		self::need();
		$in   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cleaned per field below
		$name = sanitize_text_field( (string) ( $in['name'] ?? '' ) );
		$back = admin_url( 'admin.php?page=editorialos-ads&view=edit' . ( $id ? '&ad=' . $id : '' ) );
		if ( '' === $name ) {
			Admin\Admin::toast( 'error', 'Give the ad a name.' );
			wp_safe_redirect( $back );
			exit;
		}
		$m = array(
			'placement'  => isset( self::SLOTS[ $in['placement'] ?? '' ] ) ? $in['placement'] : 'header',
			'kind'       => 'html' === ( $in['kind'] ?? '' ) ? 'html' : 'image',
			'image'      => absint( $in['image'] ?? 0 ),
			'url'        => esc_url_raw( trim( (string) ( $in['url'] ?? '' ) ), array( 'http', 'https' ) ),
			'alt'        => mb_substr( sanitize_text_field( (string) ( $in['alt'] ?? '' ) ), 0, 160 ),
			'html'       => Guard::html( $in['html'] ?? '' ),
			'advertiser' => mb_substr( sanitize_text_field( (string) ( $in['advertiser'] ?? '' ) ), 0, 120 ),
			'campaign'   => mb_substr( sanitize_text_field( (string) ( $in['campaign'] ?? '' ) ), 0, 120 ),
			'devices'    => isset( self::DEVICES[ $in['devices'] ?? '' ] ) ? $in['devices'] : 'all',
			'start'      => self::clean_dt( $in['start'] ?? '' ),
			'end'        => self::clean_dt( $in['end'] ?? '' ),
			'cats'       => array_values( array_filter( array_map( 'absint', (array) ( $in['cats'] ?? array() ) ) ) ),
			'weight'     => min( 10, max( 1, (int) ( $in['weight'] ?? 1 ) ) ),
			'days'       => array_values( array_intersect( array_map( 'intval', (array) ( $in['days'] ?? array() ) ), array_keys( self::DAYS ) ) ),
			'hour_from'  => isset( $in['hour_from'] ) && '' !== $in['hour_from'] ? min( 23, max( 0, (int) $in['hour_from'] ) ) : '',
			'hour_to'    => isset( $in['hour_to'] ) && '' !== $in['hour_to'] ? min( 24, max( 0, (int) $in['hour_to'] ) ) : '',
			'goal_imp'   => max( 0, (int) ( $in['goal_imp'] ?? 0 ) ),
			'goal_clk'   => max( 0, (int) ( $in['goal_clk'] ?? 0 ) ),
			'note'       => mb_substr( sanitize_textarea_field( (string) ( $in['note'] ?? '' ) ), 0, 500 ),
			'pos'        => min( 50, max( 0, (int) ( $in['pos'] ?? 0 ) ) ),
			'repeat'     => min( 20, max( 0, (int) ( $in['repeat'] ?? 0 ) ) ),
		);
		if ( 7 === count( $m['days'] ) ) {
			$m['days'] = array();
		}
		if ( ( '' === $m['hour_from'] ) !== ( '' === $m['hour_to'] ) || ( '' !== $m['hour_from'] && $m['hour_from'] === $m['hour_to'] ) ) {
			$m['hour_from'] = '';
			$m['hour_to']   = '';
		}
		if ( 'image' === $m['kind'] && ( ! $m['image'] || ! wp_attachment_is_image( $m['image'] ) ) ) {
			Admin\Admin::toast( 'error', 'Choose the banner image.' );
			wp_safe_redirect( $back );
			exit;
		}
		if ( 'html' === $m['kind'] && '' === trim( $m['html'] ) ) {
			Admin\Admin::toast( 'error', 'Paste the ad code.' );
			wp_safe_redirect( $back );
			exit;
		}
		if ( $m['start'] && $m['end'] && $m['end'] <= $m['start'] ) {
			Admin\Admin::toast( 'error', 'The end of the schedule must be after its start.' );
			wp_safe_redirect( $back );
			exit;
		}
		$status = ! empty( $in['active'] ) ? 'publish' : 'draft';
		if ( 'publish' === $status && $id ) {
			delete_post_meta( $id, '_editorialos_ad_paused_by' );
		}
		$id     = wp_insert_post( array( 'ID' => $id && get_post_type( $id ) === self::CPT ? $id : 0, 'post_type' => self::CPT, 'post_title' => $name, 'post_status' => $status ), true );
		if ( is_wp_error( $id ) ) {
			Admin\Admin::toast( 'error', $id->get_error_message() );
			wp_safe_redirect( $back );
			exit;
		}
		foreach ( $m as $k => $v ) {
			update_post_meta( $id, '_editorialos_ad_' . $k, $v );
		}
		delete_transient( 'editorialos_ads' );
		Audit::log( 'ad_saved', 'ad ' . $id, $name . ' · ' . $m['placement'] . ' · ' . $status );
		Admin\Admin::toast( 'success', 'publish' === $status ? 'Ad saved and running.' : 'Ad saved (paused).' );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-ads' ) );
		exit;
	}

	public static function handle_status() {
		$id = isset( $_POST['ad'] ) ? absint( $_POST['ad'] ) : 0;
		check_admin_referer( 'editorialos_ad_row_' . $id );
		self::need();
		$ad = self::get( $id );
		if ( $ad ) {
			wp_update_post( array( 'ID' => $id, 'post_status' => $ad['active'] ? 'draft' : 'publish' ) );
			delete_post_meta( $id, '_editorialos_ad_paused_by' );
			delete_transient( 'editorialos_ads' );
			Audit::log( $ad['active'] ? 'ad_paused' : 'ad_activated', 'ad ' . $id, $ad['name'] );
			Admin\Admin::toast( 'success', $ad['active'] ? 'Ad paused.' : 'Ad is running.' );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-ads' ) );
		exit;
	}

	public static function handle_delete() {
		global $wpdb;
		$id = isset( $_POST['ad'] ) ? absint( $_POST['ad'] ) : 0;
		check_admin_referer( 'editorialos_ad_row_' . $id );
		self::need();
		$ad = self::get( $id );
		if ( $ad ) {
			wp_delete_post( $id, true );
			$wpdb->delete( Install::table( 'adev' ), array( 'ad_id' => $id ), array( '%d' ) );
			delete_transient( 'editorialos_ads' );
			Audit::log( 'ad_deleted', 'ad ' . $id, $ad['name'] );
			Admin\Admin::toast( 'success', 'Ad and its statistics deleted.' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-ads' ) );
		exit;
	}

	public static function handle_export() {
		check_admin_referer( 'editorialos_ads_export' );
		self::need();
		$days = isset( $_GET['days'] ) ? min( 400, max( 1, absint( $_GET['days'] ) ) ) : 30;
		$tot  = self::totals( $days );
		Audit::log( 'ads_export', 'csv', $days . ' days' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ad-report-' . $days . 'd-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out  = fopen( 'php://output', 'w' );
		$safe = static fn( $v ) => preg_match( '/^[=+\-@\t\r]/', (string) $v ) ? "'" . $v : $v;
		fputcsv( $out, array( 'ad_id', 'ad', 'advertiser', 'campaign', 'placement', 'devices', 'status', 'start', 'end', 'impressions', 'clicks', 'ctr' ) );
		foreach ( get_posts( array( 'post_type' => self::CPT, 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 1000, 'fields' => 'ids' ) ) as $id ) {
			$ad = self::get( $id );
			list( $i, $c ) = $tot[ $id ] ?? array( 0, 0 );
			fputcsv( $out, array( $id, $safe( $ad['name'] ), $safe( $ad['advertiser'] ), $safe( $ad['campaign'] ), $ad['placement'], $ad['devices'], $ad['active'] ? 'running' : 'paused', $ad['start'], $ad['end'], $i, $c, self::ctr( $i, $c ) ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
