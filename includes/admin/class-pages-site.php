<?php
/**
 * Site screens: Homepage Builder, Frontend Templates, City Intelligence, Advertisements,
 * Subscribers, Newsletters, Integrations and the Demo Manager.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Content;
use EditorialOS\Newsroom\Demo;
use EditorialOS\Newsroom\Homepage;
use EditorialOS\Newsroom\Install;
use EditorialOS\Newsroom\Market;
use EditorialOS\Newsroom\Newsletter;
use EditorialOS\Newsroom\Plugin;
use EditorialOS\Newsroom\Seo;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Pages_Site {

	private static function template_cards( $active, $edit = '', $link_edit = true ) {
		echo '<div class="fna-templates">';
		foreach ( Homepage::TEMPLATES as $k => $t ) {
			echo '<div class="fna-tpl' . ( $k === $active ? ' is-active' : '' ) . ( $k === $edit ? ' is-editing' : '' ) . '"><div class="fna-tpl-thumb fna-tpl-thumb--' . esc_attr( $k ) . '" aria-hidden="true"><i></i><i></i><i></i><i></i></div><h3>' . esc_html( $t[0] ) . ( $k === $active ? ' <span class="fna-badge fna-badge--ok">Live</span>' : '' ) . '</h3><p>' . esc_html( $t[1] ) . '</p><div class="fna-tpl-actions">';
			if ( $link_edit && current_user_can( 'editorialos_manage' ) ) {
				echo '<a class="fna-btn" href="' . esc_url( admin_url( 'admin.php?page=editorialos-homepage&template=' . $k ) ) . '">' . ( $k === $edit ? 'Editing' : 'Edit layout' ) . '</a>';
			}
			echo '<a class="fna-btn fna-btn--ghost" href="' . esc_url( add_query_arg( 'editorialos_template', $k, home_url( '/' ) ) ) . '" target="_blank" rel="noopener">Preview ↗</a>';
			if ( $k !== $active && current_user_can( 'editorialos_manage_templates' ) ) {
				Admin::form_open( 'template', 'class="fna-inline-form"' );
				echo '<input type="hidden" name="home_template" value="' . esc_attr( $k ) . '"><button class="fna-btn fna-btn--accent" data-confirm="Switch the live homepage to ' . esc_attr( $t[0] ) . '? The whole site takes on its look.">Use this template</button></form>';
			}
			echo '</div></div>';
		}
		echo '</div>';
	}

	/* ------------------------------------------------------------------ Homepage Builder */

	public static function homepage() {
		$active = (string) Settings::get( 'home_template', 'global' );
		$edit   = isset( $_GET['template'] ) ? sanitize_key( wp_unslash( $_GET['template'] ) ) : $active; // phpcs:ignore WordPress.Security.NonceVerification
		$edit   = isset( Homepage::TEMPLATES[ $edit ] ) ? $edit : 'global';
		$prev   = isset( $_GET['fna_preview'] ) ? sanitize_key( wp_unslash( $_GET['fna_preview'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$front  = 'page' === get_option( 'show_on_front' ) && get_option( 'page_on_front' );
		Admin::head( 'Homepage builder', 'Each template keeps its own list of sections. Add, remove, reorder and point each section at the stories it should show — latest, a category, a topic, a location, a flag such as Editor’s picks, or stories you pick by hand.' );
		if ( $prev ) {
			echo '<div class="fna-notice fna-notice--ok">Saved. <a href="' . esc_url( add_query_arg( 'editorialos_template', $prev, home_url( '/' ) ) ) . '" target="_blank" rel="noopener"><strong>Open the preview ↗</strong></a></div>';
		}
		if ( $front ) {
			echo '<div class="fna-notice fna-notice--warn">Your homepage is set to a static page (Settings › Reading). Sumcoders Newsroom shows its template on the front page anyway; the static page keeps its own URL.</div>';
		}
		self::template_cards( $active, $edit );

		$terms = array();
		foreach ( array( 'category', 'post_tag', 'editorialos_topic', 'editorialos_location', 'editorialos_industry', 'editorialos_series' ) as $tax ) {
			$terms[ $tax ] = array();
			$list          = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'number' => 300 ) );
			foreach ( is_wp_error( $list ) ? array() : $list as $t ) {
				$terms[ $tax ][] = array( (string) $t->term_id, $t->name );
			}
		}
		$recent = array();
		foreach ( get_posts( array( 'post_type' => Content::story_types(), 'posts_per_page' => 150, 'no_found_rows' => true ) ) as $p ) {
			$recent[] = array( (string) $p->ID, wp_html_excerpt( html_entity_decode( get_the_title( $p ), ENT_QUOTES ), 80, '…' ) );
		}
		$config = array(
			'sections'  => Homepage::sections( $edit ),
			'types'     => array_map( static fn( $t ) => array( 'label' => $t[0], 'source' => $t[1], 'count' => $t[2], 'desc' => $t[3] ), Homepage::TYPES ),
			'sources'   => Homepage::SOURCES,
			'terms'     => $terms,
			'formats'   => Content::FORMATS,
			'flags'     => Homepage::FLAGS,
			'postTypes' => array( 'post' => 'Stories', 'editorialos_brief' => '60-second briefs', 'editorialos_mreport' => 'Market reports' ),
			'posts'     => $recent,
			'adSlots'   => array_intersect_key( \EditorialOS\Newsroom\Ads::SLOTS, array_flip( \EditorialOS\Newsroom\Ads::HOME_SLOTS ) ),
		);
		echo '<section class="fna-card"><div class="fna-card-head"><h2>' . esc_html( Homepage::TEMPLATES[ $edit ][0] ) . ' sections</h2><span class="fna-muted">Drag to reorder, or use the arrows.</span></div>';
		Admin::form_open( 'homepage', 'id="fna-home-form"' );
		echo '<input type="hidden" name="template" value="' . esc_attr( $edit ) . '"><input type="hidden" name="sections" id="fna-sections-json" value="">';
		wp_print_inline_script_tag( wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/json', 'id' => 'fna-home-config' ) );
		echo '<ol class="fna-sections" id="fna-sections"></ol>';
		echo '<div class="fna-add"><label class="fna-field"><span>Add a section</span><select id="fna-add-type">';
		foreach ( Homepage::TYPES as $k => $t ) {
			printf( '<option value="%s">%s</option>', esc_attr( $k ), esc_html( $t[0] ) );
		}
		echo '</select></label><button type="button" class="fna-btn" id="fna-add-btn">Add</button></div>';
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save layout</button><button class="fna-btn" name="preview" value="1">Save &amp; preview</button><button class="fna-btn fna-btn--ghost" name="reset" value="1" data-confirm="Replace this template’s layout with its default sections?">Reset to default</button></div></form></section>';
	}

	/* ------------------------------------------------------------------ Frontend Templates */

	public static function templates() {
		$active = (string) Settings::get( 'home_template', 'global' );
		Admin::head( 'Frontend templates', 'The homepage template also sets the skin for the whole site — mastheads, section headings, cards and colours follow it. Below it, choose the header and footer layout and the type.' );
		self::template_cards( $active );
		$manage = current_user_can( 'editorialos_manage' );
		// Story page layouts
		$cur    = (string) Settings::get( 'single_layout', 'standard' );
		$sample = get_posts( array( 'post_type' => 'post', 'posts_per_page' => 10, 'no_found_rows' => true ) );
		$sample = array_values( array_filter( $sample, 'has_post_thumbnail' ) );
		$sample = $sample ? $sample[0] : null;
		$info   = array(
			'standard' => array( 'Classic', 'Headline and standfirst, a wide picture, then the text with a sidebar (most read, ads, newsletter).' ),
			'feature'  => array( 'Immersive', 'A full-screen picture with the headline over it, then centred, larger text with a drop cap and no sidebar. Best for big stories and features.' ),
			'wide'     => array( 'Split', 'Headline, standfirst and byline beside the picture, magazine style, then the text with a sidebar.' ),
		);
		echo '<h2 class="fna-h2">Story page layouts</h2><p class="fna-muted">How a single story looks. The default applies to every story; any story can choose another in its <strong>Story</strong> tab in the editor.</p><div class="fna-templates">';
		foreach ( $info as $k => $t ) {
			echo '<div class="fna-tpl' . ( $k === $cur ? ' is-active' : '' ) . '"><div class="fna-lay fna-lay--' . esc_attr( $k ) . '" aria-hidden="true"><i></i><b></b><b></b><b></b><s></s></div><h3>' . esc_html( $t[0] ) . ( $k === $cur ? ' <span class="fna-badge fna-badge--ok">Default</span>' : '' ) . '</h3><p>' . esc_html( $t[1] ) . '</p><div class="fna-tpl-actions">';
			if ( $sample ) {
				echo '<a class="fna-btn fna-btn--ghost" href="' . esc_url( add_query_arg( 'editorialos_layout', $k, get_permalink( $sample ) ) ) . '" target="_blank" rel="noopener">Preview ↗</a>';
			}
			if ( $k !== $cur && current_user_can( 'editorialos_manage' ) ) {
				Admin::form_open( 'settings', 'class="fna-inline-form"' );
				echo '<input type="hidden" name="tab" value="article"><input type="hidden" name="s[single_layout]" value="' . esc_attr( $k ) . '"><button class="fna-btn fna-btn--accent">Use as default</button></form>';
			}
			echo '</div></div>';
		}
		echo '</div>';

		echo '<section class="fna-card"><h2>Layout & type</h2>';
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="' . ( $manage ? 'layout,brand' : 'layout' ) . '">';
		Admin::fields( '', array_merge( array( 'header_layout', 'footer_layout', 'sticky_header', 'show_date_bar' ), $manage ? array( 'typography', 'dark_mode' ) : array() ) );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button><a class="fna-btn fna-btn--ghost" href="' . esc_url( home_url( '/' ) ) . '" target="_blank" rel="noopener">View site ↗</a></div></form></section>';
		$theme = wp_get_theme();
		if ( ! \EditorialOS\Newsroom\Plugin::theme_active() ) {
			echo '<div class="fna-notice fna-notice--warn">The active theme is <strong>' . esc_html( $theme->get( 'Name' ) ) . '</strong>. These templates and layouts are drawn by the Sumcoders Gazette theme; activate it under <a href="' . esc_url( admin_url( 'themes.php' ) ) . '">Appearance › Themes</a>.</div>';
		}
	}

	/* ------------------------------------------------------------------ City Intelligence */

	public static function city() {
		Admin::head( 'City intelligence', 'The home city, the market strip and the city-now panel (traffic, power, weather, notices), and the neighbourhoods readers can follow.' );
		echo '<div class="fna-grid">';
		if ( current_user_can( 'editorialos_manage' ) ) {
			echo '<section class="fna-card fna-span-2"><h2>Home city</h2>';
			Admin::form_open( 'settings' );
			echo '<input type="hidden" name="tab" value="home">';
			Admin::fields( '', array( 'city_name', 'timezone_label' ) );
			echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form></section>';
		}
		$locs = get_terms( array( 'taxonomy' => 'editorialos_location', 'hide_empty' => false, 'orderby' => 'count', 'order' => 'DESC', 'number' => 12 ) );
		echo '<section class="fna-card fna-span-2"><div class="fna-card-head"><h2>Locations</h2><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-taxonomies&tax=editorialos_location' ) ) . '">Manage →</a></div>';
		if ( is_wp_error( $locs ) || ! $locs ) {
			echo '<p class="fna-empty">No locations yet. Add cities and neighbourhoods under Categories & Topics › Locations, then tag stories with them.</p>';
		} else {
			echo '<ul class="fna-rank fna-rank--plain">';
			foreach ( $locs as $t ) {
				echo '<li><a href="' . esc_url( (string) get_term_link( $t ) ) . '" target="_blank" rel="noopener">' . esc_html( $t->name ) . '</a> <small class="fna-muted">' . esc_html( Content::LOCATION_TYPES[ Content::location_type( $t->term_id ) ] ) . '</small><span>' . (int) $t->count . '</span></li>';
			}
			echo '</ul>';
		}
		echo '</section>';
		if ( Plugin::on( 'market' ) ) {
			$d = Market::data();
			echo '<section class="fna-card fna-span-4"><h2>Market strip & city now</h2><p class="fna-muted">You enter these figures; nothing is fetched from outside. Rows in the “City” group fill the city-now panel.' . ( $d['updated'] ? ' Last updated ' . esc_html( human_time_diff( $d['updated'] ) ) . ' ago.' : '' ) . '</p>';
			Admin::form_open( 'market', 'id="fna-market-form"' );
			echo '<input type="hidden" name="items" id="fna-market-json" value="">';
			wp_print_inline_script_tag( wp_json_encode( array( 'items' => $d['items'], 'groups' => Market::GROUPS ), JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/json', 'id' => 'fna-market-config' ) );
			echo '<div class="fna-table-wrap"><table class="fna-table fna-market"><thead><tr><th></th><th>Label</th><th>Value</th><th>Change</th><th>Direction</th><th>Note</th><th>Group</th><th>In ticker</th><th></th></tr></thead><tbody id="fna-market-rows"></tbody></table></div>';
			echo '<p><button type="button" class="fna-btn" id="fna-market-add">Add row</button></p><div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save market data</button></div></form></section>';
		}
		echo '</div>';
	}

	/* ------------------------------------------------------------------ Advertisements */

	public static function ads() {
		Admin::head( 'Advertisements', 'Add a direct-sold banner or message to each placement (scripts are removed; connect Ad Manager or AdSense under Ad networks). Empty placements show nothing. Sponsored stories never show in-article ads.' );
		echo '<section class="fna-card">';
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="ads">';
		Admin::fields( 'ads' );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save placements</button></div></form></section>';
	}

	/* ------------------------------------------------------------------ Subscribers */

	public static function subscribers() {
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		list( $rows, $total ) = Newsletter::page( $status, $search, $paged );
		$st = Newsletter::stats();
		ob_start();
		Admin::action_form( 'editorialos_subs_export', 'editorialos_subs_export', array(), 'class="fna-inline-form"' );
		echo '<button class="fna-btn"' . ( $st['subscribed'] ? '' : ' disabled' ) . '>Export CSV</button></form>';
		Admin::head( 'Subscribers', 'People who signed up through the newsletter forms. Export the list to send with your mail tool; every row carries its own unsubscribe link.', (string) ob_get_clean() );
		echo '<div class="fna-stats">';
		Admin::stat( 'Subscribed', $st['subscribed'], admin_url( 'admin.php?page=editorialos-subscribers&status=subscribed' ) );
		Admin::stat( 'Awaiting confirmation', $st['pending'], admin_url( 'admin.php?page=editorialos-subscribers&status=pending' ) );
		Admin::stat( 'Unsubscribed', $st['unsubscribed'], admin_url( 'admin.php?page=editorialos-subscribers&status=unsubscribed' ) );
		echo '</div><section class="fna-card"><form method="get" class="fna-inline fna-filters"><input type="hidden" name="page" value="editorialos-subscribers"><label class="fna-field"><span>Status</span><select name="status"><option value="">All</option>';
		foreach ( array( 'subscribed', 'pending', 'unsubscribed' ) as $s ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $s ), selected( $status, $s, false ), esc_html( ucfirst( $s ) ) );
		}
		echo '</select></label><label class="fna-field fna-grow"><span>Email contains</span><input type="search" name="s" value="' . esc_attr( $search ) . '"></label><div class="fna-inline-btns"><button class="fna-btn">Filter</button></div></form>';
		if ( ! $rows ) {
			echo '<p class="fna-empty">No subscribers' . ( $status || $search ? ' match this filter' : ' yet' ) . '.</p></section>';
			return;
		}
		Admin::action_form( 'editorialos_subs_delete', 'editorialos_subs_delete', array(), 'data-confirm="Permanently delete the selected subscribers?"' );
		echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th class="fna-cb"><input type="checkbox" data-check-all aria-label="Select all"></th><th>Email</th><th>Status</th><th>Lists</th><th>Source</th><th>Signed up</th></tr></thead><tbody>';
		$lists = Settings::lists();
		foreach ( $rows as $r ) {
			$names = array_map( static fn( $k ) => $lists[ $k ] ?? $k, array_filter( explode( ',', $r->lists ) ) );
			printf(
				'<tr><td class="fna-cb"><input type="checkbox" name="ids[]" value="%d" aria-label="Select %s"></td><td>%s</td><td><span class="fna-badge fna-badge--%s">%s</span></td><td>%s</td><td>%s</td><td>%s</td></tr>',
				(int) $r->id,
				esc_attr( $r->email ),
				esc_html( $r->email ),
				esc_attr( 'subscribed' === $r->status ? 'ok' : ( 'pending' === $r->status ? 'warn' : 'off' ) ),
				esc_html( ucfirst( $r->status ) ),
				esc_html( implode( ', ', $names ) ),
				esc_html( $r->source ),
				esc_html( mysql2date( 'j M Y', $r->created_at ) )
			);
		}
		echo '</tbody></table></div><div class="fna-savebar"><button class="fna-btn fna-btn--danger">Delete selected</button><span class="fna-muted" data-selected-count>0 selected</span></div></form>';
		Admin::pager( $total, 50, $paged, array_filter( array( 'page' => 'editorialos-subscribers', 'status' => $status, 's' => $search ) ) );
		echo '</section>';
	}

	/* ------------------------------------------------------------------ Newsletters */

	public static function newsletters() {
		global $wpdb;
		$t     = Install::table( 'subs' );
		$lists = Settings::lists();
		Admin::head( 'Newsletters', 'The lists readers can join, and the sign-up box shown on articles, the homepage and in the footer.' );
		echo '<div class="fna-stats">';
		foreach ( $lists as $k => $name ) {
			$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE status = 'subscribed' AND FIND_IN_SET(%s, lists)", $k ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			Admin::stat( $name, $n, current_user_can( 'editorialos_manage_subscribers' ) ? admin_url( 'admin.php?page=editorialos-subscribers&status=subscribed' ) : '', 'subscribed' );
		}
		echo '</div>';
		$days = array();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(created_at) AS d, COUNT(*) AS n FROM $t WHERE created_at >= %s GROUP BY DATE(created_at)", gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS ) ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL
		for ( $i = 29; $i >= 0; $i-- ) {
			$d          = gmdate( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
			$days[ $d ] = isset( $rows[ $d ] ) ? (int) $rows[ $d ]->n : 0;
		}
		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2>Sign-ups, last 30 days</h2>';
		if ( array_sum( $days ) ) {
			Admin::chart( 'fna-nl-signups', 'bar', array_map( static fn( $d ) => wp_date( 'j M', strtotime( $d ) ), array_keys( $days ) ), array( array( 'label' => 'Sign-ups', 'data' => array_values( $days ) ) ), 'Newsletter sign-ups per day' );
		} else {
			echo '<p class="fna-empty">No sign-ups in the last 30 days.</p>';
		}
		echo '</section><section class="fna-card fna-span-2"><h2>Lists & sign-up box</h2>';
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="newsletter">';
		Admin::fields( 'newsletter' );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form></section></div>';
	}

	/* ------------------------------------------------------------------ Integrations */

	public static function integrations() {
		$seo = Seo::seo_plugin();
		$wc  = class_exists( 'WooCommerce' );
		Admin::head( 'Integrations', 'Services Sumcoders Newsroom works with. Anything detected here is used automatically.' );
		echo '<div class="fna-integrations">';
		$items = array(
			array( 'SEO plugin', $seo ? $seo . ' is active — Sumcoders Newsroom leaves meta tags, sitemaps and schema to it.' : ( Plugin::on( 'seo' ) ? 'None active — Sumcoders Newsroom prints the meta description, Open Graph, Twitter card and NewsArticle schema itself.' : 'None active, and the Sumcoders Newsroom SEO fallback module is off.' ), (bool) $seo || Plugin::on( 'seo' ) ),
			array( 'WooCommerce', $wc ? 'Active — subscription products can grant premium access (tick “Grants Sumcoders Newsroom premium access” on a product).' : 'Not installed. Premium articles still work with the free-read meter; plans are sold once WooCommerce is installed.', $wc ),
			array( 'Google Analytics 4', Settings::get( 'ga4_id' ) ? 'Measurement ID ' . Settings::get( 'ga4_id' ) . ' — loaded for readers (not for logged-in staff).' : 'Not set. Sumcoders Newsroom’ own analytics work without it.', (bool) Settings::get( 'ga4_id' ) ),
			array( 'Google Search Console', Settings::get( 'gsc_verify' ) ? 'Verification tag is on the homepage.' : 'Not set.', (bool) Settings::get( 'gsc_verify' ) ),
		);
		foreach ( $items as $it ) {
			echo '<div class="fna-card fna-integration"><h3><span class="fna-dot fna-dot--' . ( $it[2] ? 'ok' : 'off' ) . '"></span>' . esc_html( $it[0] ) . '</h3><p>' . esc_html( $it[1] ) . '</p></div>';
		}
		echo '</div>';
		self::log_box_css();

		// Newsletter sync
		if ( Plugin::on( 'newsletter' ) ) {
			echo '<section class="fna-card"><h2>Newsletter sync — Mailchimp or Brevo</h2><p class="fna-muted">Sumcoders Newsroom keeps its own list with double opt-in. Once a reader confirms, they are added to your mail service; unsubscribes are passed on too. Sumcoders Newsroom lists become Mailchimp tags, or Brevo lists through the mapping below. Changes are sent in the background within a minute.</p>';
			Admin::form_open( 'settings' );
			echo '<input type="hidden" name="tab" value="esp">';
			Admin::fields( 'esp' );
			echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form><div class="fna-toolbar">';
			Admin::action_form( 'editorialos_esp_test', 'editorialos_esp_test', array(), 'class="fna-inline-form"' );
			echo '<button class="fna-btn"' . ( \EditorialOS\Newsroom\Esp::provider() ? '' : ' disabled' ) . '>Test connection</button></form>';
			Admin::action_form( 'editorialos_esp_sync_all', 'editorialos_esp_sync_all', array(), 'class="fna-inline-form" data-confirm="Send every subscribed and unsubscribed reader to the mail service now?"' );
			echo '<button class="fna-btn"' . ( \EditorialOS\Newsroom\Esp::provider() ? '' : ' disabled' ) . '>Sync everyone now</button></form></div>';
			$bulk = get_option( 'editorialos_esp_bulk' );
			if ( $bulk ) {
				echo '<p class="fna-muted">Full sync in progress: ' . (int) ( $bulk['ok'] ?? 0 ) . ' done, ' . (int) ( $bulk['bad'] ?? 0 ) . ' failed so far.</p>';
			}
			self::log_box( \EditorialOS\Newsroom\Esp::recent_log(), 'Sync log', 'Problems and test results appear here. Successful single updates are not logged.' );
			echo '</section>';
		}

		// Social auto-posting
		echo '<section class="fna-card"><h2>Social auto-posting</h2><p class="fna-muted">When a story is published for the first time, Sumcoders Newsroom sends it to these webhooks as JSON (title, message, text, url, image, categories, author, breaking). Connect them in Zapier, Make, IFTTT or Buffer to post to X, Facebook, LinkedIn or Telegram. Demo stories are never sent, and a story can opt out in its “SEO & sharing” box.</p>';
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="social_out">';
		Admin::fields( 'social_out' );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form><div class="fna-toolbar">';
		Admin::action_form( 'editorialos_social_test', 'editorialos_social_test', array(), 'class="fna-inline-form"' );
		echo '<button class="fna-btn"' . ( \EditorialOS\Newsroom\Social::hooks() ? '' : ' disabled' ) . '>Send a test</button></form></div>';
		self::log_box( \EditorialOS\Newsroom\Social::recent_log(), 'Delivery log', 'Each published story and test is logged here.' );
		echo '</section>';

		// Reader account page
		$acc = \EditorialOS\Newsroom\Account::url();
		echo '<section class="fna-card"><h2>Reader account page</h2><p class="fna-muted">Readers sign in, see their premium access, and choose their newsletters. Newsletter readers without an account get a private link to it in their confirmation email.</p>';
		if ( $acc ) {
			echo '<p><a class="fna-btn" href="' . esc_url( $acc ) . '" target="_blank" rel="noopener">Open the account page ↗</a> <a class="fna-btn fna-btn--ghost" href="' . esc_url( (string) get_edit_post_link( (int) Settings::get( 'account_page' ) ) ) . '">Edit page</a></p>';
		} else {
			Admin::action_form( 'editorialos_account_create', 'editorialos_account_create' );
			echo '<button class="fna-btn fna-btn--accent">Create the account page</button> <span class="fna-muted">Adds a published page “My account” at /account/ with the [editorialos_account] shortcode.</span></form>';
		}
		echo '</section>';

		echo '<section class="fna-card"><h2>Analytics & verification</h2>';
		Admin::form_open( 'settings' );
		echo '<input type="hidden" name="tab" value="integrations">';
		Admin::fields( 'integrations' );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form></section>';
	}

	private static function log_box_css() {}

	private static function log_box( array $log, $title, $hint ) {
		echo '<details class="fna-log"' . ( $log && ! $log[0]['ok'] ? ' open' : '' ) . '><summary>' . esc_html( $title ) . ' (' . count( $log ) . ')</summary>';
		if ( ! $log ) {
			echo '<p class="fna-muted">' . esc_html( $hint ) . '</p>';
		} else {
			echo '<ul class="fna-feed">';
			foreach ( array_slice( $log, 0, 15 ) as $l ) {
				echo '<li><span class="fna-dot fna-dot--' . ( $l['ok'] ? 'ok' : 'bad' ) . '"></span><div>' . esc_html( $l['m'] ) . '<small>' . esc_html( human_time_diff( (int) $l['t'] ) ) . ' ago</small></div></li>';
			}
			echo '</ul>';
		}
		echo '</details>';
	}

	/* ------------------------------------------------------------------ Demo Manager */

	public static function demo() {
		$state    = Demo::state();
		$profiles = Demo::profiles();
		Admin::head( 'Demo Manager', 'Fill the site with sample content to see how a template works, then remove it — all at once or part by part. Only what the import created is removed: your own posts, pages, media, users, subscribers and categories are never touched, and demo items someone edited are kept as theirs.' );
		echo '<div class="fna-notice fna-notice--warn">Demo stories are <strong>published</strong>: on a live site, readers can see them until you remove them. Demo authors cannot log in, demo subscribers use example.com addresses and are never emailed or synced, and the import sends no notifications or social posts.</div>';
		$c = Demo::counts();
		if ( $state ) {
			$terms = 0;
			foreach ( $c as $k => $n ) {
				if ( str_starts_with( $k, 'term:' ) ) {
					$terms += $n;
				}
			}
			$have   = Demo::installed_groups();
			$counts = array(
				'stories'     => sprintf( '%d stories, %d images, %d terms', $c['post'] ?? 0, $c['attachment'] ?? 0, $terms ),
				'workflow'    => sprintf( '%d drafts at different workflow stages', $c['draft'] ?? 0 ),
				'authors'     => sprintf( '%d author profiles', $c['user'] ?? 0 ),
				'ads'         => sprintf( '%d ads with 30 days of statistics', $c['ad'] ?? 0 ),
				'subscribers' => sprintf( '%d subscribers', $c['subscriber'] ?? 0 ),
				'analytics'   => '30 days of readership sources and devices',
			);
			$incomplete = isset( $state['complete'] ) && ! $state['complete'];
			echo '<section class="fna-card fna-demo-on"><h2>' . esc_html( $profiles[ $state['profile'] ]['label'] ?? $state['profile'] ) . ' demo is installed</h2><p>Imported ' . esc_html( human_time_diff( (int) $state['at'] ) ) . ' ago.' . ( $incomplete ? ' <strong>The import did not finish</strong> — remove it and import again.' : '' ) . '</p>';
			Admin::action_form( 'editorialos_demo_delete', 'editorialos_demo_delete', array(), 'data-confirm="Remove the ticked demo content? This cannot be undone."' );
			echo '<div class="fna-chips fna-demo-groups">';
			foreach ( Demo::GROUPS as $g => $def ) {
				if ( in_array( $g, $have, true ) ) {
					printf( '<label class="fna-chip"><input type="checkbox" name="groups[]" value="%s" checked> <strong>%s</strong>&nbsp;<span class="fna-muted">%s</span></label>', esc_attr( $g ), esc_html( $def[0] ), esc_html( $counts[ $g ] ) );
				}
			}
			echo '</div><p class="fna-muted">Removing stories also removes their images and terms once nothing else uses them, and puts the homepage template back to the one you had.</p><div class="fna-savebar"><button class="fna-btn fna-btn--danger" data-busy="Removing…">Remove ticked</button></form>';
			if ( ! $incomplete ) {
				Admin::action_form( 'editorialos_demo_reinstall', 'editorialos_demo_reinstall', array(), 'class="fna-inline-form" data-confirm="Remove the demo and import it again with fresh dates?"' );
				echo '<button class="fna-btn" data-busy="Reinstalling…">Reinstall with fresh dates</button></form>';
			}
			echo '<a class="fna-btn fna-btn--ghost" href="' . esc_url( home_url( '/' ) ) . '" target="_blank" rel="noopener">View site ↗</a></div></section>';
		}

		// Import
		$parts = array_filter( Demo::STEPS, static fn( $s ) => $s[1] );
		$need  = array( 'ads' => 'ads', 'subscribers' => 'newsletter', 'analytics' => 'analytics' );
		echo '<div class="fna-templates">';
		$d = Demo::data();
		foreach ( $profiles as $k => $p ) {
			echo '<div class="fna-tpl"><div class="fna-tpl-thumb fna-tpl-thumb--' . esc_attr( $p['template'] ) . '" aria-hidden="true"><i></i><i></i><i></i><i></i></div><h3>' . esc_html( $p['label'] ) . '</h3><p>' . esc_html( $p['desc'] ) . '</p><p class="fna-muted">' . count( $p['stories'] ) . ' stories' . ( $p['briefs'] ? ', ' . count( $p['briefs'] ) . ' briefs' : '' ) . ( $p['reports'] ? ', ' . count( $p['reports'] ) . ' market reports' : '' ) . ', ' . count( (array) glob( EDITORIALOS_NEWSROOM_DIR . 'assets/demo/*.jpg' ) ) . ' images, ' . count( $d['desks'] ) . ' desks. Switches the homepage to ' . esc_html( Homepage::TEMPLATES[ $p['template'] ][0] ) . '.</p>';
			if ( $state ) {
				echo '<p class="fna-muted"><em>Remove the installed demo first.</em></p>';
			} else {
				Admin::action_form( 'editorialos_demo_import', 'editorialos_demo_import', array( 'profile' => $k ), 'data-demo-import data-confirm="Import the ' . esc_attr( $p['label'] ) . ' demo? Its stories are published on the live site until you remove them."' );
				echo '<fieldset class="fna-demo-parts"><legend>Also include</legend>';
				foreach ( $parts as $pk => $pd ) {
					$on = ! isset( $need[ $pk ] ) || Plugin::on( $need[ $pk ] );
					printf( '<label class="fna-check"><input type="checkbox" name="parts[]" value="%s" %s %s> %s%s</label>', esc_attr( $pk ), $on ? 'checked' : '', $on ? '' : 'disabled', esc_html( $pd[0] ), $on ? '' : ' <span class="fna-muted">(module off)</span>' );
				}
				echo '</fieldset><button class="fna-btn fna-btn--accent" data-busy="Importing…">Import ' . esc_html( $p['label'] ) . '</button></form>';
			}
			echo '</div>';
		}
		echo '</div>';
		echo '<dialog class="fna-modal" id="fna-demo-progress"><div class="fna-modal-body"><h2>Importing demo content</h2><div class="fna-progress"><i data-bar></i></div><ol class="fna-steps" data-steps></ol><p class="fna-muted" data-note>Keep this page open.</p></div></dialog>';
	}
}
