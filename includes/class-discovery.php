<?php
/**
 * Discovery: live search suggestions, the Google News sitemap, and the reader's city feed.
 *
 *   GET /editorialos/v1/suggest?q=…     stories and topics matching a search as it is typed
 *   GET /editorialos/v1/cities          cities readers can pick
 *   GET /editorialos/v1/city?loc=ID     latest stories for a city (and its neighbourhoods)
 *   /news-sitemap.xml                stories published in the last two days, in Google News format
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Discovery {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( 'editorialos_news_sitemap' ) ) );
		add_action( 'template_redirect', array( __CLASS__, 'news_sitemap' ), 0 );
		add_filter( 'robots_txt', array( __CLASS__, 'robots' ), 20, 2 );
		add_action( 'save_post', static fn() => delete_transient( 'editorialos_cities' ) );
		add_action( 'edited_fn_location', static fn() => delete_transient( 'editorialos_cities' ) );
		add_action( 'created_fn_location', static fn() => delete_transient( 'editorialos_cities' ) );
	}

	/* ------------------------------------------------------------------ Search suggestions */

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/suggest',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array( 'q' => array( 'type' => 'string', 'required' => true, 'maxLength' => 200 ) ),
				'callback'            => static fn( $req ) => self::suggest( (string) $req['q'] ),
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/cities',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => self::cities(),
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/city',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array( 'loc' => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ), 'count' => array( 'type' => 'integer', 'default' => 6, 'minimum' => 1, 'maximum' => 12 ) ),
				'callback'            => static fn( $req ) => self::city_feed( (int) $req['loc'], (int) $req['count'] ),
			)
		);
	}

	public static function suggest( $q ) {
		$q = trim( wp_strip_all_tags( $q ) );
		if ( mb_strlen( $q ) < 2 ) {
			return array( 'q' => $q, 'stories' => array(), 'terms' => array() );
		}
		$q   = mb_substr( $q, 0, 80 );
		$key = 'editorialos_sugg2_' . md5( mb_strtolower( $q ) );
		$hit = get_transient( $key );
		if ( false !== $hit ) {
			return $hit;
		}
		if ( ! Guard::rate( 'suggest', 300, HOUR_IN_SECONDS ) ) { // uncached lookups only: each one runs a search and stores a transient
			return array( 'q' => $q, 'stories' => array(), 'terms' => array() );
		}
		$stories = array();
		$posts   = get_posts( array( 'post_type' => Content::story_types(), 's' => $q, 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 6, 'no_found_rows' => true, 'orderby' => 'relevance', 'suppress_filters' => false ) );
		foreach ( $posts as $p ) {
			$thumb     = get_the_post_thumbnail_url( $p, 'thumbnail' );
			$type      = get_post_type_object( $p->post_type );
			$stories[] = array(
				'title'  => html_entity_decode( get_the_title( $p ), ENT_QUOTES ),
				'url'    => get_permalink( $p ),
				'date'   => get_the_date( 'j M Y', $p ),
				'kicker' => (string) Content::meta( $p->ID, 'kicker' ),
				'type'   => 'post' === $p->post_type ? '' : ( $type ? $type->labels->singular_name : '' ),
				'thumb'  => $thumb ? $thumb : '',
			);
		}
		$terms = array();
		$taxes = array_values( array_filter( array( 'category', 'editorialos_topic', 'editorialos_location', 'editorialos_company', 'editorialos_person', 'editorialos_industry' ), 'taxonomy_exists' ) );
		$found = get_terms( array( 'taxonomy' => $taxes, 'name__like' => $q, 'hide_empty' => true, 'number' => 5, 'orderby' => 'count', 'order' => 'DESC' ) );
		foreach ( is_wp_error( $found ) ? array() : $found as $t ) {
			$tax     = get_taxonomy( $t->taxonomy );
			$link    = get_term_link( $t );
			$terms[] = array( 'name' => $t->name, 'kind' => $tax ? $tax->labels->singular_name : '', 'url' => is_wp_error( $link ) ? '' : $link, 'count' => (int) $t->count );
		}
		$out = array( 'q' => $q, 'stories' => $stories, 'terms' => $terms, 'all' => add_query_arg( 's', rawurlencode( $q ), home_url( '/' ) ) );
		set_transient( $key, $out, 5 * MINUTE_IN_SECONDS );
		return $out;
	}

	/* ------------------------------------------------------------------ Cities */

	/** Cities readers can pick: locations typed "city", or top-level locations when none are typed. */
	public static function cities() {
		$list = get_transient( 'editorialos_cities' );
		if ( false !== $list ) {
			return $list;
		}
		$list = array();
		if ( taxonomy_exists( 'editorialos_location' ) ) {
			$all = get_terms( array( 'taxonomy' => 'editorialos_location', 'hide_empty' => false, 'number' => 300 ) );
			$all = is_wp_error( $all ) ? array() : $all;
			foreach ( $all as $t ) {
				if ( 'city' === Content::location_type( $t->term_id ) ) {
					$link   = get_term_link( $t );
					$list[] = array( 'id' => $t->term_id, 'name' => $t->name, 'url' => is_wp_error( $link ) ? '' : $link );
				}
			}
			usort( $list, static fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );
		}
		set_transient( 'editorialos_cities', $list, HOUR_IN_SECONDS );
		return $list;
	}

	/** The home city's location term, if one matches the "Home city" setting. */
	public static function home_city() {
		$name = (string) Settings::get( 'city_name', '' );
		foreach ( self::cities() as $c ) {
			if ( 0 === strcasecmp( $c['name'], $name ) ) {
				return $c;
			}
		}
		return self::cities()[0] ?? null;
	}

	public static function city_feed( $loc, $count = 6 ) {
		$term = get_term( $loc, 'editorialos_location' );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'editorialos_city', 'Unknown city.', array( 'status' => 404 ) );
		}
		$count = min( 12, max( 1, $count ) );
		$key   = 'editorialos_cityfeed_' . $loc . '_' . $count . '_' . (int) get_option( 'editorialos_cache_ver', 1 );
		$out   = get_transient( $key );
		if ( false !== $out ) {
			return $out;
		}
		$posts = get_posts( array( 'post_type' => Content::story_types(), 'has_password' => false, 'posts_per_page' => $count, 'no_found_rows' => true, 'tax_query' => array( array( 'taxonomy' => 'editorialos_location', 'terms' => array( $loc ), 'include_children' => true ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$link  = get_term_link( $term );
		$out   = array(
			'id'      => $term->term_id,
			'name'    => $term->name,
			'url'     => is_wp_error( $link ) ? '' : $link,
			'stories' => array_map(
				static function ( $p ) {
					$where = wp_get_post_terms( $p->ID, 'editorialos_location', array( 'fields' => 'names' ) );
					return array(
						'title' => html_entity_decode( get_the_title( $p ), ENT_QUOTES ),
						'url'   => get_permalink( $p ),
						'ago'   => human_time_diff( (int) get_post_time( 'U', true, $p ) ) . ' ago',
						'where' => is_wp_error( $where ) ? '' : implode( ', ', $where ),
						'thumb' => (string) get_the_post_thumbnail_url( $p, 'medium' ),
					);
				},
				$posts
			),
		);
		set_transient( $key, $out, 5 * MINUTE_IN_SECONDS );
		return $out;
	}

	/* ------------------------------------------------------------------ Google News sitemap */

	/** A dedicated news-sitemap add-on is in charge? */
	public static function other_news_sitemap() {
		return class_exists( 'WPSEO_News' ) || defined( 'WPSEO_NEWS_VERSION' ) || class_exists( '\\RankMathPro\\Sitemap\\News_Sitemap' );
	}

	public static function enabled() {
		return Settings::get( 'news_sitemap', true ) && ! self::other_news_sitemap();
	}

	public static function rewrite() {
		add_rewrite_rule( '^news-sitemap\.xml$', 'index.php?editorialos_news_sitemap=1', 'top' );
	}

	public static function robots( $out, $public ) {
		if ( $public && self::enabled() ) {
			$out .= "\nSitemap: " . home_url( '/news-sitemap.xml' ) . "\n";
		}
		return $out;
	}

	public static function news_sitemap() {
		if ( ! get_query_var( 'editorialos_news_sitemap' ) ) {
			return;
		}
		if ( ! self::enabled() ) {
			status_header( 404 );
			exit;
		}
		$posts = get_posts(
			array(
				'post_type'      => array_values( array_intersect( Content::story_types(), array( 'post', 'editorialos_mreport' ) ) ),
				'posts_per_page' => 1000,
				'no_found_rows'  => true,
				'date_query'     => array( array( 'after' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ), 'column' => 'post_date_gmt' ) ),
			)
		);
		$name = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
		$lang = strtolower( substr( (string) get_bloginfo( 'language' ), 0, 2 ) );
		$x    = static fn( $s ) => htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";
		foreach ( $posts as $p ) {
			if ( Content::meta( $p->ID, 'noindex' ) || get_post_meta( $p->ID, '_editorialos_demo', true ) ) {
				continue;
			}
			echo "<url>\n<loc>" . $x( get_permalink( $p ) ) . "</loc>\n<news:news>\n<news:publication><news:name>" . $x( $name ) . '</news:name><news:language>' . $x( (string) apply_filters( 'editorialos_news_language', $lang ? $lang : 'en', $p ) ) . "</news:language></news:publication>\n<news:publication_date>" . $x( get_post_time( 'c', true, $p ) ) . "</news:publication_date>\n<news:title>" . $x( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ) . "</news:title>\n</news:news>\n</url>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- XML-escaped by $x
		}
		echo '</urlset>';
		exit;
	}
}
