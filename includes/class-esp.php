<?php
/**
 * Newsletter sync to Mailchimp or Brevo. Sumcoders Newsroom keeps its own list (with double opt-in);
 * confirmed subscribers are pushed to the mail service, and unsubscribes are pushed too.
 * Calls run in the background (WP-Cron) so readers never wait for a third-party API.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Esp {

	const LOG = 'editorialos_esp_log';

	public static function init() {
		add_action( 'editorialos_subscriber_changed', array( __CLASS__, 'queue' ), 10, 1 );
		add_action( 'editorialos_esp_sync_one', array( __CLASS__, 'sync_one' ) );
		add_action( 'editorialos_esp_sync_batch', array( __CLASS__, 'sync_batch' ), 10, 1 );
		add_action( 'admin_post_editorialos_esp_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_editorialos_esp_sync_all', array( __CLASS__, 'handle_sync_all' ) );
	}

	public static function provider() {
		$p = (string) Settings::get( 'esp', 'none' );
		if ( 'mailchimp' === $p && Settings::get( 'mc_key' ) && Settings::get( 'mc_list' ) ) {
			return 'mailchimp';
		}
		if ( 'brevo' === $p && Settings::get( 'brevo_key' ) ) {
			return 'brevo';
		}
		return '';
	}

	public static function queue( $subscriber_id ) {
		if ( self::provider() ) {
			wp_schedule_single_event( time() + 5, 'editorialos_esp_sync_one', array( (int) $subscriber_id ) );
		}
	}

	private static function log( $ok, $msg ) {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, array( 't' => time(), 'ok' => (bool) $ok, 'm' => mb_substr( wp_strip_all_tags( $msg ), 0, 300 ) ) );
		update_option( self::LOG, array_slice( $log, 0, 30 ), false );
	}

	public static function recent_log() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/* ------------------------------------------------------------------ HTTP */

	private static function mailchimp( $method, $path, $body = null ) {
		$key = (string) Settings::get( 'mc_key' );
		$dc  = substr( strrchr( $key, '-' ), 1 );
		if ( ! $dc || ! preg_match( '/^[a-z]+\d+$/', $dc ) ) {
			return new \WP_Error( 'editorialos_esp', 'The Mailchimp API key should end in the data-centre code, e.g. “-us21”.' );
		}
		$r = wp_remote_request(
			'https://' . $dc . '.api.mailchimp.com/3.0' . $path,
			array(
				'method'  => $method,
				'timeout' => 15,
				'headers' => array( 'Authorization' => 'Basic ' . base64_encode( 'editorialos:' . $key ), 'Content-Type' => 'application/json' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- HTTP basic auth
				'body'    => null === $body ? null : wp_json_encode( $body ),
			)
		);
		return self::result( $r, 'Mailchimp' );
	}

	private static function brevo( $method, $path, $body = null ) {
		$r = wp_remote_request(
			'https://api.brevo.com/v3' . $path,
			array(
				'method'  => $method,
				'timeout' => 15,
				'headers' => array( 'api-key' => (string) Settings::get( 'brevo_key' ), 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
				'body'    => null === $body ? null : wp_json_encode( $body ),
			)
		);
		return self::result( $r, 'Brevo' );
	}

	private static function result( $r, $name ) {
		if ( is_wp_error( $r ) ) {
			return new \WP_Error( 'editorialos_esp', $name . ' could not be reached: ' . $r->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( $code >= 400 ) {
			$msg = is_array( $json ) ? ( $json['detail'] ?? ( $json['message'] ?? ( $json['title'] ?? '' ) ) ) : '';
			return new \WP_Error( 'editorialos_esp', sprintf( '%s answered %d%s', $name, $code, $msg ? ': ' . $msg : '' ) );
		}
		return is_array( $json ) ? $json : array();
	}

	/** Brevo list IDs for Sumcoders Newsroom list keys. */
	private static function brevo_lists( array $keys ) {
		$map = array();
		foreach ( explode( ',', (string) Settings::get( 'brevo_lists', '' ) ) as $pair ) {
			$b = array_map( 'trim', explode( ':', $pair, 2 ) );
			if ( 2 === count( $b ) && (int) $b[1] ) {
				$map[ sanitize_key( $b[0] ) ] = (int) $b[1];
			}
		}
		$ids = array();
		foreach ( $keys as $k ) {
			if ( isset( $map[ $k ] ) ) {
				$ids[] = $map[ $k ];
			}
		}
		return array( array_values( array_unique( $ids ) ), array_values( array_unique( $map ) ) );
	}

	/* ------------------------------------------------------------------ Sync */

	/** Push one subscriber row. @return true|\WP_Error */
	public static function push( $row ) {
		$p = self::provider();
		if ( ! $p || ! $row ) {
			return new \WP_Error( 'editorialos_esp', 'No mail service is set up.' );
		}
		$lists = array_filter( explode( ',', (string) $row->lists ) );
		$on    = 'subscribed' === $row->status;
		if ( 'pending' === $row->status || ( isset( $row->source ) && 'demo' === $row->source ) ) {
			return true; // only confirmed, real people leave Sumcoders Newsroom
		}
		$names = Settings::lists();
		if ( 'mailchimp' === $p ) {
			$hash = md5( strtolower( $row->email ) );
			$base = '/lists/' . rawurlencode( (string) Settings::get( 'mc_list' ) ) . '/members/' . $hash;
			$body = array( 'email_address' => $row->email, 'status_if_new' => $on ? 'subscribed' : 'unsubscribed', 'status' => $on ? 'subscribed' : 'unsubscribed' );
			if ( $row->name ) {
				$body['merge_fields'] = array( 'FNAME' => $row->name );
			}
			$r = self::mailchimp( 'PUT', $base, $body );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$tags = array();
			foreach ( $names as $k => $n ) {
				$tags[] = array( 'name' => $n, 'status' => $on && in_array( $k, $lists, true ) ? 'active' : 'inactive' );
			}
			$r = self::mailchimp( 'POST', $base . '/tags', array( 'tags' => $tags ) );
			return is_wp_error( $r ) ? $r : true;
		}
		list( $ids, $all ) = self::brevo_lists( $lists );
		if ( $on ) {
			$body = array( 'email' => $row->email, 'updateEnabled' => true, 'emailBlacklisted' => false );
			if ( $ids ) {
				$body['listIds'] = $ids;
			}
			$unlink = array_values( array_diff( $all, $ids ) );
			if ( $unlink ) {
				$body['unlinkListIds'] = $unlink;
			}
			if ( $row->name ) {
				$body['attributes'] = array( 'FIRSTNAME' => $row->name );
			}
			$r = self::brevo( 'POST', '/contacts', $body );
			if ( is_wp_error( $r ) && str_contains( $r->get_error_message(), 'already' ) ) {
				$r = self::brevo( 'PUT', '/contacts/' . rawurlencode( $row->email ), array_diff_key( $body, array( 'email' => 1, 'updateEnabled' => 1 ) ) );
			}
		} else {
			$r = self::brevo( 'PUT', '/contacts/' . rawurlencode( $row->email ), array( 'emailBlacklisted' => true ) );
			if ( is_wp_error( $r ) && str_contains( $r->get_error_message(), '404' ) ) {
				$r = true; // never synced: nothing to unsubscribe
			}
		}
		return is_wp_error( $r ) ? $r : true;
	}

	private static function row( $id ) {
		global $wpdb;
		$t = Install::table( 'subs' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT id, email, name, status, lists, source FROM $t WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function sync_one( $id ) {
		$row = self::row( (int) $id );
		if ( ! $row ) {
			return;
		}
		$r = self::push( $row );
		if ( is_wp_error( $r ) ) {
			self::log( false, $row->email . ': ' . $r->get_error_message() );
		}
	}

	/** Sync everyone who is subscribed or unsubscribed, 50 at a time. */
	public static function sync_batch( $after = 0 ) {
		global $wpdb;
		$t    = Install::table( 'subs' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email, name, status, lists, source FROM $t WHERE id > %d AND status IN ('subscribed','unsubscribed') AND source <> 'demo' ORDER BY id ASC LIMIT 50", (int) $after ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$ok   = 0;
		$bad  = 0;
		foreach ( $rows as $row ) {
			is_wp_error( self::push( $row ) ) ? ++$bad : ++$ok;
		}
		$state        = get_option( 'editorialos_esp_bulk', array( 'ok' => 0, 'bad' => 0 ) );
		$state['ok']  = (int) ( $state['ok'] ?? 0 ) + $ok;
		$state['bad'] = (int) ( $state['bad'] ?? 0 ) + $bad;
		if ( count( $rows ) === 50 ) {
			$state['running'] = true;
			update_option( 'editorialos_esp_bulk', $state, false );
			wp_schedule_single_event( time() + 10, 'editorialos_esp_sync_batch', array( (int) end( $rows )->id ) );
			return;
		}
		self::log( 0 === $state['bad'], sprintf( 'Full sync finished: %d synced, %d failed.', $state['ok'], $state['bad'] ) );
		delete_option( 'editorialos_esp_bulk' );
	}

	public static function test() {
		$p = self::provider();
		if ( 'mailchimp' === $p ) {
			$r = self::mailchimp( 'GET', '/lists/' . rawurlencode( (string) Settings::get( 'mc_list' ) ) . '?fields=name,stats.member_count' );
			return is_wp_error( $r ) ? $r : sprintf( 'Connected to the Mailchimp audience “%s” (%s members).', $r['name'] ?? '?', number_format_i18n( (int) ( $r['stats']['member_count'] ?? 0 ) ) );
		}
		if ( 'brevo' === $p ) {
			$r = self::brevo( 'GET', '/account' );
			return is_wp_error( $r ) ? $r : sprintf( 'Connected to the Brevo account of %s.', $r['companyName'] ?? ( $r['email'] ?? '?' ) );
		}
		return new \WP_Error( 'editorialos_esp', 'Choose a mail service and enter its key (and, for Mailchimp, the audience ID) first.' );
	}

	public static function handle_test() {
		check_admin_referer( 'editorialos_esp_test' );
		if ( ! current_user_can( 'editorialos_manage' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$r = self::test();
		self::log( ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : $r );
		Admin\Admin::toast( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? $r->get_error_message() : $r );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-integrations' ) );
		exit;
	}

	public static function handle_sync_all() {
		check_admin_referer( 'editorialos_esp_sync_all' );
		if ( ! current_user_can( 'editorialos_manage' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		if ( ! self::provider() ) {
			Admin\Admin::toast( 'error', 'Set up a mail service first.' );
		} else {
			update_option( 'editorialos_esp_bulk', array( 'ok' => 0, 'bad' => 0, 'running' => true ), false );
			wp_schedule_single_event( time(), 'editorialos_esp_sync_batch', array( 0 ) );
			spawn_cron();
			Audit::log( 'esp_sync_all', self::provider() );
			Admin\Admin::toast( 'success', 'Full sync started in the background. The result appears in the sync log below.' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-integrations' ) );
		exit;
	}
}
