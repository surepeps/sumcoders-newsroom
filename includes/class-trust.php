<?php
/**
 * Trust: fact-checks with ClaimReview schema, a dated corrections log on each story, and the public
 * corrections page (/corrections/ and the [editorialos_corrections] shortcode).
 *
 * The single "Correction / update note" field (Content meta 'correction', shown at the top of a story) keeps working;
 * the log below is the dated record readers and search engines see.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Trust {

	const DB    = 1;
	const RULES = 1;

	const KINDS = array(
		'correction'    => 'Correction',
		'update'        => 'Update',
		'clarification' => 'Clarification',
	);

	/** rating key => [label, ratingValue (1–5, 0 = not rated numerically)] */
	const RATINGS = array(
		'true'        => array( 'True', 5 ),
		'mostly_true' => array( 'Mostly true', 4 ),
		'mixed'       => array( 'Half true', 3 ),
		'misleading'  => array( 'Misleading', 2 ),
		'false'       => array( 'False', 1 ),
		'unproven'    => array( 'Unproven', 0 ),
		'satire'      => array( 'Satire', 0 ),
	);

	/** Translated verdict label (literal strings so translation tools can find them). */
	public static function label( $key ) {
		$labels = array(
			'true'        => __( 'True', 'sumcoders-newsroom' ),
			'mostly_true' => __( 'Mostly true', 'sumcoders-newsroom' ),
			'mixed'       => __( 'Half true', 'sumcoders-newsroom' ),
			'misleading'  => __( 'Misleading', 'sumcoders-newsroom' ),
			'false'       => __( 'False', 'sumcoders-newsroom' ),
			'unproven'    => __( 'Unproven', 'sumcoders-newsroom' ),
			'satire'      => __( 'Satire', 'sumcoders-newsroom' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : ( isset( self::RATINGS[ $key ] ) ? self::RATINGS[ $key ][0] : '' );
	}

	/** Translated correction kind (literal strings). */
	public static function kind_label( $kind ) {
		$labels = array(
			'correction'    => __( 'Correction', 'sumcoders-newsroom' ),
			'update'        => __( 'Update', 'sumcoders-newsroom' ),
			'clarification' => __( 'Clarification', 'sumcoders-newsroom' ),
		);
		return isset( $labels[ $kind ] ) ? $labels[ $kind ] : $labels['correction'];
	}

	const FC_FIELDS = array( 'fc_claim', 'fc_claimant', 'fc_rating', 'fc_summary', 'fc_source', 'fc_date' );

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'trust' => 'Trust & corrections' ) );
		add_filter( 'editorialos_tables', static fn( $t ) => $t + array( 'corrections' => $GLOBALS['wpdb']->prefix . 'editorialos_corrections' ) );
		self::maybe_table();

		add_action( 'editorialos_story_box', array( __CLASS__, 'box' ), 20 );
		add_action( 'editorialos_story_save', array( __CLASS__, 'save' ), 10, 3 );
		add_action( 'editorialos_article_tools', array( __CLASS__, 'badge' ) );
		add_action( 'editorialos_article_after_body', array( __CLASS__, 'article' ), 5 );
		add_action( 'wp_head', array( __CLASS__, 'claim_schema' ), 5 );
		add_filter( 'editorialos_article_schema', array( __CLASS__, 'article_schema' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'forget' ) );

		add_shortcode( 'editorialos_corrections', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( $v, array( 'editorialos_corrections' ) ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'page_query' ) );
		add_filter( 'pre_handle_404', static fn( $pre ) => get_query_var( 'editorialos_corrections' ) ? true : $pre );
		add_filter( 'template_include', array( __CLASS__, 'template' ), 50 );
		add_filter( 'document_title_parts', array( __CLASS__, 'title' ) );
		add_filter( 'body_class', static fn( $c ) => get_query_var( 'editorialos_corrections' ) ? array_merge( array_diff( $c, array( 'home', 'blog' ) ), array( 'fn-corrections-page' ) ) : $c );
		add_filter( 'editorialos_breadcrumbs', array( __CLASS__, 'crumbs' ) );
		if ( (int) get_option( 'editorialos_trust_rules', 0 ) < self::RULES ) {
			update_option( 'editorialos_trust_rules', self::RULES, true );
			update_option( 'editorialos_flush_rules', 1, false );
		}
	}

	public static function schema( $s ) {
		return $s + array(
			'corrections_page'   => array( 'bool', true, 'trust', 'Publish a corrections page at /corrections/ listing every correction and update' ),
			'corrections_policy' => array( 'textarea', 'We correct errors quickly and openly. When we change a published story to fix a mistake, the correction is noted on the story and listed here with its date.', 'trust', 'Corrections policy (shown at the top of the corrections page)' ),
			'corrections_email'  => array( 'text', '', 'trust', 'Where readers report errors (email address shown on stories and the corrections page; blank hides it)' ),
			'factcheck_box'      => array( 'bool', true, 'trust', 'Show the fact-check verdict box on fact-check stories' ),
		);
	}

	/* ------------------------------------------------------------------ Table */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'editorialos_corrections';
	}

	private static function maybe_table() {
		if ( (int) get_option( 'editorialos_db_trust', 0 ) >= self::DB ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		$c = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL DEFAULT 'correction',
  note text NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY post (post_id,created_at),
  KEY created (created_at)
) $c;"
		);
		update_option( 'editorialos_db_trust', self::DB, true );
	}

	/** Corrections of one story, oldest first. */
	public static function entries( $post_id ) {
		global $wpdb;
		$t = self::table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, post_id, kind, note, user_id, created_at FROM $t WHERE post_id = %d ORDER BY created_at ASC, id ASC", (int) $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function add( $post_id, $kind, $note ) {
		global $wpdb;
		$kind = isset( self::KINDS[ $kind ] ) ? $kind : 'correction';
		$note = trim( (string) $note );
		if ( '' === $note ) {
			return false;
		}
		$ok = $wpdb->insert(
			self::table(),
			array(
				'post_id'    => (int) $post_id,
				'kind'       => $kind,
				'note'       => $note,
				'user_id'    => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%s' )
		);
		if ( $ok ) {
			Audit::log( 'correction_added', 'post ' . (int) $post_id, $kind . ': ' . mb_substr( $note, 0, 200 ) );
			delete_transient( 'editorialos_corr_count' );
		}
		return (bool) $ok;
	}

	public static function forget( $post_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'post_id' => (int) $post_id ), array( '%d' ) );
	}

	/* ------------------------------------------------------------------ Story box */

	public static function box( $post ) {
		$v      = static fn( $k ) => (string) get_post_meta( $post->ID, '_editorialos_' . $k, true );
		$rows   = 'auto-draft' === $post->post_status ? array() : self::entries( $post->ID );
		$review = current_user_can( 'editorialos_review' );
		?>
		<fieldset class="fn-trust-box">
			<p><strong>Fact-check</strong><br><span class="description">Fill in when this story checks a specific claim. Search engines can show the verdict.</span></p>
			<p><label for="editorialos_fc_claim">Claim checked</label><br>
				<textarea id="editorialos_fc_claim" name="fn[fc_claim]" rows="2" class="widefat" maxlength="500" placeholder="e.g. “Lagos has the cheapest fuel in Nigeria.”"><?php echo esc_textarea( $v( 'fc_claim' ) ); ?></textarea></p>
			<p><label for="editorialos_fc_claimant">Who made the claim</label><br>
				<input type="text" id="editorialos_fc_claimant" name="fn[fc_claimant]" value="<?php echo esc_attr( $v( 'fc_claimant' ) ); ?>" class="widefat" maxlength="120"></p>
			<p><label for="editorialos_fc_date">Claim made on</label><br>
				<input type="date" id="editorialos_fc_date" name="fn[fc_date]" value="<?php echo esc_attr( $v( 'fc_date' ) ); ?>" class="widefat"></p>
			<p><label for="editorialos_fc_source">Where the claim appeared (link)</label><br>
				<input type="url" id="editorialos_fc_source" name="fn[fc_source]" value="<?php echo esc_attr( $v( 'fc_source' ) ); ?>" class="widefat" placeholder="https://"></p>
			<p><label for="editorialos_fc_rating">Verdict</label><br>
				<select id="editorialos_fc_rating" name="fn[fc_rating]" class="widefat" <?php disabled( ! $review ); ?>>
					<option value="">— Not rated —</option>
					<?php foreach ( self::RATINGS as $k => $r ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $v( 'fc_rating' ), $k ); ?>><?php echo esc_html( self::label( $k ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php if ( ! $review ) : ?><span class="description">A fact checker or editor sets the verdict.</span><?php endif; ?></p>
			<p><label for="editorialos_fc_summary">Verdict in one or two sentences</label><br>
				<textarea id="editorialos_fc_summary" name="fn[fc_summary]" rows="2" class="widefat" maxlength="400"><?php echo esc_textarea( $v( 'fc_summary' ) ); ?></textarea></p>
		</fieldset>
		<fieldset class="fn-trust-box">
			<p><strong>Corrections log</strong><br><span class="description">Each entry is shown on the story with its date and listed on the corrections page.</span></p>
			<?php if ( $rows ) : ?>
				<ul class="fn-hist">
					<?php foreach ( $rows as $r ) : ?>
						<li><em><?php echo esc_html( self::KINDS[ $r->kind ] ?? $r->kind ); ?></em> · <?php echo esc_html( wp_date( 'j M Y H:i', strtotime( $r->created_at . ' UTC' ) ) ); ?><br><?php echo esc_html( $r->note ); ?>
						<?php if ( $review ) : ?><br><label><input type="checkbox" name="fn[corr_delete][]" value="<?php echo (int) $r->id; ?>"> Remove this entry</label><?php endif; ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( 'publish' === $post->post_status || 'future' === $post->post_status ) : ?>
				<p><label for="editorialos_corr_kind">Add</label>
					<select id="editorialos_corr_kind" name="fn[corr_kind]">
						<?php foreach ( self::KINDS as $k => $label ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></p>
				<p><textarea name="fn[corr_note]" rows="2" class="widefat" maxlength="1000" placeholder="What was wrong and what we changed. Saved with the story."></textarea></p>
			<?php else : ?>
				<p class="description">Corrections can be added once the story is published.</p>
			<?php endif; ?>
		</fieldset>
		<?php
	}

	public static function save( $post_id, $in, $post ) {
		$text = array( 'fc_claim' => 500, 'fc_claimant' => 120, 'fc_summary' => 400 );
		foreach ( $text as $k => $max ) {
			if ( array_key_exists( $k, $in ) ) {
				self::set( $post_id, $k, mb_substr( sanitize_textarea_field( (string) $in[ $k ] ), 0, $max ) );
			}
		}
		if ( array_key_exists( 'fc_source', $in ) ) {
			self::set( $post_id, 'fc_source', esc_url_raw( (string) $in['fc_source'] ) );
		}
		if ( array_key_exists( 'fc_date', $in ) ) {
			$d = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $in['fc_date'] ) ? (string) $in['fc_date'] : '';
			self::set( $post_id, 'fc_date', $d );
		}
		if ( current_user_can( 'editorialos_review' ) && array_key_exists( 'fc_rating', $in ) ) {
			$r   = sanitize_key( (string) $in['fc_rating'] );
			$old = (string) get_post_meta( $post_id, '_editorialos_fc_rating', true );
			self::set( $post_id, 'fc_rating', isset( self::RATINGS[ $r ] ) ? $r : '' );
			if ( $r !== $old && isset( self::RATINGS[ $r ] ) ) {
				Audit::log( 'factcheck_rated', 'post ' . (int) $post_id, self::RATINGS[ $r ][0] );
			}
		}
		if ( current_user_can( 'editorialos_review' ) && ! empty( $in['corr_delete'] ) && is_array( $in['corr_delete'] ) ) {
			global $wpdb;
			foreach ( array_map( 'absint', $in['corr_delete'] ) as $cid ) {
				if ( $cid && $wpdb->delete( self::table(), array( 'id' => $cid, 'post_id' => (int) $post_id ), array( '%d', '%d' ) ) ) {
					Audit::log( 'correction_removed', 'post ' . (int) $post_id, 'entry ' . $cid );
				}
			}
			delete_transient( 'editorialos_corr_count' );
		}
		$note = isset( $in['corr_note'] ) ? mb_substr( sanitize_textarea_field( (string) $in['corr_note'] ), 0, 1000 ) : '';
		if ( '' !== trim( $note ) && in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
			self::add( $post_id, sanitize_key( (string) ( $in['corr_kind'] ?? 'correction' ) ), $note );
		}
	}

	private static function set( $post_id, $k, $v ) {
		if ( '' === (string) $v ) {
			delete_post_meta( $post_id, '_editorialos_' . $k );
		} else {
			update_post_meta( $post_id, '_editorialos_' . $k, $v );
		}
	}

	/* ------------------------------------------------------------------ Front end */

	private static function factcheck( $post_id ) {
		$claim = (string) get_post_meta( $post_id, '_editorialos_fc_claim', true );
		$r     = (string) get_post_meta( $post_id, '_editorialos_fc_rating', true );
		if ( '' === $claim || ! isset( self::RATINGS[ $r ] ) ) {
			return null;
		}
		return array(
			'claim'    => $claim,
			'claimant' => (string) get_post_meta( $post_id, '_editorialos_fc_claimant', true ),
			'rating'   => $r,
			'label'    => self::label( $r ),
			'value'    => self::RATINGS[ $r ][1],
			'summary'  => (string) get_post_meta( $post_id, '_editorialos_fc_summary', true ),
			'source'   => (string) get_post_meta( $post_id, '_editorialos_fc_source', true ),
			'date'     => (string) get_post_meta( $post_id, '_editorialos_fc_date', true ),
		);
	}

	private static function is_story_view() {
		return is_singular( Content::story_types() );
	}

	public static function assets() {
		if ( get_query_var( 'editorialos_corrections' ) || self::is_story_view() || ( is_singular() && has_shortcode( (string) get_post_field( 'post_content', get_queried_object_id() ), 'editorialos_corrections' ) ) ) {
			wp_enqueue_style( 'editorialos-trust', EDITORIALOS_NEWSROOM_URL . 'assets/front/trust.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		}
	}

	/** Small verdict label under the byline, linking to the verdict box. */
	public static function badge( $id ) {
		$fc = self::factcheck( $id );
		if ( ! $fc || ! Settings::get( 'factcheck_box', true ) ) {
			return;
		}
		printf(
			'<a class="fn-trust-badge fn-trust-badge--%1$s" href="#fn-factcheck">%2$s <strong>%3$s</strong></a>',
			esc_attr( $fc['rating'] ),
			esc_html__( 'Fact-check:', 'sumcoders-newsroom' ),
			esc_html( self::label( $fc['rating'] ) )
		);
	}

	public static function article( $id ) {
		$fc = self::factcheck( $id );
		if ( $fc && Settings::get( 'factcheck_box', true ) ) {
			echo '<aside class="fn-trust-fc fn-trust-fc--' . esc_attr( $fc['rating'] ) . '" id="fn-factcheck" aria-labelledby="fn-factcheck-h">';
			echo '<h2 class="fn-trust-fc__h" id="fn-factcheck-h">' . esc_html__( 'Fact-check', 'sumcoders-newsroom' ) . '</h2>';
			echo '<dl class="fn-trust-fc__list"><dt>' . esc_html__( 'Claim', 'sumcoders-newsroom' ) . '</dt><dd>“' . esc_html( $fc['claim'] ) . '”';
			if ( $fc['claimant'] ) {
				echo ' <span class="fn-trust-fc__who">— ' . esc_html( $fc['claimant'] ) . ( $fc['date'] ? ', ' . esc_html( wp_date( 'j M Y', strtotime( $fc['date'] . ' 12:00 UTC' ) ) ) : '' ) . '</span>';
			}
			if ( $fc['source'] ) {
				echo ' <a href="' . esc_url( $fc['source'] ) . '" rel="nofollow noopener" target="_blank">' . esc_html__( 'Source', 'sumcoders-newsroom' ) . '</a>';
			}
			echo '</dd><dt>' . esc_html__( 'Verdict', 'sumcoders-newsroom' ) . '</dt><dd><span class="fn-trust-fc__rating">' . esc_html( $fc['label'] ) . '</span>';
			if ( $fc['summary'] ) {
				echo ' ' . esc_html( $fc['summary'] );
			}
			echo '</dd></dl></aside>';
		}

		$rows = self::entries( $id );
		if ( $rows ) {
			echo '<section class="fn-trust-log" id="corrections" aria-labelledby="fn-corr-h"><h2 class="fn-trust-log__h" id="fn-corr-h">' . esc_html__( 'Corrections and updates', 'sumcoders-newsroom' ) . '</h2><ol class="fn-trust-log__list">';
			foreach ( $rows as $r ) {
				$t = strtotime( $r->created_at . ' UTC' );
				printf(
					'<li><time datetime="%1$s">%2$s</time> <strong>%3$s:</strong> %4$s</li>',
					esc_attr( gmdate( 'c', $t ) ),
					esc_html( wp_date( 'j M Y, H:i', $t ) ),
					esc_html( self::kind_label( $r->kind ) ),
					esc_html( $r->note )
				);
			}
			echo '</ol>';
			self::report_line();
			echo '</section>';
		} elseif ( Settings::get( 'corrections_email', '' ) && self::is_story_view() ) {
			echo '<div class="fn-trust-log fn-trust-log--empty">';
			self::report_line();
			echo '</div>';
		}
	}

	private static function report_line() {
		$email = sanitize_email( (string) Settings::get( 'corrections_email', '' ) );
		$page  = Settings::get( 'corrections_page', true );
		if ( ! $email && ! $page ) {
			return;
		}
		echo '<p class="fn-trust-log__report">';
		if ( $email ) {
			/* translators: %s: email link */
			printf( esc_html__( 'Spotted an error? Tell us at %s.', 'sumcoders-newsroom' ), '<a href="mailto:' . esc_attr( antispambot( $email ) ) . '">' . esc_html( antispambot( $email ) ) . '</a>' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped parts
		}
		if ( $page ) {
			echo ' <a href="' . esc_url( home_url( '/corrections/' ) ) . '">' . esc_html__( 'All corrections', 'sumcoders-newsroom' ) . '</a>';
		}
		echo '</p>';
	}

	/* ------------------------------------------------------------------ Schema */

	public static function claim_schema() {
		if ( ! self::is_story_view() ) {
			return;
		}
		$post = get_queried_object();
		$fc   = self::factcheck( $post->ID );
		if ( ! $fc || 'publish' !== $post->post_status ) {
			return;
		}
		$site   = Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' );
		$rating = array(
			'@type'         => 'Rating',
			'alternateName' => $fc['label'],
		);
		if ( $fc['value'] ) {
			$rating += array( 'ratingValue' => $fc['value'], 'bestRating' => 5, 'worstRating' => 1 );
		}
		$claim = array( '@type' => 'Claim' );
		if ( $fc['claimant'] ) {
			$claim['author'] = array( '@type' => 'Person', 'name' => $fc['claimant'] );
		}
		if ( $fc['date'] ) {
			$claim['datePublished'] = $fc['date'];
		}
		if ( $fc['source'] ) {
			$claim['appearance'] = array( '@type' => 'CreativeWork', 'url' => $fc['source'] );
		}
		$ld = array(
			'@context'      => 'https://schema.org',
			'@type'         => 'ClaimReview',
			'url'           => get_permalink( $post ),
			'claimReviewed' => $fc['claim'],
			'datePublished' => get_post_time( 'c', true, $post ),
			'author'        => array( '@type' => 'NewsMediaOrganization', 'name' => $site, 'url' => home_url( '/' ) ),
			'itemReviewed'  => $claim,
			'reviewRating'  => $rating,
		);
		wp_print_inline_script_tag( wp_json_encode( $ld, JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/ld+json' ) );
	}

	/** Add the dated corrections to the story's NewsArticle as CorrectionComment. */
	public static function article_schema( $ld, $post ) {
		$rows = self::entries( $post->ID );
		if ( ! $rows ) {
			return $ld;
		}
		$ld['correction'] = array_map(
			static fn( $r ) => array(
				'@type'         => 'CorrectionComment',
				'text'          => $r->note,
				'datePublished' => gmdate( 'c', strtotime( $r->created_at . ' UTC' ) ),
			),
			$rows
		);
		return $ld;
	}

	/* ------------------------------------------------------------------ Corrections page */

	public static function rewrite() {
		add_rewrite_rule( '^corrections/?$', 'index.php?editorialos_corrections=1', 'top' );
		add_rewrite_rule( '^corrections/page/([0-9]+)/?$', 'index.php?editorialos_corrections=1&paged=$matches[1]', 'top' );
	}

	/** Keep the main query tiny (the page lists table rows, not posts) and stop it looking like the blog home. */
	public static function page_query( $q ) {
		if ( is_admin() || ! $q->is_main_query() || ! $q->get( 'editorialos_corrections' ) ) {
			return;
		}
		if ( ! Settings::get( 'corrections_page', true ) ) {
			$q->set_404();
			status_header( 404 );
			return;
		}
		$q->set( 'posts_per_page', 1 );
		$q->set( 'no_found_rows', true );
		$q->set( 'ignore_sticky_posts', true );
		$q->is_home = false;
	}

	public static function template( $tpl ) {
		if ( ! get_query_var( 'editorialos_corrections' ) || ! Settings::get( 'corrections_page', true ) ) {
			return $tpl;
		}
		status_header( 200 );
		return EDITORIALOS_NEWSROOM_DIR . 'templates/corrections.php';
	}

	public static function title( $parts ) {
		if ( get_query_var( 'editorialos_corrections' ) ) {
			$parts['title'] = __( 'Corrections', 'sumcoders-newsroom' );
		}
		return $parts;
	}

	public static function crumbs( $trail ) {
		if ( get_query_var( 'editorialos_corrections' ) ) {
			return array( $trail[0], array( __( 'Corrections', 'sumcoders-newsroom' ), '' ) );
		}
		return $trail;
	}

	/** Latest corrections across the site, newest first, only on published stories. @return array [rows, total] */
	public static function latest( $per = 20, $page = 1 ) {
		global $wpdb;
		$t     = self::table();
		$off   = max( 0, ( (int) $page - 1 ) * (int) $per );
		$total = get_transient( 'editorialos_corr_count' );
		if ( false === $total ) {
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t c INNER JOIN {$wpdb->posts} p ON p.ID = c.post_id AND p.post_status = 'publish'" ); // phpcs:ignore WordPress.DB.PreparedSQL
			set_transient( 'editorialos_corr_count', $total, HOUR_IN_SECONDS );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.id, c.post_id, c.kind, c.note, c.created_at FROM $t c INNER JOIN {$wpdb->posts} p ON p.ID = c.post_id AND p.post_status = 'publish' ORDER BY c.created_at DESC, c.id DESC LIMIT %d OFFSET %d", (int) $per, $off ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array( $rows, (int) $total );
	}

	/** The list markup used by the page and the shortcode. */
	public static function list_html( $per = 20, $page = 1, $paginate = true ) {
		list( $rows, $total ) = self::latest( $per, $page );
		if ( ! $rows ) {
			return '<p class="fn-trust-empty">' . esc_html__( 'No corrections have been published.', 'sumcoders-newsroom' ) . '</p>';
		}
		$out = '<ol class="fn-trust-all">';
		foreach ( $rows as $r ) {
			$t    = strtotime( $r->created_at . ' UTC' );
			$out .= sprintf(
				'<li class="fn-trust-all__item"><p class="fn-trust-all__meta"><span class="fn-trust-all__kind">%1$s</span> <time datetime="%2$s">%3$s</time></p><h2 class="fn-trust-all__title"><a href="%4$s#corrections">%5$s</a></h2><p class="fn-trust-all__note">%6$s</p></li>',
				esc_html( self::kind_label( $r->kind ) ),
				esc_attr( gmdate( 'c', $t ) ),
				esc_html( wp_date( 'j M Y, H:i', $t ) ),
				esc_url( get_permalink( (int) $r->post_id ) ),
				esc_html( wp_strip_all_tags( get_the_title( (int) $r->post_id ) ) ),
				esc_html( $r->note )
			);
		}
		$out  .= '</ol>';
		$pages = (int) ceil( $total / max( 1, $per ) );
		if ( $paginate && $pages > 1 ) {
			$out .= '<nav class="fn-trust-pager" aria-label="' . esc_attr__( 'Pages', 'sumcoders-newsroom' ) . '">';
			if ( $page > 1 ) {
				$out .= '<a rel="prev" href="' . esc_url( self::page_url( $page - 1 ) ) . '">' . esc_html__( '← Newer', 'sumcoders-newsroom' ) . '</a>';
			}
			/* translators: 1: page, 2: pages */
			$out .= '<span>' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'sumcoders-newsroom' ), $page, $pages ) ) . '</span>';
			if ( $page < $pages ) {
				$out .= '<a rel="next" href="' . esc_url( self::page_url( $page + 1 ) ) . '">' . esc_html__( 'Older →', 'sumcoders-newsroom' ) . '</a>';
			}
			$out .= '</nav>';
		}
		return $out;
	}

	private static function page_url( $n ) {
		return $n > 1 ? home_url( user_trailingslashit( 'corrections/page/' . (int) $n ) ) : home_url( '/corrections/' );
	}

	public static function shortcode( $atts ) {
		$a = shortcode_atts( array( 'count' => 10 ), $atts, 'editorialos_corrections' );
		return '<div class="fn-trust-sc">' . self::list_html( max( 1, min( 50, (int) $a['count'] ) ), 1, false ) . '</div>';
	}
}
