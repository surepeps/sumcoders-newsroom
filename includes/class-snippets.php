<?php
/**
 * Reusable article blocks ("snippets") for the Sumcoders Newsroom story editor: a journalist saves a piece of a
 * story (a fact box, a standard disclaimer, a sign-off) under a name and inserts it into later stories.
 * Snippets are private to their author unless shared with the newsroom. WordPress's own reusable blocks
 * (wp_block) are untouched and keep working in the block editor.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Snippets {

	const TYPE = 'editorialos_snippet';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function register() {
		register_post_type(
			self::TYPE,
			array(
				'label'           => 'Snippets',
				'public'          => false,
				'show_ui'         => false,
				'show_in_rest'    => false,
				'rewrite'         => false,
				'query_var'       => false,
				'supports'        => array( 'title', 'editor', 'author' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);
	}

	/** Can the current user see (and insert) this snippet? */
	private static function visible( \WP_Post $p ) {
		return (int) $p->post_author === get_current_user_id() || get_post_meta( $p->ID, '_editorialos_shared', true );
	}

	private static function out( \WP_Post $p ) {
		$u = get_userdata( (int) $p->post_author );
		return array(
			'id'     => $p->ID,
			'title'  => $p->post_title,
			'html'   => $p->post_content,
			'shared' => (bool) get_post_meta( $p->ID, '_editorialos_shared', true ),
			'mine'   => (int) $p->post_author === get_current_user_id(),
			'author' => $u ? $u->display_name : '',
			'date'   => get_the_modified_date( 'j M Y', $p ),
		);
	}

	public static function routes() {
		$can = static fn() => current_user_can( 'edit_posts' );
		register_rest_route(
			'editorialos/v1',
			'/snippets',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $can,
					'callback'            => static function ( $req ) {
						$q    = sanitize_text_field( (string) $req->get_param( 'q' ) );
						$args = array(
							'post_type'      => self::TYPE,
							'post_status'    => 'publish', // the type is not public, so "publish" only means "saved"; WP_Query hides others' private posts
							'posts_per_page' => 200,
							'orderby'        => 'modified',
							'no_found_rows'  => true,
							's'              => $q,
						);
						$out = array();
						foreach ( get_posts( $args ) as $p ) {
							if ( self::visible( $p ) ) {
								$out[] = self::out( $p );
							}
						}
						return $out;
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $can,
					'callback'            => static function ( $req ) {
						$title = mb_substr( sanitize_text_field( (string) $req->get_param( 'title' ) ), 0, 120 );
						$html  = (string) $req->get_param( 'html' );
						$html  = Guard::html( $html );
						if ( '' === $title || '' === trim( wp_strip_all_tags( $html, true ) ) && ! preg_match( '/<(img|iframe|hr|table)/i', $html ) ) {
							return new \WP_Error( 'editorialos_snippet', 'Give the snippet a name and some content.', array( 'status' => 400 ) );
						}
						if ( strlen( $html ) > 200000 ) {
							return new \WP_Error( 'editorialos_snippet', 'That snippet is too long.', array( 'status' => 400 ) );
						}
						$id = wp_insert_post(
							wp_slash(
								array(
									'post_type'    => self::TYPE,
									'post_status'  => 'publish',
									'post_title'   => $title,
									'post_content' => $html,
									'post_author'  => get_current_user_id(),
								)
							),
							true
						);
						if ( is_wp_error( $id ) ) {
							return $id;
						}
						if ( $req->get_param( 'shared' ) ) {
							update_post_meta( $id, '_editorialos_shared', '1' );
						}
						return self::out( get_post( $id ) );
					},
				),
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/snippets/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => $can,
				'callback'            => static function ( $req ) {
					$p = get_post( (int) $req['id'] );
					if ( ! $p || self::TYPE !== $p->post_type ) {
						return new \WP_Error( 'editorialos_snippet', 'Snippet not found.', array( 'status' => 404 ) );
					}
					// Own snippets, or anyone's for people who manage the newsroom.
					if ( (int) $p->post_author !== get_current_user_id() && ! current_user_can( 'edit_others_posts' ) ) {
						return new \WP_Error( 'editorialos_snippet', 'You can only delete your own snippets.', array( 'status' => 403 ) );
					}
					wp_delete_post( $p->ID, true );
					return array( 'deleted' => true );
				},
			)
		);
	}
}
