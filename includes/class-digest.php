<?php
/**
 * Newsletter digests and campaigns: pick stories (by hand or automatically), choose an audience segment
 * (lists, joined after a date, sign-up source), preview, send a test, then send through wp_mail in
 * batches (one batch a minute, resumable) or export the HTML for Mailchimp / Brevo. An optional daily
 * automatic digest is built and sent from the hourly cron.
 *
 * Only confirmed subscribers ("subscribed") ever receive a campaign; every email carries its reader's
 * own unsubscribe link and a List-Unsubscribe header.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Digest {

	const TYPE     = 'editorialos_campaign';
	const STATUSES = array( 'draft' => 'Draft', 'scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent', 'cancelled' => 'Cancelled' );
	const SOURCES  = array( 'top' => 'Most read in the last 24 hours', 'picks' => 'Editor’s picks', 'latest' => 'Latest stories' );

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_group_cap', static fn( $cap, $group ) => 'digest' === $group ? 'editorialos_manage_newsletters' : $cap, 10, 2 );
		add_filter( 'editorialos_admin_pages', static fn( $p ) => $p + array( 'editorialos-digests' => array( 'Digests & campaigns', 'editorialos_manage_newsletters', 'Pages_Digests::render', 'digest', 'revenue', 'email' ) ) );
		add_filter( 'editorialos_save_digest', array( __CLASS__, 'save_form' ) );
		add_filter( 'editorialos_save_digest_auto', array( __CLASS__, 'save_auto' ) );

		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'editorialos_campaign_batch', array( __CLASS__, 'batch' ) );
		add_action( 'editorialos_campaign_start', array( __CLASS__, 'start' ) );
		add_action( 'editorialos_hourly', array( __CLASS__, 'hourly' ) );
		add_action( 'admin_post_editorialos_campaign_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_editorialos_campaign_export', array( __CLASS__, 'handle_export' ) );
	}

	public static function schema( $s ) {
		return $s + array(
			'digest_auto'       => array( 'bool', false, 'digest', 'Send an automatic digest every day' ),
			'digest_time'       => array( 'text', '06:00', 'digest', 'Send it at (site time, HH:MM; it goes out within the hour)' ),
			'digest_lists'      => array( 'text', '', 'digest', 'To these lists (keys, comma-separated; blank = every subscriber)' ),
			'digest_source'     => array( 'select', 'top', 'digest', 'Stories', self::SOURCES ),
			'digest_count'      => array( 'int', 8, 'digest', 'Number of stories' ),
			'digest_subject'    => array( 'text', '{site}: your briefing for {date}', 'digest', 'Subject ({site} and {date} are filled in)' ),
			'digest_intro'      => array( 'textarea', '', 'digest', 'Introduction (optional)' ),
			'digest_batch'      => array( 'int', 40, 'digest', 'Emails sent per minute (keep within your mail server’s limit)' ),
			'digest_from_name'  => array( 'text', '', 'digest', 'Sender name (blank: the publication name)' ),
			'digest_from_email' => array( 'text', '', 'digest', 'Sender address (blank: WordPress default; use an address on your domain)' ),
		);
	}

	public static function register() {
		register_post_type( self::TYPE, array( 'label' => 'Campaigns', 'public' => false, 'show_ui' => false, 'show_in_rest' => false, 'rewrite' => false, 'query_var' => false, 'supports' => array( 'title', 'author' ) ) );
	}

	/* ------------------------------------------------------------------ campaign data */

	public static function get( $id ) {
		$p = get_post( $id );
		if ( ! $p || self::TYPE !== $p->post_type ) {
			return null;
		}
		$m = static fn( $k, $d = '' ) => metadata_exists( 'post', $p->ID, '_editorialos_c_' . $k ) ? get_post_meta( $p->ID, '_editorialos_c_' . $k, true ) : $d;
		$j = static function ( $k ) use ( $m ) {
			$v = json_decode( (string) $m( $k, '[]' ), true );
			return is_array( $v ) ? $v : array();
		};
		return array(
			'id'        => $p->ID,
			'subject'   => $p->post_title,
			'preheader' => (string) $m( 'preheader' ),
			'intro'     => (string) $m( 'intro' ),
			'stories'   => array_values( array_filter( array_map( 'intval', $j( 'stories' ) ) ) ),
			'lists'     => array_values( array_map( 'sanitize_key', $j( 'lists' ) ) ),
			'after'     => (string) $m( 'after' ),
			'source'    => (string) $m( 'source' ),
			'status'    => (string) $m( 'status', 'draft' ),
			'send_at'   => (int) $m( 'send_at', 0 ),
			'sent'      => (int) $m( 'sent', 0 ),
			'failed'    => (int) $m( 'failed', 0 ),
			'total'     => (int) $m( 'total', 0 ),
			'cursor'    => (int) $m( 'cursor', 0 ),
			'maxid'     => (int) $m( 'maxid', 0 ),
			'started'   => (int) $m( 'started', 0 ),
			'done'      => (int) $m( 'done', 0 ),
			'auto'      => (bool) $m( 'auto', '' ),
			'author'    => (int) $p->post_author,
			'modified'  => strtotime( $p->post_modified_gmt . ' UTC' ),
		);
	}

	public static function set( $id, array $data ) {
		foreach ( $data as $k => $v ) {
			if ( 'subject' === $k ) {
				wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => (string) $v ) ) );
				continue;
			}
			update_post_meta( $id, '_editorialos_c_' . $k, is_array( $v ) ? wp_json_encode( array_values( $v ) ) : $v );
		}
	}

	public static function create( array $data ) {
		$id = wp_insert_post( wp_slash( array( 'post_type' => self::TYPE, 'post_status' => 'publish', 'post_title' => (string) ( $data['subject'] ?? 'Untitled campaign' ), 'post_author' => get_current_user_id() ) ), true );
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		unset( $data['subject'] );
		self::set( $id, $data + array( 'status' => 'draft' ) );
		return (int) $id;
	}

	/* ------------------------------------------------------------------ stories */

	/** Story IDs chosen automatically. */
	public static function auto_stories( $source, $count = 8, array $cats = array() ) {
		$count = max( 1, min( 20, (int) $count ) );
		$base  = array( 'post_type' => Content::story_types(), 'post_status' => 'publish', 'posts_per_page' => $count, 'fields' => 'ids', 'no_found_rows' => true, 'meta_query' => array( array( 'key' => '_editorialos_demo', 'compare' => 'NOT EXISTS' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		if ( $cats ) {
			$base['category__in'] = array_map( 'intval', $cats );
		}
		if ( 'top' === $source && Plugin::on( 'analytics' ) && ! $cats ) {
			$ids = array_values( array_filter( Metrics::top( $count * 2, 1 ), static fn( $id ) => ! get_post_meta( $id, '_editorialos_demo', true ) ) );
			if ( count( $ids ) >= 3 ) {
				return array_slice( $ids, 0, $count );
			}
		}
		if ( 'picks' === $source ) {
			$q = $base;
			$q['meta_query'][] = Content::flag_query( 'editors_pick' ); // phpcs:ignore WordPress.DB.SlowDBQuery
			$q['date_query']   = array( array( 'after' => '7 days ago' ) );
			$ids               = get_posts( $q );
			if ( $ids ) {
				return array_map( 'intval', $ids );
			}
		}
		$base['date_query'] = array( array( 'after' => '2 days ago' ) );
		$ids                = get_posts( $base );
		if ( ! $ids ) {
			unset( $base['date_query'] );
			$ids = get_posts( $base );
		}
		return array_map( 'intval', $ids );
	}

	/* ------------------------------------------------------------------ audience */

	/** [WHERE sql, args] for a campaign's audience. Only confirmed subscribers, always. */
	private static function where( array $c ) {
		global $wpdb;
		$w    = array( "status = 'subscribed'" );
		$args = array();
		$lists = array_values( array_intersect( $c['lists'], array_keys( Settings::lists() ) ) );
		if ( $lists ) {
			$w[] = '(' . implode( ' OR ', array_fill( 0, count( $lists ), 'FIND_IN_SET(%s, lists)' ) ) . ')';
			$args = array_merge( $args, $lists );
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $c['after'] ) ) {
			$w[]    = 'created_at >= %s';
			$args[] = $c['after'] . ' 00:00:00';
		}
		if ( '' !== $c['source'] ) {
			$w[]    = 'source = %s';
			$args[] = $c['source'];
		}
		return array( implode( ' AND ', $w ), $args );
	}

	public static function count( array $c ) {
		global $wpdb;
		$t = Install::table( 'subs' );
		list( $w, $args ) = self::where( $c );
		$sql = "SELECT COUNT(*) FROM $t WHERE $w";
		return (int) $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the values array is built to match the placeholders
	}

	/** Sign-up sources seen in the list, for the segment picker. */
	public static function sources() {
		global $wpdb;
		$t = Install::table( 'subs' );
		return $wpdb->get_col( "SELECT DISTINCT source FROM $t WHERE source <> '' ORDER BY source LIMIT 50" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ------------------------------------------------------------------ email */

	private static function site() {
		return Settings::get( 'brand_name' ) ? (string) Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
	}

	/**
	 * The email HTML. Per-reader links are placeholders: {{unsubscribe}} and {{preferences}}.
	 */
	public static function html( array $c ) {
		$accent = (string) Settings::get( 'accent', '#c8102e' );
		$accent = sanitize_hex_color( $accent ) ? $accent : '#c8102e';
		$site   = self::site();
		$logo   = (int) Settings::get( 'brand_logo', 0 );
		$logo   = $logo ? wp_get_attachment_image_url( $logo, 'medium' ) : '';
		$e      = static fn( $s ) => esc_html( (string) $s );
		$utm    = static fn( $url ) => add_query_arg( array( 'utm_source' => 'newsletter', 'utm_medium' => 'email', 'utm_campaign' => 'fn-' . $c['id'] ), $url );
		$font   = "font-family:Georgia,'Times New Roman',serif";
		$sans   = 'font-family:Arial,Helvetica,sans-serif';

		$rows = '';
		foreach ( $c['stories'] as $i => $sid ) {
			$p = get_post( $sid );
			if ( ! $p || 'publish' !== $p->post_status ) {
				continue;
			}
			$url  = esc_url( $utm( get_permalink( $p ) ) );
			$dek  = (string) Content::meta( $p->ID, 'subtitle' );
			$dek  = $dek ? $dek : wp_trim_words( wp_strip_all_tags( has_excerpt( $p ) ? $p->post_excerpt : strip_shortcodes( $p->post_content ) ), 30, '…' );
			$cats = get_the_category( $p->ID );
			$sec  = $cats ? $cats[0]->name : '';
			$img  = get_the_post_thumbnail_url( $p, 0 === $i ? 'fn-wide' : 'fn-square' );
			if ( 0 === $i ) {
				$rows .= '<tr><td style="padding:0 0 24px">'
					. ( $img ? '<a href="' . $url . '"><img src="' . esc_url( $img ) . '" width="560" alt="" style="display:block;width:100%;max-width:560px;height:auto;border:0;border-radius:4px"></a>' : '' )
					. ( $sec ? '<p style="margin:14px 0 4px;' . $sans . ';font-size:12px;font-weight:bold;letter-spacing:.06em;text-transform:uppercase;color:' . esc_attr( $accent ) . '">' . $e( $sec ) . '</p>' : '' )
					. '<h2 style="margin:6px 0 8px;' . $font . ';font-size:26px;line-height:1.2;color:#111418"><a href="' . $url . '" style="color:#111418;text-decoration:none">' . $e( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ) . '</a></h2>'
					. '<p style="margin:0;' . $sans . ';font-size:15px;line-height:1.55;color:#3b4148">' . $e( $dek ) . '</p></td></tr>';
				continue;
			}
			$rows .= '<tr><td style="padding:16px 0;border-top:1px solid #e3e5e9"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
				. ( $img ? '<td width="96" valign="top" style="padding-right:14px"><a href="' . $url . '"><img src="' . esc_url( $img ) . '" width="96" height="96" alt="" style="display:block;border:0;border-radius:4px"></a></td>' : '' )
				. '<td valign="top">' . ( $sec ? '<p style="margin:0 0 4px;' . $sans . ';font-size:11px;font-weight:bold;letter-spacing:.06em;text-transform:uppercase;color:' . esc_attr( $accent ) . '">' . $e( $sec ) . '</p>' : '' )
				. '<h3 style="margin:0 0 6px;' . $font . ';font-size:18px;line-height:1.3"><a href="' . $url . '" style="color:#111418;text-decoration:none">' . $e( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ) . '</a></h3>'
				. '<p style="margin:0;' . $sans . ';font-size:14px;line-height:1.5;color:#5b6169">' . $e( wp_trim_words( $dek, 26, '…' ) ) . '</p></td></tr></table></td></tr>';
		}
		if ( '' === $rows ) {
			$rows = '<tr><td style="' . $sans . ';color:#5b6169">No stories selected.</td></tr>';
		}
		$intro = '' !== trim( $c['intro'] ) ? '<tr><td style="padding:0 0 20px;' . $sans . ';font-size:15px;line-height:1.6;color:#111418">' . wpautop( $e( $c['intro'] ) ) . '</td></tr>' : '';
		$prefs = Account::url() ? ' · <a href="{{preferences}}" style="color:#5b6169">Choose your newsletters</a>' : '';
		$addr  = esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) );

		return '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>' . $e( $c['subject'] ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f4f5f7">'
			. '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . $e( $c['preheader'] ) . '&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;</div>'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7"><tr><td align="center" style="padding:24px 12px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:6px;border-top:4px solid ' . esc_attr( $accent ) . '">'
			. '<tr><td style="padding:24px 20px 8px;text-align:center">' . ( $logo ? '<a href="' . esc_url( $utm( home_url( '/' ) ) ) . '"><img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $site ) . '" height="40" style="height:40px;width:auto;border:0"></a>' : '<a href="' . esc_url( $utm( home_url( '/' ) ) ) . '" style="' . $font . ';font-size:28px;font-weight:bold;color:#111418;text-decoration:none">' . $e( $site ) . '</a>' ) . '<p style="margin:8px 0 0;' . $sans . ';font-size:12px;color:#5b6169">' . $e( wp_date( 'l, j F Y' ) ) . '</p></td></tr>'
			. '<tr><td style="padding:16px 20px 8px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $intro . $rows . '</table></td></tr>'
			. '<tr><td style="padding:8px 20px 24px;text-align:center"><a href="' . esc_url( $utm( home_url( '/' ) ) ) . '" style="display:inline-block;padding:12px 22px;background:' . esc_attr( $accent ) . ';color:#ffffff;' . $sans . ';font-size:14px;font-weight:bold;text-decoration:none;border-radius:4px">More on ' . $e( $site ) . '</a></td></tr>'
			. '</table>'
			. '<p style="max-width:600px;margin:16px auto 0;' . $sans . ';font-size:12px;line-height:1.6;color:#5b6169;text-align:center">You receive this because you subscribed at ' . $addr . '.<br><a href="{{unsubscribe}}" style="color:#5b6169">Unsubscribe</a>' . $prefs . '</p>'
			. '</td></tr></table></body></html>';
	}

	/** HTML for one reader (or a test: links point to the homepage). */
	private static function personal( $html, $token ) {
		$un = $token ? Newsletter::unsubscribe_url( $token ) : home_url( '/' );
		$pr = $token && Account::url() ? Account::url( array( 'editorialos_prefs' => $token ) ) : home_url( '/' );
		return str_replace( array( '{{unsubscribe}}', '{{preferences}}' ), array( esc_url( $un ), esc_url( $pr ) ), $html );
	}

	private static function headers( $token ) {
		$h    = array( 'Content-Type: text/html; charset=UTF-8' );
		$from = sanitize_email( (string) Settings::get( 'digest_from_email', '' ) );
		if ( $from && is_email( $from ) ) {
			$name = (string) Settings::get( 'digest_from_name', '' );
			$name = str_replace( array( '"', "\r", "\n" ), '', $name ? $name : self::site() );
			$h[]  = sprintf( 'From: "%s" <%s>', $name, $from );
		}
		if ( $token ) {
			$h[] = 'List-Unsubscribe: <' . esc_url_raw( Newsletter::unsubscribe_url( $token ) ) . '>';
			$h[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
		}
		return $h;
	}

	/** Plain-text-safe subject. */
	private static function subject( array $c ) {
		return wp_specialchars_decode( str_replace( array( "\r", "\n" ), ' ', $c['subject'] ), ENT_QUOTES );
	}

	public static function send_test( array $c, $email ) {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return false;
		}
		return wp_mail( $email, '[Test] ' . self::subject( $c ), self::personal( self::html( $c ), '' ), self::headers( '' ) );
	}

	/* ------------------------------------------------------------------ sending */

	/** Begin sending now: freeze the audience (subscribers up to the current highest ID) and queue batch 1. */
	public static function start( $id ) {
		$c = self::get( $id );
		if ( ! $c || ! in_array( $c['status'], array( 'draft', 'scheduled' ), true ) ) {
			return false;
		}
		if ( ! $c['stories'] ) {
			self::set( $id, array( 'status' => 'cancelled', 'note' => 'No stories to send.' ) );
			return false;
		}
		global $wpdb;
		$t = Install::table( 'subs' );
		self::set(
			$id,
			array(
				'status'  => 'sending',
				'maxid'   => (int) $wpdb->get_var( "SELECT MAX(id) FROM $t" ), // phpcs:ignore WordPress.DB.PreparedSQL
				'cursor'  => 0,
				'sent'    => 0,
				'failed'  => 0,
				'total'   => self::count( $c ),
				'started' => time(),
			)
		);
		wp_clear_scheduled_hook( 'editorialos_campaign_start', array( (int) $id ) );
		Audit::log( 'campaign_started', 'campaign:' . (int) $id, $c['subject'] );
		wp_schedule_single_event( time() + 5, 'editorialos_campaign_batch', array( (int) $id ) );
		return true;
	}

	/** Send one batch; queue the next one a minute later. */
	public static function batch( $id ) {
		$id   = (int) $id;
		$lock = 'editorialos_camp_lock_' . $id;
		if ( get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );
		$c = self::get( $id );
		if ( ! $c || 'sending' !== $c['status'] ) {
			delete_transient( $lock );
			return;
		}
		global $wpdb;
		$t    = Install::table( 'subs' );
		$size = max( 1, min( 500, (int) Settings::get( 'digest_batch', 40 ) ) );
		list( $w, $args ) = self::where( $c );
		$args = array_merge( $args, array( $c['cursor'], $c['maxid'], $size ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email, token FROM $t WHERE $w AND id > %d AND id <= %d ORDER BY id LIMIT %d", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the values array is built to match the placeholders
		$html = self::html( $c );
		$subj = self::subject( $c );
		$sent = $c['sent'];
		$fail = $c['failed'];
		$cur  = $c['cursor'];
		foreach ( $rows as $r ) {
			$ok = is_email( $r->email ) && wp_mail( $r->email, $subj, self::personal( $html, $r->token ), self::headers( $r->token ) );
			$ok ? ++$sent : ++$fail;
			$cur = (int) $r->id;
			update_post_meta( $id, '_editorialos_c_cursor', $cur ); // resumable if the request dies mid-batch
		}
		self::set( $id, array( 'sent' => $sent, 'failed' => $fail, 'cursor' => $cur ) );
		if ( count( $rows ) < $size ) {
			self::set( $id, array( 'status' => 'sent', 'done' => time() ) );
			Audit::log( 'campaign_sent', 'campaign:' . $id, sprintf( '%d sent, %d failed', $sent, $fail ) );
			if ( get_userdata( $c['author'] ) ) {
				Notify::send( array( $c['author'] ), 'campaign_sent', sprintf( 'Campaign sent: “%s” to %d readers%s', $c['subject'], $sent, $fail ? " ($fail failed)" : '' ), admin_url( 'admin.php?page=editorialos-digests' ), 0 );
			}
		} else {
			wp_schedule_single_event( time() + 60, 'editorialos_campaign_batch', array( $id ) );
		}
		delete_transient( $lock );
	}

	/** Hourly: start due scheduled campaigns, revive stalled sends, and the automatic daily digest. */
	public static function hourly() {
		$q = get_posts( array( 'post_type' => self::TYPE, 'post_status' => 'publish', 'posts_per_page' => 50, 'fields' => 'ids', 'meta_key' => '_editorialos_c_status', 'meta_value' => array( 'scheduled', 'sending' ), 'meta_compare' => 'IN' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $q as $id ) {
			$c = self::get( $id );
			if ( 'scheduled' === $c['status'] && $c['send_at'] && $c['send_at'] <= time() ) {
				self::start( $id );
			} elseif ( 'sending' === $c['status'] && ! wp_next_scheduled( 'editorialos_campaign_batch', array( (int) $id ) ) ) {
				wp_schedule_single_event( time() + 5, 'editorialos_campaign_batch', array( (int) $id ) );
			}
		}
		self::auto_digest();
	}

	public static function auto_digest() {
		if ( ! Settings::get( 'digest_auto', false ) || ! Plugin::on( 'newsletter' ) || Demo::$importing ) {
			return;
		}
		$today = wp_date( 'Y-m-d' );
		if ( get_option( 'editorialos_digest_last' ) === $today ) {
			return;
		}
		$at = preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', (string) Settings::get( 'digest_time', '06:00' ) ) ? (string) Settings::get( 'digest_time', '06:00' ) : '06:00';
		if ( wp_date( 'H:i' ) < $at ) {
			return;
		}
		update_option( 'editorialos_digest_last', $today, false );
		$stories = self::auto_stories( (string) Settings::get( 'digest_source', 'top' ), (int) Settings::get( 'digest_count', 8 ) );
		if ( ! $stories ) {
			return;
		}
		$subject = strtr( (string) Settings::get( 'digest_subject', '{site}: your briefing for {date}' ), array( '{site}' => self::site(), '{date}' => wp_date( 'j F Y' ) ) );
		$lists   = array_values( array_intersect( array_map( 'sanitize_key', array_map( 'trim', explode( ',', (string) Settings::get( 'digest_lists', '' ) ) ) ), array_keys( Settings::lists() ) ) );
		$first   = get_post( $stories[0] );
		$id      = self::create(
			array(
				'subject'   => $subject,
				'preheader' => $first ? html_entity_decode( get_the_title( $first ), ENT_QUOTES ) : '',
				'intro'     => (string) Settings::get( 'digest_intro', '' ),
				'stories'   => $stories,
				'lists'     => $lists,
				'auto'      => '1',
			)
		);
		if ( $id ) {
			self::start( $id );
		}
	}

	/* ------------------------------------------------------------------ admin: forms & actions */

	private static function need() {
		if ( ! current_user_can( 'editorialos_manage_newsletters' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
	}

	/** The campaign editor form (section "digest"). Returns where to go next. */
	public static function save_form( $back ) {
		self::need();
		// phpcs:disable WordPress.Security.NonceVerification -- checked by Admin::save
		$id     = isset( $_POST['campaign'] ) ? absint( $_POST['campaign'] ) : 0;
		$intent = isset( $_POST['intent'] ) ? sanitize_key( wp_unslash( $_POST['intent'] ) ) : 'save';
		$c      = $id ? self::get( $id ) : null;
		if ( $c && ! in_array( $c['status'], array( 'draft', 'scheduled' ), true ) ) {
			Admin\Admin::toast( 'error', 'This campaign has already been sent or is sending, so it can no longer be changed. Duplicate it to send it again.' );
			return admin_url( 'admin.php?page=editorialos-digests' );
		}
		$data = array(
			'subject'   => mb_substr( sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) ), 0, 200 ),
			'preheader' => mb_substr( sanitize_text_field( wp_unslash( $_POST['preheader'] ?? '' ) ), 0, 200 ),
			'intro'     => mb_substr( sanitize_textarea_field( wp_unslash( $_POST['intro'] ?? '' ) ), 0, 3000 ),
			'stories'   => array_slice( array_values( array_unique( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['stories'] ?? '' ) ) ) ) ) ) ), 0, 25 ),
			'lists'     => array_values( array_intersect( array_map( 'sanitize_key', (array) wp_unslash( $_POST['lists'] ?? array() ) ), array_keys( Settings::lists() ) ) ),
			'after'     => preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_POST['after'] ?? '' ) ) ) ? sanitize_text_field( wp_unslash( $_POST['after'] ) ) : '',
			'source'    => mb_substr( sanitize_text_field( wp_unslash( $_POST['source'] ?? '' ) ), 0, 60 ),
		);
		if ( '' === $data['subject'] ) {
			$data['subject'] = self::site() . ': ' . wp_date( 'j F Y' );
		}
		if ( 'autofill' === $intent ) {
			$cats            = array_filter( array_map( 'absint', (array) wp_unslash( $_POST['auto_cats'] ?? array() ) ) );
			$src             = sanitize_key( wp_unslash( $_POST['auto_source'] ?? 'top' ) );
			$data['stories'] = self::auto_stories( isset( self::SOURCES[ $src ] ) ? $src : 'latest', absint( $_POST['auto_count'] ?? 8 ), $cats );
		}
		// phpcs:enable
		if ( $c ) {
			self::set( $id, $data );
		} else {
			$id = self::create( $data );
			if ( ! $id ) {
				Admin\Admin::toast( 'error', 'The campaign could not be saved.' );
				return admin_url( 'admin.php?page=editorialos-digests' );
			}
		}
		$c    = self::get( $id );
		$edit = admin_url( 'admin.php?page=editorialos-digests&edit=' . $id );
		switch ( $intent ) {
			case 'autofill':
				Admin\Admin::toast( $c['stories'] ? 'success' : 'warn', $c['stories'] ? count( $c['stories'] ) . ' stories added.' : 'No published stories matched.' );
				break;
			case 'test':
				$me = wp_get_current_user()->user_email;
				$ok = $c['stories'] && self::send_test( $c, $me );
				Admin\Admin::toast( $ok ? 'success' : 'error', $ok ? 'Test sent to ' . $me . '.' : ( $c['stories'] ? 'The test email could not be sent. Check that this site can send email.' : 'Add at least one story first.' ) );
				break;
			case 'schedule':
				$when = sanitize_text_field( wp_unslash( $_POST['send_at'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
				$ts   = $when ? strtotime( get_gmt_from_date( str_replace( 'T', ' ', $when ) . ':00' ) . ' UTC' ) : 0;
				if ( ! $c['stories'] ) {
					Admin\Admin::toast( 'error', 'Add at least one story first.' );
				} elseif ( ! $ts || $ts < time() + 60 ) {
					Admin\Admin::toast( 'error', 'Choose a time in the future.' );
				} elseif ( ! self::count( $c ) ) {
					Admin\Admin::toast( 'error', 'No confirmed subscriber is in this audience.' );
				} else {
					self::set( $id, array( 'status' => 'scheduled', 'send_at' => $ts ) );
					wp_clear_scheduled_hook( 'editorialos_campaign_start', array( (int) $id ) );
					wp_schedule_single_event( $ts, 'editorialos_campaign_start', array( (int) $id ) );
					Audit::log( 'campaign_scheduled', 'campaign:' . $id, wp_date( 'Y-m-d H:i', $ts ) );
					Admin\Admin::toast( 'success', 'Scheduled for ' . wp_date( 'j M Y, H:i', $ts ) . '.' );
					return admin_url( 'admin.php?page=editorialos-digests' );
				}
				break;
			case 'send':
				if ( ! $c['stories'] ) {
					Admin\Admin::toast( 'error', 'Add at least one story first.' );
				} elseif ( ! self::count( $c ) ) {
					Admin\Admin::toast( 'error', 'No confirmed subscriber is in this audience.' );
				} elseif ( 'scheduled' === $c['status'] ) {
					self::set( $id, array( 'status' => 'draft' ) );
					self::start( $id );
					Admin\Admin::toast( 'success', 'Sending has started. It continues in the background, ' . (int) Settings::get( 'digest_batch', 40 ) . ' emails a minute.' );
					return admin_url( 'admin.php?page=editorialos-digests' );
				} else {
					self::start( $id );
					Admin\Admin::toast( 'success', 'Sending has started. It continues in the background, ' . (int) Settings::get( 'digest_batch', 40 ) . ' emails a minute.' );
					return admin_url( 'admin.php?page=editorialos-digests' );
				}
				break;
			default:
				if ( 'scheduled' === $c['status'] ) {
					Admin\Admin::toast( 'success', 'Saved. It is still scheduled for ' . wp_date( 'j M Y, H:i', $c['send_at'] ) . '.' );
				} else {
					Admin\Admin::toast( 'success', 'Draft saved.' );
				}
		}
		return $edit;
	}

	/** Automatic digest settings card (section "digest_auto"). */
	public static function save_auto( $back ) {
		self::need();
		$in    = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce by Admin::save; Settings::clean per field
		$lists = isset( $_POST['digest_lists'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['digest_lists'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$ok    = array();
		foreach ( self::schema( array() ) as $key => $def ) {
			if ( array_key_exists( $key, $in ) ) {
				$ok[ $key ] = 'bool' === $def[0] && is_array( $in[ $key ] ) ? end( $in[ $key ] ) : $in[ $key ];
			}
		}
		$ok['digest_lists'] = implode( ',', array_intersect( $lists, array_keys( Settings::lists() ) ) );
		if ( isset( $ok['digest_time'] ) && ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', trim( (string) $ok['digest_time'] ) ) ) {
			$ok['digest_time'] = '06:00';
		}
		if ( isset( $ok['digest_from_email'] ) ) {
			$ok['digest_from_email'] = is_email( sanitize_email( (string) $ok['digest_from_email'] ) ) ? sanitize_email( (string) $ok['digest_from_email'] ) : '';
		}
		Settings::update( $ok );
		Audit::log( 'digest_settings_saved', '', implode( ', ', array_keys( $ok ) ) );
		Admin\Admin::toast( 'success', 'Digest settings saved.' );
		return admin_url( 'admin.php?page=editorialos-digests&view=auto' );
	}

	public static function handle_action() {
		check_admin_referer( 'editorialos_campaign' );
		self::need();
		$id = isset( $_POST['campaign'] ) ? absint( $_POST['campaign'] ) : 0;
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$c  = self::get( $id );
		if ( ! $c ) {
			wp_die( esc_html__( 'Campaign not found.', 'sumcoders-newsroom' ), 404 );
		}
		if ( 'cancel' === $do && in_array( $c['status'], array( 'scheduled', 'sending' ), true ) ) {
			self::set( $id, array( 'status' => 'cancelled' ) );
			wp_clear_scheduled_hook( 'editorialos_campaign_start', array( $id ) );
			wp_clear_scheduled_hook( 'editorialos_campaign_batch', array( $id ) );
			Audit::log( 'campaign_cancelled', 'campaign:' . $id, sprintf( '%d already sent', $c['sent'] ) );
			Admin\Admin::toast( 'success', 'Campaign stopped' . ( $c['sent'] ? ' after ' . $c['sent'] . ' emails' : '' ) . '.' );
		} elseif ( 'unschedule' === $do && 'scheduled' === $c['status'] ) {
			self::set( $id, array( 'status' => 'draft', 'send_at' => 0 ) );
			wp_clear_scheduled_hook( 'editorialos_campaign_start', array( $id ) );
			Admin\Admin::toast( 'success', 'Back to draft; it will not be sent.' );
		} elseif ( 'duplicate' === $do ) {
			$new = self::create( array( 'subject' => $c['subject'], 'preheader' => $c['preheader'], 'intro' => $c['intro'], 'stories' => $c['stories'], 'lists' => $c['lists'], 'after' => $c['after'], 'source' => $c['source'] ) );
			if ( $new ) {
				Admin\Admin::toast( 'success', 'Copied to a new draft.' );
				wp_safe_redirect( admin_url( 'admin.php?page=editorialos-digests&edit=' . $new ) );
				exit;
			}
		} elseif ( 'delete' === $do && 'sending' !== $c['status'] ) {
			wp_clear_scheduled_hook( 'editorialos_campaign_start', array( $id ) );
			wp_delete_post( $id, true );
			Audit::log( 'campaign_deleted', 'campaign:' . $id, $c['subject'] );
			Admin\Admin::toast( 'success', 'Campaign deleted.' );
		} else {
			Admin\Admin::toast( 'error', 'That is not possible for this campaign now.' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-digests' ) );
		exit;
	}

	/** Download the email HTML for an email service. ?esp=mailchimp|brevo|plain sets the unsubscribe merge tag. */
	public static function handle_export() {
		check_admin_referer( 'editorialos_campaign_export' );
		self::need();
		$c = self::get( isset( $_GET['campaign'] ) ? absint( $_GET['campaign'] ) : 0 );
		if ( ! $c ) {
			wp_die( esc_html__( 'Campaign not found.', 'sumcoders-newsroom' ), 404 );
		}
		$esp  = isset( $_GET['esp'] ) ? sanitize_key( wp_unslash( $_GET['esp'] ) ) : 'plain';
		$tags = array(
			'mailchimp' => array( '*|UNSUB|*', '*|UPDATE_PROFILE|*' ),
			'brevo'     => array( '{{ unsubscribe }}', '{{ update_profile }}' ),
			'plain'     => array( '{{unsubscribe}}', '{{preferences}}' ),
		);
		$t    = $tags[ $esp ] ?? $tags['plain'];
		$html = str_replace( array( '{{unsubscribe}}', '{{preferences}}' ), $t, self::html( $c ) );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="campaign-' . (int) $c['id'] . '-' . $esp . '.html"' );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- built with escaping in html()
		exit;
	}

	/* ------------------------------------------------------------------ REST: story search for the picker */

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/campaign-stories',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn() => current_user_can( 'editorialos_manage_newsletters' ),
				'callback'            => static function ( $req ) {
					$q   = sanitize_text_field( (string) $req->get_param( 'q' ) );
					$ids = array_filter( array_map( 'absint', explode( ',', (string) $req->get_param( 'ids' ) ) ) );
					$args = array( 'post_type' => Content::story_types(), 'post_status' => 'publish', 'posts_per_page' => $ids ? 25 : 10, 'no_found_rows' => true );
					if ( $ids ) {
						$args['post__in'] = $ids;
						$args['orderby']  = 'post__in';
					} else {
						$args['s'] = $q;
					}
					return array_map(
						static fn( $p ) => array( 'id' => $p->ID, 'title' => html_entity_decode( get_the_title( $p ), ENT_QUOTES ), 'date' => get_the_date( 'j M Y', $p ), 'thumb' => (string) get_the_post_thumbnail_url( $p, 'thumbnail' ) ),
						get_posts( $args )
					);
				},
			)
		);
	}
}
