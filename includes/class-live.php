<?php
/**
 * Breaking ticker and live coverage (timestamped updates on a story).
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Live {

	const PRIORITIES = array(
		'normal' => 'Normal',
		'high'   => 'High',
		'urgent' => 'Urgent (also shows the red flash banner)',
	);

	/** Update kinds: key => [label, icon, counts as a key event]. */
	const KINDS = array(
		'update' => array( 'Update', '', false ),
		'key'    => array( 'Key event', '★', true ),
		'score'  => array( 'Goal / score', '⚽', true ),
		'result' => array( 'Result', '🏁', true ),
		'alert'  => array( 'Alert', '⚠', true ),
		'quote'  => array( 'Quote', '❝', false ),
	);

	/** Story-level scoreboard / tally (post meta). */
	const BOARD_META = '_editorialos_live_board';

	public static function init() {
		self::maybe_table();
		add_filter( 'editorialos_article_schema', array( __CLASS__, 'schema' ), 10, 2 );
		add_action( 'admin_post_editorialos_live_board', array( __CLASS__, 'handle_board' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_editorialos_live_add', array( __CLASS__, 'handle_add' ) );
		add_action( 'admin_post_editorialos_live_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_editorialos_live_pin', array( __CLASS__, 'handle_pin' ) );
		add_action( 'admin_post_editorialos_live_verify', array( __CLASS__, 'handle_verify' ) );
		add_action( 'admin_post_editorialos_flash', array( __CLASS__, 'handle_flash' ) );
		add_action( 'admin_post_editorialos_breaking_set', array( __CLASS__, 'handle_breaking' ) );
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( 'editorialos_breaking' ) ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'archive_query' ) );
		add_filter( 'get_the_archive_title', static fn( $t ) => get_query_var( 'editorialos_breaking' ) ? __( 'Breaking news', 'sumcoders-newsroom' ) : $t );
		add_filter( 'get_the_archive_description', static fn( $d ) => get_query_var( 'editorialos_breaking' ) ? '<p>' . esc_html__( 'Every story we have flagged as breaking, newest first.', 'sumcoders-newsroom' ) . '</p>' : $d );
		add_filter( 'document_title_parts', static function ( $p ) {
			if ( get_query_var( 'editorialos_breaking' ) ) {
				$p['title'] = __( 'Breaking news', 'sumcoders-newsroom' );
			}
			return $p;
		} );
		add_action( 'editorialos_daily', array( __CLASS__, 'expire_breaking' ) );
		add_action( 'save_post', static function () { delete_transient( 'editorialos_breaking_3' ); delete_transient( 'editorialos_breaking_6' ); delete_transient( 'editorialos_breaking_8' ); } );
	}

	/** Stories in the breaking ticker: flagged breaking within the last N hours. */
	public static function breaking( $count = 6 ) {
		$key = 'editorialos_breaking_' . $count;
		$ids = get_transient( $key );
		if ( false === $ids ) {
			$ids   = array();
			$hours = max( 1, (int) Settings::get( 'breaking_hours', 12 ) );
			$posts = get_posts(
				array(
					'post_type'      => Content::story_types(),
					'posts_per_page' => 40,
					'has_password'   => false,
					'meta_query'     => Content::flag_query( 'breaking' ), // phpcs:ignore WordPress.DB.SlowDBQuery
					'no_found_rows'  => true,
				)
			);
			$now  = time();
			$rank = array( 'urgent' => 0, 'high' => 1, 'normal' => 2 );
			$list = array();
			foreach ( $posts as $p ) {
				$at    = (int) get_post_meta( $p->ID, '_editorialos_breaking_at', true );
				$at    = $at ? $at : (int) get_post_time( 'U', true, $p );
				$until = Content::meta( $p->ID, 'breaking_until' );
				$end   = $until ? (int) get_gmt_from_date( $until . ':00', 'U' ) : $at + $hours * HOUR_IN_SECONDS;
				if ( $end >= $now ) {
					$pr     = Content::meta( $p->ID, 'priority' ) ? Content::meta( $p->ID, 'priority' ) : 'normal';
					$list[] = array( $rank[ $pr ] ?? 2, -$at, $p->ID );
				}
			}
			sort( $list );
			$ids = array_map( static fn( $x ) => $x[2], array_slice( $list, 0, $count ) );
			set_transient( $key, $ids, 2 * MINUTE_IN_SECONDS );
		}
		return $ids ? get_posts( array( 'post_type' => Content::story_types(), 'post__in' => $ids, 'orderby' => 'post__in', 'posts_per_page' => count( $ids ), 'no_found_rows' => true ) ) : array();
	}

	/** Breaking stories, newest first, for the breaking archive. */
	public static function archive_query_args( $paged = 1 ) {
		return array(
			'post_type'      => Content::story_types(),
			'posts_per_page' => 20,
			'paged'          => $paged,
			'meta_query'     => array( 'relation' => 'OR', array( 'key' => '_editorialos_breaking_at', 'compare' => 'EXISTS' ), array( 'key' => '_editorialos_breaking', 'value' => '1' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
		);
	}

	/** /breaking/ — the breaking-news archive, rendered by the theme's archive template. */
	public static function rewrite() {
		add_rewrite_rule( '^breaking/?$', 'index.php?editorialos_breaking=1', 'top' );
		add_rewrite_rule( '^breaking/page/([0-9]+)/?$', 'index.php?editorialos_breaking=1&paged=$matches[1]', 'top' );
	}

	public static function archive_query( $q ) {
		if ( is_admin() || ! $q->is_main_query() || ! $q->get( 'editorialos_breaking' ) ) {
			return;
		}
		foreach ( self::archive_query_args( max( 1, (int) $q->get( 'paged' ) ) ) as $k => $v ) {
			$q->set( $k, $v );
		}
		$q->is_home    = false;
		$q->is_archive = true;
	}

	/** Flash banner text/url when it is set and has not expired. */
	public static function flash() {
		$text  = trim( (string) Settings::get( 'flash_text', '' ) );
		$until = (int) Settings::get( 'flash_until', 0 );
		if ( '' === $text || ( $until && $until < time() ) ) {
			foreach ( self::breaking( 3 ) as $p ) {
				if ( 'urgent' === Content::meta( $p->ID, 'priority' ) ) {
					return array( 'text' => html_entity_decode( get_the_title( $p ), ENT_QUOTES ), 'url' => get_permalink( $p ) );
				}
			}
			return null;
		}
		return array( 'text' => $text, 'url' => (string) Settings::get( 'flash_url', '' ) );
	}

	/** Live stories that are still running. */
	public static function running( $count = 3 ) {
		return get_posts(
			array(
				'post_type'      => Content::story_types(),
				'posts_per_page' => $count,
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'AND',
					array( 'key' => '_editorialos_live', 'value' => '1' ),
					array(
						'relation' => 'OR',
						array( 'key' => '_editorialos_live_closed', 'compare' => 'NOT EXISTS' ),
						array( 'key' => '_editorialos_live_closed', 'value' => '1', 'compare' => '!=' ),
					),
				),
			)
		);
	}

	/** Adds kind / media_id / video_url to the updates table (dbDelta keeps the rest as it is). */
	private static function maybe_table() {
		if ( (int) get_option( 'editorialos_db_live', 0 ) >= 1 ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = Install::table( 'live' );
		$c = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  headline varchar(255) NOT NULL DEFAULT '',
  body longtext NOT NULL,
  pinned tinyint(1) NOT NULL DEFAULT 0,
  verified tinyint(1) NOT NULL DEFAULT 0,
  kind varchar(20) NOT NULL DEFAULT 'update',
  media_id bigint(20) unsigned NOT NULL DEFAULT 0,
  video_url varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY post (post_id,created_at)
) $c;"
		);
		update_option( 'editorialos_db_live', 1, true );
	}

	public static function updates( $post_id, $since_id = 0, $limit = 100 ) {
		global $wpdb;
		$t = Install::table( 'live' );
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM $t WHERE post_id = %d AND id > %d ORDER BY pinned DESC, id DESC LIMIT %d", $post_id, $since_id, $limit ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		);
	}

	/** Key events (kinds flagged as key), newest first. */
	public static function key_events( $post_id, $limit = 12 ) {
		global $wpdb;
		$t    = Install::table( 'live' );
		$keys = array_keys( array_filter( self::KINDS, static fn( $k ) => $k[2] ) );
		$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM $t WHERE post_id = %d AND kind IN ($in) ORDER BY id DESC LIMIT %d", array_merge( array( $post_id ), $keys, array( $limit ) ) ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix, $in is a list of %s placeholders
		);
	}

	public static function count( $post_id ) {
		global $wpdb;
		$t = Install::table( 'live' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
	}

	/**
	 * @param array $extra kind (see KINDS), media_id (image attachment), video_url
	 */
	public static function add( $post_id, $headline, $body, $pinned = false, $verified = false, array $extra = array() ) {
		global $wpdb;
		$kind  = sanitize_key( $extra['kind'] ?? 'update' );
		$media = absint( $extra['media_id'] ?? 0 );
		$wpdb->insert(
			Install::table( 'live' ),
			array(
				'post_id'    => (int) $post_id,
				'author_id'  => get_current_user_id(),
				'headline'   => mb_substr( sanitize_text_field( $headline ), 0, 255 ),
				'body'       => wp_kses_post( $body ),
				'pinned'     => $pinned ? 1 : 0,
				'verified'   => $verified ? 1 : 0,
				'kind'       => isset( self::KINDS[ $kind ] ) ? $kind : 'update',
				'media_id'   => $media && wp_attachment_is_image( $media ) ? $media : 0,
				'video_url'  => mb_substr( esc_url_raw( (string) ( $extra['video_url'] ?? '' ) ), 0, 500 ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		update_post_meta( $post_id, '_editorialos_live_updated', time() );
		clean_post_cache( $post_id );
		return $id;
	}

	/**
	 * One update for readers and the REST endpoint. 'html' carries the kind label and the picture / video
	 * too, so the theme's poller (which renders u.html) shows them without knowing about them.
	 */
	public static function format( $row ) {
		$u     = get_userdata( (int) $row->author_id );
		$kind  = isset( $row->kind, self::KINDS[ $row->kind ] ) ? $row->kind : 'update';
		$media = self::media_html( $row );
		$label = 'update' === $kind ? '' : '<p class="fn-live__kind fn-live__kind--' . esc_attr( $kind ) . '">' . ( self::KINDS[ $kind ][1] ? '<span aria-hidden="true">' . esc_html( self::KINDS[ $kind ][1] ) . '</span> ' : '' ) . esc_html( self::kind_label( $kind ) ) . '</p>';
		$text  = wpautop( wp_kses_post( $row->body ) );
		$body  = 'quote' === $kind ? '<blockquote class="fn-live__quote">' . $text . '</blockquote>' : $text;
		return array(
			'id'       => (int) $row->id,
			'headline' => $row->headline,
			'html'     => $label . $body . $media,
			'text'     => $row->body,
			'kind'     => $kind,
			'pinned'   => (bool) $row->pinned,
			'verified' => ! empty( $row->verified ),
			'time'     => mysql2date( 'c', $row->created_at . ' UTC', false ),
			'author'   => $u ? $u->display_name : '',
		);
	}

	public static function kind_label( $kind ) {
		$labels = array(
			'update' => __( 'Update', 'sumcoders-newsroom' ),
			'key'    => __( 'Key event', 'sumcoders-newsroom' ),
			'score'  => __( 'Goal / score', 'sumcoders-newsroom' ),
			'result' => __( 'Result', 'sumcoders-newsroom' ),
			'alert'  => __( 'Alert', 'sumcoders-newsroom' ),
			'quote'  => __( 'Quote', 'sumcoders-newsroom' ),
		);
		return $labels[ $kind ] ?? $labels['update'];
	}

	/** Picture or video of an update. Video embeds are cached for a day (oEmbed is a remote call). */
	private static function media_html( $row ) {
		$out = '';
		if ( ! empty( $row->media_id ) && wp_attachment_is_image( (int) $row->media_id ) ) {
			$cap  = wp_get_attachment_caption( (int) $row->media_id );
			$out .= '<figure class="fn-live__media">' . wp_get_attachment_image( (int) $row->media_id, 'fn-wide', false, array( 'loading' => 'lazy', 'sizes' => '(max-width: 760px) 100vw, 720px' ) ) . ( $cap ? '<figcaption>' . esc_html( $cap ) . '</figcaption>' : '' ) . '</figure>';
		}
		if ( ! empty( $row->video_url ) ) {
			$key   = 'editorialos_oe_' . md5( $row->video_url );
			$embed = get_transient( $key );
			if ( false === $embed ) {
				$embed = (string) wp_oembed_get( $row->video_url, array( 'width' => 720 ) );
				set_transient( $key, $embed, $embed ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
			}
			$out .= $embed ? '<figure class="fn-live__media fn-embed">' . $embed . '</figure>' : '<p><a href="' . esc_url( $row->video_url ) . '" rel="noopener" target="_blank">' . esc_html__( 'Watch the video', 'sumcoders-newsroom' ) . '</a></p>';
		}
		return $out;
	}

	/* ------------------------------------------------------------------ Scoreboard / tally */

	/** @return array{mode:string,score:array,tally:array,updated:int} */
	public static function board( $post_id ) {
		$b = get_post_meta( $post_id, self::BOARD_META, true );
		$b = is_array( $b ) ? $b : array();
		return array(
			'mode'    => in_array( $b['mode'] ?? '', array( 'score', 'tally' ), true ) ? $b['mode'] : 'none',
			'score'   => wp_parse_args( (array) ( $b['score'] ?? array() ), array( 'home' => '', 'away' => '', 'home_score' => '', 'away_score' => '', 'status' => '' ) ),
			'tally'   => wp_parse_args( (array) ( $b['tally'] ?? array() ), array( 'title' => '', 'unit' => '', 'reporting' => '', 'total' => '', 'rows' => array() ) ),
			'updated' => (int) ( $b['updated'] ?? 0 ),
		);
	}

	public static function board_html( $post_id ) {
		$b = self::board( $post_id );
		if ( 'score' === $b['mode'] ) {
			$s = $b['score'];
			if ( '' === $s['home'] && '' === $s['away'] ) {
				return '';
			}
			return '<div class="fn-live-board fn-live-board--score" role="group" aria-label="' . esc_attr__( 'Score', 'sumcoders-newsroom' ) . '">'
				. '<span class="fn-live-board__team">' . esc_html( $s['home'] ) . '</span>'
				. '<span class="fn-live-board__score"><b>' . esc_html( $s['home_score'] ) . '</b><i>–</i><b>' . esc_html( $s['away_score'] ) . '</b></span>'
				. '<span class="fn-live-board__team">' . esc_html( $s['away'] ) . '</span>'
				. ( '' !== $s['status'] ? '<span class="fn-live-board__status">' . esc_html( $s['status'] ) . '</span>' : '' )
				. '</div>';
		}
		if ( 'tally' === $b['mode'] ) {
			$t    = $b['tally'];
			$rows = array_values( array_filter( (array) $t['rows'], static fn( $r ) => is_array( $r ) && '' !== ( $r['name'] ?? '' ) ) );
			if ( ! $rows ) {
				return '';
			}
			usort( $rows, static fn( $a, $c ) => (int) $c['votes'] <=> (int) $a['votes'] );
			$sum = max( 1, array_sum( array_map( static fn( $r ) => (int) $r['votes'], $rows ) ) );
			$out = '<div class="fn-live-board fn-live-board--tally">';
			if ( $t['title'] ) {
				$out .= '<p class="fn-live-board__title">' . esc_html( $t['title'] ) . '</p>';
			}
			$out .= '<ul class="fn-live-board__bars">';
			foreach ( $rows as $r ) {
				$pct  = round( 100 * (int) $r['votes'] / $sum, 1 );
				$col  = sanitize_hex_color( (string) ( $r['color'] ?? '' ) );
				$out .= '<li><span class="fn-live-board__name">' . esc_html( $r['name'] ) . '</span><span class="fn-live-board__bar"><i style="width:' . esc_attr( (string) $pct ) . '%' . ( $col ? ';background:' . esc_attr( $col ) : '' ) . '"></i></span><span class="fn-live-board__votes">' . esc_html( number_format_i18n( (int) $r['votes'] ) ) . ' <small>' . esc_html( number_format_i18n( $pct, 1 ) ) . '%</small></span></li>';
			}
			$out .= '</ul>';
			if ( '' !== (string) $t['reporting'] ) {
				/* translators: 1: units reporting, 2: total units, 3: unit name e.g. states */
				$out .= '<p class="fn-live-board__rep">' . esc_html( sprintf( __( '%1$s of %2$s %3$s reporting', 'sumcoders-newsroom' ), $t['reporting'], '' !== (string) $t['total'] ? $t['total'] : '?', $t['unit'] ? $t['unit'] : __( 'units', 'sumcoders-newsroom' ) ) ) . '</p>';
			}
			if ( $b['updated'] ) {
				/* translators: %s: time */
				$out .= '<p class="fn-live-board__upd">' . esc_html( sprintf( __( 'Updated %s', 'sumcoders-newsroom' ), wp_date( 'H:i', $b['updated'] ) ) ) . '</p>';
			}
			return $out . '</div>';
		}
		return '';
	}

	/** Key events list (links to the updates). */
	public static function keys_html( $post_id ) {
		$rows = self::key_events( $post_id );
		if ( ! $rows ) {
			return '';
		}
		$out = '<nav class="fn-live__keys" aria-label="' . esc_attr__( 'Key events', 'sumcoders-newsroom' ) . '"><h3>' . esc_html__( 'Key events', 'sumcoders-newsroom' ) . '</h3><ol>';
		foreach ( $rows as $r ) {
			$kind = isset( self::KINDS[ $r->kind ] ) ? $r->kind : 'key';
			$text = $r->headline ? $r->headline : wp_html_excerpt( wp_strip_all_tags( $r->body ), 90, '…' );
			$out .= '<li class="fn-live__key fn-live__key--' . esc_attr( $kind ) . '"><a href="#fn-update-' . (int) $r->id . '"><time datetime="' . esc_attr( mysql2date( 'c', $r->created_at . ' UTC', false ) ) . '">' . esc_html( wp_date( 'H:i', strtotime( $r->created_at . ' UTC' ) ) ) . '</time> <span aria-hidden="true">' . esc_html( self::KINDS[ $kind ][1] ) . '</span> ' . esc_html( $text ) . '</a></li>';
		}
		return $out . '</ol></nav>';
	}

	/** Save the scoreboard / tally from the Live Coverage desk. */
	public static function handle_board() {
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'editorialos_live_board_' . $post_id );
		if ( ! current_user_can( 'editorialos_run_live' ) || ! current_user_can( 'edit_post', $post_id ) || ! Content::meta( $post_id, 'live' ) ) {
			wp_die( esc_html__( 'You cannot change this live story.', 'sumcoders-newsroom' ), 403 );
		}
		$in   = isset( $_POST['board'] ) && is_array( $_POST['board'] ) ? wp_unslash( $_POST['board'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field sanitised below
		$mode = sanitize_key( $in['mode'] ?? 'none' );
		$txt  = static fn( $v, $max = 60 ) => mb_substr( sanitize_text_field( (string) $v ), 0, $max );
		$rows = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $in['rows'] ?? '' ) ) as $line ) {
			$bits = array_map( 'trim', explode( '|', $line ) );
			if ( '' === ( $bits[0] ?? '' ) ) {
				continue;
			}
			$color  = sanitize_hex_color( $bits[1] ?? '' );
			$rows[] = array(
				'name'  => $txt( $bits[0] ),
				'color' => $color ? $color : '',
				'votes' => absint( preg_replace( '/[^0-9]/', '', (string) ( $bits[2] ?? ( $color ? '0' : ( $bits[1] ?? '0' ) ) ) ) ),
			);
			if ( count( $rows ) >= 30 ) {
				break;
			}
		}
		$board = array(
			'mode'    => in_array( $mode, array( 'score', 'tally' ), true ) ? $mode : 'none',
			'score'   => array(
				'home'       => $txt( $in['home'] ?? '' ),
				'away'       => $txt( $in['away'] ?? '' ),
				'home_score' => $txt( $in['home_score'] ?? '', 8 ),
				'away_score' => $txt( $in['away_score'] ?? '', 8 ),
				'status'     => $txt( $in['status'] ?? '', 30 ),
			),
			'tally'   => array(
				'title'     => $txt( $in['title'] ?? '', 120 ),
				'unit'      => $txt( $in['unit'] ?? '', 30 ),
				'reporting' => $txt( $in['reporting'] ?? '', 10 ),
				'total'     => $txt( $in['total'] ?? '', 10 ),
				'rows'      => $rows,
			),
			'updated' => time(),
		);
		update_post_meta( $post_id, self::BOARD_META, $board );
		update_post_meta( $post_id, '_editorialos_live_updated', time() );
		Workflow::log( $post_id, 'live_board', 'none' === $board['mode'] ? 'off' : $board['mode'] );
		Admin\Admin::toast( 'success', 'none' === $board['mode'] ? 'Scoreboard hidden.' : 'Scoreboard updated — readers see it within a minute.' );
		wp_safe_redirect( add_query_arg( array( 'page' => 'editorialos-live', 'post' => $post_id ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ Readers */

	public static function assets() {
		if ( ! is_singular() || ! Content::meta( get_queried_object_id(), 'live' ) ) {
			return;
		}
		wp_enqueue_style( 'editorialos-live', EDITORIALOS_NEWSROOM_URL . 'assets/front/live.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		if ( ! Content::meta( get_queried_object_id(), 'live_closed' ) ) {
			wp_enqueue_script( 'editorialos-live', EDITORIALOS_NEWSROOM_URL . 'assets/front/live.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
			wp_localize_script( 'editorialos-live', 'EditorialOSLive', array( 'url' => esc_url_raw( rest_url( 'editorialos/v1/live/' . get_queried_object_id() ) ) ) );
		}
	}

	/** liveBlogUpdate entries for the LiveBlogPosting schema (filter added by the SEO module). */
	public static function schema( $ld, $post ) {
		if ( ! is_array( $ld ) || ! $post || 'LiveBlogPosting' !== ( $ld['@type'] ?? '' ) ) {
			return $ld;
		}
		$url = get_permalink( $post );
		$out = array();
		foreach ( self::updates( $post->ID, 0, 20 ) as $r ) {
			$u     = get_userdata( (int) $r->author_id );
			$out[] = array_filter(
				array(
					'@type'         => 'BlogPosting',
					'headline'      => $r->headline ? $r->headline : wp_html_excerpt( wp_strip_all_tags( $r->body ), 110, '…' ),
					'articleBody'   => wp_html_excerpt( wp_strip_all_tags( $r->body ), 500, '…' ),
					'datePublished' => mysql2date( 'c', $r->created_at . ' UTC', false ),
					'url'           => $url . '#fn-update-' . (int) $r->id,
					'author'        => $u ? array( '@type' => 'Person', 'name' => $u->display_name ) : null,
					'image'         => ! empty( $r->media_id ) ? wp_get_attachment_image_url( (int) $r->media_id, 'large' ) : null,
				)
			);
		}
		if ( $out ) {
			$ld['liveBlogUpdate'] = $out;
		}
		if ( Content::meta( $post->ID, 'live_closed' ) ) {
			$ld['coverageEndTime'] = gmdate( 'c', (int) get_post_meta( $post->ID, '_editorialos_live_updated', true ) ?: Content::modified_ts( $post ) );
		}
		return $ld;
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/live/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array(
					'since' => array( 'type' => 'integer', 'default' => 0 ),
					'board' => array( 'type' => 'boolean', 'default' => false ), // only the scoreboard and key events
				),
				'callback'            => static function ( $req ) {
					$id = (int) $req['id'];
					$p  = get_post( $id );
					if ( ! $p || 'publish' !== $p->post_status || ! Content::meta( $id, 'live' ) || post_password_required( $p ) ) {
						return new \WP_Error( 'editorialos_not_live', 'Not a live story.', array( 'status' => 404 ) );
					}
					// Premium live story: updates only for readers with access, or who spent a free read on it (meter cookie).
					$locked = Plugin::on( 'paywall' ) && Content::meta( $id, 'premium' ) && ! Paywall::has_access() && ! in_array( $id, Paywall::reads(), true );
					$rows   = $req['board'] || $locked ? array() : self::updates( $id, max( 0, (int) $req['since'] ), 50 );
					return array(
						'closed'  => Content::meta( $id, 'live_closed' ),
						'updates' => array_map( array( __CLASS__, 'format' ), $rows ),
						'board'   => self::board_html( $id ),
						'keys'    => self::keys_html( $id ),
					);
				},
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/breaking',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function () {
					return array(
						'flash' => self::flash(),
						'items' => array_map(
							static fn( $p ) => array( 'id' => $p->ID, 'title' => get_the_title( $p ), 'url' => get_permalink( $p ), 'time' => get_post_time( 'c', true, $p ) ),
							self::breaking( 8 )
						),
					);
				},
			)
		);
	}

	private static function back( $post_id, $msg ) {
		$m = array( 'added' => array( 'success', 'Update posted.' ), 'deleted' => array( 'success', 'Update deleted.' ), 'pinned' => array( 'success', 'Pin changed.' ), 'verified' => array( 'success', 'Verification changed.' ), 'empty' => array( 'error', 'Write a headline or some text, or add a picture or video, first.' ) );
		Admin\Admin::toast( $m[ $msg ][0] ?? 'success', $m[ $msg ][1] ?? 'Done.' );
		wp_safe_redirect( add_query_arg( array( 'page' => 'editorialos-live', 'post' => (int) $post_id ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_add() {
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'editorialos_live_' . $post_id );
		if ( ! current_user_can( 'editorialos_run_live' ) || ! current_user_can( 'edit_post', $post_id ) || ! Content::meta( $post_id, 'live' ) ) {
			wp_die( esc_html__( 'You cannot post to this live story.', 'sumcoders-newsroom' ), 403 );
		}
		$head = isset( $_POST['headline'] ) ? sanitize_text_field( wp_unslash( $_POST['headline'] ) ) : '';
		$body = isset( $_POST['body'] ) ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '';
		if ( '' === trim( wp_strip_all_tags( $body ) ) && '' === $head && empty( $_POST['media_id'] ) && empty( $_POST['video_url'] ) ) {
			self::back( $post_id, 'empty' );
		}
		$extra = array(
			'kind'      => isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : 'update',
			'media_id'  => isset( $_POST['media_id'] ) && current_user_can( 'upload_files' ) ? absint( $_POST['media_id'] ) : 0,
			'video_url' => isset( $_POST['video_url'] ) ? esc_url_raw( wp_unslash( $_POST['video_url'] ) ) : '',
		);
		self::add( $post_id, $head, $body, ! empty( $_POST['pinned'] ), ! empty( $_POST['verified'] ) && current_user_can( 'editorialos_review' ), $extra );
		do_action( 'editorialos_live_added', $post_id );
		Workflow::log( $post_id, 'live_update', $head );
		self::back( $post_id, 'added' );
	}

	public static function handle_delete() {
		global $wpdb;
		$id      = isset( $_POST['update_id'] ) ? absint( $_POST['update_id'] ) : 0;
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'editorialos_live_row_' . $id );
		if ( ! current_user_can( 'editorialos_run_live' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$wpdb->delete( Install::table( 'live' ), array( 'id' => $id, 'post_id' => $post_id ), array( '%d', '%d' ) );
		self::back( $post_id, 'deleted' );
	}

	public static function handle_pin() {
		global $wpdb;
		$id      = isset( $_POST['update_id'] ) ? absint( $_POST['update_id'] ) : 0;
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'editorialos_live_row_' . $id );
		if ( ! current_user_can( 'editorialos_run_live' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$t = Install::table( 'live' );
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET pinned = 1 - pinned WHERE id = %d AND post_id = %d", $id, $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		self::back( $post_id, 'pinned' );
	}

	public static function handle_verify() {
		global $wpdb;
		$id      = isset( $_POST['update_id'] ) ? absint( $_POST['update_id'] ) : 0;
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'editorialos_live_row_' . $id );
		if ( ! current_user_can( 'editorialos_review' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Only reviewers can verify updates.', 'sumcoders-newsroom' ), 403 );
		}
		$t = Install::table( 'live' );
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET verified = 1 - verified WHERE id = %d AND post_id = %d", $id, $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		self::back( $post_id, 'verified' );
	}

	public static function handle_flash() {
		check_admin_referer( 'editorialos_flash' );
		if ( ! current_user_can( 'editorialos_publish_breaking' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$hours = isset( $_POST['flash_hours'] ) ? absint( $_POST['flash_hours'] ) : 0;
		$text  = isset( $_POST['flash_text'] ) ? sanitize_text_field( wp_unslash( $_POST['flash_text'] ) ) : '';
		$url   = isset( $_POST['flash_url'] ) ? esc_url_raw( wp_unslash( $_POST['flash_url'] ) ) : '';
		if ( ! empty( $_POST['clear'] ) ) {
			$text = '';
		}
		Audit::log( $text ? 'flash_on' : 'flash_off', 'flash banner', $text );
		Settings::update(
			array(
				'flash_text'  => $text,
				'flash_url'   => $url,
				'flash_until' => $hours ? time() + $hours * HOUR_IN_SECONDS : 0,
			)
		);
		Admin\Admin::toast( 'success', $text ? 'Flash banner is live.' : 'Flash banner removed.' );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-breaking' ) );
		exit;
	}

	/** Mark a published story as breaking (with priority and how long), or take it out of the ticker. */
	public static function handle_breaking() {
		check_admin_referer( 'editorialos_breaking_set' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$back    = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-breaking' );
		if ( ! current_user_can( 'editorialos_publish_breaking' ) || ! $post_id || ! current_user_can( 'edit_post', $post_id ) || ! in_array( get_post_type( $post_id ), Content::story_types(), true ) ) {
			Admin\Admin::toast( 'error', 'Choose a story you can edit.' );
			wp_safe_redirect( $back );
			exit;
		}
		if ( ! empty( $_POST['off'] ) ) {
			Content::set_meta( $post_id, 'breaking', false );
			Content::set_meta( $post_id, 'breaking_until', '' );
			Audit::log( 'breaking_off', 'post ' . $post_id, get_the_title( $post_id ) );
			Workflow::log( $post_id, 'breaking_off' );
			Admin\Admin::toast( 'success', 'Taken out of the breaking ticker.' );
		} else {
			$pr    = isset( $_POST['priority'] ) ? sanitize_key( wp_unslash( $_POST['priority'] ) ) : 'normal';
			$pr    = isset( self::PRIORITIES[ $pr ] ) ? $pr : 'normal';
			$hours = isset( $_POST['hours'] ) ? absint( $_POST['hours'] ) : 0;
			Content::set_meta( $post_id, 'breaking', true );
			Content::set_meta( $post_id, 'priority', $pr );
			Content::set_meta( $post_id, 'breaking_until', $hours ? wp_date( 'Y-m-d H:i', time() + $hours * HOUR_IN_SECONDS ) : '' );
			update_post_meta( $post_id, '_editorialos_breaking_at', time() );
			Audit::log( 'breaking_on', 'post ' . $post_id, $pr . ' · ' . get_the_title( $post_id ) );
			Workflow::log( $post_id, 'marked_breaking', self::PRIORITIES[ $pr ] );
			Admin\Admin::toast( 'success', 'publish' === get_post_status( $post_id ) ? 'The story is in the breaking ticker.' : 'Flagged as breaking — it enters the ticker when it is published.' );
		}
		foreach ( array( 3, 6, 8 ) as $n ) {
			delete_transient( 'editorialos_breaking_' . $n );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/** Old breaking flags drop out of the ticker on their own; this just tidies the meta after a week. */
	public static function expire_breaking() {
		$old = get_posts(
			array(
				'post_type'      => Content::story_types(),
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'meta_query'     => array( array( 'key' => '_editorialos_breaking', 'value' => '1' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
				'date_query'     => array( array( 'before' => '7 days ago' ) ),
			)
		);
		foreach ( $old as $id ) {
			$at = (int) get_post_meta( $id, '_editorialos_breaking_at', true );
			if ( ! $at || $at < time() - WEEK_IN_SECONDS ) {
				delete_post_meta( $id, '_editorialos_breaking' );
			}
		}
	}
}
