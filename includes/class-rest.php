<?php
/**
 * Public read endpoints shared by the theme (load more, location feeds, market strip).
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/feed',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array(
					'taxonomy' => array( 'type' => 'string', 'default' => '' ),
					'term'     => array( 'type' => 'integer', 'default' => 0 ),
					'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1, 'maximum' => 50 ),
					'per_page' => array( 'type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 30 ),
				),
				'callback'            => static function ( $req ) {
					$args = array(
						'post_type'      => Content::story_types(),
						'post_status'    => 'publish',
						'posts_per_page' => (int) $req['per_page'],
						'paged'          => (int) $req['page'],
						'has_password'   => false,
					);
					$tax = sanitize_key( $req['taxonomy'] );
					if ( $tax && ( isset( Content::TAXONOMIES[ $tax ] ) || in_array( $tax, array( 'category', 'post_tag' ), true ) ) && $req['term'] ) {
						$args['tax_query'] = array( array( 'taxonomy' => $tax, 'terms' => array( (int) $req['term'] ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
					}
					$q = new \WP_Query( $args );
					return array(
						'pages' => (int) $q->max_num_pages,
						'items' => array_map( array( __CLASS__, 'card' ), $q->posts ),
					);
				},
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/market',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => Plugin::on( 'market' ) ? Market::data() : array( 'items' => array(), 'updated' => 0 ),
			)
		);
	}

	public static function card( $p ) {
		$cats = get_the_category( $p->ID );
		return array(
			'id'       => $p->ID,
			'title'    => html_entity_decode( get_the_title( $p ), ENT_QUOTES ),
			'url'      => get_permalink( $p ),
			'excerpt'  => wp_strip_all_tags( get_the_excerpt( $p ) ),
			'kicker'   => Content::meta( $p->ID, 'kicker' ),
			'section'  => $cats ? $cats[0]->name : '',
			'time'     => get_post_time( 'c', true, $p ),
			'image'    => get_the_post_thumbnail_url( $p, 'medium_large' ),
			'premium'  => Plugin::on( 'paywall' ) && Content::meta( $p->ID, 'premium' ),
		);
	}
}
