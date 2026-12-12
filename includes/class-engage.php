<?php
/**
 * Reader engagement: polls, quizzes and emoji reactions.
 *
 * Polls and quizzes are a private post type (editorialos_poll) whose questions live in JSON meta. Votes go to
 * editorialos_votes (one row per voter per question; the voter is a salted hash of IP + browser, never stored
 * in clear). Reactions are daily counters in editorialos_reactions. Everything readers see is drawn by
 * assets/front/engage.js from the REST API, so it works on cached pages.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Engage {

	const CPT       = 'editorialos_poll';
	const DB        = 1;
	const REACTIONS = array(
		'useful'  => array( '👍', 'Informative' ),
		'wow'     => array( '😮', 'Surprising' ),
		'sad'     => array( '😢', 'Sad' ),
		'angry'   => array( '😡', 'Angry' ),
		'funny'   => array( '😂', 'Funny' ),
	);

	/** @var bool assets enqueued */
	private static $assets = false;

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'engage' => 'Polls & reactions' ) );
		add_filter( 'editorialos_tables', static fn( $t ) => $t + array( 'votes' => $GLOBALS['wpdb']->prefix . 'editorialos_votes', 'reactions' => $GLOBALS['wpdb']->prefix . 'editorialos_reactions' ) );
		add_filter( 'editorialos_admin_pages', array( __CLASS__, 'pages' ) );
		self::maybe_tables();

		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_shortcode( 'editorialos_poll', array( __CLASS__, 'shortcode' ) );
		add_action( 'editorialos_article_after_body', array( __CLASS__, 'article' ), 20 );
		add_action( 'editorialos_story_box', array( __CLASS__, 'story_box' ) );
		add_action( 'editorialos_story_save', array( __CLASS__, 'story_save' ), 10, 2 );
		add_action( 'admin_post_editorialos_poll_toggle', array( __CLASS__, 'handle_toggle' ) );
		add_action( 'admin_post_editorialos_poll_delete', array( __CLASS__, 'handle_delete' ) );
		add_filter( 'editorialos_save_poll', array( __CLASS__, 'handle_save' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'forget' ) );
	}

	public static function schema( $s ) {
		return $s + array(
			'engage_reactions'       => array( 'list', array_keys( self::REACTIONS ), 'engage', 'Reactions under stories (none ticked hides them)', array_map( static fn( $r ) => $r[0] . ' ' . $r[1], self::REACTIONS ) ),
			'engage_reactions_title' => array( 'text', 'How did this story make you feel?', 'engage', 'Reactions heading' ),
			'engage_poll_results'    => array( 'select', 'after', 'engage', 'Show poll results', array( 'after' => 'After the reader votes', 'always' => 'Always, before voting too', 'closed' => 'Only when the poll has closed' ) ),
		);
	}

	public static function pages( $p ) {
		return $p + array( 'editorialos-polls' => array( 'Polls & Quizzes', 'edit_posts', 'Pages_Polls::render', 'engage', 'newsroom', 'chart-pie' ) );
	}

	public static function table( $k ) {
		global $wpdb;
		return $wpdb->prefix . ( 'votes' === $k ? 'editorialos_votes' : 'editorialos_reactions' );
	}

	private static function maybe_tables() {
		if ( (int) get_option( 'editorialos_db_engage', 0 ) >= self::DB ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table( 'votes' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  poll_id bigint(20) unsigned NOT NULL,
  question smallint(5) unsigned NOT NULL DEFAULT 0,
  choice smallint(5) unsigned NOT NULL DEFAULT 0,
  voter char(64) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY one_vote (poll_id,question,voter),
  KEY tally (poll_id,question,choice)
) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'reactions' ) . " (
  post_id bigint(20) unsigned NOT NULL,
  reaction varchar(20) NOT NULL,
  day date NOT NULL,
  count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (post_id,reaction,day),
  KEY day (day)
) $c;"
		);
		update_option( 'editorialos_db_engage', self::DB, true );
	}

	public static function register() {
		register_post_type(
			self::CPT,
			array(
				'label'           => 'Polls & quizzes',
				'public'          => false,
				'show_ui'         => false,
				'show_in_rest'    => false,
				'supports'        => array( 'title', 'author' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);
	}

	/* ------------------------------------------------------------------ data */

	/** A salted, one-way id for the reader: IP + browser. */
	public static function voter() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 200 ) : '';
		return hash( 'sha256', $ip . '|' . $ua . '|' . wp_salt( 'nonce' ) );
	}

	/** Simple per-reader rate limit: true when the reader is still under $max hits per hour for $what. */
	public static function allow( $what, $max ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'editorialos_rl_' . $what . '_' . substr( hash( 'sha256', $ip . wp_salt( 'nonce' ) ), 0, 20 );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return false;
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		return true;
	}

	/** Poll definition. @return array|null */
	public static function get( $id ) {
		$p = get_post( (int) $id );
		if ( ! $p || self::CPT !== $p->post_type || 'trash' === $p->post_status ) {
			return null;
		}
		$q = json_decode( (string) get_post_meta( $p->ID, '_editorialos_poll_q', true ), true );
		return array(
			'id'        => $p->ID,
			'title'     => $p->post_title,
			'status'    => $p->post_status,
			'type'      => 'quiz' === get_post_meta( $p->ID, '_editorialos_poll_type', true ) ? 'quiz' : 'poll',
			'intro'     => (string) get_post_meta( $p->ID, '_editorialos_poll_intro', true ),
			'questions' => is_array( $q ) ? $q : array(),
			'opens'     => (string) get_post_meta( $p->ID, '_editorialos_poll_opens', true ),
			'closes'    => (string) get_post_meta( $p->ID, '_editorialos_poll_closes', true ),
			'closed'    => (bool) get_post_meta( $p->ID, '_editorialos_poll_closed', true ),
		);
	}

	/** open | scheduled | closed */
	public static function state( array $poll ) {
		$now = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp -- compared with local times typed by editors
		if ( $poll['closed'] || 'publish' !== $poll['status'] || ( $poll['closes'] && strtotime( $poll['closes'] ) <= $now ) ) {
			return 'closed';
		}
		if ( $poll['opens'] && strtotime( $poll['opens'] ) > $now ) {
			return 'scheduled';
		}
		return 'open';
	}

	/** Counts: [question => [choice => n]] */
	public static function tally( $poll_id ) {
		global $wpdb;
		$t    = self::table( 'votes' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT question, choice, COUNT(*) n FROM $t WHERE poll_id = %d GROUP BY question, choice", $poll_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->question ][ (int) $r->choice ] = (int) $r->n;
		}
		return $out;
	}

	public static function voters( $poll_id ) {
		global $wpdb;
		$t = self::table( 'votes' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT voter) FROM $t WHERE poll_id = %d", $poll_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Quiz: average number of correct answers per participant. */
	public static function average( array $poll ) {
		$people = self::voters( $poll['id'] );
		if ( ! $people ) {
			return null;
		}
		$tally   = self::tally( $poll['id'] );
		$correct = 0;
		foreach ( $poll['questions'] as $i => $q ) {
			if ( isset( $q['correct'] ) && null !== $q['correct'] ) {
				$correct += $tally[ $i ][ (int) $q['correct'] ] ?? 0;
			}
		}
		return round( $correct / $people, 1 );
	}

	/** What a reader may see. */
	private static function public_data( array $poll, $voted ) {
		$state = self::state( $poll );
		$mode  = (string) Settings::get( 'engage_poll_results', 'after' );
		$show  = 'quiz' !== $poll['type'] && ( 'always' === $mode || ( 'after' === $mode && $voted ) || 'closed' === $state );
		$qs    = array();
		$tally = $show ? self::tally( $poll['id'] ) : array();
		foreach ( $poll['questions'] as $i => $q ) {
			$row = array(
				'q'       => (string) ( $q['q'] ?? '' ),
				'options' => array_values( array_map( 'strval', (array) ( $q['options'] ?? array() ) ) ),
			);
			if ( $show ) {
				$row['counts'] = array();
				foreach ( $row['options'] as $k => $unused ) {
					$row['counts'][] = $tally[ $i ][ $k ] ?? 0;
				}
			}
			$qs[] = $row;
		}
		return array(
			'id'        => $poll['id'],
			'title'     => $poll['title'],
			'intro'     => $poll['intro'],
			'type'      => $poll['type'],
			'state'     => $state,
			'results'   => $show,
			'questions' => $qs,
		);
	}

	/* ------------------------------------------------------------------ REST */

	public static function routes() {
		register_rest_route(
			'editorialos/v1',
			'/poll/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function ( $req ) {
					$poll = self::get( (int) $req['id'] );
					if ( ! $poll || 'publish' !== $poll['status'] ) {
						return new \WP_Error( 'editorialos_poll', 'Poll not found.', array( 'status' => 404 ) );
					}
					return self::public_data( $poll, (bool) $req->get_param( 'voted' ) );
				},
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/poll/(?P<id>\d+)/vote',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'vote' ),
			)
		);
		register_rest_route(
			'editorialos/v1',
			'/react/(?P<post>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => '__return_true',
					'callback'            => static fn( $req ) => array( 'counts' => self::reactions( (int) $req['post'] ) ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => '__return_true',
					'callback'            => array( __CLASS__, 'react' ),
				),
			)
		);
	}

	public static function vote( $req ) {
		global $wpdb;
		$poll = self::get( (int) $req['id'] );
		if ( ! $poll || 'publish' !== $poll['status'] ) {
			return new \WP_Error( 'editorialos_poll', 'Poll not found.', array( 'status' => 404 ) );
		}
		if ( 'open' !== self::state( $poll ) ) {
			return new \WP_Error( 'editorialos_poll', __( 'This poll is not open for votes.', 'sumcoders-newsroom' ), array( 'status' => 403 ) );
		}
		$q   = (int) $req->get_param( 'question' );
		$opt = (int) $req->get_param( 'option' );
		if ( ! isset( $poll['questions'][ $q ]['options'][ $opt ] ) ) {
			return new \WP_Error( 'editorialos_poll', 'Unknown answer.', array( 'status' => 400 ) );
		}
		if ( ! self::allow( 'vote', 120 ) ) {
			return new \WP_Error( 'editorialos_rate', __( 'Too many votes from your connection. Please try again later.', 'sumcoders-newsroom' ), array( 'status' => 429 ) );
		}
		$ok = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table( 'votes' ) . ' (poll_id, question, choice, voter, created_at) VALUES (%d, %d, %d, %s, %s)', $poll['id'], $q, $opt, self::voter(), current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out = array( 'counted' => (bool) $ok );
		if ( 'quiz' === $poll['type'] ) {
			$qq             = $poll['questions'][ $q ];
			$out['correct'] = isset( $qq['correct'] ) && null !== $qq['correct'] ? (int) $qq['correct'] : null;
			$out['explain'] = (string) ( $qq['explain'] ?? '' );
		} else {
			$data = self::public_data( $poll, true );
			if ( $data['results'] ) {
				$out['counts'] = $data['questions'][ $q ]['counts'];
			}
		}
		return $out;
	}

	/** Total reactions per key for a story (enabled reactions only). */
	public static function reactions( $post_id ) {
		global $wpdb;
		$t    = self::table( 'reactions' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT reaction, SUM(count) n FROM $t WHERE post_id = %d GROUP BY reaction", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = array();
		foreach ( self::enabled_reactions() as $k => $unused ) {
			$out[ $k ] = 0;
		}
		foreach ( $rows as $r ) {
			if ( isset( $out[ $r->reaction ] ) ) {
				$out[ $r->reaction ] = (int) $r->n;
			}
		}
		return $out;
	}

	public static function enabled_reactions() {
		$on = (array) Settings::get( 'engage_reactions', array_keys( self::REACTIONS ) );
		return array_intersect_key( self::REACTIONS, array_flip( $on ) );
	}

	public static function react( $req ) {
		global $wpdb;
		$post = get_post( (int) $req['post'] );
		$key  = sanitize_key( (string) $req->get_param( 'reaction' ) );
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, Content::story_types(), true ) || ! isset( self::enabled_reactions()[ $key ] ) ) {
			return new \WP_Error( 'editorialos_react', 'Not allowed.', array( 'status' => 400 ) );
		}
		// One reaction per story per reader per day; the browser also remembers it.
		$once = 'editorialos_rx_' . substr( hash( 'sha256', self::voter() . '|' . $post->ID ), 0, 24 );
		if ( get_transient( $once ) || ! self::allow( 'react', 60 ) ) {
			return array( 'counted' => false, 'counts' => self::reactions( $post->ID ) );
		}
		set_transient( $once, 1, DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . self::table( 'reactions' ) . ' (post_id, reaction, day, count) VALUES (%d, %s, %s, 1) ON DUPLICATE KEY UPDATE count = count + 1', $post->ID, $key, current_time( 'Y-m-d' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array( 'counted' => true, 'counts' => self::reactions( $post->ID ) );
	}

	/** Most reacted stories in the last N days: [post_id => total]. */
	public static function top_reacted( $days = 7, $limit = 8 ) {
		global $wpdb;
		$t    = self::table( 'reactions' );
		$from = gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $days - 1 ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$out  = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, SUM(count) n FROM $t WHERE day >= %s GROUP BY post_id ORDER BY n DESC LIMIT %d", $from, $limit ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ (int) $r->post_id ] = (int) $r->n;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ front end */

	public static function assets() {
		if ( self::$assets ) {
			return;
		}
		self::$assets = true;
		wp_enqueue_style( 'editorialos-engage', EDITORIALOS_NEWSROOM_URL . 'assets/front/engage.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		wp_enqueue_script( 'editorialos-engage', EDITORIALOS_NEWSROOM_URL . 'assets/front/engage.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
		wp_localize_script(
			'editorialos-engage',
			'EditorialOSEngage',
			array(
				'rest' => esc_url_raw( rest_url( 'editorialos/v1/' ) ),
				'i18n' => array(
					'vote'     => __( 'Vote', 'sumcoders-newsroom' ),
					'votes'    => __( 'votes', 'sumcoders-newsroom' ),
					'thanks'   => __( 'Thanks — your vote has been counted.', 'sumcoders-newsroom' ),
					'already'  => __( 'You have already voted.', 'sumcoders-newsroom' ),
					'closed'   => __( 'This poll has closed.', 'sumcoders-newsroom' ),
					'soon'     => __( 'This poll opens soon.', 'sumcoders-newsroom' ),
					'hidden'   => __( 'Results will be shown when the poll closes.', 'sumcoders-newsroom' ),
					'right'    => __( 'Correct!', 'sumcoders-newsroom' ),
					'wrong'    => __( 'Not quite.', 'sumcoders-newsroom' ),
					'next'     => __( 'Next question', 'sumcoders-newsroom' ),
					'finish'   => __( 'See my score', 'sumcoders-newsroom' ),
					/* translators: 1: score, 2: number of questions */
					'score'    => __( 'You scored %1$s out of %2$s.', 'sumcoders-newsroom' ),
					'share'    => __( 'Share your score', 'sumcoders-newsroom' ),
					/* translators: 1: score, 2: total, 3: quiz title */
					'shareTxt' => __( 'I scored %1$s/%2$s on “%3$s”. Can you beat me?', 'sumcoders-newsroom' ),
					'again'    => __( 'Try again', 'sumcoders-newsroom' ),
					'error'    => __( 'Something went wrong. Please try again.', 'sumcoders-newsroom' ),
					'question' => __( 'Question', 'sumcoders-newsroom' ),
				),
			)
		);
	}

	/** Placeholder the script fills in (cache-safe). */
	public static function widget( $id ) {
		$poll = self::get( $id );
		if ( ! $poll || 'publish' !== $poll['status'] || ! $poll['questions'] ) {
			return '';
		}
		self::assets();
		return '<section class="fn-engage-poll fn-engage-poll--' . esc_attr( $poll['type'] ) . '" data-fn-poll="' . (int) $poll['id'] . '" aria-label="' . esc_attr( $poll['title'] ) . '"><p class="fn-engage-poll__kicker">' . esc_html( 'quiz' === $poll['type'] ? __( 'Quiz', 'sumcoders-newsroom' ) : __( 'Poll', 'sumcoders-newsroom' ) ) . '</p><h2 class="fn-engage-poll__title">' . esc_html( $poll['title'] ) . '</h2><div class="fn-engage-poll__body" data-fn-poll-body aria-live="polite"><p class="fn-engage-muted">' . esc_html__( 'Loading…', 'sumcoders-newsroom' ) . '</p></div><noscript><p class="fn-engage-muted">' . esc_html__( 'Turn on JavaScript to take part.', 'sumcoders-newsroom' ) . '</p></noscript></section>';
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'editorialos_poll' );
		return self::widget( (int) $atts['id'] );
	}

	/** Under the story: the attached poll, then reactions. */
	public static function article( $post_id ) {
		$poll = (int) get_post_meta( $post_id, '_editorialos_poll', true );
		if ( $poll ) {
			echo self::widget( $poll ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in widget()
		}
		$list = self::enabled_reactions();
		if ( ! $list || 'publish' !== get_post_status( $post_id ) || ! in_array( get_post_type( $post_id ), Content::story_types(), true ) ) {
			return;
		}
		self::assets();
		echo '<section class="fn-engage-react" data-fn-react="' . (int) $post_id . '"><h2 class="fn-engage-react__title">' . esc_html( (string) Settings::get( 'engage_reactions_title', '' ) ) . '</h2><div class="fn-engage-react__list">';
		foreach ( $list as $k => $r ) {
			printf( '<button type="button" class="fn-engage-react__btn" data-reaction="%1$s" aria-pressed="false" aria-label="%3$s"><span class="fn-engage-react__emoji" aria-hidden="true">%2$s</span><span class="fn-engage-react__label">%3$s</span><span class="fn-engage-react__n" data-n>0</span></button>', esc_attr( $k ), esc_html( $r[0] ), esc_html( $r[1] ) );
		}
		echo '</div></section>';
	}

	/* ------------------------------------------------------------------ story box */

	public static function story_box( $post ) {
		$polls = get_posts( array( 'post_type' => self::CPT, 'post_status' => 'publish', 'numberposts' => 100, 'orderby' => 'date', 'order' => 'DESC' ) );
		$cur   = (int) get_post_meta( $post->ID, '_editorialos_poll', true );
		echo '<p><label for="editorialos_poll"><strong>Poll or quiz under the story</strong></label><select id="editorialos_poll" name="fn[poll]" class="widefat"><option value="0">— None —</option>';
		foreach ( $polls as $p ) {
			printf( '<option value="%d" %s>%s</option>', (int) $p->ID, selected( $cur, $p->ID, false ), esc_html( $p->post_title ) );
		}
		echo '</select> <a href="' . esc_url( admin_url( 'admin.php?page=editorialos-polls&edit=new' ) ) . '" target="_blank" rel="noopener">New poll…</a></p>';
	}

	public static function story_save( $post_id, $in ) {
		if ( ! array_key_exists( 'poll', $in ) ) {
			return;
		}
		$id = absint( $in['poll'] );
		if ( $id && self::CPT === get_post_type( $id ) ) {
			update_post_meta( $post_id, '_editorialos_poll', $id );
		} else {
			delete_post_meta( $post_id, '_editorialos_poll' );
		}
	}

	/* ------------------------------------------------------------------ admin actions */

	/** Save from the poll editor (Admin::form_open('poll')). */
	public static function handle_save() {
		\EditorialOS\Newsroom\Admin\Admin::need( 'edit_posts' );
		$id    = isset( $_POST['poll_id'] ) ? absint( $_POST['poll_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked by Admin::save
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$type  = isset( $_POST['type'] ) && 'quiz' === $_POST['type'] ? 'quiz' : 'poll'; // phpcs:ignore WordPress.Security.NonceVerification
		$raw   = isset( $_POST['q'] ) && is_array( $_POST['q'] ) ? wp_unslash( $_POST['q'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- each field sanitised below
		if ( $id && ( self::CPT !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) ) {
			\EditorialOS\Newsroom\Admin\Admin::toast( 'error', 'You cannot edit that poll.' );
			return admin_url( 'admin.php?page=editorialos-polls' );
		}
		$qs = array();
		foreach ( array_slice( $raw, 0, 30 ) as $q ) {
			$text = mb_substr( sanitize_text_field( (string) ( $q['q'] ?? '' ) ), 0, 300 );
			$opts = array();
			$map  = array();
			foreach ( array_slice( (array) ( $q['options'] ?? array() ), 0, 10, true ) as $k => $o ) {
				$o = mb_substr( sanitize_text_field( (string) $o ), 0, 160 );
				if ( '' !== $o ) {
					$map[ (string) $k ] = count( $opts );
					$opts[]             = $o;
				}
			}
			if ( '' === $text || count( $opts ) < 2 ) {
				continue;
			}
			$row = array( 'q' => $text, 'options' => $opts );
			if ( 'quiz' === $type ) {
				$c              = (string) ( $q['correct'] ?? '' );
				$row['correct'] = isset( $map[ $c ] ) ? $map[ $c ] : 0;
				$row['explain'] = mb_substr( sanitize_textarea_field( (string) ( $q['explain'] ?? '' ) ), 0, 500 );
			}
			$qs[] = $row;
		}
		$back = admin_url( 'admin.php?page=editorialos-polls&edit=' . ( $id ? $id : 'new' ) );
		if ( '' === $title || ! $qs ) {
			\EditorialOS\Newsroom\Admin\Admin::toast( 'error', 'Give the poll a title and at least one question with two answers.' );
			return $back;
		}
		if ( $id && self::voters( $id ) && wp_json_encode( array_map( static fn( $q ) => $q['options'], $qs ) ) !== wp_json_encode( array_map( static fn( $q ) => (array) ( $q['options'] ?? array() ), self::get( $id )['questions'] ) ) ) {
			\EditorialOS\Newsroom\Admin\Admin::toast( 'error', 'People have already voted, so the questions and answers cannot change (it would mix up the results). Close this poll and create a new one instead.' );
			return $back;
		}
		$arr = array( 'post_type' => self::CPT, 'post_title' => $title, 'post_status' => 'publish' );
		if ( $id ) {
			$arr['ID'] = $id;
			$r         = wp_update_post( $arr, true );
		} else {
			$r = wp_insert_post( $arr, true );
		}
		if ( is_wp_error( $r ) ) {
			\EditorialOS\Newsroom\Admin\Admin::toast( 'error', $r->get_error_message() );
			return $back;
		}
		$id = (int) $r;
		update_post_meta( $id, '_editorialos_poll_type', $type );
		update_post_meta( $id, '_editorialos_poll_q', wp_slash( wp_json_encode( $qs, JSON_UNESCAPED_UNICODE ) ) );
		update_post_meta( $id, '_editorialos_poll_intro', isset( $_POST['intro'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['intro'] ) ), 0, 500 ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		foreach ( array( 'opens', 'closes' ) as $k ) {
			$v = isset( $_POST[ $k ] ) ? Workflow::clean_dt( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			update_post_meta( $id, '_editorialos_poll_' . $k, $v );
		}
		Audit::log( 'poll_saved', 'poll:' . $id, $title );
		\EditorialOS\Newsroom\Admin\Admin::toast( 'success', 'Saved. Embed it with [editorialos_poll id=' . $id . '] or attach it to a story in the story box.' );
		return admin_url( 'admin.php?page=editorialos-polls&edit=' . $id );
	}

	private static function action_poll( $nonce ) {
		$id = isset( $_POST['poll_id'] ) ? absint( $_POST['poll_id'] ) : 0;
		check_admin_referer( $nonce . $id );
		if ( self::CPT !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You do not have permission to change this.', 'sumcoders-newsroom' ), 403 );
		}
		return $id;
	}

	public static function handle_toggle() {
		$id     = self::action_poll( 'editorialos_poll_toggle_' );
		$closed = ! get_post_meta( $id, '_editorialos_poll_closed', true );
		if ( $closed ) {
			update_post_meta( $id, '_editorialos_poll_closed', 1 );
		} else {
			delete_post_meta( $id, '_editorialos_poll_closed' );
		}
		Audit::log( $closed ? 'poll_closed' : 'poll_reopened', 'poll:' . $id );
		\EditorialOS\Newsroom\Admin\Admin::toast( 'success', $closed ? 'Poll closed. Readers now see the final results.' : 'Poll reopened.' );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-polls' ) );
		exit;
	}

	public static function handle_delete() {
		$id = self::action_poll( 'editorialos_poll_delete_' );
		wp_delete_post( $id, true );
		Audit::log( 'poll_deleted', 'poll:' . $id );
		\EditorialOS\Newsroom\Admin\Admin::toast( 'success', 'Poll and its votes deleted.' );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-polls' ) );
		exit;
	}

	/** Votes and story links go with the poll; reactions go with the story. */
	public static function forget( $post_id ) {
		global $wpdb;
		$type = get_post_type( $post_id );
		if ( self::CPT === $type ) {
			$wpdb->delete( self::table( 'votes' ), array( 'poll_id' => (int) $post_id ), array( '%d' ) );
			delete_metadata( 'post', 0, '_editorialos_poll', (string) (int) $post_id, true );
		} elseif ( in_array( $type, Content::story_types(), true ) ) {
			$wpdb->delete( self::table( 'reactions' ), array( 'post_id' => (int) $post_id ), array( '%d' ) );
		}
	}
}
