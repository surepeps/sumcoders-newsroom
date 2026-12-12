<?php
/**
 * Newsroom dashboard data: one payload for the first paint and for live refreshes
 * (GET /editorialos/v1/dashboard?days=7|30|90), plus each user's widget layout.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Dashboard {

	const RANGES = array( 7, 30, 90 );
	const META   = 'editorialos_dashboard_layout';

	/** key => [title, capability, module ('' = always), default size 1..4] */
	public static function widgets() {
		return array(
			'kpis'        => array( 'Key figures', 'edit_posts', '', 4 ),
			'realtime'    => array( 'Right now', 'editorialos_view_analytics', 'analytics', 2 ),
			'readership'  => array( 'Readership', 'editorialos_view_analytics', 'analytics', 2 ),
			'pipeline'    => array( 'Editorial pipeline', 'edit_posts', '', 2 ),
			'attention'   => array( 'Needs attention', 'edit_posts', '', 2 ),
			'live'        => array( 'Breaking & live', 'edit_posts', 'breaking', 2 ),
			'assigned'    => array( 'Assigned to you', 'edit_posts', '', 2 ),
			'top'         => array( 'Top stories', 'editorialos_view_analytics', 'analytics', 2 ),
			'sources'     => array( 'Where readers come from', 'editorialos_view_analytics', 'analytics', 2 ),
			'desks'       => array( 'Desks', 'editorialos_view_analytics', 'analytics', 2 ),
			'ads'         => array( 'Advertising', 'editorialos_manage_ads', 'ads', 2 ),
			'subscribers' => array( 'Newsletter', 'editorialos_manage_subscribers', 'newsletter', 2 ),
			'activity'    => array( 'Desk activity', 'edit_posts', '', 2 ),
			'quick'       => array( 'Quick actions', 'edit_posts', '', 2 ),
		);
	}

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function allowed() {
		$out = array();
		foreach ( self::widgets() as $k => $w ) {
			if ( ( '' === $w[2] || Plugin::on( $w[2] ) ) && current_user_can( $w[1] ) ) {
				$out[ $k ] = $w;
			}
		}
		return $out;
	}

	/** The user's layout: ordered [key => ['on' => bool, 'size' => 1..4]] over the widgets they may see. */
	public static function layout( $user_id = 0 ) {
		$saved   = get_user_meta( $user_id ? $user_id : get_current_user_id(), self::META, true );
		$saved   = is_array( $saved ) ? $saved : array();
		$allowed = self::allowed();
		$out     = array();
		foreach ( $saved as $k => $v ) {
			if ( isset( $allowed[ $k ] ) ) {
				$out[ $k ] = array( 'on' => ! empty( $v['on'] ), 'size' => min( 4, max( 1, (int) ( $v['size'] ?? $allowed[ $k ][3] ) ) ) );
			}
		}
		foreach ( $allowed as $k => $w ) {
			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = array( 'on' => true, 'size' => $w[3] );
			}
		}
		return $out;
	}

	public static function routes() {
		$can = static fn() => current_user_can( 'edit_posts' );
		register_rest_route(
			'editorialos/v1',
			'/dashboard',
			array(
				'methods'             => 'GET',
				'permission_callback' => $can,
				'args'                => array( 'days' => array( 'type' => 'integer', 'default' => 7 ) ),
				'callback'            => static fn( $req ) => self::data( (int) $req['days'] ),
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/dashboard/layout',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'args'                => array( 'layout' => array( 'type' => 'array', 'default' => array() ), 'reset' => array( 'type' => 'boolean', 'default' => false ) ),
				'callback'            => static function ( $req ) {
					if ( $req['reset'] ) {
						delete_user_meta( get_current_user_id(), self::META );
						return array( 'layout' => self::layout() );
					}
					$allowed = self::allowed();
					$clean   = array();
					foreach ( (array) $req['layout'] as $row ) {
						$k = sanitize_key( $row['key'] ?? '' );
						if ( isset( $allowed[ $k ] ) ) {
							$clean[ $k ] = array( 'on' => ! empty( $row['on'] ), 'size' => min( 4, max( 1, (int) ( $row['size'] ?? 2 ) ) ) );
						}
					}
					update_user_meta( get_current_user_id(), self::META, $clean );
					return array( 'layout' => self::layout() );
				},
			)
		);
	}

	/* ------------------------------------------------------------------ Helpers */

	private static function day_from( $days, $offset = 0 ) {
		return gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $days - 1 + $offset ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
	}

	private static function title( $id ) {
		$t = get_the_title( $id );
		return '' === $t ? '(no title)' : html_entity_decode( $t, ENT_QUOTES );
	}

	private static function ago( $gmt ) {
		return human_time_diff( strtotime( $gmt . ' UTC' ) ) . ' ago';
	}

	/** Published stories per day (site time) for the last N days, oldest first. */
	private static function published_series( $days ) {
		global $wpdb;
		$types = Content::story_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(post_date) AS d, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND post_date >= %s GROUP BY DATE(post_date)", array_merge( $types, array( self::day_from( $days ) ) ) ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the values array is built to match the placeholders
		$out   = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$d     = gmdate( 'Y-m-d', current_time( 'timestamp' ) - $i * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
			$out[] = isset( $rows[ $d ] ) ? (int) $rows[ $d ]->n : 0;
		}
		return $out;
	}

	private static function published_between( $from, $to ) {
		global $wpdb;
		$types = Content::story_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND post_date >= %s AND post_date < %s", array_merge( $types, array( $from, $to ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the values array is built to match the placeholders
	}

	/* ------------------------------------------------------------------ Payload */

	public static function data( $days = 7 ) {
		$days    = in_array( $days, self::RANGES, true ) ? $days : 7;
		$allowed = self::allowed();
		$out     = array(
			'days'      => $days,
			'generated' => time(),
			'now'       => wp_date( 'H:i' ),
			'layout'    => array_map( static fn( $k, $v ) => array( 'key' => $k, 'title' => $allowed[ $k ][0], 'on' => $v['on'], 'size' => $v['size'] ), array_keys( self::layout() ), self::layout() ),
			'w'         => array(),
		);
		$analytics = isset( $allowed['readership'] );
		$admin     = static fn( $path ) => admin_url( $path );

		// Workflow board counts
		$board = array_fill_keys( Workflow::BOARD, 0 );
		$wip   = get_posts( array( 'post_type' => Content::story_types(), 'post_status' => array( 'draft', 'pending', 'future' ), 'posts_per_page' => 400, 'no_found_rows' => true, 'author' => current_user_can( 'edit_others_posts' ) ? '' : get_current_user_id() ) );
		$by    = array_fill_keys( Workflow::BOARD, array() );
		foreach ( $wip as $p ) {
			$s = Workflow::state( $p );
			if ( isset( $board[ $s ] ) ) {
				++$board[ $s ];
				$by[ $s ][] = $p;
			}
		}

		/* KPIs */
		$k = array();
		if ( $analytics ) {
			$series = Metrics::series( $days * 2 );
			$cur    = array_slice( array_values( $series ), $days );
			$prev   = array_slice( array_values( $series ), 0, $days );
			$k[]    = array( 'label' => 'Views', 'value' => array_sum( $cur ), 'prev' => array_sum( $prev ), 'spark' => $cur, 'url' => $admin( 'admin.php?page=editorialos-analytics&days=' . $days ) );
			$rt     = Metrics::realtime_data();
			$k[]    = array( 'label' => 'Readers, last 30 min', 'value' => $rt['last30'], 'spark' => $rt['series'], 'live' => true, 'url' => $admin( 'admin.php?page=editorialos-analytics' ) );
		}
		$pub_series = self::published_series( $days );
		$k[]        = array( 'label' => 'Stories published', 'value' => array_sum( $pub_series ), 'prev' => self::published_between( self::day_from( $days, $days ), self::day_from( $days ) ), 'spark' => $pub_series, 'url' => $admin( 'admin.php?page=editorialos-articles&state=published' ) );
		$k[]        = array( 'label' => 'Waiting on review', 'value' => $board['pending'] + $board['review'], 'url' => $admin( 'admin.php?page=editorialos-workflow&tab=queue' ), 'tone' => $board['pending'] + $board['review'] ? 'warn' : '' );
		if ( isset( $allowed['subscribers'] ) ) {
			global $wpdb;
			$t   = Install::table( 'subs' );
			$new = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE status = 'subscribed' AND created_at >= %s", gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE status = 'subscribed' AND created_at >= %s AND created_at < %s", gmdate( 'Y-m-d', time() - 2 * $days * DAY_IN_SECONDS ), gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$k[] = array( 'label' => 'New subscribers', 'value' => $new, 'prev' => $old, 'sub' => number_format_i18n( Newsletter::stats()['subscribed'] ) . ' in total', 'url' => $admin( 'admin.php?page=editorialos-subscribers' ) );
		}
		if ( isset( $allowed['ads'] ) ) {
			$as  = Ads::series( $days * 2 );
			$cur = array_slice( array_values( $as ), $days );
			$prv = array_slice( array_values( $as ), 0, $days );
			$ci  = array_sum( array_column( $cur, 0 ) );
			$k[] = array( 'label' => 'Ad impressions', 'value' => $ci, 'prev' => array_sum( array_column( $prv, 0 ) ), 'spark' => array_column( $cur, 0 ), 'sub' => 'CTR ' . Ads::ctr( $ci, array_sum( array_column( $cur, 1 ) ) ), 'url' => $admin( 'admin.php?page=editorialos-ads&view=reports&days=' . $days ) );
		}
		$out['w']['kpis'] = $k;

		/* Real time */
		if ( isset( $allowed['realtime'] ) ) {
			$rt  = Metrics::realtime_data();
			$top = array();
			foreach ( $rt['top'] as $pid => $n ) {
				if ( get_post( $pid ) ) {
					$top[] = array( 'title' => self::title( $pid ), 'url' => get_permalink( $pid ), 'n' => $n );
				}
			}
			$labels = array();
			for ( $i = 11; $i >= 0; $i-- ) {
				$labels[] = wp_date( 'H:i', ( (int) floor( time() / 300 ) - $i ) * 300 );
			}
			$out['w']['realtime'] = array( 'last30' => $rt['last30'], 'hour' => array_sum( $rt['series'] ), 'series' => $rt['series'], 'labels' => $labels, 'top' => $top );
		}

		/* Readership: this period against the one before */
		if ( $analytics ) {
			$series = Metrics::series( $days * 2 );
			$keys   = array_keys( $series );
			$vals   = array_values( $series );
			$out['w']['readership'] = array(
				'labels' => array_map( static fn( $d ) => wp_date( 'j M', strtotime( $d ) ), array_slice( $keys, $days ) ),
				'cur'    => array_slice( $vals, $days ),
				'prev'   => array_slice( $vals, 0, $days ),
			);
		}

		/* Pipeline */
		$pipe = array();
		foreach ( Workflow::BOARD as $s ) {
			$pipe[] = array( 'key' => $s, 'label' => Workflow::STATES[ $s ], 'n' => $board[ $s ], 'url' => $admin( 'admin.php?page=editorialos-articles&state=' . $s ) );
		}
		$out['w']['pipeline'] = $pipe;

		/* Needs attention */
		$att  = array();
		$late = get_posts( array( 'post_type' => Content::story_types(), 'post_status' => array( 'draft', 'pending' ), 'posts_per_page' => 5, 'no_found_rows' => true, 'meta_key' => '_editorialos_deadline', 'orderby' => 'meta_value', 'order' => 'ASC', 'meta_query' => array( array( 'key' => '_editorialos_deadline', 'value' => current_time( 'Y-m-d H:i' ), 'compare' => '<', 'type' => 'CHAR' ), array( 'key' => '_editorialos_deadline', 'value' => '', 'compare' => '!=' ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $late as $p ) {
			$att[] = array( 'tone' => 'bad', 'title' => self::title( $p ), 'url' => (string) get_edit_post_link( $p->ID, 'raw' ), 'meta' => 'Deadline was ' . Content::meta( $p->ID, 'deadline' ) );
		}
		if ( current_user_can( 'editorialos_approve' ) ) {
			foreach ( array_slice( array_merge( $by['pending'], $by['review'] ), 0, 5 ) as $p ) {
				$att[] = array( 'tone' => 'info', 'title' => self::title( $p ), 'url' => (string) get_edit_post_link( $p->ID, 'raw' ), 'meta' => Workflow::STATES[ Workflow::state( $p ) ] . ' · ' . human_time_diff( Content::modified_ts( $p ) ) . ' ago' );
			}
		}
		foreach ( $by['rejected'] as $p ) {
			if ( (int) $p->post_author === get_current_user_id() || (int) Content::meta( $p->ID, 'assignee' ) === get_current_user_id() ) {
				$att[] = array( 'tone' => 'bad', 'title' => self::title( $p ), 'url' => (string) get_edit_post_link( $p->ID, 'raw' ), 'meta' => 'Sent back to you' );
			}
		}
		$out['w']['attention'] = array_slice( $att, 0, 8 );

		/* Assigned to me */
		$mine = get_posts( array( 'post_type' => Content::story_types(), 'post_status' => array( 'draft', 'pending', 'future' ), 'posts_per_page' => 8, 'no_found_rows' => true, 'meta_query' => array( array( 'key' => '_editorialos_assignee', 'value' => (string) get_current_user_id() ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$out['w']['assigned'] = array_map(
			static function ( $p ) {
				$dl = Content::meta( $p->ID, 'deadline' );
				return array( 'title' => self::title( $p ), 'url' => (string) get_edit_post_link( $p->ID, 'raw' ), 'state' => Workflow::STATES[ Workflow::state( $p ) ], 'deadline' => $dl, 'late' => $dl && $dl < current_time( 'Y-m-d H:i' ) );
			},
			$mine
		);

		/* Breaking & live */
		if ( isset( $allowed['live'] ) ) {
			$flash = Live::flash();
			$out['w']['live'] = array(
				'flash'    => $flash ? $flash['text'] : '',
				'breaking' => array_map( static fn( $p ) => array( 'title' => self::title( $p ), 'url' => get_permalink( $p ), 'priority' => Content::meta( $p->ID, 'priority' ) ? Content::meta( $p->ID, 'priority' ) : 'normal' ), Live::breaking( 6 ) ),
				'live'     => array_map(
					static function ( $p ) {
						$last = Live::updates( $p->ID, 0, 1 );
						return array( 'title' => self::title( $p ), 'url' => admin_url( 'admin.php?page=editorialos-live&post=' . $p->ID ), 'updates' => Live::count( $p->ID ), 'last' => $last ? human_time_diff( strtotime( Live::format( $last[0] )['time'] ) ) . ' ago' : '' );
					},
					Live::running( 5 )
				),
				'canBreak' => current_user_can( 'editorialos_publish_breaking' ),
			);
		}

		/* Top stories */
		if ( isset( $allowed['top'] ) ) {
			$out['w']['top'] = array_map( static fn( $r ) => array( 'title' => self::title( (int) $r->post_id ), 'url' => get_permalink( (int) $r->post_id ), 'edit' => (string) get_edit_post_link( (int) $r->post_id, 'raw' ), 'n' => (int) $r->views ), Metrics::top_counts( $days, 8 ) );
		}

		/* Sources and devices */
		if ( isset( $allowed['sources'] ) ) {
			$names = array( 'direct' => 'Direct / apps', 'search' => 'Search', 'social' => 'Social', 'referral' => 'Other sites', 'internal' => 'Own pages', 'desktop' => 'Desktop', 'mobile' => 'Phone', 'tablet' => 'Tablet' );
			$map   = static fn( $rows ) => array_map( static fn( $r ) => array( 'name' => $names[ $r->name ] ?? $r->name, 'n' => (int) $r->views ), $rows );
			$out['w']['sources'] = array( 'source' => $map( Metrics::by_dim( 'source', $days, 6 ) ), 'device' => $map( Metrics::by_dim( 'device', $days, 3 ) ), 'ref' => $map( Metrics::by_dim( 'ref', $days, 5 ) ) );
		}

		/* Desks */
		if ( isset( $allowed['desks'] ) ) {
			$out['w']['desks'] = array_map( static fn( $r ) => array( 'name' => $r->name, 'n' => (int) $r->views ), Metrics::by_term( $days, 'category', 8 ) );
		}

		/* Ads */
		if ( isset( $allowed['ads'] ) ) {
			$tot  = Ads::totals( $days );
			$best = array();
			foreach ( $tot as $id => $v ) {
				$ad = Ads::get( $id );
				if ( $ad ) {
					$best[] = array( 'name' => $ad['name'], 'i' => $v[0], 'c' => 'html' === $ad['kind'] ? null : $v[1], 'url' => admin_url( 'admin.php?page=editorialos-ads&view=edit&ad=' . $id ) );
				}
			}
			usort( $best, static fn( $a, $b ) => $b['i'] <=> $a['i'] );
			$out['w']['ads'] = array( 'running' => count( array_filter( Ads::active(), static fn( $a ) => $a && Ads::running( $a ) ) ), 'top' => array_slice( $best, 0, 5 ) );
		}

		/* Newsletter */
		if ( isset( $allowed['subscribers'] ) ) {
			global $wpdb;
			$t    = Install::table( 'subs' );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(created_at) AS d, COUNT(*) AS n FROM $t WHERE created_at >= %s GROUP BY DATE(created_at)", gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ) ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL
			$ser  = array();
			for ( $i = $days - 1; $i >= 0; $i-- ) {
				$d     = gmdate( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
				$ser[] = isset( $rows[ $d ] ) ? (int) $rows[ $d ]->n : 0;
			}
			$st = Newsletter::stats();
			$out['w']['subscribers'] = array( 'total' => $st['subscribed'], 'pending' => $st['pending'], 'unsub' => $st['unsubscribed'], 'series' => $ser, 'esp' => (string) Settings::get( 'esp', 'none' ) );
		}

		/* Activity */
		global $wpdb;
		$t    = Install::table( 'activity' );
		$rows = $wpdb->get_results( "SELECT id, post_id, user_id, action, note, created_at FROM $t ORDER BY id DESC LIMIT 15" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out['w']['activity'] = array_map(
			static function ( $r ) {
				$u = get_userdata( (int) $r->user_id );
				return array(
					'id'     => (int) $r->id,
					'who'    => $u ? $u->display_name : 'System',
					'action' => str_replace( '_', ' ', $r->action ),
					'title'  => self::title( (int) $r->post_id ),
					'url'    => (string) get_edit_post_link( (int) $r->post_id, 'raw' ),
					'note'   => $r->note,
					'ago'    => self::ago( $r->created_at ),
					'tone'   => array( 'published' => 'ok', 'approved' => 'ok', 'rejected' => 'bad', 'expired' => 'off', 'archived' => 'off', 'submitted' => 'info', 'review_started' => 'info', 'marked_breaking' => 'bad', 'live_update' => 'bad' )[ $r->action ] ?? 'off',
				);
			},
			$rows
		);

		/* Quick actions (only what this user may do) */
		$q = array( array( 'label' => 'New story', 'url' => $admin( 'post-new.php' ), 'icon' => 'edit' ) );
		if ( post_type_exists( 'editorialos_brief' ) ) {
			$q[] = array( 'label' => 'New brief', 'url' => $admin( 'post-new.php?post_type=brief' ), 'icon' => 'text' );
		}
		if ( Plugin::on( 'breaking' ) && current_user_can( 'editorialos_publish_breaking' ) ) {
			$q[] = array( 'label' => 'Breaking news', 'url' => $admin( 'admin.php?page=editorialos-breaking' ), 'icon' => 'warning' );
		}
		if ( Plugin::on( 'breaking' ) && current_user_can( 'editorialos_run_live' ) ) {
			$q[] = array( 'label' => 'Live desk', 'url' => $admin( 'admin.php?page=editorialos-live' ), 'icon' => 'controls-play' );
		}
		if ( current_user_can( 'editorialos_manage' ) ) {
			$q[] = array( 'label' => 'Homepage', 'url' => $admin( 'admin.php?page=editorialos-homepage' ), 'icon' => 'admin-home' );
		}
		if ( Plugin::on( 'ads' ) && current_user_can( 'editorialos_manage_ads' ) ) {
			$q[] = array( 'label' => 'New ad', 'url' => $admin( 'admin.php?page=editorialos-ads&view=edit' ), 'icon' => 'megaphone' );
		}
		if ( current_user_can( 'upload_files' ) ) {
			$q[] = array( 'label' => 'Upload media', 'url' => $admin( 'media-new.php' ), 'icon' => 'upload' );
		}
		$q[] = array( 'label' => 'View site', 'url' => home_url( '/' ), 'icon' => 'external', 'ext' => true );
		$out['w']['quick'] = $q;

		return $out;
	}
}
