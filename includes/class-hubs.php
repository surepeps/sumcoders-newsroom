<?php
/**
 * Video and podcast hubs, the podcast RSS feed and the e-paper archive.
 *
 * URLs: /video/  /podcasts/  /feed/podcast/  /epaper/  /epaper/<edition>/  /epaper/file/<id>/
 *
 * E-paper PDFs are not put in the media library: they are stored under uploads/ in a directory with a
 * random name and served by /epaper/file/<id>/, which checks access first (subscribers-only editions).
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Hubs {

	const RULES_VERSION = 1;
	const CPT           = 'editorialos_epaper';
	const DIR_OPTION    = 'editorialos_epaper_dir';

	const CATEGORIES = array(
		'News'           => 'News',
		'News|Daily News' => 'News › Daily News',
		'News|Politics'  => 'News › Politics',
		'News|Business News' => 'News › Business News',
		'News|Sports News' => 'News › Sports News',
		'News|Tech News' => 'News › Tech News',
		'Business'       => 'Business',
		'Society & Culture' => 'Society & Culture',
		'Sports'         => 'Sports',
	);

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'hubs' => 'Video & podcasts' ) );
		add_filter(
			'editorialos_admin_pages',
			static fn( $p ) => $p + array( 'editorialos-epaper' => array( 'E-paper', 'publish_posts', 'Pages_Epaper::render', 'hubs', 'content', 'media-document' ) )
		);

		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( 'editorialos_hub', 'editorialos_epaper_file', 'ep_month' ) ) );
		// An empty hub is still a page (it shows an empty state), so only later pages of a hub may 404.
		add_filter( 'pre_handle_404', static fn( $pre, $q ) => ( $q->get( 'editorialos_hub' ) && (int) $q->get( 'paged' ) < 2 ) ? true : $pre, 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'query' ) );
		add_filter( 'template_include', array( __CLASS__, 'template' ), 50 );
		add_action( 'template_redirect', array( __CLASS__, 'stream' ), 0 );
		add_filter( 'document_title_parts', array( __CLASS__, 'title' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_head', array( __CLASS__, 'feed_link' ) );
		add_action( 'save_post', static fn() => delete_transient( 'editorialos_podcast_feed' ) );

		add_action( 'admin_post_editorialos_epaper_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_editorialos_epaper_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'delete_file' ) );
		add_action( 'add_meta_boxes_' . self::CPT, array( __CLASS__, 'box' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'box_save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		Ecopy::init(); // generate e-copies from published stories
	}

	public static function schema( $s ) {
		return $s + array(
			'hub_video_title'   => array( 'text', 'Video', 'hubs', 'Video hub title (at /video/)' ),
			'hub_video_intro'   => array( 'textarea', 'Reports, explainers and interviews from our reporters.', 'hubs', 'Video hub introduction' ),
			'hub_podcast_title' => array( 'text', 'Podcasts & audio', 'hubs', 'Podcast hub title (at /podcasts/)' ),
			'hub_podcast_intro' => array( 'textarea', 'Listen to our audio dispatches and podcasts, or subscribe in your podcast app.', 'hubs', 'Podcast hub introduction' ),
			'podcast_title'     => array( 'text', '', 'hubs', 'Podcast feed title (blank: publication name)' ),
			'podcast_summary'   => array( 'textarea', '', 'hubs', 'Podcast description (blank: tagline)' ),
			'podcast_author'    => array( 'text', '', 'hubs', 'Podcast author (blank: publication name)' ),
			'podcast_email'     => array( 'text', '', 'hubs', 'Owner email for podcast directories (optional; published in the feed)' ),
			'podcast_image'     => array( 'url', '', 'hubs', 'Podcast cover art URL (square, 1400–3000 px; blank: site icon)' ),
			'podcast_category'  => array( 'select', 'News', 'hubs', 'Podcast category', self::CATEGORIES ),
		);
	}

	/* ------------------------------------------------------------------ Registration */

	public static function register() {
		register_post_type(
			self::CPT,
			array(
				'labels'              => array(
					'name'          => 'E-paper editions',
					'singular_name' => 'E-paper edition',
					'add_new_item'  => 'Add e-paper edition',
					'edit_item'     => 'Edit e-paper edition',
					'all_items'     => 'All editions',
					'not_found'     => 'No editions yet',
					'menu_name'     => 'E-paper',
				),
				'public'              => true,
				'show_ui'             => true,
				'show_in_menu'        => false, // managed from Sumcoders Newsroom › E-paper
				'exclude_from_search' => true,
				'show_in_rest'        => false,
				'has_archive'         => 'epaper',
				'rewrite'             => array( 'slug' => 'epaper', 'with_front' => false ),
				'supports'            => array( 'title', 'thumbnail' ),
			)
		);
		add_rewrite_rule( '^video/?$', 'index.php?editorialos_hub=video', 'top' );
		add_rewrite_rule( '^video/page/([0-9]+)/?$', 'index.php?editorialos_hub=video&paged=$matches[1]', 'top' );
		add_rewrite_rule( '^podcasts/?$', 'index.php?editorialos_hub=podcasts', 'top' );
		add_rewrite_rule( '^podcasts/page/([0-9]+)/?$', 'index.php?editorialos_hub=podcasts&paged=$matches[1]', 'top' );
		add_rewrite_rule( '^epaper/file/([0-9]+)/?$', 'index.php?editorialos_epaper_file=$matches[1]', 'top' );
		add_feed( 'podcast', array( __CLASS__, 'feed' ) );
		if ( (int) get_option( 'editorialos_hubs_rules', 0 ) < self::RULES_VERSION ) {
			update_option( 'editorialos_hubs_rules', self::RULES_VERSION, true );
			update_option( 'editorialos_flush_rules', 1, false );
		}
	}

	/** Meta query for stories with a video or with audio. */
	private static function media_meta( $hub ) {
		if ( 'podcasts' === $hub ) {
			return array(
				'relation' => 'OR',
				array( 'key' => '_editorialos_audio_url', 'value' => '', 'compare' => '!=' ),
				array( 'key' => '_audio_dispatch_url', 'value' => '', 'compare' => '!=' ),
			);
		}
		return array(
			'relation' => 'OR',
			array( 'key' => '_editorialos_video_url', 'value' => '', 'compare' => '!=' ),
			array( 'key' => '_editorialos_format', 'value' => 'video' ),
		);
	}

	public static function query( $q ) {
		if ( is_admin() || ! $q->is_main_query() ) {
			return;
		}
		$hub = (string) $q->get( 'editorialos_hub' );
		if ( in_array( $hub, array( 'video', 'podcasts' ), true ) ) {
			$q->set( 'post_type', Content::story_types() );
			$q->set( 'post_status', 'publish' );
			$q->set( 'posts_per_page', 13 );
			$q->set( 'meta_query', self::media_meta( $hub ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			$q->set( 'ignore_sticky_posts', true );
			$q->is_home    = false;
			$q->is_archive = true;
			return;
		}
		if ( $q->is_post_type_archive( self::CPT ) ) {
			$q->set( 'posts_per_page', 24 );
			$q->set( 'meta_key', '_editorialos_ep_date' ); // phpcs:ignore WordPress.DB.SlowDBQuery
			$q->set( 'orderby', 'meta_value' );
			$q->set( 'order', 'DESC' );
			$month = (string) $q->get( 'ep_month' );
			if ( preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
				$q->set( 'meta_query', array( array( 'key' => '_editorialos_ep_date', 'value' => $month . '-', 'compare' => 'LIKE' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			}
		}
	}

	public static function template( $template ) {
		$hub = (string) get_query_var( 'editorialos_hub' );
		if ( in_array( $hub, array( 'video', 'podcasts' ), true ) ) {
			return EDITORIALOS_NEWSROOM_DIR . 'templates/hub.php';
		}
		if ( is_post_type_archive( self::CPT ) ) {
			return EDITORIALOS_NEWSROOM_DIR . 'templates/epaper-archive.php';
		}
		if ( is_singular( self::CPT ) ) {
			return EDITORIALOS_NEWSROOM_DIR . 'templates/epaper-single.php';
		}
		return $template;
	}

	public static function title( $parts ) {
		$hub = (string) get_query_var( 'editorialos_hub' );
		if ( 'video' === $hub ) {
			$parts['title'] = (string) Settings::get( 'hub_video_title', 'Video' );
		} elseif ( 'podcasts' === $hub ) {
			$parts['title'] = (string) Settings::get( 'hub_podcast_title', 'Podcasts' );
		} elseif ( is_post_type_archive( self::CPT ) ) {
			$parts['title'] = __( 'E-paper', 'sumcoders-newsroom' );
		}
		return $parts;
	}

	public static function assets() {
		if ( get_query_var( 'editorialos_hub' ) || is_post_type_archive( self::CPT ) || is_singular( self::CPT ) ) {
			wp_enqueue_style( 'editorialos-hubs', EDITORIALOS_NEWSROOM_URL . 'assets/front/hubs.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		}
	}

	public static function admin_assets() {
		if ( isset( $_GET['page'] ) && 'editorialos-epaper' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_enqueue_media();
		}
	}

	public static function feed_link() {
		if ( 'podcasts' === get_query_var( 'editorialos_hub' ) || is_front_page() ) {
			printf( '<link rel="alternate" type="application/rss+xml" title="%s" href="%s">' . "\n", esc_attr( self::podcast_title() ), esc_url( self::feed_url() ) );
		}
	}

	public static function feed_url() {
		return get_feed_link( 'podcast' );
	}

	public static function hub_url( $hub ) {
		return home_url( 'podcasts' === $hub ? '/podcasts/' : '/video/' );
	}

	/** Audio URL of a story (Sumcoders Newsroom meta, or the earlier theme's). */
	public static function audio( $post_id ) {
		return (string) Content::meta( $post_id, 'audio_url' );
	}

	/* ------------------------------------------------------------------ Podcast feed */

	private static function podcast_title() {
		$t = (string) Settings::get( 'podcast_title', '' );
		if ( '' !== $t ) {
			return $t;
		}
		return ( Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' ) ) . ' — ' . __( 'Audio', 'sumcoders-newsroom' );
	}

	private static function mime( $url ) {
		$ext = strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		$map = array( 'mp3' => 'audio/mpeg', 'm4a' => 'audio/x-m4a', 'mp4' => 'audio/mp4', 'aac' => 'audio/aac', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'wav' => 'audio/wav' );
		return $map[ $ext ] ?? 'audio/mpeg';
	}

	/** File size of the audio: local uploads from disk, remote files by a HEAD request (cached on the story). */
	private static function bytes( $post_id, $url, &$heads ) {
		$cached = get_post_meta( $post_id, '_editorialos_audio_bytes', true );
		if ( is_array( $cached ) && ( $cached['url'] ?? '' ) === $url ) {
			return (int) $cached['bytes'];
		}
		$up    = wp_get_upload_dir();
		$bytes = 0;
		if ( str_starts_with( $url, $up['baseurl'] . '/' ) ) {
			$path = $up['basedir'] . '/' . ltrim( rawurldecode( substr( $url, strlen( $up['baseurl'] ) ) ), '/' );
			if ( ! str_contains( $path, '..' ) && is_file( $path ) ) {
				$bytes = (int) filesize( $path );
			}
		} elseif ( $heads < 5 ) { // at most five remote lookups per feed build; the rest are filled in on the next builds
			++$heads;
			$r = wp_safe_remote_head( $url, array( 'timeout' => 4, 'redirection' => 3 ) );
			if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) {
				$bytes = (int) wp_remote_retrieve_header( $r, 'content-length' );
			}
		} else {
			return 0;
		}
		update_post_meta( $post_id, '_editorialos_audio_bytes', array( 'url' => $url, 'bytes' => $bytes ) );
		return $bytes;
	}

	/** "12:34", "1:02:03" or "12 min" → itunes:duration. */
	private static function duration( $len ) {
		$len = trim( (string) $len );
		if ( preg_match( '/^\d{1,2}(:\d{2}){1,2}$/', $len ) ) {
			return $len;
		}
		if ( preg_match( '/(\d+)\s*min/i', $len, $m ) ) {
			return (int) $m[1] . ':00';
		}
		return '';
	}

	public static function feed() {
		$xml = get_transient( 'editorialos_podcast_feed' );
		if ( false === $xml ) {
			$xml = self::build_feed();
			set_transient( 'editorialos_podcast_feed', $xml, 15 * MINUTE_IN_SECONDS );
		}
		header( 'Content-Type: application/rss+xml; charset=UTF-8' );
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput -- XML built with $x() escaping below
	}

	private static function build_feed() {
		$x     = static fn( $s ) => htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		$posts = get_posts(
			array(
				'post_type'      => Content::story_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'no_found_rows'  => true,
				'meta_query'     => self::media_meta( 'podcasts' ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$site    = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
		$author  = (string) Settings::get( 'podcast_author', '' );
		$author  = '' !== $author ? $author : $site;
		$summary = (string) Settings::get( 'podcast_summary', '' );
		$summary = '' !== $summary ? $summary : (string) Settings::get( 'brand_tagline', get_bloginfo( 'description' ) );
		$image   = (string) Settings::get( 'podcast_image', '' );
		$image   = '' !== $image ? $image : (string) get_site_icon_url( 1400 );
		$cat     = explode( '|', (string) Settings::get( 'podcast_category', 'News' ) );
		$email   = sanitize_email( (string) Settings::get( 'podcast_email', '' ) );
		$lang    = (string) get_bloginfo( 'language' );

		$o  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$o .= '<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">' . "\n<channel>\n";
		$o .= '<title>' . $x( self::podcast_title() ) . "</title>\n<link>" . $x( self::hub_url( 'podcasts' ) ) . "</link>\n";
		$o .= '<atom:link href="' . $x( self::feed_url() ) . '" rel="self" type="application/rss+xml"/>' . "\n";
		$o .= '<description>' . $x( $summary ) . "</description>\n<language>" . $x( $lang ) . "</language>\n";
		$o .= '<copyright>' . $x( '© ' . gmdate( 'Y' ) . ' ' . $site ) . "</copyright>\n";
		$o .= '<itunes:author>' . $x( $author ) . "</itunes:author>\n<itunes:summary>" . $x( $summary ) . "</itunes:summary>\n<itunes:explicit>false</itunes:explicit>\n<itunes:type>episodic</itunes:type>\n";
		if ( $image ) {
			$o .= '<itunes:image href="' . $x( $image ) . '"/>' . "\n<image><url>" . $x( $image ) . '</url><title>' . $x( self::podcast_title() ) . '</title><link>' . $x( self::hub_url( 'podcasts' ) ) . "</link></image>\n";
		}
		$o .= '<itunes:category text="' . $x( $cat[0] ) . '">' . ( isset( $cat[1] ) ? '<itunes:category text="' . $x( $cat[1] ) . '"/>' : '' ) . "</itunes:category>\n";
		if ( $email ) {
			$o .= '<itunes:owner><itunes:name>' . $x( $author ) . '</itunes:name><itunes:email>' . $x( $email ) . "</itunes:email></itunes:owner>\n";
		}
		$heads = 0;
		$last  = 0;
		foreach ( $posts as $p ) {
			if ( Content::meta( $p->ID, 'premium' ) || Content::meta( $p->ID, 'noindex' ) ) {
				continue; // premium audio is not given away in a public feed
			}
			$url = self::audio( $p->ID );
			if ( ! $url || ! wp_http_validate_url( $url ) ) {
				continue;
			}
			$desc  = Content::meta( $p->ID, 'subtitle' );
			$desc  = $desc ? $desc : wp_trim_words( wp_strip_all_tags( strip_shortcodes( $p->post_content ) ), 60, '…' );
			$dur   = self::duration( Content::meta( $p->ID, 'audio_length' ) );
			$img   = get_the_post_thumbnail_url( $p, 'large' );
			$last  = max( $last, (int) get_post_time( 'U', true, $p ) );
			$o    .= "<item>\n<title>" . $x( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ) . "</title>\n<link>" . $x( get_permalink( $p ) ) . "</link>\n";
			$o    .= '<guid isPermaLink="false">' . $x( $p->guid ) . "</guid>\n<pubDate>" . $x( get_post_time( 'r', true, $p ) ) . "</pubDate>\n";
			$o    .= '<description>' . $x( $desc ) . "</description>\n<itunes:summary>" . $x( $desc ) . "</itunes:summary>\n";
			$o    .= '<enclosure url="' . $x( $url ) . '" length="' . (int) self::bytes( $p->ID, $url, $heads ) . '" type="' . $x( self::mime( $url ) ) . '"/>' . "\n";
			$o    .= '<itunes:author>' . $x( wp_strip_all_tags( get_the_author_meta( 'display_name', $p->post_author ) ) ) . "</itunes:author>\n<itunes:explicit>false</itunes:explicit>\n";
			if ( $dur ) {
				$o .= '<itunes:duration>' . $x( $dur ) . "</itunes:duration>\n";
			}
			if ( $img ) {
				$o .= '<itunes:image href="' . $x( $img ) . '"/>' . "\n";
			}
			$o .= "</item>\n";
		}
		$o .= '<lastBuildDate>' . $x( gmdate( 'r', $last ? $last : time() ) ) . "</lastBuildDate>\n";
		return $o . "</channel>\n</rss>\n";
	}

	/* ------------------------------------------------------------------ E-paper storage and access */

	/** Absolute path of the protected directory (created on first use). */
	private static function dir( $create = false ) {
		$up   = wp_get_upload_dir();
		$name = (string) get_option( self::DIR_OPTION, '' );
		if ( ! preg_match( '/^editorialos-epaper-[a-z0-9]{24}$/', $name ) ) {
			if ( ! $create ) {
				return '';
			}
			$name = 'editorialos-epaper-' . strtolower( wp_generate_password( 24, false, false ) );
			update_option( self::DIR_OPTION, $name, false );
		}
		$dir = $up['basedir'] . '/' . $name;
		if ( $create && ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			// Apache honours this; on nginx the random directory name is what keeps the files private.
			@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		return $dir;
	}

	public static function file_path( $post_id ) {
		$name = (string) get_post_meta( $post_id, '_editorialos_ep_file', true );
		$dir  = self::dir();
		if ( ! $dir || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}-[a-z0-9]{10}\.pdf$/', $name ) ) {
			return '';
		}
		return is_file( $dir . '/' . $name ) ? $dir . '/' . $name : '';
	}

	public static function file_url( $post_id, $download = false ) {
		$url = home_url( '/epaper/file/' . (int) $post_id . '/' );
		return $download ? add_query_arg( 'download', 1, $url ) : $url;
	}

	public static function is_premium( $post_id ) {
		return (bool) get_post_meta( $post_id, '_editorialos_ep_premium', true );
	}

	public static function can_read( $post_id ) {
		if ( ! self::is_premium( $post_id ) ) {
			return true;
		}
		if ( current_user_can( 'edit_post', $post_id ) ) {
			return true;
		}
		return class_exists( __NAMESPACE__ . '\\Paywall' ) && Paywall::has_access();
	}

	public static function subscribe_url() {
		if ( class_exists( __NAMESPACE__ . '\\Paywall' ) && Plugin::on( 'paywall' ) ) {
			return Paywall::subscribe_url();
		}
		return wp_login_url( (string) wp_get_referer() );
	}

	/** /epaper/file/<id>/ — stream the PDF after the access check. */
	public static function stream() {
		$id = (int) get_query_var( 'editorialos_epaper_file' );
		if ( ! $id ) {
			return;
		}
		$post = get_post( $id );
		$ok   = $post && self::CPT === $post->post_type && ( 'publish' === $post->post_status || current_user_can( 'edit_post', $id ) );
		$path = $ok ? self::file_path( $id ) : '';
		if ( ! $path ) {
			status_header( 404 );
			nocache_headers();
			exit( esc_html__( 'This edition is not available.', 'sumcoders-newsroom' ) );
		}
		if ( ! self::can_read( $id ) ) {
			wp_safe_redirect( add_query_arg( 'editorialos_need_sub', 1, get_permalink( $id ) ) );
			exit;
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		$name = sanitize_file_name( get_post_field( 'post_name', $id ) . '.pdf' );
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: ' . ( isset( $_GET['download'] ) ? 'attachment' : 'inline' ) . '; filename="' . $name . '"' ); // phpcs:ignore WordPress.Security.NonceVerification
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		if ( self::is_premium( $id ) ) {
			header( 'Cache-Control: private, no-store' );
		} else {
			header( 'Cache-Control: public, max-age=3600' );
		}
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function delete_file( $post_id ) {
		if ( self::CPT !== get_post_type( $post_id ) ) {
			return;
		}
		$path = self::file_path( $post_id );
		if ( $path ) {
			wp_delete_file( $path );
		}
		$cover = (int) get_post_meta( $post_id, '_editorialos_ep_cover', true ); // picture made by the e-copy generator
		if ( $cover && (int) get_post_field( 'post_parent', $cover ) === (int) $post_id ) {
			wp_delete_attachment( $cover, true );
		}
	}

	/* ------------------------------------------------------------------ Admin */

	public static function handle_upload() {
		check_admin_referer( 'editorialos_epaper_upload' );
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'publish_posts' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$back = admin_url( 'admin.php?page=editorialos-epaper' );
		$f    = $_FILES['pdf'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked field by field below
		$fail = static function ( $msg ) use ( $back ) {
			Admin\Admin::toast( 'error', $msg );
			wp_safe_redirect( $back );
			exit;
		};
		if ( ! is_array( $f ) || UPLOAD_ERR_OK !== (int) ( $f['error'] ?? -1 ) || ! is_uploaded_file( (string) $f['tmp_name'] ) ) {
			$fail( 'Choose a PDF file to upload' . ( isset( $f['error'] ) && in_array( (int) $f['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ? ' — that one is larger than the server allows (' . size_format( wp_max_upload_size() ) . ').' : '.' ) );
		}
		if ( (int) $f['size'] > wp_max_upload_size() ) {
			$fail( 'The file is larger than the server allows (' . size_format( wp_max_upload_size() ) . ').' );
		}
		$check = wp_check_filetype_and_ext( (string) $f['tmp_name'], sanitize_file_name( (string) $f['name'] ), array( 'pdf' => 'application/pdf' ) );
		$fh    = fopen( (string) $f['tmp_name'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$magic = $fh ? (string) fread( $fh, 5 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $fh ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( 'application/pdf' !== $check['type'] || '%PDF-' !== $magic ) {
			$fail( 'That is not a PDF file.' );
		}
		$date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
		$date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && strtotime( $date ) ? $date : wp_date( 'Y-m-d' );
		$dir  = self::dir( true );
		if ( ! $dir || ! wp_is_writable( $dir ) ) {
			$fail( 'The uploads folder is not writable.' );
		}
		$name = $date . '-' . strtolower( wp_generate_password( 10, false, false ) ) . '.pdf';
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$to_private = static function ( $u ) use ( $dir ) {
			$u['path']   = $dir;
			$u['subdir'] = '';
			$u['url']    = '';
			return $u;
		};
		add_filter( 'upload_dir', $to_private );
		$saved = wp_handle_upload(
			$f,
			array(
				'test_form'                => false,
				'mimes'                    => array( 'pdf' => 'application/pdf' ),
				'unique_filename_callback' => static function () use ( $name ) {
					return $name;
				},
			)
		);
		remove_filter( 'upload_dir', $to_private );
		if ( ! is_array( $saved ) || isset( $saved['error'] ) || empty( $saved['file'] ) ) {
			$fail( 'The file could not be saved.' );
		}
		$name = wp_basename( $saved['file'] );
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		/* translators: %s: edition date */
		$title = '' !== $title ? $title : sprintf( __( 'Edition of %s', 'sumcoders-newsroom' ), wp_date( 'l j F Y', strtotime( $date . ' 12:00' ) ) );
		$id    = wp_insert_post(
			array(
				'post_type'   => self::CPT,
				'post_status' => ! empty( $_POST['draft'] ) ? 'draft' : 'publish',
				'post_title'  => $title,
				'post_name'   => sanitize_title( $date ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $dir . '/' . $name );
			$fail( $id->get_error_message() );
		}
		update_post_meta( $id, '_editorialos_ep_file', $name );
		update_post_meta( $id, '_editorialos_ep_date', $date );
		update_post_meta( $id, '_editorialos_ep_size', (int) $f['size'] );
		if ( ! empty( $_POST['premium'] ) ) {
			update_post_meta( $id, '_editorialos_ep_premium', 1 );
		}
		$cover = isset( $_POST['cover'] ) ? absint( $_POST['cover'] ) : 0;
		if ( $cover && wp_attachment_is_image( $cover ) ) {
			set_post_thumbnail( $id, $cover );
		}
		Audit::log( 'epaper_uploaded', 'epaper ' . $id, $title );
		Admin\Admin::toast( 'success', 'Edition uploaded.' );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Save a generated e-copy PDF as an edition (Ecopy). With 'replace', an earlier GENERATED edition
	 * for the same date is updated in place (uploaded editions are never touched).
	 *
	 * @param array $a status, premium, cover (JPEG bytes), pages, stories, replace, auto
	 * @return int|\WP_Error edition ID
	 */
	public static function store_generated( $bytes, $date, $title, array $a ) {
		$dir = self::dir( true );
		if ( ! $dir || ! wp_is_writable( $dir ) ) {
			return new \WP_Error( 'dir', 'The uploads folder is not writable.' );
		}
		$name = $date . '-' . strtolower( wp_generate_password( 10, false, false ) ) . '.pdf';
		$tmp  = $dir . '/.' . $name . '.part';
		if ( false === file_put_contents( $tmp, $bytes ) || ! rename( $tmp, $dir . '/' . $name ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			wp_delete_file( $tmp );
			return new \WP_Error( 'save', 'The e-copy could not be saved.' );
		}
		@chmod( $dir . '/' . $name, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		$old = 0;
		if ( ! empty( $a['replace'] ) ) {
			$found = get_posts(
				array(
					'post_type'      => self::CPT,
					'post_status'    => array( 'publish', 'draft', 'future', 'private' ),
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
						array( 'key' => '_editorialos_ep_date', 'value' => $date ),
						array( 'key' => '_editorialos_ep_generated', 'value' => '1' ),
					),
				)
			);
			$old = $found ? (int) $found[0] : 0;
		}
		$post = array(
			'post_type'   => self::CPT,
			'post_status' => 'draft' === ( $a['status'] ?? '' ) ? 'draft' : 'publish',
			'post_title'  => $title,
		);
		if ( $old ) {
			$prev_file  = self::file_path( $old );
			$post['ID'] = $old;
			$id         = wp_update_post( $post, true );
		} else {
			$post['post_name'] = sanitize_title( $date );
			$id                = wp_insert_post( $post, true );
		}
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $dir . '/' . $name );
			return $id;
		}
		if ( ! empty( $prev_file ) ) {
			wp_delete_file( $prev_file );
		}
		update_post_meta( $id, '_editorialos_ep_file', $name );
		update_post_meta( $id, '_editorialos_ep_date', $date );
		update_post_meta( $id, '_editorialos_ep_size', strlen( $bytes ) );
		update_post_meta( $id, '_editorialos_ep_generated', 1 );
		update_post_meta( $id, '_editorialos_ep_pages', (int) ( $a['pages'] ?? 0 ) );
		update_post_meta( $id, '_editorialos_ep_stories', (int) ( $a['stories'] ?? 0 ) );
		if ( ! empty( $a['auto'] ) ) {
			update_post_meta( $id, '_editorialos_ep_auto', 1 );
		} else {
			delete_post_meta( $id, '_editorialos_ep_auto' );
		}
		if ( ! empty( $a['premium'] ) ) {
			update_post_meta( $id, '_editorialos_ep_premium', 1 );
		} else {
			delete_post_meta( $id, '_editorialos_ep_premium' );
		}
		if ( ! empty( $a['cover'] ) ) {
			$prev = (int) get_post_meta( $id, '_editorialos_ep_cover', true );
			$up   = wp_upload_bits( 'ecopy-cover-' . $date . '.jpg', null, $a['cover'] );
			if ( empty( $up['error'] ) ) {
				$att = wp_insert_attachment(
					array(
						'post_mime_type' => 'image/jpeg',
						'post_title'     => $title,
						'post_status'    => 'inherit',
					),
					$up['file'],
					$id
				);
				if ( $att && ! is_wp_error( $att ) ) {
					require_once ABSPATH . 'wp-admin/includes/image.php';
					wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $up['file'] ) );
					set_post_thumbnail( $id, $att );
					update_post_meta( $id, '_editorialos_ep_cover', $att );
					if ( $prev && $prev !== $att ) {
						wp_delete_attachment( $prev, true );
					}
				}
			}
		}
		return (int) $id;
	}

	public static function handle_delete() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'editorialos_epaper_delete_' . $id );
		if ( self::CPT !== get_post_type( $id ) || ! current_user_can( 'delete_post', $id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$title = get_the_title( $id );
		wp_delete_post( $id, true ); // before_delete_post removes the PDF
		Audit::log( 'epaper_deleted', 'epaper ' . $id, $title );
		Admin\Admin::toast( 'success', 'Edition deleted.' );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-epaper' ) );
		exit;
	}

	/** Edition details on the WordPress edit screen. */
	public static function box() {
		add_meta_box(
			'editorialos-epaper',
			'Edition',
			static function ( $post ) {
				wp_nonce_field( 'editorialos_epaper_box_' . $post->ID, 'editorialos_epaper_nonce' );
				$path = self::file_path( $post->ID );
				printf( '<p><label>Edition date<br><input type="date" name="editorialos_ep_date" value="%s"></label></p>', esc_attr( (string) get_post_meta( $post->ID, '_editorialos_ep_date', true ) ) );
				printf( '<p><label><input type="checkbox" name="editorialos_ep_premium" value="1" %s> Subscribers only</label></p>', checked( self::is_premium( $post->ID ), true, false ) );
				echo $path ? '<p>PDF: ' . esc_html( size_format( (int) filesize( $path ) ) ) . ' · <a href="' . esc_url( self::file_url( $post->ID ) ) . '" target="_blank" rel="noopener">Open</a></p>' : '<p><strong>No PDF.</strong> Upload editions from Sumcoders Newsroom › E-paper.</p>';
				echo '<p class="description">Set the cover with “Featured image”.</p>';
			},
			self::CPT,
			'side'
		);
	}

	public static function box_save( $post_id, $post ) {
		if ( ! isset( $_POST['editorialos_epaper_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['editorialos_epaper_nonce'] ) ), 'editorialos_epaper_box_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$date = isset( $_POST['editorialos_ep_date'] ) ? sanitize_text_field( wp_unslash( $_POST['editorialos_ep_date'] ) ) : '';
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			update_post_meta( $post_id, '_editorialos_ep_date', $date );
		}
		if ( ! empty( $_POST['editorialos_ep_premium'] ) ) {
			update_post_meta( $post_id, '_editorialos_ep_premium', 1 );
		} else {
			delete_post_meta( $post_id, '_editorialos_ep_premium' );
		}
	}

	/** Recent editions, newest edition date first. */
	public static function editions( $count = 30, $status = array( 'publish', 'draft', 'future' ) ) {
		return get_posts(
			array(
				'post_type'      => self::CPT,
				'post_status'    => $status,
				'posts_per_page' => $count,
				'meta_key'       => '_editorialos_ep_date', // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => 'meta_value',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
	}

	/** Months that have editions, newest first: ['2026-12' => 'December 2026']. */
	public static function months() {
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT LEFT(pm.meta_value, 7) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_editorialos_ep_date' AND p.post_type = %s AND p.post_status = 'publish' ORDER BY 1 DESC LIMIT 120", self::CPT ) );
		$out  = array();
		foreach ( $rows as $m ) {
			if ( preg_match( '/^\d{4}-\d{2}$/', (string) $m ) ) {
				$out[ $m ] = wp_date( 'F Y', strtotime( $m . '-15 12:00' ) );
			}
		}
		return $out;
	}
}
