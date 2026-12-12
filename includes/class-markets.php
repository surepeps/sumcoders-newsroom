<?php
/**
 * Markets: daily history of the market rows (for sparklines and charts), the /markets/ page (movers,
 * group tabs, charts, currency converter, latest reports), richer market reports (outlook, key
 * takeaways, key figures frozen at publication) and their templates.
 *
 * Templates (theme override: editorialos/<name>): markets-page.php, market-report-single.php,
 * market-reports-archive.php. Shortcodes: [editorialos_markets group="fx,commodities"],
 * [editorialos_movers count="4"], [editorialos_market_chart item="USD/NGN" days="90"].
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Markets {

	const CPT          = 'editorialos_mreport';
	const RULES        = 1;
	const OUTLOOKS     = array(
		'bullish' => 'Bullish',
		'bearish' => 'Bearish',
		'mixed'   => 'Mixed',
		'neutral' => 'Steady',
	);

	public static function init() {
		add_filter( 'editorialos_tables', static fn( $t ) => $t + array( 'mhist' => self::table() ) );
		add_action( 'editorialos_migrate', array( __CLASS__, 'migrate' ) );
		add_action( 'editorialos_market_saved', array( __CLASS__, 'record' ) );
		add_action( 'editorialos_daily', array( __CLASS__, 'record' ) );
		add_action( 'init', array( __CLASS__, 'rules' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( 'editorialos_markets' ) ) );
		add_filter( 'template_include', array( __CLASS__, 'template' ), 55 );
		add_filter( 'document_title_parts', array( __CLASS__, 'title' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'add_meta_boxes_' . self::CPT, array( __CLASS__, 'box' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'box_save' ), 10, 2 );
		add_shortcode( 'editorialos_markets', array( __CLASS__, 'sc_markets' ) );
		add_shortcode( 'editorialos_movers', array( __CLASS__, 'sc_movers' ) );
		add_shortcode( 'editorialos_market_chart', array( __CLASS__, 'sc_chart' ) );
	}

	public static function table() {
		return $GLOBALS['wpdb']->prefix . 'editorialos_market_history';
	}

	public static function migrate( $c ) {
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
  day date NOT NULL,
  ikey varchar(90) NOT NULL,
  value double NOT NULL,
  PRIMARY KEY  (day,ikey),
  KEY ikey (ikey,day)
) $c;"
		);
	}

	/* ================================================================ Numbers and history */

	public static function key( array $i ) {
		return substr( sanitize_title( $i['group'] . '-' . $i['label'] ), 0, 90 );
	}

	/** First number in a display value ("₦1,540.20", "13.75%", "$82.4") or null. */
	public static function num( $s ) {
		$s = str_replace( array( ',', ' ', "\u{00A0}", '−' ), array( '', '', '', '-' ), (string) $s );
		return preg_match( '/-?\d+(?:\.\d+)?/', $s, $m ) ? (float) $m[0] : null;
	}

	/** Percentage change of an item, from its change text (or its history), or null. */
	public static function pct( array $i ) {
		$c = trim( (string) $i['change'] );
		$n = self::num( $c );
		if ( null !== $n ) {
			if ( str_contains( $c, '%' ) ) {
				return 'down' === $i['dir'] && $n > 0 ? -$n : $n;
			}
			$v = self::num( $i['value'] );
			if ( null !== $v && abs( $v - $n ) > 0.000001 ) {
				$n = 'down' === $i['dir'] && $n > 0 ? -$n : $n;
				return $n / ( $v - $n ) * 100;
			}
		}
		return null;
	}

	/** Store today's value of every numeric row (one value per item per day). */
	public static function record() {
		global $wpdb;
		$day = wp_date( 'Y-m-d' );
		foreach ( Market::items() as $i ) {
			$v = self::num( $i['value'] );
			if ( null === $v || 'city' === $i['group'] ) {
				continue;
			}
			$wpdb->replace( self::table(), array( 'day' => $day, 'ikey' => self::key( $i ), 'value' => $v ), array( '%s', '%s', '%f' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_cache_set( 'ver', microtime( true ), 'editorialos_markets' );
	}

	/** History of every item for the last $days days: ikey => [day => value]. */
	public static function history( $days = 90, $until = '' ) {
		global $wpdb;
		$until = $until ? $until : wp_date( 'Y-m-d' );
		$ck    = 'hist-' . $days . '-' . $until . '-' . (string) wp_cache_get( 'ver', 'editorialos_markets' );
		$out   = wp_cache_get( $ck, 'editorialos_markets' );
		if ( is_array( $out ) ) {
			return $out;
		}
		$from = gmdate( 'Y-m-d', strtotime( $until . ' -' . (int) $days . ' days' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, ikey, value FROM ' . self::table() . ' WHERE day > %s AND day <= %s ORDER BY day', $from, $until ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- table name is ours
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r->ikey ][ $r->day ] = (float) $r->value;
		}
		wp_cache_set( $ck, $out, 'editorialos_markets', 600 );
		return $out;
	}

	/** Items enriched for display: key, pct, series (last 90 days), low/high. */
	public static function rows( $groups = null, $until = '' ) {
		$hist = self::history( 90, $until );
		$out  = array();
		foreach ( Market::items( $groups ) as $i ) {
			$k      = self::key( $i );
			$series = $hist[ $k ] ?? array();
			$v      = self::num( $i['value'] );
			if ( null !== $v && 'city' !== $i['group'] && ! $until ) {
				$series[ wp_date( 'Y-m-d' ) ] = $v;
			}
			$i['key']    = $k;
			$i['pct']    = self::pct( $i );
			$i['series'] = $series;
			$i['low']    = $series ? min( $series ) : null;
			$i['high']   = $series ? max( $series ) : null;
			$out[]       = $i;
		}
		return $out;
	}

	/** Biggest gainers and losers: ['up' => rows, 'down' => rows]. */
	public static function movers( $count = 4 ) {
		$rows = array_values( array_filter( self::rows(), static fn( $r ) => null !== $r['pct'] && 'city' !== $r['group'] ) );
		usort( $rows, static fn( $a, $b ) => $b['pct'] <=> $a['pct'] );
		$up   = array_values( array_filter( $rows, static fn( $r ) => $r['pct'] > 0 ) );
		$down = array_reverse( array_values( array_filter( $rows, static fn( $r ) => $r['pct'] < 0 ) ) );
		return array( 'up' => array_slice( $up, 0, $count ), 'down' => array_slice( $down, 0, $count ) );
	}

	/* ================================================================ SVG charts */

	/** Tiny line chart. */
	public static function spark( array $series, $dir = 'flat', $w = 110, $h = 32 ) {
		$vals = array_values( $series );
		if ( count( $vals ) < 2 ) {
			return '<span class="fnm-spark fnm-spark--none" aria-hidden="true"></span>';
		}
		$min = min( $vals );
		$max = max( $vals );
		$rng = $max - $min ? $max - $min : 1;
		$n   = count( $vals ) - 1;
		$pts = array();
		foreach ( $vals as $k => $v ) {
			$pts[] = round( $k / $n * $w, 1 ) . ',' . round( $h - 2 - ( $v - $min ) / $rng * ( $h - 4 ), 1 );
		}
		$trend = end( $vals ) > reset( $vals ) ? 'up' : ( end( $vals ) < reset( $vals ) ? 'down' : 'flat' );
		return '<svg class="fnm-spark fnm--' . esc_attr( $trend ) . '" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" aria-hidden="true" focusable="false"><polyline fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" stroke-linecap="round" points="' . esc_attr( implode( ' ', $pts ) ) . '"/></svg>';
	}

	/** Large chart with axis labels; the data travels in data-series for the hover tooltip. */
	public static function chart( array $series, $label, $w = 720, $h = 240 ) {
		if ( count( $series ) < 2 ) {
			return '<p class="fnm-chart__empty">' . esc_html__( 'The chart fills in as daily values are recorded.', 'sumcoders-newsroom' ) . '</p>';
		}
		$days = array_keys( $series );
		$vals = array_values( $series );
		$min  = min( $vals );
		$max  = max( $vals );
		$pad  = ( $max - $min ) * 0.08;
		$min -= $pad;
		$max += $pad;
		$rng  = $max - $min ? $max - $min : 1;
		$n    = count( $vals ) - 1;
		$l    = 4;
		$r    = 56;
		$t    = 10;
		$b    = 24;
		$pw   = $w - $l - $r;
		$ph   = $h - $t - $b;
		$pts  = array();
		foreach ( $vals as $k => $v ) {
			$pts[] = round( $l + $k / $n * $pw, 1 ) . ',' . round( $t + $ph - ( $v - $min ) / $rng * $ph, 1 );
		}
		$trend = end( $vals ) >= reset( $vals ) ? 'up' : 'down';
		$grid  = '';
		for ( $g = 0; $g <= 3; $g++ ) {
			$y     = round( $t + $ph * $g / 3, 1 );
			$val   = $max - $rng * $g / 3;
			$grid .= '<line x1="' . $l . '" x2="' . ( $l + $pw ) . '" y1="' . $y . '" y2="' . $y . '" class="fnm-chart__grid"/><text x="' . ( $w - 4 ) . '" y="' . ( $y + 4 ) . '" text-anchor="end" class="fnm-chart__axis">' . esc_html( self::fmt( $val ) ) . '</text>';
		}
		$x_labels = '<text x="' . $l . '" y="' . ( $h - 6 ) . '" class="fnm-chart__axis">' . esc_html( wp_date( 'j M', strtotime( $days[0] . ' 12:00' ) ) ) . '</text><text x="' . ( $l + $pw ) . '" y="' . ( $h - 6 ) . '" text-anchor="end" class="fnm-chart__axis">' . esc_html( wp_date( 'j M', strtotime( end( $days ) . ' 12:00' ) ) ) . '</text>';
		$area     = 'M' . $l . ',' . ( $t + $ph ) . ' L' . implode( ' L', $pts ) . ' L' . ( $l + $pw ) . ',' . ( $t + $ph ) . ' Z';
		$data     = array();
		foreach ( $series as $d => $v ) {
			$data[] = array( wp_date( 'j M Y', strtotime( $d . ' 12:00' ) ), self::fmt( $v ) );
		}
		return '<figure class="fnm-chart fnm--' . $trend . '" data-fnm-chart data-series="' . esc_attr( wp_json_encode( $data ) ) . '" data-geom="' . esc_attr( wp_json_encode( array( $l, $pw, $w ) ) ) . '"><svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . esc_attr( $label ) . '" preserveAspectRatio="none">' . $grid . '<path d="' . esc_attr( $area ) . '" class="fnm-chart__area"/><polyline points="' . esc_attr( implode( ' ', $pts ) ) . '" class="fnm-chart__line"/>' . $x_labels . '<line class="fnm-chart__cursor" x1="0" x2="0" y1="' . $t . '" y2="' . ( $t + $ph ) . '"/></svg><figcaption class="fnm-chart__tip" hidden></figcaption></figure>';
	}

	public static function fmt( $v ) {
		$a = abs( $v );
		return number_format_i18n( $v, $a >= 1000 ? 0 : ( $a >= 10 ? 2 : 4 ) );
	}

	public static function chg( array $i ) {
		$t = '' !== $i['change'] ? $i['change'] : ( null !== ( $i['pct'] ?? null ) ? sprintf( '%+.2f%%', $i['pct'] ) : '' );
		if ( '' === $t ) {
			return '';
		}
		$arrow = 'up' === $i['dir'] ? '▲' : ( 'down' === $i['dir'] ? '▼' : '■' );
		return '<span class="fnm-chg fnm--' . esc_attr( $i['dir'] ) . '"><span aria-hidden="true">' . $arrow . '</span> ' . esc_html( $t ) . '</span>';
	}

	/* ================================================================ Page and templates */

	private static function has_page() {
		return (bool) get_page_by_path( 'markets' );
	}

	public static function rules() {
		if ( self::has_page() ) {
			return; // a WordPress page called "markets" wins; put [editorialos_markets] on it
		}
		add_rewrite_rule( '^markets/?$', 'index.php?editorialos_markets=1', 'top' );
		if ( (int) get_option( 'editorialos_markets_rules' ) !== self::RULES ) {
			update_option( 'editorialos_markets_rules', self::RULES, false );
			flush_rewrite_rules( false );
		}
	}

	public static function url() {
		return home_url( '/markets/' );
	}

	private static function locate( $name ) {
		$theme = locate_template( array( 'editorialos/' . $name ) );
		return $theme ? $theme : EDITORIALOS_NEWSROOM_DIR . 'templates/' . $name;
	}

	public static function template( $t ) {
		if ( get_query_var( 'editorialos_markets' ) ) {
			status_header( 200 );
			global $wp_query;
			$wp_query->is_404 = false;
			return self::locate( 'markets-page.php' );
		}
		if ( is_post_type_archive( self::CPT ) ) {
			return self::locate( 'market-reports-archive.php' );
		}
		if ( is_singular( self::CPT ) ) {
			return self::locate( 'market-report-single.php' );
		}
		return $t;
	}

	public static function title( $parts ) {
		if ( get_query_var( 'editorialos_markets' ) ) {
			$parts['title'] = __( 'Markets', 'sumcoders-newsroom' );
		}
		return $parts;
	}

	public static function assets() {
		$p    = get_post();
		$need = get_query_var( 'editorialos_markets' ) || is_post_type_archive( self::CPT ) || is_singular( self::CPT ) || ( $p && preg_match( '/\[editorialos_(markets|movers|market_chart)\b/', (string) $p->post_content ) );
		if ( ! $need ) {
			return;
		}
		wp_enqueue_style( 'editorialos-markets', EDITORIALOS_NEWSROOM_URL . 'assets/front/markets.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		wp_enqueue_script( 'editorialos-markets', EDITORIALOS_NEWSROOM_URL . 'assets/front/markets.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script( 'editorialos-markets', 'editorialosMarkets', array( 'api' => esc_url_raw( rest_url( 'editorialos/v1/market' ) ) ) );
	}

	/* ================================================================ Reusable blocks */

	public static function table_html( array $rows, $charts = true ) {
		if ( ! $rows ) {
			return '';
		}
		$o = '<table class="fnm-table"><thead><tr><th scope="col">' . esc_html__( 'Market', 'sumcoders-newsroom' ) . '</th><th scope="col" class="fnm-num">' . esc_html__( 'Price', 'sumcoders-newsroom' ) . '</th><th scope="col" class="fnm-num">' . esc_html__( 'Change', 'sumcoders-newsroom' ) . '</th><th scope="col" class="fnm-hide-sm">' . esc_html__( '30 days', 'sumcoders-newsroom' ) . '</th><th scope="col" class="fnm-num fnm-hide-sm">' . esc_html__( 'Range', 'sumcoders-newsroom' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$last30 = array_slice( $r['series'], -30, null, true );
			$o     .= '<tr class="fnm-row" data-fnm-key="' . esc_attr( $r['key'] ) . '"' . ( $charts && count( $r['series'] ) > 1 ? ' data-fnm-expand tabindex="0" aria-expanded="false"' : '' ) . '><th scope="row"><span class="fnm-label">' . esc_html( $r['label'] ) . '</span>' . ( $r['note'] ? '<small class="fnm-note">' . esc_html( $r['note'] ) . '</small>' : '' ) . '</th>';
			$o     .= '<td class="fnm-num fnm-value" data-fnm-value>' . esc_html( $r['value'] ) . '</td><td class="fnm-num" data-fnm-chg>' . self::chg( $r ) . '</td>';
			$o     .= '<td class="fnm-hide-sm">' . self::spark( $last30, $r['dir'] ) . '</td>';
			$o     .= '<td class="fnm-num fnm-hide-sm fnm-range">' . ( null !== $r['low'] && $r['low'] !== $r['high'] ? esc_html( self::fmt( $r['low'] ) . ' – ' . self::fmt( $r['high'] ) ) : '—' ) . '</td></tr>';
			if ( $charts && count( $r['series'] ) > 1 ) {
				$o .= '<tr class="fnm-chartrow" hidden><td colspan="5">' . self::chart( $r['series'], $r['label'] ) . '</td></tr>';
			}
		}
		return $o . '</tbody></table>';
	}

	public static function movers_html( $count = 4 ) {
		$m = self::movers( $count );
		if ( ! $m['up'] && ! $m['down'] ) {
			return '';
		}
		$card = static function ( $r ) {
			return '<li class="fnm-mover fnm--' . esc_attr( $r['pct'] >= 0 ? 'up' : 'down' ) . '"><span class="fnm-mover__label">' . esc_html( $r['label'] ) . '</span><span class="fnm-mover__value">' . esc_html( $r['value'] ) . '</span><span class="fnm-mover__pct">' . esc_html( sprintf( '%+.2f%%', $r['pct'] ) ) . '</span>' . self::spark( array_slice( $r['series'], -30, null, true ), $r['dir'], 120, 30 ) . '</li>';
		};
		$o = '<div class="fnm-movers">';
		foreach ( array( 'up' => __( 'Top gainers', 'sumcoders-newsroom' ), 'down' => __( 'Top losers', 'sumcoders-newsroom' ) ) as $k => $title ) {
			if ( $m[ $k ] ) {
				$o .= '<section class="fnm-movers__col"><h3 class="fnm-h3">' . esc_html( $title ) . '</h3><ul>' . implode( '', array_map( $card, $m[ $k ] ) ) . '</ul></section>';
			}
		}
		return $o . '</div>';
	}

	/** Currency converter for FX rows with a numeric value. */
	public static function converter_html() {
		$fx = array_values( array_filter( Market::items( 'fx' ), static fn( $i ) => null !== self::num( $i['value'] ) && self::num( $i['value'] ) > 0 ) );
		if ( ! $fx ) {
			return '';
		}
		$o = '<form class="fnm-conv" data-fnm-conv onsubmit="return false"><h3 class="fnm-h3">' . esc_html__( 'Currency converter', 'sumcoders-newsroom' ) . '</h3><div class="fnm-conv__row"><label><span>' . esc_html__( 'Amount', 'sumcoders-newsroom' ) . '</span><input type="number" min="0" step="any" value="100" data-fnm-amount></label><label><span>' . esc_html__( 'Rate', 'sumcoders-newsroom' ) . '</span><select data-fnm-rate>';
		foreach ( $fx as $i ) {
			$o .= '<option value="' . esc_attr( (string) self::num( $i['value'] ) ) . '">' . esc_html( $i['label'] . ' — ' . $i['value'] ) . '</option>';
		}
		$o .= '</select></label><label><span>' . esc_html__( 'Direction', 'sumcoders-newsroom' ) . '</span><select data-fnm-dir><option value="mul">' . esc_html__( 'Amount × rate', 'sumcoders-newsroom' ) . '</option><option value="div">' . esc_html__( 'Amount ÷ rate', 'sumcoders-newsroom' ) . '</option></select></label></div><output class="fnm-conv__out" data-fnm-out></output><p class="fnm-conv__note">' . esc_html__( 'Indicative only, from the rates on this page.', 'sumcoders-newsroom' ) . '</p></form>';
		return $o;
	}

	/* ================================================================ Market reports */

	public static function report( $id ) {
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) get_post_meta( $id, '_editorialos_mr_takeaways', true ) ) ) ) );
		$snap  = json_decode( (string) get_post_meta( $id, '_editorialos_mr_snapshot', true ), true );
		$o     = (string) get_post_meta( $id, '_editorialos_mr_outlook', true );
		return array(
			'outlook'   => isset( self::OUTLOOKS[ $o ] ) ? $o : '',
			'takeaways' => $lines,
			'figures'   => is_array( $snap ) ? $snap : array(),
		);
	}

	public static function outlook_label( $o ) {
		$l = array(
			'bullish' => __( 'Bullish', 'sumcoders-newsroom' ),
			'bearish' => __( 'Bearish', 'sumcoders-newsroom' ),
			'mixed'   => __( 'Mixed', 'sumcoders-newsroom' ),
			'neutral' => __( 'Steady', 'sumcoders-newsroom' ),
		);
		return $l[ $o ] ?? '';
	}

	public static function box() {
		add_meta_box( 'editorialos-mreport', 'Report details', array( __CLASS__, 'box_render' ), self::CPT, 'normal', 'high' );
	}

	public static function box_render( $post ) {
		wp_nonce_field( 'editorialos_mr_' . $post->ID, 'editorialos_mr_nonce' );
		$r   = self::report( $post->ID );
		$sel = (array) get_post_meta( $post->ID, '_editorialos_mr_items', true );
		echo '<p><label><strong>Market outlook</strong><br><select name="editorialos_mr_outlook"><option value="">— None —</option>';
		foreach ( self::OUTLOOKS as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $r['outlook'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label><strong>Key takeaways</strong> (one per line, shown as bullets at the top)<br><textarea name="editorialos_mr_takeaways" rows="4" style="width:100%">' . esc_textarea( implode( "\n", $r['takeaways'] ) ) . '</textarea></label></p>';
		$items = Market::items();
		if ( $items ) {
			echo '<p><strong>Key figures</strong> — tick the market rows to show in this report. Their values are saved with the report when it is published, so the report keeps the figures of its day.</p><div style="columns:3 180px;margin-bottom:8px">';
			foreach ( $items as $i ) {
				$k = self::key( $i );
				echo '<label style="display:block;break-inside:avoid"><input type="checkbox" name="editorialos_mr_items[]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, $sel, true ), true, false ) . '> ' . esc_html( $i['label'] ) . ' <span style="color:#646970">' . esc_html( $i['value'] ) . '</span></label>';
			}
			echo '</div>';
			if ( $r['figures'] ) {
				echo '<label><input type="checkbox" name="editorialos_mr_refresh" value="1"> Refresh the saved figures with today’s values</label>';
			}
		} else {
			echo '<p class="description">Add market rows under Sumcoders Newsroom › Site › Market data to show key figures in reports.</p>';
		}
	}

	public static function box_save( $post_id, $post ) {
		if ( ! isset( $_POST['editorialos_mr_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['editorialos_mr_nonce'] ) ), 'editorialos_mr_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$o = isset( $_POST['editorialos_mr_outlook'] ) ? sanitize_key( wp_unslash( $_POST['editorialos_mr_outlook'] ) ) : '';
		isset( self::OUTLOOKS[ $o ] ) ? update_post_meta( $post_id, '_editorialos_mr_outlook', $o ) : delete_post_meta( $post_id, '_editorialos_mr_outlook' );
		$t = isset( $_POST['editorialos_mr_takeaways'] ) ? sanitize_textarea_field( wp_unslash( $_POST['editorialos_mr_takeaways'] ) ) : '';
		'' !== trim( $t ) ? update_post_meta( $post_id, '_editorialos_mr_takeaways', mb_substr( $t, 0, 2000 ) ) : delete_post_meta( $post_id, '_editorialos_mr_takeaways' );
		$sel = isset( $_POST['editorialos_mr_items'] ) ? array_values( array_unique( array_map( 'sanitize_title', (array) wp_unslash( $_POST['editorialos_mr_items'] ) ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitize_title on each
		$sel = array_slice( $sel, 0, 12 );
		$sel ? update_post_meta( $post_id, '_editorialos_mr_items', $sel ) : delete_post_meta( $post_id, '_editorialos_mr_items' );
		$had = (string) get_post_meta( $post_id, '_editorialos_mr_snapshot', true );
		// Freeze the figures when the report is published (or when asked), so old reports keep their numbers.
		if ( $sel && ( '' === $had || ! empty( $_POST['editorialos_mr_refresh'] ) || 'publish' !== $post->post_status ) ) {
			$snap = array();
			foreach ( self::rows() as $r ) {
				if ( in_array( $r['key'], $sel, true ) ) {
					$snap[] = array(
						'key'    => $r['key'],
						'label'  => $r['label'],
						'value'  => $r['value'],
						'change' => $r['change'],
						'dir'    => $r['dir'],
						'pct'    => $r['pct'],
						'group'  => $r['group'],
						'day'    => wp_date( 'Y-m-d' ),
					);
				}
			}
			update_post_meta( $post_id, '_editorialos_mr_snapshot', wp_slash( wp_json_encode( $snap ) ) );
		} elseif ( ! $sel ) {
			delete_post_meta( $post_id, '_editorialos_mr_snapshot' );
		}
	}

	/** Key figures panel for a report (values of the day it was published, with a 30-day sparkline to that day). */
	public static function figures_html( $id ) {
		$r = self::report( $id );
		if ( ! $r['figures'] ) {
			return '';
		}
		$day  = (string) ( $r['figures'][0]['day'] ?? '' );
		$hist = self::history( 30, $day ? $day : wp_date( 'Y-m-d' ) );
		$o    = '<section class="fnm-figures"><h2 class="fnm-h3">' . esc_html__( 'Key figures', 'sumcoders-newsroom' ) . ( $day ? ' <small>' . esc_html( wp_date( 'j M Y', strtotime( $day . ' 12:00' ) ) ) . '</small>' : '' ) . '</h2><ul>';
		foreach ( $r['figures'] as $f ) {
			$f  = wp_parse_args( $f, array( 'key' => '', 'label' => '', 'value' => '', 'change' => '', 'dir' => 'flat', 'pct' => null ) );
			$o .= '<li><span class="fnm-figures__label">' . esc_html( $f['label'] ) . '</span><strong class="fnm-figures__value">' . esc_html( $f['value'] ) . '</strong>' . self::chg( $f ) . self::spark( $hist[ $f['key'] ] ?? array(), $f['dir'], 120, 28 ) . '</li>';
		}
		return $o . '</ul></section>';
	}

	public static function report_card( \WP_Post $p ) {
		$r   = self::report( $p->ID );
		$img = get_the_post_thumbnail( $p, 'medium_large', array( 'class' => 'fnm-rcard__img', 'loading' => 'lazy', 'alt' => '' ) );
		$o   = '<article class="fnm-rcard" data-fnm-outlook="' . esc_attr( $r['outlook'] ) . '"><a class="fnm-rcard__link" href="' . esc_url( get_permalink( $p ) ) . '">';
		$o  .= $img ? $img : '<span class="fnm-rcard__ph" aria-hidden="true"></span>';
		$o  .= '<span class="fnm-rcard__meta">' . ( $r['outlook'] ? '<span class="fnm-badge fnm-badge--' . esc_attr( $r['outlook'] ) . '">' . esc_html( self::outlook_label( $r['outlook'] ) ) . '</span>' : '' ) . '<time datetime="' . esc_attr( get_the_date( 'c', $p ) ) . '">' . esc_html( get_the_date( 'j M Y', $p ) ) . '</time></span>';
		$o  .= '<h3 class="fnm-rcard__title">' . esc_html( get_the_title( $p ) ) . '</h3>';
		if ( $r['takeaways'] ) {
			$o .= '<ul class="fnm-rcard__take">' . implode( '', array_map( static fn( $t ) => '<li>' . esc_html( $t ) . '</li>', array_slice( $r['takeaways'], 0, 2 ) ) ) . '</ul>';
		} elseif ( has_excerpt( $p ) ) {
			$o .= '<p class="fnm-rcard__ex">' . esc_html( wp_trim_words( get_the_excerpt( $p ), 24 ) ) . '</p>';
		}
		return $o . '</a></article>';
	}

	/* ================================================================ Shortcodes */

	public static function sc_markets( $a ) {
		$a      = shortcode_atts( array( 'group' => '', 'chart' => 'yes' ), (array) $a, 'editorialos_markets' );
		$groups = '' === $a['group'] ? null : array_map( 'sanitize_key', explode( ',', $a['group'] ) );
		return '<div class="fnm">' . self::table_html( self::rows( $groups ), 'no' !== $a['chart'] ) . '</div>';
	}

	public static function sc_movers( $a ) {
		$a = shortcode_atts( array( 'count' => 4 ), (array) $a, 'editorialos_movers' );
		return '<div class="fnm">' . self::movers_html( max( 1, min( 10, (int) $a['count'] ) ) ) . '</div>';
	}

	public static function sc_chart( $a ) {
		$a = shortcode_atts( array( 'item' => '', 'days' => 90 ), (array) $a, 'editorialos_market_chart' );
		foreach ( self::rows() as $r ) {
			if ( 0 === strcasecmp( $r['label'], (string) $a['item'] ) || $r['key'] === $a['item'] ) {
				return '<div class="fnm"><h3 class="fnm-h3">' . esc_html( $r['label'] ) . ' <span class="fnm-value">' . esc_html( $r['value'] ) . '</span> ' . self::chg( $r ) . '</h3>' . self::chart( array_slice( $r['series'], -max( 7, min( 90, (int) $a['days'] ) ), null, true ), $r['label'] ) . '</div>';
			}
		}
		return '';
	}
}
