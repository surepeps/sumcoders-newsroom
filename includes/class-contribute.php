<?php
/**
 * Contributor portal: [editorialos_contribute] lets outside writers send a story (with one picture) into the
 * newsroom's review queue as a pending story. Editors work them on Sumcoders Newsroom › Contributor submissions.
 * Also: sponsor link and logo for sponsored stories (the "Sponsored" label itself is core).
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Contribute {

	const MAX_IMAGE = 5242880; // 5 MB

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'contribute' => 'Contributors' ) );
		add_filter( 'editorialos_admin_pages', static fn( $p ) => $p + array( 'editorialos-submissions' => array( 'Contributor submissions', 'editorialos_moderate', 'Pages_Submissions::render', 'contribute', 'newsroom', 'welcome-write-blog' ) ) );

		add_shortcode( 'editorialos_contribute', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_post_nopriv_editorialos_contribute', array( __CLASS__, 'handle_submit' ) );
		add_action( 'admin_post_editorialos_contribute', array( __CLASS__, 'handle_submit' ) );
		add_action( 'admin_post_editorialos_contrib_accept', array( __CLASS__, 'handle_accept' ) );
		add_action( 'admin_post_editorialos_contrib_reject', array( __CLASS__, 'handle_reject' ) );
		add_action( 'editorialos_story_box', array( __CLASS__, 'story_box' ), 5 );
		add_action( 'editorialos_story_save', array( __CLASS__, 'story_save' ), 10, 2 );
		add_action( 'editorialos_article_tools', array( __CLASS__, 'sponsor' ), 5 );
	}

	public static function schema( $s ) {
		return $s + array(
			'contrib_user'    => array( 'int', 0, 'contribute', 'Staff account that owns submitted stories (user ID; 0 = the first administrator)' ),
			'contrib_login'   => array( 'bool', false, 'contribute', 'Only signed-in readers can submit' ),
			'contrib_intro'   => array( 'textarea', 'Saw something newsworthy? Send it to our newsroom. An editor reads every submission; we will contact you before anything is published.', 'contribute', 'Text above the form' ),
			'contrib_consent' => array( 'textarea', 'I wrote this myself (or have the right to share it), it is true to the best of my knowledge, and I agree that the newsroom may edit and publish it with my name.', 'contribute', 'Consent statement the contributor must tick' ),
			'contrib_receipt' => array( 'bool', true, 'contribute', 'Email the contributor a receipt' ),
		);
	}

	private static function ip_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash( 'sha256', $ip . wp_salt( 'nonce' ) ), 0, 24 );
	}

	private static function stamp( $t ) {
		return $t . '.' . substr( hash_hmac( 'sha256', 'editorialos_contrib|' . $t, wp_salt( 'nonce' ) ), 0, 20 );
	}

	/** The account submitted stories belong to. */
	public static function owner() {
		$id = (int) Settings::get( 'contrib_user', 0 );
		if ( $id && get_userdata( $id ) ) {
			return $id;
		}
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID' ) );
		return $admins ? (int) $admins[0] : 1;
	}

	/* ------------------------------------------------------------------ form */

	public static function shortcode() {
		wp_enqueue_style( 'editorialos-contribute', EDITORIALOS_NEWSROOM_URL . 'assets/front/contribute.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		$status = isset( $_GET['editorialos_contrib'] ) ? sanitize_key( wp_unslash( $_GET['editorialos_contrib'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msgs   = array(
			'sent'    => array( 'ok', __( 'Thank you — your story has reached the newsroom. An editor will read it and contact you if we want to publish it.', 'sumcoders-newsroom' ) ),
			'missing' => array( 'bad', __( 'Please fill in your name, a valid email, a headline, the story and tick the consent box.', 'sumcoders-newsroom' ) ),
			'short'   => array( 'bad', __( 'The story is too short. Please write at least 50 words.', 'sumcoders-newsroom' ) ),
			'image'   => array( 'bad', __( 'The picture could not be used. Send a JPEG, PNG or WebP image under 5 MB.', 'sumcoders-newsroom' ) ),
			'slow'    => array( 'bad', __( 'You have sent several stories in the last hour. Please try again later.', 'sumcoders-newsroom' ) ),
			'expired' => array( 'bad', __( 'The form expired. Please send it again.', 'sumcoders-newsroom' ) ),
			'error'   => array( 'bad', __( 'Something went wrong. Please try again.', 'sumcoders-newsroom' ) ),
		);
		$out = '<div class="fn-contrib" id="fnc">';
		if ( isset( $msgs[ $status ] ) ) {
			$out .= '<p class="fn-contrib__msg fn-contrib__msg--' . esc_attr( $msgs[ $status ][0] ) . '" role="status">' . esc_html( $msgs[ $status ][1] ) . '</p>';
			if ( 'sent' === $status ) {
				return $out . '</div>';
			}
		}
		if ( Settings::get( 'contrib_login', false ) && ! is_user_logged_in() ) {
			return $out . '<p>' . esc_html__( 'Please sign in to send a story.', 'sumcoders-newsroom' ) . ' <a class="fn-btn fn-btn--accent" href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Sign in', 'sumcoders-newsroom' ) . '</a></p></div>';
		}
		$u     = wp_get_current_user();
		$intro = (string) Settings::get( 'contrib_intro', '' );
		if ( $intro ) {
			$out .= '<p class="fn-contrib__intro">' . esc_html( $intro ) . '</p>';
		}
		$out .= '<form class="fn-contrib__form" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$out .= '<input type="hidden" name="action" value="editorialos_contribute"><input type="hidden" name="editorialos_ts" value="' . esc_attr( self::stamp( time() ) ) . '"><input type="hidden" name="back" value="' . esc_url( (string) get_permalink() ) . '">';
		if ( is_user_logged_in() ) {
			$out .= wp_nonce_field( 'editorialos_contribute', '_fnc', true, false );
		}
		$out .= '<p class="fn-contrib__hp" aria-hidden="true"><label>' . esc_html__( 'Leave this empty', 'sumcoders-newsroom' ) . ' <input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>';
		$field = static function ( $name, $label, $type = 'text', $req = true, $val = '', $extra = '' ) {
			return '<p class="fn-contrib__field"><label for="fnc-' . esc_attr( $name ) . '">' . esc_html( $label ) . ( $req ? ' <span aria-hidden="true">*</span>' : '' ) . '</label><input type="' . esc_attr( $type ) . '" id="fnc-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $val ) . '"' . ( $req ? ' required' : '' ) . $extra . '></p>';
		};
		$out .= '<div class="fn-contrib__row">' . $field( 'c_name', __( 'Your name', 'sumcoders-newsroom' ), 'text', true, $u->ID ? $u->display_name : '', ' maxlength="100" autocomplete="name"' ) . $field( 'c_email', __( 'Email', 'sumcoders-newsroom' ), 'email', true, $u->ID ? $u->user_email : '', ' maxlength="190" autocomplete="email"' ) . $field( 'c_phone', __( 'Phone (optional)', 'sumcoders-newsroom' ), 'tel', false, '', ' maxlength="30" autocomplete="tel"' ) . '</div>';
		$out .= $field( 'c_title', __( 'Headline', 'sumcoders-newsroom' ), 'text', true, '', ' maxlength="200"' );
		$out .= '<p class="fn-contrib__field"><label for="fnc-c_body">' . esc_html__( 'Your story', 'sumcoders-newsroom' ) . ' <span aria-hidden="true">*</span></label><textarea id="fnc-c_body" name="c_body" rows="12" required minlength="200" maxlength="30000"></textarea><small>' . esc_html__( 'Who, what, where, when — and how you know. Leave a blank line between paragraphs.', 'sumcoders-newsroom' ) . '</small></p>';
		$out .= '<div class="fn-contrib__row"><p class="fn-contrib__field"><label for="fnc-c_cat">' . esc_html__( 'Section', 'sumcoders-newsroom' ) . '</label>' . wp_dropdown_categories( array( 'name' => 'c_cat', 'id' => 'fnc-c_cat', 'hide_empty' => false, 'show_option_none' => __( '— Choose —', 'sumcoders-newsroom' ), 'option_none_value' => '0', 'echo' => false, 'hierarchical' => true, 'orderby' => 'name' ) ) . '</p>';
		if ( taxonomy_exists( 'editorialos_location' ) ) {
			$out .= '<p class="fn-contrib__field"><label for="fnc-c_loc">' . esc_html__( 'Where did it happen?', 'sumcoders-newsroom' ) . '</label>' . wp_dropdown_categories( array( 'taxonomy' => 'editorialos_location', 'name' => 'c_loc', 'id' => 'fnc-c_loc', 'hide_empty' => false, 'show_option_none' => __( '— Optional —', 'sumcoders-newsroom' ), 'option_none_value' => '0', 'echo' => false, 'hierarchical' => true, 'orderby' => 'name' ) ) . '</p>';
		}
		$out .= '</div>';
		$out .= '<p class="fn-contrib__field"><label for="fnc-c_image">' . esc_html__( 'A picture (optional: JPEG, PNG or WebP, up to 5 MB)', 'sumcoders-newsroom' ) . '</label><input type="file" id="fnc-c_image" name="c_image" accept="image/jpeg,image/png,image/webp"></p>';
		$out .= '<p class="fn-contrib__consent"><label><input type="checkbox" name="c_consent" value="1" required> ' . esc_html( (string) Settings::get( 'contrib_consent', '' ) ) . '</label></p>';
		$out .= '<p><button class="fn-btn fn-btn--accent">' . esc_html__( 'Send to the newsroom', 'sumcoders-newsroom' ) . '</button></p></form></div>';
		return $out;
	}

	private static function back( $code, $back ) {
		$back = wp_validate_redirect( $back, home_url( '/' ) );
		wp_safe_redirect( add_query_arg( 'editorialos_contrib', $code, $back ) . '#fnc' );
		exit;
	}

	public static function handle_submit() {
		$back = isset( $_POST['back'] ) ? esc_url_raw( wp_unslash( $_POST['back'] ) ) : home_url( '/' ); // phpcs:ignore WordPress.Security.NonceVerification -- public form: honeypot, signed time stamp and rate limit below
		if ( Settings::get( 'contrib_login', false ) && ! is_user_logged_in() ) {
			self::back( 'error', $back );
		}
		if ( is_user_logged_in() && ! wp_verify_nonce( isset( $_POST['_fnc'] ) ? sanitize_key( wp_unslash( $_POST['_fnc'] ) ) : '', 'editorialos_contribute' ) ) {
			self::back( 'expired', $back );
		}
		$ts = isset( $_POST['editorialos_ts'] ) ? sanitize_text_field( wp_unslash( $_POST['editorialos_ts'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$t  = (int) strtok( $ts, '.' );
		if ( ! empty( $_POST['website'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- honeypot: pretend it worked
			self::back( 'sent', $back );
		}
		if ( ! $t || ! hash_equals( self::stamp( $t ), $ts ) || time() - $t > 2 * DAY_IN_SECONDS ) {
			self::back( 'expired', $back );
		}
		if ( time() - $t < 5 ) {
			self::back( 'sent', $back ); // filled in faster than a person can: a bot
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$name  = isset( $_POST['c_name'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['c_name'] ) ), 0, 100 ) : '';
		$email = isset( $_POST['c_email'] ) ? sanitize_email( wp_unslash( $_POST['c_email'] ) ) : '';
		$phone = isset( $_POST['c_phone'] ) ? mb_substr( preg_replace( '/[^0-9+ ()-]/', '', sanitize_text_field( wp_unslash( $_POST['c_phone'] ) ) ), 0, 30 ) : '';
		$title = isset( $_POST['c_title'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['c_title'] ) ), 0, 200 ) : '';
		$body  = isset( $_POST['c_body'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['c_body'] ) ), 0, 30000 ) : '';
		$cat   = isset( $_POST['c_cat'] ) ? absint( $_POST['c_cat'] ) : 0;
		$loc   = isset( $_POST['c_loc'] ) ? absint( $_POST['c_loc'] ) : 0;
		$ok    = ! empty( $_POST['c_consent'] );
		// phpcs:enable
		if ( '' === $name || ! is_email( $email ) || '' === $title || '' === trim( $body ) || ! $ok ) {
			self::back( 'missing', $back );
		}
		if ( str_word_count( $body ) < 50 ) {
			self::back( 'short', $back );
		}
		$rl = 'editorialos_rl_contrib_' . self::ip_hash();
		$n  = (int) get_transient( $rl );
		if ( $n >= 3 ) {
			self::back( 'slow', $back );
		}
		set_transient( $rl, $n + 1, HOUR_IN_SECONDS );

		$has_image = ! empty( $_FILES['c_image']['name'] ) && UPLOAD_ERR_NO_FILE !== (int) ( $_FILES['c_image']['error'] ?? UPLOAD_ERR_NO_FILE ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- cast to int
		if ( $has_image && ! self::image_ok() ) {
			self::back( 'image', $back );
		}

		$paras   = array_filter( array_map( 'trim', preg_split( "/\R{2,}/", $body ) ) );
		$content = implode( "\n\n", array_map( static fn( $p ) => '<p>' . nl2br( esc_html( $p ), false ) . '</p>', $paras ) );
		$id      = wp_insert_post(
			array(
				'post_type'     => 'post',
				'post_status'   => 'pending',
				'post_title'    => $title,
				'post_content'  => $content,
				'post_author'   => self::owner(),
				'post_category' => $cat && term_exists( $cat, 'category' ) ? array( $cat ) : array(),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			self::back( 'error', $back );
		}
		if ( $loc && taxonomy_exists( 'editorialos_location' ) && term_exists( $loc, 'editorialos_location' ) ) {
			wp_set_object_terms( $id, array( $loc ), 'editorialos_location' );
		}
		update_post_meta( $id, '_editorialos_contribution', 1 );
		update_post_meta( $id, '_editorialos_contributor_name', $name );
		update_post_meta( $id, '_editorialos_contributor_email', $email );
		if ( $phone ) {
			update_post_meta( $id, '_editorialos_contributor_phone', $phone );
		}
		if ( is_user_logged_in() ) {
			update_post_meta( $id, '_editorialos_contributor_user', get_current_user_id() );
		}
		if ( $has_image ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$aid = media_handle_upload( 'c_image', $id, array( 'post_title' => $title, 'post_excerpt' => sprintf( 'Photo: %s', $name ) ), array( 'test_form' => false, 'mimes' => array( 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ) ) ); // images only, whatever else the site allows
			if ( ! is_wp_error( $aid ) ) {
				set_post_thumbnail( $id, $aid );
				update_post_meta( $aid, '_editorialos_credit', $name );
			}
		}
		Workflow::log( $id, 'submitted', 'Contributor submission from ' . $name . ' <' . $email . '>' );
		Notify::send( Notify::users_with( 'editorialos_moderate' ), 'contribution', sprintf( 'New contributor submission from %s: %s', $name, $title ), admin_url( 'admin.php?page=editorialos-submissions' ), $id );
		if ( Settings::get( 'contrib_receipt', true ) ) {
			$site = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
			/* translators: 1: name, 2: headline, 3: publication */
			wp_mail( $email, sprintf( __( 'We received your story: %s', 'sumcoders-newsroom' ), $title ), sprintf( __( "Hello %1\$s,\n\nThank you for sending “%2\$s” to %3\$s. An editor will read it. If we would like to publish it, we will contact you first — we may edit it for length, clarity and accuracy.\n\nPlease do not reply with the same story again.\n\n— The %3\$s newsroom", 'sumcoders-newsroom' ), $name, $title, $site ) );
		}
		self::back( 'sent', $back );
	}

	/** Validate the uploaded picture before WordPress stores it. */
	private static function image_ok() {
		$f = $_FILES['c_image'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- validated below
		if ( ! is_array( $f ) || UPLOAD_ERR_OK !== (int) $f['error'] || (int) $f['size'] > self::MAX_IMAGE || (int) $f['size'] <= 0 || ! is_uploaded_file( (string) $f['tmp_name'] ) ) {
			return false;
		}
		$check = wp_check_filetype_and_ext( (string) $f['tmp_name'], sanitize_file_name( (string) $f['name'] ), array( 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ) );
		if ( empty( $check['type'] ) || ! in_array( $check['type'], array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			return false;
		}
		$size = @getimagesize( (string) $f['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return is_array( $size ) && $size[0] > 0 && $size[1] > 0 && $size[0] * $size[1] <= 60000000 && in_array( $size['mime'] ?? '', array( 'image/jpeg', 'image/png', 'image/webp' ), true );
	}

	/* ------------------------------------------------------------------ editor actions */

	private static function action_post( $nonce ) {
		$id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( $nonce . $id );
		if ( ! get_post_meta( $id, '_editorialos_contribution', true ) || ! current_user_can( 'editorialos_moderate' ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		return $id;
	}

	public static function handle_accept() {
		$id = self::action_post( 'editorialos_contrib_accept_' );
		update_post_meta( $id, '_editorialos_contrib_state', 'accepted' );
		if ( ! (int) get_post_meta( $id, '_editorialos_assignee', true ) ) {
			update_post_meta( $id, '_editorialos_assignee', (string) get_current_user_id() );
		}
		Workflow::log( $id, 'contribution_accepted', 'Taken on by ' . wp_get_current_user()->display_name );
		Audit::log( 'contribution_accepted', 'post:' . $id );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-compose&post=' . $id ) );
		exit;
	}

	public static function handle_reject() {
		$id     = self::action_post( 'editorialos_contrib_reject_' );
		// phpcs:disable WordPress.Security.NonceVerification -- nonce checked in action_post()
		$reason = isset( $_POST['reason'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ), 0, 1000 ) : '';
		$email  = (string) get_post_meta( $id, '_editorialos_contributor_email', true );
		update_post_meta( $id, '_editorialos_contrib_state', 'rejected' );
		Workflow::log( $id, 'contribution_rejected', $reason );
		if ( ! empty( $_POST['notify'] ) && is_email( $email ) ) {
			$site = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
			wp_mail( $email, sprintf( 'About your story: %s', get_the_title( $id ) ), sprintf( "Hello %s,\n\nThank you for sending “%s” to %s. After reading it, we have decided not to publish it.%s\n\nYou are welcome to send us other stories.\n\n— The %s newsroom", (string) get_post_meta( $id, '_editorialos_contributor_name', true ), get_the_title( $id ), $site, $reason ? "\n\n" . $reason : '', $site ) );
		}
		wp_trash_post( $id );
		Audit::log( 'contribution_rejected', 'post:' . $id, $reason );
		\EditorialOS\Newsroom\Admin\Admin::toast( 'success', 'Submission declined and moved to the bin' . ( ! empty( $_POST['notify'] ) ? '; the contributor was emailed.' : '.' ) );
		// phpcs:enable
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-submissions' ) );
		exit;
	}

	/* ------------------------------------------------------------------ story box + sponsor */

	public static function story_box( $post ) {
		if ( get_post_meta( $post->ID, '_editorialos_contribution', true ) ) {
			$name  = (string) get_post_meta( $post->ID, '_editorialos_contributor_name', true );
			$email = (string) get_post_meta( $post->ID, '_editorialos_contributor_email', true );
			$phone = (string) get_post_meta( $post->ID, '_editorialos_contributor_phone', true );
			echo '<div class="fn-contrib-box" style="border:1px solid #dcdcde;border-left:4px solid #2271b1;padding:8px 10px;margin:0 0 12px;background:#f6f7f7"><strong>Contributor submission</strong><br>' . esc_html( $name ) . '<br><a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>' . ( $phone ? '<br><a href="tel:' . esc_attr( $phone ) . '">' . esc_html( $phone ) . '</a>' : '' ) . '<br><span class="description">Check the facts and get the contributor’s agreement before publishing. Credit them in the byline or dateline.</span></div>';
		}
		$url  = (string) get_post_meta( $post->ID, '_editorialos_sponsor_url', true );
		$logo = (string) get_post_meta( $post->ID, '_editorialos_sponsor_logo', true );
		echo '<p><label for="editorialos_sponsor_url"><strong>Sponsor website</strong> <span class="description">(sponsored stories)</span></label><input type="url" id="editorialos_sponsor_url" name="fn[sponsor_url]" class="widefat" value="' . esc_attr( $url ) . '" placeholder="https://"></p>';
		echo '<p><label for="editorialos_sponsor_logo"><strong>Sponsor logo URL</strong></label><input type="url" id="editorialos_sponsor_logo" name="fn[sponsor_logo]" class="widefat" value="' . esc_attr( $logo ) . '" placeholder="Copy the file URL from the media library"></p>';
	}

	public static function story_save( $post_id, $in ) {
		foreach ( array( 'sponsor_url', 'sponsor_logo' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$v = esc_url_raw( trim( (string) $in[ $k ] ), array( 'http', 'https' ) );
				if ( $v ) {
					update_post_meta( $post_id, '_editorialos_' . $k, $v );
				} else {
					delete_post_meta( $post_id, '_editorialos_' . $k );
				}
			}
		}
	}

	/** Sponsor logo and link under the byline of sponsored stories. */
	public static function sponsor( $post_id ) {
		if ( ! Content::meta( $post_id, 'sponsored' ) ) {
			return;
		}
		$url  = (string) get_post_meta( $post_id, '_editorialos_sponsor_url', true );
		$logo = (string) get_post_meta( $post_id, '_editorialos_sponsor_logo', true );
		$name = (string) Content::meta( $post_id, 'sponsor_name' );
		if ( ! $url && ! $logo ) {
			return;
		}
		$inner = $logo ? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $name ) . '" loading="lazy" style="max-height:36px;width:auto;vertical-align:middle">' : esc_html( $name ? $name : wp_parse_url( $url, PHP_URL_HOST ) );
		echo '<p class="fn-sponsor-by" style="display:flex;align-items:center;gap:10px;margin:12px 0 0;font:600 12px/1.3 var(--fn-sans);color:var(--fn-muted);text-transform:uppercase;letter-spacing:.06em">' . esc_html__( 'In partnership with', 'sumcoders-newsroom' ) . ' ' . ( $url ? '<a href="' . esc_url( $url ) . '" rel="sponsored noopener" target="_blank">' . $inner . '</a>' : $inner ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $inner escaped above
	}
}
