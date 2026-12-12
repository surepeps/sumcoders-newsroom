<?php
/**
 * Connected sites: two (or more) Sumcoders Newsroom sites share stories. Publishing or updating a story on one
 * creates or updates the same story on the others — same title, text, standfirst, desk, tags, topics,
 * locations, Sumcoders Newsroom fields, featured image and byline.
 *
 * Security
 *  - Pairing: one site makes a one-time connection code (valid 15 minutes, single use); the other pastes it.
 *  - Every request carries the connection ID, a timestamp, a random nonce and an HMAC-SHA256 signature of the
 *    body made with the connection's 256-bit secret. Requests older than 5 minutes or with a reused nonce are refused.
 *  - Secrets are stored encrypted (AES-256-GCM, key derived from this site's WordPress salts) and never shown again.
 *  - HTTPS is required for the other site. Only administrators manage connections; every change is audited.
 *  - Received HTML is filtered with wp_kses_post; images are only downloaded from the connected site's own host.
 *
 * Speed: sending happens in the background (WP-Cron, triggered straight away), so publishing never waits for the other site.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Sync {

	const OPT     = 'editorialos_sync_connections';
	const PENDING = 'editorialos_sync_pending';
	const LOG     = 'editorialos_sync_log';
	const VERSION = 1;

	/** Sumcoders Newsroom fields that are never copied (they belong to this newsroom's own workflow). */
	const SKIP_META = array( 'assignee', 'reviewer', 'deadline', 'social_image', 'stage', 'live_closed' );

	/** @var bool true while a received story is being written (so it is not sent straight back) */
	private static $receiving = false;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 99, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 99, 3 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_trash' ) );
		add_action( 'editorialos_sync_push', array( __CLASS__, 'push' ), 10, 2 );
		add_action( 'editorialos_sync_remove', array( __CLASS__, 'push_remove' ), 10, 3 );
		foreach ( array( 'code', 'pair', 'save', 'test', 'backfill', 'disconnect' ) as $a ) {
			add_action( 'admin_post_editorialos_sync_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	/* ------------------------------------------------------------------ Storage & crypto */

	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|editorialos-sync', true );
	}

	public static function encrypt( $plain ) {
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		return base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function decrypt( $blob ) {
		$raw = base64_decode( (string) $blob, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $out ? '' : $out;
	}

	public static function connections() {
		$c = get_option( self::OPT, array() );
		return is_array( $c ) ? $c : array();
	}

	private static function save_conn( $id, array $c ) {
		$all        = self::connections();
		$all[ $id ] = $c;
		update_option( self::OPT, $all, false );
	}

	private static function conn( $id ) {
		$all = self::connections();
		return $all[ $id ] ?? null;
	}

	public static function available() {
		return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	public static function log( $ok, $conn, $msg ) {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, array( 't' => time(), 'ok' => (bool) $ok, 'c' => (string) $conn, 'm' => mb_substr( wp_strip_all_tags( (string) $msg ), 0, 300 ) ) );
		update_option( self::LOG, array_slice( $log, 0, 60 ), false );
	}

	public static function recent_log() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/* ------------------------------------------------------------------ Signed requests */

	private static function sign( $secret, $time, $nonce, $body ) {
		return hash_hmac( 'sha256', $time . "\n" . $nonce . "\n" . $body, $secret );
	}

	/** Endpoint of the other site that works with or without pretty permalinks. */
	private static function endpoint( $url, $route ) {
		return add_query_arg( 'rest_route', '/editorialos/v1/sync/' . $route, trailingslashit( $url ) );
	}

	/** @return array|\WP_Error decoded JSON */
	public static function call( $url, $route, $conn_id, $secret, array $data ) {
		$body  = wp_json_encode( $data );
		$time  = (string) time();
		$nonce = bin2hex( random_bytes( 16 ) );
		$r     = wp_safe_remote_post(
			self::endpoint( $url, $route ),
			array(
				'timeout' => 25,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'X-FN-Conn'     => $conn_id,
					'X-FN-Time'     => $time,
					'X-FN-Nonce'    => $nonce,
					'X-FN-Sig'      => self::sign( $secret, $time, $nonce, $body ),
					'User-Agent'    => 'SumcodersNewsroom-Sync/' . EDITORIALOS_NEWSROOM_VERSION,
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $r ) ) {
			$m = $r->get_error_message();
			if ( str_contains( $m, 'valid URL' ) ) {
				$m = 'the other site could not be reached (its address does not resolve, or it is a private address)';
			} elseif ( str_contains( $m, 'timed out' ) ) {
				$m = 'the other site did not answer in time';
			}
			return new \WP_Error( 'editorialos_sync', $m );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error( 'editorialos_sync', sprintf( 'The other site answered %d%s', $code, is_array( $json ) && ! empty( $json['message'] ) ? ': ' . $json['message'] : '' ) );
		}
		return is_array( $json ) ? $json : array();
	}

	/** Check an incoming request. @return array [conn id, secret, body array]|\WP_Error */
	private static function verify( \WP_REST_Request $req, $pending = false ) {
		$id    = sanitize_key( (string) $req->get_header( 'x_fn_conn' ) );
		$time  = (int) $req->get_header( 'x_fn_time' );
		$nonce = preg_replace( '/[^a-f0-9]/', '', (string) $req->get_header( 'x_fn_nonce' ) );
		$sig   = (string) $req->get_header( 'x_fn_sig' );
		$body  = (string) $req->get_body();
		if ( ! $id || ! $time || strlen( $nonce ) < 16 || ! $sig ) {
			return new \WP_Error( 'editorialos_sync', 'Unsigned request.', array( 'status' => 401 ) );
		}
		if ( abs( time() - $time ) > 300 ) {
			return new \WP_Error( 'editorialos_sync', 'The request is too old or the clocks of the two sites differ by more than five minutes.', array( 'status' => 401 ) );
		}
		if ( $pending ) {
			$p   = get_option( self::PENDING, array() );
			$row = is_array( $p ) && isset( $p[ $id ] ) ? $p[ $id ] : null;
			if ( ! $row || $row['expires'] < time() ) {
				return new \WP_Error( 'editorialos_sync', 'This connection code is unknown, already used or expired. Make a new one.', array( 'status' => 403 ) );
			}
			$secret = self::decrypt( $row['secret'] );
		} else {
			$c = self::conn( $id );
			if ( ! $c || 'active' !== $c['status'] ) {
				return new \WP_Error( 'editorialos_sync', 'Unknown or disconnected site.', array( 'status' => 403 ) );
			}
			$secret = self::decrypt( $c['secret'] );
		}
		if ( ! $secret || ! hash_equals( self::sign( $secret, (string) $time, $nonce, $body ), $sig ) ) {
			return new \WP_Error( 'editorialos_sync', 'Bad signature.', array( 'status' => 401 ) );
		}
		$nkey = 'editorialos_sync_n_' . md5( $id . $nonce );
		if ( get_transient( $nkey ) ) {
			return new \WP_Error( 'editorialos_sync', 'Replayed request.', array( 'status' => 401 ) );
		}
		set_transient( $nkey, 1, 15 * MINUTE_IN_SECONDS );
		$data = json_decode( $body, true );
		return array( $id, $secret, is_array( $data ) ? $data : array() );
	}

	public static function routes() {
		$open = '__return_true'; // authorisation is the signature, checked in each callback
		register_rest_route( 'editorialos/v1', '/sync/pair', array( 'methods' => 'POST', 'permission_callback' => $open, 'callback' => array( __CLASS__, 'rest_pair' ) ) );
		register_rest_route( 'editorialos/v1', '/sync/ping', array( 'methods' => 'POST', 'permission_callback' => $open, 'callback' => array( __CLASS__, 'rest_ping' ) ) );
		register_rest_route( 'editorialos/v1', '/sync/receive', array( 'methods' => 'POST', 'permission_callback' => $open, 'callback' => array( __CLASS__, 'rest_receive' ) ) );
		register_rest_route( 'editorialos/v1', '/sync/unpair', array( 'methods' => 'POST', 'permission_callback' => $open, 'callback' => array( __CLASS__, 'rest_unpair' ) ) );
	}

	private static function site_name() {
		return Settings::get( 'brand_name' ) ? (string) Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
	}

	private static function new_conn( $url, $name, $secret ) {
		return array( 'url' => untrailingslashit( esc_url_raw( $url ) ), 'name' => mb_substr( sanitize_text_field( $name ), 0, 120 ), 'secret' => self::encrypt( $secret ), 'status' => 'active', 'send' => true, 'receive' => true, 'updates' => true, 'deletes' => true, 'authors' => true, 'images' => true, 'incoming' => 'publish', 'created' => time(), 'last_ok' => 0, 'last_error' => '', 'sent' => 0, 'received' => 0 );
	}

	public static function rest_pair( $req ) {
		$v = self::verify( $req, true );
		if ( is_wp_error( $v ) ) {
			return $v;
		}
		list( $id, $secret, $d ) = $v;
		$url = esc_url_raw( (string) ( $d['url'] ?? '' ) );
		if ( ! $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return new \WP_Error( 'editorialos_sync', 'The other site must use HTTPS.', array( 'status' => 400 ) );
		}
		if ( untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
			return new \WP_Error( 'editorialos_sync', 'A site cannot connect to itself.', array( 'status' => 400 ) );
		}
		self::save_conn( $id, self::new_conn( $url, (string) ( $d['name'] ?? $url ), $secret ) );
		$p = get_option( self::PENDING, array() );
		unset( $p[ $id ] );
		update_option( self::PENDING, $p, false );
		Audit::log( 'sync_paired', $id, $url );
		self::log( true, $id, 'Connected to ' . $url );
		return array( 'ok' => true, 'name' => self::site_name(), 'url' => home_url(), 'version' => self::VERSION );
	}

	public static function rest_ping( $req ) {
		$v = self::verify( $req );
		if ( is_wp_error( $v ) ) {
			return $v;
		}
		$c = self::conn( $v[0] );
		return array( 'ok' => true, 'name' => self::site_name(), 'receive' => ! empty( $c['receive'] ), 'time' => time() );
	}

	public static function rest_unpair( $req ) {
		$v = self::verify( $req );
		if ( is_wp_error( $v ) ) {
			return $v;
		}
		$c = self::conn( $v[0] );
		if ( $c ) {
			$c['status'] = 'disconnected';
			$c['secret'] = '';
			self::save_conn( $v[0], $c );
			Audit::log( 'sync_unpaired_remote', $v[0], $c['url'] );
		}
		return array( 'ok' => true );
	}

	/* ------------------------------------------------------------------ Sending */

	public static function on_save( $post_id, $post ) {
		if ( self::$receiving || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || Demo::$importing ) {
			return;
		}
		if ( ! in_array( $post->post_type, Content::story_types(), true ) || ! in_array( $post->post_status, array( 'publish', 'future' ), true ) || get_post_meta( $post_id, '_editorialos_demo', true ) ) {
			return;
		}
		self::queue( $post_id );
	}

	public static function on_status( $new, $old, $post ) {
		if ( self::$receiving || ! in_array( $post->post_type, Content::story_types(), true ) ) {
			return;
		}
		if ( in_array( $old, array( 'publish', 'future' ), true ) && ! in_array( $new, array( 'publish', 'future', 'trash' ), true ) ) {
			self::queue_remove( $post->ID, 'draft' ); // unpublished here: take it off the other sites too
		}
	}

	public static function on_trash( $post_id ) {
		if ( ! self::$receiving && in_array( get_post_type( $post_id ), Content::story_types(), true ) ) {
			self::queue_remove( $post_id, 'trash' );
		}
	}

	private static function targets( $post_id ) {
		$origin = (string) get_post_meta( $post_id, '_editorialos_sync_origin', true );
		$out    = array();
		foreach ( self::connections() as $id => $c ) {
			if ( 'active' === $c['status'] && ! empty( $c['send'] ) && $id !== $origin ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public static function queue( $post_id, $only = '' ) {
		foreach ( $only ? array( $only ) : self::targets( $post_id ) as $cid ) {
			if ( ! wp_next_scheduled( 'editorialos_sync_push', array( (int) $post_id, $cid ) ) ) {
				wp_schedule_single_event( time(), 'editorialos_sync_push', array( (int) $post_id, $cid ) );
			}
		}
		if ( ! defined( 'DOING_CRON' ) ) {
			spawn_cron();
		}
	}

	private static function queue_remove( $post_id, $mode ) {
		$sent = (array) get_post_meta( $post_id, '_editorialos_sync_sent', true );
		foreach ( $sent as $cid => $remote ) {
			$c = self::conn( $cid );
			if ( $c && 'active' === $c['status'] && ! empty( $c['deletes'] ) ) {
				wp_schedule_single_event( time(), 'editorialos_sync_remove', array( (int) $post_id, (string) $cid, $mode ) );
			}
		}
		spawn_cron();
	}

	/** Everything the other site needs to recreate the story. */
	public static function payload( $post ) {
		$post  = get_post( $post );
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			if ( 'post_format' === $tax ) {
				continue;
			}
			$list = wp_get_object_terms( $post->ID, $tax );
			foreach ( is_wp_error( $list ) ? array() : $list as $t ) {
				$parent          = $t->parent ? get_term( $t->parent, $tax ) : null;
				$terms[ $tax ][] = array( 'name' => $t->name, 'slug' => $t->slug, 'description' => $t->description, 'parent' => $parent && ! is_wp_error( $parent ) ? array( 'name' => $parent->name, 'slug' => $parent->slug ) : null, 'loc_type' => 'editorialos_location' === $tax ? (string) get_term_meta( $t->term_id, 'editorialos_loc_type', true ) : '' );
			}
		}
		$meta = array();
		foreach ( array_keys( Content::META ) as $k ) {
			if ( in_array( $k, self::SKIP_META, true ) ) {
				continue;
			}
			$v = get_post_meta( $post->ID, '_editorialos_' . $k, true );
			if ( '' !== $v && null !== $v ) {
				$meta[ $k ] = $v;
			}
		}
		$thumb = (int) get_post_thumbnail_id( $post );
		$a     = get_userdata( (int) $post->post_author );
		return array(
			'action'  => 'upsert',
			'id'      => $post->ID,
			'type'    => $post->post_type,
			'status'  => $post->post_status,
			'date'    => $post->post_date_gmt,
			'slug'    => $post->post_name,
			'title'   => $post->post_title,
			'content' => $post->post_content,
			'excerpt' => $post->post_excerpt,
			'comments' => $post->comment_status,
			'terms'   => $terms,
			'meta'    => $meta,
			'image'   => $thumb ? array( 'url' => (string) wp_get_attachment_url( $thumb ), 'alt' => (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true ), 'caption' => (string) wp_get_attachment_caption( $thumb ), 'title' => get_the_title( $thumb ) ) : null,
			'author'  => $a ? array( 'login' => $a->user_login, 'email' => $a->user_email, 'name' => $a->display_name, 'first' => $a->first_name, 'last' => $a->last_name, 'bio' => $a->description, 'job' => (string) get_user_meta( $a->ID, 'editorialos_job_title', true ), 'beats' => (string) get_user_meta( $a->ID, 'editorialos_beats', true ) ) : null,
			'origin'  => array( 'url' => home_url(), 'name' => self::site_name(), 'link' => get_permalink( $post ) ),
			'coauthors' => array_values( array_filter( array_map( static function ( $uid ) { $u = get_userdata( $uid ); return $u ? array( 'login' => $u->user_login, 'email' => $u->user_email, 'name' => $u->display_name ) : null; }, array_slice( Content::authors( $post->ID ), 1 ) ) ) ),
		);
	}

	public static function push( $post_id, $cid ) {
		$post = get_post( $post_id );
		$c    = self::conn( $cid );
		if ( ! $post || ! $c || 'active' !== $c['status'] || empty( $c['send'] ) || ! in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
			return;
		}
		$sent = (array) get_post_meta( $post_id, '_editorialos_sync_sent', true );
		if ( isset( $sent[ $cid ] ) && empty( $c['updates'] ) ) {
			return; // already copied, and updates are switched off for this connection
		}
		$r = self::call( $c['url'], 'receive', $cid, self::decrypt( $c['secret'] ), self::payload( $post ) );
		if ( is_wp_error( $r ) ) {
			$c['last_error'] = $r->get_error_message();
			self::save_conn( $cid, $c );
			self::log( false, $cid, '“' . get_the_title( $post ) . '” → ' . $r->get_error_message() );
			Workflow::log( $post_id, 'sync_failed', $c['name'] . ': ' . $r->get_error_message() );
			return;
		}
		$sent[ $cid ] = (int) ( $r['id'] ?? 0 );
		update_post_meta( $post_id, '_editorialos_sync_sent', $sent );
		$c['last_ok']    = time();
		$c['last_error'] = '';
		$c['sent']       = (int) $c['sent'] + 1;
		self::save_conn( $cid, $c );
		self::log( true, $cid, '“' . get_the_title( $post ) . '” → ' . $c['name'] . ( ! empty( $r['created'] ) ? ' (new)' : ' (updated)' ) );
	}

	public static function push_remove( $post_id, $cid, $mode ) {
		$c = self::conn( $cid );
		if ( ! $c || 'active' !== $c['status'] ) {
			return;
		}
		$r = self::call( $c['url'], 'receive', $cid, self::decrypt( $c['secret'] ), array( 'action' => 'remove', 'id' => (int) $post_id, 'mode' => 'trash' === $mode ? 'trash' : 'draft', 'origin' => array( 'url' => home_url() ) ) );
		self::log( ! is_wp_error( $r ), $cid, 'Removal of story #' . $post_id . ( is_wp_error( $r ) ? ' failed: ' . $r->get_error_message() : ' → ' . $c['name'] ) );
	}

	/* ------------------------------------------------------------------ Receiving */

	private static function find_copy( $cid, $remote_id ) {
		$q = get_posts( array( 'post_type' => Content::story_types(), 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true, 'meta_query' => array( array( 'key' => '_editorialos_sync_origin', 'value' => $cid ), array( 'key' => '_editorialos_sync_remote', 'value' => (string) (int) $remote_id ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		return $q ? (int) $q[0] : 0;
	}

	private static function author_for( array $c, $a, $fallback = null ) {
		if ( null === $fallback ) {
			$admins   = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
			$fallback = $admins ? (int) $admins[0] : 1;
		}
		if ( empty( $c['authors'] ) || ! is_array( $a ) ) {
			return $fallback;
		}
		$email = sanitize_email( (string) ( $a['email'] ?? '' ) );
		$u     = $email ? get_user_by( 'email', $email ) : false;
		if ( ! $u && ! empty( $a['login'] ) ) {
			$u = get_user_by( 'login', sanitize_user( (string) $a['login'], true ) );
			if ( $u && $email && strtolower( $u->user_email ) !== strtolower( $email ) ) {
				$u = false; // same login, different person: do not merge
			}
		}
		// Only people who already have an account here are credited; the network never creates one.
		return $u ? (int) $u->ID : $fallback;
	}

	private static function term_ids( $tax, array $list ) {
		$ids = array();
		foreach ( $list as $t ) {
			$slug   = sanitize_title( (string) ( $t['slug'] ?? '' ) );
			$name   = sanitize_text_field( (string) ( $t['name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}
			$found  = $slug ? get_term_by( 'slug', $slug, $tax ) : false;
			$found  = $found ? $found : get_term_by( 'name', $name, $tax );
			if ( $found ) {
				$ids[] = (int) $found->term_id;
				continue;
			}
			$parent = 0;
			if ( is_taxonomy_hierarchical( $tax ) && ! empty( $t['parent']['name'] ) ) {
				$p = get_term_by( 'slug', sanitize_title( (string) $t['parent']['slug'] ), $tax );
				if ( ! $p ) {
					$pr = wp_insert_term( sanitize_text_field( (string) $t['parent']['name'] ), $tax, array( 'slug' => sanitize_title( (string) $t['parent']['slug'] ) ) );
					$p  = is_wp_error( $pr ) ? null : get_term( $pr['term_id'], $tax );
				}
				$parent = $p && ! is_wp_error( $p ) ? (int) $p->term_id : 0;
			}
			$r = wp_insert_term( $name, $tax, array( 'slug' => $slug, 'parent' => $parent, 'description' => sanitize_textarea_field( (string) ( $t['description'] ?? '' ) ) ) );
			if ( ! is_wp_error( $r ) ) {
				$ids[] = (int) $r['term_id'];
				if ( 'editorialos_location' === $tax && ! empty( $t['loc_type'] ) && isset( Content::LOCATION_TYPES[ $t['loc_type'] ] ) ) {
					update_term_meta( $r['term_id'], 'editorialos_loc_type', $t['loc_type'] );
				}
			}
		}
		return $ids;
	}

	private static function image_for( array $c, $img, $post_id ) {
		if ( empty( $c['images'] ) || ! is_array( $img ) || empty( $img['url'] ) ) {
			return 0;
		}
		$url = esc_url_raw( (string) $img['url'] );
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( $c['url'], PHP_URL_HOST ) ) {
			return 0; // only from the connected site itself
		}
		$have = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_key' => '_editorialos_sync_src', 'meta_value' => $url ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		if ( $have ) {
			return (int) $have[0];
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = media_sideload_image( $url, $post_id, sanitize_text_field( (string) ( $img['title'] ?? '' ) ), 'id' );
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		update_post_meta( $id, '_editorialos_sync_src', $url );
		update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) ( $img['alt'] ?? '' ) ) );
		if ( ! empty( $img['caption'] ) ) {
			wp_update_post( array( 'ID' => $id, 'post_excerpt' => sanitize_text_field( (string) $img['caption'] ) ) );
		}
		return (int) $id;
	}

	public static function rest_receive( $req ) {
		$v = self::verify( $req );
		if ( is_wp_error( $v ) ) {
			return $v;
		}
		list( $cid, , $d ) = $v;
		$c = self::conn( $cid );
		if ( empty( $c['receive'] ) ) {
			return new \WP_Error( 'editorialos_sync', 'This site does not accept stories from you (switched off in its Connected sites).', array( 'status' => 403 ) );
		}
		if ( ! empty( $d['origin']['url'] ) && untrailingslashit( (string) $d['origin']['url'] ) === untrailingslashit( home_url() ) ) {
			return new \WP_Error( 'editorialos_sync', 'Loop refused.', array( 'status' => 409 ) );
		}
		$remote = (int) ( $d['id'] ?? 0 );
		$local  = self::find_copy( $cid, $remote );
		self::$receiving = true;
		if ( 'remove' === ( $d['action'] ?? '' ) ) {
			if ( $local ) {
				'trash' === ( $d['mode'] ?? '' ) ? wp_trash_post( $local ) : wp_update_post( array( 'ID' => $local, 'post_status' => 'draft' ) );
				self::log( true, $cid, 'Story #' . $local . ( 'trash' === ( $d['mode'] ?? '' ) ? ' moved to the bin' : ' unpublished' ) . ' (from ' . $c['name'] . ')' );
			}
			self::$receiving = false;
			return array( 'ok' => true, 'id' => $local );
		}
		$type = in_array( $d['type'] ?? '', Content::story_types(), true ) && post_type_exists( $d['type'] ) ? $d['type'] : 'post';
		$want = in_array( $d['status'] ?? '', array( 'publish', 'future' ), true ) ? $d['status'] : 'publish';
		if ( 'review' === ( $c['incoming'] ?? 'publish' ) && ! $local ) {
			$want = 'pending';
		}
		$date = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ( $d['date'] ?? '' ) ) ? $d['date'] : gmdate( 'Y-m-d H:i:s' );
		$arr  = array(
			'post_type'      => $type,
			'post_title'     => sanitize_text_field( (string) ( $d['title'] ?? '' ) ),
			'post_content'   => wp_kses_post( (string) ( $d['content'] ?? '' ) ),
			'post_excerpt'   => sanitize_textarea_field( (string) ( $d['excerpt'] ?? '' ) ),
			'post_name'      => sanitize_title( (string) ( $d['slug'] ?? '' ) ),
			'post_date_gmt'  => $date,
			'post_date'      => get_date_from_gmt( $date ),
			'comment_status' => 'open' === ( $d['comments'] ?? '' ) ? 'open' : 'closed',
			'post_author'    => self::author_for( $c, $d['author'] ?? null ),
		);
		if ( $local ) {
			$arr['ID'] = $local;
			if ( 'pending' === get_post_status( $local ) ) {
				$want = 'pending'; // still waiting for review here
			}
		}
		$arr['post_status'] = $want;
		$created = ! $local;
		$id      = $local ? wp_update_post( wp_slash( $arr ), true ) : wp_insert_post( wp_slash( $arr ), true );
		if ( is_wp_error( $id ) ) {
			self::$receiving = false;
			return $id;
		}
		update_post_meta( $id, '_editorialos_sync_origin', $cid );
		update_post_meta( $id, '_editorialos_sync_remote', (string) $remote );
		update_post_meta( $id, '_editorialos_sync_link', esc_url_raw( (string) ( $d['origin']['link'] ?? '' ) ) );
		foreach ( (array) ( $d['terms'] ?? array() ) as $tax => $list ) {
			$tax = sanitize_key( $tax );
			if ( taxonomy_exists( $tax ) && is_object_in_taxonomy( $type, $tax ) ) {
				wp_set_object_terms( $id, self::term_ids( $tax, (array) $list ), $tax );
			}
		}
		foreach ( (array) ( $d['meta'] ?? array() ) as $k => $val ) {
			$k = sanitize_key( $k );
			if ( isset( Content::META[ $k ] ) && ! in_array( $k, self::SKIP_META, true ) ) {
				update_post_meta( $id, '_editorialos_' . $k, is_scalar( $val ) ? sanitize_text_field( (string) $val ) : '' );
			}
		}
		$cos = array();
		foreach ( (array) ( $d['coauthors'] ?? array() ) as $ca ) {
			if ( is_array( $ca ) && ! empty( $ca['email'] ) && ! empty( $c['authors'] ) ) {
				$co = self::author_for( $c, $ca, 0 );
				if ( $co ) {
					$cos[] = $co;
				}
			}
		}
		Content::set_coauthors( $id, $cos );
		$img = self::image_for( $c, $d['image'] ?? null, $id );
		if ( $img ) {
			set_post_thumbnail( $id, $img );
		}
		self::$receiving = false;
		$c['received'] = (int) $c['received'] + 1;
		$c['last_ok']  = time();
		self::save_conn( $cid, $c );
		Workflow::log( $id, $created ? 'synced_in' : 'sync_updated', $c['name'] );
		self::log( true, $cid, '“' . $arr['post_title'] . '” ← ' . $c['name'] . ( $created ? ' (new' . ( 'pending' === $want ? ', waiting for review' : '' ) . ')' : ' (updated)' ) );
		return array( 'ok' => true, 'id' => (int) $id, 'created' => $created, 'url' => get_permalink( $id ) );
	}

	/* ------------------------------------------------------------------ Admin actions */

	private static function need() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only administrators manage connected sites.', 'sumcoders-newsroom' ), 403 );
		}
	}

	private static function back( $type, $msg, $extra = array() ) {
		Admin\Admin::toast( $type, $msg );
		wp_safe_redirect( add_query_arg( $extra, admin_url( 'admin.php?page=editorialos-network' ) ) );
		exit;
	}

	/** Make a one-time connection code (shown once). */
	public static function handle_code() {
		check_admin_referer( 'editorialos_sync_code' );
		self::need();
		if ( ! self::available() || 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			self::back( 'error', 'This site needs HTTPS and the OpenSSL PHP extension to connect.' );
		}
		$id     = 'fn' . bin2hex( random_bytes( 8 ) );
		$secret = bin2hex( random_bytes( 32 ) );
		$p      = get_option( self::PENDING, array() );
		$p      = is_array( $p ) ? array_filter( $p, static fn( $r ) => $r['expires'] > time() ) : array();
		$p[ $id ] = array( 'secret' => self::encrypt( $secret ), 'expires' => time() + 15 * MINUTE_IN_SECONDS );
		update_option( self::PENDING, $p, false );
		$code = 'FNSYNC1.' . rtrim( strtr( base64_encode( wp_json_encode( array( 'u' => home_url(), 'i' => $id, 's' => $secret ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		set_transient( 'editorialos_sync_code_' . get_current_user_id(), $code, 15 * MINUTE_IN_SECONDS );
		Audit::log( 'sync_code_created', $id );
		self::back( 'success', 'Connection code ready. Paste it on the other site within 15 minutes.', array( 'code' => 1 ) );
	}

	/** Paste a code from the other site: pair with it. */
	public static function handle_pair() {
		check_admin_referer( 'editorialos_sync_pair' );
		self::need();
		$raw = isset( $_POST['code'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) : '';
		if ( ! str_starts_with( $raw, 'FNSYNC1.' ) ) {
			self::back( 'error', 'That is not a Sumcoders Newsroom connection code.' );
		}
		$json = base64_decode( strtr( substr( $raw, 8 ), '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$d    = $json ? json_decode( $json, true ) : null;
		if ( ! is_array( $d ) || empty( $d['u'] ) || empty( $d['i'] ) || empty( $d['s'] ) || ! preg_match( '/^fn[a-f0-9]{16}$/', (string) $d['i'] ) || ! preg_match( '/^[a-f0-9]{64}$/', (string) $d['s'] ) ) {
			self::back( 'error', 'The code is damaged. Copy it again from the other site.' );
		}
		$url = esc_url_raw( (string) $d['u'] );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			self::back( 'error', 'The other site must use HTTPS.' );
		}
		if ( untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
			self::back( 'error', 'That code was made on this site. Paste it on the other site.' );
		}
		$r = self::call( $url, 'pair', $d['i'], $d['s'], array( 'url' => home_url(), 'name' => self::site_name() ) );
		if ( is_wp_error( $r ) ) {
			self::back( 'error', 'Could not connect: ' . $r->get_error_message() );
		}
		self::save_conn( $d['i'], self::new_conn( $url, (string) ( $r['name'] ?? $url ), $d['s'] ) );
		Audit::log( 'sync_paired', $d['i'], $url );
		self::log( true, $d['i'], 'Connected to ' . $url );
		self::back( 'success', 'Connected to ' . ( $r['name'] ?? $url ) . '. New and updated stories now travel both ways — change that per site below.' );
	}

	public static function handle_save() {
		$id = isset( $_POST['conn'] ) ? sanitize_key( wp_unslash( $_POST['conn'] ) ) : '';
		check_admin_referer( 'editorialos_sync_save_' . $id );
		self::need();
		$c = self::conn( $id );
		if ( ! $c ) {
			self::back( 'error', 'Unknown connection.' );
		}
		foreach ( array( 'send', 'receive', 'updates', 'deletes', 'authors', 'images' ) as $k ) {
			$c[ $k ] = ! empty( $_POST[ $k ] );
		}
		$c['incoming'] = isset( $_POST['incoming'] ) && 'review' === $_POST['incoming'] ? 'review' : 'publish';
		self::save_conn( $id, $c );
		Audit::log( 'sync_settings', $id, wp_json_encode( array_intersect_key( $c, array_flip( array( 'send', 'receive', 'updates', 'deletes', 'authors', 'images', 'incoming' ) ) ) ) );
		self::back( 'success', 'Connection settings saved.' );
	}

	public static function handle_test() {
		$id = isset( $_POST['conn'] ) ? sanitize_key( wp_unslash( $_POST['conn'] ) ) : '';
		check_admin_referer( 'editorialos_sync_row_' . $id );
		self::need();
		$c = self::conn( $id );
		$t = microtime( true );
		$r = $c ? self::call( $c['url'], 'ping', $id, self::decrypt( $c['secret'] ), array( 'hello' => 1 ) ) : new \WP_Error( 'x', 'Unknown connection.' );
		$ms = (int) round( ( microtime( true ) - $t ) * 1000 );
		self::log( ! is_wp_error( $r ), $id, is_wp_error( $r ) ? 'Test failed: ' . $r->get_error_message() : 'Test OK (' . $ms . ' ms)' );
		self::back( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? 'Test failed: ' . $r->get_error_message() : sprintf( 'Connected to %s in %d ms. It %s stories from this site.', $r['name'] ?? $c['url'], $ms, empty( $r['receive'] ) ? 'does NOT accept' : 'accepts' ) );
	}

	public static function handle_backfill() {
		$id = isset( $_POST['conn'] ) ? sanitize_key( wp_unslash( $_POST['conn'] ) ) : '';
		check_admin_referer( 'editorialos_sync_row_' . $id );
		self::need();
		$n = isset( $_POST['n'] ) ? min( 100, max( 1, absint( $_POST['n'] ) ) ) : 20;
		$c = self::conn( $id );
		if ( ! $c || 'active' !== $c['status'] ) {
			self::back( 'error', 'Unknown connection.' );
		}
		$ids = get_posts( array( 'post_type' => Content::story_types(), 'posts_per_page' => $n, 'fields' => 'ids', 'no_found_rows' => true, 'meta_query' => array( 'relation' => 'AND', array( 'key' => '_editorialos_demo', 'compare' => 'NOT EXISTS' ), array( 'relation' => 'OR', array( 'key' => '_editorialos_sync_origin', 'compare' => 'NOT EXISTS' ), array( 'key' => '_editorialos_sync_origin', 'value' => $id, 'compare' => '!=' ) ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( array_reverse( $ids ) as $i => $pid ) {
			wp_schedule_single_event( time() + $i * 3, 'editorialos_sync_push', array( (int) $pid, $id ) );
		}
		spawn_cron();
		Audit::log( 'sync_backfill', $id, count( $ids ) . ' stories' );
		self::back( 'success', sprintf( '%d recent stories are on their way to %s (oldest first). Watch the log below.', count( $ids ), $c['name'] ) );
	}

	public static function handle_disconnect() {
		$id = isset( $_POST['conn'] ) ? sanitize_key( wp_unslash( $_POST['conn'] ) ) : '';
		check_admin_referer( 'editorialos_sync_row_' . $id );
		self::need();
		$c = self::conn( $id );
		if ( $c && 'active' === $c['status'] ) {
			self::call( $c['url'], 'unpair', $id, self::decrypt( $c['secret'] ), array( 'bye' => 1 ) ); // tell the other site; disconnect here either way
		}
		$all = self::connections();
		unset( $all[ $id ] );
		update_option( self::OPT, $all, false );
		Audit::log( 'sync_disconnected', $id, $c['url'] ?? '' );
		self::back( 'success', 'Disconnected. Stories already copied stay on both sites.' );
	}
}
