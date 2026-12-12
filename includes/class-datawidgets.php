<?php
/**
 * Data widgets: naira exchange rates (official feed + editor-entered parallel rates), fuel prices,
 * weather, football scores and tables, and editor-run election results.
 *
 * Feeds are fetched only from the server, on the hourly cron or a background single event when a copy
 * is stale — never while a page renders. The last good copy is kept in an option, so a failed fetch
 * never empties a widget.
 *
 * Shortcodes: [editorialos_fx] [editorialos_fuel] [editorialos_weather city=""] [editorialos_scores comp=""]
 *             [editorialos_table comp="PL" rows="10"] [editorialos_election id=""]
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Datawidgets {

	/** Cached feeds: source => option name. */
	const OPT = array(
		'fx'       => 'editorialos_data_fx',
		'weather'  => 'editorialos_data_weather',
		'football' => 'editorialos_data_football',
	);

	/** How old a copy may get before a background refresh is queued (seconds). */
	const TTL = array(
		'fx'       => 6 * HOUR_IN_SECONDS,
		'weather'  => HOUR_IN_SECONDS,
		'football' => 15 * MINUTE_IN_SECONDS,
	);

	const PARALLEL  = 'editorialos_data_parallel';
	const FUEL      = 'editorialos_data_fuel';
	const ELECTIONS = 'editorialos_data_elections';

	/** Note on market-strip rows this module writes; editor rows never carry it. */
	const MARKER = 'Official rate';

	const FUELS = array(
		'pms' => 'Petrol (PMS), ₦/litre',
		'ago' => 'Diesel (AGO), ₦/litre',
		'dpk' => 'Kerosene (DPK), ₦/litre',
		'lpg' => 'Cooking gas (LPG), ₦/kg',
	);

	const CURRENCY_NAMES = array(
		'USD' => 'US dollar',
		'GBP' => 'British pound',
		'EUR' => 'Euro',
		'CNY' => 'Chinese yuan',
		'JPY' => 'Japanese yen',
		'ZAR' => 'South African rand',
		'GHS' => 'Ghanaian cedi',
		'XOF' => 'CFA franc (BCEAO)',
		'CAD' => 'Canadian dollar',
		'AED' => 'UAE dirham',
		'SAR' => 'Saudi riyal',
		'INR' => 'Indian rupee',
		'CHF' => 'Swiss franc',
		'KES' => 'Kenyan shilling',
	);

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_group_cap', static fn( $cap, $group ) => 'data' === $group ? 'editorialos_manage_data' : $cap, 10, 2 );
		add_filter(
			'editorialos_admin_pages',
			static fn( $p ) => $p + array( 'editorialos-data' => array( 'Data widgets', 'editorialos_manage_data', 'Pages_Data::render', 'data', 'site', 'chart-bar' ) )
		);

		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'editorialos_hourly', array( __CLASS__, 'cron' ) );
		add_action( 'editorialos_data_refresh', array( __CLASS__, 'refresh' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'widgets_init', array( __CLASS__, 'widgets' ) );
		add_action( 'editorialos_header_tools', array( __CLASS__, 'chip' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'front_assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );

		add_action( 'admin_post_editorialos_data_refresh', array( __CLASS__, 'handle_refresh' ) );
		add_action( 'admin_post_editorialos_data_parallel', array( __CLASS__, 'handle_parallel' ) );
		add_action( 'admin_post_editorialos_data_fuel', array( __CLASS__, 'handle_fuel' ) );
		add_action( 'admin_post_editorialos_data_election', array( __CLASS__, 'handle_election' ) );
		add_action( 'admin_post_editorialos_data_election_delete', array( __CLASS__, 'handle_election_delete' ) );
	}

	public static function schema( $s ) {
		return $s + array(
			'data_fx_on'         => array( 'bool', false, 'data', 'Fetch official exchange rates from ExchangeRate-API (open.er-api.com). Off until you switch it on.' ),
			'data_weather_on'    => array( 'bool', false, 'data', 'Fetch weather from Open-Meteo (sends the city coordinates below). Off until you switch it on.' ),
			'data_fx_codes'      => array( 'text', 'USD,GBP,EUR,CNY', 'data', 'Currencies against the naira (ISO codes, comma-separated)' ),
			'data_fx_strip'      => array( 'bool', false, 'data', 'Also show the official rates in the market strip (your own market rows are kept)' ),
			'data_weather_cities' => array( 'textarea', "Lagos|6.4541|3.3947\nAbuja|9.0765|7.3986\nPort Harcourt|4.8156|7.0498\nKano|12.0022|8.5920\nIbadan|7.3775|3.9470", 'data', 'Weather cities, one per line: Name|latitude|longitude' ),
			'data_weather_chip'  => array( 'bool', false, 'data', 'Show a small weather chip in the masthead' ),
			'data_weather_chip_city' => array( 'text', 'Lagos', 'data', 'City for the masthead chip' ),
			'data_fd_key'        => array( 'secret', '', 'data', 'football-data.org API token (free account)' ),
			'data_fd_comps'      => array( 'text', 'PL,CL', 'data', 'Competitions (football-data.org codes, comma-separated, e.g. PL, CL, PD, SA, BL1, FL1, ELC, WC)' ),
			'data_fd_days'       => array( 'int', 1, 'data', 'Fixtures: days ahead to include (0 = today only)' ),
		);
	}

	/* ------------------------------------------------------------------ Registration */

	public static function register() {
		wp_register_style( 'editorialos-data', EDITORIALOS_NEWSROOM_URL . 'assets/front/data.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		wp_register_script( 'editorialos-data', EDITORIALOS_NEWSROOM_URL . 'assets/front/data.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
		add_shortcode( 'editorialos_fx', static fn( $a ) => self::render_fx( (array) $a ) );
		add_shortcode( 'editorialos_fuel', static fn( $a ) => self::render_fuel( (array) $a ) );
		add_shortcode( 'editorialos_weather', static fn( $a ) => self::render_weather( (array) $a ) );
		add_shortcode( 'editorialos_scores', static fn( $a ) => self::render_scores( (array) $a ) );
		add_shortcode( 'editorialos_table', static fn( $a ) => self::render_table( (array) $a ) );
		add_shortcode( 'editorialos_election', static fn( $a ) => self::render_election( (array) $a ) );
	}

	public static function front_assets() {
		if ( Settings::get( 'data_weather_chip', false ) ) {
			wp_enqueue_style( 'editorialos-data' );
		}
		$post = is_singular() ? get_post() : null;
		if ( $post && preg_match( '/\[editorialos_(fx|fuel|weather|scores|table|election)\b/', (string) $post->post_content ) ) {
			wp_enqueue_style( 'editorialos-data' );
		}
		// Homepage sections (the homepage HTML may come from the fragment cache, so decide here) and sidebar widgets on stories.
		if ( is_front_page() || ( is_singular() && is_active_sidebar( 'article' ) ) ) {
			wp_enqueue_style( 'editorialos-data' );
		}
	}

	public static function admin_assets() {
		if ( isset( $_GET['page'] ) && 'editorialos-data' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_enqueue_style( 'editorialos-data', EDITORIALOS_NEWSROOM_URL . 'assets/front/data.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		}
	}

	public static function widgets() {
		register_widget( __NAMESPACE__ . '\\Widget_Data_Fx' );
		register_widget( __NAMESPACE__ . '\\Widget_Data_Weather' );
		register_widget( __NAMESPACE__ . '\\Widget_Data_Fuel' );
		register_widget( __NAMESPACE__ . '\\Widget_Data_Election' );
	}

	/* ------------------------------------------------------------------ Feed cache */

	/** @return array{data:mixed,at:int,error:string,tried:int} */
	public static function record( $source ) {
		$r = get_option( self::OPT[ $source ], array() );
		$r = is_array( $r ) ? $r : array();
		$r = wp_parse_args( $r, array( 'data' => null, 'at' => 0, 'error' => '', 'tried' => 0 ) );
		// Stale copy: queue a background refresh (at most every 5 minutes), never fetch during a page view.
		if ( time() - (int) $r['at'] > self::TTL[ $source ] && time() - (int) $r['tried'] > 5 * MINUTE_IN_SECONDS && self::configured( $source ) && ! wp_next_scheduled( 'editorialos_data_refresh', array( $source ) ) ) {
			wp_schedule_single_event( time() + 5, 'editorialos_data_refresh', array( $source ) );
		}
		return $r;
	}

	public static function configured( $source ) {
		if ( 'football' === $source ) {
			return '' !== (string) Settings::get( 'data_fd_key', '' );
		}
		if ( 'weather' === $source ) {
			return Settings::get( 'data_weather_on', false ) && self::cities();
		}
		return 'fx' === $source && Settings::get( 'data_fx_on', false );
	}

	public static function cron() {
		if ( class_exists( __NAMESPACE__ . '\\Demo' ) && Demo::$importing ) {
			return;
		}
		foreach ( array_keys( self::OPT ) as $source ) {
			$r = get_option( self::OPT[ $source ], array() );
			if ( self::configured( $source ) && time() - (int) ( $r['at'] ?? 0 ) > self::TTL[ $source ] - 120 ) {
				self::refresh( $source );
			}
		}
		if ( ! Settings::get( 'data_fx_strip', false ) ) {
			self::strip_sync( null ); // removes any automatic rows left from when it was on
		}
	}

	/** Fetch one feed now. @return true|string error */
	public static function refresh( $source ) {
		if ( ! isset( self::OPT[ $source ] ) ) {
			return 'Unknown source.';
		}
		if ( ! self::configured( $source ) ) {
			return 'This feed is switched off or not set up yet. Turn it on in its settings first.';
		}
		$old          = get_option( self::OPT[ $source ], array() );
		$old          = is_array( $old ) ? $old : array();
		$old['tried'] = time();
		update_option( self::OPT[ $source ], $old, false ); // marks the attempt first, so parallel page views don't queue more
		$res = call_user_func( array( __CLASS__, 'fetch_' . $source ), $old['data'] ?? null );
		if ( is_wp_error( $res ) ) {
			$old['error'] = $res->get_error_message();
			update_option( self::OPT[ $source ], $old, false );
			return $old['error'];
		}
		update_option( self::OPT[ $source ], array( 'data' => $res, 'at' => time(), 'error' => '', 'tried' => time() ), false );
		delete_transient( 'editorialos_data_html' );
		return true;
	}

	/** GET JSON with an 8 s timeout. @return array|\WP_Error */
	private static function get_json( $url, array $headers = array() ) {
		$r = wp_remote_get( $url, array( 'timeout' => 8, 'headers' => $headers + array( 'Accept' => 'application/json' ), 'user-agent' => 'SumcodersNewsroom/' . EDITORIALOS_NEWSROOM_VERSION . '; ' . home_url( '/' ) ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$j    = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( 200 !== $code ) {
			$msg = is_array( $j ) && ! empty( $j['message'] ) ? (string) $j['message'] : 'HTTP ' . $code;
			return new \WP_Error( 'editorialos_data', mb_substr( sanitize_text_field( $msg ), 0, 200 ) );
		}
		return is_array( $j ) ? $j : new \WP_Error( 'editorialos_data', 'The feed did not return JSON.' );
	}

	/* ------------------------------------------------------------------ FX */

	public static function codes() {
		$codes = array_filter( array_map( static fn( $c ) => strtoupper( preg_replace( '/[^A-Za-z]/', '', $c ) ), explode( ',', (string) Settings::get( 'data_fx_codes', 'USD,GBP,EUR,CNY' ) ) ), static fn( $c ) => 3 === strlen( $c ) && 'NGN' !== $c );
		return array_slice( array_values( array_unique( $codes ) ), 0, 12 );
	}

	public static function fetch_fx( $prev ) {
		$j = self::get_json( 'https://open.er-api.com/v6/latest/USD' );
		if ( is_wp_error( $j ) ) {
			return $j;
		}
		$rates = (array) ( $j['rates'] ?? array() );
		if ( 'success' !== ( $j['result'] ?? '' ) || empty( $rates['NGN'] ) ) {
			return new \WP_Error( 'editorialos_data', 'The exchange-rate feed did not include the naira.' );
		}
		$out = array();
		foreach ( self::codes() as $c ) {
			if ( empty( $rates[ $c ] ) ) {
				continue;
			}
			$ngn       = (float) $rates['NGN'] / (float) $rates[ $c ];
			$before    = is_array( $prev ) ? (float) ( $prev['rates'][ $c ]['ngn'] ?? 0 ) : 0;
			$out[ $c ] = array(
				'ngn'  => round( $ngn, 4 ),
				'prev' => $before && abs( $before - $ngn ) > 0.00001 ? $before : (float) ( $prev['rates'][ $c ]['prev'] ?? 0 ),
			);
		}
		if ( ! $out ) {
			return new \WP_Error( 'editorialos_data', 'None of the chosen currencies are in the feed.' );
		}
		$data = array(
			'rates'  => $out,
			'source' => 'exchangerate-api.com',
			'asof'   => (int) ( $j['time_last_update_unix'] ?? time() ),
		);
		if ( Settings::get( 'data_fx_strip', false ) ) {
			self::strip_sync( $data );
		}
		return $data;
	}

	/** Write (or, with null, remove) the automatic official-rate rows in the market strip. */
	private static function strip_sync( $data ) {
		$d      = Market::data();
		$editor = array_values( array_filter( $d['items'], static fn( $i ) => self::MARKER !== $i['note'] ) );
		if ( null === $data && count( $editor ) === count( $d['items'] ) ) {
			return;
		}
		$auto = array();
		foreach ( (array) ( $data['rates'] ?? array() ) as $c => $r ) {
			$chg    = $r['prev'] ? ( $r['ngn'] - $r['prev'] ) / $r['prev'] * 100 : 0;
			$auto[] = array(
				'label'  => $c . '/NGN',
				'value'  => '₦' . number_format( $r['ngn'], 2 ),
				'change' => $r['prev'] ? sprintf( '%+.2f%%', $chg ) : '',
				'dir'    => $r['prev'] ? ( $chg > 0.005 ? 'up' : ( $chg < -0.005 ? 'down' : 'flat' ) ) : 'flat',
				'note'   => self::MARKER,
				'group'  => 'fx',
				'ticker' => true,
			);
		}
		Market::save( array_merge( $auto, $editor ) );
		if ( class_exists( __NAMESPACE__ . '\\Cache' ) ) {
			Cache::bump();
		}
	}

	/** @return array code => [rate, at] */
	public static function parallel() {
		$p = get_option( self::PARALLEL, array() );
		return is_array( $p ) ? $p : array();
	}

	public static function render_fx( array $a = array() ) {
		$a    = shortcode_atts( array( 'title' => __( 'Naira exchange rates', 'sumcoders-newsroom' ) ), $a, 'editorialos_fx' );
		$rec  = self::record( 'fx' );
		$par  = self::parallel();
		$rows = '';
		foreach ( self::codes() as $c ) {
			$o = $rec['data']['rates'][ $c ] ?? null;
			$p = $par[ $c ] ?? null;
			if ( ! $o && empty( $p['rate'] ) ) {
				continue;
			}
			$chg = '';
			if ( $o && $o['prev'] ) {
				$pct = ( $o['ngn'] - $o['prev'] ) / $o['prev'] * 100;
				$chg = '<span class="fn-data__chg fn-data__chg--' . ( $pct > 0.005 ? 'up' : ( $pct < -0.005 ? 'down' : 'flat' ) ) . '">' . esc_html( sprintf( '%+.2f%%', $pct ) ) . '</span>';
			}
			$rows .= '<tr><th scope="row"><abbr title="' . esc_attr( self::CURRENCY_NAMES[ $c ] ?? $c ) . '">' . esc_html( $c ) . '</abbr></th>'
				. '<td>' . ( $o ? '₦' . esc_html( number_format_i18n( $o['ngn'], 2 ) ) . ' ' . $chg : '—' ) . '</td>'
				. '<td>' . ( ! empty( $p['rate'] ) ? '₦' . esc_html( number_format_i18n( (float) $p['rate'], 2 ) ) : '—' ) . '</td></tr>';
		}
		if ( '' === $rows ) {
			return '';
		}
		$par_at = $par ? max( array_map( static fn( $x ) => (int) ( $x['at'] ?? 0 ), $par ) ) : 0;
		$foot   = array();
		if ( $rec['at'] ) {
			/* translators: 1: source, 2: date */
			$foot[] = sprintf( __( 'Official: %1$s, %2$s', 'sumcoders-newsroom' ), $rec['data']['source'] ?? '', wp_date( 'j M, H:i', (int) ( $rec['data']['asof'] ?? $rec['at'] ) ) );
		}
		if ( $par_at ) {
			/* translators: %s: date */
			$foot[] = sprintf( __( 'Parallel market: entered by our desk, %s', 'sumcoders-newsroom' ), wp_date( 'j M, H:i', $par_at ) );
		}
		return self::wrap(
			'fx',
			$a['title'],
			'<table class="fn-data__table"><thead><tr><th scope="col">' . esc_html__( 'Currency', 'sumcoders-newsroom' ) . '</th><th scope="col">' . esc_html__( 'Official', 'sumcoders-newsroom' ) . '</th><th scope="col">' . esc_html__( 'Parallel (desk)', 'sumcoders-newsroom' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>',
			implode( ' · ', $foot )
		);
	}

	/* ------------------------------------------------------------------ Fuel */

	/** @return array{rows:array,date:string,source:string,updated:int} */
	public static function fuel() {
		$f = get_option( self::FUEL, array() );
		return wp_parse_args( is_array( $f ) ? $f : array(), array( 'rows' => array(), 'date' => '', 'source' => '', 'updated' => 0 ) );
	}

	public static function render_fuel( array $a = array() ) {
		$a = shortcode_atts( array( 'title' => __( 'Fuel prices', 'sumcoders-newsroom' ), 'place' => '' ), $a, 'editorialos_fuel' );
		$f = self::fuel();
		$rows = $f['rows'];
		if ( '' !== $a['place'] ) {
			$rows = array_filter( $rows, static fn( $r ) => 0 === strcasecmp( $r['place'], (string) $a['place'] ) );
		}
		if ( ! $rows ) {
			return '';
		}
		$cols = array_filter( array_keys( self::FUELS ), static fn( $k ) => (bool) array_filter( $rows, static fn( $r ) => '' !== (string) ( $r[ $k ] ?? '' ) ) );
		$head = '<th scope="col">' . esc_html__( 'Place', 'sumcoders-newsroom' ) . '</th>';
		foreach ( $cols as $k ) {
			$head .= '<th scope="col">' . esc_html( self::fuel_label( $k ) ) . '</th>';
		}
		$body = '';
		foreach ( $rows as $r ) {
			$body .= '<tr><th scope="row">' . esc_html( $r['place'] ) . '</th>';
			foreach ( $cols as $k ) {
				$body .= '<td>' . ( '' !== (string) ( $r[ $k ] ?? '' ) ? '₦' . esc_html( number_format_i18n( (float) $r[ $k ], 0 ) ) : '—' ) . '</td>';
			}
			$body .= '</tr>';
		}
		$foot = array();
		if ( $f['date'] ) {
			/* translators: %s: date */
			$foot[] = sprintf( __( 'Prices as of %s', 'sumcoders-newsroom' ), wp_date( 'j F Y', strtotime( $f['date'] . ' 12:00' ) ) );
		}
		if ( $f['source'] ) {
			/* translators: %s: source */
			$foot[] = sprintf( __( 'Source: %s', 'sumcoders-newsroom' ), $f['source'] );
		}
		return self::wrap( 'fuel', $a['title'], '<div class="fn-data__scroll"><table class="fn-data__table"><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>', implode( ' · ', $foot ) );
	}

	public static function fuel_label( $k ) {
		$l = array(
			'pms' => __( 'Petrol ₦/l', 'sumcoders-newsroom' ),
			'ago' => __( 'Diesel ₦/l', 'sumcoders-newsroom' ),
			'dpk' => __( 'Kerosene ₦/l', 'sumcoders-newsroom' ),
			'lpg' => __( 'Gas ₦/kg', 'sumcoders-newsroom' ),
		);
		return $l[ $k ] ?? $k;
	}

	/* ------------------------------------------------------------------ Weather */

	/** @return array of [name, lat, lon] */
	public static function cities() {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) Settings::get( 'data_weather_cities', '' ) ) as $line ) {
			$b = array_map( 'trim', explode( '|', $line ) );
			if ( 3 === count( $b ) && '' !== $b[0] && is_numeric( $b[1] ) && is_numeric( $b[2] ) && abs( (float) $b[1] ) <= 90 && abs( (float) $b[2] ) <= 180 ) {
				$out[] = array( mb_substr( sanitize_text_field( $b[0] ), 0, 40 ), round( (float) $b[1], 4 ), round( (float) $b[2], 4 ) );
			}
		}
		return array_slice( $out, 0, 12 );
	}

	public static function fetch_weather( $prev ) {
		$cities = self::cities();
		if ( ! $cities ) {
			return new \WP_Error( 'editorialos_data', 'No weather cities are set.' );
		}
		$url = add_query_arg(
			array(
				'latitude'      => implode( ',', array_column( $cities, 1 ) ),
				'longitude'     => implode( ',', array_column( $cities, 2 ) ),
				'current'       => 'temperature_2m,weather_code,is_day',
				'daily'         => 'temperature_2m_max,temperature_2m_min,precipitation_probability_max',
				'timezone'      => wp_timezone_string() && ! preg_match( '/^[+-]/', wp_timezone_string() ) ? wp_timezone_string() : 'auto',
				'forecast_days' => 1,
			),
			'https://api.open-meteo.com/v1/forecast'
		);
		$j = self::get_json( $url );
		if ( is_wp_error( $j ) ) {
			return $j;
		}
		$list = isset( $j['current'] ) ? array( $j ) : $j; // one city comes back as an object, several as a list
		$out  = array();
		foreach ( $cities as $i => $c ) {
			$w = $list[ $i ] ?? null;
			if ( ! is_array( $w ) || ! isset( $w['current']['temperature_2m'] ) ) {
				continue;
			}
			$out[] = array(
				'name' => $c[0],
				'temp' => round( (float) $w['current']['temperature_2m'] ),
				'code' => (int) ( $w['current']['weather_code'] ?? 0 ),
				'day'  => ! empty( $w['current']['is_day'] ),
				'max'  => isset( $w['daily']['temperature_2m_max'][0] ) ? round( (float) $w['daily']['temperature_2m_max'][0] ) : null,
				'min'  => isset( $w['daily']['temperature_2m_min'][0] ) ? round( (float) $w['daily']['temperature_2m_min'][0] ) : null,
				'rain' => isset( $w['daily']['precipitation_probability_max'][0] ) ? (int) $w['daily']['precipitation_probability_max'][0] : null,
			);
		}
		return $out ? $out : new \WP_Error( 'editorialos_data', 'The weather feed returned no cities.' );
	}

	/** WMO weather code → [text, icon]. */
	public static function wmo( $code, $day = true ) {
		$code = (int) $code;
		if ( 0 === $code ) {
			return array( __( 'Clear', 'sumcoders-newsroom' ), $day ? '☀️' : '🌙' );
		}
		if ( $code <= 2 ) {
			return array( 1 === $code ? __( 'Mainly clear', 'sumcoders-newsroom' ) : __( 'Partly cloudy', 'sumcoders-newsroom' ), $day ? '🌤️' : '☁️' );
		}
		if ( 3 === $code ) {
			return array( __( 'Overcast', 'sumcoders-newsroom' ), '☁️' );
		}
		if ( in_array( $code, array( 45, 48 ), true ) ) {
			return array( __( 'Fog or haze', 'sumcoders-newsroom' ), '🌫️' );
		}
		if ( $code >= 51 && $code <= 57 ) {
			return array( __( 'Drizzle', 'sumcoders-newsroom' ), '🌦️' );
		}
		if ( $code >= 61 && $code <= 67 ) {
			return array( __( 'Rain', 'sumcoders-newsroom' ), '🌧️' );
		}
		if ( $code >= 71 && $code <= 77 ) {
			return array( __( 'Snow', 'sumcoders-newsroom' ), '❄️' );
		}
		if ( $code >= 80 && $code <= 82 ) {
			return array( __( 'Showers', 'sumcoders-newsroom' ), '🌦️' );
		}
		if ( $code >= 95 ) {
			return array( __( 'Thunderstorms', 'sumcoders-newsroom' ), '⛈️' );
		}
		return array( __( 'Cloudy', 'sumcoders-newsroom' ), '☁️' );
	}

	public static function render_weather( array $a = array() ) {
		$a   = shortcode_atts( array( 'title' => __( 'Weather', 'sumcoders-newsroom' ), 'city' => '' ), $a, 'editorialos_weather' );
		$rec = self::record( 'weather' );
		$all = (array) $rec['data'];
		if ( '' !== $a['city'] ) {
			$all = array_filter( $all, static fn( $w ) => 0 === strcasecmp( $w['name'], (string) $a['city'] ) );
		}
		if ( ! $all ) {
			return '';
		}
		$out = '<ul class="fn-data__wx">';
		foreach ( $all as $w ) {
			list( $txt, $ico ) = self::wmo( $w['code'], $w['day'] );
			$out .= '<li><span class="fn-data__wx-ico" aria-hidden="true">' . esc_html( $ico ) . '</span><span class="fn-data__wx-city">' . esc_html( $w['name'] ) . '</span><strong class="fn-data__wx-temp">' . esc_html( $w['temp'] ) . '°</strong><span class="fn-data__wx-txt">' . esc_html( $txt ) . '</span>';
			$bits = array();
			if ( null !== $w['max'] && null !== $w['min'] ) {
				/* translators: 1: high, 2: low */
				$bits[] = sprintf( __( 'H %1$s° L %2$s°', 'sumcoders-newsroom' ), $w['max'], $w['min'] );
			}
			if ( null !== $w['rain'] ) {
				/* translators: %d: percent */
				$bits[] = sprintf( __( 'Rain %d%%', 'sumcoders-newsroom' ), $w['rain'] );
			}
			$out .= $bits ? '<span class="fn-data__wx-more">' . esc_html( implode( ' · ', $bits ) ) . '</span>' : '';
			$out .= '</li>';
		}
		$out .= '</ul>';
		/* translators: %s: time */
		return self::wrap( 'weather', $a['title'], $out, $rec['at'] ? sprintf( __( 'Open-Meteo, updated %s', 'sumcoders-newsroom' ), wp_date( 'H:i', $rec['at'] ) ) : '' );
	}

	/** Masthead chip (off by default). */
	public static function chip() {
		if ( ! Settings::get( 'data_weather_chip', false ) ) {
			return;
		}
		$city = (string) Settings::get( 'data_weather_chip_city', 'Lagos' );
		foreach ( (array) self::record( 'weather' )['data'] as $w ) {
			if ( 0 === strcasecmp( $w['name'], $city ) ) {
				list( $txt, $ico ) = self::wmo( $w['code'], $w['day'] );
				echo '<span class="fn-data-chip" title="' . esc_attr( $w['name'] . ': ' . $txt ) . '"><span aria-hidden="true">' . esc_html( $ico ) . '</span> ' . esc_html( $w['temp'] ) . '°<span class="screen-reader-text"> ' . esc_html( $w['name'] . ', ' . $txt ) . '</span></span>';
				return;
			}
		}
	}

	/* ------------------------------------------------------------------ Football */

	public static function comps() {
		$c = array_filter( array_map( static fn( $x ) => strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $x ) ), explode( ',', (string) Settings::get( 'data_fd_comps', 'PL,CL' ) ) ), static fn( $x ) => strlen( $x ) >= 2 && strlen( $x ) <= 4 );
		return array_slice( array_values( array_unique( $c ) ), 0, 5 );
	}

	public static function fetch_football( $prev ) {
		$key = (string) Settings::get( 'data_fd_key', '' );
		if ( '' === $key ) {
			return new \WP_Error( 'editorialos_data', 'Add a football-data.org token first.' );
		}
		$comps = self::comps();
		if ( ! $comps ) {
			return new \WP_Error( 'editorialos_data', 'Choose at least one competition.' );
		}
		$h     = array( 'X-Auth-Token' => $key );
		$tz    = wp_timezone();
		$from  = ( new \DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d' );
		$to    = ( new \DateTimeImmutable( 'now', $tz ) )->modify( '+' . min( 7, (int) Settings::get( 'data_fd_days', 1 ) ) . ' days' )->format( 'Y-m-d' );
		$j     = self::get_json( add_query_arg( array( 'competitions' => implode( ',', $comps ), 'dateFrom' => $from, 'dateTo' => $to ), 'https://api.football-data.org/v4/matches' ), $h );
		if ( is_wp_error( $j ) ) {
			return $j;
		}
		$matches = array();
		foreach ( (array) ( $j['matches'] ?? array() ) as $m ) {
			$matches[] = array(
				'comp'   => (string) ( $m['competition']['code'] ?? '' ),
				'cname'  => (string) ( $m['competition']['name'] ?? '' ),
				'utc'    => (string) ( $m['utcDate'] ?? '' ),
				'status' => (string) ( $m['status'] ?? '' ),
				'minute' => isset( $m['minute'] ) ? (string) $m['minute'] : '',
				'home'   => (string) ( $m['homeTeam']['shortName'] ?? ( $m['homeTeam']['name'] ?? '' ) ),
				'away'   => (string) ( $m['awayTeam']['shortName'] ?? ( $m['awayTeam']['name'] ?? '' ) ),
				'hs'     => $m['score']['fullTime']['home'] ?? null,
				'as'     => $m['score']['fullTime']['away'] ?? null,
			);
		}
		// Standings change slowly: refetch every 6 hours (the free tier allows 10 requests a minute).
		$tables    = is_array( $prev ) ? (array) ( $prev['tables'] ?? array() ) : array();
		$tables_at = is_array( $prev ) ? (int) ( $prev['tables_at'] ?? 0 ) : 0;
		if ( time() - $tables_at > 6 * HOUR_IN_SECONDS || array_diff( $comps, array_keys( $tables ) ) ) {
			$fresh = array();
			foreach ( $comps as $c ) {
				$s = self::get_json( 'https://api.football-data.org/v4/competitions/' . rawurlencode( $c ) . '/standings', $h );
				if ( is_wp_error( $s ) ) {
					if ( isset( $tables[ $c ] ) ) {
						$fresh[ $c ] = $tables[ $c ];
					}
					continue;
				}
				$rows = array();
				foreach ( (array) ( $s['standings'] ?? array() ) as $st ) {
					if ( 'TOTAL' !== ( $st['type'] ?? '' ) ) {
						continue;
					}
					foreach ( (array) ( $st['table'] ?? array() ) as $r ) {
						$rows[] = array(
							'pos' => (int) ( $r['position'] ?? 0 ),
							'team' => (string) ( $r['team']['shortName'] ?? ( $r['team']['name'] ?? '' ) ),
							'p'   => (int) ( $r['playedGames'] ?? 0 ),
							'w'   => (int) ( $r['won'] ?? 0 ),
							'd'   => (int) ( $r['draw'] ?? 0 ),
							'l'   => (int) ( $r['lost'] ?? 0 ),
							'gd'  => (int) ( $r['goalDifference'] ?? 0 ),
							'pts' => (int) ( $r['points'] ?? 0 ),
						);
					}
					break; // group-stage competitions have several TOTAL tables; the first is enough here
				}
				if ( $rows ) {
					$fresh[ $c ] = array( 'name' => (string) ( $s['competition']['name'] ?? $c ), 'rows' => $rows );
				}
			}
			$tables    = $fresh;
			$tables_at = time();
		}
		return array( 'matches' => $matches, 'tables' => $tables, 'tables_at' => $tables_at );
	}

	private static function status_text( array $m ) {
		switch ( $m['status'] ) {
			case 'IN_PLAY':
				return array( '' !== $m['minute'] ? $m['minute'] . '′' : __( 'Live', 'sumcoders-newsroom' ), 'live' );
			case 'PAUSED':
				return array( __( 'HT', 'sumcoders-newsroom' ), 'live' );
			case 'FINISHED':
			case 'AWARDED':
				return array( __( 'FT', 'sumcoders-newsroom' ), 'done' );
			case 'POSTPONED':
				return array( __( 'Postponed', 'sumcoders-newsroom' ), 'off' );
			case 'SUSPENDED':
				return array( __( 'Suspended', 'sumcoders-newsroom' ), 'off' );
			case 'CANCELLED':
				return array( __( 'Cancelled', 'sumcoders-newsroom' ), 'off' );
			default:
				$t = $m['utc'] ? strtotime( $m['utc'] ) : 0;
				return array( $t ? ( wp_date( 'Y-m-d', $t ) === wp_date( 'Y-m-d' ) ? wp_date( 'H:i', $t ) : wp_date( 'D H:i', $t ) ) : '', 'soon' );
		}
	}

	public static function render_scores( array $a = array() ) {
		$a = shortcode_atts( array( 'title' => __( 'Football', 'sumcoders-newsroom' ), 'comp' => '' ), $a, 'editorialos_scores' );
		if ( ! self::configured( 'football' ) ) {
			return '';
		}
		$rec = self::record( 'football' );
		$all = (array) ( $rec['data']['matches'] ?? array() );
		if ( '' !== $a['comp'] ) {
			$all = array_filter( $all, static fn( $m ) => strtoupper( (string) $a['comp'] ) === $m['comp'] );
		}
		if ( ! $all ) {
			return '';
		}
		$groups = array();
		foreach ( $all as $m ) {
			$groups[ $m['cname'] ][] = $m;
		}
		$out = '';
		foreach ( $groups as $name => $list ) {
			$out .= '<h4 class="fn-data__sub">' . esc_html( $name ) . '</h4><ul class="fn-data__matches">';
			foreach ( $list as $m ) {
				list( $st, $tone ) = self::status_text( $m );
				$score = null !== $m['hs'] && null !== $m['as'] ? (int) $m['hs'] . '–' . (int) $m['as'] : 'v';
				$out  .= '<li class="is-' . esc_attr( $tone ) . '"><span class="fn-data__st">' . esc_html( $st ) . '</span><span class="fn-data__home">' . esc_html( $m['home'] ) . '</span><strong class="fn-data__sc">' . esc_html( $score ) . '</strong><span class="fn-data__away">' . esc_html( $m['away'] ) . '</span></li>';
			}
			$out .= '</ul>';
		}
		/* translators: %s: time */
		return self::wrap( 'scores', $a['title'], $out, sprintf( __( 'Data: football-data.org, updated %s', 'sumcoders-newsroom' ), wp_date( 'H:i', (int) $rec['at'] ) ) );
	}

	public static function render_table( array $a = array() ) {
		$a = shortcode_atts( array( 'title' => '', 'comp' => 'PL', 'rows' => 10 ), $a, 'editorialos_table' );
		if ( ! self::configured( 'football' ) ) {
			return '';
		}
		$comp = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $a['comp'] ) );
		$t    = self::record( 'football' )['data']['tables'][ $comp ] ?? null;
		if ( ! $t || ! $t['rows'] ) {
			return '';
		}
		$body = '';
		foreach ( array_slice( $t['rows'], 0, max( 1, min( 30, (int) $a['rows'] ) ) ) as $r ) {
			$body .= '<tr><td>' . (int) $r['pos'] . '</td><th scope="row">' . esc_html( $r['team'] ) . '</th><td>' . (int) $r['p'] . '</td><td>' . (int) $r['w'] . '</td><td>' . (int) $r['d'] . '</td><td>' . (int) $r['l'] . '</td><td>' . esc_html( sprintf( '%+d', $r['gd'] ) ) . '</td><td><strong>' . (int) $r['pts'] . '</strong></td></tr>';
		}
		$head = '<tr><th scope="col">#</th><th scope="col">' . esc_html__( 'Team', 'sumcoders-newsroom' ) . '</th><th scope="col" title="' . esc_attr__( 'Played', 'sumcoders-newsroom' ) . '">P</th><th scope="col">W</th><th scope="col">D</th><th scope="col">L</th><th scope="col" title="' . esc_attr__( 'Goal difference', 'sumcoders-newsroom' ) . '">GD</th><th scope="col">' . esc_html__( 'Pts', 'sumcoders-newsroom' ) . '</th></tr>';
		return self::wrap( 'table', '' !== $a['title'] ? $a['title'] : $t['name'], '<div class="fn-data__scroll"><table class="fn-data__table fn-data__table--num"><thead>' . $head . '</thead><tbody>' . $body . '</tbody></table></div>', __( 'Data: football-data.org', 'sumcoders-newsroom' ) );
	}

	/* ------------------------------------------------------------------ Elections */

	/** @return array id => contest */
	public static function elections() {
		$e = get_option( self::ELECTIONS, array() );
		return is_array( $e ) ? $e : array();
	}

	public static function election( $id ) {
		$all = self::elections();
		return $all[ $id ] ?? null;
	}

	/** The results board itself (no wrapper), also returned by REST for the 60-second refresh. */
	public static function election_board( array $e ) {
		$rows = array_values( (array) $e['rows'] );
		usort( $rows, static fn( $x, $y ) => (int) $y['votes'] <=> (int) $x['votes'] );
		$sum = max( 1, array_sum( array_map( static fn( $r ) => (int) $r['votes'], $rows ) ) );
		$out = '<ul class="fn-data__bars">';
		foreach ( $rows as $i => $r ) {
			$pct  = round( 100 * (int) $r['votes'] / $sum, 1 );
			$col  = sanitize_hex_color( (string) $r['color'] );
			$out .= '<li' . ( 0 === $i && 'final' === $e['status'] ? ' class="is-winner"' : '' ) . '><span class="fn-data__bar-name">' . esc_html( $r['name'] ) . ( 0 === $i && 'final' === $e['status'] ? ' <span class="fn-data__win">✓ ' . esc_html__( 'Winner', 'sumcoders-newsroom' ) . '</span>' : '' ) . '</span><span class="fn-data__bar"><i style="width:' . esc_attr( (string) $pct ) . '%' . ( $col ? ';background:' . esc_attr( $col ) : '' ) . '"></i></span><span class="fn-data__bar-val">' . esc_html( number_format_i18n( (int) $r['votes'] ) ) . ' <small>' . esc_html( number_format_i18n( $pct, 1 ) ) . '%</small></span></li>';
		}
		$out  .= '</ul>';
		$meta  = array();
		if ( '' !== (string) $e['reporting'] ) {
			/* translators: 1: reporting, 2: total, 3: unit */
			$meta[] = sprintf( __( '%1$s of %2$s %3$s reporting', 'sumcoders-newsroom' ), $e['reporting'], '' !== (string) $e['total'] ? $e['total'] : '?', $e['unit'] ? $e['unit'] : __( 'units', 'sumcoders-newsroom' ) );
		}
		$meta[] = 'final' === $e['status'] ? __( 'Final result', 'sumcoders-newsroom' ) : __( 'Counting in progress', 'sumcoders-newsroom' );
		if ( $e['updated'] ) {
			/* translators: %s: date and time */
			$meta[] = sprintf( __( 'Updated %s', 'sumcoders-newsroom' ), wp_date( 'j M, H:i', (int) $e['updated'] ) );
		}
		$out .= '<p class="fn-data__meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>';
		if ( $e['note'] ) {
			$out .= '<p class="fn-data__note">' . esc_html( $e['note'] ) . '</p>';
		}
		return $out;
	}

	public static function render_election( array $a = array() ) {
		$a = shortcode_atts( array( 'id' => '', 'title' => '' ), $a, 'editorialos_election' );
		$id = sanitize_key( (string) $a['id'] );
		$e  = $id ? self::election( $id ) : null;
		if ( ! $e || ! $e['rows'] ) {
			return '';
		}
		wp_enqueue_script( 'editorialos-data' );
		$attrs = 'final' === $e['status'] ? '' : ' data-fn-election="' . esc_attr( rest_url( 'editorialos/v1/data/election/' . $id ) ) . '"';
		return self::wrap( 'election', '' !== $a['title'] ? $a['title'] : $e['title'], '<div class="fn-data__live"' . $attrs . ' aria-live="polite">' . self::election_board( $e ) . '</div>', '' );
	}

	/* ------------------------------------------------------------------ Shared */

	private static function wrap( $kind, $title, $inner, $foot ) {
		wp_enqueue_style( 'editorialos-data' );
		return '<section class="fn-data fn-data--' . esc_attr( $kind ) . '">'
			. ( '' !== (string) $title ? '<h3 class="fn-data__title">' . esc_html( $title ) . '</h3>' : '' )
			. $inner
			. ( '' !== (string) $foot ? '<p class="fn-data__foot">' . esc_html( $foot ) . '</p>' : '' )
			. '</section>';
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/data/election/(?P<id>[a-z0-9_-]+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function ( $req ) {
					$id  = sanitize_key( (string) $req['id'] );
					$key = 'editorialos_elec_' . $id;
					$hit = get_transient( $key );
					if ( false === $hit ) {
						$e   = self::election( $id );
						$hit = $e ? array( 'html' => self::election_board( $e ), 'final' => 'final' === $e['status'], 'updated' => (int) $e['updated'] ) : array();
						set_transient( $key, $hit, 30 );
					}
					if ( ! $hit ) {
						return new \WP_Error( 'editorialos_not_found', 'No such results board.', array( 'status' => 404 ) );
					}
					$res = new \WP_REST_Response( $hit );
					$res->header( 'Cache-Control', 'public, max-age=30' );
					return $res;
				},
			)
		);
	}

	/* ------------------------------------------------------------------ Admin actions */

	private static function need( $nonce ) {
		check_admin_referer( $nonce );
		if ( ! current_user_can( 'editorialos_manage_data' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
	}

	private static function back( $tab, array $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'editorialos-data', 'tab' => $tab ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- every handler below starts with self::need(), which checks the nonce and capability

	public static function handle_refresh() {
		self::need( 'editorialos_data_refresh' );
		$src = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
		$tab = 'football' === $src ? 'football' : ( 'weather' === $src ? 'weather' : 'fx' );
		if ( ! isset( self::OPT[ $src ] ) ) {
			self::back( 'fx' );
		}
		if ( ! self::configured( $src ) ) {
			Admin\Admin::toast( 'error', 'football' === $src ? 'Add a football-data.org token first.' : 'Add at least one city first.' );
			self::back( $tab );
		}
		$r = self::refresh( $src );
		Admin\Admin::toast( true === $r ? 'success' : 'error', true === $r ? 'Refreshed.' : 'The refresh failed: ' . $r . ' The last good copy is still shown.' );
		self::back( $tab );
	}

	public static function handle_parallel() {
		self::need( 'editorialos_data_parallel' );
		$in  = isset( $_POST['rate'] ) && is_array( $_POST['rate'] ) ? wp_unslash( $_POST['rate'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- numbers parsed below
		$old = self::parallel();
		$new = array();
		foreach ( self::codes() as $c ) {
			$v = isset( $in[ $c ] ) ? (float) str_replace( array( ',', '₦', ' ' ), '', (string) $in[ $c ] ) : 0;
			if ( $v > 0 ) {
				$new[ $c ] = array( 'rate' => round( $v, 2 ), 'at' => isset( $old[ $c ] ) && abs( (float) $old[ $c ]['rate'] - $v ) < 0.001 ? (int) $old[ $c ]['at'] : time() );
			}
		}
		update_option( self::PARALLEL, $new, false );
		Audit::log( 'data_parallel_saved', 'fx', implode( ', ', array_map( static fn( $c, $r ) => $c . ' ' . $r['rate'], array_keys( $new ), $new ) ) );
		Admin\Admin::toast( 'success', 'Parallel-market rates saved.' );
		self::back( 'fx' );
	}

	public static function handle_fuel() {
		self::need( 'editorialos_data_fuel' );
		$rows   = isset( $_POST['fuel'] ) && is_array( $_POST['fuel'] ) ? wp_unslash( $_POST['fuel'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field sanitised below
		$clean  = array();
		$num    = static function ( $v ) {
			$v = str_replace( array( ',', '₦', ' ' ), '', (string) $v );
			return is_numeric( $v ) && (float) $v > 0 ? (string) round( (float) $v, 2 ) : '';
		};
		foreach ( $rows as $r ) {
			$place = mb_substr( sanitize_text_field( (string) ( $r['place'] ?? '' ) ), 0, 40 );
			if ( '' === $place ) {
				continue;
			}
			$row = array( 'place' => $place );
			foreach ( array_keys( self::FUELS ) as $k ) {
				$row[ $k ] = $num( $r[ $k ] ?? '' );
			}
			$clean[] = $row;
			if ( count( $clean ) >= 60 ) {
				break;
			}
		}
		$date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
		update_option(
			self::FUEL,
			array(
				'rows'    => $clean,
				'date'    => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : wp_date( 'Y-m-d' ),
				'source'  => isset( $_POST['source'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['source'] ) ), 0, 120 ) : '',
				'updated' => time(),
			),
			false
		);
		Audit::log( 'data_fuel_saved', 'fuel', count( $clean ) . ' places' );
		Admin\Admin::toast( 'success', 'Fuel prices saved.' );
		self::back( 'fuel' );
	}

	public static function handle_election() {
		self::need( 'editorialos_data_election' );
		$all  = self::elections();
		$id   = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$title = isset( $_POST['title'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['title'] ) ), 0, 140 ) : '';
		if ( '' === $title ) {
			Admin\Admin::toast( 'error', 'Give the contest a title.' );
			self::back( 'elections', $id ? array( 'edit' => $id ) : array() );
		}
		if ( ! $id || ! isset( $all[ $id ] ) ) {
			$base = substr( sanitize_key( sanitize_title( $title ) ), 0, 40 );
			$base = $base ? $base : 'contest';
			$id   = $base;
			for ( $n = 2; isset( $all[ $id ] ); $n++ ) {
				$id = $base . '-' . $n;
			}
		}
		$rows = array();
		$raw  = isset( $_POST['rows'] ) ? sanitize_textarea_field( wp_unslash( $_POST['rows'] ) ) : '';
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$b = array_map( 'trim', explode( '|', $line ) );
			if ( '' === ( $b[0] ?? '' ) ) {
				continue;
			}
			$color  = sanitize_hex_color( $b[1] ?? '' );
			$votes  = $b[2] ?? ( $color ? '0' : ( $b[1] ?? '0' ) );
			$rows[] = array( 'name' => mb_substr( $b[0], 0, 60 ), 'color' => $color ? $color : '', 'votes' => absint( preg_replace( '/[^0-9]/', '', (string) $votes ) ) );
			if ( count( $rows ) >= 40 ) {
				break;
			}
		}
		$txt         = static fn( $k, $max ) => isset( $_POST[ $k ] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ), 0, $max ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in need()
		$all[ $id ] = array(
			'title'     => $title,
			'unit'      => $txt( 'unit', 30 ),
			'reporting' => $txt( 'reporting', 10 ),
			'total'     => $txt( 'total', 10 ),
			'note'      => $txt( 'note', 200 ),
			'status'    => isset( $_POST['status'] ) && 'final' === $_POST['status'] ? 'final' : 'counting',
			'rows'      => $rows,
			'updated'   => time(),
		);
		update_option( self::ELECTIONS, $all, false );
		delete_transient( 'editorialos_elec_' . $id );
		Audit::log( 'data_election_saved', $id, $title );
		Admin\Admin::toast( 'success', 'Results saved. Readers’ pages refresh within a minute.' );
		self::back( 'elections', array( 'edit' => $id ) );
	}

	public static function handle_election_delete() {
		self::need( 'editorialos_data_election_delete' );
		$id  = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$all = self::elections();
		if ( isset( $all[ $id ] ) ) {
			Audit::log( 'data_election_deleted', $id, $all[ $id ]['title'] );
			unset( $all[ $id ] );
			update_option( self::ELECTIONS, $all, false );
			delete_transient( 'editorialos_elec_' . $id );
			Admin\Admin::toast( 'success', 'Results board deleted. Shortcodes using it now show nothing.' );
		}
		self::back( 'elections' );
	}
	// phpcs:enable
}

/* ---------------------------------------------------------------------- Sidebar widgets */

/** Shared form/update for the data widgets. */
abstract class Widget_Data_Base extends \WP_Widget {

	/** @var array field => [label, default] */
	protected $fields = array( 'title' => array( 'Title', '' ) );

	public function form( $instance ) {
		foreach ( $this->fields as $k => $def ) {
			$val = $instance[ $k ] ?? $def[1];
			printf( '<p><label for="%1$s">%2$s</label><input class="widefat" id="%1$s" name="%3$s" type="text" value="%4$s"></p>', esc_attr( $this->get_field_id( $k ) ), esc_html( $def[0] ), esc_attr( $this->get_field_name( $k ) ), esc_attr( (string) $val ) );
		}
		return '';
	}

	public function update( $new, $old ) {
		$out = array();
		foreach ( array_keys( $this->fields ) as $k ) {
			$out[ $k ] = sanitize_text_field( (string) ( $new[ $k ] ?? '' ) );
		}
		return $out;
	}

	abstract protected function body( array $instance );

	public function widget( $args, $instance ) {
		$html = $this->body( (array) $instance );
		if ( '' === $html ) {
			return;
		}
		echo $args['before_widget'] . $html . $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput -- widget wrappers from the theme; body escaped in Datawidgets
	}
}

final class Widget_Data_Fx extends Widget_Data_Base {
	public function __construct() {
		parent::__construct( 'editorialos_fx', 'Sumcoders Newsroom: Naira exchange rates', array( 'description' => 'Official and parallel-market naira rates.' ) );
		$this->fields = array( 'title' => array( 'Title', 'Naira exchange rates' ) );
	}
	protected function body( array $i ) {
		return Datawidgets::render_fx( array( 'title' => $i['title'] ?? '' ) );
	}
}

final class Widget_Data_Weather extends Widget_Data_Base {
	public function __construct() {
		parent::__construct( 'editorialos_weather', 'Sumcoders Newsroom: Weather', array( 'description' => 'Current weather for your cities.' ) );
		$this->fields = array( 'title' => array( 'Title', 'Weather' ), 'city' => array( 'One city only (blank: all)', '' ) );
	}
	protected function body( array $i ) {
		return Datawidgets::render_weather( array( 'title' => $i['title'] ?? '', 'city' => $i['city'] ?? '' ) );
	}
}

final class Widget_Data_Fuel extends Widget_Data_Base {
	public function __construct() {
		parent::__construct( 'editorialos_fuel', 'Sumcoders Newsroom: Fuel prices', array( 'description' => 'Fuel prices entered by the desk.' ) );
		$this->fields = array( 'title' => array( 'Title', 'Fuel prices' ), 'place' => array( 'One place only (blank: all)', '' ) );
	}
	protected function body( array $i ) {
		return Datawidgets::render_fuel( array( 'title' => $i['title'] ?? '', 'place' => $i['place'] ?? '' ) );
	}
}

final class Widget_Data_Election extends Widget_Data_Base {
	public function __construct() {
		parent::__construct( 'editorialos_election', 'Sumcoders Newsroom: Election results', array( 'description' => 'A results board from Sumcoders Newsroom › Data widgets.' ) );
		$this->fields = array( 'title' => array( 'Title (blank: the contest title)', '' ), 'id' => array( 'Contest ID', '' ) );
	}

	public function form( $instance ) {
		$id = (string) ( $instance['id'] ?? '' );
		printf( '<p><label for="%1$s">Title (blank: the contest title)</label><input class="widefat" id="%1$s" name="%2$s" type="text" value="%3$s"></p>', esc_attr( $this->get_field_id( 'title' ) ), esc_attr( $this->get_field_name( 'title' ) ), esc_attr( (string) ( $instance['title'] ?? '' ) ) );
		printf( '<p><label for="%1$s">Contest</label><select class="widefat" id="%1$s" name="%2$s"><option value="">—</option>', esc_attr( $this->get_field_id( 'id' ) ), esc_attr( $this->get_field_name( 'id' ) ) );
		foreach ( Datawidgets::elections() as $k => $e ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $id, $k, false ), esc_html( $e['title'] ) );
		}
		echo '</select></p>';
		return '';
	}

	protected function body( array $i ) {
		return Datawidgets::render_election( array( 'id' => $i['id'] ?? '', 'title' => $i['title'] ?? '' ) );
	}
}
