<?php
/**
 * SEO fallback: description, Open Graph, Twitter card and NewsArticle schema — only when no SEO plugin
 * is active, so nothing is printed twice. GA4 and Search Console verification are separate settings.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Seo {

	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'integrations' ), 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'analytics' ) );
		add_action( 'wp_head', array( __CLASS__, 'head' ), 3 );
	}

	/** Name of the active SEO plugin, or ''. */
	public static function seo_plugin() {
		$checks = array(
			'Yoast SEO'          => defined( 'WPSEO_VERSION' ),
			'Rank Math'          => defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ),
			'All in One SEO'     => defined( 'AIOSEO_VERSION' ),
			'SEOPress'           => defined( 'SEOPRESS_VERSION' ),
			'The SEO Framework'  => defined( 'THE_SEO_FRAMEWORK_VERSION' ),
			'Slim SEO'           => defined( 'SLIM_SEO_VER' ),
		);
		foreach ( $checks as $name => $on ) {
			if ( $on ) {
				return $name;
			}
		}
		return '';
	}

	public static function integrations() {
		$gsc = (string) Settings::get( 'gsc_verify', '' );
		if ( $gsc && is_front_page() ) {
			printf( "<meta name=\"google-site-verification\" content=\"%s\">\n", esc_attr( $gsc ) );
		}
	}

	/** Google Analytics 4 (gtag.js), for visitors only; editors are not counted. */
	public static function analytics() {
		$ga = (string) Settings::get( 'ga4_id', '' );
		if ( ! $ga || ! preg_match( '/^G-[A-Z0-9]{4,16}$/', $ga ) || ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) ) {
			return;
		}
		wp_enqueue_script( 'editorialos-gtag', 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $ga ), array(), null, array( 'strategy' => 'async', 'in_footer' => false ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's own versioned loader
		wp_add_inline_script( 'editorialos-gtag', 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag("js",new Date());gtag("config",' . wp_json_encode( $ga ) . ');', 'before' );
	}

	public static function head() {
		if ( self::seo_plugin() ) {
			return;
		}
		$site  = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
		$meta  = array();
		$ld    = null;
		if ( is_singular() ) {
			$post  = get_queried_object();
			$desc  = Content::meta( $post->ID, 'subtitle' );
			$desc  = $desc ? $desc : ( has_excerpt( $post ) ? get_the_excerpt( $post ) : wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 30, '…' ) );
			$img   = get_the_post_thumbnail_url( $post, 'large' );
			$meta  = array(
				'description'         => $desc,
				'og:type'             => 'article',
				'og:title'            => get_the_title( $post ),
				'og:description'      => $desc,
				'og:url'              => get_permalink( $post ),
				'og:image'            => $img,
				'article:published_time' => get_post_time( 'c', true, $post ),
				'article:modified_time'  => get_post_modified_time( 'c', true, $post ),
				'twitter:card'        => $img ? 'summary_large_image' : 'summary',
			);
			if ( in_array( $post->post_type, Content::story_types(), true ) ) {
				$author = get_userdata( $post->post_author );
				$ld     = array(
					'@context'         => 'https://schema.org',
					'@type'            => Content::meta( $post->ID, 'live' ) ? 'LiveBlogPosting' : ( 'opinion' === Content::meta( $post->ID, 'format' ) ? 'OpinionNewsArticle' : ( 'analysis' === Content::meta( $post->ID, 'format' ) ? 'AnalysisNewsArticle' : 'NewsArticle' ) ),
					'headline'         => wp_strip_all_tags( get_the_title( $post ) ),
					'description'      => $desc,
					'datePublished'    => get_post_time( 'c', true, $post ),
					'dateModified'     => get_post_modified_time( 'c', true, $post ),
					'mainEntityOfPage' => get_permalink( $post ),
					'author'           => $author ? self::people( Content::authors( $post->ID ) ) : null,
					'publisher'        => self::org(),
					'isAccessibleForFree' => ! ( Plugin::on( 'paywall' ) && Content::meta( $post->ID, 'premium' ) ),
				);
				if ( $img ) {
					$ld['image'] = array( $img );
				}
				if ( Content::meta( $post->ID, 'live' ) ) {
					$ld['coverageStartTime'] = get_post_time( 'c', true, $post );
				}
				if ( ! $ld['isAccessibleForFree'] ) {
					$ld['hasPart'] = array( '@type' => 'WebPageElement', 'isAccessibleForFree' => false, 'cssSelector' => '.fn-premium-body' );
				}
				$ld = array_filter( $ld, static fn( $v ) => null !== $v );
				/** Modules add to the story schema (corrections, live updates, fact-checks). */
				$ld = apply_filters( 'editorialos_article_schema', $ld, $post );
			}
		} elseif ( is_front_page() ) {
			$meta = array(
				'description'    => (string) Settings::get( 'brand_tagline' ),
				'og:type'        => 'website',
				'og:title'       => $site,
				'og:description' => (string) Settings::get( 'brand_tagline' ),
				'og:url'         => home_url( '/' ),
			);
			if ( Settings::get( 'org_logo_schema', true ) ) {
				$ld = array( '@context' => 'https://schema.org' ) + self::org();
			}
		} elseif ( is_category() || is_tax() || is_tag() ) {
			$term = get_queried_object();
			$meta = array(
				'description'    => $term->description ? wp_strip_all_tags( $term->description ) : sprintf( '%s — latest from %s', $term->name, $site ),
				'og:type'        => 'website',
				'og:title'       => $term->name . ' — ' . $site,
				'og:url'         => get_term_link( $term ),
			);
		}
		if ( ! $meta ) {
			return;
		}
		$meta['og:site_name'] = $site;
		$meta['og:locale']    = get_locale();
		foreach ( $meta as $k => $v ) {
			if ( '' === (string) $v || false === $v ) {
				continue;
			}
			$attr = str_starts_with( $k, 'og:' ) || str_starts_with( $k, 'article:' ) ? 'property' : 'name';
			printf( "<meta %s=\"%s\" content=\"%s\">\n", esc_attr( $attr ), esc_attr( $k ), esc_attr( wp_strip_all_tags( (string) $v ) ) );
		}
		if ( $ld ) {
			wp_print_inline_script_tag( wp_json_encode( $ld, JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/ld+json' ) );
		}
	}

	/** A byline person as schema.org Person: name, profile URL, job title, photo and social profiles. */
	public static function person( $user_id ) {
		$u = get_userdata( (int) $user_id );
		if ( ! $u ) {
			return null;
		}
		$photo = (int) get_user_meta( $u->ID, 'editorialos_photo', true );
		$img   = $photo ? wp_get_attachment_image_url( $photo, 'medium' ) : get_avatar_url( $u->ID, array( 'size' => 256 ) );
		$same  = array();
		foreach ( array( 'editorialos_social_x', 'editorialos_social_linkedin', 'editorialos_social_instagram' ) as $k ) {
			$v = (string) get_user_meta( $u->ID, $k, true );
			if ( $v ) {
				$same[] = esc_url_raw( $v );
			}
		}
		if ( $u->user_url ) {
			$same[] = esc_url_raw( $u->user_url );
		}
		return array_filter(
			array(
				'@type'       => 'Person',
				'name'        => $u->display_name,
				'url'         => get_author_posts_url( $u->ID ),
				'jobTitle'    => (string) get_user_meta( $u->ID, 'editorialos_job_title', true ),
				'description' => $u->description ? wp_strip_all_tags( $u->description ) : '',
				'image'       => $img ? $img : '',
				'sameAs'      => $same ? array_values( array_unique( $same ) ) : null,
			)
		);
	}

	/** One Person, or a list when the story has co-authors. */
	private static function people( array $ids ) {
		$out = array_values( array_filter( array_map( array( __CLASS__, 'person' ), $ids ) ) );
		if ( ! $out ) {
			return null;
		}
		return 1 === count( $out ) ? $out[0] : $out;
	}

	private static function org() {
		$logo = (int) Settings::get( 'brand_logo', 0 );
		$url  = $logo ? wp_get_attachment_image_url( $logo, 'medium' ) : get_site_icon_url( 512 );
		$same = array_values( array_filter( array_map( static fn( $k ) => Settings::get( 'social_' . $k ), array( 'x', 'facebook', 'instagram', 'linkedin', 'youtube' ) ) ) );
		return array_filter(
			array(
				'@type'  => 'NewsMediaOrganization',
				'name'   => Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' ),
				'url'    => home_url( '/' ),
				'logo'   => $url ? array( '@type' => 'ImageObject', 'url' => $url ) : null,
				'sameAs' => $same ? $same : null,
			)
		);
	}
}
