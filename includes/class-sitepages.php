<?php
/**
 * Standard pages (About, Contact, Privacy, Terms, Newsletter, Opinion, Corrections, Advertise, Editorial
 * standards, Careers), the [editorialos_contact] form with an Inbox, and the [editorialos_stories] and
 * [editorialos_newsletter] shortcodes those pages use.
 *
 * Pages are only ever created when missing (tracked in the editorialos_site_pages option) and never
 * overwritten: the starter text is the publication's to edit.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Sitepages {

	const OPTION   = 'editorialos_site_pages';
	const MSG_TYPE = 'editorialos_message';
	const LIMIT    = 5; // contact messages per IP per hour

	const SUBJECTS = array(
		'general'     => 'General enquiry',
		'tip'         => 'News tip',
		'corrections' => 'Correction request',
		'advertising' => 'Advertising',
	);

	/** slug => [title, ticked by default] */
	const PAGES = array(
		'about'              => array( 'About us', true ),
		'contact'            => array( 'Contact us', true ),
		'privacy-policy'     => array( 'Privacy policy', true ),
		'terms'              => array( 'Terms and conditions', true ),
		'newsletter'         => array( 'Newsletters', true ),
		'opinion'            => array( 'Opinion', true ),
		'corrections'        => array( 'Corrections', true ),
		'advertise'          => array( 'Advertise with us', true ),
		'editorial-standards' => array( 'Editorial standards', true ),
		'careers'            => array( 'Careers', false ),
	);

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'sitepages' => 'Pages & contact' ) );
		add_filter( 'editorialos_admin_pages', array( __CLASS__, 'admin_page' ) );

		add_action( 'init', array( __CLASS__, 'register' ) );
		add_shortcode( 'editorialos_contact', array( __CLASS__, 'contact_form' ) );
		add_shortcode( 'editorialos_stories', array( __CLASS__, 'stories' ) );
		add_action(
			'init',
			static function () {
				if ( ! shortcode_exists( 'editorialos_newsletter' ) ) {
					add_shortcode( 'editorialos_newsletter', array( __CLASS__, 'newsletter' ) );
				}
			},
			20
		);
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );

		add_action( 'admin_post_nopriv_editorialos_contact', array( __CLASS__, 'handle_contact' ) );
		add_action( 'admin_post_editorialos_contact', array( __CLASS__, 'handle_contact' ) );
		add_action( 'admin_post_editorialos_site_pages', array( __CLASS__, 'handle_pages' ) );
		add_action( 'admin_post_editorialos_message', array( __CLASS__, 'handle_message' ) );

		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'eraser' ) );
	}

	public static function schema( $s ) {
		return $s + array(
			'contact_to_general'     => array( 'text', '', 'sitepages', 'Send general enquiries to (email; blank: the site admin email)' ),
			'contact_to_tip'         => array( 'text', '', 'sitepages', 'Send news tips to (email; editors are also notified in Sumcoders Newsroom)' ),
			'contact_to_corrections' => array( 'text', '', 'sitepages', 'Send correction requests to (email)' ),
			'contact_to_advertising' => array( 'text', '', 'sitepages', 'Send advertising enquiries to (email)' ),
			'contact_note'           => array( 'textarea', 'We read every message. For news tips we protect our sources: tell us if you need to stay anonymous.', 'sitepages', 'Note shown under the contact form' ),
		);
	}

	public static function admin_page( $p ) {
		return $p + array( 'editorialos-messages' => array( 'Inbox', 'edit_others_posts', 'Pages_Messages::render', '', 'insights', 'email' ) );
	}

	public static function register() {
		register_post_type(
			self::MSG_TYPE,
			array(
				'labels'              => array( 'name' => 'Messages', 'singular_name' => 'Message' ),
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
				'rewrite'             => false,
				'supports'            => array( 'title', 'editor' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);
	}

	public static function assets() {
		$post = is_singular() ? get_post() : null;
		if ( $post && ( has_shortcode( $post->post_content, 'editorialos_contact' ) || has_shortcode( $post->post_content, 'editorialos_stories' ) ) ) {
			wp_enqueue_style( 'editorialos-sitepages', EDITORIALOS_NEWSROOM_URL . 'assets/front/sitepages.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		}
	}

	private static function site() {
		return Settings::get( 'brand_name' ) ? (string) Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
	}

	/* ------------------------------------------------------------------ Contact form */

	private static function sign( $data ) {
		return hash_hmac( 'sha256', (string) $data, wp_salt( 'nonce' ) . 'editorialos_contact' );
	}

	private static function ip_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return 'editorialos_contact_' . substr( hash_hmac( 'sha256', $ip, wp_salt() ), 0, 24 );
	}

	public static function contact_form( $atts = array() ) {
		$atts    = shortcode_atts( array( 'subject' => '' ), $atts, 'editorialos_contact' );
		$state   = isset( $_GET['editorialos_contact'] ) ? sanitize_key( wp_unslash( $_GET['editorialos_contact'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$want    = isset( $_GET['subject'] ) ? sanitize_key( wp_unslash( $_GET['subject'] ) ) : sanitize_key( $atts['subject'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$t       = time();
		$msgs    = array(
			'ok'      => array( '', __( 'Thank you — your message has reached the newsroom. If you asked for a reply, we will write back by email.', 'sumcoders-newsroom' ) ),
			'limit'   => array( ' fn-contact__msg--error', __( 'You have sent several messages in the last hour. Please try again later.', 'sumcoders-newsroom' ) ),
			'invalid' => array( ' fn-contact__msg--error', __( 'Please fill in your name, a valid email address and a message of at least a few words.', 'sumcoders-newsroom' ) ),
			'expired' => array( ' fn-contact__msg--error', __( 'The form timed out. Please send your message again.', 'sumcoders-newsroom' ) ),
		);
		ob_start();
		echo '<div id="fn-contact">';
		if ( isset( $msgs[ $state ] ) ) {
			echo '<p class="fn-contact__msg' . esc_attr( $msgs[ $state ][0] ) . '" role="status">' . esc_html( $msgs[ $state ][1] ) . '</p>';
		}
		if ( 'ok' !== $state ) {
			$uid = wp_unique_id( 'fn-ct-' );
			echo '<form class="fn-contact" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="editorialos_contact"><input type="hidden" name="editorialos_t" value="' . esc_attr( $t . '.' . self::sign( $t ) ) . '">';
			echo '<div class="fn-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
			echo '<div class="fn-contact__row"><label for="' . esc_attr( $uid ) . '-n">' . esc_html__( 'Your name', 'sumcoders-newsroom' ) . '<input id="' . esc_attr( $uid ) . '-n" type="text" name="name" required maxlength="100" autocomplete="name"></label>';
			echo '<label for="' . esc_attr( $uid ) . '-e">' . esc_html__( 'Email address', 'sumcoders-newsroom' ) . '<input id="' . esc_attr( $uid ) . '-e" type="email" name="email" required maxlength="190" autocomplete="email"></label></div>';
			echo '<label for="' . esc_attr( $uid ) . '-s">' . esc_html__( 'What is it about?', 'sumcoders-newsroom' ) . '<select id="' . esc_attr( $uid ) . '-s" name="subject">';
			$labels = array(
				'general'     => __( 'General enquiry', 'sumcoders-newsroom' ),
				'tip'         => __( 'News tip', 'sumcoders-newsroom' ),
				'corrections' => __( 'Correction request', 'sumcoders-newsroom' ),
				'advertising' => __( 'Advertising', 'sumcoders-newsroom' ),
			);
			foreach ( $labels as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( $want, $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label>';
			echo '<label for="' . esc_attr( $uid ) . '-m">' . esc_html__( 'Message', 'sumcoders-newsroom' ) . '<textarea id="' . esc_attr( $uid ) . '-m" name="message" required minlength="10" maxlength="5000"></textarea></label>';
			$note = (string) Settings::get( 'contact_note', '' );
			if ( $note ) {
				echo '<p class="fn-contact__note">' . esc_html( $note ) . '</p>';
			}
			echo '<button class="fn-btn fn-btn--accent" type="submit">' . esc_html__( 'Send message', 'sumcoders-newsroom' ) . '</button></form>';
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	private static function back( $state ) {
		$ref  = wp_get_referer();
		$back = $ref ? remove_query_arg( 'editorialos_contact', $ref ) : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'editorialos_contact', $state, $back ) . '#fn-contact' );
		exit;
	}

	public static function handle_contact() {
		// phpcs:disable WordPress.Security.NonceVerification -- public form: honeypot, signed time trap and rate limit instead (pages may be cached)
		if ( ! empty( $_POST['website'] ) ) {
			self::back( 'ok' ); // bots learn nothing
		}
		$trap = isset( $_POST['editorialos_t'] ) ? sanitize_text_field( wp_unslash( $_POST['editorialos_t'] ) ) : '';
		$bits = explode( '.', $trap, 2 );
		$age  = time() - (int) $bits[0];
		if ( 2 !== count( $bits ) || ! hash_equals( self::sign( $bits[0] ), $bits[1] ) || $age > DAY_IN_SECONDS ) {
			self::back( 'expired' );
		}
		if ( $age < 3 ) {
			self::back( 'ok' ); // filled in faster than a person can: drop quietly
		}
		$key   = self::ip_key();
		$count = (int) get_transient( $key );
		if ( $count >= self::LIMIT ) {
			self::back( 'limit' );
		}
		$name    = mb_substr( trim( preg_replace( '/[\r\n]+/', ' ', sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ) ), 0, 100 );
		$email   = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$subject = sanitize_key( wp_unslash( $_POST['subject'] ?? 'general' ) );
		$message = trim( sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) ) );
		// phpcs:enable
		$subject = isset( self::SUBJECTS[ $subject ] ) ? $subject : 'general';
		if ( mb_strlen( $name ) < 2 || ! is_email( $email ) || mb_strlen( $message ) < 10 ) {
			self::back( 'invalid' );
		}
		$message = mb_substr( $message, 0, 5000 );
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::MSG_TYPE,
					'post_status'  => 'private',
					'post_title'   => mb_substr( self::SUBJECTS[ $subject ] . ' from ' . $name, 0, 200 ),
					'post_content' => $message,
					'post_author'  => 0,
				)
			)
		);
		if ( $id && ! is_wp_error( $id ) ) {
			update_post_meta( $id, '_editorialos_msg_name', $name );
			update_post_meta( $id, '_editorialos_msg_email', $email );
			update_post_meta( $id, '_editorialos_msg_subject', $subject );
			$ref = wp_get_referer();
			if ( $ref ) {
				update_post_meta( $id, '_editorialos_msg_page', esc_url_raw( $ref ) );
			}
		}

		$to = (string) Settings::get( 'contact_to_' . $subject, '' );
		$to = is_email( $to ) ? $to : (string) get_option( 'admin_email' );
		$site = self::site();
		wp_mail(
			$to,
			'[' . $site . '] ' . self::SUBJECTS[ $subject ] . ': ' . $name,
			sprintf( "%s <%s> wrote through the contact form:\n\n%s\n\n—\nSee every message in Sumcoders Newsroom › Inbox:\n%s", $name, $email, $message, admin_url( 'admin.php?page=editorialos-messages' ) ),
			array( 'Reply-To: ' . str_replace( array( '"', '<', '>', ',', ';' ), '', $name ) . ' <' . $email . '>' ) // wp_mail splits this header on commas
		);
		if ( 'tip' === $subject && $id && ! is_wp_error( $id ) ) {
			Notify::send( Notify::users_with( 'editorialos_assign' ), 'news_tip', 'News tip from ' . $name . ': ' . mb_substr( $message, 0, 100 ), admin_url( 'admin.php?page=editorialos-messages&subject=tip' ), (int) $id );
		}
		self::back( 'ok' );
	}

	/** Inbox actions: read, unread, delete. */
	public static function handle_message() {
		check_admin_referer( 'editorialos_message' );
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$p  = $id ? get_post( $id ) : null;
		if ( $p && self::MSG_TYPE === $p->post_type ) {
			if ( 'read' === $op ) {
				update_post_meta( $id, '_editorialos_msg_read', (string) get_current_user_id() );
			} elseif ( 'unread' === $op ) {
				delete_post_meta( $id, '_editorialos_msg_read' );
			} elseif ( 'delete' === $op ) {
				wp_delete_post( $id, true );
				Audit::log( 'message_deleted', 'message:' . $id );
				Admin\Admin::toast( 'success', 'Message deleted.' );
			}
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-messages' ) );
		exit;
	}

	public static function unread_count() {
		$q = new \WP_Query(
			array(
				'post_type'      => self::MSG_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( array( 'key' => '_editorialos_msg_read', 'compare' => 'NOT EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return (int) $q->found_posts;
	}

	/* ------------------------------------------------------------------ Personal data (Tools › Export / Erase) */

	public static function exporter( $list ) {
		$list['editorialos-messages'] = array(
			'exporter_friendly_name' => 'Sumcoders Newsroom contact messages',
			'callback'               => static function ( $email ) {
				$data = array();
				foreach ( self::by_email( $email ) as $p ) {
					$data[] = array(
						'group_id'    => 'editorialos-messages',
						'group_label' => 'Contact messages',
						'item_id'     => 'fn-message-' . $p->ID,
						'data'        => array(
							array( 'name' => 'Date', 'value' => $p->post_date ),
							array( 'name' => 'Name', 'value' => (string) get_post_meta( $p->ID, '_editorialos_msg_name', true ) ),
							array( 'name' => 'Subject', 'value' => self::SUBJECTS[ get_post_meta( $p->ID, '_editorialos_msg_subject', true ) ] ?? '' ),
							array( 'name' => 'Message', 'value' => $p->post_content ),
						),
					);
				}
				return array( 'data' => $data, 'done' => true );
			},
		);
		return $list;
	}

	public static function eraser( $list ) {
		$list['editorialos-messages'] = array(
			'eraser_friendly_name' => 'Sumcoders Newsroom contact messages',
			'callback'             => static function ( $email ) {
				$n = 0;
				foreach ( self::by_email( $email ) as $p ) {
					wp_delete_post( $p->ID, true );
					++$n;
				}
				return array( 'items_removed' => $n, 'items_retained' => false, 'messages' => array(), 'done' => true );
			},
		);
		return $list;
	}

	private static function by_email( $email ) {
		return get_posts(
			array(
				'post_type'      => self::MSG_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 200,
				'meta_query'     => array( array( 'key' => '_editorialos_msg_email', 'value' => sanitize_email( $email ) ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	/* ------------------------------------------------------------------ Shortcodes for the pages */

	/** [editorialos_stories format="opinion" category="business" tag="" count="12"] */
	public static function stories( $atts = array() ) {
		$a    = shortcode_atts( array( 'format' => '', 'category' => '', 'tag' => '', 'count' => 12 ), $atts, 'editorialos_stories' );
		$args = array(
			'post_type'           => Content::story_types(),
			'post_status'         => 'publish',
			'posts_per_page'      => max( 1, min( 48, (int) $a['count'] ) ),
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		);
		$format = sanitize_key( $a['format'] );
		if ( $format && isset( Content::FORMATS[ $format ] ) ) {
			$args['meta_query'] = array( array( 'key' => '_editorialos_format', 'value' => $format ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		if ( $a['category'] ) {
			$args['category_name'] = sanitize_title( $a['category'] );
		}
		if ( $a['tag'] ) {
			$args['tag'] = sanitize_title( $a['tag'] );
		}
		$posts = get_posts( $args );
		if ( ! $posts ) {
			return '<p class="fn-muted">' . esc_html__( 'No stories here yet.', 'sumcoders-newsroom' ) . '</p>';
		}
		ob_start();
		echo '<div class="fn-storylist">';
		foreach ( $posts as $p ) {
			if ( function_exists( 'editorialos_card' ) ) {
				editorialos_card( $p, array( 'variant' => 'opinion' === $format ? 'opinion' : 'card', 'excerpt' => true, 'byline' => true ) );
			} else {
				echo '<article><h3><a href="' . esc_url( get_permalink( $p ) ) . '">' . esc_html( get_the_title( $p ) ) . '</a></h3></article>';
			}
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	/** [editorialos_newsletter] — the theme's sign-up block, or a plain form posting to the newsletter handler. */
	public static function newsletter() {
		if ( ! Plugin::on( 'newsletter' ) ) {
			return '';
		}
		ob_start();
		if ( function_exists( 'editorialos_newsletter' ) ) {
			editorialos_newsletter( 'band' );
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="fn-newsletter"><input type="hidden" name="action" value="editorialos_subscribe"><input type="hidden" name="source" value="page">';
			echo '<div class="fn-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
			foreach ( Settings::lists() as $k => $name ) {
				echo '<label><input type="checkbox" name="lists[]" value="' . esc_attr( $k ) . '" checked> ' . esc_html( $name ) . '</label> ';
			}
			echo '<p><label>' . esc_html__( 'Email address', 'sumcoders-newsroom' ) . ' <input type="email" name="email" required></label> <button class="fn-btn fn-btn--accent">' . esc_html__( 'Subscribe', 'sumcoders-newsroom' ) . '</button></p></form>';
		}
		return (string) ob_get_clean();
	}

	/* ------------------------------------------------------------------ Standard pages */

	private static function p( $text ) {
		return "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->\n\n";
	}

	private static function h( $text ) {
		return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . $text . "</h2>\n<!-- /wp:heading -->\n\n";
	}

	private static function sc( $code ) {
		return "<!-- wp:shortcode -->\n" . $code . "\n<!-- /wp:shortcode -->\n\n";
	}

	private static function note() {
		return self::p( '<em>' . esc_html__( 'Starter text from Sumcoders Newsroom — edit this page to describe your own publication.', 'sumcoders-newsroom' ) . '</em>' );
	}

	/** Starter content of a page. */
	public static function content( $slug ) {
		$site    = esc_html( self::site() );
		$contact = self::page_url( 'contact' );
		switch ( $slug ) {
			case 'about':
				return self::note() . self::p( "$site is an independent publication covering business, markets and the city. Our reporters, editors and contributors work to one rule: get it right, then get it first." ) . self::h( 'What we cover' ) . self::p( 'Breaking news, commercial intelligence, policy, markets and the stories that shape daily life in the places we report from.' ) . self::h( 'Who we are' ) . self::p( 'Meet the people behind the reporting on our journalists’ pages, and read how we work in our editorial standards.' ) . self::h( 'Get in touch' ) . self::p( 'Story ideas, tips and feedback are welcome' . ( $contact ? ' — <a href="' . esc_url( $contact ) . '">contact the newsroom</a>.' : '.' ) );
			case 'contact':
				return self::p( "Write to the $site newsroom. Choose “News tip” for story ideas, “Correction request” if we got something wrong, and “Advertising” for commercial enquiries." ) . self::sc( '[editorialos_contact]' );
			case 'terms':
				return self::p( '<strong>' . esc_html__( 'Template — review these terms with a lawyer before relying on them.', 'sumcoders-newsroom' ) . '</strong>' ) . self::h( 'Using this site' ) . self::p( "By using $site you agree to these terms. If you do not agree, please do not use the site." ) . self::h( 'Our content' ) . self::p( "Articles, photographs, graphics and data published by $site are protected by copyright. You may share links and short quotations with credit; republishing whole articles needs our written permission." ) . self::h( 'Comments and contributions' ) . self::p( 'You are responsible for what you post. We may edit, refuse or remove comments and submissions that are unlawful, abusive, misleading or off-topic.' ) . self::h( 'Subscriptions' ) . self::p( 'Paid subscriptions renew or expire as described when you buy them. Access is personal and may not be shared.' ) . self::h( 'Accuracy and liability' ) . self::p( 'We work hard to be accurate and correct mistakes promptly, but information is provided as is. Market data and prices are for information only and are not investment advice.' ) . self::h( 'Changes' ) . self::p( 'We may update these terms. The version on this page applies from the date it is published.' );
			case 'newsletter':
				return self::p( "Get $site in your inbox. Choose the newsletters you want; you can change them or unsubscribe at any time from the link in every email." ) . self::sc( '[editorialos_newsletter]' );
			case 'opinion':
				return self::p( "Commentary, analysis and argument. Opinion pieces reflect their authors’ views, not necessarily those of $site." ) . self::sc( '[editorialos_stories format="opinion" count="12"]' );
			case 'corrections':
				return self::p( 'We correct errors openly. Every correction we make to a story is listed here with the date it was made' . ( $contact ? ' — to report an error, <a href="' . esc_url( add_query_arg( 'subject', 'corrections', $contact ) ) . '">tell us here</a>.' : '.' ) ) . self::sc( '[editorialos_corrections]' );
			case 'advertise':
				return self::note() . self::p( "Reach decision-makers, professionals and engaged city readers with $site. We offer display advertising across the homepage, sections and stories, newsletter sponsorships and clearly labelled sponsored content." ) . self::h( 'How sponsored content works' ) . self::p( 'Sponsored stories are always labelled and are produced separately from our newsroom. Advertisers never influence our journalism.' ) . self::p( $contact ? '<a href="' . esc_url( add_query_arg( 'subject', 'advertising', $contact ) ) . '">Ask for our media kit and rates</a>.' : 'Contact us for our media kit and rates.' );
			case 'editorial-standards':
				return self::note() . self::h( 'Accuracy' ) . self::p( 'We verify facts before publishing, attribute information clearly and use more than one source wherever possible. Stories marked as fact-checked were checked by a second editor.' ) . self::h( 'Independence' ) . self::p( 'Our journalism is not for sale. Advertisers and sponsors have no say over what we report; sponsored content is labelled and kept apart from the newsroom.' ) . self::h( 'Fairness' ) . self::p( 'People and organisations we report on are given a fair chance to respond to significant allegations before publication.' ) . self::h( 'Sources' ) . self::p( 'We protect confidential sources. Anonymity is granted only when there is no other way to report information in the public interest.' ) . self::h( 'Corrections' ) . self::p( 'When we get something wrong we say so, correct it promptly and note the change on the story.' ) . self::h( 'Conflicts of interest' ) . self::p( 'Staff declare interests that could affect their work and do not cover subjects where they have a personal stake.' );
			case 'careers':
				return self::note() . self::p( "$site is always looking for curious, careful reporters, editors, photographers and producers. Tell us about yourself and the stories you want to tell" . ( $contact ? ' through our <a href="' . esc_url( $contact ) . '">contact form</a>.' : '.' ) );
		}
		return '';
	}

	/** Current page of a slug (published or draft), or 0. */
	public static function page_id( $slug ) {
		$map = (array) get_option( self::OPTION, array() );
		$id  = (int) ( $map[ $slug ] ?? 0 );
		if ( 'privacy-policy' === $slug && ! $id ) {
			$id = (int) get_option( 'wp_page_for_privacy_policy' );
		}
		$p = $id ? get_post( $id ) : null;
		return $p && 'page' === $p->post_type && 'trash' !== $p->post_status ? (int) $id : 0;
	}

	public static function page_url( $slug ) {
		$id = self::page_id( $slug );
		return $id && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : '';
	}

	/** Can this page be made right now? (Corrections needs the fact-checks & corrections module.) */
	public static function available( $slug ) {
		if ( 'corrections' === $slug ) {
			return shortcode_exists( 'editorialos_corrections' );
		}
		if ( 'newsletter' === $slug ) {
			return Plugin::on( 'newsletter' );
		}
		return true;
	}

	/**
	 * Create the missing pages among $slugs. Order matters (Contact first, so others can link to it).
	 *
	 * @return array [created titles, skipped titles]
	 */
	public static function create( array $slugs ) {
		$map  = (array) get_option( self::OPTION, array() );
		$done = array();
		$skip = array();
		$order = array_values( array_intersect( array_merge( array( 'contact' ), array_keys( self::PAGES ) ), $slugs ) );
		foreach ( array_unique( $order ) as $slug ) {
			$title = self::PAGES[ $slug ][0];
			if ( ! self::available( $slug ) ) {
				$skip[] = $title;
				continue;
			}
			$have = self::page_id( $slug );
			if ( $have ) {
				$map[ $slug ] = $have;
				if ( 'privacy-policy' === $slug && 'draft' === get_post_status( $have ) && '' !== trim( (string) get_post_field( 'post_content', $have ) ) ) {
					wp_update_post( array( 'ID' => $have, 'post_status' => 'publish' ) ); // WordPress's own draft privacy page
					$done[] = $title . ' (published WordPress’s draft)';
				}
				continue;
			}
			$content = self::content( $slug );
			if ( 'privacy-policy' === $slug ) {
				if ( ! class_exists( 'WP_Privacy_Policy_Content' ) && is_readable( ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php' ) ) {
					require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
				}
				$content = class_exists( 'WP_Privacy_Policy_Content' ) ? \WP_Privacy_Policy_Content::get_default_content() : self::p( 'Describe here what personal data you collect, why, and how readers can see or delete it.' );
			}
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_title'   => $title,
						'post_name'    => $slug,
						'post_content' => $content,
						'post_author'  => get_current_user_id(),
					)
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				$skip[] = $title;
				continue;
			}
			$map[ $slug ] = (int) $id;
			if ( 'privacy-policy' === $slug ) {
				update_option( 'wp_page_for_privacy_policy', (int) $id );
			}
			update_option( self::OPTION, $map, false );
			$done[] = $title;
		}
		update_option( self::OPTION, $map, false );
		return array( $done, $skip );
	}

	/** Add the standard pages to the menu in the theme's 'footer' location (creating "Footer links" if none). @return int items added */
	public static function add_to_footer_menu( array $slugs ) {
		$locs    = (array) get_nav_menu_locations();
		$menu_id = (int) ( $locs['footer'] ?? 0 );
		if ( ! $menu_id || ! wp_get_nav_menu_object( $menu_id ) ) {
			$existing = wp_get_nav_menu_object( 'Footer links' );
			$menu_id  = $existing ? (int) $existing->term_id : wp_create_nav_menu( 'Footer links' );
			if ( is_wp_error( $menu_id ) || ! $menu_id ) {
				return 0;
			}
			$locs['footer'] = (int) $menu_id;
			set_theme_mod( 'nav_menu_locations', $locs );
		}
		$have = array();
		foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $item ) {
			if ( 'page' === $item->object ) {
				$have[] = (int) $item->object_id;
			}
		}
		$added = 0;
		foreach ( array_keys( self::PAGES ) as $slug ) {
			$pid = in_array( $slug, $slugs, true ) ? self::page_id( $slug ) : 0;
			if ( ! $pid || 'publish' !== get_post_status( $pid ) || in_array( $pid, $have, true ) ) {
				continue;
			}
			$r = wp_update_nav_menu_item(
				$menu_id,
				0,
				array(
					'menu-item-object-id' => $pid,
					'menu-item-object'    => 'page',
					'menu-item-type'      => 'post_type',
					'menu-item-status'    => 'publish',
					'menu-item-title'     => get_the_title( $pid ),
				)
			);
			if ( ! is_wp_error( $r ) ) {
				++$added;
			}
		}
		return $added;
	}

	public static function handle_pages() {
		check_admin_referer( 'editorialos_site_pages' );
		if ( ! current_user_can( 'publish_pages' ) || ! current_user_can( 'editorialos_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		$slugs = isset( $_POST['pages'] ) ? array_values( array_intersect( array_map( 'sanitize_key', (array) wp_unslash( $_POST['pages'] ) ), array_keys( self::PAGES ) ) ) : array();
		if ( ! $slugs ) {
			Admin\Admin::toast( 'error', 'Tick the pages to create.' );
		} else {
			list( $done, $skip ) = self::create( $slugs );
			$msg = $done ? 'Created: ' . implode( ', ', $done ) . '.' : 'Those pages already exist.';
			if ( $skip ) {
				$msg .= ' Not created: ' . implode( ', ', $skip ) . ' (switch on its module first, or try again).';
			}
			if ( ! empty( $_POST['menu'] ) && current_user_can( 'edit_theme_options' ) ) {
				$n    = self::add_to_footer_menu( $slugs );
				$msg .= $n ? ' Added ' . $n . ' to the footer links.' : ' The footer links already had them.';
			}
			Audit::log( 'site_pages_created', '', implode( ', ', $done ) );
			Admin\Admin::toast( $done || ! $skip ? 'success' : 'error', $msg );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-setup#fna-pages' ) );
		exit;
	}
}
