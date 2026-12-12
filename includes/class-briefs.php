<?php
/**
 * 60-second briefs: structured short stories ("What happened / Why it matters / What's next") with a
 * read-time counter for editors, a "Today in 60 seconds" page (/briefs/) grouped by day with category
 * filters, a full-screen swipe mode, listen-aloud, sharing and "new since your last visit".
 *
 * Templates (a theme can override them by shipping editorialos/briefs-archive.php or
 * editorialos/brief-single.php): plugin templates/briefs-archive.php and templates/brief-single.php.
 * Shortcode: [editorialos_briefs count="8" layout="timeline|cards"].
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Briefs {

	const CPT = 'editorialos_brief';
	/** Reading speed used for the "seconds to read" figure (words per minute). */
	const WPM = 220;

	const PARTS = array(
		'what' => 'What happened',
		'why'  => 'Why it matters',
		'next' => 'What’s next',
	);

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_meta' ), 20 );
		add_action( 'add_meta_boxes_' . self::CPT, array( __CLASS__, 'box' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'box_save' ), 10, 2 );
		add_filter( 'template_include', array( __CLASS__, 'template' ), 55 );
		add_action( 'pre_get_posts', array( __CLASS__, 'query' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_shortcode( 'editorialos_briefs', array( __CLASS__, 'shortcode' ) );
		add_filter( 'manage_' . self::CPT . '_posts_columns', static fn( $c ) => array_slice( $c, 0, 2, true ) + array( 'editorialos_secs' => 'Read time' ) + array_slice( $c, 2, null, true ) );
		add_action(
			'manage_' . self::CPT . '_posts_custom_column',
			static function ( $col, $id ) {
				if ( 'editorialos_secs' === $col ) {
					$s = self::seconds( $id );
					echo '<span style="color:' . ( $s > 60 ? '#b32d2e' : '#00733a' ) . '">' . (int) $s . ' s</span>';
				}
			},
			10,
			2
		);
	}

	public static function register_meta() {
		if ( ! post_type_exists( self::CPT ) ) {
			return;
		}
		foreach ( array_keys( self::PARTS ) as $k ) {
			register_post_meta(
				self::CPT,
				'_editorialos_brief_' . $k,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => 'sanitize_textarea_field',
					'auth_callback'     => static fn() => current_user_can( 'edit_posts' ),
				)
			);
		}
		register_post_meta(
			self::CPT,
			'_editorialos_brief_story',
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'absint',
				'auth_callback'     => static fn() => current_user_can( 'edit_posts' ),
			)
		);
	}

	/* ================================================================ Data */

	/** The structured parts of a brief that are filled in: [key => [label, text]]. */
	public static function parts( $id ) {
		$out = array();
		foreach ( self::PARTS as $k => $label ) {
			$t = trim( (string) get_post_meta( $id, '_editorialos_brief_' . $k, true ) );
			if ( '' !== $t ) {
				$out[ $k ] = array( self::label( $k ), $t );
			}
		}
		return $out;
	}

	public static function label( $k ) {
		$l = array(
			'what' => __( 'What happened', 'sumcoders-newsroom' ),
			'why'  => __( 'Why it matters', 'sumcoders-newsroom' ),
			'next' => __( 'What’s next', 'sumcoders-newsroom' ),
		);
		return $l[ $k ] ?? '';
	}

	/** Plain text a reader (or the listen button) gets for a brief. */
	public static function text( $id ) {
		$parts = self::parts( $id );
		if ( $parts ) {
			return implode( ' ', array_map( static fn( $p ) => $p[1], $parts ) );
		}
		$p = get_post( $id );
		return $p ? trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( strip_shortcodes( $p->post_content ) ), ENT_QUOTES, 'UTF-8' ) ) ) : '';
	}

	public static function seconds( $id ) {
		$words = count( preg_split( '/\s+/u', trim( get_the_title( $id ) . ' ' . self::text( $id ) ), -1, PREG_SPLIT_NO_EMPTY ) );
		return (int) max( 5, round( $words / self::WPM * 60 ) );
	}

	/** Linked full story, if it is published. */
	public static function story( $id ) {
		$sid = (int) get_post_meta( $id, '_editorialos_brief_story', true );
		return $sid && 'publish' === get_post_status( $sid ) ? get_post( $sid ) : null;
	}

	/** Data for the front end (cards, swipe mode, listen). */
	public static function card( \WP_Post $p ) {
		$cats  = get_the_category( $p->ID );
		$cat   = $cats ? $cats[0] : null;
		$story = self::story( $p->ID );
		$thumb = get_the_post_thumbnail_url( $p, 'medium_large' );
		return array(
			'id'       => $p->ID,
			'title'    => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
			'url'      => get_permalink( $p ),
			'time'     => get_post_time( 'U', true, $p ),
			'dateline' => (string) Content::meta( $p->ID, 'dateline' ),
			'cat'      => $cat ? $cat->name : '',
			'cat_slug' => $cat ? $cat->slug : '',
			'parts'    => array_values( self::parts( $p->ID ) ),
			'excerpt'  => self::parts( $p->ID ) ? '' : wp_trim_words( self::text( $p->ID ), 60 ),
			'secs'     => self::seconds( $p->ID ),
			'image'    => $thumb ? $thumb : '',
			'story'    => $story ? array( 'title' => html_entity_decode( get_the_title( $story ), ENT_QUOTES, 'UTF-8' ), 'url' => get_permalink( $story ) ) : null,
		);
	}

	/* ================================================================ Editor */

	public static function box() {
		add_meta_box( 'editorialos-brief', 'The brief in three parts', array( __CLASS__, 'box_render' ), self::CPT, 'normal', 'high' );
	}

	public static function box_render( $post ) {
		wp_nonce_field( 'editorialos_brief_' . $post->ID, 'editorialos_brief_nonce' );
		echo '<p class="description">Answer the three questions in a sentence or two each. The whole brief should read in about 60 seconds (≈' . (int) self::WPM . ' words). These parts are what readers see in the briefs page, swipe mode and listen-aloud; the main text box below is optional extra detail.</p>';
		$hints = array(
			'what' => 'The news in one or two sentences: who, what, where, when.',
			'why'  => 'Why a reader should care: impact, numbers, context.',
			'next' => 'What to watch for: next step, date, decision.',
		);
		foreach ( self::PARTS as $k => $label ) {
			printf(
				'<p><label for="fn-brief-%1$s"><strong>%2$s</strong></label><br><textarea id="fn-brief-%1$s" name="editorialos_brief[%1$s]" rows="3" style="width:100%%" data-fn-brief-part placeholder="%3$s">%4$s</textarea></p>',
				esc_attr( $k ),
				esc_html( $label ),
				esc_attr( $hints[ $k ] ),
				esc_textarea( (string) get_post_meta( $post->ID, '_editorialos_brief_' . $k, true ) )
			);
		}
		$sid     = (int) get_post_meta( $post->ID, '_editorialos_brief_story', true );
		$recent  = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 60, 'no_found_rows' => true ) );
		$options = '<option value="0">— None —</option>';
		$found   = false;
		foreach ( $recent as $r ) {
			$found    = $found || $r->ID === $sid;
			$options .= '<option value="' . (int) $r->ID . '"' . selected( $sid, $r->ID, false ) . '>' . esc_html( wp_html_excerpt( get_the_title( $r ), 90, '…' ) ) . '</option>';
		}
		if ( $sid && ! $found ) {
			$options .= '<option value="' . $sid . '" selected>' . esc_html( get_the_title( $sid ) ) . '</option>';
		}
		echo '<p><label for="fn-brief-story"><strong>Full story (optional)</strong></label><br><select id="fn-brief-story" name="editorialos_brief_story" style="max-width:100%">' . $options . '</select></p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
		echo '<p class="fn-brief-meter" data-fn-brief-meter data-wpm="' . (int) self::WPM . '" style="font-weight:600"></p>';
	}

	public static function box_save( $post_id, $post ) {
		if ( ! isset( $_POST['editorialos_brief_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['editorialos_brief_nonce'] ) ), 'editorialos_brief_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$in = isset( $_POST['editorialos_brief'] ) && is_array( $_POST['editorialos_brief'] ) ? wp_unslash( $_POST['editorialos_brief'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each part sanitized below
		foreach ( array_keys( self::PARTS ) as $k ) {
			$v = isset( $in[ $k ] ) ? mb_substr( sanitize_textarea_field( (string) $in[ $k ] ), 0, 1200 ) : '';
			'' === trim( $v ) ? delete_post_meta( $post_id, '_editorialos_brief_' . $k ) : update_post_meta( $post_id, '_editorialos_brief_' . $k, $v );
		}
		$sid = isset( $_POST['editorialos_brief_story'] ) ? absint( $_POST['editorialos_brief_story'] ) : 0;
		$sid && $sid !== $post_id ? update_post_meta( $post_id, '_editorialos_brief_story', $sid ) : delete_post_meta( $post_id, '_editorialos_brief_story' );
		unset( $post );
	}

	public static function admin_assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::CPT !== $screen->post_type || ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		wp_add_inline_script(
			'jquery-core',
			'(function(){function run(){var m=document.querySelector("[data-fn-brief-meter]");if(!m)return;var wpm=+m.dataset.wpm||220;function t(){var s="";document.querySelectorAll("[data-fn-brief-part]").forEach(function(a){s+=" "+a.value;});var ti=document.querySelector("#title,.editor-post-title__input,.wp-block-post-title");if(ti)s+=" "+(ti.value||ti.textContent||"");var w=(s.trim().match(/\\S+/g)||[]).length,sec=Math.max(0,Math.round(w/wpm*60));m.textContent="≈ "+sec+" seconds to read ("+w+" words)"+(sec>60?" — a little long for a 60-second brief":" ✓");m.style.color=sec>60?"#b32d2e":"#00733a";}document.addEventListener("input",t);setInterval(t,2000);t();}document.readyState!=="loading"?run():document.addEventListener("DOMContentLoaded",run);})();'
		);
	}

	/* ================================================================ Front end */

	public static function query( $q ) {
		if ( is_admin() || ! $q->is_main_query() || ! $q->is_post_type_archive( self::CPT ) ) {
			return;
		}
		$q->set( 'posts_per_page', 40 );
	}

	private static function locate( $name ) {
		$theme = locate_template( array( 'editorialos/' . $name ) );
		return $theme ? $theme : EDITORIALOS_NEWSROOM_DIR . 'templates/' . $name;
	}

	public static function template( $t ) {
		if ( is_post_type_archive( self::CPT ) ) {
			return self::locate( 'briefs-archive.php' );
		}
		if ( is_singular( self::CPT ) ) {
			return self::locate( 'brief-single.php' );
		}
		return $t;
	}

	public static function assets() {
		$need = is_post_type_archive( self::CPT ) || is_singular( self::CPT ) || is_front_page();
		$p    = get_post();
		$need = $need || ( $p && has_shortcode( (string) $p->post_content, 'editorialos_briefs' ) );
		if ( ! $need ) {
			return;
		}
		wp_enqueue_style( 'editorialos-briefs', EDITORIALOS_NEWSROOM_URL . 'assets/front/briefs.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		wp_enqueue_script( 'editorialos-briefs', EDITORIALOS_NEWSROOM_URL . 'assets/front/briefs.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script(
			'editorialos-briefs',
			'editorialosBriefs',
			array(
				'listen'   => __( 'Listen', 'sumcoders-newsroom' ),
				'stop'     => __( 'Stop', 'sumcoders-newsroom' ),
				'copied'   => __( 'Link copied', 'sumcoders-newsroom' ),
				'close'    => __( 'Close', 'sumcoders-newsroom' ),
				'next'     => __( 'Next brief', 'sumcoders-newsroom' ),
				'prev'     => __( 'Previous brief', 'sumcoders-newsroom' ),
				'full'     => __( 'Read the full story', 'sumcoders-newsroom' ),
				/* translators: %d: number of briefs */
				'newSince' => __( '%d new since your last visit', 'sumcoders-newsroom' ),
				'lang'     => str_replace( '_', '-', get_locale() ),
			)
		);
	}

	/** Day heading for a timestamp: Today, Yesterday or the date. */
	public static function day_label( $ts ) {
		$d = wp_date( 'Y-m-d', $ts );
		if ( wp_date( 'Y-m-d' ) === $d ) {
			return __( 'Today', 'sumcoders-newsroom' );
		}
		if ( wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) === $d ) {
			return __( 'Yesterday', 'sumcoders-newsroom' );
		}
		return wp_date( 'l j F', $ts );
	}

	/** One brief card (archive, shortcode, homepage). */
	public static function render_card( array $c, $compact = false ) {
		$o  = '<article class="fnb-card' . ( $compact ? ' fnb-card--compact' : '' ) . '" data-fnb-id="' . (int) $c['id'] . '" data-fnb-cat="' . esc_attr( $c['cat_slug'] ) . '">';
		$o .= '<div class="fnb-card__meta"><time datetime="' . esc_attr( gmdate( 'c', (int) $c['time'] ) ) . '">' . esc_html( wp_date( 'H:i', (int) $c['time'] ) ) . '</time>';
		if ( $c['cat'] ) {
			$o .= '<span class="fnb-card__cat">' . esc_html( $c['cat'] ) . '</span>';
		}
		if ( $c['dateline'] ) {
			$o .= '<span class="fnb-card__where">' . esc_html( $c['dateline'] ) . '</span>';
		}
		/* translators: %d: seconds */
		$o .= '<span class="fnb-card__secs">' . esc_html( sprintf( __( '%d s read', 'sumcoders-newsroom' ), $c['secs'] ) ) . '</span><span class="fnb-card__new">' . esc_html__( 'New', 'sumcoders-newsroom' ) . '</span></div>';
		$o .= '<div class="fnb-card__body">';
		if ( $c['image'] && ! $compact ) {
			$o .= '<img class="fnb-card__img" src="' . esc_url( $c['image'] ) . '" alt="" loading="lazy" decoding="async">';
		}
		$o .= '<h3 class="fnb-card__title"><a href="' . esc_url( $c['url'] ) . '">' . esc_html( $c['title'] ) . '</a></h3>';
		if ( ! $compact ) {
			if ( $c['parts'] ) {
				$o .= '<dl class="fnb-parts">';
				foreach ( $c['parts'] as $p ) {
					$o .= '<div><dt>' . esc_html( $p[0] ) . '</dt><dd>' . esc_html( $p[1] ) . '</dd></div>';
				}
				$o .= '</dl>';
			} elseif ( $c['excerpt'] ) {
				$o .= '<p class="fnb-card__text">' . esc_html( $c['excerpt'] ) . '</p>';
			}
		}
		$o .= '<div class="fnb-card__tools"><button type="button" class="fnb-tool" data-fnb-listen>' . esc_html__( 'Listen', 'sumcoders-newsroom' ) . '</button><button type="button" class="fnb-tool" data-fnb-share data-url="' . esc_url( $c['url'] ) . '" data-title="' . esc_attr( $c['title'] ) . '">' . esc_html__( 'Share', 'sumcoders-newsroom' ) . '</button>';
		if ( $c['story'] ) {
			$o .= '<a class="fnb-tool fnb-tool--story" href="' . esc_url( $c['story']['url'] ) . '">' . esc_html__( 'Full story', 'sumcoders-newsroom' ) . ' →</a>';
		}
		$o .= '</div></div></article>';
		return $o;
	}

	/** JSON for swipe mode. */
	public static function json( array $cards ) {
		return wp_get_inline_script_tag( wp_json_encode( array_values( $cards ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ), array( 'type' => 'application/json', 'data-fnb-data' => true ) );
	}

	public static function shortcode( $a ) {
		$a     = shortcode_atts( array( 'count' => 8, 'layout' => 'timeline' ), (array) $a, 'editorialos_briefs' );
		$posts = get_posts( array( 'post_type' => self::CPT, 'posts_per_page' => max( 1, min( 30, (int) $a['count'] ) ), 'no_found_rows' => true ) );
		if ( ! $posts ) {
			return '';
		}
		$cards = array_map( array( __CLASS__, 'card' ), $posts );
		$o     = '<div class="fnb fnb--' . ( 'cards' === $a['layout'] ? 'cards' : 'timeline' ) . '" data-fnb>';
		$o    .= '<div class="fnb-bar"><button type="button" class="fnb-btn fnb-btn--accent" data-fnb-swipe>' . esc_html__( 'Swipe through', 'sumcoders-newsroom' ) . '</button><button type="button" class="fnb-btn" data-fnb-playall>' . esc_html__( 'Listen to all', 'sumcoders-newsroom' ) . '</button></div><div class="fnb-list">';
		foreach ( $cards as $c ) {
			$o .= self::render_card( $c );
		}
		return $o . '</div>' . self::json( $cards ) . '</div>';
	}
}
