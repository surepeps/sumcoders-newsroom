<?php
/**
 * One settings option with typed defaults and a sanitiser per field.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'editorialos_settings';

	/** @var array|null */
	private static $cache = null;

	/** @var array keys already looked up again after the modules loaded */
	private static $late = array();

	/**
	 * Field schema: key => [type, default, group, label, extra].
	 * Types: text, textarea, url, color, int, bool, select, list (array of slugs), html (ad code, unfiltered for admins).
	 */
	/** Field schema; modules add fields with the editorialos_settings_schema filter in their init(). */
	public static function schema() {
		return (array) apply_filters( 'editorialos_settings_schema', self::base_schema() );
	}

	private static function base_schema() {
		return array(
			// Brand
			'brand_name'        => array( 'text', '', 'brand', 'Publication name (blank: site title)' ),
			'brand_tagline'     => array( 'text', 'Commercial Intelligence & City Wire', 'brand', 'Tagline' ),
			'brand_logo'        => array( 'int', 0, 'brand', 'Logo (media ID)' ),
			'brand_logo_dark'   => array( 'int', 0, 'brand', 'Logo on dark backgrounds (media ID)' ),
			'accent'            => array( 'color', '#c8102e', 'brand', 'Accent colour' ),
			'ink'               => array( 'color', '#111418', 'brand', 'Ink (text) colour' ),
			'paper'             => array( 'color', '#ffffff', 'brand', 'Paper (background) colour' ),
			'dark_mode'         => array( 'select', 'switch', 'brand', 'Light / dark mode', array( 'switch' => 'Follow the reader’s device, with a light/dark switch', 'light' => 'Always light', 'dark' => 'Always dark' ) ),
			'typography'        => array( 'select', 'editorial', 'brand', 'Typography', array( 'editorial' => 'Editorial — serif headlines, sans text', 'modern' => 'Modern — sans headlines and text', 'classic' => 'Classic — serif headlines and text' ) ),
			// Homepage
			'home_template'     => array( 'select', 'global', 'home', 'Homepage template', array( 'global' => 'Global Wire', 'city' => 'City Pulse', 'capital' => 'Capital Intelligence', 'spotlight' => 'Spotlight' ) ),
			'city_name'         => array( 'text', 'Lagos', 'home', 'Home city' ),
			'timezone_label'    => array( 'text', 'WAT', 'home', 'Time-zone label shown in the masthead' ),
			// Header & footer
			'show_date_bar'     => array( 'bool', true, 'layout', 'Show the date & market bar above the masthead' ),
			'sticky_header'     => array( 'bool', true, 'layout', 'Sticky navigation bar' ),
			'header_layout'     => array( 'select', 'classic', 'layout', 'Header layout', array( 'classic' => 'Classic — centred masthead, navigation below', 'compact' => 'Compact — logo and navigation on one line' ) ),
			'footer_layout'     => array( 'select', 'full', 'layout', 'Footer layout', array( 'full' => 'Full — about, sections, newsletter and links', 'minimal' => 'Minimal — one line with links and copyright' ) ),
			'footer_about'      => array( 'textarea', '', 'layout', 'Footer “About us” text' ),
			'social_x'          => array( 'url', '', 'social', 'X (Twitter) URL' ),
			'social_facebook'   => array( 'url', '', 'social', 'Facebook URL' ),
			'social_instagram'  => array( 'url', '', 'social', 'Instagram URL' ),
			'social_linkedin'   => array( 'url', '', 'social', 'LinkedIn URL' ),
			'social_youtube'    => array( 'url', '', 'social', 'YouTube URL' ),
			'social_whatsapp'   => array( 'url', '', 'social', 'WhatsApp channel URL' ),
			'social_tiktok'     => array( 'url', '', 'social', 'TikTok URL' ),
			'share_buttons'     => array( 'list', array( 'x', 'facebook', 'linkedin', 'whatsapp', 'email', 'copy' ), 'social', 'Share buttons on articles', array( 'x' => 'X', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn', 'whatsapp' => 'WhatsApp', 'telegram' => 'Telegram', 'email' => 'Email', 'copy' => 'Copy link' ) ),
			// Articles
			'single_layout'     => array( 'select', 'standard', 'article', 'Story page layout (each story can choose another in its Story box)', array( 'standard' => 'Classic — headline, picture, text with a sidebar', 'feature' => 'Immersive — full-screen picture with the headline over it', 'wide' => 'Split — headline beside the picture, magazine style' ) ),
			'show_reading_time' => array( 'bool', true, 'article', 'Show reading time' ),
			'show_progress'     => array( 'bool', true, 'article', 'Reading progress bar' ),
			'show_author_box'   => array( 'bool', true, 'article', 'Author box under articles' ),
			'related_count'     => array( 'int', 4, 'article', 'Related stories shown (0 hides them)' ),
			'show_trust_panel'  => array( 'bool', true, 'article', 'Show the “How we reported this” panel (fact-check & corrections)' ),
			// Breaking
			'flash_text'        => array( 'text', '', 'breaking', 'Flash banner text (blank hides it)' ),
			'flash_url'         => array( 'url', '', 'breaking', 'Flash banner link' ),
			'flash_until'       => array( 'int', 0, 'breaking', 'Flash banner expires (unix time, 0 = no expiry)' ),
			'breaking_hours'    => array( 'int', 12, 'breaking', 'A story stays in the breaking ticker for (hours)' ),
			// Newsletter
			'nl_heading'        => array( 'text', 'The Morning Brief', 'newsletter', 'Sign-up heading' ),
			'nl_text'           => array( 'textarea', 'Markets, money and the city in five minutes — every weekday at 6am.', 'newsletter', 'Sign-up text' ),
			'nl_double_optin'   => array( 'bool', true, 'newsletter', 'Send a confirmation email before subscribing (double opt-in)' ),
			'nl_lists'          => array( 'text', 'morning:The Morning Brief, markets:Markets Close, city:City Wire', 'newsletter', 'Lists (key:Name, comma-separated)' ),
			// Paywall
			'free_reads'        => array( 'int', 5, 'paywall', 'Free premium articles per reader per month' ),
			'paywall_heading'   => array( 'text', 'Keep reading with a subscription', 'paywall', 'Paywall heading' ),
			'paywall_text'      => array( 'textarea', 'Independent commercial intelligence, briefings and market data.', 'paywall', 'Paywall text' ),
			'paywall_url'       => array( 'url', '', 'paywall', 'Subscribe page URL (blank: WooCommerce shop or the Subscribe page)' ),
			// Ads
			'ads_label'         => array( 'text', 'Advertisement', 'ads', 'Label above ads' ),
			'ad_header'         => array( 'html', '', 'ads', 'Header leaderboard (728×90)' ),
			'ad_home_mid'       => array( 'html', '', 'ads', 'Homepage position 1 (billboard)' ),
			'ad_sidebar'        => array( 'html', '', 'ads', 'Sidebar (300×250)' ),
			'ad_in_article'     => array( 'html', '', 'ads', 'In-article (after paragraph N)' ),
			'ad_in_article_after' => array( 'int', 4, 'ads', 'Show the in-article ad after paragraph' ),
			'ad_footer'         => array( 'html', '', 'ads', 'Footer banner' ),
			'ad_home_2'         => array( 'html', '', 'ads', 'Homepage position 2' ),
			'ad_home_3'         => array( 'html', '', 'ads', 'Homepage position 3' ),
			'ad_article_top'    => array( 'html', '', 'ads', 'Story: above the text' ),
			'ad_article_end'    => array( 'html', '', 'ads', 'Story: after the text' ),
			'ad_in_article_every' => array( 'int', 0, 'ads', 'Repeat the in-story ad every N paragraphs (0 = once)' ),
			'ad_archive'        => array( 'html', '', 'ads', 'Inside story lists (archives & search)' ),
			'ad_archive_after'  => array( 'int', 4, 'ads', 'Show the list ad after story number' ),
			'ad_anchor'         => array( 'html', '', 'ads', 'Phone anchor bar (320×50)' ),
			// Analytics / integrations
			'ga4_id'            => array( 'text', '', 'integrations', 'Google Analytics 4 measurement ID (G-…)' ),
			'gsc_verify'        => array( 'text', '', 'integrations', 'Google Search Console verification code' ),
			'news_sitemap'      => array( 'bool', true, 'integrations', 'Publish a Google News sitemap at /news-sitemap.xml (switched off automatically when a news-sitemap add-on is active)' ),
			'org_logo_schema'   => array( 'bool', true, 'integrations', 'Publish NewsMediaOrganization schema on the homepage' ),
			// Newsroom
			'composer'          => array( 'bool', false, 'newsroom', 'Write stories in the Sumcoders Newsroom editor (stories built with WordPress blocks still open in the block editor; anyone can switch per story)' ),
			'require_approval'  => array( 'bool', false, 'newsroom', 'Stories must be approved before they can be published (people with approval rights are exempt)' ),
			'notify_email'      => array( 'bool', true, 'newsroom', 'Email newsroom notifications as well as showing them in the bell (each person can opt out on their profile)' ),
			'departments'       => array( 'text', 'news:News, business:Business, markets:Markets, city:City Desk, politics:Politics, photo:Photo & Video, social:Social', 'newsroom', 'Departments (key:Name, comma-separated)' ),
			'archive_after'     => array( 'int', 0, 'newsroom', 'Archive stories automatically after N days (0 = never; a story’s own expiry date still applies)' ),
			// Performance
			'perf_emoji'        => array( 'bool', true, 'performance', 'Remove the WordPress emoji script (browsers draw emoji themselves)' ),
			'perf_embeds'       => array( 'bool', false, 'performance', 'Remove the oEmbed discovery script (other sites cannot embed your stories as cards)' ),
			'perf_preload_fonts' => array( 'bool', true, 'performance', 'Preload the headline and text fonts' ),
			'perf_defer_js'     => array( 'bool', true, 'performance', 'Load the theme script deferred' ),
			'cache_home'        => array( 'bool', true, 'performance', 'Cache the homepage for logged-out readers (refreshed instantly whenever content or settings change)' ),
			'cache_ttl'         => array( 'int', 180, 'performance', 'Homepage cache lifetime in seconds (30–3600)' ),
			// Security
			'sec_hide_version'  => array( 'bool', false, 'security', 'Hide the WordPress version from page source and feeds' ),
			'sec_xmlrpc'        => array( 'bool', false, 'security', 'Switch off XML-RPC (not needed unless you use the old mobile app or Jetpack)' ),
			'sec_user_enum'     => array( 'bool', false, 'security', 'Stop visitors listing user accounts (?author=N scans and the public users API)' ),
			'sec_login_errors'  => array( 'bool', false, 'security', 'Use one generic message for failed logins (does not reveal whether the username exists)' ),
			// Email service (newsletter sync)
			'esp'               => array( 'select', 'none', 'esp', 'Sync subscribers to', array( 'none' => 'Nothing — export CSV by hand', 'mailchimp' => 'Mailchimp', 'brevo' => 'Brevo (Sendinblue)' ) ),
			'mc_key'            => array( 'secret', '', 'esp', 'Mailchimp API key' ),
			'mc_list'           => array( 'text', '', 'esp', 'Mailchimp audience ID' ),
			'brevo_key'         => array( 'secret', '', 'esp', 'Brevo API key' ),
			'brevo_lists'       => array( 'text', '', 'esp', 'Brevo list IDs (Sumcoders Newsroom list key:Brevo list ID, comma-separated, e.g. morning:3, markets:4)' ),
			// Social auto-posting
			'social_auto'       => array( 'bool', false, 'social_out', 'Send each newly published story to the webhooks below' ),
			'social_hooks'      => array( 'textarea', '', 'social_out', 'Webhook URLs, one per line (Zapier, Make, IFTTT, Buffer, n8n…)' ),
			'social_secret'     => array( 'secret', '', 'social_out', 'Signing secret (sent as an HMAC-SHA256 X-EditorialOS-Signature header)' ),
			'social_types'      => array( 'list', array( 'post' ), 'social_out', 'Post types to send', array( 'post' => 'Stories', 'editorialos_brief' => 'Briefs', 'editorialos_mreport' => 'Market reports' ) ),
			// Uninstall
			'uninstall_delete'  => array( 'bool', false, 'uninstall', 'When the plugin is deleted, also delete all Sumcoders Newsroom data (settings, tables, roles, ads, statistics). Stories, pages, media and users are always kept.' ),
			// Reader account
			'account_page'      => array( 'int', 0, 'account', 'Reader account page (page ID)' ),
			// Modules
			'modules_off'       => array( 'list', array(), 'modules', 'Switched-off modules', array_combine( array_keys( Plugin::modules() ), array_column( Plugin::modules(), 'label' ) ) ),
		);
	}

	public static function all() {
		if ( null === self::$cache ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
			$out    = array();
			foreach ( self::schema() as $key => $def ) {
				$out[ $key ] = array_key_exists( $key, $stored ) ? $stored[ $key ] : $def[1];
			}
			self::$cache = $out;
		}
		return self::$cache;
	}

	public static function get( $key, $fallback = null ) {
		$all = self::all();
		if ( ! array_key_exists( $key, $all ) && ! isset( self::$late[ $key ] ) ) {
			self::$late[ $key ] = true; // a module's field read for the first time after it registered: rebuild once
			self::$cache        = null;
			$all                = self::all();
		}
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/** Save a subset of fields; unknown keys are ignored. Returns the saved settings. */
	public static function update( array $input ) {
		$schema = self::schema();
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $input as $key => $value ) {
			if ( isset( $schema[ $key ] ) && 'secret' === $schema[ $key ][0] && '' === trim( (string) $value ) ) {
				continue; // blank keeps the saved secret
			}
			if ( isset( $schema[ $key ] ) && 'secret' === $schema[ $key ][0] && '__clear__' === $value ) {
				$stored[ $key ] = '';
				continue;
			}
			if ( isset( $schema[ $key ] ) ) {
				$stored[ $key ] = self::clean( $schema[ $key ], $value );
			}
		}
		update_option( self::OPTION, $stored, true );
		self::$cache = null;
		return self::all();
	}

	public static function clean( array $def, $value ) {
		switch ( $def[0] ) {
			case 'bool':
				return (bool) $value && 'false' !== $value && '0' !== $value;
			case 'int':
				return max( 0, (int) $value );
			case 'url':
				return esc_url_raw( trim( (string) $value ) );
			case 'color':
				$c = sanitize_hex_color( (string) $value );
				return $c ? $c : $def[1];
			case 'textarea':
				return sanitize_textarea_field( (string) $value );
			case 'select':
				return isset( $def[4][ $value ] ) ? (string) $value : $def[1];
			case 'list':
				$value = is_array( $value ) ? $value : array();
				return array_values( array_intersect( array_map( 'strval', $value ), array_keys( $def[4] ) ) );
			case 'secret':
				return preg_replace( '/[^A-Za-z0-9_\-.:]/', '', (string) $value );
			case 'html':
				return Guard::html( $value );
			default:
				return sanitize_text_field( (string) $value );
		}
	}

	/** Newsletter lists as key => name. */
	public static function lists() {
		$out = array();
		foreach ( explode( ',', (string) self::get( 'nl_lists' ) ) as $pair ) {
			$bits = array_map( 'trim', explode( ':', $pair, 2 ) );
			$key  = sanitize_key( $bits[0] );
			if ( $key ) {
				$out[ $key ] = $bits[1] ?? $key;
			}
		}
		return $out ? $out : array( 'morning' => 'Newsletter' );
	}
}
