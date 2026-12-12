<?php
/**
 * Module registry and boot.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** Modules that can be switched off in Sumcoders Newsroom › Modules. Core ones are always on. */
	const MODULES = array(
		'breaking'   => array( 'label' => 'Breaking news & live coverage', 'core' => false, 'desc' => 'Breaking ticker, flash banner and live blogs with timestamped updates.' ),
		'newsletter' => array( 'label' => 'Newsletter', 'core' => false, 'desc' => 'Double opt-in sign-up forms, subscriber list and CSV export.' ),
		'analytics'  => array( 'label' => 'Article analytics', 'core' => false, 'desc' => 'Privacy-friendly daily view counts, trending and most-read lists.' ),
		'ads'        => array( 'label' => 'Ad slots', 'core' => false, 'desc' => 'Header, in-article, sidebar and footer ad placements.' ),
		'seo'        => array( 'label' => 'SEO fallback', 'core' => false, 'desc' => 'Meta description, Open Graph, Twitter cards and NewsArticle schema when no SEO plugin is active.' ),
		'market'     => array( 'label' => 'Market data', 'core' => false, 'desc' => 'Market strip, the /markets/ page with movers, charts and a currency converter, and market reports with outlook and key figures.', 'class' => 'Markets' ),
		'city'       => array( 'label' => 'City intelligence', 'core' => false, 'desc' => 'Location hubs, traffic & city notices strip and the briefs post type.' ),
		'paywall'    => array( 'label' => 'Premium & subscriptions', 'core' => false, 'desc' => 'Premium article gating with a free-read meter; plans sold through WooCommerce when it is active.' ),
		'media'      => array( 'label' => 'Media manager', 'core' => false, 'desc' => 'Photographer credits, copyright, media categories, usage tracking and the Sumcoders Newsroom media library.', 'class' => 'Media' ),
		'trust'      => array( 'label' => 'Fact-checks & corrections', 'core' => false, 'desc' => 'ClaimReview fact-check schema, a dated corrections log on each story and a public corrections page.', 'class' => 'Trust' ),
		'app'        => array( 'label' => 'App & push alerts', 'core' => false, 'desc' => 'Installable web app (PWA) with offline reading, and browser push alerts for breaking news.', 'class' => 'Pwa|Push' ),
		'engage'     => array( 'label' => 'Polls, quizzes & reactions', 'core' => false, 'desc' => 'Reader polls, quizzes and emoji reactions on stories.', 'class' => 'Engage' ),
		'moderation' => array( 'label' => 'Comment moderation', 'core' => false, 'desc' => 'Blocked words, link limits, reader reports and a moderation queue for comments.', 'class' => 'Moderation' ),
		'contribute' => array( 'label' => 'Contributor portal', 'core' => false, 'desc' => 'A public form for outside writers to submit stories into the review queue.', 'class' => 'Contribute' ),
		'abtest'     => array( 'label' => 'Headline testing', 'core' => false, 'desc' => 'A/B test alternative headlines on story cards and keep the winner.', 'class' => 'Abtest' ),
		'digest'     => array( 'label' => 'Digests & campaigns', 'core' => false, 'desc' => 'Build and send newsletter digests to audience segments, by hand or on a schedule.', 'class' => 'Digest' ),
		'gam'        => array( 'label' => 'Ad Manager & ads.txt', 'core' => false, 'desc' => 'Google Ad Manager (GPT) and AdSense placements, optional Prebid header bidding, and an ads.txt manager.', 'class' => 'Gam' ),
		'data'       => array( 'label' => 'Data widgets', 'core' => false, 'desc' => 'Live naira exchange rates, fuel prices, weather, football scores and election results.', 'class' => 'Datawidgets' ),
		'hubs'       => array( 'label' => 'Video, podcasts & e-paper', 'core' => false, 'desc' => 'Video and podcast hubs, a podcast RSS feed and a dated e-paper archive.', 'class' => 'Hubs' ),
		'editions'   => array( 'label' => 'Language editions', 'core' => false, 'desc' => 'Pidgin, Yoruba, Hausa and Igbo editions with linked translations and hreflang tags.', 'class' => 'Editions' ),
		'reader'     => array( 'label' => 'Reader tools', 'core' => false, 'desc' => 'Listen to stories (text-to-speech), text size and a WhatsApp channel call-to-action.', 'class' => 'Reader' ),
	);

	/** Always-on core services (loaded when their file exists). */
	const SERVICES = array( 'Navigation', 'Searchlog', 'Snippets', 'Sitepages', 'Reports', 'Briefs' );

	/** Modules, extensible with the editorialos_modules filter. */
	public static function modules() {
		static $m = null;
		if ( null === $m ) {
			$m = (array) apply_filters( 'editorialos_modules', self::MODULES );
		}
		return $m;
	}

	public static function instance() {
		return self::$instance;
	}

	public static function boot() {
		if ( self::$instance ) {
			return;
		}
		self::$instance = new self();

		add_action(
			'init',
			static function () {
				if ( get_option( 'editorialos_flush_rules' ) ) {
					delete_option( 'editorialos_flush_rules' );
					flush_rewrite_rules( false );
				}
			},
			99
		);

		Content::init();
		Workflow::init();
		Notify::init();
		Audit::init();
		Staff::init();
		Hardening::init();
		Dashboard::init();
		Social::init();
		Sync::init();
		add_action( 'rest_api_init', array( 'EditorialOS\\Newsroom\\Admin\\Pages_Compose', 'routes' ) ); // the story editor's autosave and lock (REST runs outside wp-admin)
		Discovery::init();
		Cache::init();
		Account::init();
		Homepage::init();
		Demo::init();
		Rest::init();

		if ( self::on( 'breaking' ) ) {
			Live::init();
		}
		if ( self::on( 'newsletter' ) ) {
			Newsletter::init();
			Esp::init();
		}
		if ( self::on( 'analytics' ) ) {
			Metrics::init();
		}
		if ( self::on( 'ads' ) ) {
			Ads::init();
		}
		if ( self::on( 'seo' ) ) {
			Seo::init();
		}
		if ( self::on( 'paywall' ) ) {
			Paywall::init();
		}
		foreach ( self::SERVICES as $class ) {
			$fq = __NAMESPACE__ . '\\' . $class;
			if ( class_exists( $fq ) ) {
				$fq::init();
			}
		}
		foreach ( self::modules() as $key => $def ) {
			if ( empty( $def['class'] ) || ! self::on( $key ) ) {
				continue;
			}
			foreach ( explode( '|', $def['class'] ) as $class ) {
				$fq = __NAMESPACE__ . '\\' . $class;
				if ( class_exists( $fq ) ) {
					$fq::init();
				}
			}
		}
		Install::maybe_upgrade(); // after the modules, so their editorialos_tables / editorialos_migrate hooks are in place
		do_action( 'editorialos_loaded' );
		if ( is_admin() ) {
			Admin\Admin::init();
		}
	}

	/** Is a module switched on? */
	/** Whether the companion theme (or a child of it) is active. */
	public static function theme_active() {
		return in_array( get_template(), array( 'sumcoders-gazette', 'editorialos' ), true );
	}

	public static function on( $module ) {
		if ( ! isset( self::modules()[ $module ] ) ) {
			return false;
		}
		$off = (array) Settings::get( 'modules_off', array() );
		return ! in_array( $module, $off, true );
	}
}
