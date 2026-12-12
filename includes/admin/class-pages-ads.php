<?php
/**
 * Advertisements: ads list, ad editor, reports and placement fallback HTML.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Ads;

defined( 'ABSPATH' ) || exit;

final class Pages_Ads {

	const TABS = array( 'overview' => 'Overview', 'list' => 'Ads', 'reports' => 'Reports', 'placements' => 'Placements & fallback HTML' );

	public static function render() {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'edit' === $view ) {
			self::edit();
			return;
		}
		$view = isset( self::TABS[ $view ] ) ? $view : 'overview';
		Admin::head( 'Advertisements', 'Direct-sold banners and network code, each with a placement, devices, a schedule and optional category targeting. Ads targeted at a category win over run-of-site ads on that category’s pages.', '<a class="fna-btn fna-btn--accent" href="' . esc_url( admin_url( 'admin.php?page=editorialos-ads&view=edit' ) ) . '">New ad</a>' );
		echo '<nav class="fna-subtabs">';
		foreach ( self::TABS as $k => $l ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=editorialos-ads&view=' . $k ) ), $k === $view ? 'is-active' : '', esc_html( $l ) );
		}
		echo '</nav>';
		if ( ! \EditorialOS\Newsroom\Plugin::theme_active() ) {
			echo '<div class="fna-notice fna-notice--warn">Ads are drawn by the Sumcoders Gazette theme, which is not the active theme yet — they appear on the site once it is activated.</div>';
		}
		switch ( $view ) {
			case 'reports':
				self::reports();
				break;
			case 'placements':
				self::placements();
				break;
			case 'list':
				self::listing();
				break;
			default:
				self::overview();
		}
	}

	private static function schedule( array $ad ) {
		if ( ! $ad['start'] && ! $ad['end'] ) {
			return 'Always';
		}
		return ( $ad['start'] ? mysql2date( 'j M Y H:i', $ad['start'] ) : 'now' ) . ' → ' . ( $ad['end'] ? mysql2date( 'j M Y H:i', $ad['end'] ) : 'open-ended' );
	}

	private static function spark_svg( array $v ) {
		$n   = count( $v );
		$max = max( 1, max( $v ? $v : array( 0 ) ) );
		if ( $n < 2 ) {
			return '';
		}
		$pts = array();
		foreach ( $v as $i => $x ) {
			$pts[] = round( $i * 96 / ( $n - 1 ), 1 ) . ',' . round( 26 - ( $x / $max ) * 22, 1 );
		}
		return '<svg class="fna-spark" viewBox="0 0 96 28" aria-hidden="true"><polyline points="' . esc_attr( implode( ' ', $pts ) ) . '"/></svg>';
	}

	private static function overview() {
		$data = Ads::overview();
		echo '<div class="fna-adsov" data-ads-overview><div class="fna-stats" data-ov-kpi></div><div class="fna-grid"><section class="fna-card fna-span-3"><div class="fna-card-head"><h2>Impressions & clicks, 14 days</h2><span class="fna-muted fnd-status"><span class="fnd-pulse" aria-hidden="true"></span><span data-ov-updated>Live</span></span></div><div data-ov-chart></div></section>';
		echo '<section class="fna-card"><h2>Where ads show</h2><p class="fna-muted">Each placement right now: running ads, fallback code, or empty.</p><div class="fna-adsmap" data-ov-map></div></section>';
		echo '<section class="fna-card fna-span-2"><h2>Top ads this week</h2><div data-ov-top></div></section><section class="fna-card fna-span-2"><h2>Goals & ending soon</h2><div data-ov-goals></div></section></div>';
		wp_print_inline_script_tag( wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/json', 'id' => 'fna-ads-data' ) );
		echo '</div>';
	}

	private static function listing() {
		$status = isset( $_GET['st'] ) ? sanitize_key( wp_unslash( $_GET['st'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$slot   = isset( $_GET['slot'] ) ? sanitize_key( wp_unslash( $_GET['slot'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$q      = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$ids    = get_posts( array( 'post_type' => Ads::CPT, 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 300, 'fields' => 'ids', 'orderby' => 'modified' ) );
		$tot    = Ads::totals( 30 );
		$ads    = array();
		foreach ( $ids as $id ) {
			$ad = Ads::get( $id );
			$st = Ads::status( $ad );
			if ( $slot && $ad['placement'] !== $slot ) {
				continue;
			}
			if ( 'running' === $status && '' !== $st || 'stopped' === $status && '' === $st ) {
				continue;
			}
			if ( $q && false === stripos( $ad['name'] . ' ' . $ad['advertiser'] . ' ' . $ad['campaign'], $q ) ) {
				continue;
			}
			$ads[] = array( $ad, $st );
		}
		$sparks = Ads::sparks( array_map( static fn( $x ) => $x[0]['id'], $ads ) );
		echo '<form method="get" class="fna-card fna-filters"><input type="hidden" name="page" value="editorialos-ads"><input type="hidden" name="view" value="list"><div class="fna-inline"><label class="fna-field fna-grow"><span>Search</span><input type="search" name="q" value="' . esc_attr( $q ) . '" placeholder="Ad, advertiser or campaign"></label><label class="fna-field"><span>Status</span><select name="st"><option value="">All</option><option value="running" ' . selected( $status, 'running', false ) . '>Showing now</option><option value="stopped" ' . selected( $status, 'stopped', false ) . '>Not showing</option></select></label><label class="fna-field"><span>Placement</span><select name="slot"><option value="">All placements</option>';
		foreach ( Ads::SLOTS as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $slot, $k, false ), esc_html( $l ) );
		}
		echo '</select></label><div class="fna-inline-btns"><button class="fna-btn">Filter</button></div></div></form><section class="fna-card">';
		if ( ! $ads ) {
			echo '<p class="fna-empty">' . ( $ids ? 'No ad matches these filters.' : 'No ads yet. Create one for a direct-sold banner, or paste network code under Placements to fill a placement whenever no ad is booked.' ) . '</p></section>';
			return;
		}
		Admin::action_form( 'editorialos_ads_bulk', 'editorialos_ads_bulk', array(), 'data-bulk-form' );
		echo '<div class="fna-bulkbar"><label class="fna-field"><span>Bulk action</span><select name="bulk" data-bulk-action><option value="">Choose…</option><option value="run">Run</option><option value="pause">Pause</option><option value="delete">Delete with statistics</option></select></label><div class="fna-inline-btns"><button class="fna-btn" data-confirm-if="delete" data-confirm="Delete the selected ads and their statistics?">Apply to selected</button></div><span class="fna-muted" data-selected-count>0 selected</span></div>';
		echo '<div class="fna-table-wrap"><table class="fna-table fna-adlist"><thead><tr><th class="fna-cb"><input type="checkbox" data-check-all aria-label="Select all"></th><th>On</th><th>Ad</th><th>Placement</th><th>Targeting & schedule</th><th>Last 14 days</th><th class="fna-right">Impr. 30d</th><th class="fna-right">Clicks</th><th class="fna-right">CTR</th><th></th></tr></thead><tbody>';
		foreach ( $ads as $row ) {
			list( $ad, $st ) = $row;
			$id = $ad['id'];
			list( $i, $c ) = $tot[ $id ] ?? array( 0, 0 );
			$img   = 'image' === $ad['kind'] && $ad['image'] ? wp_get_attachment_image( (int) $ad['image'], array( 72, 48 ), false, array( 'class' => 'fna-adthumb', 'alt' => '' ) ) : '<span class="fna-adthumb fna-adthumb--code">&lt;/&gt;</span>';
			$cats  = $ad['cats'] ? implode( ', ', array_filter( array_map( static fn( $t ) => ( $term = get_term( $t, 'category' ) ) && ! is_wp_error( $term ) ? $term->name : '', $ad['cats'] ) ) ) : 'Whole site';
			$sched = self::schedule( $ad );
			if ( $ad['days'] ) {
				$sched .= ' · ' . implode( ' ', array_map( static fn( $d ) => Ads::DAYS[ $d ] ?? '', $ad['days'] ) );
			}
			if ( '' !== (string) $ad['hour_from'] ) {
				$sched .= sprintf( ' · %02d:00–%02d:00', (int) $ad['hour_from'], (int) $ad['hour_to'] );
			}
			echo '<tr data-ad-row="' . (int) $id . '"><td class="fna-cb"><input type="checkbox" name="ids[]" value="' . (int) $id . '" aria-label="' . esc_attr( 'Select ' . $ad['name'] ) . '"></td>';
			echo '<td><label class="fna-switch" title="Run or pause"><input type="checkbox" data-ad-toggle="' . (int) $id . '" ' . checked( $ad['active'], true, false ) . ' aria-label="' . esc_attr( 'Running: ' . $ad['name'] ) . '"><span></span></label></td>';
			echo '<td><div class="fna-adcell">' . $img . '<div><a class="fna-strong" href="' . esc_url( admin_url( 'admin.php?page=editorialos-ads&view=edit&ad=' . $id ) ) . '">' . esc_html( $ad['name'] ) . '</a><div class="fna-row-links">' . esc_html( trim( $ad['advertiser'] . ( $ad['campaign'] ? ' · ' . $ad['campaign'] : '' ), ' ·' ) ) . '</div><span class="fna-badge fna-badge--' . ( '' === $st ? 'ok' : ( 'Scheduled' === $st ? 'info' : 'off' ) ) . '" data-ad-status>' . esc_html( '' === $st ? 'Showing' : $st ) . '</span></div></div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- wp_get_attachment_image
			echo '<td>' . esc_html( Ads::SLOTS[ $ad['placement'] ] ?? $ad['placement'] ) . '<div class="fna-row-links">' . esc_html( Ads::DEVICES[ $ad['devices'] ] ?? '' ) . '</div></td><td>' . esc_html( $cats ) . '<div class="fna-row-links">' . esc_html( $sched ) . '</div></td>';
			echo '<td>' . self::spark_svg( $sparks[ $id ] ?? array() ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped above
			echo '<td class="fna-right">' . esc_html( number_format_i18n( $i ) ) . '</td><td class="fna-right">' . ( 'html' === $ad['kind'] ? '<span class="fna-muted" title="Clicks inside network code are reported by the network">n/a</span>' : esc_html( number_format_i18n( $c ) ) ) . '</td><td class="fna-right">' . ( 'html' === $ad['kind'] ? '—' : esc_html( Ads::ctr( $i, $c ) ) ) . '</td><td class="fna-right fna-row-actions">';
			echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( admin_url( 'admin.php?page=editorialos-ads&view=edit&ad=' . $id ) ) . '">Edit</a>';
			echo '<button class="fna-btn fna-btn--sm" form="fna-dup-' . (int) $id . '">Duplicate</button></td></tr>';
		}
		echo '</tbody></table></div></form>';
		foreach ( $ads as $row ) {
			Admin::action_form( 'editorialos_ad_duplicate', 'editorialos_ad_row_' . $row[0]['id'], array( 'ad' => $row[0]['id'] ), 'id="fna-dup-' . (int) $row[0]['id'] . '" hidden' );
			echo '</form>';
		}
		echo '</section>';
	}

	private static function edit() {
		$id = isset( $_GET['ad'] ) ? absint( $_GET['ad'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$ad = $id ? Ads::get( $id ) : null;
		$ad = $ad ? $ad : array_merge( Ads::FIELDS, array( 'id' => 0, 'name' => '', 'active' => true ) );
		echo '<a class="fna-back" href="' . esc_url( admin_url( 'admin.php?page=editorialos-ads' ) ) . '">← Advertisements</a>';
		Admin::head( $ad['id'] ? 'Edit ad' : 'New ad', 'Banners are uploaded images with a link: Sumcoders Newsroom counts their impressions and clicks. Network code (AdSense, Ad Manager) is shown as pasted; its impressions are counted here and its clicks by the network.' );
		if ( $ad['id'] ) {
			$tot = Ads::totals( 30 )[ $ad['id'] ] ?? array( 0, 0 );
			echo '<div class="fna-stats">';
			Admin::stat( 'Impressions, 30 days', $tot[0] );
			Admin::stat( 'Clicks, 30 days', 'html' === $ad['kind'] ? 'n/a' : $tot[1] );
			Admin::stat( 'Click-through rate', 'html' === $ad['kind'] ? '—' : Ads::ctr( $tot[0], $tot[1] ) );
			echo '</div>';
		}
		$preview_img = 'image' === $ad['kind'] && $ad['image'] ? (string) wp_get_attachment_image_url( (int) $ad['image'], 'large' ) : '';
		echo '<div class="fna-adedit"><section class="fna-card">';
		Admin::action_form( 'editorialos_ad_save', 'editorialos_ad_save_' . (int) $ad['id'], array( 'ad' => (int) $ad['id'] ) );
		echo '<div class="fna-cols"><label class="fna-field"><span>Name (for you)</span><input type="text" name="name" required maxlength="120" value="' . esc_attr( $ad['name'] ) . '" placeholder="e.g. Zenith Bank — December leaderboard"></label><label class="fna-field"><span>Placement</span><select name="placement">';
		foreach ( Ads::SLOTS as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $ad['placement'], $k, false ), esc_html( $l ) );
		}
		echo '</select></label></div><div class="fna-cols"><label class="fna-field"><span>Advertiser</span><input type="text" name="advertiser" maxlength="120" value="' . esc_attr( $ad['advertiser'] ) . '"></label><label class="fna-field"><span>Campaign</span><input type="text" name="campaign" maxlength="120" value="' . esc_attr( $ad['campaign'] ) . '" list="fna-campaigns"></label></div>';
		$camps = array_unique( array_filter( array_map( static fn( $p ) => (string) get_post_meta( $p, '_editorialos_ad_campaign', true ), get_posts( array( 'post_type' => Ads::CPT, 'post_status' => 'any', 'posts_per_page' => 300, 'fields' => 'ids' ) ) ) ) );
		echo '<datalist id="fna-campaigns">';
		foreach ( $camps as $c ) {
			echo '<option value="' . esc_attr( $c ) . '">';
		}
		echo '</datalist>';

		echo '<fieldset class="fna-field"><span>Creative</span><div class="fna-inline"><label class="fna-check"><input type="radio" name="kind" value="image" data-kind ' . checked( $ad['kind'], 'image', false ) . '> Banner image with a link</label><label class="fna-check"><input type="radio" name="kind" value="html" data-kind ' . checked( $ad['kind'], 'html', false ) . '> Text and links (HTML)</label></div></fieldset>';
		$img = (int) $ad['image'];
		echo '<div data-kind-for="image"><div class="fna-field"><span>Banner image</span><div class="fna-media" data-media><input type="hidden" name="image" value="' . $img . '"><span class="fna-media-preview">' . ( $img ? wp_get_attachment_image( $img, 'medium' ) : 'No image' ) . '</span><button type="button" class="fna-btn" data-media-pick>Choose…</button><button type="button" class="fna-link" data-media-clear' . ( $img ? '' : ' hidden' ) . '>Remove</button></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- wp_get_attachment_image
		echo '<div class="fna-cols"><label class="fna-field"><span>Link (advertiser’s page)</span><input type="url" name="url" value="' . esc_attr( $ad['url'] ) . '" placeholder="https://"></label><label class="fna-field"><span>Image description (alt text)</span><input type="text" name="alt" maxlength="160" value="' . esc_attr( $ad['alt'] ) . '"></label></div></div>';
		echo '<div data-kind-for="html"><label class="fna-field"><span>Ad HTML (scripts are removed — connect Ad Manager or AdSense under Ad networks)</span><textarea name="html" rows="6" class="fna-code" spellcheck="false">' . esc_textarea( (string) $ad['html'] ) . '</textarea></label>' . '</div>';

		echo '<div class="fna-cols"><label class="fna-field"><span>Devices</span><select name="devices">';
		foreach ( Ads::DEVICES as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $ad['devices'], $k, false ), esc_html( $l ) );
		}
		echo '</select></label><label class="fna-field"><span>Weight (1–10: how often it shows next to other ads in the same place)</span><input type="number" name="weight" min="1" max="10" value="' . (int) $ad['weight'] . '"></label></div>';
		echo '<div class="fna-cols" data-ad-posfields><label class="fna-field"><span>Position: after paragraph (inside stories) or after story number (in lists) — 0 = site default</span><input type="number" min="0" max="50" name="pos" value="' . (int) $ad['pos'] . '"></label><label class="fna-field"><span>Then repeat every N paragraphs / stories (0 = show once)</span><input type="number" min="0" max="20" name="repeat" value="' . (int) $ad['repeat'] . '"></label></div>';
		echo '<fieldset class="fna-field"><span>Show on these days (none ticked = every day)</span><div class="fna-chips">';
		foreach ( Ads::DAYS as $dn => $dl ) {
			printf( '<label class="fna-chip"><input type="checkbox" name="days[]" value="%d" %s> %s</label>', (int) $dn, checked( in_array( (int) $dn, $ad['days'], true ), true, false ), esc_html( $dl ) );
		}
		echo '</div></fieldset><div class="fna-cols"><label class="fna-field"><span>Only between (hour, site time)</span><select name="hour_from"><option value="">Any time</option>';
		for ( $h = 0; $h < 24; $h++ ) {
			printf( '<option value="%d" %s>%02d:00</option>', (int) $h, selected( (string) $ad['hour_from'], (string) $h, false ), (int) $h );
		}
		echo '</select></label><label class="fna-field"><span>and</span><select name="hour_to"><option value="">—</option>';
		for ( $h = 1; $h <= 24; $h++ ) {
			printf( '<option value="%d" %s>%02d:00</option>', (int) $h, selected( (string) $ad['hour_to'], (string) $h, false ), (int) $h );
		}
		echo '</select></label></div>';
		$life = $ad['id'] ? Ads::lifetime( $ad['id'] ) : array( 0, 0 );
		echo '<div class="fna-cols"><label class="fna-field"><span>Pause after this many impressions (0 = no goal)' . ( $ad['goal_imp'] ? ' — ' . esc_html( number_format_i18n( $life[0] ) ) . ' so far' : '' ) . '</span><input type="number" min="0" name="goal_imp" value="' . (int) $ad['goal_imp'] . '"></label><label class="fna-field"><span>Pause after this many clicks (0 = no goal)' . ( $ad['goal_clk'] ? ' — ' . esc_html( number_format_i18n( $life[1] ) ) . ' so far' : '' ) . '</span><input type="number" min="0" name="goal_clk" value="' . (int) $ad['goal_clk'] . '"></label></div>';
		echo '<div class="fna-cols"><label class="fna-field"><span>Starts (blank: now)</span><input type="datetime-local" name="start" value="' . esc_attr( str_replace( ' ', 'T', (string) $ad['start'] ) ) . '"></label><label class="fna-field"><span>Ends (blank: until paused)</span><input type="datetime-local" name="end" value="' . esc_attr( str_replace( ' ', 'T', (string) $ad['end'] ) ) . '"></label></div>';
		echo '<div class="fna-field"><span>Only on these categories (stories and category pages; none ticked = whole site)</span><div class="fna-chips fna-chips--scroll">';
		foreach ( get_categories( array( 'hide_empty' => false ) ) as $c ) {
			printf( '<label class="fna-chip"><input type="checkbox" name="cats[]" value="%d" %s> %s</label>', (int) $c->term_id, checked( in_array( (int) $c->term_id, $ad['cats'], true ), true, false ), esc_html( $c->name ) );
		}
		echo '</div></div><label class="fna-field"><span>Internal note (order number, contact, invoice…)</span><textarea name="note" rows="2">' . esc_textarea( (string) $ad['note'] ) . '</textarea></label><label class="fna-check"><input type="checkbox" name="active" value="1" ' . checked( $ad['active'], true, false ) . '> Running (untick to pause)</label>';
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save ad</button><a class="fna-btn fna-btn--ghost" href="' . esc_url( admin_url( 'admin.php?page=editorialos-ads&view=list' ) ) . '">Cancel</a></div></form></section>';
		echo '<aside class="fna-card fna-adpreview" data-ad-preview data-sizes="' . esc_attr( wp_json_encode( Ads::SIZES ) ) . '" data-slots="' . esc_attr( wp_json_encode( Ads::SLOTS ) ) . '"><h2>Live preview</h2><p class="fna-muted" data-pv-where></p><div class="fna-pv-frame"><span class="fna-pv-label">' . esc_html( (string) \EditorialOS\Newsroom\Settings::get( 'ads_label', 'Advertisement' ) ) . ' <span data-pv-adv></span></span><div class="fna-pv-slot" data-pv-slot>' . ( $preview_img ? '<img src="' . esc_url( $preview_img ) . '" alt="">' : '' ) . '</div></div><p class="fna-muted" data-pv-note>Network code is not run in the preview; it appears on the site as pasted.</p><ul class="fna-pv-facts" data-pv-facts></ul></aside></div>';
	}

	private static function reports() {
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification
		$days = isset( Pages_Insights::RANGES[ $days ] ) ? $days : 30;
		echo '<div class="fna-inline fna-filters"><nav class="fna-subtabs">';
		foreach ( Pages_Insights::RANGES as $d => $l ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=editorialos-ads&view=reports&days=' . $d ) ), $d === $days ? 'is-active' : '', esc_html( $l ) );
		}
		echo '</nav><a class="fna-btn" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'editorialos_ads_export', 'days' => $days ), admin_url( 'admin-post.php' ) ), 'editorialos_ads_export' ) ) . '">Export CSV</a></div>';
		$tot = Ads::totals( $days );
		$si  = array_sum( array_column( $tot, 0 ) );
		$sc  = array_sum( array_column( $tot, 1 ) );
		echo '<div class="fna-stats">';
		Admin::stat( 'Impressions', $si );
		Admin::stat( 'Banner clicks', $sc );
		Admin::stat( 'Click-through rate', Ads::ctr( $si, $sc ) );
		Admin::stat( 'Ads running now', count( array_filter( Ads::active(), static fn( $a ) => $a && Ads::running( $a ) ) ) );
		echo '</div>';
		$series = Ads::series( min( 90, $days ) );
		echo '<section class="fna-card"><h2>Per day' . ( $days > 90 ? ' (last 90 days)' : '' ) . '</h2>';
		if ( $si ) {
			Admin::chart( 'fna-ads-series', 'line', array_map( static fn( $d ) => wp_date( 'j M', strtotime( $d ) ), array_keys( $series ) ), array( array( 'label' => 'Impressions', 'data' => array_column( array_values( $series ), 0 ) ), array( 'label' => 'Clicks', 'data' => array_column( array_values( $series ), 1 ) ) ), 'Ad impressions and clicks per day' );
		} else {
			echo '<p class="fna-empty">No impressions recorded in this period.</p>';
		}
		echo '</section>';
		// By campaign
		$camp = array();
		foreach ( $tot as $id => $v ) {
			$ad = Ads::get( $id );
			if ( ! $ad ) {
				continue;
			}
			$k = ( $ad['advertiser'] ? $ad['advertiser'] : '—' ) . '|' . ( $ad['campaign'] ? $ad['campaign'] : '(no campaign)' );
			$camp[ $k ] = array( ( $camp[ $k ][0] ?? 0 ) + $v[0], ( $camp[ $k ][1] ?? 0 ) + $v[1], ( $camp[ $k ][2] ?? 0 ) + 1 );
		}
		uasort( $camp, static fn( $a, $b ) => $b[0] <=> $a[0] );
		echo '<section class="fna-card"><h2>By advertiser & campaign</h2>';
		if ( ! $camp ) {
			echo '<p class="fna-empty">Nothing yet.</p>';
		} else {
			echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Advertiser</th><th>Campaign</th><th class="fna-right">Ads</th><th class="fna-right">Impressions</th><th class="fna-right">Clicks</th><th class="fna-right">CTR</th></tr></thead><tbody>';
			foreach ( $camp as $k => $v ) {
				list( $adv, $cn ) = explode( '|', $k, 2 );
				echo '<tr><td>' . esc_html( $adv ) . '</td><td>' . esc_html( $cn ) . '</td><td class="fna-right">' . (int) $v[2] . '</td><td class="fna-right">' . esc_html( number_format_i18n( $v[0] ) ) . '</td><td class="fna-right">' . esc_html( number_format_i18n( $v[1] ) ) . '</td><td class="fna-right">' . esc_html( Ads::ctr( $v[0], $v[1] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section>';
	}

	private static function placements() {
		echo '<section class="fna-card"><p class="fna-muted">HTML entered here fills a placement whenever no ad from the Ads tab fits it. Scripts are removed; connect Ad Manager or AdSense under Ad networks. Leave a placement empty to show nothing there.</p>';
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="ads">';
		Admin::fields( 'ads' );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save placements</button></div></form></section>';
	}
}
