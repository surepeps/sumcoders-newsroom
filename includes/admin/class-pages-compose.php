<?php
/**
 * Sumcoders Newsroom story editor: the newsroom's own "write a story" screen, used instead of the WordPress
 * editor for stories, briefs and market reports. Stories written with Gutenberg blocks keep opening in the
 * block editor (so their blocks are never flattened), and anyone can switch to the WordPress editor.
 *
 * The Sumcoders Newsroom boxes (workflow, story, SEO & sharing) are the same ones the WordPress editor shows,
 * so saving here and saving there store exactly the same fields.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Audit;
use EditorialOS\Newsroom\Content;
use EditorialOS\Newsroom\Settings;
use EditorialOS\Newsroom\Workflow;

defined( 'ABSPATH' ) || exit;

final class Pages_Compose {

	const TAXES = array( 'editorialos_location' => 'Locations', 'editorialos_topic' => 'Topics', 'editorialos_industry' => 'Industries', 'editorialos_company' => 'Companies', 'editorialos_person' => 'People', 'editorialos_series' => 'Series', 'editorialos_event' => 'Events' );

	public static function init() {
		add_action( 'admin_post_editorialos_compose_save', array( __CLASS__, 'save' ) );
		add_action( 'load-post-new.php', array( __CLASS__, 'redirect_new' ) );
		add_action( 'load-post.php', array( __CLASS__, 'redirect_edit' ) );
		add_filter( 'get_edit_post_link', array( __CLASS__, 'edit_link' ), 10, 3 );
	}

	public static function enabled() {
		return (bool) Settings::get( 'composer', false );
	}

	public static function url( $post_id = 0, $type = '' ) {
		$args = array( 'page' => 'editorialos-compose' );
		if ( $post_id ) {
			$args['post'] = (int) $post_id;
		} elseif ( $type && 'post' !== $type ) {
			$args['type'] = $type;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/** Can this post open in the Sumcoders Newsroom editor? (stories without Gutenberg blocks) */
	public static function handles( $post ) {
		$post = get_post( $post );
		return $post && in_array( $post->post_type, Content::story_types(), true ) && ! has_blocks( $post->post_content );
	}

	public static function redirect_new() {
		$type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( self::enabled() && empty( $_GET['editorialos_classic'] ) && in_array( $type, Content::story_types(), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::url( 0, $type ) );
			exit;
		}
	}

	public static function redirect_edit() {
		$id     = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'edit' === $action && $id && self::enabled() && empty( $_GET['editorialos_classic'] ) && self::handles( $id ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::url( $id ) );
			exit;
		}
	}

	public static function edit_link( $link, $post_id, $context ) {
		if ( ! self::enabled() || ! is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! self::handles( $post_id ) ) {
			return $link;
		}
		$url = self::url( $post_id );
		return 'display' === $context ? esc_url( $url ) : $url;
	}

	/* ------------------------------------------------------------------ Screen */

	private static function checklist( $tax, $post_id, $label ) {
		$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'number' => 400 ) );
		if ( is_wp_error( $terms ) ) {
			return;
		}
		$have = wp_get_object_terms( $post_id, $tax, array( 'fields' => 'ids' ) );
		$have = is_wp_error( $have ) ? array() : array_map( 'intval', $have );
		$obj  = get_taxonomy( $tax );
		echo '<details class="fnc-panel"' . ( $have || 'category' === $tax ? ' open' : '' ) . '><summary>' . esc_html( $label ) . ( $have ? ' <span class="fna-count">' . count( $have ) . '</span>' : '' ) . '</summary>';
		if ( count( $terms ) > 8 ) {
			echo '<input type="search" class="fnc-filter" placeholder="Filter ' . esc_attr( strtolower( $label ) ) . '…" data-fnc-filter>';
		}
		echo '<div class="fnc-terms">';
		if ( ! $terms ) {
			echo '<p class="fna-muted">None yet.</p>';
		}
		$name = 'category' === $tax ? 'post_category[]' : 'tax_input[' . $tax . '][]';
		$walk = static function ( $parent, $depth ) use ( &$walk, $terms, $have, $name ) {
			foreach ( $terms as $t ) {
				if ( (int) $t->parent !== (int) $parent ) {
					continue;
				}
				printf( '<label class="fna-check" style="padding-left:%dpx"><input type="checkbox" name="%s" value="%d" %s> %s</label>', (int) $depth * 16, esc_attr( $name ), (int) $t->term_id, checked( in_array( (int) $t->term_id, $have, true ), true, false ), esc_html( $t->name ) );
				$walk( $t->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		echo '</div>';
		if ( $obj && current_user_can( $obj->cap->edit_terms ) ) {
			echo '<input type="text" class="fnc-newterm" name="new_terms[' . esc_attr( $tax ) . ']" placeholder="+ Add new (comma-separated)">';
		}
		echo '</details>';
	}

	public static function routes() {
		$can = static fn( $req ) => current_user_can( 'edit_post', (int) $req['id'] );
		register_rest_route(
			'editorialos/v1',
			'/compose/(?P<id>\d+)/autosave',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'callback'            => array( __CLASS__, 'autosave' ),
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/compose/(?P<id>\d+)/lock',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'callback'            => static function ( $req ) {
					require_once ABSPATH . 'wp-admin/includes/post.php';
					$id   = (int) $req['id'];
					$held = wp_check_post_lock( $id );
					if ( $held ) {
						$u = get_userdata( $held );
						return array( 'locked' => true, 'by' => $u ? $u->display_name : '' );
					}
					wp_set_post_lock( $id );
					return array( 'locked' => false );
				},
			)
		);
	}

	/** Server autosave: drafts are updated in place; published or scheduled stories get a WordPress autosave (the live story is untouched until Update). */
	public static function autosave( $req ) {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$id   = (int) $req['id'];
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, Content::story_types(), true ) ) {
			return new \WP_Error( 'editorialos_compose', 'Story not found.', array( 'status' => 404 ) );
		}
		$title   = sanitize_text_field( (string) $req['title'] );
		$content = (string) $req['content'];
		$excerpt = sanitize_textarea_field( (string) $req['excerpt'] );
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$content = wp_kses_post( $content );
		}
		if ( in_array( $post->post_status, array( 'auto-draft', 'draft', 'pending' ), true ) ) {
			$r = wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => $excerpt, 'post_status' => 'auto-draft' === $post->post_status ? 'draft' : $post->post_status ) ), true );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			foreach ( array( 'kicker' => 40, 'subtitle' => 300 ) as $k => $max ) {
				if ( isset( $req[ $k ] ) ) {
					Content::set_meta( $id, $k, mb_substr( sanitize_text_field( (string) $req[ $k ] ), 0, $max ) );
				}
			}
			$preview = get_preview_post_link( $id );
		} else {
			$r = wp_create_post_autosave( wp_slash( array( 'post_ID' => $id, 'post_title' => $title, 'content' => $content, 'excerpt' => $excerpt ) ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$preview = get_preview_post_link( $id, array( 'preview_id' => $id, 'preview_nonce' => wp_create_nonce( 'post_preview_' . $id ) ) );
		}
		wp_set_post_lock( $id );
		return array( 'saved' => time(), 'time' => wp_date( 'H:i' ), 'preview' => $preview, 'status' => get_post_status( $id ) );
	}

	public static function render() {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$id   = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'post'; // phpcs:ignore WordPress.Security.NonceVerification
		$type = in_array( $type, Content::story_types(), true ) && post_type_exists( $type ) ? $type : 'post';
		if ( $id ) {
			$post = get_post( $id );
			if ( ! $post || ! in_array( $post->post_type, Content::story_types(), true ) || ! current_user_can( 'edit_post', $id ) ) {
				Admin::head( 'Story not found', 'It may have been deleted, or you cannot edit it.' );
				return;
			}
		} else {
			if ( ! current_user_can( get_post_type_object( $type )->cap->create_posts ) ) {
				Admin::head( 'Not allowed', 'Your role cannot write this kind of story.' );
				return;
			}
			$post = get_default_post_to_edit( $type, true );
		}
		$id      = $post->ID;
		$tobj    = get_post_type_object( $post->post_type );
		$state   = Workflow::state( $post );
		$new     = 'auto-draft' === $post->post_status;
		$live    = 'publish' === $post->post_status;
		$lock    = wp_check_post_lock( $id );
		$classic = add_query_arg( 'editorialos_classic', 1, $new ? admin_url( 'post-new.php' . ( 'post' !== $post->post_type ? '?post_type=' . $post->post_type : '' ) ) : admin_url( 'post.php?post=' . $id . '&action=edit' ) );
		if ( has_blocks( $post->post_content ) ) {
			Admin::head( get_the_title( $post ), 'This story was written with WordPress blocks. To keep its layout intact, edit it in the block editor.', '<a class="fna-btn fna-btn--accent" href="' . esc_url( $classic ) . '">Open in the block editor</a>' );
			return;
		}
		if ( ! $lock ) {
			wp_set_post_lock( $id );
		}
		$can_publish = current_user_can( $tobj->cap->publish_posts ) && ( ! Settings::get( 'require_approval', false ) || current_user_can( 'editorialos_approve' ) || 'approved' === $state || $live );
		$thumb       = (int) get_post_thumbnail_id( $id );
		$thumb_alt   = $thumb ? (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true ) : '';
		$thumb_cap   = $thumb ? (string) wp_get_attachment_caption( $thumb ) : '';
		$title_val   = $new && 'Auto Draft' === $post->post_title ? '' : $post->post_title;
		$stand       = (string) Content::meta( $id, 'subtitle' );
		$stand       = '' !== $stand ? $stand : $post->post_excerpt;
		$author      = get_userdata( (int) $post->post_author );
		$revs        = $new ? array() : wp_get_post_revisions( $id, array( 'fields' => 'ids', 'posts_per_page' => 50 ) );
		$config      = array(
			'id'       => $id,
			'status'   => $post->post_status,
			'live'     => $live,
			'preview'  => $live ? get_permalink( $post ) : get_preview_post_link( $post ),
			'home'     => home_url( '/' ),
			'canPub'   => $can_publish,
			'locked'   => $lock ? ( get_userdata( $lock ) ? get_userdata( $lock )->display_name : 'Someone' ) : '',
			'savedAt'  => $new ? 0 : Content::modified_ts( $post ),
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="fns" id="fnc" data-fnc="' . (int) $id . '" novalidate>';
		echo '<input type="hidden" name="action" value="editorialos_compose_save"><input type="hidden" name="post_ID" value="' . (int) $id . '"><input type="hidden" name="excerpt" value="' . esc_attr( $post->post_excerpt ) . '" data-fns-excerpt>';
		wp_nonce_field( 'editorialos_compose_' . $id, 'editorialos_compose_nonce' );
		wp_print_inline_script_tag( wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/json', 'id' => 'fns-config' ) );

		/* ---------------- Action bar ---------------- */
		echo '<header class="fns-bar"><div class="fns-bar__l"><a class="fns-icon" href="' . esc_url( admin_url( 'admin.php?page=editorialos-articles' ) ) . '" title="All articles"><span class="dashicons dashicons-arrow-left-alt" aria-hidden="true"></span><span class="screen-reader-text">All articles</span></a><div class="fns-doc"><span class="fns-doc__type">' . esc_html( $tobj->labels->singular_name ) . '</span><span class="fns-doc__title" data-fns-doctitle>' . esc_html( $title_val ? $title_val : 'Untitled story' ) . '</span></div>' . Admin::state_badge( $new ? 'draft' : $state ) . '<span class="fns-save" data-fns-save><span class="fns-save__dot"></span><span data-fns-save-text>' . ( $new ? 'Not saved yet' : 'Saved' ) . '</span></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- state_badge escapes
		echo '<div class="fns-bar__c" role="group" aria-label="View"><button type="button" class="is-on" data-fns-view="write"><span class="dashicons dashicons-edit" aria-hidden="true"></span> Write</button><button type="button" data-fns-view="desktop" title="Preview on a computer"><span class="dashicons dashicons-desktop" aria-hidden="true"></span><span class="fns-hide-s"> Desktop</span></button><button type="button" data-fns-view="tablet" title="Preview on a tablet"><span class="dashicons dashicons-tablet" aria-hidden="true"></span></button><button type="button" data-fns-view="phone" title="Preview on a phone"><span class="dashicons dashicons-smartphone" aria-hidden="true"></span></button></div>';
		echo '<div class="fns-bar__r"><button type="button" class="fns-icon" data-fns-toggle="rail" title="Outline & checklist (Ctrl+Shift+O)"><span class="dashicons dashicons-editor-ul" aria-hidden="true"></span></button><button type="button" class="fns-icon" data-fns-toggle="focus" title="Focus mode (Ctrl+.)"><span class="dashicons dashicons-editor-expand" aria-hidden="true"></span></button><button type="button" class="fns-icon" data-fns-help title="Keyboard shortcuts (?)"><span class="dashicons dashicons-keyboard-hide" aria-hidden="true"></span></button>';
		if ( ! $live ) {
			echo '<button class="fna-btn" name="intent" value="draft" data-fns-draft>Save draft</button>';
		}
		if ( $live ) {
			echo '<a class="fna-btn" href="' . esc_url( get_permalink( $post ) ) . '" target="_blank" rel="noopener">View ↗</a><button class="fna-btn fna-btn--accent" name="intent" value="update" data-fns-primary>Update</button>';
		} elseif ( $can_publish ) {
			echo '<div class="fns-split"><button type="button" class="fna-btn fna-btn--accent" data-fns-publish data-fns-primary>' . ( 'future' === $post->post_status ? 'Reschedule' : 'Publish' ) . '</button><button type="button" class="fna-btn fna-btn--accent fns-split__more" data-fns-menu aria-haspopup="true" aria-expanded="false"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span><span class="screen-reader-text">More publishing options</span></button><div class="fns-menu" hidden><button type="button" data-fns-publish>Publish now</button><button type="button" data-fns-schedule>Schedule…</button><button name="intent" value="pending">Submit for review</button></div></div>';
		} else {
			echo '<button class="fna-btn fna-btn--accent" name="intent" value="pending" data-fns-primary>Submit for review</button>';
		}
		echo '</div></header>';

		if ( $lock ) {
			echo '<div class="fna-notice fna-notice--warn fns-lock"><strong>' . esc_html( $config['locked'] ) . ' is editing this story right now.</strong> Saving here may overwrite their changes.</div>';
		}

		echo '<div class="fns-body">';

		/* ---------------- Left rail ---------------- */
		echo '<aside class="fns-rail" data-fns-rail><button type="button" class="fns-rail__close" data-fns-toggle="rail" aria-label="Close the panel">&times;</button><div class="fns-tabs fns-tabs--rail" role="tablist"><button type="button" role="tab" aria-selected="false" data-fns-tab="outline"><span class="dashicons dashicons-editor-ol" aria-hidden="true"></span><span>Outline</span></button><button type="button" role="tab" aria-selected="true" data-fns-tab="check"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span>Checklist</span><em class="fns-score" data-fns-score>0%</em></button><button type="button" role="tab" aria-selected="false" data-fns-tab="activity"><span class="dashicons dashicons-backup" aria-hidden="true"></span><span>Activity</span></button></div>';
		echo '<div class="fns-pane" data-fns-pane="outline" hidden><ol class="fns-outline" data-fns-outline><li class="fna-muted">Add Heading 2 and Heading 3 subheads; they appear here.</li></ol></div>';
		echo '<div class="fns-pane" data-fns-pane="check"><div class="fns-ring" data-fns-ring><svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.9" class="fns-ring__bg"/><circle cx="18" cy="18" r="15.9" class="fns-ring__fg" stroke-dasharray="0 100" data-fns-ringfg/></svg><strong data-fns-ringtext>0%</strong><span>ready</span></div><ul class="fns-checks" data-fns-checks></ul></div>';
		echo '<div class="fns-pane" data-fns-pane="activity" hidden><ul class="fns-activity">';
		$hist = $new ? array() : Workflow::history( $id, 25 );
		if ( ! $hist ) {
			echo '<li class="fna-muted">Saves, submissions, reviews and notes will appear here.</li>';
		}
		foreach ( $hist as $h ) {
			$u = get_userdata( (int) $h->user_id );
			echo '<li class="' . ( 'note' === $h->action ? 'is-note' : '' ) . '"><span class="fna-dot fna-dot--' . esc_attr( in_array( $h->action, array( 'approved', 'published' ), true ) ? 'ok' : ( 'rejected' === $h->action ? 'bad' : 'info' ) ) . '"></span><div><strong>' . esc_html( $u ? $u->display_name : 'System' ) . '</strong> ' . esc_html( str_replace( '_', ' ', $h->action ) ) . ( $h->note ? '<q>' . esc_html( $h->note ) . '</q>' : '' ) . '<small>' . esc_html( human_time_diff( strtotime( $h->created_at . ' UTC' ) ) ) . ' ago</small></div></li>';
		}
		echo '</ul>' . ( $revs ? '<p><a href="' . esc_url( admin_url( 'revision.php?revision=' . (int) reset( $revs ) ) ) . '">Compare ' . count( $revs ) . ' revision' . ( 1 === count( $revs ) ? '' : 's' ) . ' →</a></p>' : '' ) . '</div></aside>';

		/* ---------------- Canvas ---------------- */
		echo '<main class="fns-canvas" data-fns-canvas><div class="fns-paper" data-fns-paper>';
		echo '<input type="text" class="fns-kicker" placeholder="KICKER" maxlength="40" value="' . esc_attr( (string) Content::meta( $id, 'kicker' ) ) . '" data-fns-kicker aria-label="Kicker (short label above the headline)">';
		echo '<textarea name="post_title" class="fns-title" rows="1" placeholder="Write a headline" maxlength="200" data-fns-title aria-label="Headline">' . esc_textarea( $title_val ) . '</textarea><div class="fns-hint" data-fns-titlehint></div>';
		echo '<textarea class="fns-stand" rows="2" placeholder="Standfirst — one or two sentences on why this matters" maxlength="300" data-fns-stand aria-label="Standfirst">' . esc_textarea( $stand ) . '</textarea>';
		echo '<div class="fns-byline">' . get_avatar( $post->post_author, 28 ) . '<span>By <strong data-fns-byline>' . esc_html( $author ? $author->display_name : '' ) . '</strong></span><span class="fns-dot">·</span><span data-fns-dateline>' . esc_html( $live || 'future' === $post->post_status ? get_the_date( 'j F Y, H:i', $post ) : 'Not published' ) . '</span><span class="fns-dot">·</span><span data-fns-readtime>1 min read</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- get_avatar

		$img = $thumb ? wp_get_attachment_image_url( $thumb, 'large' ) : '';
		echo '<figure class="fns-hero' . ( $img ? ' has-img' : '' ) . '" data-fns-hero><input type="hidden" name="thumbnail" value="' . (int) $thumb . '" data-fns-thumb><div class="fns-hero__drop" data-fns-drop tabindex="0" role="button" aria-label="Featured image: drop a picture here or press Enter to choose one">' . ( $img ? '<img src="' . esc_url( $img ) . '" alt="">' : '' ) . '<div class="fns-hero__empty"><span class="dashicons dashicons-format-image" aria-hidden="true"></span><strong>Featured image</strong><span>Drop a picture here, or</span><span><button type="button" class="fna-btn fna-btn--sm" data-fns-pick>Choose from library</button> <label class="fna-btn fna-btn--sm">Upload<input type="file" accept="image/*" hidden data-fns-file></label></span></div><div class="fns-hero__busy" hidden><span></span>Uploading…</div><div class="fns-hero__tools"><button type="button" class="fns-chip" data-fns-pick>Replace</button><button type="button" class="fns-chip" data-fns-unset>Remove</button></div></div>';
		echo '<figcaption class="fns-hero__meta"><input type="text" placeholder="Caption / photo credit" value="' . esc_attr( $thumb_cap ) . '" data-fns-caption aria-label="Image caption"><input type="text" placeholder="Describe the picture for people who cannot see it (alt text)" value="' . esc_attr( $thumb_alt ) . '" data-fns-alt aria-label="Alt text"></figcaption></figure>';

		echo '<div class="fns-insert" role="toolbar" aria-label="Insert"><span class="fns-insert__l">Insert</span><button type="button" data-fns-ins="pull"><span class="dashicons dashicons-format-quote" aria-hidden="true"></span>Pull quote</button><button type="button" data-fns-ins="facts"><span class="dashicons dashicons-list-view" aria-hidden="true"></span>Key facts</button><button type="button" data-fns-ins="related"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span>Related story</button><button type="button" data-fns-ins="embed"><span class="dashicons dashicons-video-alt3" aria-hidden="true"></span>Embed</button><button type="button" data-fns-ins="note"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span>Editor’s note</button><button type="button" data-fns-ins="divider"><span class="dashicons dashicons-minus" aria-hidden="true"></span>Divider</button><button type="button" data-fns-ins="snippet"><span class="dashicons dashicons-screenoptions" aria-hidden="true"></span>Snippet</button><button type="button" data-fns-ins="savesnippet" title="Save the selected text (or the whole story) as a reusable snippet"><span class="dashicons dashicons-saved" aria-hidden="true"></span>Save as snippet</button></div>';
		echo '<div class="fns-editor">';
		wp_editor(
			$post->post_content,
			'fnc_content',
			array(
				'textarea_name' => 'content',
				'media_buttons' => current_user_can( 'upload_files' ),
				'textarea_rows' => 24,
				'editor_height' => 560,
				'tinymce'       => array(
					'toolbar1'      => 'formatselect,bold,italic,underline,strikethrough,link,unlink,bullist,numlist,blockquote,alignleft,aligncenter,alignright,hr,removeformat,charmap,undo,redo,fullscreen',
					'toolbar2'      => '',
					'block_formats' => 'Paragraph=p;Subhead=h2;Small subhead=h3;Minor heading=h4;Preformatted=pre',
					'body_class'    => 'fn-prose fns-mce',
				),
			)
		);
		echo '</div></div>';
		echo '<div class="fns-preview" data-fns-preview hidden><div class="fns-device" data-fns-device><iframe title="Story preview" data-fns-frame loading="lazy"></iframe></div><p class="fna-muted fns-preview__note">The preview saves your changes first. Published stories preview the unsaved changes without touching the live page.</p></div>';
		echo '<footer class="fns-status"><span data-fns-words>0 words</span><span data-fns-chars>0 characters</span><span data-fns-paras>0 paragraphs</span><span class="fns-goal"><label>Goal <input type="number" min="0" step="50" data-fns-goal aria-label="Word goal"></label><span class="fns-goal__bar"><i data-fns-goalbar></i></span></span></footer></main>';

		/* ---------------- Inspector ---------------- */
		echo '<aside class="fns-inspector"><div class="fns-tabs fns-tabs--icons" role="tablist">';
		foreach ( array( 'publish' => array( 'Publish', 'calendar-alt' ), 'organize' => array( 'Organise', 'category' ), 'seo' => array( 'SEO & social', 'share' ), 'workflow' => array( 'Workflow', 'yes-alt' ), 'story' => array( 'Story', 'admin-generic' ) ) as $k => $t ) {
			printf( '<button type="button" role="tab" aria-selected="%s" data-fns-itab="%s" title="%s"><span class="dashicons dashicons-%s" aria-hidden="true"></span><span>%s</span></button>', 'publish' === $k ? 'true' : 'false', esc_attr( $k ), esc_attr( $t[0] ), esc_attr( $t[1] ), esc_html( $t[0] ) );
		}
		echo '</div>';

		// Publish
		$date = 'future' === $post->post_status || $live ? mysql2date( 'Y-m-d\TH:i', $post->post_date ) : '';
		echo '<div class="fns-ipane" data-fns-ipane="publish"><div class="fns-card"><h3>Status</h3><p class="fns-status-line">' . Admin::state_badge( $new ? 'draft' : $state ) . ' ' . esc_html( $live ? 'Live since ' . get_the_date( 'j M Y, H:i', $post ) : ( 'future' === $post->post_status ? 'Publishes ' . get_the_date( 'j M Y, H:i', $post ) : 'Not on the site yet' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( current_user_can( $tobj->cap->publish_posts ) ) {
			echo '<label class="fna-field"><span>Publish at (blank: immediately)</span><input type="datetime-local" name="post_date" value="' . esc_attr( $date ) . '" data-fns-date></label><div class="fns-quick" data-fns-quick><button type="button" data-in="60">In 1 hour</button><button type="button" data-at="07:00">Tomorrow 07:00</button><button type="button" data-at="12:00">Tomorrow 12:00</button><button type="button" data-clear>Now</button></div>';
		}
		if ( current_user_can( 'edit_others_posts' ) ) {
			echo '<label class="fna-field"><span>Byline</span>';
			Admin::user_select( 'post_author', (int) $post->post_author, 'edit_posts', '—', 'data-fns-author' );
			echo '</label>';
		}
		$co   = array_slice( Content::authors( $id ), 1 );
		$team = get_users( array( 'orderby' => 'display_name', 'number' => 300, 'role__not_in' => array( 'subscriber', 'editorialos_suspended' ) ) );
		$team = array_values( array_filter( $team, static fn( $u ) => user_can( $u, 'edit_posts' ) || in_array( (int) $u->ID, $co, true ) ) );
		echo '<div class="fna-field"><span>Co-authors</span><div class="fns-people" data-fns-people><input type="hidden" name="coauthors_sent" value="1"><span data-fns-peoplelist>';
		foreach ( $co as $uid ) {
			$u = get_userdata( $uid );
			if ( $u ) {
				echo '<span class="fns-person">' . get_avatar( $uid, 20 ) . esc_html( $u->display_name ) . '<input type="hidden" name="coauthors[]" value="' . (int) $uid . '"><button type="button" aria-label="Remove ' . esc_attr( $u->display_name ) . '">&times;</button></span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- get_avatar
			}
		}
		echo '</span><select data-fns-addperson aria-label="Add a co-author"><option value="">+ Add a co-author</option>';
		foreach ( $team as $u ) {
			printf( '<option value="%d" data-avatar="%s">%s</option>', (int) $u->ID, esc_url( (string) get_avatar_url( $u->ID, array( 'size' => 40 ) ) ), esc_html( $u->display_name ) );
		}
		echo '</select></div><small class="fna-muted">Everyone listed shares the byline, and the story appears on each person’s author page.</small></div>';
		echo '<label class="fna-check"><input type="checkbox" name="comment_status" value="open" ' . checked( 'open', $post->comment_status, false ) . '> Allow comments</label></div>';
		echo '<div class="fns-card"><h3>Links</h3><p class="fns-links"><a href="' . esc_url( $classic ) . '">Open in the WordPress editor</a>' . ( $revs ? '<a href="' . esc_url( admin_url( 'revision.php?revision=' . (int) reset( $revs ) ) ) . '">Revisions (' . count( $revs ) . ')</a>' : '' ) . ( ! $new && current_user_can( 'delete_post', $id ) ? '<a class="fna-link--danger" href="' . esc_url( get_delete_post_link( $id ) ) . '" data-confirm="Move this story to the bin?">Move to bin</a>' : '' ) . '</p></div></div>';

		// Organise
		echo '<div class="fns-ipane" data-fns-ipane="organize" hidden>';
		if ( is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			self::checklist( 'category', $id, 'Desks' );
		}
		if ( is_object_in_taxonomy( $post->post_type, 'post_tag' ) ) {
			$tags = wp_get_post_tags( $id, array( 'fields' => 'names' ) );
			echo '<details class="fnc-panel" open><summary>Tags</summary><div class="fns-tagbox" data-fns-tags><input type="hidden" name="tags_input" value="' . esc_attr( implode( ', ', $tags ) ) . '" data-fns-tagsval><span data-fns-taglist></span><input type="text" placeholder="Add a tag, press Enter" data-fns-taginput aria-label="Add a tag"></div></details>';
		}
		foreach ( self::TAXES as $tax => $label ) {
			if ( taxonomy_exists( $tax ) && is_object_in_taxonomy( $post->post_type, $tax ) ) {
				self::checklist( $tax, $id, $label );
			}
		}
		echo '</div>';

		// SEO & social: the Sumcoders Newsroom fields plus live previews
		echo '<div class="fns-ipane" data-fns-ipane="seo" hidden><div class="fns-card"><h3>Search result</h3><div class="fns-serp" data-fns-serp><span class="fns-serp__url"></span><strong class="fns-serp__title"></strong><span class="fns-serp__desc"></span></div></div><div class="fns-card"><h3>Social card</h3><div class="fns-social" data-fns-social><div class="fns-social__img"></div><div class="fns-social__body"><span class="fns-social__host"></span><strong class="fns-social__title"></strong><span class="fns-social__desc"></span></div></div></div><div class="fns-card fns-native">';
		Workflow::render_seo( $post );
		echo '</div></div>';

		echo '<div class="fns-ipane" data-fns-ipane="workflow" hidden><div class="fns-card fns-native">';
		Workflow::render_workflow( $post );
		echo '</div></div>';
		echo '<div class="fns-ipane" data-fns-ipane="story" hidden><div class="fns-card fns-native">';
		Workflow::render( $post );
		echo '</div></div></aside></div>';

		/* ---------------- Dialogs ---------------- */
		echo '<dialog class="fna-modal fns-modal" data-fns-dlg="publish"><div class="fna-modal-body"><h2 data-fns-pubtitle>Publish this story?</h2><div data-fns-pubcheck></div><label class="fna-field" data-fns-pubwhen hidden><span>Publish at</span><input type="datetime-local" data-fns-pubdate></label><div class="fna-modal-btns"><button type="button" class="fna-btn" data-fns-close>Keep editing</button><button class="fna-btn fna-btn--accent" name="intent" value="publish" data-fns-confirm>Publish now</button></div></div></dialog>';
		echo '<dialog class="fna-modal fns-modal" data-fns-dlg="related"><div class="fna-modal-body"><h2>Link a related story</h2><input type="search" placeholder="Search stories…" data-fns-relq><ul class="fns-results" data-fns-relres></ul><div class="fna-modal-btns"><button type="button" class="fna-btn" data-fns-close>Close</button></div></div></dialog>';
		echo '<dialog class="fna-modal fns-modal" data-fns-dlg="snippets"><div class="fna-modal-body"><h2>Insert a snippet</h2><p class="fna-muted">Reusable pieces saved by you, or shared with the newsroom.</p><input type="search" placeholder="Search snippets…" data-fns-snipq><ul class="fns-results fns-snippets" data-fns-sniplist><li class="fna-muted">Loading…</li></ul><div class="fns-snip-preview fn-prose" data-fns-snipprev hidden style="max-height:220px;overflow:auto;border:1px solid var(--fa-line);border-radius:8px;padding:8px 12px;margin-top:8px"></div><div class="fna-modal-btns"><button type="button" class="fna-btn" data-fns-close>Close</button><button type="button" class="fna-btn fna-btn--accent" data-fns-snipgo disabled>Insert</button></div></div></dialog>';
		echo '<dialog class="fna-modal fns-modal" data-fns-dlg="savesnippet"><div class="fna-modal-body"><h2>Save as snippet</h2><p class="fna-muted" data-fns-snipsrc></p><label class="fna-field"><span>Name</span><input type="text" maxlength="120" data-fns-snipname placeholder="e.g. Election fact box"></label><label class="fna-check"><input type="checkbox" data-fns-snipshare> Share with the newsroom</label><div class="fna-modal-btns"><button type="button" class="fna-btn" data-fns-close>Cancel</button><button type="button" class="fna-btn fna-btn--accent" data-fns-snipsave>Save snippet</button></div></div></dialog>';
		echo '<dialog class="fna-modal fns-modal" data-fns-dlg="embed"><div class="fna-modal-body"><h2>Embed</h2><p class="fna-muted">Paste a YouTube, X (Twitter), Instagram, TikTok, Facebook, Spotify or SoundCloud link. WordPress turns it into a player.</p><input type="url" placeholder="https://" data-fns-embedurl><div class="fna-modal-btns"><button type="button" class="fna-btn" data-fns-close>Cancel</button><button type="button" class="fna-btn fna-btn--accent" data-fns-embedgo>Insert</button></div></div></dialog>';
		echo '<dialog class="fna-modal fns-modal" data-fns-dlg="help"><div class="fna-modal-body"><h2>Keyboard shortcuts</h2><dl class="fns-keys"><dt><kbd>Ctrl</kbd>+<kbd>S</kbd></dt><dd>Save</dd><dt><kbd>Ctrl</kbd>+<kbd>Enter</kbd></dt><dd>Publish / Update</dd><dt><kbd>Ctrl</kbd>+<kbd>Shift</kbd>+<kbd>P</kbd></dt><dd>Preview</dd><dt><kbd>Ctrl</kbd>+<kbd>.</kbd></dt><dd>Focus mode</dd><dt><kbd>Ctrl</kbd>+<kbd>Shift</kbd>+<kbd>O</kbd></dt><dd>Outline & checklist</dd><dt><kbd>Esc</kbd></dt><dd>Back to writing</dd><dt><kbd>?</kbd></dt><dd>This list</dd></dl><p class="fna-muted">On a Mac, use <kbd>⌘</kbd> for <kbd>Ctrl</kbd>.</p><div class="fna-modal-btns"><button type="button" class="fna-btn" data-fns-close>Close</button></div></div></dialog>';
		echo '</form>';
	}

	/* ------------------------------------------------------------------ Save */

	public static function save() {
		$id = isset( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : 0;
		check_admin_referer( 'editorialos_compose_' . $id, 'editorialos_compose_nonce' );
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, Content::story_types(), true ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You cannot edit this story.', 'sumcoders-newsroom' ), 403 );
		}
		$tobj   = get_post_type_object( $post->post_type );
		$intent = isset( $_POST['intent'] ) ? sanitize_key( wp_unslash( $_POST['intent'] ) ) : 'draft';
		$arr    = array(
			'ID'             => $id,
			'post_title'     => isset( $_POST['post_title'] ) ? sanitize_text_field( wp_unslash( $_POST['post_title'] ) ) : '',
			'post_content'   => isset( $_POST['content'] ) ? wp_unslash( $_POST['content'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- filtered by wp_insert_post (kses for users without unfiltered_html)
			'post_excerpt'   => isset( $_POST['excerpt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['excerpt'] ) ) : '',
			'comment_status' => ! empty( $_POST['comment_status'] ) ? 'open' : 'closed',
		);
		if ( '' === trim( $arr['post_title'] ) && 'draft' !== $intent && 'preview' !== $intent ) {
			Admin::toast( 'error', 'Write a headline first.' );
			wp_safe_redirect( self::url( $id ) );
			exit;
		}
		if ( isset( $_POST['post_author'] ) && current_user_can( 'edit_others_posts' ) ) {
			$a = get_userdata( absint( $_POST['post_author'] ) );
			if ( $a && user_can( $a, 'edit_posts' ) ) {
				$arr['post_author'] = $a->ID;
			}
		}
		$can_publish = current_user_can( $tobj->cap->publish_posts );
		$when        = isset( $_POST['post_date'] ) ? sanitize_text_field( wp_unslash( $_POST['post_date'] ) ) : '';
		$when        = preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $when ) ? str_replace( 'T', ' ', $when ) . ':00' : '';
		switch ( $intent ) {
			case 'publish':
				if ( $can_publish ) {
					if ( $when && strtotime( get_gmt_from_date( $when ) . ' UTC' ) > time() ) {
						$arr['post_status']   = 'future';
						$arr['post_date']     = $when;
						$arr['post_date_gmt'] = get_gmt_from_date( $when );
					} else {
						$arr['post_status'] = 'publish';
						if ( $when ) {
							$arr['post_date']     = $when;
							$arr['post_date_gmt'] = get_gmt_from_date( $when );
						}
					}
				} elseif ( 'auto-draft' === $post->post_status ) {
					$arr['post_status'] = 'draft';
				}
				break;
			case 'pending':
				if ( 'auto-draft' === $post->post_status ) {
					$arr['post_status'] = 'draft'; // saved first, then submitted through the workflow below
				}
				break;
			case 'update':
				if ( $when && $can_publish && 'publish' === $post->post_status ) {
					$arr['post_date']     = $when;
					$arr['post_date_gmt'] = get_gmt_from_date( $when );
				}
				break;
			default: // draft, preview
				if ( in_array( $post->post_status, array( 'auto-draft', 'draft' ), true ) || ( 'pending' === $post->post_status && 'draft' === $intent ) ) {
					$arr['post_status'] = 'auto-draft' === $post->post_status || 'draft' === $intent ? 'draft' : $post->post_status;
				}
		}
		// Terms
		if ( isset( $_POST['post_category'] ) || is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			$arr['post_category'] = isset( $_POST['post_category'] ) ? array_map( 'absint', (array) $_POST['post_category'] ) : array();
		}
		if ( isset( $_POST['tags_input'] ) ) {
			$arr['tags_input'] = sanitize_text_field( wp_unslash( $_POST['tags_input'] ) );
		}
		$tax_in = array();
		foreach ( array_keys( self::TAXES ) as $tax ) {
			if ( ! taxonomy_exists( $tax ) || ! is_object_in_taxonomy( $post->post_type, $tax ) ) {
				continue;
			}
			$ids = isset( $_POST['tax_input'][ $tax ] ) ? array_map( 'absint', (array) wp_unslash( $_POST['tax_input'][ $tax ] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$obj = get_taxonomy( $tax );
			if ( ! empty( $_POST['new_terms'][ $tax ] ) && current_user_can( $obj->cap->edit_terms ) ) {
				foreach ( explode( ',', sanitize_text_field( wp_unslash( $_POST['new_terms'][ $tax ] ) ) ) as $nm ) {
					$nm = trim( $nm );
					if ( '' === $nm ) {
						continue;
					}
					$ex = get_term_by( 'name', $nm, $tax );
					$r  = $ex ? array( 'term_id' => $ex->term_id ) : wp_insert_term( $nm, $tax );
					if ( ! is_wp_error( $r ) ) {
						$ids[] = (int) $r['term_id'];
					}
				}
			}
			if ( current_user_can( $obj->cap->assign_terms ) ) {
				$tax_in[ $tax ] = array_values( array_unique( array_filter( $ids ) ) );
			}
		}
		if ( ! empty( $_POST['new_terms']['category'] ) && current_user_can( 'manage_categories' ) ) {
			foreach ( explode( ',', sanitize_text_field( wp_unslash( $_POST['new_terms']['category'] ) ) ) as $nm ) {
				$nm = trim( $nm );
				if ( '' !== $nm ) {
					$r = wp_create_category( $nm );
					if ( $r ) {
						$arr['post_category'][] = (int) $r;
					}
				}
			}
		}
		if ( isset( $arr['post_category'] ) && ! array_filter( $arr['post_category'] ) ) {
			unset( $arr['post_category'] ); // WordPress puts it in the default category
		}

		$r = wp_update_post( wp_slash( $arr ), true ); // save_post runs the Sumcoders Newsroom boxes (their nonce and fields are in this form)
		if ( is_wp_error( $r ) ) {
			Admin::toast( 'error', $r->get_error_message() );
			wp_safe_redirect( self::url( $id ) );
			exit;
		}
		foreach ( $tax_in as $tax => $ids ) {
			wp_set_object_terms( $id, $ids, $tax );
		}
		$thumb = isset( $_POST['thumbnail'] ) ? absint( $_POST['thumbnail'] ) : 0;
		if ( $thumb && wp_attachment_is_image( $thumb ) ) {
			set_post_thumbnail( $id, $thumb );
		} else {
			delete_post_thumbnail( $id );
		}
		if ( ! empty( $_POST['coauthors_sent'] ) ) {
			Content::set_coauthors( $id, isset( $_POST['coauthors'] ) ? array_map( 'absint', (array) $_POST['coauthors'] ) : array() );
		}
		wp_set_post_lock( $id );

		$now = get_post( $id );
		if ( 'preview' === $intent ) {
			wp_safe_redirect( 'publish' === $now->post_status ? get_permalink( $now ) : get_preview_post_link( $now ) );
			exit;
		}
		$msg = array(
			'publish' => 'Published.',
			'future'  => 'Scheduled for ' . get_the_date( 'j M Y, H:i', $now ) . '.',
			'pending' => 'Submitted for review — the editors have been told.',
			'draft'   => 'Draft saved.',
		)[ $now->post_status ] ?? 'Saved.';
		if ( 'update' === $intent ) {
			$msg = 'Updated. Readers see the change now.';
		}
		if ( 'publish' === $intent && ! $can_publish ) {
			$msg = 'You cannot publish, so the story was submitted for review.';
		}
		if ( 'publish' === $intent && $can_publish && 'pending' === $now->post_status ) {
			$msg = 'This story needs approval before it can be published, so it was sent for review.';
		}
		if ( 'pending' === $intent || ( 'publish' === $intent && ! $can_publish ) ) {
			$sub = in_array( Workflow::state( $now ), array( 'draft', 'rejected' ), true ) ? Workflow::run( $id, 'submit' ) : true;
			$now = get_post( $id );
			if ( is_wp_error( $sub ) ) {
				$msg = $sub->get_error_message();
			} else {
				$msg = 'Submitted for review — the editors have been told.';
			}
		}
		Admin::toast( 'success', $msg );
		wp_safe_redirect( self::url( $id ) );
		exit;
	}
}
