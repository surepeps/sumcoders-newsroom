<?php
/**
 * Help & docs: how each part of Sumcoders Newsroom works, for the newsroom and for developers.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

defined( 'ABSPATH' ) || exit;

final class Pages_Help {

	public static function render() {
		$a = static fn( $page, $label ) => '<a href="' . esc_url( admin_url( 'admin.php?page=' . $page ) ) . '">' . esc_html( $label ) . '</a>';
		$sections = array(
			'start'     => array(
				'Getting started',
				'<p>The newsroom is two parts: the <strong>Sumcoders Gazette theme</strong> draws the site, and the <strong>Sumcoders Newsroom</strong> plugin runs the newsroom (workflow, roles, breaking news, live coverage, ads, newsletter, analytics). Keep both up to date and active together.</p><ol><li>Run the ' . $a( 'editorialos-setup', 'setup wizard' ) . ' — name, look, features, newsroom rules, newsletter.</li><li>Create your desks under ' . $a( 'editorialos-taxonomies', 'Categories & Topics' ) . ' and add them to the menu under Appearance › Menus (location “Primary”).</li><li>Arrange the front page in the ' . $a( 'editorialos-homepage', 'Homepage Builder' ) . '.</li><li>Invite your newsroom under ' . $a( 'editorialos-staff', 'Authors & Staff' ) . '.</li><li>Want to see it full first? Import a profile in the ' . $a( 'editorialos-demo', 'Demo Manager' ) . ' and remove it later.</li></ol>',
			),
			'workflow'  => array(
				'Writing & the editorial workflow',
				'<p>Stories move <em>Draft → Pending review → In editorial review → Approved → Scheduled / Published</em>, or back to the writer as <em>Rejected</em> with a note. Archived stories leave the site but are kept.</p><ul><li>Use the <strong>Editorial workflow</strong> box on a story to submit, review, approve or reject, set an assignee, reviewer, deadline and expiry, and leave internal notes.</li><li>The <strong>Sumcoders Newsroom story</strong> box sets the kicker, standfirst, format, layout, dateline, flags (lead, editor’s pick, exclusive, trending, premium…), breaking news, sponsorship and live coverage.</li><li>The <strong>SEO & sharing</strong> box sets the search title and description, canonical URL, noindex, and the social title, message and image. When Yoast, Rank Math or another SEO plugin is active, Sumcoders Newsroom leaves SEO to it.</li><li>Turn on <em>Settings › Newsroom › stories must be approved</em> to stop anyone without approval rights from publishing directly.</li><li>' . $a( 'sumcoders-newsroom', 'Newsroom' ) . ' shows every story in progress by stage; ' . $a( 'editorialos-workflow', 'Editorial Workflow' ) . ' lists your assignments, the review queue and deadlines.</li></ul>',
			),
			'roles'     => array(
				'Roles',
				'<p>Sumcoders Newsroom adds newsroom roles — Publication Admin, Editor-in-Chief, Managing Editor, News Editor, Section Editor, Copy Editor, Fact Checker, Journalist, Reporter, Correspondent, Photographer, Video Editor, Social Media Manager, Ad Manager and Analyst — each with only the rights the job needs. The full table is under ' . $a( 'editorialos-settings&tab=newsroom', 'Settings › Newsroom' ) . '. Suspending someone keeps their account and published stories but stops them logging in.</p>',
			),
			'breaking'  => array(
				'Breaking news & live coverage',
				'<ul><li>' . $a( 'editorialos-breaking', 'Breaking News' ) . ': flag a story with a priority and how long it stays in the ticker. <em>Urgent</em> stories also fill the red flash banner when no banner text is set. The public archive is at <code>/breaking/</code>.</li><li>The flash banner is a single line across every page, with an optional link and expiry.</li><li>Live blogs: tick “This is a live blog” on a story, publish it, then post timestamped updates from ' . $a( 'editorialos-live', 'Live Coverage' ) . '. Readers’ pages pick up new updates within a minute; reviewers can mark updates “Verified”.</li></ul>',
			),
			'homepage'  => array(
				'Homepage, templates & city',
				'<p>Three templates — Global Wire, City Pulse and Capital Intelligence — each keep their own list of sections. A section takes stories from the latest, a category, tag, topic, location, series, format, flag, post type, or stories you pick by hand. The template also sets the site’s skin. Layout, header, footer and type are under ' . $a( 'editorialos-templates', 'Frontend Templates' ) . '.</p><p>Readers can pick their city from the date bar; the <em>Your city</em> homepage section then shows news from there. Cities are the locations of type “City” (or top-level locations).</p>',
			),
			'ads'       => array(
				'Advertising',
				'<p>Each ad in ' . $a( 'editorialos-ads', 'Advertisements' ) . ' has a banner (image + link) or network code, a placement, devices, a schedule, optional categories and a weight. Ads targeted at a category beat run-of-site ads on that category’s pages. When no ad fits a placement, its fallback code (Placements tab) is shown. Impressions count when half an ad is on screen; banner clicks go through a counting redirect. Clicks inside network code are reported by the network.</p>',
			),
			'audience'  => array(
				'Newsletter, subscribers & premium',
				'<ul><li>Sign-up forms use double opt-in by default. Lists are set in ' . $a( 'editorialos-newsletters', 'Newsletters' ) . '; subscribers can be exported as CSV.</li><li>Connect Mailchimp or Brevo under ' . $a( 'editorialos-integrations', 'Integrations' ) . ': confirmed subscribers and unsubscribes are passed on in the background.</li><li>Premium stories show a free-read meter, then a paywall. With WooCommerce, give a product “Sumcoders Newsroom access days”; buying it grants access. Admins can also grant access on a user’s profile.</li><li>The reader account page (<code>[editorialos_account]</code>) lets readers manage their newsletters and see their access.</li></ul>',
			),
			'analytics' => array(
				'Analytics & privacy',
				'<p>Sumcoders Newsroom counts one view when a reader opens a story, plus the traffic source and device type. It sets no cookies for this and stores no IP addresses; the newsroom’s own visits are not counted. Google Analytics, when connected, is loaded for readers only and measures separately.</p>',
			),
			'social'    => array(
				'Social auto-posting (webhooks)',
				'<p>When a story is first published, Sumcoders Newsroom posts this JSON to each webhook URL:</p><pre><code>{ "event": "published", "site": "…", "id": 123, "type": "post",
  "title": "…", "message": "…", "text": "message + url", "url": "…",
  "excerpt": "…", "image": "…", "categories": ["…"], "tags": ["…"],
  "author": "…", "breaking": false, "published": "2026-12-05T09:00:00+00:00" }</code></pre><p>With a signing secret, each request carries <code>X-EditorialOS-Signature: sha256=HMAC_SHA256(body, secret)</code>. In Zapier or Make, map <code>text</code> to the post body and <code>image</code> to the photo.</p>',
			),
			'network'   => array(
				'Connected sites',
				'<p>Connect another Sumcoders Newsroom site under ' . $a( 'editorialos-network', 'Connected sites' ) . ': make a connection code on one site and paste it on the other within 15 minutes. From then on, stories published or updated on one appear on the other with the same text, desk, tags, topics, locations, Sumcoders Newsroom fields, featured image and byline; unpublishing and deleting follow too. Each connection can send, receive, or both, and can hold incoming stories for review. Demo stories are never shared, and a story never travels back to the site it came from.</p><p>Both sites need HTTPS. Requests are signed with a per-connection secret and refused if they are altered, older than five minutes or replayed. Use “Send recent stories” to copy existing stories after connecting.</p>',
			),
			'dev'       => array(
				'For developers',
				'<p>Public REST endpoints (namespace <code>editorialos/v1</code>): <code>breaking</code>, <code>market</code>, <code>feed</code>, <code>live/&lt;id&gt;</code>, <code>suggest?q=</code>, <code>cities</code>, <code>city?loc=</code>, <code>subscribe</code>. Staff-only: <code>dashboard</code>, <code>notifications</code>. The Google News sitemap is <code>/news-sitemap.xml</code>.</p><p>Story fields are post meta with the <code>_editorialos_</code> prefix (use <code>EditorialOS\\Newsroom\\Content::meta()</code>, which also reads older earlier theme fields). Shortcode: <code>[editorialos_account]</code>. Actions: <code>editorialos_subscriber_changed</code>, <code>editorialos_live_added</code>. Theme helpers start with <code>editorialos_</code>.</p><p>Uninstalling the plugin keeps all data unless “delete all Sumcoders Newsroom data” is ticked under ' . $a( 'editorialos-settings&tab=tools', 'Settings › Import / export' ) . '.</p>',
			),
		);
		Admin::head( 'Help & docs', 'How Sumcoders Newsroom works. Theme and plugin by Hassan Tijani .A. (Sumcoders).' );
		echo '<div class="fna-docs"><nav aria-label="Contents">';
		foreach ( $sections as $k => $s ) {
			echo '<a href="#doc-' . esc_attr( $k ) . '">' . esc_html( $s[0] ) . '</a>';
		}
		echo '</nav><article class="fna-card">';
		foreach ( $sections as $k => $s ) {
			echo '<h2 id="doc-' . esc_attr( $k ) . '">' . esc_html( $s[0] ) . '</h2>' . wp_kses_post( $s[1] );
		}
		echo '</article></div>';
	}
}
