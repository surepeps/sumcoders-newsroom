<?php
/**
 * Browser push alerts (Web Push, RFC 8030/8291/8292) in plain PHP with OpenSSL: VAPID keys, ES256 JWT,
 * aes128gcm payload encryption. Subscriptions live in editorialos_push_subs; sends are queued and delivered
 * in batches by a cron event, so a large audience never times out a request.
 *
 * REST (editorialos/v1): GET push/key · POST push/subscribe · POST push/unsubscribe
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Push {

	const DB      = 1;
	const JOBS    = 'editorialos_push_jobs';
	const KEYS    = 'editorialos_push_vapid';
	const TOPICS  = array( 'breaking' => 'Breaking news', 'city' => 'Your city', 'business' => 'Business & markets' );
	const BATCH   = 200; // subscriptions per database page
	const PARALLEL = 25; // requests in flight at once
	const HOSTS   = array( 'fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com' );
	const SUFFIXES = array( '.notify.windows.com', '.push.apple.com' );

	public static function init() {
		self::maybe_table();
		add_filter( 'editorialos_admin_pages', array( __CLASS__, 'page' ) );
		add_filter( 'editorialos_save_push', array( 'EditorialOS\\Newsroom\\Admin\\Pages_Push', 'save' ) );
		add_action( 'editorialos_push_run', array( __CLASS__, 'run' ) );
		add_action( 'editorialos_push_auto', array( __CLASS__, 'auto_send' ) );
		add_action( 'editorialos_daily', array( __CLASS__, 'prune' ) );
		if ( ! Settings::get( 'push_enabled', true ) ) {
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'editorialos_header_tools', array( __CLASS__, 'bell' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_publish' ), 20, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_flag' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_flag' ), 10, 3 );
	}

	public static function page( $p ) {
		return $p + array( 'editorialos-push' => array( 'Push alerts', 'editorialos_send_push', 'Pages_Push::render', 'app', 'revenue', 'bell' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'editorialos_push_subs';
	}

	private static function maybe_table() {
		if ( (int) get_option( 'editorialos_db_push', 0 ) >= self::DB ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		$c = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  endpoint varchar(500) NOT NULL,
  ehash char(40) NOT NULL,
  p256dh varchar(120) NOT NULL,
  auth varchar(40) NOT NULL,
  topics varchar(120) NOT NULL DEFAULT '',
  city varchar(60) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  last_ok datetime NULL,
  fails smallint(5) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY ehash (ehash),
  KEY city (city)
) $c;"
		);
		update_option( 'editorialos_db_push', self::DB, true );
	}

	/** Can this server encrypt push messages? */
	public static function supported() {
		return function_exists( 'openssl_pkey_derive' ) && function_exists( 'hash_hkdf' ) && in_array( 'aes-128-gcm', openssl_get_cipher_methods(), true );
	}

	/* ------------------------------------------------------------------ helpers */

	public static function b64u( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- VAPID keys are base64url by spec
	}

	public static function unb64u( $s ) {
		$s = strtr( (string) $s, '-_', '+/' );
		$d = base64_decode( $s . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- VAPID keys are base64url by spec
		return false === $d ? '' : $d;
	}

	/** Raw uncompressed P-256 point (65 bytes) of an OpenSSL key. */
	private static function raw_point( $key ) {
		$d = openssl_pkey_get_details( $key );
		if ( empty( $d['ec']['x'] ) || empty( $d['ec']['y'] ) ) {
			return '';
		}
		return "\x04" . str_pad( $d['ec']['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $d['ec']['y'], 32, "\0", STR_PAD_LEFT );
	}

	/** OpenSSL public key from a raw uncompressed P-256 point. */
	private static function point_key( $raw ) {
		$der = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . $raw;
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- VAPID keys are base64url by spec
		return openssl_pkey_get_public( $pem );
	}

	private static function new_ec() {
		return openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1' ) );
	}

	/** VAPID key pair, created on first use: [private OpenSSL key, public base64url]. */
	public static function vapid() {
		static $cache = null;
		if ( $cache ) {
			return $cache;
		}
		$k = get_option( self::KEYS );
		if ( ! is_array( $k ) || empty( $k['private'] ) || empty( $k['public'] ) ) {
			if ( ! self::supported() ) {
				return null;
			}
			$key = self::new_ec();
			if ( ! $key || ! openssl_pkey_export( $key, $pem ) ) {
				return null;
			}
			$k = array( 'private' => $pem, 'public' => self::b64u( self::raw_point( $key ) ) );
			update_option( self::KEYS, $k, false );
		}
		$priv = openssl_pkey_get_private( $k['private'] );
		return $priv ? $cache = array( $priv, $k['public'] ) : null;
	}

	public static function public_key() {
		$v = self::vapid();
		return $v ? $v[1] : '';
	}

	/** DER ECDSA signature → raw r||s (64 bytes). */
	private static function der_to_raw( $der ) {
		$pos = 2;
		if ( "\x30" !== $der[0] ) {
			return '';
		}
		if ( ord( $der[1] ) & 0x80 ) {
			$pos += ord( $der[1] ) & 0x7f;
		}
		$out = '';
		for ( $i = 0; $i < 2; $i++ ) {
			if ( "\x02" !== $der[ $pos ] ) {
				return '';
			}
			$len  = ord( $der[ $pos + 1 ] );
			$int  = ltrim( substr( $der, $pos + 2, $len ), "\0" );
			$out .= str_pad( $int, 32, "\0", STR_PAD_LEFT );
			$pos += 2 + $len;
		}
		return strlen( $out ) === 64 ? $out : '';
	}

	/** "vapid t=…, k=…" for an endpoint's origin (12 h token, cached per origin for this request). */
	private static function auth_header( $endpoint ) {
		static $tokens = array();
		$u   = wp_parse_url( $endpoint );
		$aud = $u['scheme'] . '://' . $u['host'] . ( isset( $u['port'] ) ? ':' . $u['port'] : '' );
		if ( isset( $tokens[ $aud ] ) ) {
			return $tokens[ $aud ];
		}
		$v = self::vapid();
		if ( ! $v ) {
			return '';
		}
		$contact = (string) Settings::get( 'push_contact', '' );
		$contact = is_email( $contact ) ? $contact : (string) get_option( 'admin_email' );
		$head    = self::b64u( wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ) ) );
		$claims  = self::b64u( wp_json_encode( array( 'aud' => $aud, 'exp' => time() + 12 * HOUR_IN_SECONDS, 'sub' => 'mailto:' . $contact ) ) );
		if ( ! openssl_sign( $head . '.' . $claims, $der, $v[0], OPENSSL_ALGO_SHA256 ) ) {
			return '';
		}
		$sig = self::der_to_raw( $der );
		return $tokens[ $aud ] = $sig ? 'vapid t=' . $head . '.' . $claims . '.' . self::b64u( $sig ) . ', k=' . $v[1] : '';
	}

	/** RFC 8291 aes128gcm body for one subscription, or '' on failure. */
	public static function encrypt( $payload, $p256dh_b64, $auth_b64 ) {
		$ua_pub = self::unb64u( $p256dh_b64 );
		$secret = self::unb64u( $auth_b64 );
		if ( strlen( $ua_pub ) !== 65 || strlen( $secret ) !== 16 ) {
			return '';
		}
		$peer = self::point_key( $ua_pub );
		$eph  = self::new_ec();
		if ( ! $peer || ! $eph ) {
			return '';
		}
		$as_pub = self::raw_point( $eph );
		$ecdh   = openssl_pkey_derive( $peer, $eph, 32 );
		if ( ! $ecdh || strlen( $as_pub ) !== 65 ) {
			return '';
		}
		$salt  = random_bytes( 16 );
		$ikm   = hash_hkdf( 'sha256', $ecdh, 32, "WebPush: info\0" . $ua_pub . $as_pub, $secret );
		$cek   = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt );
		$nonce = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt );
		$tag   = '';
		$ct    = openssl_encrypt( $payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16 );
		if ( false === $ct ) {
			return '';
		}
		return $salt . pack( 'N', 4096 ) . chr( 65 ) . $as_pub . $ct . $tag;
	}

	/** Is the endpoint an https URL on a known push service? */
	public static function valid_endpoint( $url ) {
		$u = wp_parse_url( (string) $url );
		if ( empty( $u['scheme'] ) || 'https' !== $u['scheme'] || empty( $u['host'] ) || strlen( (string) $url ) > 500 ) {
			return false;
		}
		$host = strtolower( $u['host'] );
		if ( in_array( $host, self::HOSTS, true ) ) {
			return true;
		}
		foreach ( self::SUFFIXES as $s ) {
			if ( str_ends_with( $host, $s ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ REST */

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/push/key',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => array( 'key' => self::public_key() ),
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/push/subscribe',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_subscribe' ),
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/push/unsubscribe',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_unsubscribe' ),
			)
		);
	}

	private static function limited( $what, $max ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'editorialos_rl_' . $what . '_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 20 );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		return false;
	}

	public static function clean_topics( $topics ) {
		$topics = array_values( array_intersect( array_map( 'sanitize_key', (array) $topics ), array_keys( self::TOPICS ) ) );
		return $topics ? $topics : array( 'breaking' );
	}

	public static function rest_subscribe( $req ) {
		global $wpdb;
		if ( self::limited( 'push', 30 ) ) {
			return new \WP_Error( 'editorialos_rate', __( 'Too many requests. Please try again later.', 'sumcoders-newsroom' ), array( 'status' => 429 ) );
		}
		$endpoint = esc_url_raw( (string) $req['endpoint'] );
		$keys     = is_array( $req['keys'] ) ? $req['keys'] : array();
		$p256dh   = preg_replace( '/[^A-Za-z0-9_\-=]/', '', (string) ( $keys['p256dh'] ?? '' ) );
		$auth     = preg_replace( '/[^A-Za-z0-9_\-=]/', '', (string) ( $keys['auth'] ?? '' ) );
		$raw_pub  = self::unb64u( $p256dh );
		if ( ! self::valid_endpoint( $endpoint ) || strlen( $raw_pub ) !== 65 || "\x04" !== $raw_pub[0] || strlen( self::unb64u( $auth ) ) !== 16 ) {
			return new \WP_Error( 'editorialos_push', __( 'This browser subscription is not valid.', 'sumcoders-newsroom' ), array( 'status' => 400 ) );
		}
		$topics = self::clean_topics( $req['topics'] );
		$city   = mb_substr( sanitize_title( (string) $req['city'] ), 0, 60 );
		$hash   = sha1( $endpoint );
		$t      = self::table();
		$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE ehash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$row    = array( 'endpoint' => $endpoint, 'ehash' => $hash, 'p256dh' => $p256dh, 'auth' => $auth, 'topics' => ',' . implode( ',', $topics ) . ',', 'city' => $city, 'fails' => 0 );
		if ( $exists ) {
			$wpdb->update( $t, $row, array( 'id' => $exists ) );
		} else {
			$wpdb->insert( $t, $row + array( 'created_at' => current_time( 'mysql', true ) ) );
		}
		return array( 'ok' => true, 'topics' => $topics );
	}

	public static function rest_unsubscribe( $req ) {
		global $wpdb;
		if ( self::limited( 'pushu', 30 ) ) {
			return new \WP_Error( 'editorialos_rate', __( 'Too many requests. Please try again later.', 'sumcoders-newsroom' ), array( 'status' => 429 ) );
		}
		$endpoint = esc_url_raw( (string) $req['endpoint'] );
		if ( $endpoint ) {
			$wpdb->delete( self::table(), array( 'ehash' => sha1( $endpoint ) ) );
		}
		return array( 'ok' => true );
	}

	/* ------------------------------------------------------------------ front end */

	public static function bell() {
		echo '<div class="fn-push" data-fn-push hidden>';
		echo '<button class="fn-iconbtn" type="button" aria-expanded="false" aria-controls="fn-push-panel" data-fn-push-toggle title="' . esc_attr__( 'Alerts', 'sumcoders-newsroom' ) . '"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/></svg><i class="fn-push__dot" data-fn-push-dot hidden></i><span class="screen-reader-text">' . esc_html__( 'Get alerts', 'sumcoders-newsroom' ) . '</span></button>';
		echo '<div class="fn-push__panel" id="fn-push-panel" role="dialog" aria-label="' . esc_attr__( 'News alerts', 'sumcoders-newsroom' ) . '" hidden>';
		echo '<p class="fn-push__title">' . esc_html__( 'Get news alerts', 'sumcoders-newsroom' ) . '</p>';
		echo '<p class="fn-push__text" data-fn-push-msg>' . esc_html__( 'We will notify you when big stories break. Choose what you want:', 'sumcoders-newsroom' ) . '</p>';
		echo '<fieldset class="fn-push__topics"><legend class="screen-reader-text">' . esc_html__( 'Alert topics', 'sumcoders-newsroom' ) . '</legend>';
		foreach ( self::TOPICS as $k => $label ) {
			printf( '<label><input type="checkbox" value="%1$s" data-fn-push-topic%2$s> %3$s</label>', esc_attr( $k ), 'breaking' === $k ? ' checked' : '', esc_html( 'city' === $k ? __( 'Your city', 'sumcoders-newsroom' ) : ( 'breaking' === $k ? __( 'Breaking news', 'sumcoders-newsroom' ) : __( 'Business & markets', 'sumcoders-newsroom' ) ) ) );
		}
		echo '</fieldset>';
		echo '<div class="fn-push__btns"><button type="button" class="fn-btn fn-btn--accent" data-fn-push-on>' . esc_html__( 'Turn on alerts', 'sumcoders-newsroom' ) . '</button><button type="button" class="fn-btn" data-fn-push-off hidden>' . esc_html__( 'Turn off', 'sumcoders-newsroom' ) . '</button></div>';
		echo '</div></div>';
	}

	public static function assets() {
		wp_enqueue_style( 'editorialos-app', EDITORIALOS_NEWSROOM_URL . 'assets/front/app.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		wp_enqueue_script( 'editorialos-push', EDITORIALOS_NEWSROOM_URL . 'assets/front/push.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
		wp_localize_script(
			'editorialos-push',
			'EditorialOSPush',
			array(
				'rest' => esc_url_raw( rest_url( 'editorialos/v1/push/' ) ),
				'key'  => self::public_key(),
				'sw'   => Pwa::sw_url(),
				'scope' => Pwa::scope(),
				'i18n' => array(
					'on'      => __( 'Alerts are on. You can change topics or turn them off here.', 'sumcoders-newsroom' ),
					'off'     => __( 'We will notify you when big stories break. Choose what you want:', 'sumcoders-newsroom' ),
					'blocked' => __( 'Notifications are blocked for this site in your browser settings.', 'sumcoders-newsroom' ),
					'error'   => __( 'Alerts could not be turned on. Please try again.', 'sumcoders-newsroom' ),
					'save'    => __( 'Save topics', 'sumcoders-newsroom' ),
					'turnOn'  => __( 'Turn on alerts', 'sumcoders-newsroom' ),
					'saved'   => __( 'Saved.', 'sumcoders-newsroom' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ sending */

	public static function jobs() {
		$j = get_option( self::JOBS, array() );
		return is_array( $j ) ? $j : array();
	}

	private static function save_jobs( array $jobs ) {
		uasort( $jobs, static fn( $a, $b ) => $b['created'] <=> $a['created'] );
		update_option( self::JOBS, array_slice( $jobs, 0, 50, true ), false );
	}

	/**
	 * Queue an alert. $topic: all|breaking|city|business. Returns the job id or a WP_Error.
	 */
	public static function queue( $title, $body, $url, $topic = 'all', $city = '', $post_id = 0, $source = 'manual' ) {
		if ( ! self::supported() || ! self::vapid() ) {
			return new \WP_Error( 'editorialos_push', 'This server cannot encrypt push messages (PHP OpenSSL with elliptic curves is needed).' );
		}
		$title = mb_substr( wp_strip_all_tags( (string) $title ), 0, 120 );
		if ( '' === $title ) {
			return new \WP_Error( 'editorialos_push', 'Give the alert a title.' );
		}
		$id   = substr( md5( uniqid( '', true ) ), 0, 12 );
		$jobs = self::jobs();
		$jobs[ $id ] = array(
			'id'      => $id,
			'title'   => $title,
			'body'    => mb_substr( wp_strip_all_tags( (string) $body ), 0, 240 ),
			'url'     => esc_url_raw( $url ? $url : home_url( '/' ) ),
			'topic'   => in_array( $topic, array_merge( array( 'all' ), array_keys( self::TOPICS ) ), true ) ? $topic : 'all',
			'city'    => sanitize_title( (string) $city ),
			'post'    => (int) $post_id,
			'source'  => $source,
			'by'      => get_current_user_id(),
			'state'   => 'queued',
			'cursor'  => 0,
			'sent'    => 0,
			'failed'  => 0,
			'removed' => 0,
			'created' => time(),
			'done'    => 0,
		);
		self::save_jobs( $jobs );
		if ( ! wp_next_scheduled( 'editorialos_push_run' ) ) {
			wp_schedule_single_event( time(), 'editorialos_push_run' );
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		return $id;
	}

	/** Process queued alerts for up to ~20 seconds; reschedules itself while work remains. */
	public static function run() {
		if ( get_transient( 'editorialos_push_lock' ) ) {
			return;
		}
		set_transient( 'editorialos_push_lock', 1, MINUTE_IN_SECONDS );
		$start = microtime( true );
		$more  = false;
		while ( microtime( true ) - $start < 20 ) {
			$jobs = self::jobs();
			$next = null;
			foreach ( array_reverse( $jobs, true ) as $id => $j ) { // oldest first
				if ( in_array( $j['state'], array( 'queued', 'sending' ), true ) ) {
					$next = $id;
					break;
				}
			}
			if ( ! $next ) {
				break;
			}
			$job  = $jobs[ $next ];
			$subs = self::page_of( $job );
			if ( $subs ) {
				$r = self::deliver( $job, $subs );
				$job['sent']    += $r[0];
				$job['failed']  += $r[1];
				$job['removed'] += $r[2];
				$job['cursor']   = (int) end( $subs )->id;
				$job['state']    = 'sending';
			}
			if ( count( $subs ) < self::BATCH ) {
				$job['state'] = 'done';
				$job['done']  = time();
			}
			$jobs          = self::jobs(); // re-read: a new alert may have been queued meanwhile
			$jobs[ $next ] = $job;
			self::save_jobs( $jobs );
			$more = 'done' !== $job['state'];
		}
		delete_transient( 'editorialos_push_lock' );
		foreach ( self::jobs() as $j ) {
			$more = $more || in_array( $j['state'], array( 'queued', 'sending' ), true );
		}
		if ( $more && ! wp_next_scheduled( 'editorialos_push_run' ) ) {
			wp_schedule_single_event( time() + 5, 'editorialos_push_run' );
		}
	}

	private static function page_of( array $job ) {
		global $wpdb;
		$t     = self::table();
		$where = $wpdb->prepare( 'id > %d AND fails < 5', $job['cursor'] );
		if ( 'all' !== $job['topic'] ) {
			$where .= $wpdb->prepare( ' AND topics LIKE %s', '%,' . $wpdb->esc_like( $job['topic'] ) . ',%' );
		}
		if ( 'city' === $job['topic'] && $job['city'] ) {
			$where .= $wpdb->prepare( ' AND city = %s', $job['city'] );
		}
		return $wpdb->get_results( "SELECT id, endpoint, p256dh, auth FROM $t WHERE $where ORDER BY id ASC LIMIT " . (int) self::BATCH ); // phpcs:ignore WordPress.DB.PreparedSQL -- $where built with prepare()
	}

	/** Send one alert to a page of subscriptions: [sent, failed, removed]. */
	private static function deliver( array $job, array $subs ) {
		global $wpdb;
		$payload = wp_json_encode(
			array(
				'title' => $job['title'],
				'body'  => $job['body'],
				'url'   => $job['url'],
				'icon'  => get_site_icon_url( 192 ),
				'tag'   => 'fn-' . $job['id'],
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		$urgent  = in_array( $job['topic'], array( 'breaking', 'all' ), true ) ? 'high' : 'normal';
		$reqs    = array();
		foreach ( $subs as $s ) {
			$auth = self::auth_header( $s->endpoint );
			$body = $auth ? self::encrypt( $payload, $s->p256dh, $s->auth ) : '';
			if ( '' === $body ) {
				continue;
			}
			$reqs[ (int) $s->id ] = array(
				'url'     => $s->endpoint,
				'type'    => 'POST',
				'data'    => $body,
				'headers' => array(
					'Authorization'    => $auth,
					'Content-Encoding' => 'aes128gcm',
					'Content-Type'     => 'application/octet-stream',
					'TTL'              => (string) ( 'high' === $urgent ? 6 * HOUR_IN_SECONDS : DAY_IN_SECONDS ),
					'Urgency'          => $urgent,
				),
			);
		}
		$sent    = 0;
		$failed  = count( $subs ) - count( $reqs );
		$removed = 0;
		$t       = self::table();
		foreach ( array_chunk( $reqs, self::PARALLEL, true ) as $chunk ) {
			foreach ( self::post_many( $chunk ) as $sid => $code ) {
				if ( $code >= 200 && $code < 300 ) {
					++$sent;
					$wpdb->update( $t, array( 'last_ok' => current_time( 'mysql', true ), 'fails' => 0 ), array( 'id' => $sid ) );
				} elseif ( 404 === $code || 410 === $code ) {
					++$removed;
					$wpdb->delete( $t, array( 'id' => $sid ) );
				} else {
					++$failed;
					$wpdb->query( $wpdb->prepare( "UPDATE $t SET fails = fails + 1 WHERE id = %d", $sid ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				}
			}
		}
		return array( $sent, $failed, $removed );
	}

	/** POST several requests in parallel when WordPress' Requests library allows it: [key => HTTP status, 0 = network error]. */
	private static function post_many( array $reqs ) {
		$out = array();
		if ( class_exists( '\\WpOrg\\Requests\\Requests' ) ) {
			try {
				$res = \WpOrg\Requests\Requests::request_multiple( $reqs, array( 'timeout' => 10, 'connect_timeout' => 5 ) );
				foreach ( $reqs as $k => $r ) {
					$out[ $k ] = isset( $res[ $k ] ) && $res[ $k ] instanceof \WpOrg\Requests\Response ? (int) $res[ $k ]->status_code : 0;
				}
				return $out;
			} catch ( \Throwable $e ) {
				$out = array();
			}
		}
		foreach ( $reqs as $k => $r ) {
			$res       = wp_remote_post( $r['url'], array( 'headers' => $r['headers'], 'body' => $r['data'], 'timeout' => 10 ) );
			$out[ $k ] = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ automatic breaking alerts */

	public static function on_publish( $new, $old, $post ) {
		if ( 'publish' === $new && 'publish' !== $old && in_array( $post->post_type, Content::story_types(), true ) ) {
			self::schedule_auto( $post->ID );
		}
	}

	public static function on_flag( $meta_id, $post_id, $key ) {
		if ( '_editorialos_breaking_at' === $key && 'publish' === get_post_status( $post_id ) ) {
			self::schedule_auto( (int) $post_id );
		}
	}

	private static function schedule_auto( $post_id ) {
		if ( Demo::$importing || ! Settings::get( 'push_auto', true ) || get_post_meta( $post_id, '_editorialos_pushed', true ) ) {
			return;
		}
		// Checked again when the event runs, after the editor's save has finished writing every flag.
		if ( ! wp_next_scheduled( 'editorialos_push_auto', array( (int) $post_id ) ) ) {
			wp_schedule_single_event( time() + 15, 'editorialos_push_auto', array( (int) $post_id ) );
		}
	}

	public static function auto_send( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || ! Content::meta( $post_id, 'breaking' ) || get_post_meta( $post_id, '_editorialos_pushed', true ) || get_post_meta( $post_id, '_editorialos_demo', true ) ) {
			return;
		}
		if ( (int) get_post_time( 'U', true, $post ) < time() - 2 * DAY_IN_SECONDS ) {
			return; // an old story re-flagged: send by hand if wanted
		}
		$sub = Content::meta( $post_id, 'subtitle' );
		$r   = self::queue( html_entity_decode( get_the_title( $post ), ENT_QUOTES ), $sub ? $sub : wp_trim_words( wp_strip_all_tags( $post->post_content ), 24, '…' ), get_permalink( $post ), 'breaking', '', $post_id, 'auto' );
		if ( ! is_wp_error( $r ) ) {
			update_post_meta( $post_id, '_editorialos_pushed', time() );
			Audit::log( 'push_auto', 'post ' . $post_id, get_the_title( $post ) );
			self::run(); // already inside WP-Cron: deliver now rather than on the next tick
		}
	}

	/* ------------------------------------------------------------------ stats & tidy */

	public static function counts() {
		global $wpdb;
		$t   = self::table();
		$out = array( 'all' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t" ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( array_keys( self::TOPICS ) as $k ) {
			$out[ $k ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE topics LIKE %s", '%,' . $k . ',%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return $out;
	}

	public static function cities() {
		global $wpdb;
		$t = self::table();
		return $wpdb->get_results( "SELECT city, COUNT(*) n FROM $t WHERE city <> '' AND topics LIKE '%,city,%' GROUP BY city ORDER BY n DESC LIMIT 30" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Drop subscriptions that keep failing, and nudge a stalled queue. */
	public static function prune() {
		global $wpdb;
		$t = self::table();
		$wpdb->query( "DELETE FROM $t WHERE fails >= 5" ); // phpcs:ignore WordPress.DB.PreparedSQL
		self::kick();
	}

	/** If an alert has waited over two minutes (WP-Cron not running), process a batch now. */
	public static function kick() {
		foreach ( self::jobs() as $j ) {
			if ( in_array( $j['state'], array( 'queued', 'sending' ), true ) && $j['created'] < time() - 2 * MINUTE_IN_SECONDS ) {
				self::run();
				return;
			}
		}
	}
}
