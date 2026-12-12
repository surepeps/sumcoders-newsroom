<?php
/**
 * Post types, taxonomies and story meta.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Content {

	/** Story meta: key => [type, label, legacy meta key from the earlier theme or ''] */
	const META = array(
		'kicker'        => array( 'string', 'Kicker', '_editorial_kicker' ),
		'subtitle'      => array( 'string', 'Standfirst / subtitle', '_editorial_subheading' ),
		'format'        => array( 'string', 'Story format', '' ),
		'lead'          => array( 'bool', 'Lead story', '_is_lead_story' ),
		'breaking'      => array( 'bool', 'Breaking', '' ),
		'exclusive'     => array( 'bool', 'Exclusive', '' ),
		'editors_pick'  => array( 'bool', 'Editor’s pick', '' ),
		'sponsored'     => array( 'bool', 'Sponsored', '' ),
		'sponsor_name'  => array( 'string', 'Sponsor', '' ),
		'evergreen'     => array( 'bool', 'Evergreen', '' ),
		'social_skip'   => array( 'bool', 'Do not send to social webhooks', '' ),
		'premium'       => array( 'bool', 'Premium', '' ),
		'live'          => array( 'bool', 'Live coverage', '' ),
		'live_closed'   => array( 'bool', 'Live coverage ended', '' ),
		'dateline'      => array( 'string', 'Dateline', '_brief_location' ),
		'audio_url'     => array( 'string', 'Audio dispatch URL', '_audio_dispatch_url' ),
		'audio_length'  => array( 'string', 'Audio length', '_audio_length' ),
		'fact_checked'  => array( 'bool', 'Fact-checked', '_fact_check_cleared' ),
		'legal_by'      => array( 'string', 'Legal clearance by', '_legal_clearance_by' ),
		'correction'    => array( 'string', 'Correction / update note', '' ),
		'stage'         => array( 'string', 'Editorial stage', '' ),
		'video_url'     => array( 'string', 'Video URL', '' ),
		'trending'      => array( 'bool', 'Trending', '' ),
		'expires'       => array( 'string', 'Expires (Y-m-d H:i)', '' ),
		'assignee'      => array( 'string', 'Assigned to (user ID)', '' ),
		'reviewer'      => array( 'string', 'Reviewer (user ID)', '' ),
		'deadline'      => array( 'string', 'Deadline (Y-m-d H:i)', '' ),
		'priority'      => array( 'string', 'Breaking priority', '' ),
		'breaking_until' => array( 'string', 'Breaking until (Y-m-d H:i)', '' ),
		'seo_title'     => array( 'string', 'SEO title', '' ),
		'seo_desc'      => array( 'string', 'Meta description', '' ),
		'canonical'     => array( 'string', 'Canonical URL', '' ),
		'noindex'       => array( 'bool', 'Hide from search engines', '' ),
		'social_title'  => array( 'string', 'Social title', '' ),
		'social_message' => array( 'string', 'Share message', '' ),
		'social_image'  => array( 'string', 'Social image (media ID)', '' ),
		'layout'        => array( 'string', 'Article layout', '' ),
	);

	const LAYOUTS = array(
		'standard'  => 'Classic — headline, picture, text with a sidebar',
		'feature'   => 'Immersive — full-screen picture with the headline over it',
		'wide'      => 'Split — headline beside the picture, magazine style',
	);

	/** Byline people: the author first, then co-authors (_editorialos_coauthor, one row per person). @return int[] */
	public static function authors( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}
		$ids = array( (int) $post->post_author );
		foreach ( (array) get_post_meta( $post->ID, '_editorialos_coauthor' ) as $u ) {
			$u = (int) $u;
			if ( $u && ! in_array( $u, $ids, true ) && get_userdata( $u ) ) {
				$ids[] = $u;
			}
		}
		return $ids;
	}

	public static function set_coauthors( $post_id, array $ids ) {
		$post = get_post( $post_id );
		delete_post_meta( $post_id, '_editorialos_coauthor' );
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $u ) {
			if ( $u && $post && (int) $post->post_author !== $u && get_userdata( $u ) ) {
				add_post_meta( $post_id, '_editorialos_coauthor', (string) $u );
			}
		}
	}

	/** The layout a story is shown with: its own choice, else the site default. */
	public static function layout( $post_id ) {
		if ( isset( $_GET['editorialos_layout'] ) && current_user_can( 'edit_posts' ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only preview
			$p = sanitize_key( wp_unslash( $_GET['editorialos_layout'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			if ( isset( self::LAYOUTS[ $p ] ) ) {
				return $p;
			}
		}
		$l = (string) get_post_meta( $post_id, '_editorialos_layout', true );
		$l = isset( self::LAYOUTS[ $l ] ) ? $l : (string) Settings::get( 'single_layout', 'standard' );
		return isset( self::LAYOUTS[ $l ] ) ? $l : 'standard';
	}

	/** Author archives also list stories the person co-wrote. */
	public static function coauthor_where( $where, $q ) {
		if ( is_admin() || ! $q->is_main_query() || ! $q->is_author() ) {
			return $where;
		}
		global $wpdb;
		$uid = (int) $q->get( 'author' );
		if ( ! $uid ) {
			$u   = get_user_by( 'slug', (string) $q->get( 'author_name' ) );
			$uid = $u ? (int) $u->ID : 0;
		}
		if ( ! $uid ) {
			return $where;
		}
		$co = $wpdb->prepare( "{$wpdb->posts}.ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_editorialos_coauthor' AND meta_value = %s)", (string) $uid );
		$re = '/\(?\s*' . preg_quote( $wpdb->posts, '/' ) . '\.post_author\s+(?:=\s*' . $uid . '|IN\s*\(\s*' . $uid . '\s*\))\s*\)?/';
		return preg_replace( $re, "({$wpdb->posts}.post_author = {$uid} OR {$co})", $where, 1 );
	}

	const FORMATS = array(
		'news'        => 'News',
		'analysis'    => 'Analysis',
		'opinion'     => 'Opinion',
		'explainer'   => 'Explainer',
		'interview'   => 'Interview',
		'investigation' => 'Investigation',
		'brief'       => 'Brief',
		'video'       => 'Video',
		'gallery'     => 'Gallery',
		'podcast'     => 'Podcast',
	);

	const TAXONOMIES = array(
		'editorialos_topic'    => array( 'Topics', 'Topic', false, 'topic' ),
		'editorialos_location' => array( 'Locations', 'Location', true, 'location' ),
		'editorialos_industry' => array( 'Industries', 'Industry', true, 'industry' ),
		'editorialos_company'  => array( 'Companies', 'Company', false, 'company' ),
		'editorialos_person'   => array( 'People', 'Person', false, 'people' ),
		'editorialos_event'    => array( 'Events', 'Event', false, 'event' ),
		'editorialos_series'   => array( 'Series', 'Series', false, 'series' ),
	);

	/** Post types Sumcoders Newsroom treats as stories. */
	public static function story_types() {
		return array( 'post', 'editorialos_brief', 'editorialos_mreport' );
	}

	const LOCATION_TYPES = array(
		'country'       => 'Country',
		'state'         => 'State / region',
		'city'          => 'City',
		'neighbourhood' => 'Neighbourhood / area',
	);

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 5 );
		add_filter( 'posts_where', array( __CLASS__, 'coauthor_where' ), 10, 2 );
		add_action( 'editorialos_location_add_form_fields', array( __CLASS__, 'location_field_add' ) );
		add_action( 'editorialos_location_edit_form_fields', array( __CLASS__, 'location_field_edit' ) );
		add_action( 'created_fn_location', array( __CLASS__, 'location_save' ) );
		add_action( 'edited_fn_location', array( __CLASS__, 'location_save' ) );
		add_filter( 'manage_edit-editorialos_location_columns', static fn( $c ) => array_slice( $c, 0, 2 ) + array( 'editorialos_type' => 'Type' ) + $c );
		add_filter( 'manage_fn_location_custom_column', static fn( $out, $col, $id ) => 'editorialos_type' === $col ? esc_html( self::LOCATION_TYPES[ get_term_meta( $id, 'editorialos_loc_type', true ) ] ?? '—' ) : $out, 10, 3 );
	}

	/** Location type, guessed from depth when not set: top level = city, below = neighbourhood. */
	public static function location_type( $term_id ) {
		$t = (string) get_term_meta( $term_id, 'editorialos_loc_type', true );
		if ( isset( self::LOCATION_TYPES[ $t ] ) ) {
			return $t;
		}
		$term = get_term( $term_id, 'editorialos_location' );
		return $term && ! is_wp_error( $term ) && $term->parent ? 'neighbourhood' : 'city';
	}

	public static function location_field_add() {
		wp_nonce_field( 'editorialos_loc', 'editorialos_loc_nonce' );
		echo '<div class="form-field"><label for="editorialos_loc_type">Location type</label><select name="editorialos_loc_type" id="editorialos_loc_type"><option value="">Automatic</option>';
		foreach ( self::LOCATION_TYPES as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
		}
		echo '</select><p>Countries contain states, states contain cities, cities contain neighbourhoods (use “Parent”).</p></div>';
	}

	public static function location_field_edit( $term ) {
		$cur = (string) get_term_meta( $term->term_id, 'editorialos_loc_type', true );
		echo '<tr class="form-field"><th><label for="editorialos_loc_type">Location type</label></th><td>';
		wp_nonce_field( 'editorialos_loc', 'editorialos_loc_nonce' );
		echo '<select name="editorialos_loc_type" id="editorialos_loc_type"><option value="">Automatic</option>';
		foreach ( self::LOCATION_TYPES as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $cur, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';
	}

	public static function location_save( $term_id ) {
		if ( ! isset( $_POST['editorialos_loc_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['editorialos_loc_nonce'] ) ), 'editorialos_loc' ) || ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		$t = isset( $_POST['editorialos_loc_type'] ) ? sanitize_key( wp_unslash( $_POST['editorialos_loc_type'] ) ) : '';
		isset( self::LOCATION_TYPES[ $t ] ) ? update_term_meta( $term_id, 'editorialos_loc_type', $t ) : delete_term_meta( $term_id, 'editorialos_loc_type' );
	}

	public static function register() {
		// The earlier theme registered these; Sumcoders Newsroom keeps them so existing content stays reachable.
		register_post_type(
			'editorialos_brief',
			array(
				'labels'       => self::labels( '60-Second Briefs', '60-Second Brief' ),
				'public'       => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-clock',
				'menu_position' => 6,
				'has_archive'  => 'briefs',
				'rewrite'      => array( 'slug' => 'brief', 'with_front' => false ),
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'author', 'custom-fields', 'revisions' ),
				'taxonomies'   => array( 'category', 'post_tag' ),
			)
		);
		register_post_type(
			'editorialos_mreport',
			array(
				'labels'       => self::labels( 'Market Reports', 'Market Report' ),
				'public'       => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-chart-line',
				'menu_position' => 7,
				'has_archive'  => 'market-reports',
				'rewrite'      => array( 'slug' => 'market-report', 'with_front' => false ),
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'author', 'custom-fields', 'revisions' ),
				'taxonomies'   => array( 'category', 'post_tag' ),
			)
		);

		foreach ( self::TAXONOMIES as $tax => $d ) {
			register_taxonomy(
				$tax,
				self::story_types(),
				array(
					'labels'            => array(
						'name'          => $d[0],
						'singular_name' => $d[1],
						'search_items'  => 'Search ' . strtolower( $d[0] ),
						'all_items'     => 'All ' . strtolower( $d[0] ),
						'edit_item'     => 'Edit ' . strtolower( $d[1] ),
						'add_new_item'  => 'Add new ' . strtolower( $d[1] ),
						'menu_name'     => $d[0],
					),
					'hierarchical'      => $d[2],
					'public'            => true,
					'show_in_rest'      => true,
					'show_admin_column' => in_array( $tax, array( 'editorialos_location', 'editorialos_topic' ), true ),
					'rewrite'           => array( 'slug' => $d[3], 'with_front' => false, 'hierarchical' => $d[2] ),
				)
			);
		}

		foreach ( self::story_types() as $type ) {
			foreach ( self::META as $key => $def ) {
				register_post_meta(
					$type,
					'_editorialos_' . $key,
					array(
						'type'          => 'bool' === $def[0] ? 'boolean' : 'string',
						'single'        => true,
						'show_in_rest'  => true,
						'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
							return current_user_can( 'edit_post', $post_id );
						},
					)
				);
			}
		}
	}

	private static function labels( $plural, $single ) {
		return array(
			'name'          => $plural,
			'singular_name' => $single,
			'add_new_item'  => 'Add new ' . strtolower( $single ),
			'edit_item'     => 'Edit ' . strtolower( $single ),
			'all_items'     => 'All ' . strtolower( $plural ),
			'search_items'  => 'Search ' . strtolower( $plural ),
			'not_found'     => 'Nothing found',
			'menu_name'     => $plural,
		);
	}

	/**
	 * Read story meta, falling back to the earlier theme key (no copying, so the old theme keeps working).
	 *
	 * @return mixed bool for flags, string otherwise
	 */
	public static function meta( $post_id, $key ) {
		if ( ! isset( self::META[ $key ] ) ) {
			return '';
		}
		$def = self::META[ $key ];
		$val = get_post_meta( $post_id, '_editorialos_' . $key, true );
		if ( '' === $val && $def[2] ) {
			$val = get_post_meta( $post_id, $def[2], true );
		}
		if ( 'bool' === $def[0] ) {
			return (bool) $val && 'no' !== $val && 'off' !== $val;
		}
		return (string) $val;
	}

	public static function set_meta( $post_id, $key, $value ) {
		if ( ! isset( self::META[ $key ] ) ) {
			return;
		}
		if ( 'bool' === self::META[ $key ][0] ) {
			if ( $value ) {
				update_post_meta( $post_id, '_editorialos_' . $key, '1' );
			} else {
				delete_post_meta( $post_id, '_editorialos_' . $key );
				// an explicit "off" must also hide a legacy "on"
				if ( self::META[ $key ][2] && get_post_meta( $post_id, self::META[ $key ][2], true ) ) {
					update_post_meta( $post_id, '_editorialos_' . $key, '0' );
				}
			}
			return;
		}
		$value = (string) $value;
		if ( '' === $value ) {
			delete_post_meta( $post_id, '_editorialos_' . $key );
		} else {
			update_post_meta( $post_id, '_editorialos_' . $key, $value );
		}
	}

	/** Last-modified time as a Unix timestamp. Unpublished drafts can carry an empty GMT date, so fall back to the local one. */
	public static function modified_ts( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return 0;
		}
		if ( $post->post_modified_gmt && ! str_starts_with( $post->post_modified_gmt, '0000' ) ) {
			return (int) strtotime( $post->post_modified_gmt . ' UTC' );
		}
		return (int) strtotime( get_gmt_from_date( $post->post_modified ) . ' UTC' );
	}

	/** Estimated reading time in minutes. */
	public static function reading_time( $post ) {
		$post  = get_post( $post );
		$words = $post ? str_word_count( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) ) : 0;
		return max( 1, (int) ceil( $words / 230 ) );
	}

	/** Query args for a meta flag (understands the legacy keys too). */
	public static function flag_query( $key ) {
		$def   = self::META[ $key ];
		$query = array(
			'relation' => 'OR',
			array( 'key' => '_editorialos_' . $key, 'value' => '1' ),
		);
		if ( $def[2] ) {
			$query[] = array(
				'relation' => 'AND',
				array( 'key' => $def[2], 'value' => array( '', '0', 'no', 'off' ), 'compare' => 'NOT IN' ),
				array( 'key' => '_editorialos_' . $key, 'compare' => 'NOT EXISTS' ),
			);
		}
		return $query;
	}
}
