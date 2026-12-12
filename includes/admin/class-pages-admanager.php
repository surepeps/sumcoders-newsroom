<?php
/**
 * Ad networks (Google Ad Manager / AdSense / Prebid) for unsold space, and the ads.txt manager.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Ads;
use EditorialOS\Newsroom\Gam;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;

final class Pages_Admanager {

	private static function problems( array $rows ) {
		if ( ! $rows ) {
			return;
		}
		echo '<div class="fna-notice fna-notice--warn"><strong>These lines are ignored:</strong><ul style="margin:6px 0 0 18px;list-style:disc">';
		foreach ( $rows as $r ) {
			printf( '<li>Line %d: <code>%s</code> — %s</li>', (int) $r[0], esc_html( $r[1] ), esc_html( $r[2] ) );
		}
		echo '</ul></div>';
	}

	public static function render() {
		$provider = (string) Settings::get( 'gam_provider', 'none' );
		Admin::head( 'Ad networks & ads.txt', 'Your own ads (Advertisements) always come first. Slots they leave empty can be filled by Google Ad Manager or AdSense. Nothing loads for readers until you choose a network and add at least one slot.' );

		list( $units, $ubad ) = Gam::units();
		list( $as, $abad )    = Gam::adsense_slots();
		echo '<div class="fna-stats">';
		Admin::stat( 'Network', array( 'none' => 'None', 'gam' => 'Ad Manager', 'adsense' => 'AdSense' )[ $provider ] ?? $provider );
		Admin::stat( 'Slots set up', 'gam' === $provider ? count( $units ) : ( 'adsense' === $provider ? count( $as ) : 0 ), '', 'of ' . count( Ads::SLOTS ) );
		Admin::stat( 'Header bidding', Gam::prebid() ? 'On' : 'Off' );
		$txt = Gam::check_txt( (string) Settings::get( 'ads_txt', '' ) );
		Admin::stat( 'ads.txt lines', count( $txt ), '', count( array_filter( $txt, static fn( $r ) => ! $r[2] ) ) ? 'some need fixing' : '' );
		echo '</div>';

		Admin::form_open( 'gam' );
		echo '<section class="fna-card"><h2>Network</h2>';
		Admin::fields( 'gam', array( 'gam_provider', 'gam_staff_off', 'gam_npa' ) );
		echo '<p class="fna-muted">Slots: ' . esc_html( implode( ', ', array_map( static fn( $k, $v ) => $k . ' (' . $v . ')', array_keys( Ads::SLOTS ), Ads::SLOTS ) ) ) . '.</p></section>';

		echo '<section class="fna-card"><h2>Google Ad Manager</h2>';
		Admin::fields( 'gam', array( 'gam_network', 'gam_units', 'gam_lazy', 'gam_single', 'gam_collapse' ) );
		self::problems( $ubad );
		if ( $units ) {
			echo '<table class="fna-table"><thead><tr><th>Slot</th><th>Ad unit</th><th>Desktop sizes</th><th>Phone sizes</th></tr></thead><tbody>';
			$fmt = static fn( $list ) => implode( ', ', array_map( static fn( $s ) => is_array( $s ) ? $s[0] . '×' . $s[1] : $s, $list ) );
			foreach ( $units as $slot => $u ) {
				printf( '<tr><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td></tr>', esc_html( Ads::SLOTS[ $slot ] ), esc_html( $u['path'] ), esc_html( $fmt( $u['desk'] ) ), esc_html( $fmt( $u['mob'] ) ) );
			}
			echo '</tbody></table>';
			$net = (string) Settings::get( 'gam_network', '' );
			foreach ( $units as $u ) {
				if ( $net && ! str_starts_with( $u['path'], '/' . $net . '/' ) ) {
					echo '<div class="fna-notice fna-notice--warn">The unit <code>' . esc_html( $u['path'] ) . '</code> does not start with your network code /' . esc_html( $net ) . '/.</div>';
					break;
				}
			}
		}
		echo '<p class="fna-muted">Key-values sent with every request: <code>editorialos_page</code> (home, story, archive, search), <code>editorialos_id</code> (story ID), <code>editorialos_sec</code> (sections), <code>editorialos_tag</code> (tags), <code>editorialos_loc</code> (locations) and <code>editorialos_slot</code>. Use them for targeting in Ad Manager.</p></section>';

		echo '<section class="fna-card"><h2>Header bidding (Prebid)</h2><p class="fna-muted">Optional, for Ad Manager only. Upload a Prebid.js build that contains your bidders’ adapters (from prebid.org/download) and give its address. Sumcoders Newsroom never loads Prebid from a third-party server.</p>';
		Admin::fields( 'gam', array( 'prebid_on', 'prebid_url', 'prebid_timeout', 'prebid_config' ) );
		if ( Settings::get( 'prebid_on', false ) && ! Gam::prebid() ) {
			echo '<div class="fna-notice fna-notice--warn">Header bidding is switched on but not running: add the Prebid.js address and valid bidder JSON.</div>';
		}
		echo '</section>';

		echo '<section class="fna-card"><h2>Google AdSense</h2>';
		Admin::fields( 'gam', array( 'adsense_client', 'adsense_auto', 'adsense_slots' ) );
		self::problems( $abad );
		if ( 'adsense' === $provider && '' === Gam::client() ) {
			echo '<div class="fna-notice fna-notice--warn">Add your publisher ID (ca-pub-…) or no AdSense ads will load.</div>';
		}
		echo '</section>';

		echo '<section class="fna-card"><h2>ads.txt</h2>';
		if ( file_exists( ABSPATH . 'ads.txt' ) ) {
			echo '<div class="fna-notice fna-notice--warn">A file named <code>ads.txt</code> exists in the WordPress folder. The web server sends that file, so the text below is not used until the file is removed.</div>';
		}
		if ( file_exists( ABSPATH . 'app-ads.txt' ) ) {
			echo '<div class="fna-notice fna-notice--warn">A file named <code>app-ads.txt</code> exists in the WordPress folder; it takes priority over the text below.</div>';
		}
		echo '<p class="fna-muted">Lists the companies allowed to sell your ad space. Each record: <code>google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0</code>. Lines starting with # are comments.' . ( '' !== Gam::client() ? ' Your AdSense line is <code>google.com, ' . esc_html( preg_replace( '/^ca-/', '', Gam::client() ) ) . ', DIRECT, f08c47fec0942fa0</code>.' : '' ) . '</p>';
		Admin::fields( 'gam', array( 'ads_txt', 'app_ads_txt' ) );
		foreach ( array( 'ads_txt' => '/ads.txt', 'app_ads_txt' => '/app-ads.txt' ) as $key => $path ) {
			$rows = Gam::check_txt( (string) Settings::get( $key, '' ) );
			if ( ! $rows ) {
				continue;
			}
			$bad = count( array_filter( $rows, static fn( $r ) => ! $r[2] ) );
			echo '<details' . ( $bad ? ' open' : '' ) . '><summary><strong>' . esc_html( $path ) . '</strong>: ' . (int) count( $rows ) . ' lines, ' . ( $bad ? '<span class="fna-badge fna-badge--bad">' . (int) $bad . ' with problems</span>' : '<span class="fna-badge fna-badge--ok">all valid</span>' ) . ' · <a href="' . esc_url( home_url( $path ) ) . '" target="_blank" rel="noopener">Open</a></summary><table class="fna-table"><tbody>';
			foreach ( $rows as $r ) {
				printf( '<tr><td>%d</td><td><code>%s</code></td><td><span class="fna-badge fna-badge--%s">%s</span></td></tr>', (int) $r[0], esc_html( $r[1] ), $r[2] ? 'ok' : 'bad', esc_html( $r[3] ) );
			}
			echo '</tbody></table></details>';
		}
		echo '</section>';
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form>';
	}
}
