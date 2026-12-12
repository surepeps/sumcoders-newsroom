<?php
/**
 * Analytics for any date range (Today, Yesterday, 7/30/90 days, 12 months or a custom from–to range),
 * read from the same tables Metrics writes, plus the "Download report" CSV for the chosen range.
 * Dates are the site's local dates, as Metrics stores them.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Reports {

	const RANGES = array(
		'today'     => 'Today',
		'yesterday' => 'Yesterday',
		'7'         => '7 days',
		'30'        => '30 days',
		'90'        => '90 days',
		'365'       => '12 months',
		'custom'    => 'Custom range',
	);

	const MAX_DAYS = 400;

	public static function init() {
		add_action( 'admin_post_editorialos_report_export', array( __CLASS__, 'export' ) );
	}

	private static function today() {
		return gmdate( 'Y-m-d', current_time( 'timestamp' ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
	}

	private static function valid_date( $d ) {
		$d = (string) $d;
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $d;
	}

	/**
	 * The range asked for in $args (range, from, to): ['key', 'from', 'to', 'days', 'label', 'error'].
	 */
	public static function range( array $args ) {
		$key   = isset( $args['range'] ) ? sanitize_key( (string) $args['range'] ) : '30';
		$key   = isset( self::RANGES[ $key ] ) ? $key : '30';
		$today = self::today();
		$err   = '';
		switch ( $key ) {
			case 'today':
				$from = $today;
				$to   = $today;
				break;
			case 'yesterday':
				$from = gmdate( 'Y-m-d', strtotime( $today . ' -1 day' ) );
				$to   = $from;
				break;
			case 'custom':
				$from = self::valid_date( $args['from'] ?? '' );
				$to   = self::valid_date( $args['to'] ?? '' );
				if ( ! $from || ! $to ) {
					$err  = 'Choose both a start and an end date.';
					$key  = '30';
					$from = gmdate( 'Y-m-d', strtotime( $today . ' -29 days' ) );
					$to   = $today;
					break;
				}
				if ( $from > $to ) {
					list( $from, $to ) = array( $to, $from );
				}
				if ( $to > $today ) {
					$to = $today;
				}
				if ( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS + 1 > self::MAX_DAYS ) {
					$from = gmdate( 'Y-m-d', strtotime( $to . ' -' . ( self::MAX_DAYS - 1 ) . ' days' ) );
					$err  = 'Ranges are limited to ' . self::MAX_DAYS . ' days (statistics are kept that long); the start date was moved.';
				}
				break;
			default:
				$from = gmdate( 'Y-m-d', strtotime( $today . ' -' . ( (int) $key - 1 ) . ' days' ) );
				$to   = $today;
		}
		$days  = (int) round( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
		$label = 'custom' === $key ? wp_date( 'j M Y', strtotime( $from ) ) . ' – ' . wp_date( 'j M Y', strtotime( $to ) ) : self::RANGES[ $key ];
		return array( 'key' => $key, 'from' => $from, 'to' => $to, 'days' => max( 1, $days ), 'label' => $label, 'error' => $err );
	}

	/** The same-length period just before. */
	public static function previous( array $r ) {
		$to   = gmdate( 'Y-m-d', strtotime( $r['from'] . ' -1 day' ) );
		$from = gmdate( 'Y-m-d', strtotime( $to . ' -' . ( $r['days'] - 1 ) . ' days' ) );
		return array( 'from' => $from, 'to' => $to, 'days' => $r['days'] ) + $r;
	}

	public static function total( array $r ) {
		global $wpdb;
		$t = Install::table( 'metrics' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(views),0) FROM $t WHERE day BETWEEN %s AND %s", $r['from'], $r['to'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function stories_read( array $r ) {
		global $wpdb;
		$t = Install::table( 'metrics' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM $t WHERE day BETWEEN %s AND %s", $r['from'], $r['to'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function published( array $r ) {
		global $wpdb;
		$types = Content::story_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND post_date BETWEEN %s AND %s", array_merge( $types, array( $r['from'] . ' 00:00:00', $r['to'] . ' 23:59:59' ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the values array is built to match the placeholders
	}

	/** [Y-m-d => views], zero-filled. */
	public static function series( array $r ) {
		global $wpdb;
		$t    = Install::table( 'metrics' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT day, SUM(views) AS n FROM $t WHERE day BETWEEN %s AND %s GROUP BY day", $r['from'], $r['to'] ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = array();
		for ( $d = $r['from']; $d <= $r['to']; $d = gmdate( 'Y-m-d', strtotime( $d . ' +1 day' ) ) ) {
			$out[ $d ] = isset( $rows[ $d ] ) ? (int) $rows[ $d ]->n : 0;
		}
		return $out;
	}

	public static function top_counts( array $r, $limit = 20, $offset = 0 ) {
		global $wpdb;
		$t = Install::table( 'metrics' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, SUM(m.views) AS views FROM $t m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.day BETWEEN %s AND %s GROUP BY m.post_id ORDER BY views DESC LIMIT %d OFFSET %d", $r['from'], $r['to'], $limit, $offset ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function by_term( array $r, $taxonomy = 'category', $limit = 10 ) {
		global $wpdb;
		$t = Install::table( 'metrics' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT tm.name, SUM(m.views) AS views FROM $t m JOIN {$wpdb->term_relationships} tr ON tr.object_id = m.post_id JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s JOIN {$wpdb->terms} tm ON tm.term_id = tt.term_id WHERE m.day BETWEEN %s AND %s GROUP BY tt.term_id ORDER BY views DESC LIMIT %d", $taxonomy, $r['from'], $r['to'], $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function by_author( array $r, $limit = 10 ) {
		global $wpdb;
		$t = Install::table( 'metrics' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT p.post_author AS user_id, SUM(m.views) AS views, COUNT(DISTINCT m.post_id) AS stories FROM $t m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.day BETWEEN %s AND %s GROUP BY p.post_author ORDER BY views DESC LIMIT %d", $r['from'], $r['to'], $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function by_dim( array $r, $dim, $limit = 10 ) {
		global $wpdb;
		$t = Install::table( 'vstats' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT dkey AS name, SUM(views) AS views FROM $t WHERE dim = %s AND day BETWEEN %s AND %s GROUP BY dkey ORDER BY views DESC LIMIT %d", $dim, $r['from'], $r['to'], $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Query args that reproduce a range in a URL. */
	public static function args( array $r ) {
		return 'custom' === $r['key'] ? array( 'range' => 'custom', 'from' => $r['from'], 'to' => $r['to'] ) : array( 'range' => $r['key'] );
	}

	/** Download report: one CSV with every table for the range. */
	public static function export() {
		check_admin_referer( 'editorialos_report_export' );
		if ( ! current_user_can( 'editorialos_view_analytics' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$r = self::range( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated in range()
		Audit::log( 'analytics_report', 'csv', $r['from'] . ' to ' . $r['to'] );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="editorialos-report-' . $r['from'] . '-to-' . $r['to'] . '.csv"' );
		$out  = fopen( 'php://output', 'w' );
		$safe = static fn( $v ) => preg_match( '/^[=+\-@\t\r]/', (string) $v ) ? "'" . $v : $v;
		$name = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
		fputcsv( $out, array( 'Sumcoders Newsroom report', $safe( $name ), $r['from'], $r['to'] ) );
		fputcsv( $out, array( 'Source', 'Recorded by Sumcoders Newsroom (one view per story opened; no cookies; staff visits not counted). Google Analytics measures separately and its numbers will differ.' ) );
		fputcsv( $out, array() );
		fputcsv( $out, array( 'Summary' ) );
		fputcsv( $out, array( 'views', self::total( $r ) ) );
		fputcsv( $out, array( 'stories_read', self::stories_read( $r ) ) );
		fputcsv( $out, array( 'stories_published', self::published( $r ) ) );
		fputcsv( $out, array() );
		fputcsv( $out, array( 'Views per day' ) );
		fputcsv( $out, array( 'day', 'views' ) );
		foreach ( self::series( $r ) as $d => $n ) {
			fputcsv( $out, array( $d, $n ) );
		}
		fputcsv( $out, array() );
		fputcsv( $out, array( 'Top stories' ) );
		fputcsv( $out, array( 'post_id', 'title', 'author', 'sections', 'published', 'url', 'views' ) );
		foreach ( self::top_counts( $r, 500 ) as $row ) {
			$p = get_post( (int) $row->post_id );
			if ( ! $p ) {
				continue;
			}
			fputcsv( $out, array( $p->ID, $safe( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ), $safe( get_the_author_meta( 'display_name', $p->post_author ) ), $safe( implode( '; ', wp_list_pluck( get_the_category( $p->ID ), 'name' ) ) ), $p->post_date, get_permalink( $p ), (int) $row->views ) );
		}
		$tables = array(
			'Sections'        => self::by_term( $r, 'category', 100 ),
			'Locations'       => taxonomy_exists( 'editorialos_location' ) ? self::by_term( $r, 'editorialos_location', 100 ) : array(),
			'Traffic sources' => self::by_dim( $r, 'source', 20 ),
			'Referrers'       => self::by_dim( $r, 'ref', 100 ),
			'Devices'         => self::by_dim( $r, 'device', 5 ),
		);
		foreach ( $tables as $title => $rows ) {
			fputcsv( $out, array() );
			fputcsv( $out, array( $title ) );
			fputcsv( $out, array( 'name', 'views' ) );
			foreach ( $rows as $row ) {
				fputcsv( $out, array( $safe( $row->name ), (int) $row->views ) );
			}
		}
		fputcsv( $out, array() );
		fputcsv( $out, array( 'Authors' ) );
		fputcsv( $out, array( 'author', 'stories_read', 'views' ) );
		foreach ( self::by_author( $r, 200 ) as $row ) {
			$u = get_userdata( (int) $row->user_id );
			fputcsv( $out, array( $safe( $u ? $u->display_name : 'Unknown' ), (int) $row->stories, (int) $row->views ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
