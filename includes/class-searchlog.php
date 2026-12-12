<?php
/**
 * Search log: what readers search for (normalised, no personal data), popular searches on the search and
 * 404 pages, a REST list for the live-search dropdown, and zero-result searches for the newsroom.
 * Searches by signed-in staff and by bots are not counted. Rows older than 180 days are pruned.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Searchlog {

	const DB     = 1;
	const HIDDEN = 'editorialos_search_hidden';
	const MIN    = 3; // a term must have been searched this often (7 days) before it is shown publicly

	public static function init() {
		add_filter( 'editorialos_tables', static fn( $t ) => $t + array( 'searches' => self::table() ) );
		add_filter( 'editorialos_admin_pages', static fn( $p ) => $p + array( 'editorialos-searches' => array( 'Searches', 'editorialos_view_analytics', 'Pages_Searches::render', '', 'insights', 'search' ) ) );
		self::maybe_table();
		add_action( 'wp', array( __CLASS__, 'log' ) );
		add_action( 'editorialos_main_start', array( __CLASS__, 'chips' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'editorialos_daily', array( __CLASS__, 'prune' ) );
		add_action( 'admin_post_editorialos_searches_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_editorialos_search_hide', array( __CLASS__, 'handle_hide' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'editorialos_searches';
	}

	private static function maybe_table() {
		if ( (int) get_option( 'editorialos_db_searchlog', 0 ) >= self::DB ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
  term varchar(100) NOT NULL,
  day date NOT NULL,
  count int(10) unsigned NOT NULL DEFAULT 0,
  results int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (term,day),
  KEY day (day)
) " . $wpdb->get_charset_collate() . ';'
		);
		update_option( 'editorialos_db_searchlog', self::DB, true );
	}

	/** Lower-case, single spaces, no punctuation at the ends, at most 100 characters. */
	public static function normalise( $q ) {
		$q = mb_strtolower( wp_strip_all_tags( (string) $q ) );
		$q = trim( preg_replace( '/\s+/u', ' ', $q ), " \t\n\r\0\x0B\"'.,;:!?-" );
		return mb_substr( $q, 0, 100 );
	}

	public static function log() {
		global $wp_query, $wpdb;
		if ( is_admin() || ! is_search() || ! $wp_query->is_main_query() || is_paged() || ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) ) {
			return;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $ua || preg_match( '/bot|crawl|spider|slurp|preview|monitor|headless|curl|wget|python|scan/i', $ua ) ) {
			return;
		}
		$term = self::normalise( get_search_query( false ) );
		if ( mb_strlen( $term ) < 2 || preg_match( '/^[\W_]+$/u', $term ) || preg_match( '/[@<>{}]|https?:/i', $term ) ) {
			return; // nothing, symbols only, emails and URLs (likely personal data or spam) are not kept
		}
		// A reader counts once per term per day, and at most 30 logged searches an hour, so one client cannot push
		// a term into the public popular-searches list on its own.
		$seen = 'editorialos_sl_' . substr( md5( Guard::client() . '|' . $term ), 0, 20 );
		if ( get_transient( $seen ) || ! Guard::rate( 'search_log', 30, HOUR_IN_SECONDS ) ) {
			return;
		}
		set_transient( $seen, 1, DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . self::table() . ' (term, day, count, results) VALUES (%s, %s, 1, %d) ON DUPLICATE KEY UPDATE count = count + 1, results = VALUES(results)', $term, current_time( 'Y-m-d' ), (int) $wp_query->found_posts ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	private static function since( $days ) {
		return gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( max( 1, (int) $days ) - 1 ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
	}

	/** Top searches: [[term, searches, results]] — $zero = only searches that found nothing. */
	public static function top( $days = 7, $limit = 20, $zero = false ) {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT term, SUM(count) n, MAX(results) r, MAX(day) last FROM $t WHERE day >= %s GROUP BY term HAVING r " . ( $zero ? '= 0' : '>= 0' ) . ' ORDER BY n DESC, last DESC LIMIT %d', self::since( $days ), $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return is_array( $rows ) ? $rows : array();
	}

	/** Public list: searched at least MIN times in 7 days, found something, not hidden by an editor. Cached 10 minutes. */
	public static function popular( $limit = 8 ) {
		$out = get_transient( 'editorialos_popular_searches' );
		if ( ! is_array( $out ) ) {
			$hidden = (array) get_option( self::HIDDEN, array() );
			$out    = array();
			foreach ( self::top( 7, 40 ) as $r ) {
				if ( (int) $r['n'] >= self::MIN && (int) $r['r'] > 0 && ! in_array( $r['term'], $hidden, true ) ) {
					$out[] = $r['term'];
				}
			}
			set_transient( 'editorialos_popular_searches', $out, 10 * MINUTE_IN_SECONDS );
		}
		return array_slice( $out, 0, $limit );
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/searches/popular',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => array(
					'terms' => array_map(
						static fn( $t ) => array( 'term' => $t, 'url' => get_search_link( $t ) ),
						self::popular( 10 )
					),
				),
			)
		);
	}

	/** "Popular searches" chips on the search results and 404 pages. */
	public static function chips() {
		if ( ! is_search() && ! is_404() ) {
			return;
		}
		$terms = self::popular( 8 );
		$terms = array_values( array_diff( $terms, array( self::normalise( get_search_query( false ) ) ) ) );
		if ( ! $terms ) {
			return;
		}
		echo '<nav class="fn-wrap fn-searchlog" aria-label="' . esc_attr__( 'Popular searches', 'sumcoders-newsroom' ) . '" style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding-top:16px;font:14px/1.3 var(--fn-sans)"><span style="font-weight:700;color:var(--fn-muted);margin-right:4px">' . esc_html__( 'Popular searches', 'sumcoders-newsroom' ) . '</span>';
		foreach ( $terms as $t ) {
			echo '<a href="' . esc_url( get_search_link( $t ) ) . '" style="padding:6px 12px;border:1px solid var(--fn-line);border-radius:999px;color:var(--fn-ink);text-decoration:none">' . esc_html( $t ) . '</a>';
		}
		echo '</nav>';
	}

	public static function prune() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE day < %s', gmdate( 'Y-m-d', time() - 180 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function export() {
		check_admin_referer( 'editorialos_searches_export' );
		if ( ! current_user_can( 'editorialos_view_analytics' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sumcoders-newsroom' ), 403 );
		}
		$days = isset( $_GET['days'] ) ? min( 180, max( 1, absint( $_GET['days'] ) ) ) : 30;
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="searches-' . gmdate( 'Y-m-d' ) . '-' . $days . 'd.csv"' );
		$out  = fopen( 'php://output', 'w' );
		$safe = static fn( $s ) => preg_match( '/^[=+\-@\t\r]/', (string) $s ) ? "'" . $s : $s; // no spreadsheet formulas
		fputcsv( $out, array( 'search', 'times searched', 'results found', 'last searched' ) );
		foreach ( self::top( $days, 5000 ) as $r ) {
			fputcsv( $out, array( $safe( $r['term'] ), $r['n'], $r['r'], $r['last'] ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/** Hide (or show again) a term in the public popular-searches list. */
	public static function handle_hide() {
		check_admin_referer( 'editorialos_search_hide' );
		if ( ! current_user_can( 'editorialos_view_analytics' ) || ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		$term   = isset( $_POST['term'] ) ? self::normalise( sanitize_text_field( wp_unslash( $_POST['term'] ) ) ) : '';
		$hidden = (array) get_option( self::HIDDEN, array() );
		if ( '' !== $term ) {
			if ( in_array( $term, $hidden, true ) ) {
				$hidden = array_values( array_diff( $hidden, array( $term ) ) );
				\EditorialOS\Newsroom\Admin\Admin::toast( 'success', 'Shown again in popular searches.' );
			} else {
				$hidden[] = $term;
				\EditorialOS\Newsroom\Admin\Admin::toast( 'success', 'Hidden from the public popular-searches list.' );
			}
			update_option( self::HIDDEN, array_slice( array_values( array_unique( $hidden ) ), -500 ), false );
			delete_transient( 'editorialos_popular_searches' );
			Audit::log( 'search_term_visibility', 'search', $term );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-searches' ) );
		exit;
	}
}
