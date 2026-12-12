<?php
/**
 * Article analytics: one counter per story per day. No cookies, no IPs stored.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Metrics {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'editorialos_daily', array( __CLASS__, 'prune' ) );
		add_action( 'admin_post_editorialos_analytics_export', array( __CLASS__, 'export' ) );
	}

	/** Views per story within N days: [[post_id, views], …] highest first. */
	public static function top_counts( $days = 30, $limit = 20, $offset = 0 ) {
		global $wpdb;
		$t    = Install::table( 'metrics' );
		$from = gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $days - 1 ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		return $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, SUM(m.views) AS views FROM $t m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.day >= %s GROUP BY m.post_id ORDER BY views DESC LIMIT %d OFFSET %d", $from, $limit, $offset ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Views grouped by a taxonomy's terms within N days: [[name, views], …]. */
	public static function by_term( $days = 30, $taxonomy = 'category', $limit = 10 ) {
		global $wpdb;
		$t    = Install::table( 'metrics' );
		$from = gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $days - 1 ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		return $wpdb->get_results( $wpdb->prepare( "SELECT tm.name, SUM(m.views) AS views FROM $t m JOIN {$wpdb->term_relationships} tr ON tr.object_id = m.post_id JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s JOIN {$wpdb->terms} tm ON tm.term_id = tt.term_id WHERE m.day >= %s GROUP BY tt.term_id ORDER BY views DESC LIMIT %d", $taxonomy, $from, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Views grouped by story author within N days. */
	public static function by_author( $days = 30, $limit = 10 ) {
		global $wpdb;
		$t    = Install::table( 'metrics' );
		$from = gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $days - 1 ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		return $wpdb->get_results( $wpdb->prepare( "SELECT p.post_author AS user_id, SUM(m.views) AS views, COUNT(DISTINCT m.post_id) AS stories FROM $t m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.day >= %s GROUP BY p.post_author ORDER BY views DESC LIMIT %d", $from, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** CSV: one row per story with views in the chosen period. */
	public static function export() {
		check_admin_referer( 'editorialos_analytics_export' );
		if ( ! current_user_can( 'editorialos_view_analytics' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$days = isset( $_GET['days'] ) ? min( 400, max( 1, absint( $_GET['days'] ) ) ) : 30;
		Audit::log( 'analytics_export', 'csv', $days . ' days' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="article-views-' . $days . 'd-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out  = fopen( 'php://output', 'w' );
		$safe = static fn( $v ) => preg_match( '/^[=+\-@\t\r]/', (string) $v ) ? "'" . $v : $v;
		fputcsv( $out, array( 'post_id', 'title', 'author', 'categories', 'published', 'url', 'views_' . $days . 'd' ) );
		foreach ( self::top_counts( $days, 5000 ) as $r ) {
			$p = get_post( (int) $r->post_id );
			if ( ! $p ) {
				continue;
			}
			fputcsv( $out, array( $p->ID, $safe( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ), $safe( get_the_author_meta( 'display_name', $p->post_author ) ), $safe( implode( '; ', wp_list_pluck( get_the_category( $p->ID ), 'name' ) ) ), $p->post_date, get_permalink( $p ), (int) $r->views ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/view',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'args'                => array( 'id' => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ), 'ref' => array( 'type' => 'string', 'default' => '', 'maxLength' => 2048 ) ),
				'callback'            => static function ( $req ) {
					$id = (int) $req['id'];
					$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
					if ( '' === $ua || preg_match( '/bot|crawl|spider|slurp|preview|monitor|headless/i', $ua ) ) {
						return array( 'ok' => false );
					}
					$p = get_post( $id );
					if ( ! $p || 'publish' !== $p->post_status || ! in_array( $p->post_type, Content::story_types(), true ) ) {
						return array( 'ok' => false );
					}
					if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
						return array( 'ok' => false ); // the newsroom reading its own stories is not readership
					}
					if ( ! Guard::rate( 'view', 200, HOUR_IN_SECONDS ) ) {
						return array( 'ok' => false ); // one connection cannot inflate the counts
					}
					self::hit( $id );
					$ref = isset( $req['ref'] ) ? (string) $req['ref'] : '';
					self::dims( $ua, $ref );
					self::realtime( $id );
					return array( 'ok' => true );
				},
			)
		);
	}

	const SEARCH = array( 'google', 'bing', 'duckduckgo', 'yahoo', 'yandex', 'baidu', 'ecosia', 'brave', 'startpage' );
	const SOCIAL = array( 'facebook.com' => 'Facebook', 'fb.com' => 'Facebook', 'm.facebook.com' => 'Facebook', 'l.facebook.com' => 'Facebook', 't.co' => 'X', 'x.com' => 'X', 'twitter.com' => 'X', 'linkedin.com' => 'LinkedIn', 'lnkd.in' => 'LinkedIn', 'instagram.com' => 'Instagram', 'l.instagram.com' => 'Instagram', 'whatsapp.com' => 'WhatsApp', 'wa.me' => 'WhatsApp', 't.me' => 'Telegram', 'telegram.org' => 'Telegram', 'tiktok.com' => 'TikTok', 'youtube.com' => 'YouTube', 'reddit.com' => 'Reddit', 'threads.net' => 'Threads' );

	public static function device( $ua ) {
		if ( preg_match( '/iPad|Tablet|Kindle|Silk|PlayBook|Android(?!.*Mobile)/i', $ua ) ) {
			return 'tablet';
		}
		if ( preg_match( '/Mobile|iPhone|iPod|Android|Opera Mini|IEMobile|BlackBerry/i', $ua ) ) {
			return 'mobile';
		}
		return 'desktop';
	}

	/** [source kind, referrer host or label] from document.referrer. */
	public static function source( $ref ) {
		$host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		if ( '' === $host ) {
			return array( 'direct', '' );
		}
		$own = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		if ( $host === $own ) {
			return array( 'internal', '' );
		}
		foreach ( self::SOCIAL as $h => $name ) {
			if ( $host === $h || str_ends_with( $host, '.' . $h ) ) {
				return array( 'social', $name );
			}
		}
		foreach ( self::SEARCH as $s ) {
			if ( preg_match( '/(^|\.)' . $s . '\./', $host ) ) {
				return array( 'search', ucfirst( $s ) );
			}
		}
		if ( str_contains( $host, 'news.google' ) ) {
			return array( 'search', 'Google News' );
		}
		return array( 'referral', mb_substr( $host, 0, 100 ) );
	}

	private static function bump( $dim, $key ) {
		global $wpdb;
		$t = Install::table( 'vstats' );
		$wpdb->query( $wpdb->prepare( "INSERT INTO $t (day, dim, dkey, views) VALUES (%s, %s, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1", current_time( 'Y-m-d' ), $dim, $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function dims( $ua, $ref ) {
		self::bump( 'device', self::device( $ua ) );
		list( $kind, $name ) = self::source( $ref );
		self::bump( 'source', $kind );
		if ( $name ) {
			self::bump( 'ref', $name );
		}
	}

	/** Views by one dimension within N days: [[dkey, views], …]. */
	public static function by_dim( $dim, $days = 30, $limit = 10 ) {
		global $wpdb;
		$t    = Install::table( 'vstats' );
		$from = gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $days - 1 ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		return $wpdb->get_results( $wpdb->prepare( "SELECT dkey AS name, SUM(views) AS views FROM $t WHERE dim = %s AND day >= %s GROUP BY dkey ORDER BY views DESC LIMIT %d", $dim, $from, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* Real time: views per 5-minute bucket for the last hour, kept in one small option (approximate under heavy load). */
	const RT = 'editorialos_realtime';

	public static function realtime( $post_id ) {
		$now  = (int) floor( time() / 300 );
		$data = get_option( self::RT, array() );
		$data = is_array( $data ) ? $data : array();
		foreach ( array_keys( $data ) as $b ) {
			if ( (int) $b < $now - 11 ) {
				unset( $data[ $b ] );
			}
		}
		$cur = $data[ $now ] ?? array( 'n' => 0, 'p' => array() );
		++$cur['n'];
		if ( isset( $cur['p'][ $post_id ] ) || count( $cur['p'] ) < 60 ) {
			$cur['p'][ $post_id ] = ( $cur['p'][ $post_id ] ?? 0 ) + 1;
		}
		$data[ $now ] = $cur;
		update_option( self::RT, $data, false );
	}

	/** ['series' => 12 bucket counts, oldest first, 'last30' => views in 30 min, 'top' => [post_id => views in the hour]] */
	public static function realtime_data() {
		$now  = (int) floor( time() / 300 );
		$data = get_option( self::RT, array() );
		$data = is_array( $data ) ? $data : array();
		$series = array();
		$top    = array();
		for ( $b = $now - 11; $b <= $now; $b++ ) {
			$series[] = (int) ( $data[ $b ]['n'] ?? 0 );
			foreach ( $data[ $b ]['p'] ?? array() as $pid => $n ) {
				$top[ $pid ] = ( $top[ $pid ] ?? 0 ) + $n;
			}
		}
		arsort( $top );
		return array( 'series' => $series, 'last30' => array_sum( array_slice( $series, -6 ) ), 'top' => array_slice( $top, 0, 6, true ) );
	}

	public static function hit( $post_id, $n = 1, $day = null ) {
		global $wpdb;
		$t   = Install::table( 'metrics' );
		$day = $day ? $day : current_time( 'Y-m-d' );
		$ok  = $wpdb->query( $wpdb->prepare( "UPDATE $t SET views = views + %d WHERE post_id = %d AND day = %s", $n, $post_id, $day ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		if ( ! $ok ) {
			$wpdb->suppress_errors( true );
			$ins = $wpdb->insert( $t, array( 'post_id' => $post_id, 'day' => $day, 'views' => $n ), array( '%d', '%s', '%d' ) );
			$wpdb->suppress_errors( false );
			if ( ! $ins ) { // someone else inserted it first
				$wpdb->query( $wpdb->prepare( "UPDATE $t SET views = views + %d WHERE post_id = %d AND day = %s", $n, $post_id, $day ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
			}
		}
	}

	/** @return int[] post IDs */
	public static function top( $count = 5, $days = 7 ) {
		global $wpdb;
		$t   = Install::table( 'metrics' );
		$p   = $wpdb->posts;
		$from = gmdate( 'Y-m-d', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT m.post_id FROM $t m JOIN $p p ON p.ID = m.post_id AND p.post_status = 'publish' WHERE m.day >= %s GROUP BY m.post_id ORDER BY SUM(m.views) DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
					$from,
					$count
				)
			)
		);
	}

	public static function total( $post_id = 0, $days = 30 ) {
		global $wpdb;
		$t    = Install::table( 'metrics' );
		$from = gmdate( 'Y-m-d', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		if ( $post_id ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(views),0) FROM $t WHERE post_id = %d AND day >= %s", $post_id, $from ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(views),0) FROM $t WHERE day >= %s", $from ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
	}

	/** Views per day for the dashboard chart: [Y-m-d => n] for the last N days, zero-filled. */
	public static function series( $days = 14 ) {
		global $wpdb;
		$t    = Install::table( 'metrics' );
		$now  = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$from = gmdate( 'Y-m-d', $now - ( $days - 1 ) * DAY_IN_SECONDS );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT day, SUM(views) AS n FROM $t WHERE day >= %s GROUP BY day", $from ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		$out  = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$d         = gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS );
			$out[ $d ] = isset( $rows[ $d ] ) ? (int) $rows[ $d ]->n : 0;
		}
		return $out;
	}

	/** Keep 400 days. */
	public static function prune() {
		global $wpdb;
		$t = Install::table( 'metrics' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE day < %s", gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
	}
}
