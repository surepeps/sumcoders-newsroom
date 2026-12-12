<?php
/**
 * Reader navigation and discovery helpers that are always on:
 * breadcrumbs (+ BreadcrumbList schema), previous / next stories, the author ProfilePage schema
 * and an image sitemap at /image-sitemap.xml.
 *
 * Schema and the image sitemap step aside when an SEO plugin is active (Yoast, Rank Math… print their own).
 *
 * Filter editorialos_breadcrumbs ( array $trail ) — each item [label, url]; the last item is the current page (url '').
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Navigation {

	const RULES = 1;

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_action( 'editorialos_main_start', array( __CLASS__, 'breadcrumbs' ) );
		add_action( 'editorialos_article_after', array( __CLASS__, 'prev_next' ) );
		add_action( 'wp_head', array( __CLASS__, 'profile_schema' ), 4 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );

		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( 'editorialos_image_sitemap' ) ) );
		add_action( 'template_redirect', array( __CLASS__, 'image_sitemap' ), 0 );
		add_filter( 'robots_txt', array( __CLASS__, 'robots' ), 21, 2 );
		add_action( 'save_post', array( __CLASS__, 'flush_sitemap' ) );
		add_action( 'deleted_post', array( __CLASS__, 'flush_sitemap' ) );
		if ( (int) get_option( 'editorialos_nav_rules', 0 ) < self::RULES ) {
			update_option( 'editorialos_nav_rules', self::RULES, true );
			update_option( 'editorialos_flush_rules', 1, false );
		}
	}

	public static function schema( $s ) {
		return $s + array(
			'breadcrumbs'   => array( 'bool', true, 'article', 'Show breadcrumbs (Home › Section › Story) above stories and archives' ),
			'prev_next'     => array( 'bool', true, 'article', 'Show previous / next stories under each story' ),
			'image_sitemap' => array( 'bool', true, 'integrations', 'Publish an image sitemap at /image-sitemap.xml (switched off automatically when an SEO plugin is active)' ),
		);
	}

	public static function assets() {
		if ( is_front_page() || ( ! Settings::get( 'breadcrumbs', true ) && ! ( is_singular() && Settings::get( 'prev_next', true ) ) ) ) {
			return;
		}
		wp_enqueue_style( 'editorialos-navigation', EDITORIALOS_NEWSROOM_URL . 'assets/front/navigation.css', array(), EDITORIALOS_NEWSROOM_VERSION );
	}

	/* ------------------------------------------------------------------ Breadcrumbs */

	/** The trail for the current request: [ [label, url], … ], last item = this page. Empty on the front page. */
	public static function trail() {
		if ( is_front_page() ) {
			return array();
		}
		$home  = array( __( 'Home', 'sumcoders-newsroom' ), home_url( '/' ) );
		$trail = array( $home );

		if ( is_singular() ) {
			$post = get_queried_object();
			if ( 'page' === $post->post_type ) {
				foreach ( array_reverse( get_post_ancestors( $post ) ) as $pid ) {
					$trail[] = array( get_the_title( $pid ), get_permalink( $pid ) );
				}
			} else {
				$obj = get_post_type_object( $post->post_type );
				if ( 'post' !== $post->post_type && $obj && $obj->has_archive ) {
					$trail[] = array( $obj->labels->name, get_post_type_archive_link( $post->post_type ) );
				}
				$cat = self::primary_category( $post );
				if ( $cat ) {
					$trail = array_merge( $trail, self::term_chain( $cat ) );
				}
			}
			$trail[] = array( wp_strip_all_tags( get_the_title( $post ) ), '' );
		} elseif ( is_category() || is_tax() || is_tag() ) {
			$term = get_queried_object();
			if ( $term && ! is_wp_error( $term ) ) {
				$chain = self::term_chain( $term );
				array_pop( $chain );
				$trail   = array_merge( $trail, $chain );
				$trail[] = array( $term->name, '' );
			}
		} elseif ( is_author() ) {
			$u       = get_queried_object();
			$trail[] = array( $u ? $u->display_name : __( 'Author', 'sumcoders-newsroom' ), '' );
		} elseif ( is_search() ) {
			/* translators: %s: search words */
			$trail[] = array( sprintf( __( 'Search results for “%s”', 'sumcoders-newsroom' ), get_search_query( false ) ), '' );
		} elseif ( is_post_type_archive() ) {
			$trail[] = array( post_type_archive_title( '', false ), '' );
		} elseif ( is_date() ) {
			$y = (int) get_query_var( 'year' );
			$m = (int) get_query_var( 'monthnum' );
			$d = (int) get_query_var( 'day' );
			if ( $y ) {
				$trail[] = array( (string) $y, ( $m || $d ) ? get_year_link( $y ) : '' );
			}
			if ( $y && $m ) {
				$trail[] = array( wp_date( 'F', mktime( 0, 0, 0, $m, 1, $y ) ), $d ? get_month_link( $y, $m ) : '' );
			}
			if ( $y && $m && $d ) {
				$trail[] = array( (string) $d, '' );
			}
		} elseif ( get_query_var( 'editorialos_breaking' ) ) {
			$trail[] = array( __( 'Breaking news', 'sumcoders-newsroom' ), '' );
		} elseif ( is_404() ) {
			$trail[] = array( __( 'Page not found', 'sumcoders-newsroom' ), '' );
		} elseif ( is_home() ) {
			$pid     = (int) get_option( 'page_for_posts' );
			$trail[] = array( $pid ? get_the_title( $pid ) : __( 'Latest', 'sumcoders-newsroom' ), '' );
		}

		$paged = (int) get_query_var( 'paged' );
		if ( $paged > 1 && count( $trail ) > 1 ) {
			$last = count( $trail ) - 1;
			if ( '' === $trail[ $last ][1] ) {
				$trail[ $last ][1] = self::current_url_without_page();
			}
			/* translators: %d: page number */
			$trail[] = array( sprintf( __( 'Page %d', 'sumcoders-newsroom' ), $paged ), '' );
		}

		$trail = (array) apply_filters( 'editorialos_breadcrumbs', $trail );
		return count( $trail ) > 1 ? array_values( $trail ) : array();
	}

	private static function current_url_without_page() {
		global $wp;
		$path = preg_replace( '#/page/\d+/?$#', '/', '/' . ltrim( (string) $wp->request, '/' ) );
		return home_url( user_trailingslashit( $path ) );
	}

	/** The story's main category: the one the theme shows as its section (Yoast/Rank Math primary when set), else the first. */
	private static function primary_category( $post ) {
		$primary = (int) get_post_meta( $post->ID, '_yoast_wpseo_primary_category', true );
		$primary = $primary ? $primary : (int) get_post_meta( $post->ID, 'rank_math_primary_category', true );
		if ( $primary ) {
			$t = get_term( $primary, 'category' );
			if ( $t && ! is_wp_error( $t ) ) {
				return $t;
			}
		}
		$cats = get_the_category( $post->ID );
		if ( ! $cats ) {
			return null;
		}
		$cats = array_values( array_filter( $cats, static fn( $c ) => 'uncategorized' !== $c->slug ) );
		return $cats ? $cats[0] : null;
	}

	/** Term and its parents, top first, as [label, url] items. */
	private static function term_chain( $term ) {
		$out = array();
		$tax = get_taxonomy( $term->taxonomy );
		if ( $tax && $tax->hierarchical ) {
			foreach ( array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ) as $aid ) {
				$a = get_term( $aid, $term->taxonomy );
				if ( $a && ! is_wp_error( $a ) ) {
					$out[] = array( $a->name, get_term_link( $a ) );
				}
			}
		}
		$link  = get_term_link( $term );
		$out[] = array( $term->name, is_wp_error( $link ) ? '' : $link );
		return $out;
	}

	public static function breadcrumbs() {
		if ( ! Settings::get( 'breadcrumbs', true ) ) {
			return;
		}
		$trail = self::trail();
		if ( ! $trail ) {
			return;
		}
		$last = count( $trail ) - 1;
		echo '<nav class="fn-crumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'sumcoders-newsroom' ) . '"><div class="fn-wrap"><ol class="fn-crumbs__list">';
		foreach ( $trail as $i => $item ) {
			$label = wp_strip_all_tags( (string) $item[0] );
			if ( $i === $last || '' === (string) $item[1] ) {
				printf( '<li%s><span>%s</span></li>', $i === $last ? ' aria-current="page"' : '', esc_html( $label ) );
			} else {
				printf( '<li><a href="%s">%s</a></li>', esc_url( $item[1] ), esc_html( $label ) );
			}
		}
		echo '</ol></div></nav>';

		if ( Seo::seo_plugin() ) {
			return; // the SEO plugin prints its own BreadcrumbList
		}
		$items = array();
		foreach ( $trail as $i => $item ) {
			$el = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => wp_strip_all_tags( (string) $item[0] ),
			);
			$url = $i === $last ? self::canonical_here() : (string) $item[1];
			if ( $url ) {
				$el['item'] = $url;
			}
			$items[] = $el;
		}
		wp_print_inline_script_tag( wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items ), JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/ld+json' ) );
	}

	private static function canonical_here() {
		if ( is_singular() ) {
			return (string) get_permalink( get_queried_object_id() );
		}
		if ( is_category() || is_tax() || is_tag() ) {
			$l = get_term_link( get_queried_object() );
			return is_wp_error( $l ) ? '' : $l;
		}
		if ( is_author() ) {
			return get_author_posts_url( get_queried_object_id() );
		}
		return '';
	}

	/* ------------------------------------------------------------------ Previous / next */

	public static function prev_next( $id ) {
		if ( ! Settings::get( 'prev_next', true ) ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- get_adjacent_post reads the global post; it is the current story already
		$prev = get_adjacent_post( false, '', true );
		$next = get_adjacent_post( false, '', false );
		if ( ! $prev && ! $next ) {
			return;
		}
		echo '<nav class="fn-pn fn-wrap" aria-label="' . esc_attr__( 'More stories', 'sumcoders-newsroom' ) . '">';
		foreach ( array( 'prev' => $prev, 'next' => $next ) as $dir => $p ) {
			if ( ! $p ) {
				echo '<span class="fn-pn__gap" aria-hidden="true"></span>';
				continue;
			}
			$label = 'prev' === $dir ? __( 'Previous story', 'sumcoders-newsroom' ) : __( 'Next story', 'sumcoders-newsroom' );
			$img   = has_post_thumbnail( $p ) ? get_the_post_thumbnail( $p, 'fn-square', array( 'loading' => 'lazy', 'alt' => '', 'class' => 'fn-pn__img', 'sizes' => '96px' ) ) : '';
			printf(
				'<a class="fn-pn__item fn-pn__item--%1$s" href="%2$s" rel="%1$s">%3$s<span class="fn-pn__text"><span class="fn-pn__label">%4$s</span><span class="fn-pn__title">%5$s</span></span></a>',
				esc_attr( $dir ),
				esc_url( get_permalink( $p ) ),
				$img, // phpcs:ignore WordPress.Security.EscapeOutput -- core image markup
				esc_html( $label ),
				esc_html( wp_strip_all_tags( get_the_title( $p ) ) )
			);
		}
		echo '</nav>';
	}

	/* ------------------------------------------------------------------ Author ProfilePage */

	public static function profile_schema() {
		if ( ! is_author() || Seo::seo_plugin() ) {
			return;
		}
		$person = Seo::person( get_queried_object_id() );
		if ( ! $person ) {
			return;
		}
		$ld = array(
			'@context'   => 'https://schema.org',
			'@type'      => 'ProfilePage',
			'url'        => get_author_posts_url( get_queried_object_id() ),
			'mainEntity' => $person,
		);
		wp_print_inline_script_tag( wp_json_encode( $ld, JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/ld+json' ) );
	}

	/* ------------------------------------------------------------------ Image sitemap */

	public static function image_sitemap_enabled() {
		return Settings::get( 'image_sitemap', true ) && ! Seo::seo_plugin();
	}

	public static function rewrite() {
		add_rewrite_rule( '^image-sitemap\.xml$', 'index.php?editorialos_image_sitemap=1', 'top' );
	}

	public static function robots( $out, $public ) {
		if ( $public && self::image_sitemap_enabled() ) {
			$out .= "\nSitemap: " . home_url( '/image-sitemap.xml' ) . "\n";
		}
		return $out;
	}

	public static function image_sitemap() {
		if ( ! get_query_var( 'editorialos_image_sitemap' ) ) {
			return;
		}
		if ( ! self::image_sitemap_enabled() ) {
			status_header( 404 );
			exit;
		}
		$xml = get_transient( 'editorialos_image_sitemap' );
		if ( false === $xml ) {
			$xml = self::build_image_sitemap();
			set_transient( 'editorialos_image_sitemap', $xml, HOUR_IN_SECONDS );
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput -- XML built with htmlspecialchars below
		exit;
	}

	private static function build_image_sitemap() {
		$posts = get_posts(
			array(
				'post_type'      => Content::story_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 1000,
				'no_found_rows'  => true,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		$x   = static fn( $s ) => htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
		foreach ( $posts as $p ) {
			if ( Content::meta( $p->ID, 'noindex' ) || get_post_meta( $p->ID, '_editorialos_demo', true ) ) {
				continue;
			}
			$imgs  = array();
			$thumb = get_the_post_thumbnail_url( $p, 'full' );
			if ( $thumb ) {
				$imgs[] = $thumb;
			}
			if ( preg_match_all( '/<img\b[^>]*\bsrc=["\']([^"\']+)["\']/i', (string) $p->post_content, $m ) ) {
				foreach ( $m[1] as $src ) {
					$src = html_entity_decode( $src, ENT_QUOTES );
					if ( preg_match( '#^https?://#i', $src ) ) {
						$imgs[] = $src;
					}
				}
			}
			$imgs = array_slice( array_values( array_unique( $imgs ) ), 0, 20 );
			if ( ! $imgs ) {
				continue;
			}
			$out .= '<url><loc>' . $x( get_permalink( $p ) ) . '</loc>';
			foreach ( $imgs as $src ) {
				$out .= '<image:image><image:loc>' . $x( $src ) . '</image:loc></image:image>';
			}
			$out .= "</url>\n";
		}
		return $out . '</urlset>';
	}

	/** Called when content changes, so the sitemap is rebuilt on the next request. */
	public static function flush_sitemap() {
		delete_transient( 'editorialos_image_sitemap' );
	}
}
