=== Sumcoders Newsroom ===
Contributors: surecoder
Tags: news, newsroom, newspaper, magazine, editorial
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A complete newsroom for WordPress news sites: workflow, breaking news, live blogs, briefs, markets, e-paper, newsletters and more.

== Description ==

Sumcoders Newsroom turns WordPress into a newsroom. It works with any theme.

**Editorial**

* Editorial workflow with stages, assignments, deadlines, reviewers and a newsroom dashboard.
* Newsroom roles (reporter, editor, chief editor…) and staff profiles.
* A focused story editor with autosave (optional; the WordPress editor stays the default).
* Co-authors, story formats, kickers, standfirsts, datelines and three article layouts.
* Fact-checks with ClaimReview schema and a public corrections log.
* Audit log of newsroom actions.

**Coverage**

* Breaking news ticker and flash banner, live blogs with timestamped updates.
* **60-second briefs**: structured "What happened / Why it matters / What's next" briefs with a read-time counter, a "Today in 60 seconds" page grouped by day with section filters, a full-screen swipe mode, listen-aloud and sharing.
* **Markets**: a market strip, a `/markets/` page with top movers, group tabs, 30-day sparklines and charts built from daily history, a currency converter, and market reports with outlook, key takeaways and key figures frozen at publication.
* **E-paper and e-copy**: upload print editions as PDFs, or generate a newspaper-style e-copy PDF from your published stories (front page with teasers and page pointers, section pages in columns, embedded fonts) by hand or automatically every day.
* Video and podcast hubs with a podcast RSS feed.
* Language editions (Pidgin, Yoruba, Hausa, Igbo) with linked translations and hreflang.

**Audience and revenue**

* Newsletter with double opt-in, digests and campaigns; optional Mailchimp or Brevo sync.
* Premium stories with a free-read meter (WooCommerce optional).
* Ad slots, an ad manager with impressions and clicks, Google Ad Manager / AdSense and ads.txt.
* Polls, quizzes, reactions, comment moderation and a contributor portal.
* Installable web app (PWA) and browser push alerts.
* Privacy-friendly article analytics: views, sources, devices, trending and most-read.

**Site tools**

* Drag-and-drop homepage builder with dozens of section types and four templates.
* SEO fallback (meta, Open Graph, NewsArticle schema) when no SEO plugin is active.
* Optional security switches (XML-RPC off, hide user listings, generic login errors) — all off until you turn them on.
* Demo content importer and remover, so you can see a full newsroom in minutes.

== Installation ==

1. Upload the plugin through **Plugins › Add New › Upload Plugin**, or search for "Sumcoders Newsroom".
2. Activate it. Visit any page once so it can finish setting up its tables.
3. Go to **Sumcoders Newsroom** in the admin menu and follow the setup steps. Optionally import demo content.

== Frequently Asked Questions ==

= Does it need a particular theme? =

No. Every feature runs with any theme; pages such as briefs, markets and the e-paper archive use the plugin's own templates. A theme can override them by adding files under `editorialos/` in the theme.

= Does the plugin contact other websites? =

Only when you switch on a feature that needs it. See "External services" below for the full list.

= How do I generate an e-copy? =

Go to **Sumcoders Newsroom › E-paper › Generate an e-copy**, choose the date, stories and layout, then preview or generate. The PDF uses TrueType fonts found on your server; if none are found, upload `DejaVuSerif.ttf` and `DejaVuSerif-Bold.ttf` to `wp-content/uploads/editorialos-fonts/`.

= Where are market charts' numbers from? =

From the market rows you enter (or the optional exchange-rate feed, which is off until you switch it on). The plugin records each row's value once a day and draws charts from that history.

== External services ==

The plugin works without any outside service. The services below are contacted only when an administrator switches on the related feature and, where needed, enters their own account details.

* **ExchangeRate-API (open.er-api.com)** — official currency exchange rates for the data widgets and market strip. Used when "Exchange rates" is switched on in Data widgets; the server requests the latest rates about every 6 hours. No personal data is sent. Terms: https://www.exchangerate-api.com/terms — Privacy: https://www.exchangerate-api.com/privacy
* **Open-Meteo (api.open-meteo.com)** — weather for the weather widget. Used when the weather widget is switched on; the coordinates of the cities you configure are sent. Terms: https://open-meteo.com/en/terms
* **football-data.org (api.football-data.org)** — football scores for the scores widget. Used when an administrator enters a football-data.org API key; the key and the chosen competition are sent. Terms: https://www.football-data.org/about
* **Mailchimp (api.mailchimp.com)** — newsletter list sync. Used when an administrator connects a Mailchimp account; subscribers' email addresses, names and list choices are sent. Terms: https://mailchimp.com/legal/terms/ — Privacy: https://www.intuit.com/privacy/statement/
* **Brevo (api.brevo.com)** — newsletter list sync. Used when an administrator connects a Brevo account; subscribers' email addresses, names and list choices are sent. Terms: https://www.brevo.com/legal/termsofuse/ — Privacy: https://www.brevo.com/legal/privacypolicy/
* **Google Ad Manager and AdSense (securepubads.g.doubleclick.net, pagead2.googlesyndication.com)** — ads. Loaded in visitors' browsers only when an administrator enters an Ad Manager network code or AdSense publisher ID. Terms: https://policies.google.com/terms — Privacy: https://policies.google.com/privacy
* **Google Analytics (www.googletagmanager.com)** — visitor analytics. Loaded in visitors' browsers only when an administrator enters a measurement ID in the SEO settings. Terms: https://marketingplatform.google.com/about/analytics/terms/us/ — Privacy: https://policies.google.com/privacy
* **Browser push services (fcm.googleapis.com, updates.push.services.mozilla.com, web.push.apple.com)** — push alerts. Used when push alerts are switched on and a reader subscribes; alert title, text and link are sent to that reader's browser push service. Google: https://policies.google.com/privacy — Mozilla: https://www.mozilla.org/privacy/ — Apple: https://www.apple.com/legal/privacy/
* **Social webhooks** — when an administrator adds webhook URLs (for example an automation service), the title, link, excerpt and image of newly published stories are sent to those URLs.
* **Connected sites** — when an administrator pairs another site running Sumcoders Newsroom, stories chosen for sharing are exchanged with that site using a signed request.
* **Prebid.js** — when an administrator switches on header bidding, the Prebid.js file they host is loaded, and it contacts the bidders they configure.

== Screenshots ==

1. The newsroom dashboard.
2. The "Today in 60 seconds" briefs page with swipe mode.
3. The markets page with movers, charts and the currency converter.
4. Generating an e-copy.

== Changelog ==

= 1.0.3 =
* Renamed to Sumcoders Newsroom.
* Ad fields accept HTML without scripts; ad networks are connected by their IDs.
* Exchange-rate and weather feeds are off until switched on.
* Staff managers cannot give or edit more access than they have; connected sites no longer create accounts.
* An existing subscriber's lists change only after they confirm by email.
* Protected stories are left out of public search suggestions and feeds.

= 1.0.2 =
* Plugin Check fixes: e-paper uploads use wp_handle_upload(), related briefs and market reports no longer use post__not_in, documented database queries, shorter readme summary.

= 1.0.1 =
* Fact-check verdict labels are now translatable.

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.3 =
Security and privacy fixes. Switch the exchange-rate or weather feed back on if you use it.

== Credits ==

Demo pictures are original illustrations made for this plugin, released under the GPLv2 or later, like the rest of the plugin.
