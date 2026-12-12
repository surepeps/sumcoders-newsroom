<?php
/**
 * Sumcoders Newsroom › Data widgets: exchange rates, fuel prices, weather, football and election results.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Datawidgets;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;

final class Pages_Data {

	const TABS = array(
		'fx'        => 'Exchange rates',
		'fuel'      => 'Fuel prices',
		'weather'   => 'Weather',
		'football'  => 'Football',
		'elections' => 'Elections',
	);

	public static function render() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'fx'; // phpcs:ignore WordPress.Security.NonceVerification
		$tab = isset( self::TABS[ $tab ] ) ? $tab : 'fx';
		Admin::head( 'Data widgets', 'Live figures readers come back for. Put a widget in a story or page with its shortcode, or in the article sidebar under Appearance › Widgets. Feeds refresh on their own every hour.' );
		echo '<nav class="fna-subtabs">';
		foreach ( self::TABS as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=editorialos-data&tab=' . $k ) ), $k === $tab ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
	}

	/** Last refresh / error line and the Refresh now button for a feed. */
	private static function status( $source ) {
		$r = get_option( Datawidgets::OPT[ $source ], array() );
		$r = is_array( $r ) ? $r : array();
		echo '<div class="fna-card-head"><p class="fna-muted">';
		if ( ! empty( $r['at'] ) ) {
			echo 'Last refreshed ' . esc_html( human_time_diff( (int) $r['at'] ) ) . ' ago (' . esc_html( wp_date( 'j M, H:i', (int) $r['at'] ) ) . ').';
		} else {
			echo 'Not fetched yet.';
		}
		if ( ! empty( $r['error'] ) ) {
			echo ' <span class="fna-badge fna-badge--bad">Last attempt failed</span> ' . esc_html( $r['error'] );
		}
		echo '</p>';
		Admin::action_form( 'editorialos_data_refresh', 'editorialos_data_refresh', array( 'source' => $source ) );
		echo '<button class="fna-btn fna-btn--sm" data-busy="Refreshing…">Refresh now</button></form></div>';
	}

	private static function settings_form( array $keys ) {
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="data">';
		Admin::fields( 'data', $keys );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save settings</button></div></form>';
	}

	private static function preview( $html, $empty ) {
		echo '<div class="fna-data-preview">' . ( $html ? $html : '<p class="fna-empty">' . esc_html( $empty ) . '</p>' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- widget HTML escaped in Datawidgets
	}

	private static function tab_fx() {
		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2>Preview</h2>';
		self::status( 'fx' );
		self::preview( Datawidgets::render_fx(), 'No rates yet — switch the feed on below, then press Refresh now.' );
		echo '<p class="fna-muted">Shortcode: <code>[editorialos_fx]</code>. Official rates come from exchangerate-api.com’s free daily feed (mid-market, updated once a day) — they are not the CBN’s own fixing. The parallel (street) rate is what your desk enters on the right; readers see the two side by side, clearly labelled.</p></section>';
		echo '<section class="fna-card fna-span-2"><h2>Parallel-market rates</h2><p class="fna-muted">₦ per one unit of each currency, as your desk sources it today. Leave a box empty to show “—”.</p>';
		Admin::action_form( 'editorialos_data_parallel', 'editorialos_data_parallel' );
		$par = Datawidgets::parallel();
		echo '<div class="fna-inline">';
		foreach ( Datawidgets::codes() as $c ) {
			printf( '<label class="fna-field"><span>%1$s (%2$s)</span><input type="text" inputmode="decimal" name="rate[%1$s]" value="%3$s" size="10" placeholder="₦"></label>', esc_attr( $c ), esc_html( Datawidgets::CURRENCY_NAMES[ $c ] ?? $c ), esc_attr( isset( $par[ $c ]['rate'] ) ? (string) $par[ $c ]['rate'] : '' ) );
		}
		echo '</div><p><button class="fna-btn fna-btn--accent">Save parallel rates</button></p></form></section>';
		echo '<section class="fna-card fna-span-4"><h2>Settings</h2>';
		self::settings_form( array( 'data_fx_on', 'data_fx_codes', 'data_fx_strip' ) );
		echo '<p class="fna-muted">With the market-strip option on, each refresh writes rows noted “' . esc_html( Datawidgets::MARKER ) . '” into Market data; your own rows are never changed. Switch it off and those rows are removed at the next hourly run.</p></section></div>';
	}

	private static function tab_fuel() {
		$f    = Datawidgets::fuel();
		$rows = array_merge( $f['rows'], array_fill( 0, 3, array() ) );
		echo '<div class="fna-grid"><section class="fna-card fna-span-4"><h2>Prices</h2><p class="fna-muted">One row per state or city. Empty a row’s place to remove it. Shortcode: <code>[editorialos_fuel]</code>, or one place: <code>[editorialos_fuel place="Lagos"]</code>.' . ( $f['updated'] ? ' Last saved ' . esc_html( human_time_diff( (int) $f['updated'] ) ) . ' ago.' : '' ) . '</p>';
		Admin::action_form( 'editorialos_data_fuel', 'editorialos_data_fuel' );
		echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Place</th>';
		foreach ( Datawidgets::FUELS as $label ) {
			echo '<th>' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $i => $r ) {
			printf( '<tr><td><input type="text" name="fuel[%1$d][place]" value="%2$s" maxlength="40" placeholder="e.g. Lagos"></td>', (int) $i, esc_attr( (string) ( $r['place'] ?? '' ) ) );
			foreach ( array_keys( Datawidgets::FUELS ) as $k ) {
				printf( '<td><input type="text" inputmode="decimal" size="8" name="fuel[%1$d][%2$s]" value="%3$s"></td>', (int) $i, esc_attr( $k ), esc_attr( (string) ( $r[ $k ] ?? '' ) ) );
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><div class="fna-inline">';
		printf( '<label class="fna-field"><span>Prices as of</span><input type="date" name="date" value="%s"></label>', esc_attr( $f['date'] ? $f['date'] : wp_date( 'Y-m-d' ) ) );
		printf( '<label class="fna-field"><span>Source shown to readers</span><input type="text" name="source" maxlength="120" value="%s" placeholder="e.g. NBS price watch; earlier theme survey of 20 filling stations"></label>', esc_attr( $f['source'] ) );
		echo '</div><p><button class="fna-btn fna-btn--accent">Save fuel prices</button></p></form></section>';
		echo '<section class="fna-card fna-span-4"><h2>Preview</h2>';
		self::preview( Datawidgets::render_fuel(), 'Enter at least one place to see the table.' );
		echo '</section></div>';
	}

	private static function tab_weather() {
		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2>Preview</h2>';
		self::status( 'weather' );
		self::preview( Datawidgets::render_weather(), 'No weather yet — check the cities and press Refresh now.' );
		echo '<p class="fna-muted">Shortcode: <code>[editorialos_weather]</code>, or one city: <code>[editorialos_weather city="Abuja"]</code>. Forecasts by Open-Meteo (free, no key).</p></section>';
		echo '<section class="fna-card fna-span-2"><h2>Settings</h2>';
		self::settings_form( array( 'data_weather_on', 'data_weather_cities', 'data_weather_chip', 'data_weather_chip_city' ) );
		echo '<p class="fna-muted">After changing cities, press Refresh now.</p></section></div>';
	}

	private static function tab_football() {
		$key = (string) Settings::get( 'data_fd_key', '' );
		echo '<div class="fna-grid">';
		if ( '' === $key ) {
			echo '<div class="fna-notice fna-notice--info fna-span-4">Football widgets stay hidden from readers until you add a free token from <a href="https://www.football-data.org/client/register" target="_blank" rel="noopener">football-data.org</a>. The free plan covers the Premier League, Champions League, La Liga, Serie A, Bundesliga, Ligue 1, the Championship, Eredivisie, Primeira Liga, Brasileirão, the European Championship and the World Cup. The Nigeria Premier Football League (NPFL) is not available from this provider — cover it with a live story scoreboard instead.</div>';
		}
		echo '<section class="fna-card fna-span-2"><h2>Preview</h2>';
		if ( $key ) {
			self::status( 'football' );
			$scores = Datawidgets::render_scores();
			$tables = '';
			foreach ( Datawidgets::comps() as $c ) {
				$tables .= Datawidgets::render_table( array( 'comp' => $c, 'rows' => 6 ) );
			}
			self::preview( $scores . $tables, 'No matches in the chosen window yet — press Refresh now.' );
		} else {
			echo '<p class="fna-empty">Add a token to start.</p>';
		}
		echo '<p class="fna-muted">Shortcodes: <code>[editorialos_scores]</code> (today’s fixtures, live scores and results; add <code>comp="PL"</code> for one competition) and <code>[editorialos_table comp="PL" rows="10"]</code>. Scores refresh about every 15 minutes while readers are on the site; tables every 6 hours.</p></section>';
		echo '<section class="fna-card fna-span-2"><h2>Settings</h2>';
		self::settings_form( array( 'data_fd_key', 'data_fd_comps', 'data_fd_days' ) );
		echo '</section></div>';
	}

	private static function tab_elections() {
		$all  = Datawidgets::elections();
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$e    = $edit && isset( $all[ $edit ] ) ? $all[ $edit ] : null;
		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2>Results boards</h2>';
		if ( ! $all ) {
			echo '<p class="fna-empty">No results boards yet. Create one on the right.</p>';
		} else {
			echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Contest</th><th>Shortcode</th><th>Status</th><th>Updated</th><th></th></tr></thead><tbody>';
			foreach ( $all as $id => $c ) {
				echo '<tr><td><strong>' . esc_html( $c['title'] ) . '</strong></td><td><code>[editorialos_election id="' . esc_html( $id ) . '"]</code></td><td>' . ( 'final' === $c['status'] ? '<span class="fna-badge fna-badge--ok">Final</span>' : '<span class="fna-badge fna-badge--info">Counting</span>' ) . '</td><td>' . esc_html( human_time_diff( (int) $c['updated'] ) ) . ' ago</td><td class="fna-row-actions"><a class="fna-btn fna-btn--sm" href="' . esc_url( admin_url( 'admin.php?page=editorialos-data&tab=elections&edit=' . $id ) ) . '">Edit</a>';
				Admin::action_form( 'editorialos_data_election_delete', 'editorialos_data_election_delete', array( 'id' => $id ), 'style="display:inline" data-confirm="Delete this results board? Stories using its shortcode will show nothing."' );
				echo '<button class="fna-btn fna-btn--sm fna-btn--danger">Delete</button></form></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		if ( $e ) {
			echo '<h2 style="margin-top:20px">Preview</h2>';
			self::preview( Datawidgets::render_election( array( 'id' => $edit ) ), 'Add at least one candidate or party.' );
		}
		echo '</section><section class="fna-card fna-span-2"><h2>' . ( $e ? 'Edit: ' . esc_html( $e['title'] ) : 'New results board' ) . '</h2>';
		if ( $e ) {
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-data&tab=elections' ) ) . '">+ Start a new board instead</a></p>';
		}
		Admin::action_form( 'editorialos_data_election', 'editorialos_data_election', array( 'id' => $e ? $edit : '' ) );
		$rows = $e ? implode( "\n", array_map( static fn( $r ) => $r['name'] . ' | ' . ( $r['color'] ? $r['color'] . ' | ' : '' ) . (int) $r['votes'], $e['rows'] ) ) : '';
		printf( '<label class="fna-field"><span>Title</span><input type="text" name="title" maxlength="140" required value="%s" placeholder="e.g. Lagos governorship election 2027"></label>', esc_attr( $e['title'] ?? '' ) );
		printf( '<label class="fna-field"><span>Candidates or parties — one per line: name | colour (optional) | votes</span><textarea name="rows" rows="7" class="fna-code" placeholder="APC | #1e8449 | 762134&#10;PDP | #c0392b | 512090&#10;LP | #27ae60 | 498221">%s</textarea></label>', esc_textarea( $rows ) );
		echo '<div class="fna-inline">';
		printf( '<label class="fna-field"><span>Reporting</span><input type="text" name="reporting" maxlength="10" size="5" value="%s"></label>', esc_attr( $e['reporting'] ?? '' ) );
		printf( '<label class="fna-field"><span>of</span><input type="text" name="total" maxlength="10" size="5" value="%s"></label>', esc_attr( $e['total'] ?? '' ) );
		printf( '<label class="fna-field"><span>Units</span><input type="text" name="unit" maxlength="30" value="%s" placeholder="LGAs, states, polling units"></label>', esc_attr( $e['unit'] ?? '' ) );
		echo '</div>';
		printf( '<label class="fna-field"><span>Note under the results (optional)</span><input type="text" name="note" maxlength="200" value="%s" placeholder="e.g. Figures as announced by INEC returning officers"></label>', esc_attr( $e['note'] ?? '' ) );
		echo '<label class="fna-field"><span>Status</span><select name="status"><option value="counting">Counting — readers’ pages refresh every minute</option><option value="final"' . selected( $e['status'] ?? '', 'final', false ) . '>Final — marks the winner and stops refreshing</option></select></label>';
		echo '<p><button class="fna-btn fna-btn--accent">' . ( $e ? 'Save results' : 'Create board' ) . '</button></p></form></section></div>';
	}
}
