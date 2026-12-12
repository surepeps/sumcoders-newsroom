<?php
/**
 * Language editions: Nigerian Pidgin, Yoruba, Hausa and Igbo alongside English.
 *
 * - Each story has a language (meta _editorialos_lang; blank = English). Non-English stories also carry an
 *   editorialos_edition term, so /pcm/, /yo/, /ha/ and /ig/ are ordinary taxonomy archives drawn by the theme.
 * - Translations of one story share a translation group (meta _editorialos_tgroup = the source story's ID):
 *   the story page links to them ("Read in …") and prints hreflang alternates.
 * - Reader-facing theme strings are translated on edition pages and translated stories with the
 *   dictionaries below (admins can override any line per language under Settings › Editions).
 *
 * NOTE FOR EDITORS: the Pidgin, Yoruba, Hausa and Igbo strings in DICT were written as a starting
 * point. Have a native-speaker editor review each language before launch, and correct anything in
 * Settings › Editions (overrides win over these built-in strings).
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Editions {

	const TAX     = 'editorialos_edition';
	const VERSION = 1; // bump when the rewrite rules change

	/** code => [English name, native name, html lang / hreflang, title prefix for drafts] */
	const LANGS = array(
		'pcm' => array( 'Pidgin', 'Naijá Pidgin', 'pcm', 'Pidgin' ),
		'yo'  => array( 'Yoruba', 'Yorùbá', 'yo', 'Yorùbá' ),
		'ha'  => array( 'Hausa', 'Hausa', 'ha', 'Hausa' ),
		'ig'  => array( 'Igbo', 'Igbo', 'ig', 'Igbo' ),
	);

	/** Language of the current request ('' = English), worked out once the query is known. */
	private static $current = '';

	/** Per-request merged dictionary for $current. */
	private static $dict = null;

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'editions' => 'Editions' ) );
		add_filter( 'editorialos_settings_group_cap', static fn( $cap, $g ) => 'editions' === $g ? 'editorialos_manage' : $cap, 10, 2 );
		add_filter( 'editorialos_admin_pages', array( __CLASS__, 'admin_page' ) );

		add_action( 'init', array( __CLASS__, 'register' ), 6 );
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'term_link', array( __CLASS__, 'term_link' ), 10, 3 );
		add_action( 'pre_get_posts', array( __CLASS__, 'query' ) );
		add_action( 'wp', array( __CLASS__, 'detect' ) );
		add_filter( 'language_attributes', array( __CLASS__, 'html_lang' ) );
		add_action( 'wp_head', array( __CLASS__, 'hreflang' ), 4 );
		add_action( 'editorialos_article_tools', array( __CLASS__, 'switcher' ) );
		add_action( 'editorialos_header_tools', array( __CLASS__, 'header_switcher' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'editorialos_news_language', array( __CLASS__, 'news_language' ), 10, 2 );

		add_action( 'editorialos_story_box', array( __CLASS__, 'box' ) );
		add_action( 'editorialos_story_save', array( __CLASS__, 'save' ), 10, 3 );
		add_action( 'admin_post_editorialos_edition_draft', array( __CLASS__, 'handle_draft' ) );
	}

	/* ------------------------------------------------------------------ Settings */

	public static function schema( $s ) {
		$opts = array();
		foreach ( self::LANGS as $code => $l ) {
			$opts[ $code ] = $l[0];
		}
		$s += array(
			'editions_enabled'  => array( 'list', array_keys( self::LANGS ), 'editions', 'Language editions in use', $opts ),
			'editions_header'   => array( 'bool', false, 'editions', 'Show an edition switcher in the masthead' ),
			'editions_separate' => array( 'bool', true, 'editions', 'Keep edition stories out of the English homepage, sections and search (they still appear on their edition page and as translations)' ),
		);
		foreach ( self::LANGS as $code => $l ) {
			$s[ 'editions_strings_' . $code ] = array( 'textarea', '', 'editions', $l[0] . ': your own wording for site text (one per line: English text = translation)' );
		}
		return $s;
	}

	/** Enabled edition codes. */
	public static function enabled() {
		return array_values( array_intersect( array_keys( self::LANGS ), (array) Settings::get( 'editions_enabled', array_keys( self::LANGS ) ) ) );
	}

	/* ------------------------------------------------------------------ Taxonomy & URLs */

	public static function register() {
		register_taxonomy(
			self::TAX,
			Content::story_types(),
			array(
				'labels'            => array(
					'name'          => 'Editions',
					'singular_name' => 'Edition',
					'menu_name'     => 'Editions',
				),
				'public'            => true,
				'hierarchical'      => false,
				'show_ui'           => false, // set from the story box, never by hand
				'show_in_rest'      => true,
				'show_admin_column' => false,
				'query_var'         => self::TAX,
				'rewrite'           => array( 'slug' => 'edition', 'with_front' => false ),
			)
		);
		if ( (int) get_option( 'editorialos_editions_v', 0 ) < self::VERSION ) {
			foreach ( self::LANGS as $code => $l ) {
				if ( ! term_exists( $code, self::TAX ) ) {
					wp_insert_term( $l[0], self::TAX, array( 'slug' => $code, 'description' => $l[1] ) );
				}
			}
			update_option( 'editorialos_editions_v', self::VERSION, true );
			update_option( 'editorialos_flush_rules', 1, false );
		}
	}

	/** /pcm/ → the Pidgin edition (and /pcm/page/2/). */
	public static function rewrite() {
		$codes = implode( '|', array_map( 'preg_quote', array_keys( self::LANGS ) ) );
		add_rewrite_rule( '^(' . $codes . ')/?$', 'index.php?' . self::TAX . '=$matches[1]', 'top' );
		add_rewrite_rule( '^(' . $codes . ')/page/([0-9]+)/?$', 'index.php?' . self::TAX . '=$matches[1]&paged=$matches[2]', 'top' );
	}

	public static function term_link( $url, $term, $taxonomy ) {
		return self::TAX === $taxonomy && isset( self::LANGS[ $term->slug ] ) ? home_url( '/' . $term->slug . '/' ) : $url;
	}

	public static function front_url( $code ) {
		return isset( self::LANGS[ $code ] ) ? home_url( '/' . $code . '/' ) : home_url( '/' );
	}

	/** Edition archives list stories; English lists leave edition stories out (setting). */
	public static function query( $q ) {
		if ( is_admin() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) || $q->get( 'editorialos_any_language' ) ) {
			return;
		}
		// Only queries that draw a page: the main query, or lists built while the template renders. Sitemaps keep everything.
		if ( ( ! $q->is_main_query() && ! did_action( 'template_redirect' ) ) || get_query_var( 'editorialos_news_sitemap' ) || get_query_var( 'sitemap' ) || ( $q->is_main_query() && $q->get( 'sitemap' ) ) ) {
			return;
		}
		if ( $q->is_main_query() && $q->is_tax( self::TAX ) ) {
			$q->set( 'post_type', Content::story_types() );
			$q->set( 'posts_per_page', 13 );
			return;
		}
		if ( ! Settings::get( 'editions_separate', true ) || $q->is_singular() || $q->get( self::TAX ) || $q->get( 'p' ) || $q->get( 'post__in' ) || $q->is_feed() && $q->get( self::TAX ) ) {
			return;
		}
		$types = (array) $q->get( 'post_type' );
		if ( $types && ! array_intersect( $types, array_merge( Content::story_types(), array( 'any' ) ) ) ) {
			return; // pages, ads, menus …
		}
		// Inside an edition page or a translated story, the related lists stay in that language.
		if ( '' !== self::$current && ! $q->is_main_query() ) {
			$tq   = (array) $q->get( 'tax_query' );
			$tq[] = array( 'taxonomy' => self::TAX, 'field' => 'slug', 'terms' => array( self::$current ) );
			$q->set( 'tax_query', $tq );
			return;
		}
		if ( ! self::has_edition_stories() ) {
			return; // nothing to keep out yet: skip the extra NOT EXISTS subquery on every list
		}
		$tq   = (array) $q->get( 'tax_query' );
		$tq[] = array( 'taxonomy' => self::TAX, 'operator' => 'NOT EXISTS' );
		$q->set( 'tax_query', $tq );
	}

	/** Does any story carry an edition? (term counts, cached per request) */
	private static function has_edition_stories() {
		static $has = null;
		if ( null === $has ) {
			global $wpdb;
			$has = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND count > 0 LIMIT 1", self::TAX ) );
		}
		return $has;
	}

	/* ------------------------------------------------------------------ Story language */

	/** Language code of a story: '' for English. */
	public static function lang( $post_id ) {
		$l = (string) get_post_meta( $post_id, '_editorialos_lang', true );
		return isset( self::LANGS[ $l ] ) ? $l : '';
	}

	public static function group( $post_id ) {
		return (int) get_post_meta( $post_id, '_editorialos_tgroup', true );
	}

	/** Published stories of a translation group: code ('' = English) => post ID. */
	public static function translations( $post_id ) {
		$g = self::group( $post_id );
		if ( ! $g ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'        => Content::story_types(),
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'posts_per_page'   => 20,
				'no_found_rows'    => true,
				'editorialos_any_language'  => true,
				'meta_query'       => array( array( 'key' => '_editorialos_tgroup', 'value' => (string) $g ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$code = self::lang( $id );
			if ( '' !== $code && ! in_array( $code, self::enabled(), true ) ) {
				continue;
			}
			if ( ! isset( $out[ $code ] ) || (int) $id === (int) $post_id ) {
				$out[ $code ] = (int) $id;
			}
		}
		return $out;
	}

	public static function set_lang( $post_id, $code ) {
		$code = isset( self::LANGS[ $code ] ) ? $code : '';
		if ( '' === $code ) {
			delete_post_meta( $post_id, '_editorialos_lang' );
			wp_set_object_terms( $post_id, array(), self::TAX );
		} else {
			update_post_meta( $post_id, '_editorialos_lang', $code );
			wp_set_object_terms( $post_id, array( $code ), self::TAX );
		}
	}

	/** Put $post_id in the translation group of $source (creating the group on the source). */
	public static function link( $post_id, $source ) {
		$source = (int) $source;
		if ( ! $source || $source === (int) $post_id || ! get_post( $source ) ) {
			delete_post_meta( $post_id, '_editorialos_tgroup' );
			return;
		}
		$g = self::group( $source );
		if ( ! $g ) {
			$g = $source;
			update_post_meta( $source, '_editorialos_tgroup', (string) $g );
		}
		update_post_meta( $post_id, '_editorialos_tgroup', (string) $g );
	}

	/* ------------------------------------------------------------------ Front end */

	/** Decide the request's language once the main query has run. */
	public static function detect() {
		if ( is_admin() ) {
			return;
		}
		$code = '';
		if ( is_tax( self::TAX ) ) {
			$term = get_queried_object();
			$code = $term && isset( self::LANGS[ $term->slug ] ) ? $term->slug : '';
		} elseif ( is_singular( Content::story_types() ) ) {
			$code = self::lang( get_queried_object_id() );
		}
		self::$current = in_array( $code, self::enabled(), true ) ? $code : '';
		if ( '' !== self::$current ) {
			add_filter( 'gettext', array( __CLASS__, 'gettext' ), 20, 3 );
			add_filter( 'ngettext', array( __CLASS__, 'ngettext' ), 20, 5 );
		}
	}

	public static function current() {
		return self::$current;
	}

	public static function html_lang( $out ) {
		if ( '' === self::$current ) {
			return $out;
		}
		$lang = self::LANGS[ self::$current ][2];
		return preg_match( '/lang="[^"]*"/', $out ) ? preg_replace( '/lang="[^"]*"/', 'lang="' . esc_attr( $lang ) . '"', $out ) : $out . ' lang="' . esc_attr( $lang ) . '"';
	}

	public static function hreflang() {
		if ( ! is_singular( Content::story_types() ) ) {
			return;
		}
		$id  = get_queried_object_id();
		$all = self::translations( $id );
		if ( count( $all ) < 2 ) {
			return;
		}
		foreach ( $all as $code => $pid ) {
			printf( "<link rel=\"alternate\" hreflang=\"%s\" href=\"%s\">\n", esc_attr( '' === $code ? 'en' : self::LANGS[ $code ][2] ), esc_url( get_permalink( $pid ) ) );
		}
		$default = $all[''] ?? self::group( $id );
		if ( $default && get_post_status( $default ) === 'publish' ) {
			printf( "<link rel=\"alternate\" hreflang=\"x-default\" href=\"%s\">\n", esc_url( get_permalink( $default ) ) );
		}
	}

	/** "Read in: English · Pidgin · Yorùbá" under the byline. */
	public static function switcher( $id ) {
		$all = self::translations( $id );
		if ( count( $all ) < 2 ) {
			return;
		}
		$links = array();
		foreach ( array_merge( array( '' ), array_keys( self::LANGS ) ) as $code ) {
			if ( ! isset( $all[ $code ] ) ) {
				continue;
			}
			$name = '' === $code ? 'English' : self::LANGS[ $code ][1];
			$lang = '' === $code ? 'en' : self::LANGS[ $code ][2];
			if ( (int) $all[ $code ] === (int) $id ) {
				$links[] = '<strong aria-current="true" lang="' . esc_attr( $lang ) . '">' . esc_html( $name ) . '</strong>';
			} else {
				$links[] = '<a href="' . esc_url( get_permalink( $all[ $code ] ) ) . '" hreflang="' . esc_attr( $lang ) . '" lang="' . esc_attr( $lang ) . '">' . esc_html( $name ) . '</a>';
			}
		}
		echo '<nav class="fn-editions-switch" aria-label="' . esc_attr__( 'Read this story in another language', 'sumcoders-newsroom' ) . '"><span>' . esc_html( self::t( 'Read in:' ) ) . '</span> ' . implode( ' <span aria-hidden="true">·</span> ', $links ) . '</nav>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
	}

	public static function header_switcher() {
		if ( ! Settings::get( 'editions_header', false ) || ! self::enabled() ) {
			return;
		}
		$uid = wp_unique_id( 'fn-ed-' );
		echo '<details class="fn-editions-menu"><summary class="fn-iconbtn" aria-label="' . esc_attr__( 'Editions', 'sumcoders-newsroom' ) . '"><span aria-hidden="true">' . esc_html( '' === self::$current ? 'EN' : strtoupper( self::$current ) ) . '</span></summary><ul id="' . esc_attr( $uid ) . '">';
		echo '<li><a href="' . esc_url( home_url( '/' ) ) . '" lang="en"' . ( '' === self::$current ? ' aria-current="page"' : '' ) . '>English</a></li>';
		foreach ( self::enabled() as $code ) {
			echo '<li><a href="' . esc_url( self::front_url( $code ) ) . '" lang="' . esc_attr( self::LANGS[ $code ][2] ) . '"' . ( $code === self::$current ? ' aria-current="page"' : '' ) . '>' . esc_html( self::LANGS[ $code ][1] ) . '</a></li>';
		}
		echo '</ul></details>';
	}

	public static function assets() {
		$need = Settings::get( 'editions_header', false ) || ( is_singular( Content::story_types() ) && count( self::translations( get_queried_object_id() ) ) > 1 );
		if ( $need ) {
			wp_enqueue_style( 'editorialos-editions', EDITORIALOS_NEWSROOM_URL . 'assets/front/editions.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		}
	}

	/** Google News sitemap language per story (Discovery applies the editorialos_news_language filter). */
	public static function news_language( $lang, $post ) {
		$code = self::lang( is_object( $post ) ? $post->ID : (int) $post );
		return '' === $code ? $lang : self::LANGS[ $code ][2];
	}

	/* ------------------------------------------------------------------ Site text translation */

	/** Built-in reader-facing strings. Review by native speakers before launch (see the file header). */
	const DICT = array(
		'pcm' => array(
			'Search'                                  => 'Find',
			'%d min read'                             => '%d minit to read',
			'Most read'                               => 'Wetin people read pass',
			'Latest'                                  => 'Latest',
			'%s ago'                                  => '%s wey don pass',
			'Top stories'                             => 'Big tori',
			'Stories'                                 => 'Tori',
			'Sign up'                                 => 'Join',
			'Sign in'                                 => 'Enter',
			'Updated'                                 => 'Dem update am',
			'Updated %s'                              => 'Dem update am %s',
			'Trending'                                => 'Wetin dey hot',
			'Trending now'                            => 'Wetin dey hot now',
			'Topics in this story'                    => 'Matter wey dey inside dis tori',
			'Share this story'                        => 'Share dis tori',
			'Share on %s'                             => 'Share for %s',
			'Read the story'                          => 'Read di tori',
			'Read next'                               => 'Read dis one next',
			'Previous story'                          => 'Di tori wey pass',
			'Next story'                              => 'Next tori',
			'More stories'                            => 'More tori',
			'Latest stories'                          => 'Latest tori',
			'Live coverage has ended'                 => 'Di live coverage don end',
			'The first update will appear here.'      => 'Di first update go show for here.',
			'Listen to this story'                    => 'Listen to dis tori',
			'Copy link'                               => 'Copy link',
			'Email address'                           => 'Email address',
			'First published %s.'                     => 'Dem first publish am %s.',
			'Skip to content'                         => 'Waka go di tori',
			'Verified'                                => 'Dem don confam am',
			'Pinned'                                  => 'Dem pin am',
			'More from us'                            => 'More from us',
			'Your account'                            => 'Your account',
			'Choose your city'                        => 'Pick your city',
			'Older'                                   => 'Old ones',
			'Newer'                                   => 'New ones',
			'No stories here yet'                     => 'No tori dey here yet',
			'Something went wrong. Please try again.' => 'Something no work well. Abeg try again.',
			'Subscribing…'                            => 'We dey add you…',
			'Thanks — check your inbox to confirm.'   => 'Thank you — check your email make you confam am.',
			'Please enter a valid email address.'     => 'Abeg put correct email address.',
			'Read in:'                                => 'Read am for:',
			'%s story'                                => '%s tori',
			'%s stories'                              => '%s tori',
		),
		'yo'  => array(
			'Search'                                  => 'Wá a',
			'%d min read'                             => 'Ìṣẹ́jú %d láti kà',
			'Most read'                               => 'Èyí tí a kà jù',
			'Live'                                    => 'Ní tààrà',
			'Latest'                                  => 'Tuntun',
			'Breaking'                                => 'Pàjáwìrì',
			'%s ago'                                  => 'ní %s sẹ́yìn',
			'Top stories'                             => 'Àwọn ìròyìn pàtàkì',
			'Subscribe'                               => 'Forúkọsílẹ̀',
			'Stories'                                 => 'Àwọn ìròyìn',
			'Sign up'                                 => 'Forúkọsílẹ̀',
			'Sign in'                                 => 'Wọlé',
			'Menu'                                    => 'Àkójọ',
			'Updated'                                 => 'A ti ṣe àtúnṣe',
			'Updated %s'                              => 'A ṣe àtúnṣe %s',
			'Update'                                  => 'Àtúnṣe',
			'Trending'                                => 'Gbajúmọ̀',
			'Trending now'                            => 'Gbajúmọ̀ báyìí',
			'Topics in this story'                    => 'Àwọn kókó inú ìròyìn yìí',
			'Share this story'                        => 'Pín ìròyìn yìí',
			'Share on %s'                             => 'Pín lórí %s',
			'Read the story'                          => 'Ka ìròyìn náà',
			'Read next'                               => 'Ka èyí tó kàn',
			'Previous story'                          => 'Ìròyìn tó ṣáájú',
			'Next story'                              => 'Ìròyìn tó kàn',
			'More stories'                            => 'Àwọn ìròyìn míì',
			'Latest stories'                          => 'Àwọn ìròyìn tuntun',
			'Latest updates'                          => 'Àwọn àtúnṣe tuntun',
			'Live coverage has ended'                 => 'Àgbéjáde tààrà ti parí',
			'The first update will appear here.'      => 'Àtúnṣe àkọ́kọ́ yóò hàn níbí.',
			'Listen to this story'                    => 'Tẹ́tí sí ìròyìn yìí',
			'Exclusive'                               => 'Àkànṣe',
			'Sponsored'                               => 'Onígbọ̀wọ́',
			'Breaking news'                           => 'Ìròyìn pàjáwìrì',
			'Copy link'                               => 'Da ìjápọ̀ kọ',
			'Email address'                           => 'Àdírẹ́sì ímeèlì',
			'First published %s.'                     => 'A kọ́kọ́ tẹ̀ ẹ́ jáde ní %s.',
			'Skip to content'                         => 'Lọ sí àkóónú',
			'Video'                                   => 'Fídíò',
			'Verified'                                => 'A ti fìdí rẹ̀ múlẹ̀',
			'Pinned'                                  => 'A ti gbé e sókè',
			'More from us'                            => 'Púpọ̀ sí i láti ọ̀dọ̀ wa',
			'Your account'                            => 'Àkọọ́lẹ̀ rẹ',
			'Choose your city'                        => 'Yan ìlú rẹ',
			'Older'                                   => 'Àtijọ́',
			'Newer'                                   => 'Tuntun jù',
			'No stories here yet'                     => 'Kò sí ìròyìn níbí síbẹ̀',
			'Something went wrong. Please try again.' => 'Nǹkan kan ṣàṣìṣe. Jọ̀wọ́ gbìyànjú lẹ́ẹ̀kan sí i.',
			'Subscribing…'                            => 'À ń forúkọ rẹ sílẹ̀…',
			'Thanks — check your inbox to confirm.'   => 'Ẹ ṣé — wo ímeèlì rẹ láti fìdí rẹ̀ múlẹ̀.',
			'Please enter a valid email address.'     => 'Jọ̀wọ́ tẹ àdírẹ́sì ímeèlì tó tọ́.',
			'Read in:'                                => 'Kà á ní:',
			'%s story'                                => 'Ìròyìn %s',
			'%s stories'                              => 'Ìròyìn %s',
		),
		'ha'  => array(
			'Search'                                  => 'Bincike',
			'%d min read'                             => 'Karatun minti %d',
			'Most read'                               => 'Mafi karantawa',
			'Live'                                    => 'Kai tsaye',
			'Latest'                                  => 'Sabbi',
			'Breaking'                                => 'Labari mai zafi',
			'%s ago'                                  => '%s da suka wuce',
			'Top stories'                             => 'Manyan labarai',
			'Subscribe'                               => 'Yi rajista',
			'Stories'                                 => 'Labarai',
			'Sign up'                                 => 'Yi rajista',
			'Sign in'                                 => 'Shiga',
			'Premium'                                 => 'Na musamman',
			'Updated'                                 => 'An sabunta',
			'Updated %s'                              => 'An sabunta %s',
			'Update'                                  => 'Sabuntawa',
			'Trending'                                => 'Ana tattaunawa',
			'Trending now'                            => 'Abin da ake tattaunawa yanzu',
			'Topics in this story'                    => 'Batutuwa a cikin wannan labari',
			'Share this story'                        => 'Raba wannan labari',
			'Share on %s'                             => 'Raba a %s',
			'Read the story'                          => 'Karanta labarin',
			'Read next'                               => 'Karanta na gaba',
			'Previous story'                          => 'Labarin da ya gabata',
			'Next story'                              => 'Labari na gaba',
			'More stories'                            => 'Karin labarai',
			'Latest stories'                          => 'Sabbin labarai',
			'Latest updates'                          => 'Sabbin bayanai',
			'Live coverage has ended'                 => 'Labarai kai tsaye sun kare',
			'The first update will appear here.'      => 'Bayani na farko zai bayyana a nan.',
			'Listen to this story'                    => 'Saurari wannan labari',
			'Exclusive'                               => 'Kebantacce',
			'Sponsored'                               => 'Tallace-tallace',
			'Breaking news'                           => 'Labari mai zafi',
			'Copy link'                               => 'Kwafi mahada',
			'Email address'                           => 'Adireshin imel',
			'First published %s.'                     => 'An fara wallafa shi %s.',
			'Skip to content'                         => 'Tsallaka zuwa labari',
			'Video'                                   => 'Bidiyo',
			'Verified'                                => 'An tabbatar',
			'Pinned'                                  => 'An lika',
			'More from us'                            => 'Karin bayani daga gare mu',
			'Your account'                            => 'Asusunka',
			'Choose your city'                        => 'Zaɓi garinka',
			'Older'                                   => 'Tsofaffi',
			'Newer'                                   => 'Sabbi',
			'No stories here yet'                     => 'Babu labari a nan tukuna',
			'Something went wrong. Please try again.' => 'An samu matsala. Da fatan za a sake gwadawa.',
			'Subscribing…'                            => 'Ana yin rajista…',
			'Thanks — check your inbox to confirm.'   => 'Mun gode — duba akwatin imel ɗinka don tabbatarwa.',
			'Please enter a valid email address.'     => 'Da fatan za a shigar da adireshin imel daidai.',
			'Read in:'                                => 'Karanta da:',
			'%s story'                                => 'Labari %s',
			'%s stories'                              => 'Labarai %s',
		),
		'ig'  => array(
			'Search'                                  => 'Chọọ',
			'%d min read'                             => 'Nkeji %d ịgụ',
			'Most read'                               => 'Ndị a gụrụ kacha',
			'Live'                                    => 'Ugbu a',
			'Latest'                                  => 'Nke ọhụrụ',
			'Breaking'                                => 'Akụkọ ngwa ngwa',
			'%s ago'                                  => '%s gara aga',
			'Top stories'                             => 'Akụkọ ndị bụ isi',
			'Subscribe'                               => 'Debanye aha',
			'Stories'                                 => 'Akụkọ',
			'Sign up'                                 => 'Debanye aha',
			'Sign in'                                 => 'Banye',
			'Premium'                                 => 'Pụrụ iche',
			'Updated'                                 => 'Emelitere',
			'Updated %s'                              => 'Emelitere %s',
			'Update'                                  => 'Mmelite',
			'Trending'                                => 'Na-ewu ewu',
			'Trending now'                            => 'Na-ewu ewu ugbu a',
			'Topics in this story'                    => 'Isiokwu dị n’akụkọ a',
			'Share this story'                        => 'Kesaa akụkọ a',
			'Share on %s'                             => 'Kesaa na %s',
			'Read the story'                          => 'Gụọ akụkọ ahụ',
			'Read next'                               => 'Gụọ nke na-esote',
			'Previous story'                          => 'Akụkọ gara aga',
			'Next story'                              => 'Akụkọ na-esote',
			'More stories'                            => 'Akụkọ ndị ọzọ',
			'Latest stories'                          => 'Akụkọ ọhụrụ',
			'Latest updates'                          => 'Mmelite ọhụrụ',
			'Live coverage has ended'                 => 'Akụkọ ugbu a akwụsịla',
			'The first update will appear here.'      => 'Mmelite mbụ ga-apụta ebe a.',
			'Listen to this story'                    => 'Gee akụkọ a ntị',
			'Exclusive'                               => 'Naanị anyị',
			'Sponsored'                               => 'Akwụrụ ụgwọ maka ya',
			'Breaking news'                           => 'Akụkọ ngwa ngwa',
			'Copy link'                               => 'Detuo njikọ',
			'Email address'                           => 'Adreesị email',
			'First published %s.'                     => 'E bipụtara ya na mbụ %s.',
			'Skip to content'                         => 'Gaa n’ọdịnaya',
			'Video'                                   => 'Vidiyo',
			'Verified'                                => 'Enyochala ya',
			'Pinned'                                  => 'Atụdoro ya',
			'More from us'                            => 'Ihe ndị ọzọ sitere n’aka anyị',
			'Your account'                            => 'Akaụntụ gị',
			'Choose your city'                        => 'Họrọ obodo gị',
			'Older'                                   => 'Ochie',
			'Newer'                                   => 'Ọhụrụ',
			'No stories here yet'                     => 'Enweghị akụkọ ebe a ugbu a',
			'Something went wrong. Please try again.' => 'Ihe adịghị mma mere. Biko nwaa ọzọ.',
			'Subscribing…'                            => 'Anyị na-edebanye aha gị…',
			'Thanks — check your inbox to confirm.'   => 'Daalụ — lelee igbe email gị ka ị kwado ya.',
			'Please enter a valid email address.'     => 'Biko tinye adreesị email ziri ezi.',
			'Read in:'                                => 'Gụọ ya na:',
			'%s story'                                => 'Akụkọ %s',
			'%s stories'                              => 'Akụkọ %s',
		),
	);

	/** Built-in dictionary for $code with the admin's overrides on top. */
	public static function dictionary( $code ) {
		$d = self::DICT[ $code ] ?? array();
		foreach ( preg_split( '/\R/', (string) Settings::get( 'editions_strings_' . $code, '' ) ) as $line ) {
			$bits = explode( '=', $line, 2 );
			if ( 2 === count( $bits ) && '' !== trim( $bits[0] ) && '' !== trim( $bits[1] ) ) {
				$d[ trim( $bits[0] ) ] = trim( $bits[1] );
			}
		}
		return $d;
	}

	/** Translate a Sumcoders Newsroom string into the current edition (used for our own text too). */
	public static function t( $text ) {
		if ( '' === self::$current ) {
			return $text;
		}
		if ( null === self::$dict ) {
			self::$dict = self::dictionary( self::$current );
		}
		return self::$dict[ $text ] ?? $text;
	}

	public static function gettext( $translation, $text, $domain ) {
		if ( 'sumcoders-gazette' !== $domain && 'sumcoders-newsroom' !== $domain ) {
			return $translation;
		}
		$t = self::t( $text );
		return $t !== $text ? $t : $translation;
	}

	public static function ngettext( $translation, $single, $plural, $number, $domain ) {
		if ( 'sumcoders-gazette' !== $domain && 'sumcoders-newsroom' !== $domain ) {
			return $translation;
		}
		$text = 1 === (int) $number ? $single : $plural;
		$t    = self::t( $text );
		return $t !== $text ? $t : $translation;
	}

	/* ------------------------------------------------------------------ Story box */

	public static function box( $post ) {
		if ( ! in_array( $post->post_type, Content::story_types(), true ) ) {
			return;
		}
		$code   = self::lang( $post->ID );
		$group  = self::group( $post->ID );
		$source = $group && $group !== (int) $post->ID ? $group : 0;
		$all    = $group ? self::translations( $post->ID ) : array();
		?>
		<div class="fn-box-section">
			<p><label for="editorialos_lang"><strong>Language</strong></label>
				<select id="editorialos_lang" name="fn[lang]" class="widefat">
					<option value="">English</option>
					<?php foreach ( self::LANGS as $k => $l ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $code, $k ); ?> <?php disabled( ! in_array( $k, self::enabled(), true ) && $code !== $k ); ?>><?php echo esc_html( $l[0] ); ?></option>
					<?php endforeach; ?>
				</select></p>
			<p><label for="editorialos_translation_of"><strong>Translation of</strong></label>
				<input type="text" id="editorialos_translation_of" name="fn[translation_of]" class="widefat" value="<?php echo $source ? (int) $source : ''; ?>" placeholder="ID or link of the original story">
				<?php if ( $source && get_post( $source ) ) : ?>
					<span class="description">Linked to: <a href="<?php echo esc_url( (string) get_edit_post_link( $source ) ); ?>"><?php echo esc_html( get_the_title( $source ) ); ?></a></span>
				<?php else : ?>
					<span class="description">Leave blank for an original story.</span>
				<?php endif; ?>
			</p>
			<?php if ( count( $all ) > 1 ) : ?>
				<p class="description">Versions: <?php
				$bits = array();
				foreach ( $all as $c => $pid ) {
					$bits[] = '<a href="' . esc_url( (string) get_edit_post_link( $pid ) ) . '">' . esc_html( '' === $c ? 'English' : self::LANGS[ $c ][0] ) . '</a>';
				}
				echo implode( ', ', $bits ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
				?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function save( $post_id, $in, $post ) {
		if ( ! array_key_exists( 'lang', $in ) && ! array_key_exists( 'translation_of', $in ) ) {
			return;
		}
		if ( array_key_exists( 'lang', $in ) ) {
			self::set_lang( $post_id, sanitize_key( (string) $in['lang'] ) );
		}
		if ( array_key_exists( 'translation_of', $in ) ) {
			$raw    = trim( (string) $in['translation_of'] );
			$source = ctype_digit( $raw ) ? (int) $raw : ( $raw ? url_to_postid( esc_url_raw( $raw ) ) : 0 );
			$sp     = $source ? get_post( $source ) : null;
			if ( $sp && in_array( $sp->post_type, Content::story_types(), true ) && current_user_can( 'edit_post', $post_id ) ) {
				self::link( $post_id, $source );
			} elseif ( '' === $raw && self::group( $post_id ) && self::group( $post_id ) !== (int) $post_id ) {
				delete_post_meta( $post_id, '_editorialos_tgroup' );
			}
		}
	}

	/* ------------------------------------------------------------------ Admin */

	public static function admin_page( $p ) {
		return $p + array( 'editorialos-editions' => array( 'Language Editions', 'edit_others_posts', 'Pages_Editions::render', 'editions', 'content', 'translation' ) );
	}

	/** Create a draft translation of $source in $code for the current user. @return int|\WP_Error */
	public static function create_draft( $source, $code ) {
		$src = get_post( $source );
		if ( ! $src || ! in_array( $src->post_type, Content::story_types(), true ) || ! isset( self::LANGS[ $code ] ) ) {
			return new \WP_Error( 'editorialos_editions', 'That story or language does not exist.' );
		}
		$have = self::translations( $src->ID );
		if ( isset( $have[ $code ] ) ) {
			return new \WP_Error( 'editorialos_editions', 'A published ' . self::LANGS[ $code ][0] . ' version already exists.' );
		}
		// An unpublished draft already started? Send the translator there instead of making another.
		$g = self::group( $src->ID ) ? self::group( $src->ID ) : $src->ID;
		$open = get_posts(
			array(
				'post_type'       => $src->post_type,
				'post_status'     => array( 'draft', 'pending', 'future' ),
				'fields'          => 'ids',
				'posts_per_page'  => 1,
				'editorialos_any_language' => true,
				'meta_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array( 'key' => '_editorialos_tgroup', 'value' => (string) $g ),
					array( 'key' => '_editorialos_lang', 'value' => $code ),
				),
			)
		);
		if ( $open ) {
			return (int) $open[0];
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $src->post_type,
					'post_status'  => 'draft',
					'post_author'  => get_current_user_id(),
					'post_title'   => '(' . self::LANGS[ $code ][3] . ') ' . $src->post_title,
					'post_content' => $src->post_content,
					'post_excerpt' => $src->post_excerpt,
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		foreach ( get_object_taxonomies( $src->post_type ) as $tax ) {
			if ( self::TAX === $tax ) {
				continue;
			}
			$terms = wp_get_object_terms( $src->ID, $tax, array( 'fields' => 'ids' ) );
			if ( $terms && ! is_wp_error( $terms ) ) {
				wp_set_object_terms( $id, $terms, $tax );
			}
		}
		$thumb = get_post_thumbnail_id( $src->ID );
		if ( $thumb ) {
			set_post_thumbnail( $id, $thumb );
		}
		foreach ( array( 'kicker', 'subtitle', 'format', 'dateline', 'layout' ) as $k ) {
			$v = Content::meta( $src->ID, $k );
			if ( '' !== $v ) {
				Content::set_meta( $id, $k, $v );
			}
		}
		Content::set_meta( $id, 'assignee', (string) get_current_user_id() );
		self::set_lang( $id, $code );
		self::link( $id, $src->ID );
		Audit::log( 'translation_draft', 'post:' . $id, self::LANGS[ $code ][0] . ' of #' . $src->ID );
		return (int) $id;
	}

	public static function handle_draft() {
		check_admin_referer( 'editorialos_edition_draft' );
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		$source = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;
		$code   = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : '';
		$r      = in_array( $code, self::enabled(), true ) ? self::create_draft( $source, $code ) : new \WP_Error( 'editorialos_editions', 'That edition is switched off.' );
		if ( is_wp_error( $r ) ) {
			Admin\Admin::toast( 'error', $r->get_error_message() );
			wp_safe_redirect( admin_url( 'admin.php?page=editorialos-editions' ) );
			exit;
		}
		Admin\Admin::toast( 'success', 'Translation draft ready. It is assigned to you.' );
		wp_safe_redirect( (string) get_edit_post_link( $r, 'raw' ) );
		exit;
	}

	/** Recent English stories (most read when analytics is on, else newest) and the editions missing for each. */
	public static function untranslated( $limit = 15 ) {
		$ids = array();
		if ( Plugin::on( 'analytics' ) && class_exists( __NAMESPACE__ . '\\Metrics' ) ) {
			$ids = Metrics::top( 60, 7 );
		}
		if ( ! $ids ) {
			$ids = get_posts(
				array(
					'post_type'       => Content::story_types(),
					'post_status'     => 'publish',
					'fields'          => 'ids',
					'posts_per_page'  => 60,
					'no_found_rows'   => true,
					'editorialos_any_language' => true,
					'date_query'      => array( array( 'after' => gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ), 'column' => 'post_date_gmt' ) ),
				)
			);
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( '' !== self::lang( $id ) || get_post_meta( $id, '_editorialos_demo', true ) ) {
				continue;
			}
			$have    = self::translations( $id );
			$missing = array_values( array_diff( self::enabled(), array_keys( $have ) ) );
			if ( $missing ) {
				$out[] = array( 'id' => (int) $id, 'missing' => $missing );
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}
}
