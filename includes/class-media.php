<?php
/**
 * Media manager: photographer credit, copyright / licence and source on every library item,
 * media categories (taxonomy editorialos_media_cat on attachments), usage tracking, and credits shown under pictures.
 *
 * Usage: each attachment carries one '_editorialos_used_in' meta row per post that uses it (featured image, social image,
 * ad image, or inside the text as wp-image-ID / a gallery). Rows are refreshed when a post is saved;
 * the Media Library page has "Rescan usage" for content written before the module was on.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Media {

	const TAX    = 'editorialos_media_cat';
	const FIELDS = array(
		'credit'    => array( 'Photographer / credit', 'e.g. Ade Bello / Lagos Brief' ),
		'copyright' => array( 'Copyright / licence', 'e.g. © Lagos Brief, CC BY 4.0, Reuters' ),
		'source'    => array( 'Source URL', 'Where the file came from (agency page, original post)' ),
	);

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'fields_edit' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( __CLASS__, 'fields_save' ), 10, 2 );

		add_action( 'save_post', array( __CLASS__, 'on_save' ), 30, 2 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ) );
		foreach ( array( 'add_attachment', 'delete_attachment', 'attachment_updated', 'editorialos_media_changed' ) as $h ) {
			add_action( $h, static fn() => delete_transient( 'editorialos_media_counts' ) );
		}

		add_filter( 'shortcode_atts_caption', array( __CLASS__, 'caption_atts' ), 10, 3 );
		add_filter( 'render_block', array( __CLASS__, 'image_block' ), 10, 2 );
		add_filter( 'wp_get_attachment_caption', array( __CLASS__, 'attachment_caption' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', static function () {
			if ( is_singular() && Settings::get( 'media_credits', true ) ) {
				wp_enqueue_style( 'editorialos-media', EDITORIALOS_NEWSROOM_URL . 'assets/front/media.css', array(), EDITORIALOS_NEWSROOM_VERSION );
			}
		} );

		add_action( 'admin_post_editorialos_media_rescan', array( __CLASS__, 'handle_rescan' ) );
		add_filter( 'editorialos_save_media', array( __CLASS__, 'handle_save' ) );
		add_filter(
			'editorialos_admin_pages',
			static fn( $p ) => $p + array( 'editorialos-media' => array( 'Media Library', 'upload_files', 'Pages_Media::render', 'media', 'content', 'format-gallery' ) )
		);
	}

	public static function schema( $s ) {
		return $s + array(
			'media_credits'      => array( 'bool', true, 'article', 'Show photographer credit and copyright under pictures' ),
			'media_credit_label' => array( 'text', 'Photo:', 'article', 'Word before a picture credit' ),
		);
	}

	public static function can_manage() {
		return current_user_can( 'editorialos_manage_media' ) || current_user_can( 'manage_categories' );
	}

	public static function register() {
		register_taxonomy(
			self::TAX,
			'attachment',
			array(
				'labels'                => array(
					'name'          => 'Media categories',
					'singular_name' => 'Media category',
					'all_items'     => 'All media categories',
					'edit_item'     => 'Edit media category',
					'add_new_item'  => 'Add new media category',
					'search_items'  => 'Search media categories',
					'menu_name'     => 'Media categories',
				),
				'hierarchical'          => true,
				'public'                => false,
				'show_ui'               => true,
				'show_in_menu'          => true,
				'show_admin_column'     => true,
				'show_in_rest'          => true,
				'query_var'             => false,
				'rewrite'               => false,
				'update_count_callback' => '_update_generic_term_count',
				'capabilities'          => array(
					'manage_terms' => 'upload_files',
					'edit_terms'   => 'upload_files',
					'delete_terms' => 'manage_categories',
					'assign_terms' => 'upload_files',
				),
			)
		);
		foreach ( array_keys( self::FIELDS ) as $k ) {
			register_post_meta(
				'attachment',
				'_editorialos_' . $k,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => static fn( $allowed, $key, $post_id ) => current_user_can( 'edit_post', $post_id ),
				)
			);
		}
	}

	public static function meta( $aid, $k ) {
		return (string) get_post_meta( (int) $aid, '_editorialos_' . $k, true );
	}

	public static function set( $aid, $k, $v ) {
		$v = 'source' === $k ? esc_url_raw( trim( (string) $v ) ) : mb_substr( sanitize_text_field( (string) $v ), 0, 200 );
		if ( '' === $v ) {
			delete_post_meta( (int) $aid, '_editorialos_' . $k );
		} else {
			update_post_meta( (int) $aid, '_editorialos_' . $k, $v );
		}
	}

	/* ------------------------------------------------------------------ Media modal / edit screen fields */

	public static function fields_edit( $fields, $post ) {
		foreach ( self::FIELDS as $k => $d ) {
			$fields[ 'fn_' . $k ] = array(
				'label' => $d[0],
				'input' => 'text',
				'value' => self::meta( $post->ID, $k ),
				'helps' => $d[1],
			);
		}
		$used = self::used_in( $post->ID );
		if ( $used ) {
			$links = array_map( static fn( $pid ) => '<a href="' . esc_url( (string) get_edit_post_link( $pid ) ) . '">' . esc_html( get_the_title( $pid ) ? get_the_title( $pid ) : '#' . $pid ) . '</a>', array_slice( $used, 0, 10 ) );
			$fields['editorialos_used'] = array(
				'label' => 'Used in',
				'input' => 'html',
				'html'  => implode( ', ', $links ) . ( count( $used ) > 10 ? ' … (+' . ( count( $used ) - 10 ) . ')' : '' ),
			);
		}
		return $fields;
	}

	public static function fields_save( $post, $attachment ) {
		if ( ! current_user_can( 'edit_post', $post['ID'] ) ) {
			return $post;
		}
		foreach ( array_keys( self::FIELDS ) as $k ) {
			if ( isset( $attachment[ 'fn_' . $k ] ) ) {
				self::set( $post['ID'], $k, $attachment[ 'fn_' . $k ] );
			}
		}
		return $post;
	}

	/* ------------------------------------------------------------------ Usage tracking */

	/** Post IDs using an attachment. @return int[] */
	public static function used_in( $aid ) {
		return array_values( array_unique( array_map( 'intval', (array) get_post_meta( (int) $aid, '_editorialos_used_in' ) ) ) );
	}

	/** Attachment IDs a post uses. @return int[] */
	public static function ids_in( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return array();
		}
		$ids = array( (int) get_post_thumbnail_id( $post ), (int) get_post_meta( $post->ID, '_editorialos_social_image', true ), (int) get_post_meta( $post->ID, '_editorialos_ad_image', true ) );
		$c   = (string) $post->post_content;
		if ( preg_match_all( '/wp-image-(\d+)/', $c, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		if ( preg_match_all( '/<!-- wp:(?:image|video|audio|file|cover|media-text)\s+(\{[^}]*\})/', $c, $m ) ) {
			foreach ( $m[1] as $json ) {
				$a = json_decode( $json, true );
				if ( ! empty( $a['id'] ) ) {
					$ids[] = (int) $a['id'];
				}
				if ( ! empty( $a['mediaId'] ) ) {
					$ids[] = (int) $a['mediaId'];
				}
			}
		}
		if ( preg_match_all( '/\[gallery[^\]]*\bids="([\d,\s]+)"/', $c, $m ) ) {
			foreach ( $m[1] as $list ) {
				$ids = array_merge( $ids, explode( ',', $list ) );
			}
		}
		if ( preg_match_all( '/data-id="(\d+)"/', $c, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		return array_values( array_filter( $ids, static fn( $i ) => 'attachment' === get_post_type( $i ) ) );
	}

	/** Refresh the usage rows of one post. */
	public static function track( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'attachment' === $post->post_type || 'revision' === $post->post_type || 'nav_menu_item' === $post->post_type ) {
			return;
		}
		$now  = in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ? array() : self::ids_in( $post );
		$prev = array_map( 'intval', (array) get_post_meta( $post->ID, '_editorialos_media_ids', true ) );
		foreach ( array_diff( $prev, $now ) as $aid ) {
			delete_post_meta( $aid, '_editorialos_used_in', (string) $post->ID );
		}
		foreach ( $now as $aid ) {
			if ( ! in_array( (string) $post->ID, (array) get_post_meta( $aid, '_editorialos_used_in' ), true ) ) {
				add_post_meta( $aid, '_editorialos_used_in', (string) $post->ID );
			}
		}
		if ( $now ) {
			update_post_meta( $post->ID, '_editorialos_media_ids', $now );
		} else {
			delete_post_meta( $post->ID, '_editorialos_media_ids' );
		}
	}

	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		self::track( $post_id );
	}

	public static function on_meta( $meta_id, $object_id, $key ) {
		static $busy = false;
		if ( $busy || ! in_array( $key, array( '_thumbnail_id', '_editorialos_social_image', '_editorialos_ad_image' ), true ) ) {
			return;
		}
		$busy = true;
		self::track( (int) $object_id );
		$busy = false;
	}

	public static function on_delete( $post_id ) {
		global $wpdb;
		if ( 'attachment' === get_post_type( $post_id ) ) {
			return;
		}
		$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_editorialos_used_in', 'meta_value' => (string) (int) $post_id ), array( '%s', '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		wp_cache_flush_group( 'post_meta' );
	}

	/** Attachments used outside posts (staff photos, logos, site icon): never "unused". @return int[] */
	public static function reserved_ids() {
		global $wpdb;
		$ids   = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'editorialos_photo' AND meta_value <> ''" ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$ids[] = (int) Settings::get( 'brand_logo', 0 );
		$ids[] = (int) Settings::get( 'brand_logo_dark', 0 );
		$ids[] = (int) get_option( 'site_icon' );
		$ids[] = (int) get_theme_mod( 'custom_logo' );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Rescan a batch of posts. @return array [scanned, next offset or 0 when done, total] */
	public static function rescan( $offset, $batch = 200 ) {
		global $wpdb;
		$types = array_values( array_diff( get_post_types( array(), 'names' ), array( 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'wp_font_family', 'wp_font_face' ) ) );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status NOT IN ('trash','auto-draft')", $types ) ); // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status NOT IN ('trash','auto-draft') ORDER BY ID ASC LIMIT %d OFFSET %d", array_merge( $types, array( (int) $batch, (int) $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders
		foreach ( $ids as $id ) {
			self::track( (int) $id );
		}
		$next = $offset + count( $ids );
		return array( count( $ids ), $next < $total && $ids ? $next : 0, $total );
	}

	public static function handle_rescan() {
		check_admin_referer( 'editorialos_media_rescan' );
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore
		}
		$done = $offset;
		$next = $offset;
		$tot  = 0;
		// Up to ~1000 posts per request, then continue in the next request (the page re-posts automatically).
		for ( $i = 0; $i < 5; $i++ ) {
			list( $n, $next, $tot ) = self::rescan( $next );
			$done += $n;
			if ( ! $next ) {
				break;
			}
		}
		if ( $next ) {
			wp_safe_redirect( admin_url( 'admin.php?page=editorialos-media&editorialos_rescan=' . (int) $next . '&editorialos_rescan_total=' . (int) $tot ) );
			exit;
		}
		update_option( 'editorialos_media_scanned', time(), false );
		do_action( 'editorialos_media_changed' );
		Audit::log( 'media_rescanned', '', $tot . ' posts' );
		Admin\Admin::toast( 'success', sprintf( 'Usage rescanned: %s posts and pages checked.', number_format_i18n( $tot ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-media' ) );
		exit;
	}

	/* ------------------------------------------------------------------ Admin save (inline edit + bulk) */

	public static function handle_save( $back ) {
		Admin\Admin::need( 'upload_files' );
		do_action( 'editorialos_media_changed' );
		$items = isset( $_POST['m'] ) && is_array( $_POST['m'] ) ? wp_unslash( $_POST['m'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce checked in Admin::save; sanitised per field
		$bulk  = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$sel   = isset( $_POST['sel'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['sel'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification

		if ( $bulk ) {
			if ( ! $sel ) {
				Admin\Admin::toast( 'error', 'Tick the items first.' );
				return $back;
			}
			$term = 0;
			$new  = isset( $_POST['bulk_new'] ) ? sanitize_text_field( wp_unslash( $_POST['bulk_new'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ( 'assign' === $bulk || 'remove' === $bulk ) {
				if ( '' !== $new && 'assign' === $bulk ) {
					$r    = term_exists( $new, self::TAX );
					$r    = $r ? $r : wp_insert_term( $new, self::TAX );
					$term = is_wp_error( $r ) ? 0 : (int) $r['term_id'];
				} else {
					$term = isset( $_POST['bulk_cat'] ) ? absint( $_POST['bulk_cat'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
				}
				if ( ! $term ) {
					Admin\Admin::toast( 'error', 'Choose a media category (or type a new one).' );
					return $back;
				}
			}
			$n = 0;
			foreach ( $sel as $aid ) {
				if ( 'attachment' !== get_post_type( $aid ) || ! current_user_can( 'edit_post', $aid ) ) {
					continue;
				}
				if ( 'assign' === $bulk ) {
					wp_set_object_terms( $aid, array( $term ), self::TAX, true );
				} elseif ( 'remove' === $bulk ) {
					wp_remove_object_terms( $aid, array( $term ), self::TAX );
				} elseif ( 'credit' === $bulk ) {
					$credit = isset( $_POST['bulk_credit'] ) ? wp_unslash( $_POST['bulk_credit'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- Media::set sanitises
					$copy   = isset( $_POST['bulk_copyright'] ) ? wp_unslash( $_POST['bulk_copyright'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
					if ( '' !== trim( (string) $credit ) ) {
						self::set( $aid, 'credit', $credit );
					}
					if ( '' !== trim( (string) $copy ) ) {
						self::set( $aid, 'copyright', $copy );
					}
				}
				++$n;
			}
			Audit::log( 'media_bulk_' . $bulk, $n . ' items', $term ? 'category ' . $term : '' );
			Admin\Admin::toast( 'success', sprintf( '%d items updated.', $n ) );
			return $back;
		}

		$n = 0;
		foreach ( $items as $aid => $f ) {
			$aid = absint( $aid );
			if ( ! $aid || ! is_array( $f ) || 'attachment' !== get_post_type( $aid ) || ! current_user_can( 'edit_post', $aid ) ) {
				continue;
			}
			$changed = false;
			if ( array_key_exists( 'alt', $f ) ) {
				$alt = mb_substr( sanitize_text_field( (string) $f['alt'] ), 0, 250 );
				if ( $alt !== (string) get_post_meta( $aid, '_wp_attachment_image_alt', true ) ) {
					update_post_meta( $aid, '_wp_attachment_image_alt', $alt );
					$changed = true;
				}
			}
			foreach ( array_keys( self::FIELDS ) as $k ) {
				if ( array_key_exists( $k, $f ) ) {
					$old = self::meta( $aid, $k );
					self::set( $aid, $k, $f[ $k ] );
					$changed = $changed || self::meta( $aid, $k ) !== $old;
				}
			}
			if ( array_key_exists( 'cat', $f ) ) {
				$cat = absint( $f['cat'] );
				$cur = wp_get_object_terms( $aid, self::TAX, array( 'fields' => 'ids' ) );
				$cur = is_wp_error( $cur ) ? array() : array_map( 'intval', $cur );
				if ( ( $cat && ! in_array( $cat, $cur, true ) ) || ( ! $cat && $cur ) ) {
					wp_set_object_terms( $aid, $cat ? array( $cat ) : array(), self::TAX, false );
					$changed = true;
				}
			}
			if ( $changed ) {
				++$n;
			}
		}
		Admin\Admin::toast( 'success', $n ? sprintf( 'Saved changes to %d items.', $n ) : 'Nothing changed.' );
		return $back;
	}

	/* ------------------------------------------------------------------ Credits on the site */

	/** "Photo: Ade Bello / © Lagos Brief" as HTML, or ''. */
	public static function credit_html( $aid ) {
		if ( ! $aid || ! Settings::get( 'media_credits', true ) ) {
			return '';
		}
		$credit = self::meta( $aid, 'credit' );
		$copy   = self::meta( $aid, 'copyright' );
		if ( '' === $credit && '' === $copy ) {
			return '';
		}
		$label = trim( (string) Settings::get( 'media_credit_label', 'Photo:' ) );
		$parts = array();
		if ( '' !== $credit ) {
			$parts[] = ( '' !== $label ? esc_html( $label ) . ' ' : '' ) . esc_html( $credit );
		}
		if ( '' !== $copy ) {
			$parts[] = ( str_contains( $copy, '©' ) ? '' : '© ' ) . esc_html( $copy );
		}
		return '<span class="fn-media-credit">' . implode( ' / ', $parts ) . '</span>';
	}

	private static function front() {
		return ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! wp_doing_ajax() && ! is_feed();
	}

	/** Classic [caption id="attachment_N"] */
	public static function caption_atts( $out, $pairs, $atts ) {
		if ( ! self::front() || empty( $out['id'] ) || ! preg_match( '/attachment_(\d+)/', (string) $out['id'], $m ) ) {
			return $out;
		}
		$credit = self::credit_html( (int) $m[1] );
		if ( $credit && ! str_contains( (string) $out['caption'], 'fn-media-credit' ) ) {
			$out['caption'] = trim( (string) $out['caption'] . ' ' . $credit );
		}
		return $out;
	}

	/** Gutenberg image blocks. */
	public static function image_block( $html, $block ) {
		if ( 'core/image' !== ( $block['blockName'] ?? '' ) || empty( $block['attrs']['id'] ) || ! self::front() || str_contains( $html, 'fn-media-credit' ) ) {
			return $html;
		}
		$credit = self::credit_html( (int) $block['attrs']['id'] );
		if ( ! $credit ) {
			return $html;
		}
		if ( preg_match( '#</figcaption>#i', $html ) ) {
			return preg_replace( '#</figcaption>#i', ' ' . $credit . '</figcaption>', $html, 1 );
		}
		if ( preg_match( '#</figure>\s*$#i', $html ) ) {
			return preg_replace( '#</figure>(\s*)$#i', '<figcaption class="wp-element-caption">' . $credit . '</figcaption></figure>$1', $html, 1 );
		}
		return $html;
	}

	/** Featured-image captions printed by the theme (get_the_post_thumbnail_caption). */
	public static function attachment_caption( $caption, $aid ) {
		if ( ! self::front() || ( ! in_the_loop() && ! is_singular() ) ) {
			return $caption;
		}
		$credit = self::credit_html( (int) $aid );
		if ( ! $credit || str_contains( (string) $caption, 'fn-media-credit' ) ) {
			return $caption;
		}
		return trim( (string) $caption . ' ' . $credit );
	}

	/* ------------------------------------------------------------------ Library queries */

	const TYPES = array(
		''         => 'All media',
		'image'    => 'Images',
		'video'    => 'Video library',
		'audio'    => 'Audio library',
		'document' => 'Documents',
	);

	/** WP_Query args for the Media Library page filters. */
	public static function query_args( array $f, $per = 40 ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $per,
			'paged'          => max( 1, (int) $f['paged'] ),
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( in_array( $f['type'], array( 'image', 'video', 'audio' ), true ) ) {
			$args['post_mime_type'] = $f['type'];
		} elseif ( 'document' === $f['type'] ) {
			$args['post_mime_type'] = array( 'application', 'text' );
		}
		if ( '' !== $f['s'] ) {
			$args['s'] = $f['s'];
		}
		if ( $f['cat'] ) {
			$args['tax_query'] = array( array( 'taxonomy' => self::TAX, 'field' => 'term_id', 'terms' => (int) $f['cat'] ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$mq = array();
		if ( 'noalt' === $f['issue'] ) {
			$args['post_mime_type'] = 'image';
			$mq[] = array(
				'relation' => 'OR',
				array( 'key' => '_wp_attachment_image_alt', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_wp_attachment_image_alt', 'value' => '' ),
			);
		} elseif ( 'nocredit' === $f['issue'] ) {
			$mq[] = array( 'key' => '_editorialos_credit', 'compare' => 'NOT EXISTS' );
		} elseif ( 'unused' === $f['issue'] ) {
			$mq[] = array( 'key' => '_editorialos_used_in', 'compare' => 'NOT EXISTS' );
			$res  = self::reserved_ids();
			if ( $res ) {
				$args['post__not_in'] = $res; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- short list of stories already shown on this page
			}
		}
		if ( $mq ) {
			$args['meta_query'] = $mq; // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		return $args;
	}

	/** Counts for the stat tiles, cached for 5 minutes. */
	public static function counts() {
		$c = get_transient( 'editorialos_media_counts' );
		if ( is_array( $c ) ) {
			return $c;
		}
		global $wpdb;
		$c = array( 'all' => 0, 'image' => 0, 'video' => 0, 'audio' => 0 );
		foreach ( $wpdb->get_results( "SELECT SUBSTRING_INDEX(post_mime_type,'/',1) AS t, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit' GROUP BY t" ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$c['all'] += (int) $r->n;
			if ( isset( $c[ $r->t ] ) ) {
				$c[ $r->t ] = (int) $r->n;
			}
		}
		$c['noalt']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type LIKE 'image/%' AND ( m.meta_value IS NULL OR m.meta_value = '' )" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$c['nocredit'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_editorialos_credit' WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND m.meta_id IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$c['unused']   = (int) ( new \WP_Query( self::query_args( array( 'type' => '', 's' => '', 'cat' => 0, 'issue' => 'unused', 'paged' => 1 ), 1 ) ) )->found_posts;
		set_transient( 'editorialos_media_counts', $c, 5 * MINUTE_IN_SECONDS );
		return $c;
	}
}
