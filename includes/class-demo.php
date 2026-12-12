<?php
/**
 * Demo Manager. Everything an import creates is written to the demo registry table and tagged with
 * _editorialos_demo (posts, attachments) or editorialos_demo (terms). Removal only touches objects that are in the
 * registry AND still carry the tag, and keeps any post someone edited after the import. Categories and
 * terms that existed before the import are reused and never registered, so they are never removed.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Demo {

	const STATE = 'editorialos_demo_state';

	/** True while an import step runs: other modules use it to stay quiet (no social posts, no emails). */
	public static $importing = false;

	public static function init() {
		add_action( 'admin_post_editorialos_demo_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_editorialos_demo_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_editorialos_demo_reinstall', array( __CLASS__, 'handle_reinstall' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'forget_post' ) );
	}

	public static function data() {
		static $d = null;
		if ( null === $d ) {
			$d = require EDITORIALOS_NEWSROOM_DIR . 'includes/demo-data.php';
		}
		return $d;
	}

	public static function profiles() {
		return self::data()['profiles'];
	}

	/** @return array|null {profile, at, prev_template, market_hash} */
	public static function state() {
		$s = get_option( self::STATE, null );
		return is_array( $s ) ? $s : null;
	}

	public static function counts( $profile = null ) {
		global $wpdb;
		$t = Install::table( 'demo' );
		$rows = $profile
			? $wpdb->get_results( $wpdb->prepare( "SELECT object_type, COUNT(*) AS n FROM $t WHERE profile = %s GROUP BY object_type", $profile ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
			: $wpdb->get_results( "SELECT object_type, COUNT(*) AS n FROM $t GROUP BY object_type" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out = array();
		foreach ( $rows as $r ) {
			$out[ $r->object_type ] = (int) $r->n;
		}
		return $out;
	}

	private static function register( $profile, $type, $id ) {
		global $wpdb;
		$wpdb->insert( Install::table( 'demo' ), array( 'profile' => $profile, 'object_type' => $type, 'object_id' => (int) $id, 'created_at' => current_time( 'mysql', true ) ), array( '%s', '%s', '%d', '%s' ) );
	}

	/** A demo post deleted by hand leaves the registry too. */
	public static function forget_post( $post_id ) {
		global $wpdb;
		if ( get_post_meta( $post_id, '_editorialos_demo', true ) ) {
			$t = Install::table( 'demo' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE object_id = %d AND object_type IN ('post','draft','ad','attachment')", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
	}

	/** Term by name in a taxonomy; created (and registered) only when it does not exist. */
	private static function term( $profile, $name, $tax, $parent = 0, $desc = '', $slug = '' ) {
		$existing = $slug ? get_term_by( 'slug', $slug, $tax ) : get_term_by( 'name', $name, $tax );
		if ( $existing ) {
			return (int) $existing->term_id;
		}
		$args = array( 'parent' => $parent, 'description' => $desc );
		if ( $slug ) {
			$args['slug'] = $slug;
		}
		$r = wp_insert_term( $name, $tax, $args );
		if ( is_wp_error( $r ) ) {
			return 0;
		}
		update_term_meta( $r['term_id'], 'editorialos_demo', $profile );
		self::register( $profile, 'term:' . substr( $tax, 0, 14 ), $r['term_id'] );
		return (int) $r['term_id'];
	}

	/* ------------------------------------------------------------------ Import, in steps */

	/** step => [label, optional part?] — optional parts can be left out at import and removed on their own. */
	const STEPS = array(
		'terms'       => array( 'Categories, locations and topics', false ),
		'media'       => array( 'Images', false ),
		'authors'     => array( 'Authors & staff profiles', true ),
		'stories'     => array( 'Stories, briefs, market reports and live coverage', false ),
		'workflow'    => array( 'Stories in the editorial workflow', true ),
		'ads'         => array( 'Ads and ad statistics', true ),
		'subscribers' => array( 'Newsletter subscribers', true ),
		'analytics'   => array( 'Readership history', true ),
		'finish'      => array( 'Homepage template and market data', false ),
	);

	/** Removable groups => [label, registry object types]. */
	const GROUPS = array(
		'stories'     => array( 'Stories, images and terms', array( 'post', 'attachment', 'term:' ) ),
		'workflow'    => array( 'Workflow drafts', array( 'draft' ) ),
		'authors'     => array( 'Authors', array( 'user' ) ),
		'ads'         => array( 'Ads', array( 'ad' ) ),
		'subscribers' => array( 'Subscribers', array( 'subscriber' ) ),
		'analytics'   => array( 'Readership history', array( 'vstats' ) ),
	);

	const RUN = 'editorialos_demo_run';

	/** Fictional newsroom staff. login => [name, role, job title, department, beats, bio] */
	const AUTHORS = array(
		'demo-adaeze' => array( 'Adaeze Okafor', 'editorialos_editor_in_chief', 'Editor-in-Chief', 'news', 'Politics, policy', 'Adaeze has led the newsroom since its launch and edits the weekend analysis pages.' ),
		'demo-tunde'  => array( 'Tunde Bakare', 'editorialos_news_editor', 'Business Editor', 'business', 'Banking, markets, energy', 'Tunde covers banks, capital markets and the companies that move them.' ),
		'demo-kemi'   => array( 'Kemi Adeyemi', 'editorialos_reporter', 'City Reporter', 'city', 'Transport, housing, Lagos', 'Kemi reports on how Lagos moves, builds and lives.' ),
		'demo-ibrahim' => array( 'Ibrahim Musa', 'editorialos_correspondent', 'Abuja Correspondent', 'politics', 'National Assembly, elections', 'Ibrahim covers the National Assembly and the presidency from Abuja.' ),
		'demo-zainab' => array( 'Zainab Bello', 'editorialos_photographer', 'Photo Editor', 'photo', 'Photography, video', 'Zainab runs the photo desk and shoots the city at all hours.' ),
		'demo-chidi'  => array( 'Chidi Nwosu', 'editorialos_journalist', 'Lifestyle & Culture Writer', 'news', 'Music, film, food', 'Chidi writes about culture, food and the creator economy.' ),
	);

	/** Stories in progress: [state, title, desk, author index, assignee index, deadline hours from now (negative = overdue), note] */
	const WORKFLOW = array(
		array( 'pending', 'Ferry operators seek new routes as bridge repairs drag on', 'news', 2, 2, 6, '' ),
		array( 'review', 'What the new tariff bands mean for small businesses', 'business', 1, 1, 3, '' ),
		array( 'approved', 'Inside the race to digitise the ports', 'business', 1, 1, 0, '' ),
		array( 'rejected', 'Council budget: the numbers behind the headlines', 'politics', 3, 3, 24, 'Two figures in the third paragraph do not match the published budget — please check them against page 14.' ),
		array( 'draft', 'Ten places to eat in Yaba this month', 'lifestyle', 5, 5, -5, '' ),
		array( 'draft', 'Photo essay: a night shift at the fish market', 'news', 4, 4, 30, '' ),
	);

	/** Demo ads: [name, advertiser, campaign, placement, devices, image index] */
	const ADS = array(
		array( 'Kestrel Bank — homepage billboard', 'Kestrel Bank (fictional)', 'Savings drive', 'home_mid', 'all', 1 ),
		array( 'Harbourline — article sidebar', 'Harbourline Logistics (fictional)', 'Same-day delivery', 'sidebar', 'desktop', 4 ),
		array( 'Bluefin Pay — in-article', 'Bluefin Pay (fictional)', 'App launch', 'in_article', 'all', 6 ),
	);

	/** Start an import: checks, the run record and the demo state (so removal works even if it stops half way). */
	public static function begin( $profile, array $parts ) {
		$profiles = self::profiles();
		if ( ! isset( $profiles[ $profile ] ) ) {
			return new \WP_Error( 'editorialos_demo', 'Unknown demo profile.' );
		}
		$state = self::state();
		if ( $state ) {
			return new \WP_Error( 'editorialos_demo', sprintf( 'The %s demo is installed. Remove it before importing another.', $profiles[ $state['profile'] ]['label'] ?? $state['profile'] ) );
		}
		$optional = array_keys( array_filter( self::STEPS, static fn( $s ) => $s[1] ) );
		$parts    = array_values( array_intersect( $parts, $optional ) );
		if ( ! Plugin::on( 'ads' ) ) {
			$parts = array_diff( $parts, array( 'ads' ) );
		}
		if ( ! Plugin::on( 'newsletter' ) ) {
			$parts = array_diff( $parts, array( 'subscribers' ) );
		}
		if ( ! Plugin::on( 'analytics' ) ) {
			$parts = array_diff( $parts, array( 'analytics' ) );
		}
		$steps = array_values( array_filter( array_keys( self::STEPS ), static fn( $k ) => ! self::STEPS[ $k ][1] || in_array( $k, $parts, true ) ) );
		update_option(
			self::STATE,
			array(
				'profile'       => $profile,
				'at'            => time(),
				'by'            => get_current_user_id(),
				'prev_template' => (string) Settings::get( 'home_template', 'global' ),
				'market_hash'   => '',
				'parts'         => array_values( $parts ),
				'complete'      => false,
				'vstats'        => array(),
			),
			false
		);
		update_option( self::RUN, array( 'profile' => $profile, 'steps' => $steps, 'done' => array(), 'ctx' => array() ), false );
		Audit::log( 'demo_import_started', $profile, implode( ', ', $parts ) );
		return $steps;
	}

	/** Run one import step. @return array{done: string[], left: string[]}|\WP_Error */
	public static function step( $step ) {
		$run = get_option( self::RUN );
		if ( ! is_array( $run ) || ! in_array( $step, $run['steps'], true ) ) {
			return new \WP_Error( 'editorialos_demo', 'No import is running, or that step is not part of it.' );
		}
		if ( ! in_array( $step, $run['done'], true ) ) {
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 300 ); // phpcs:ignore
			}
			wp_defer_term_counting( true );
			self::$importing = true;
			$ctx = (array) $run['ctx'];
			call_user_func_array( array( __CLASS__, 'step_' . $step ), array( $run['profile'], &$ctx ) );
			wp_defer_term_counting( false );
			self::$importing = false;
			$run['ctx']    = $ctx;
			$run['done'][] = $step;
			update_option( self::RUN, $run, false );
		}
		$left = array_values( array_diff( $run['steps'], $run['done'] ) );
		if ( ! $left ) {
			$state             = self::state();
			$state['complete'] = true;
			update_option( self::STATE, $state, false );
			delete_option( self::RUN );
			Audit::log( 'demo_imported', $run['profile'], implode( ', ', $run['steps'] ) );
		}
		return array( 'done' => $run['done'], 'left' => $left );
	}

	/** Whole import in one request (used without JavaScript). @return true|\WP_Error */
	public static function import( $profile, array $parts = array( 'authors', 'workflow', 'ads', 'subscribers', 'analytics' ) ) {
		$steps = self::begin( $profile, $parts );
		if ( is_wp_error( $steps ) ) {
			return $steps;
		}
		foreach ( $steps as $s ) {
			$r = self::step( $s );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		return true;
	}

	private static function step_terms( $profile, array &$ctx ) {
		$d = self::data();
		foreach ( $d['desks'] as $slug => $def ) {
			$ctx['desk'][ $slug ] = self::term( $profile, $def[0], 'category', 0, $def[1], $slug );
		}
		foreach ( $d['locations'] as $city => $areas ) {
			$ctx['loc'][ $city ] = self::term( $profile, $city, 'editorialos_location' );
			foreach ( $areas as $area ) {
				$ctx['loc'][ $area ] = self::term( $profile, $area, 'editorialos_location', $ctx['loc'][ $city ] );
			}
		}
		foreach ( $d['topics'] as $t ) {
			$ctx['topic'][ $t ] = self::term( $profile, $t, 'editorialos_topic' );
		}
		foreach ( $d['industries'] as $t ) {
			self::term( $profile, $t, 'editorialos_industry' );
		}
	}

	private static function step_media( $profile, array &$ctx ) {
		$ctx['images'] = self::images( $profile );
	}

	private static function step_authors( $profile, array &$ctx ) {
		$ctx['users'] = array();
		foreach ( self::AUTHORS as $login => $a ) {
			if ( username_exists( $login ) ) {
				$u = get_user_by( 'login', $login );
				if ( $u && get_user_meta( $u->ID, 'editorialos_demo', true ) ) {
					$ctx['users'][] = $u->ID;
				}
				continue;
			}
			$parts = explode( ' ', $a[0], 2 );
			$uid   = wp_insert_user(
				array(
					'user_login'   => $login,
					'user_email'   => $login . '@example.com', // reserved domain: mail never reaches anyone
					'user_pass'    => wp_generate_password( 40, true, true ),
					'display_name' => $a[0],
					'first_name'   => $parts[0],
					'last_name'    => $parts[1] ?? '',
					'role'         => get_role( $a[1] ) ? $a[1] : 'author',
					'description'  => $a[5] . ' (Fictional demo profile.)',
				)
			);
			if ( is_wp_error( $uid ) ) {
				continue;
			}
			update_user_meta( $uid, 'editorialos_demo', $profile );
			update_user_meta( $uid, 'editorialos_job_title', $a[2] );
			update_user_meta( $uid, 'editorialos_department', $a[3] );
			update_user_meta( $uid, 'editorialos_beats', $a[4] );
			update_user_meta( $uid, 'editorialos_email_notify', 'off' );
			self::register( $profile, 'user', $uid );
			$ctx['users'][] = (int) $uid;
		}
		// Staff photos from the demo images, when they were imported first.
		foreach ( $ctx['users'] as $j => $uid ) {
			if ( ! empty( $ctx['images'] ) && ! get_user_meta( $uid, 'editorialos_photo', true ) ) {
				update_user_meta( $uid, 'editorialos_photo', $ctx['images'][ ( $j + 2 ) % count( $ctx['images'] ) ] );
			}
		}
	}

	private static function author_for( array $ctx, $i ) {
		$users = $ctx['users'] ?? array();
		return $users ? $users[ $i % count( $users ) ] : ( get_current_user_id() ? get_current_user_id() : 1 );
	}

	private static function step_stories( $profile, array &$ctx ) {
		global $wpdb;
		$d      = self::data();
		$p      = self::profiles()[ $profile ];
		$desk   = $ctx['desk'] ?? array();
		$loc    = $ctx['loc'] ?? array();
		$topic  = $ctx['topic'] ?? array();
		$images = $ctx['images'] ?? array();
		$note   = '<p class="fn-demo-note"><em>Demo content from the Sumcoders Newsroom Demo Manager. The companies, people and figures in it are fictional.</em></p>';
		$i      = 0;
		$now    = time();
		$made   = array();
		foreach ( $p['stories'] as $s ) {
			list( $dk, $title, $kicker, $stand, $flags, $where, $top, $format, $hours ) = $s;
			$pool  = $d['paragraphs'][ $dk ] ?? $d['paragraphs']['news'];
			$paras = array();
			for ( $k = 0; $k < min( 6, count( $pool ) + 1 ); $k++ ) {
				$paras[] = $pool[ ( $i + $k * 2 ) % count( $pool ) ];
			}
			$body = '<p>' . esc_html( $stand ) . '</p>' . implode( '', array_map( static fn( $x ) => '<p>' . esc_html( $x ) . '</p>', array_unique( $paras ) ) );
			if ( 2 === $i % 3 ) {
				$body .= '<h2>What happens next</h2><p>' . esc_html( $pool[ ( $i + 1 ) % count( $pool ) ] ) . '</p>';
			}
			if ( 0 === $i % 4 ) {
				$body .= '<blockquote class="wp-block-quote"><p>' . esc_html( 'We will publish the full data so that anyone can check the numbers for themselves.' ) . '</p></blockquote>';
			}
			$id = self::post( $profile, array( 'post_type' => 'post', 'post_title' => $title, 'post_excerpt' => $stand, 'post_content' => $body . $note, 'post_author' => self::author_for( $ctx, $i ), 'post_date' => wp_date( 'Y-m-d H:i:s', $now - (int) ( $hours * HOUR_IN_SECONDS ) ) ) );
			if ( ! $id ) {
				continue;
			}
			$made[] = $id;
			if ( isset( $desk[ $dk ] ) ) {
				wp_set_post_categories( $id, array( $desk[ $dk ] ) );
			}
			if ( $where && isset( $loc[ $where ] ) ) {
				wp_set_object_terms( $id, array( $loc[ $where ] ), 'editorialos_location' );
				Content::set_meta( $id, 'dateline', strtoupper( $where ) );
			}
			if ( $top && isset( $topic[ $top ] ) ) {
				wp_set_object_terms( $id, array( $topic[ $top ] ), 'editorialos_topic' );
			}
			Content::set_meta( $id, 'kicker', $kicker );
			Content::set_meta( $id, 'subtitle', $stand );
			Content::set_meta( $id, 'format', $format );
			Content::set_meta( $id, 'fact_checked', true );
			foreach ( $flags as $f ) {
				Content::set_meta( $id, $f, true );
				if ( 'breaking' === $f ) {
					update_post_meta( $id, '_editorialos_breaking_at', $now - (int) ( $hours * HOUR_IN_SECONDS ) );
				}
			}
			if ( $images ) {
				set_post_thumbnail( $id, $images[ $i % count( $images ) ] );
			}
			if ( in_array( 'live', $flags, true ) ) {
				$n = count( $p['live'] );
				foreach ( $p['live'] as $j => $u ) {
					$uid = Live::add( $id, $u[0], $u[1], 0 === $j, 0 === $j % 2 );
					$wpdb->update( Install::table( 'live' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', $now - ( $n - $j ) * 17 * MINUTE_IN_SECONDS ) ), array( 'id' => $uid ) );
				}
			}
			++$i;
		}
		foreach ( $p['briefs'] as $j => $b ) {
			$id = self::post( $profile, array( 'post_type' => 'editorialos_brief', 'post_title' => $b[0], 'post_content' => '<p>' . esc_html( $b[0] ) . '. More details as they become available.</p>' . $note, 'post_author' => self::author_for( $ctx, 2 ), 'post_date' => wp_date( 'Y-m-d H:i:s', $now - ( $j + 1 ) * 47 * MINUTE_IN_SECONDS ) ) );
			if ( $id ) {
				$made[] = $id;
				if ( isset( $loc[ $b[1] ] ) ) {
					wp_set_object_terms( $id, array( $loc[ $b[1] ] ), 'editorialos_location' );
					Content::set_meta( $id, 'dateline', strtoupper( $b[1] ) );
				}
			}
		}
		foreach ( $p['reports'] as $j => $r ) {
			$id = self::post( $profile, array( 'post_type' => 'editorialos_mreport', 'post_title' => $r[0], 'post_excerpt' => $r[1], 'post_content' => '<p>' . esc_html( $r[1] ) . '</p>' . implode( '', array_map( static fn( $x ) => '<p>' . esc_html( $x ) . '</p>', array_slice( $d['paragraphs']['business'], $j, 3 ) ) ) . $note, 'post_author' => self::author_for( $ctx, 1 ), 'post_date' => wp_date( 'Y-m-d H:i:s', $now - ( $j + 1 ) * 5 * HOUR_IN_SECONDS ) ) );
			if ( $id ) {
				$made[] = $id;
				if ( isset( $desk['business'] ) ) {
					wp_set_post_categories( $id, array( $desk['business'] ) );
				}
				Content::set_meta( $id, 'kicker', 'MARKETS' );
				if ( $images ) {
					set_post_thumbnail( $id, $images[ ( $j + 3 ) % count( $images ) ] );
				}
			}
		}
		$ctx['made'] = $made;
	}

	private static function step_workflow( $profile, array &$ctx ) {
		global $wpdb;
		$d    = self::data();
		$note = '<p class="fn-demo-note"><em>Demo content from the Sumcoders Newsroom Demo Manager.</em></p>';
		foreach ( self::WORKFLOW as $j => $w ) {
			list( $state, $title, $dk, $ai, $asi, $dl, $why ) = $w;
			$pool = $d['paragraphs'][ $dk ] ?? $d['paragraphs']['news'];
			$id   = self::post(
				$profile,
				array(
					'post_type'    => 'post',
					'post_status'  => in_array( $state, array( 'pending', 'review', 'approved' ), true ) ? 'pending' : 'draft',
					'post_title'   => $title,
					'post_content' => '<p>' . esc_html( $pool[ $j % count( $pool ) ] ) . '</p><p>' . esc_html( $pool[ ( $j + 1 ) % count( $pool ) ] ) . '</p>' . $note,
					'post_author'  => self::author_for( $ctx, $ai ),
				),
				'draft'
			);
			if ( ! $id ) {
				continue;
			}
			if ( isset( $ctx['desk'][ $dk ] ) ) {
				wp_set_post_categories( $id, array( $ctx['desk'][ $dk ] ) );
			}
			if ( in_array( $state, array( 'review', 'approved', 'rejected' ), true ) ) {
				update_post_meta( $id, '_editorialos_stage', $state );
			}
			update_post_meta( $id, '_editorialos_assignee', (string) self::author_for( $ctx, $asi ) );
			if ( $dl ) {
				update_post_meta( $id, '_editorialos_deadline', wp_date( 'Y-m-d H:i', time() + $dl * HOUR_IN_SECONDS ) );
				if ( $dl < 0 ) {
					update_post_meta( $id, '_editorialos_deadline_reminded', wp_date( 'Y-m-d H:i', time() + $dl * HOUR_IN_SECONDS ) ); // no reminder emails for demo drafts
				}
			}
			$log = array( 'submitted' => in_array( $state, array( 'pending', 'review', 'approved', 'rejected' ), true ), 'review_started' => in_array( $state, array( 'review', 'approved', 'rejected' ), true ), 'approved' => 'approved' === $state, 'rejected' => 'rejected' === $state );
			$t   = 3;
			foreach ( $log as $action => $on ) {
				if ( $on ) {
					$wpdb->insert( Install::table( 'activity' ), array( 'post_id' => $id, 'user_id' => 'submitted' === $action ? self::author_for( $ctx, $ai ) : self::author_for( $ctx, 0 ), 'action' => $action, 'note' => 'rejected' === $action ? $why : '', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $t * HOUR_IN_SECONDS ) ) );
					--$t;
				}
			}
		}
	}

	private static function step_ads( $profile, array &$ctx ) {
		global $wpdb;
		$images = $ctx['images'] ?? array();
		if ( ! $images ) {
			return;
		}
		foreach ( self::ADS as $j => $a ) {
			$id = self::post( $profile, array( 'post_type' => Ads::CPT, 'post_title' => $a[0] . ' (demo)' ), 'ad' );
			if ( ! $id ) {
				continue;
			}
			$meta = array( 'placement' => $a[3], 'kind' => 'image', 'image' => $images[ $a[5] % count( $images ) ], 'url' => home_url( '/' ), 'alt' => 'Demo advertisement', 'html' => '', 'advertiser' => $a[1], 'campaign' => $a[2], 'devices' => $a[4], 'start' => '', 'end' => '', 'cats' => array(), 'weight' => 1 );
			foreach ( $meta as $k => $v ) {
				update_post_meta( $id, '_editorialos_ad_' . $k, $v );
			}
			// 30 days of statistics
			for ( $dd = 29; $dd >= 0; $dd-- ) {
				$imp = 180 + ( ( $dd * 53 + $j * 97 ) % 240 );
				$wpdb->replace( Install::table( 'adev' ), array( 'ad_id' => $id, 'day' => gmdate( 'Y-m-d', current_time( 'timestamp' ) - $dd * DAY_IN_SECONDS ), 'impressions' => $imp, 'clicks' => (int) round( $imp * ( 0.004 + $j * 0.003 ) ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
			}
		}
		delete_transient( 'editorialos_ads' );
	}

	private static function step_subscribers( $profile, array &$ctx ) {
		global $wpdb;
		$t     = Install::table( 'subs' );
		$keys  = array_keys( Settings::lists() );
		$names = array( 'Bola', 'Efe', 'Ngozi', 'Segun', 'Amaka', 'Yusuf', 'Ife', 'Uche', 'Halima', 'Femi', 'Ada', 'Musa', 'Tola', 'Obi', 'Funke', 'Kola', 'Nneka', 'Sani', 'Wale', 'Chioma', 'Dayo', 'Hauwa', 'Emeka', 'Rita', 'Gbenga' );
		foreach ( $names as $j => $n ) {
			$status = 0 === $j % 9 ? 'unsubscribed' : ( 0 === $j % 7 ? 'pending' : 'subscribed' );
			$when   = gmdate( 'Y-m-d H:i:s', time() - ( ( $j * 29 ) % 30 ) * DAY_IN_SECONDS - $j * 3600 );
			$ok     = $wpdb->insert(
				$t,
				array(
					'email'        => 'demo-reader-' . ( $j + 1 ) . '@example.com',
					'name'         => $n,
					'status'       => $status,
					'lists'        => implode( ',', array_slice( $keys, 0, 1 + $j % max( 1, count( $keys ) ) ) ),
					'source'       => 'demo',
					'token'        => wp_generate_password( 40, false ),
					'created_at'   => $when,
					'confirmed_at' => 'subscribed' === $status ? $when : null,
				)
			);
			if ( $ok ) {
				self::register( $profile, 'subscriber', (int) $wpdb->insert_id );
			}
		}
	}

	private static function step_analytics( $profile, array &$ctx ) {
		global $wpdb;
		$made  = $ctx['made'] ?? array();
		$total = array();
		foreach ( $made as $k => $pid ) {
			$base = 12 + ( ( $k * 37 ) % 90 );
			for ( $dd = 29; $dd >= 0; $dd-- ) {
				$day = gmdate( 'Y-m-d', current_time( 'timestamp' ) - $dd * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
				$n   = (int) round( $base * ( 0.55 + 0.45 * ( ( 29 - $dd ) / 29 ) ) * ( 1 + 0.25 * sin( $dd + $k ) ) );
				Metrics::hit( $pid, max( 1, $n ), $day );
				$total[ $day ] = ( $total[ $day ] ?? 0 ) + max( 1, $n );
			}
		}
		// Sources, devices and referrers in realistic shares; recorded so removal can subtract exactly these.
		$shares = array( array( 'source', 'search', 0.38 ), array( 'source', 'social', 0.27 ), array( 'source', 'direct', 0.22 ), array( 'source', 'referral', 0.08 ), array( 'source', 'internal', 0.05 ), array( 'device', 'mobile', 0.71 ), array( 'device', 'desktop', 0.24 ), array( 'device', 'tablet', 0.05 ), array( 'ref', 'Google', 0.35 ), array( 'ref', 'Facebook', 0.12 ), array( 'ref', 'X', 0.08 ), array( 'ref', 'WhatsApp', 0.05 ), array( 'ref', 'nairaland.com', 0.04 ) );
		$t      = Install::table( 'vstats' );
		$rec    = array();
		foreach ( $total as $day => $views ) {
			foreach ( $shares as $sh ) {
				$n = (int) round( $views * $sh[2] );
				if ( $n > 0 ) {
					$wpdb->query( $wpdb->prepare( "INSERT INTO $t (day, dim, dkey, views) VALUES (%s, %s, %s, %d) ON DUPLICATE KEY UPDATE views = views + VALUES(views)", $day, $sh[0], $sh[1], $n ) ); // phpcs:ignore WordPress.DB.PreparedSQL
					$rec[]   = array( $day, $sh[0], $sh[1], $n );
				}
			}
		}
		$state           = self::state();
		$state['vstats'] = $rec;
		update_option( self::STATE, $state, false );
		self::register( $profile, 'vstats', 0 );
	}

	private static function step_finish( $profile, array &$ctx ) {
		$d     = self::data();
		$state = self::state();
		if ( ! Market::data()['items'] ) {
			Market::save( $d['market'] );
			$state['market_hash'] = md5( wp_json_encode( Market::data()['items'] ) );
		}
		Settings::update( array( 'home_template' => self::profiles()[ $profile ]['template'] ) );
		update_option( self::STATE, $state, false );
	}

	private static function post( $profile, array $args, $type = 'post' ) {
		$args += array( 'post_status' => 'publish', 'comment_status' => 'closed' );
		$id = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		update_post_meta( $id, '_editorialos_demo', $profile );
		self::register( $profile, $type, $id );
		return (int) $id;
	}

	/** Copy the bundled demo images into the media library. @return int[] attachment IDs */
	private static function images( $profile ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$files = glob( EDITORIALOS_NEWSROOM_DIR . 'assets/demo/*.jpg' );
		$ids   = array();
		foreach ( (array) $files as $f ) {
			$tmp = wp_tempnam( basename( $f ) );
			if ( ! $tmp || ! copy( $f, $tmp ) ) {
				continue;
			}
			$label = ucwords( str_replace( array( '-', '_' ), ' ', preg_replace( '/^\d+-/', '', basename( $f, '.jpg' ) ) ) );
			$id    = media_handle_sideload( array( 'name' => 'editorialos-demo-' . basename( $f ), 'tmp_name' => $tmp ), 0, 'Demo image: ' . $label );
			if ( is_wp_error( $id ) ) {
				wp_delete_file( $tmp );
				continue;
			}
			update_post_meta( $id, '_wp_attachment_image_alt', 'Illustration: ' . strtolower( $label ) );
			update_post_meta( $id, '_editorialos_demo', $profile );
			self::register( $profile, 'attachment', $id );
			$ids[] = (int) $id;
		}
		return $ids;
	}

	/** Which removable groups are still installed. @return string[] */
	public static function installed_groups() {
		$c   = self::counts();
		$out = array();
		foreach ( self::GROUPS as $g => $def ) {
			foreach ( $c as $type => $n ) {
				foreach ( $def[1] as $prefix ) {
					if ( $n && ( $type === $prefix || ( str_ends_with( $prefix, ':' ) && str_starts_with( $type, $prefix ) ) ) ) {
						$out[ $g ] = true;
					}
				}
			}
		}
		return array_keys( $out );
	}

	private static function in_groups( $type, array $groups ) {
		foreach ( $groups as $g ) {
			foreach ( self::GROUPS[ $g ][1] ?? array() as $prefix ) {
				if ( $type === $prefix || ( str_ends_with( $prefix, ':' ) && str_starts_with( $type, $prefix ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Is an attachment still used by a post (featured, social or ad image) or a staff photo? @return array [used by demo objects only, used by real content] */
	private static function attachment_users( $aid ) {
		global $wpdb;
		$posts = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_thumbnail_id','_editorialos_ad_image','_editorialos_social_image') AND meta_value = %s", (string) $aid ) );
		$users = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'editorialos_photo' AND meta_value = %s", (string) $aid ) );
		$demo  = false;
		$real  = false;
		foreach ( $posts as $pid ) {
			if ( ! get_post( $pid ) ) {
				continue;
			}
			get_post_meta( $pid, '_editorialos_demo', true ) ? $demo = true : $real = true;
		}
		foreach ( $users as $uid ) {
			get_user_meta( $uid, 'editorialos_demo', true ) ? $demo = true : $real = true;
		}
		return array( $demo, $real );
	}

	/**
	 * Remove demo content: everything, or only some groups (see GROUPS).
	 *
	 * @param string[]|null $groups
	 * @return array report
	 */
	public static function remove( $groups = null ) {
		global $wpdb;
		$groups = null === $groups ? array_keys( self::GROUPS ) : array_values( array_intersect( (array) $groups, array_keys( self::GROUPS ) ) );
		$state  = self::state();
		$t      = Install::table( 'demo' );
		$rows   = $wpdb->get_results( "SELECT id, profile, object_type, object_id, created_at FROM $t ORDER BY id DESC" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rep    = array( 'posts' => 0, 'media' => 0, 'terms' => 0, 'users' => 0, 'ads' => 0, 'subscribers' => 0, 'analytics' => 0, 'kept' => array() );
		$drop   = array(); // registry rows that are finished with
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore
		}
		delete_option( self::RUN );
		$me = get_current_user_id() ? get_current_user_id() : 1;

		// 1. Posts of every kind (stories, workflow drafts, ads).
		foreach ( $rows as $r ) {
			if ( ! in_array( $r->object_type, array( 'post', 'draft', 'ad' ), true ) || ! self::in_groups( $r->object_type, $groups ) ) {
				continue;
			}
			$drop[] = (int) $r->id;
			$post   = get_post( (int) $r->object_id );
			if ( ! $post || get_post_meta( $post->ID, '_editorialos_demo', true ) !== $r->profile ) {
				continue;
			}
			// Edited by someone after the import (2-minute grace for the import itself)? Keep it as their own.
			if ( Content::modified_ts( $post ) > strtotime( $r->created_at . ' UTC' ) + 120 ) {
				$rep['kept'][] = $post->ID;
				delete_post_meta( $post->ID, '_editorialos_demo' );
				continue;
			}
			foreach ( array( 'live', 'metrics', 'activity' ) as $tb ) {
				$wpdb->delete( Install::table( $tb ), array( 'post_id' => $post->ID ), array( '%d' ) );
			}
			if ( 'ad' === $r->object_type ) {
				$wpdb->delete( Install::table( 'adev' ), array( 'ad_id' => $post->ID ), array( '%d' ) );
				++$rep['ads'];
			} else {
				++$rep['posts'];
			}
			wp_delete_post( $post->ID, true );
		}
		delete_transient( 'editorialos_ads' );

		// 2. Users: their remaining content goes to the person removing the demo.
		foreach ( $rows as $r ) {
			if ( 'user' !== $r->object_type || ! self::in_groups( 'user', $groups ) ) {
				continue;
			}
			$drop[] = (int) $r->id;
			$uid    = (int) $r->object_id;
			if ( $uid === $me || ! get_userdata( $uid ) || get_user_meta( $uid, 'editorialos_demo', true ) !== $r->profile ) {
				continue;
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			if ( wp_delete_user( $uid, $me ) ) {
				++$rep['users'];
			}
		}

		// 3. Subscribers (only rows still marked as demo).
		foreach ( $rows as $r ) {
			if ( 'subscriber' !== $r->object_type || ! self::in_groups( 'subscriber', $groups ) ) {
				continue;
			}
			$drop[] = (int) $r->id;
			$rep['subscribers'] += (int) $wpdb->delete( Install::table( 'subs' ), array( 'id' => (int) $r->object_id, 'source' => 'demo' ), array( '%d', '%s' ) );
		}

		// 4. Readership sources: subtract exactly what the import added.
		if ( self::in_groups( 'vstats', $groups ) ) {
			$vt = Install::table( 'vstats' );
			foreach ( (array) ( $state['vstats'] ?? array() ) as $v ) {
				$wpdb->query( $wpdb->prepare( "UPDATE $vt SET views = GREATEST(CAST(views AS SIGNED) - %d, 0) WHERE day = %s AND dim = %s AND dkey = %s", $v[3], $v[0], $v[1], $v[2] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				++$rep['analytics'];
			}
			$wpdb->query( "DELETE FROM $vt WHERE views = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $rows as $r ) {
				if ( 'vstats' === $r->object_type ) {
					$drop[] = (int) $r->id;
				}
			}
			if ( $state ) {
				$state['vstats'] = array();
			}
		}

		// 5. Images: removed once nothing uses them; kept (and handed over) when real content uses them.
		foreach ( $rows as $r ) {
			if ( 'attachment' !== $r->object_type ) {
				continue;
			}
			$att = get_post( (int) $r->object_id );
			if ( ! $att || get_post_meta( $att->ID, '_editorialos_demo', true ) !== $r->profile ) {
				$drop[] = (int) $r->id;
				continue;
			}
			list( $demo_use, $real_use ) = self::attachment_users( $att->ID );
			if ( $real_use ) {
				$rep['kept'][] = $att->ID;
				delete_post_meta( $att->ID, '_editorialos_demo' );
				$drop[] = (int) $r->id;
			} elseif ( ! $demo_use && in_array( 'stories', $groups, true ) ) {
				if ( wp_delete_attachment( $att->ID, true ) ) {
					++$rep['media'];
				}
				$drop[] = (int) $r->id;
			}
		}

		// 6. Terms, with the stories.
		if ( in_array( 'stories', $groups, true ) ) {
			foreach ( $rows as $r ) {
				if ( ! str_starts_with( $r->object_type, 'term:' ) ) {
					continue;
				}
				$tax  = substr( $r->object_type, 5 );
				$tid  = (int) $r->object_id;
				$term = taxonomy_exists( $tax ) ? get_term( $tid, $tax ) : null;
				if ( ! $term || is_wp_error( $term ) || get_term_meta( $tid, 'editorialos_demo', true ) !== $r->profile ) {
					$drop[] = (int) $r->id;
					continue;
				}
				$used = get_objects_in_term( $tid, $tax );
				$used = is_array( $used ) ? $used : array();
				$real = array_filter( $used, static fn( $oid ) => ! get_post_meta( $oid, '_editorialos_demo', true ) );
				$kids = get_terms( array( 'taxonomy' => $tax, 'parent' => $tid, 'hide_empty' => false, 'fields' => 'ids' ) );
				$kids = is_array( $kids ) ? array_filter( $kids, static fn( $k ) => ! get_term_meta( $k, 'editorialos_demo', true ) ) : array();
				if ( $real || $kids ) {
					$rep['kept'][] = 'term ' . $term->name;
					delete_term_meta( $tid, 'editorialos_demo' );
					$drop[] = (int) $r->id;
					continue;
				}
				if ( $used ) {
					continue; // still used by demo content from another group: removed with it later
				}
				if ( 'category' === $tax && (int) get_option( 'default_category' ) === $tid ) {
					$drop[] = (int) $r->id;
					continue;
				}
				// children first: a demo city's demo neighbourhoods are deleted before the city
				$demo_kids = get_terms( array( 'taxonomy' => $tax, 'parent' => $tid, 'hide_empty' => false, 'fields' => 'ids' ) );
				foreach ( is_array( $demo_kids ) ? $demo_kids : array() as $k ) {
					if ( get_term_meta( $k, 'editorialos_demo', true ) && ! get_objects_in_term( $k, $tax ) ) {
						wp_delete_term( $k, $tax );
						++$rep['terms'];
					}
				}
				if ( ! is_wp_error( wp_delete_term( $tid, $tax ) ) ) {
					++$rep['terms'];
				}
				$drop[] = (int) $r->id;
			}
		}

		if ( $drop ) {
			$wpdb->query( "DELETE FROM $t WHERE id IN (" . implode( ',', array_map( 'intval', array_unique( $drop ) ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t" ); // phpcs:ignore WordPress.DB.PreparedSQL

		if ( $state && ( ! $left || in_array( 'stories', $groups, true ) ) ) {
			if ( ! empty( $state['market_hash'] ) && md5( wp_json_encode( Market::data()['items'] ) ) === $state['market_hash'] ) {
				delete_option( Market::OPTION );
				$state['market_hash'] = '';
			}
			$demo_tpl = self::profiles()[ $state['profile'] ]['template'] ?? '';
			if ( Settings::get( 'home_template' ) === $demo_tpl && ! empty( $state['prev_template'] ) ) {
				Settings::update( array( 'home_template' => $state['prev_template'] ) );
			}
		}
		if ( ! $left ) {
			delete_option( self::STATE );
		} elseif ( $state ) {
			update_option( self::STATE, $state, false );
		}
		Audit::log( 'demo_removed', $state['profile'] ?? '', implode( ', ', $groups ) . ' · ' . wp_json_encode( array_diff_key( $rep, array( 'kept' => 1 ) ) ) );
		return $rep;
	}

	public static function report_text( array $r ) {
		$bits = array();
		foreach ( array( 'posts' => '%d stories', 'media' => '%d images', 'terms' => '%d terms', 'users' => '%d authors', 'ads' => '%d ads', 'subscribers' => '%d subscribers' ) as $k => $f ) {
			if ( $r[ $k ] ) {
				$bits[] = sprintf( $f, $r[ $k ] );
			}
		}
		if ( $r['analytics'] ) {
			$bits[] = 'the demo readership history';
		}
		$msg = $bits ? 'Removed ' . implode( ', ', $bits ) . '.' : 'Nothing needed removing.';
		if ( $r['kept'] ) {
			$msg .= sprintf( ' Kept %d item(s) that were edited or are used by your own content; they are no longer marked as demo.', count( $r['kept'] ) );
		}
		return $msg;
	}

	private static function need() {
		if ( ! current_user_can( 'editorialos_manage_demo' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
	}

	private static function parts_from_post() {
		return isset( $_POST['parts'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['parts'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification -- checked by callers
	}

	/** Without JavaScript the whole import runs in this request. */
	public static function handle_import() {
		check_admin_referer( 'editorialos_demo_import' );
		self::need();
		$profile = isset( $_POST['profile'] ) ? sanitize_key( wp_unslash( $_POST['profile'] ) ) : '';
		$r       = self::import( $profile, self::parts_from_post() );
		Admin\Admin::toast( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? $r->get_error_message() : 'Demo content imported. View the site to see it.' );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-demo' ) );
		exit;
	}

	public static function handle_delete() {
		check_admin_referer( 'editorialos_demo_delete' );
		self::need();
		$groups = isset( $_POST['groups'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['groups'] ) ) : null;
		if ( is_array( $groups ) && ! $groups ) {
			Admin\Admin::toast( 'error', 'Tick what to remove.' );
		} else {
			Admin\Admin::toast( 'success', self::report_text( self::remove( $groups ) ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-demo' ) );
		exit;
	}

	/** Remove everything, then import the same profile with the same parts again. */
	public static function handle_reinstall() {
		check_admin_referer( 'editorialos_demo_reinstall' );
		self::need();
		$state = self::state();
		if ( ! $state ) {
			wp_safe_redirect( admin_url( 'admin.php?page=editorialos-demo' ) );
			exit;
		}
		$profile = $state['profile'];
		$parts   = $state['parts'] ?? array( 'authors', 'workflow', 'ads', 'subscribers', 'analytics' );
		$rep     = self::remove();
		$r       = self::import( $profile, $parts );
		Admin\Admin::toast( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? $r->get_error_message() : 'Demo reinstalled with fresh dates. ' . self::report_text( $rep ) );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-demo' ) );
		exit;
	}

	public static function routes() {
		$can = static fn() => current_user_can( 'editorialos_manage_demo' );
		register_rest_route(
			'editorialos/v1',
			'/demo/begin',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'args'                => array( 'profile' => array( 'type' => 'string', 'required' => true ), 'parts' => array( 'type' => 'array', 'default' => array() ) ),
				'callback'            => static function ( $req ) {
					$steps = self::begin( sanitize_key( $req['profile'] ), array_map( 'sanitize_key', (array) $req['parts'] ) );
					if ( is_wp_error( $steps ) ) {
						return new \WP_Error( 'editorialos_demo', $steps->get_error_message(), array( 'status' => 409 ) );
					}
					return array( 'steps' => array_map( static fn( $s ) => array( 'key' => $s, 'label' => self::STEPS[ $s ][0] ), $steps ) );
				},
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/demo/step',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'args'                => array( 'step' => array( 'type' => 'string', 'required' => true ) ),
				'callback'            => static function ( $req ) {
					$r = self::step( sanitize_key( $req['step'] ) );
					return is_wp_error( $r ) ? new \WP_Error( 'editorialos_demo', $r->get_error_message(), array( 'status' => 409 ) ) : $r;
				},
			)
		);
	}
}
