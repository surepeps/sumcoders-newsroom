<?php
/**
 * Headline testing: up to three alternative headlines per story, shown on story cards. The homepage is
 * cached for logged-out readers, so the test runs in the browser: each card link carries the variants,
 * assets/front/abtest.js picks one per reader (kept in localStorage), swaps the text, and reports
 * impressions (card at least half visible) and clicks to editorialos/v1/ab. Story pages keep the real title.
 *
 * Variant 0 is always the story's current headline. A test finishes on its own (hourly) when every
 * variant has enough impressions and the best alternative beats the original (two-proportion z-test,
 * p < 0.05), or when it reaches its time limit.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Abtest {

	const DB       = 2;
	const RUNNING  = 'editorialos_ab_running'; // option: post IDs with a running test
	const MAX_ALTS = 3;
	const Z_CRIT   = 1.96;                  // two-sided p < 0.05

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'abtest' => 'Headline tests' ) );
		add_filter( 'editorialos_admin_pages', array( __CLASS__, 'page' ) );
		self::install();

		add_filter( 'editorialos_card_link_attrs', array( __CLASS__, 'attrs' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'editorialos_story_box', array( __CLASS__, 'box' ) );
		add_action( 'editorialos_story_save', array( __CLASS__, 'save' ), 10, 3 );
		add_action( 'editorialos_hourly', array( __CLASS__, 'evaluate' ) );
		add_action( 'admin_post_editorialos_ab_stop', array( __CLASS__, 'handle_stop' ) );
		add_action( 'admin_post_editorialos_ab_apply', array( __CLASS__, 'handle_apply' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'forget' ) );
	}

	public static function schema( $s ) {
		return $s + array(
			'ab_min_impressions' => array( 'int', 500, 'abtest', 'Impressions every headline needs before a test can finish' ),
			'ab_max_hours'       => array( 'int', 72, 'abtest', 'Stop a test after this many hours even without a clear winner (0 = never)' ),
			'ab_auto_apply'      => array( 'bool', false, 'abtest', 'When an alternative headline wins, make it the story’s headline automatically' ),
		);
	}

	public static function page( $p ) {
		return $p + array( 'editorialos-abtests' => array( 'Headline tests', 'editorialos_view_analytics', 'Pages_Abtests::render', 'abtest', 'insights', 'randomize' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'editorialos_ab';
	}

	private static function install() {
		if ( (int) get_option( 'editorialos_db_abtest', 0 ) >= self::DB ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		$c = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $t (
  post_id bigint(20) unsigned NOT NULL,
  variant tinyint(3) unsigned NOT NULL,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (post_id,variant)
) $c;"
		);
		update_option( 'editorialos_db_abtest', self::DB, true );
	}

	/* ------------------------------------------------------------------ state */

	/** Alternative headlines (not including the original). @return string[] */
	public static function alts( $post_id ) {
		$v = json_decode( (string) get_post_meta( $post_id, '_editorialos_ab_variants', true ), true );
		return is_array( $v ) ? array_values( array_filter( array_map( 'strval', $v ), 'strlen' ) ) : array();
	}

	/** '' (no test), running, done or stopped. */
	public static function state( $post_id ) {
		return (string) get_post_meta( $post_id, '_editorialos_ab_state', true );
	}

	/** All headlines of the test: [0 => current headline, 1.. => alternatives]. */
	public static function variants( $post_id ) {
		return array_merge( array( html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ) ), self::alts( $post_id ) );
	}

	private static function running_ids() {
		$ids = get_option( self::RUNNING, array() );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	private static function set_running( $post_id, $on ) {
		$ids = self::running_ids();
		$ids = $on ? array_values( array_unique( array_merge( $ids, array( (int) $post_id ) ) ) ) : array_values( array_diff( $ids, array( (int) $post_id ) ) );
		update_option( self::RUNNING, $ids, true );
		Cache::bump(); // cached homepage cards must gain or lose the test attributes
	}

	/** [variant => ['i' => impressions, 'c' => clicks]] for 0..n. */
	public static function stats( $post_id ) {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT variant, impressions, clicks FROM $t WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = array();
		foreach ( array_keys( self::variants( $post_id ) ) as $v ) {
			$out[ $v ] = array( 'i' => 0, 'c' => 0 );
		}
		foreach ( $rows as $r ) {
			if ( isset( $out[ (int) $r->variant ] ) ) {
				$out[ (int) $r->variant ] = array( 'i' => (int) $r->impressions, 'c' => (int) $r->clicks );
			}
		}
		return $out;
	}

	public static function ctr( array $s ) {
		return $s['i'] ? $s['c'] / $s['i'] : 0.0;
	}

	/** Two-proportion z statistic (a against b). */
	public static function z( array $a, array $b ) {
		if ( ! $a['i'] || ! $b['i'] ) {
			return 0.0;
		}
		$p  = ( $a['c'] + $b['c'] ) / ( $a['i'] + $b['i'] );
		$se = sqrt( $p * ( 1 - $p ) * ( 1 / $a['i'] + 1 / $b['i'] ) );
		return $se > 0 ? ( self::ctr( $a ) - self::ctr( $b ) ) / $se : 0.0;
	}

	private static function reset_stats( $post_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'post_id' => (int) $post_id ), array( '%d' ) );
	}

	public static function forget( $post_id ) {
		if ( in_array( (int) $post_id, self::running_ids(), true ) ) {
			self::set_running( $post_id, false );
		}
		if ( self::state( $post_id ) ) {
			self::reset_stats( $post_id );
		}
	}

	/** Finish a test; $winner null = stopped without a winner. */
	public static function finish( $post_id, $winner, $why, $auto = true ) {
		update_post_meta( $post_id, '_editorialos_ab_state', null === $winner ? 'stopped' : 'done' );
		update_post_meta( $post_id, '_editorialos_ab_ended', time() );
		if ( null !== $winner ) {
			update_post_meta( $post_id, '_editorialos_ab_winner', (int) $winner );
		}
		self::set_running( $post_id, false );
		$v = self::variants( $post_id );
		Workflow::log( $post_id, 'headline_test', null === $winner ? 'Headline test stopped: ' . $why : sprintf( 'Headline test finished (%s). Winner: “%s”', $why, $v[ $winner ] ?? '' ) );
		if ( $auto && null !== $winner && $winner > 0 && Settings::get( 'ab_auto_apply', false ) ) {
			self::apply( $post_id, $winner );
		}
	}

	/** Make variant $v the story's headline. The old headline stays as an alternative for the record. */
	public static function apply( $post_id, $v ) {
		$all = self::variants( $post_id );
		if ( empty( $all[ $v ] ) || 0 === (int) $v ) {
			return false;
		}
		$old  = $all[0];
		$alts = self::alts( $post_id );
		$alts[ $v - 1 ] = $old; // swap places so both headlines are kept
		update_post_meta( $post_id, '_editorialos_ab_variants', wp_json_encode( array_values( $alts ), JSON_UNESCAPED_UNICODE ) );
		$r = wp_update_post( wp_slash( array( 'ID' => (int) $post_id, 'post_title' => $all[ $v ] ) ), true );
		if ( is_wp_error( $r ) ) {
			return false;
		}
		update_post_meta( $post_id, '_editorialos_ab_applied', time() );
		update_post_meta( $post_id, '_editorialos_ab_winner', 0 ); // after the swap the winner is the headline itself
		self::reset_stats( $post_id ); // variant numbers changed meaning
		Workflow::log( $post_id, 'headline_applied', sprintf( 'Headline changed from “%s” to “%s” (headline test)', $old, $all[ $v ] ) );
		Audit::log( 'headline_applied', 'post:' . (int) $post_id, $all[ $v ] );
		return true;
	}

	/* ------------------------------------------------------------------ front end */

	public static function attrs( $attrs, $post ) {
		$post = get_post( $post );
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->ID, self::running_ids(), true ) ) {
			return $attrs;
		}
		$v = self::variants( $post->ID );
		if ( count( $v ) < 2 ) {
			return $attrs;
		}
		$attrs['data-fn-ab']   = (string) $post->ID;
		$attrs['data-fn-ab-v'] = wp_json_encode( $v, JSON_UNESCAPED_UNICODE );
		return $attrs;
	}

	public static function assets() {
		if ( ! self::running_ids() || is_admin() ) {
			return;
		}
		wp_enqueue_script( 'editorialos-abtest', EDITORIALOS_NEWSROOM_URL . 'assets/front/abtest.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
		wp_localize_script( 'editorialos-abtest', 'EditorialOSAB', array( 'url' => esc_url_raw( rest_url( 'editorialos/v1/ab' ) ) ) );
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/ab',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true', // public beacon: validated and rate-limited below
				'callback'            => array( __CLASS__, 'record' ),
			)
		);
	}

	public static function record( $req ) {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $ua || preg_match( '/bot|crawl|spider|slurp|preview|headless/i', $ua ) ) {
			return array( 'ok' => false );
		}
		$events = $req->get_param( 'e' );
		if ( ! is_array( $events ) ) {
			return new \WP_Error( 'editorialos_ab', 'Bad request.', array( 'status' => 400 ) );
		}
		$events = array_slice( $events, 0, 60 );
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key    = 'editorialos_abrl_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 20 );
		$used   = (int) get_transient( $key );
		if ( $used > 600 ) {
			return new \WP_Error( 'editorialos_ab', 'Too many requests.', array( 'status' => 429 ) );
		}
		set_transient( $key, $used + count( $events ), 10 * MINUTE_IN_SECONDS );

		$running = self::running_ids();
		$sum     = array();
		$counts  = array();
		foreach ( $events as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$p = (int) ( $e['p'] ?? 0 );
			$v = (int) ( $e['v'] ?? -1 );
			$t = ( $e['t'] ?? '' ) === 'c' ? 'c' : 'i';
			if ( ! in_array( $p, $running, true ) ) {
				continue;
			}
			$counts[ $p ] = $counts[ $p ] ?? count( self::variants( $p ) );
			if ( $v < 0 || $v >= $counts[ $p ] ) {
				continue;
			}
			$sum[ $p . ':' . $v ][ $t ] = ( $sum[ $p . ':' . $v ][ $t ] ?? 0 ) + 1;
		}
		global $wpdb;
		$tbl = self::table();
		foreach ( $sum as $pv => $n ) {
			list( $p, $v ) = array_map( 'intval', explode( ':', $pv ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO $tbl (post_id, variant, impressions, clicks) VALUES (%d, %d, %d, %d) ON DUPLICATE KEY UPDATE impressions = impressions + VALUES(impressions), clicks = clicks + VALUES(clicks)", $p, $v, min( 60, $n['i'] ?? 0 ), min( 60, $n['c'] ?? 0 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return array( 'ok' => true );
	}

	/* ------------------------------------------------------------------ hourly decision */

	/** [winner variant or null, reason] if the test should finish now; null to keep running. */
	public static function decide( $post_id ) {
		$stats = self::stats( $post_id );
		if ( count( $stats ) < 2 ) {
			return array( null, 'no alternative headlines' );
		}
		$min     = max( 50, (int) Settings::get( 'ab_min_impressions', 500 ) );
		$enough  = min( array_column( $stats, 'i' ) ) >= $min;
		$best    = 0;
		foreach ( $stats as $v => $s ) {
			if ( self::ctr( $s ) > self::ctr( $stats[ $best ] ) ) {
				$best = $v;
			}
		}
		$sig_best = $best > 0 && self::z( $stats[ $best ], $stats[0] ) >= self::Z_CRIT;
		if ( $enough && $sig_best ) {
			return array( $best, 'a clear winner' );
		}
		if ( $enough && 0 === $best ) {
			$all_worse = true;
			foreach ( $stats as $v => $s ) {
				if ( $v > 0 && self::z( $stats[0], $s ) < self::Z_CRIT ) {
					$all_worse = false;
				}
			}
			if ( $all_worse ) {
				return array( 0, 'the original headline did best' );
			}
		}
		$max     = (int) Settings::get( 'ab_max_hours', 72 );
		$started = (int) get_post_meta( $post_id, '_editorialos_ab_started', true );
		if ( $max > 0 && $started && time() - $started >= $max * HOUR_IN_SECONDS ) {
			return array( $sig_best ? $best : 0, 'time limit reached' . ( $sig_best ? '' : ', no clear winner — the original stays' ) );
		}
		return null;
	}

	public static function evaluate() {
		foreach ( self::running_ids() as $id ) {
			$p = get_post( $id );
			if ( ! $p || 'publish' !== $p->post_status ) {
				if ( ! $p || 'trash' === $p->post_status ) {
					self::set_running( $id, false );
				}
				continue;
			}
			$d = self::decide( $id );
			if ( $d ) {
				self::finish( $id, $d[0], $d[1] );
			}
		}
	}

	/* ------------------------------------------------------------------ story box */

	public static function box( $post ) {
		$alts  = self::alts( $post->ID );
		$state = self::state( $post->ID );
		echo '<div class="fn-ab-box"><p><strong>Headline test</strong><br><span class="description">Alternative headlines shown on story cards to different readers. The best one can win.</span></p>';
		for ( $i = 0; $i < self::MAX_ALTS; $i++ ) {
			printf( '<p><label for="editorialos_ab_alt_%1$d" class="screen-reader-text">Alternative headline %2$d</label><input type="text" id="editorialos_ab_alt_%1$d" class="widefat" name="fn[ab_alt][]" maxlength="200" value="%3$s" placeholder="Alternative headline %2$d"></p>', (int) $i, (int) $i + 1, esc_attr( $alts[ $i ] ?? '' ) );
		}
		printf( '<label><input type="hidden" name="fn[ab_sent]" value="1"><input type="checkbox" name="fn[ab_run]" value="1" %s> Run the test</label>', checked( 'running' === $state, true, false ) );
		if ( $state ) {
			$labels = array( 'running' => 'Running', 'done' => 'Finished', 'stopped' => 'Stopped' );
			$winner = 'done' === $state ? (int) get_post_meta( $post->ID, '_editorialos_ab_winner', true ) : -1;
			echo '<p class="description">Status: <strong>' . esc_html( $labels[ $state ] ?? $state ) . '</strong>' . ( 'publish' !== $post->post_status && 'running' === $state ? ' — counting starts when the story is published' : '' ) . '</p>';
			echo '<table class="widefat striped" style="font-size:12px"><thead><tr><th>Headline</th><th>Seen</th><th>Clicks</th><th>CTR</th></tr></thead><tbody>';
			$v = self::variants( $post->ID );
			foreach ( self::stats( $post->ID ) as $i => $s ) {
				printf( '<tr><td>%s%s</td><td>%s</td><td>%s</td><td>%s%%</td></tr>', 0 === $i ? '<em>Current:</em> ' : '', esc_html( ( $v[ $i ] ?? '' ) . ( $i === $winner ? ' ✓' : '' ) ), esc_html( number_format_i18n( $s['i'] ) ), esc_html( number_format_i18n( $s['c'] ) ), esc_html( number_format_i18n( self::ctr( $s ) * 100, 1 ) ) );
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	public static function save( $post_id, $in, $post ) {
		if ( empty( $in['ab_sent'] ) ) {
			return;
		}
		$alts = array();
		foreach ( array_slice( (array) ( $in['ab_alt'] ?? array() ), 0, self::MAX_ALTS ) as $a ) {
			$a = trim( mb_substr( sanitize_text_field( (string) $a ), 0, 200 ) );
			if ( '' !== $a && $a !== html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ) && ! in_array( $a, $alts, true ) ) {
				$alts[] = $a;
			}
		}
		$old     = self::alts( $post_id );
		$state   = self::state( $post_id );
		$run     = ! empty( $in['ab_run'] ) && $alts;
		$changed = $old !== $alts;
		if ( $alts ) {
			update_post_meta( $post_id, '_editorialos_ab_variants', wp_json_encode( $alts, JSON_UNESCAPED_UNICODE ) );
		} else {
			delete_post_meta( $post_id, '_editorialos_ab_variants' );
		}
		if ( $run && ( 'running' !== $state || $changed ) ) {
			// a new test, or the headlines changed: start counting afresh
			self::reset_stats( $post_id );
			update_post_meta( $post_id, '_editorialos_ab_state', 'running' );
			update_post_meta( $post_id, '_editorialos_ab_started', time() );
			delete_post_meta( $post_id, '_editorialos_ab_winner' );
			self::set_running( $post_id, true );
			Workflow::log( $post_id, 'headline_test', 'Headline test started with ' . count( $alts ) . ' alternative' . ( 1 === count( $alts ) ? '' : 's' ) );
		} elseif ( ! $run && 'running' === $state ) {
			self::finish( $post_id, null, 'switched off in the story' );
		} elseif ( ! $alts && $state ) {
			delete_post_meta( $post_id, '_editorialos_ab_state' );
			self::reset_stats( $post_id );
		}
	}

	/* ------------------------------------------------------------------ admin actions */

	private static function need( $post_id ) {
		if ( ! current_user_can( 'editorialos_view_analytics' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
	}

	public static function handle_stop() {
		check_admin_referer( 'editorialos_ab' );
		$id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;
		self::need( $id );
		if ( 'running' === self::state( $id ) ) {
			self::finish( $id, null, 'stopped by ' . wp_get_current_user()->display_name );
			Admin\Admin::toast( 'success', 'Test stopped. The current headline stays.' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-abtests' ) );
		exit;
	}

	public static function handle_apply() {
		check_admin_referer( 'editorialos_ab' );
		$id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;
		$v  = isset( $_POST['variant'] ) ? absint( $_POST['variant'] ) : 0;
		self::need( $id );
		if ( $v >= count( self::variants( $id ) ) ) {
			wp_die( esc_html__( 'Unknown headline.', 'sumcoders-newsroom' ), 400 );
		}
		if ( 'running' === self::state( $id ) ) {
			self::finish( $id, $v, 'ended by ' . wp_get_current_user()->display_name, false );
		}
		if ( 0 === $v ) {
			Admin\Admin::toast( 'success', 'The current headline stays.' );
		} else {
			$ok = self::apply( $id, $v );
			Admin\Admin::toast( $ok ? 'success' : 'error', $ok ? 'The headline was changed.' : 'That headline could not be applied.' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-abtests' ) );
		exit;
	}
}
