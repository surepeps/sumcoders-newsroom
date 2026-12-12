<?php
/**
 * Newsletter subscribers: double opt-in, unsubscribe links, CSV export. Sending campaigns is left to
 * the newsroom's mail tool (export the list); this keeps the list honest and portable.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Newsletter {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'links' ) );
		add_action( 'admin_post_editorialos_subs_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_editorialos_subs_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_nopriv_editorialos_subscribe', array( __CLASS__, 'handle_form' ) );
		add_action( 'admin_post_editorialos_subscribe', array( __CLASS__, 'handle_form' ) );
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/subscribe',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'args'                => self::rest_args(),
				'callback'            => static function ( $req ) {
					if ( '' !== (string) $req->get_param( 'website' ) ) { // honeypot
						return array( 'ok' => true, 'message' => 'Thanks!' );
					}
					$r = self::subscribe( (string) $req->get_param( 'email' ), (string) $req->get_param( 'name' ), (array) $req->get_param( 'lists' ), sanitize_key( (string) $req->get_param( 'source' ) ) );
					return is_wp_error( $r ) ? $r : array( 'ok' => true, 'message' => $r );
				},
			)
		);
	}

	/** Shape of the public sign-up request. */
	public static function rest_args() {
		return array(
			'email'   => array( 'type' => 'string', 'default' => '', 'maxLength' => 254 ),
			'name'    => array( 'type' => 'string', 'default' => '', 'maxLength' => 200 ),
			'website' => array( 'type' => 'string', 'default' => '', 'maxLength' => 500 ),
			'source'  => array( 'type' => 'string', 'default' => '', 'maxLength' => 60 ),
			'lists'   => array( 'type' => 'array', 'default' => array(), 'maxItems' => 20, 'items' => array( 'type' => 'string', 'maxLength' => 60 ) ),
		);
	}

	/** No-JS form fallback. Pages are served from cache, so there is no nonce: honeypot + per-IP rate limit instead. */
	public static function handle_form() {
		$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		if ( ! empty( $_POST['website'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- public form, honeypot
			wp_safe_redirect( $back );
			exit;
		}
		$email = isset( $_POST['email'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['email'] ) ), 0, 254 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$lists = isset( $_POST['lists'] ) ? array_slice( array_map( 'sanitize_key', array_filter( (array) wp_unslash( $_POST['lists'] ), 'is_string' ) ), 0, 20 ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- sanitize_key on each
		$r     = self::subscribe( $email, '', $lists, 'form' );
		wp_safe_redirect( add_query_arg( 'editorialos_nl', is_wp_error( $r ) ? 'error' : 'ok', $back ) . '#fn-newsletter' );
		exit;
	}

	/** @return string|\WP_Error message */
	public static function subscribe( $email, $name = '', array $lists = array(), $source = '' ) {
		global $wpdb;
		$email = strtolower( trim( sanitize_email( $email ) ) );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'editorialos_email', 'Please enter a valid email address.', array( 'status' => 400 ) );
		}
		// 8 attempts per IP per hour
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'editorialos_nl_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= 8 ) {
			return new \WP_Error( 'editorialos_rate', 'Too many attempts. Please try again later.', array( 'status' => 429 ) );
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );

		$known = array_keys( Settings::lists() );
		$lists = array_values( array_intersect( array_map( 'sanitize_key', $lists ), $known ) );
		$lists = $lists ? $lists : array( $known[0] );
		$t     = Install::table( 'subs' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, lists, token FROM $t WHERE email = %s", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		$optin = (bool) Settings::get( 'nl_double_optin', true );

		// Same answer whether or not the address is known, so the form does not reveal who subscribes.
		$done = $optin ? 'Almost done — check your inbox and click the link to confirm.' : 'Thank you — you are subscribed.';
		if ( $row && 'subscribed' === $row->status ) {
			$new = array_values( array_diff( $lists, explode( ',', $row->lists ) ) );
			if ( $new && self::may_mail( $email ) ) {
				$key = wp_generate_password( 40, false );
				set_transient( 'editorialos_nl_add_' . $key, array( 'id' => (int) $row->id, 'lists' => $new ), 2 * DAY_IN_SECONDS );
				$site = Guard::header_safe( Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' ) );
				wp_mail(
					$email,
					sprintf( 'Confirm your new lists at %s', $site ),
					sprintf( "Hello,\n\nSomeone asked to add %s to your subscription at %s. To accept, open this link:\n\n%s\n\nIf it was not you, ignore this email and nothing will change.\n", implode( ', ', array_intersect_key( Settings::lists(), array_flip( $new ) ) ), $site, add_query_arg( 'editorialos_addlists', $key, home_url( '/' ) ) )
				);
			}
			return $done;
		}
		$token = $row && $row->token ? $row->token : wp_generate_password( 40, false );
		$data  = array(
			'email'      => $email,
			'name'       => mb_substr( sanitize_text_field( $name ), 0, 120 ),
			'status'     => $optin ? 'pending' : 'subscribed',
			'lists'      => implode( ',', $lists ),
			'source'     => mb_substr( $source, 0, 60 ),
			'token'      => $token,
			'created_at' => current_time( 'mysql', true ),
		);
		if ( ! $optin ) {
			$data['confirmed_at'] = current_time( 'mysql', true );
		}
		if ( $row ) {
			unset( $data['created_at'] );
			$wpdb->update( $t, $data, array( 'id' => $row->id ) );
			$sid = (int) $row->id;
		} else {
			$wpdb->insert( $t, $data );
			$sid = (int) $wpdb->insert_id;
		}
		if ( ! $optin ) {
			do_action( 'editorialos_subscriber_changed', $sid );
			return $done;
		}
		if ( ! self::may_mail( $email ) ) {
			return $done;
		}
		$site = Guard::header_safe( Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' ) );
		$link = add_query_arg( 'editorialos_confirm', rawurlencode( $token ), home_url( '/' ) );
		wp_mail(
			$email,
			sprintf( 'Confirm your subscription to %s', $site ),
			sprintf( "Hello,\n\nPlease confirm that you want to receive %s from %s:\n\n%s\n\nIf you did not ask for this, ignore this email and nothing will happen.\n%s", implode( ', ', array_intersect_key( Settings::lists(), array_flip( $lists ) ) ), $site, $link, Account::url() ? "\nChange your lists or unsubscribe at any time:\n" . Account::url( array( 'editorialos_prefs' => $token ) ) . "\n" : '' )
		);
		return $done;
	}

	/** At most 3 emails per address per day, so the form cannot be used to flood someone's inbox. */
	private static function may_mail( $email ) {
		$key  = 'editorialos_nl_m_' . md5( $email );
		$sent = (int) get_transient( $key );
		if ( $sent >= 3 ) {
			return false;
		}
		set_transient( $key, $sent + 1, DAY_IN_SECONDS );
		return true;
	}

	/** ?editorialos_addlists=KEY from the email sent to an existing subscriber. */
	private static function add_lists() {
		global $wpdb;
		$t   = Install::table( 'subs' );
		$key = isset( $_GET['editorialos_addlists'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['editorialos_addlists'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- one-time key from the subscriber's inbox
		if ( '' === $key ) {
			return;
		}
		$wait = get_transient( 'editorialos_nl_add_' . $key );
		$row  = is_array( $wait ) ? $wpdb->get_row( $wpdb->prepare( "SELECT id, lists FROM $t WHERE id = %d AND status = 'subscribed'", (int) $wait['id'] ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
		$msg  = 'This link is no longer valid.';
		if ( $row ) {
			$merged = implode( ',', array_unique( array_merge( array_filter( explode( ',', $row->lists ) ), (array) $wait['lists'] ) ) );
			$wpdb->update( $t, array( 'lists' => $merged ), array( 'id' => $row->id ), array( '%s' ), array( '%d' ) );
			delete_transient( 'editorialos_nl_add_' . $key );
			do_action( 'editorialos_subscriber_changed', (int) $row->id );
			$msg = 'Thank you — your lists are updated.';
		}
		wp_die( esc_html( $msg ), esc_html( get_bloginfo( 'name' ) ), array( 'response' => 200, 'link_url' => esc_url( home_url( '/' ) ), 'link_text' => esc_html__( 'Back to the homepage', 'sumcoders-newsroom' ) ) );
	}

	public static function unsubscribe_url( $token ) {
		return add_query_arg( 'editorialos_unsub', rawurlencode( $token ), home_url( '/' ) );
	}

	/** ?editorialos_confirm=TOKEN and ?editorialos_unsub=TOKEN */
	public static function links() {
		global $wpdb;
		$t = Install::table( 'subs' );
		self::add_lists();
		foreach ( array( 'editorialos_confirm', 'editorialos_unsub' ) as $param ) {
			if ( empty( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- token is the authorisation
				continue;
			}
			$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_GET[ $param ] ) ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- reduced to [A-Za-z0-9]
			$row   = strlen( $token ) >= 20 ? $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $t WHERE token = %s", $token ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; values are prepared
			if ( ! $row ) {
				$msg = 'This link is no longer valid.';
			} elseif ( 'editorialos_confirm' === $param ) {
				$wpdb->update( $t, array( 'status' => 'subscribed', 'confirmed_at' => current_time( 'mysql', true ) ), array( 'id' => $row->id ) );
				do_action( 'editorialos_subscriber_changed', (int) $row->id );
				$msg = 'Thank you — your subscription is confirmed.';
			} else {
				$wpdb->update( $t, array( 'status' => 'unsubscribed' ), array( 'id' => $row->id ) );
				do_action( 'editorialos_subscriber_changed', (int) $row->id );
				$msg = 'You have been unsubscribed. You will not receive further emails.';
			}
			wp_die( esc_html( $msg ), esc_html( get_bloginfo( 'name' ) ), array( 'response' => 200, 'link_url' => esc_url( home_url( '/' ) ), 'link_text' => esc_html__( 'Back to the homepage', 'sumcoders-newsroom' ) ) );
		}
	}

	public static function stats() {
		global $wpdb;
		$t    = Install::table( 'subs' );
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM $t GROUP BY status" ); // phpcs:ignore WordPress.DB.PreparedSQL -- table name only
		$out  = array( 'subscribed' => 0, 'pending' => 0, 'unsubscribed' => 0 );
		foreach ( $rows as $r ) {
			$out[ $r->status ] = (int) $r->n;
		}
		return $out;
	}

	public static function page( $status = '', $search = '', $page = 1, $per = 50 ) {
		global $wpdb;
		$t     = Install::table( 'subs' );
		$where = array( '1=1' );
		$args  = array();
		if ( in_array( $status, array( 'subscribed', 'pending', 'unsubscribed' ), true ) ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		if ( '' !== $search ) {
			$where[] = 'email LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$w     = implode( ' AND ', $where );
		$total = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE $w", $args ) : "SELECT COUNT(*) FROM $t WHERE $w" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the values array is built to match the placeholders
		$args2 = array_merge( $args, array( $per, max( 0, ( $page - 1 ) * $per ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, email, name, status, lists, source, created_at, confirmed_at FROM $t WHERE $w ORDER BY id DESC LIMIT %d OFFSET %d", $args2 ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- the values array is built to match the placeholders
		return array( $rows, $total );
	}

	public static function export() {
		global $wpdb;
		check_admin_referer( 'editorialos_subs_export' );
		if ( ! current_user_can( 'editorialos_manage_subscribers' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$t    = Install::table( 'subs' );
		$rows = $wpdb->get_results( "SELECT email, name, lists, source, created_at, confirmed_at, token FROM $t WHERE status = 'subscribed' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="subscribers-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'email', 'name', 'lists', 'source', 'subscribed_at', 'confirmed_at', 'unsubscribe_url' ) );
		foreach ( $rows as $r ) {
			$safe = static fn( $v ) => preg_match( '/^[=+\-@\t\r]/', (string) $v ) ? "'" . $v : $v; // no spreadsheet formulas
			fputcsv( $out, array( $r['email'], $safe( $r['name'] ), $r['lists'], $r['source'], $r['created_at'], $r['confirmed_at'], self::unsubscribe_url( $r['token'] ) ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function handle_delete() {
		global $wpdb;
		check_admin_referer( 'editorialos_subs_delete' );
		if ( ! current_user_can( 'editorialos_manage_subscribers' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', (array) $_POST['ids'] ) ) : array();
		foreach ( $ids as $id ) {
			$wpdb->delete( Install::table( 'subs' ), array( 'id' => $id ), array( '%d' ) );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'editorialos-subscribers', 'editorialos_msg' => 'deleted' ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
