<?php
/**
 * All Articles: filtered queries, bulk actions and CSV export behind the Sumcoders Newsroom article manager.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Articles {

	const FLAGS = array( 'breaking', 'exclusive', 'editors_pick', 'trending', 'sponsored', 'evergreen', 'premium', 'lead', 'live' );

	public static function init() {
		add_action( 'admin_post_editorialos_articles_bulk', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_editorialos_articles_export', array( __CLASS__, 'handle_export' ) );
	}

	/** Read the filter from a request array. */
	public static function filter( array $r ) {
		$f = array(
			's'        => isset( $r['s'] ) ? sanitize_text_field( wp_unslash( $r['s'] ) ) : '',
			'state'    => isset( $r['state'] ) ? sanitize_key( wp_unslash( $r['state'] ) ) : '',
			'type'     => isset( $r['ptype'] ) ? sanitize_key( wp_unslash( $r['ptype'] ) ) : '',
			'cat'      => isset( $r['cat'] ) ? absint( $r['cat'] ) : 0,
			'author'   => isset( $r['author'] ) ? absint( $r['author'] ) : 0,
			'assignee' => isset( $r['assignee'] ) ? absint( $r['assignee'] ) : 0,
			'flag'     => isset( $r['flag'] ) ? sanitize_key( wp_unslash( $r['flag'] ) ) : '',
			'from'     => isset( $r['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $r['from'] ) ? (string) $r['from'] : '',
			'to'       => isset( $r['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $r['to'] ) ? (string) $r['to'] : '',
			'orderby'  => isset( $r['orderby'] ) && in_array( $r['orderby'], array( 'date', 'modified', 'title', 'author', 'comment_count' ), true ) ? (string) $r['orderby'] : 'date',
			'order'    => isset( $r['order'] ) && 'asc' === strtolower( (string) $r['order'] ) ? 'ASC' : 'DESC',
			'paged'    => isset( $r['paged'] ) ? max( 1, absint( $r['paged'] ) ) : 1,
		);
		return $f;
	}

	public static function query_args( array $f, $per = 25 ) {
		$statuses = array( 'publish', 'draft', 'pending', 'future', 'private', Workflow::ARCHIVED );
		$args     = array(
			'post_type'      => $f['type'] && in_array( $f['type'], Content::story_types(), true ) ? $f['type'] : Content::story_types(),
			'post_status'    => $statuses,
			'posts_per_page' => $per,
			'paged'          => $f['paged'],
			'orderby'        => $f['orderby'],
			'order'          => $f['order'],
			's'              => $f['s'],
			'meta_query'     => array(), // phpcs:ignore WordPress.DB.SlowDBQuery
		);
		switch ( $f['state'] ) {
			case 'published':
				$args['post_status'] = 'publish';
				break;
			case 'scheduled':
				$args['post_status'] = 'future';
				break;
			case 'archived':
				$args['post_status'] = Workflow::ARCHIVED;
				break;
			case 'draft':
				$args['post_status']  = 'draft';
				$args['meta_query'][] = array( 'relation' => 'OR', array( 'key' => '_editorialos_stage', 'compare' => 'NOT EXISTS' ), array( 'key' => '_editorialos_stage', 'value' => array( 'review', 'approved', 'rejected' ), 'compare' => 'NOT IN' ) );
				break;
			case 'pending':
				$args['post_status']  = 'pending';
				$args['meta_query'][] = array( 'relation' => 'OR', array( 'key' => '_editorialos_stage', 'compare' => 'NOT EXISTS' ), array( 'key' => '_editorialos_stage', 'value' => array( 'review', 'approved' ), 'compare' => 'NOT IN' ) );
				break;
			case 'review':
			case 'approved':
			case 'rejected':
				$args['post_status']  = array( 'draft', 'pending' );
				$args['meta_query'][] = array( 'key' => '_editorialos_stage', 'value' => $f['state'] );
				break;
		}
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['author'] = get_current_user_id();
		} elseif ( $f['author'] ) {
			$args['author'] = $f['author'];
		}
		if ( $f['cat'] ) {
			$args['cat'] = $f['cat'];
		}
		if ( $f['assignee'] ) {
			$args['meta_query'][] = array( 'key' => '_editorialos_assignee', 'value' => (string) $f['assignee'] );
		}
		if ( $f['flag'] && in_array( $f['flag'], self::FLAGS, true ) ) {
			$args['meta_query'][] = Content::flag_query( $f['flag'] );
		}
		if ( $f['from'] || $f['to'] ) {
			$args['date_query'] = array( array_filter( array( 'after' => $f['from'], 'before' => $f['to'] ? $f['to'] . ' 23:59:59' : '', 'inclusive' => true ) ) );
		}
		if ( ! $args['meta_query'] ) {
			unset( $args['meta_query'] );
		} elseif ( count( $args['meta_query'] ) > 1 ) {
			$args['meta_query']['relation'] = 'AND';
		}
		return $args;
	}

	public static function bulk_actions() {
		$out = array();
		if ( current_user_can( 'publish_posts' ) ) {
			$out['publish'] = 'Publish';
		}
		if ( current_user_can( 'edit_posts' ) ) {
			$out['submit'] = 'Submit for review';
		}
		if ( current_user_can( 'editorialos_approve' ) ) {
			$out['approve'] = 'Approve';
		}
		if ( current_user_can( 'edit_others_posts' ) ) {
			$out['archive'] = 'Archive';
			$out['restore'] = 'Restore from archive';
			$out['cat']     = 'Add to category…';
			$out['setcat']  = 'Move to category…';
			$out['author']  = 'Change author…';
		}
		if ( current_user_can( 'editorialos_assign' ) ) {
			$out['assign'] = 'Assign to…';
		}
		$out['flag_on']  = 'Add flag…';
		$out['flag_off'] = 'Remove flag…';
		if ( current_user_can( 'delete_posts' ) ) {
			$out['trash'] = 'Move to bin';
		}
		return $out;
	}

	public static function handle_bulk() {
		check_admin_referer( 'editorialos_articles_bulk' );
		$ids   = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', (array) $_POST['ids'] ) ) : array();
		$do    = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
		$field = array( 'cat' => 'bulk_cat', 'setcat' => 'bulk_cat', 'author' => 'bulk_user', 'assign' => 'bulk_user', 'flag_on' => 'bulk_flag', 'flag_off' => 'bulk_flag' )[ $do ] ?? '';
		$field = $field && isset( $_POST[ $field ] ) ? $field : 'bulk_value';
		$value = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';

		$back  = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-articles' );
		if ( ! $ids || ! isset( self::bulk_actions()[ $do ] ) ) {
			Admin\Admin::toast( 'error', 'Choose an action and at least one story.' );
			wp_safe_redirect( $back );
			exit;
		}
		$ok = 0;
		$skipped = 0;
		foreach ( $ids as $id ) {
			$p = get_post( $id );
			if ( ! $p || ! in_array( $p->post_type, Content::story_types(), true ) || ! current_user_can( 'edit_post', $id ) ) {
				++$skipped;
				continue;
			}
			$r = true;
			switch ( $do ) {
				case 'publish':
					if ( current_user_can( 'publish_post', $id ) && 'publish' !== $p->post_status ) {
						wp_publish_post( $id );
					} else {
						$r = false;
					}
					break;
				case 'submit':
				case 'approve':
				case 'archive':
				case 'restore':
					$r = Workflow::run( $id, $do );
					break;
				case 'cat':
				case 'setcat':
					$term = get_term( absint( $value ), 'category' );
					if ( $term && ! is_wp_error( $term ) ) {
						wp_set_post_categories( $id, array( $term->term_id ), 'cat' === $do );
					} else {
						$r = false;
					}
					break;
				case 'author':
					$u = get_userdata( absint( $value ) );
					if ( $u && user_can( $u, 'edit_posts' ) ) {
						wp_update_post( array( 'ID' => $id, 'post_author' => $u->ID ) );
					} else {
						$r = false;
					}
					break;
				case 'assign':
					$u = get_userdata( absint( $value ) );
					if ( '' === $value || '0' === $value ) {
						delete_post_meta( $id, '_editorialos_assignee' );
						Workflow::log( $id, 'unassigned' );
					} elseif ( $u ) {
						update_post_meta( $id, '_editorialos_assignee', (string) $u->ID );
						Workflow::log( $id, 'assigned', $u->display_name );
						Notify::send( array( $u->ID ), 'assigned', 'You were assigned: ' . get_the_title( $id ), (string) get_edit_post_link( $id, 'raw' ), $id );
					} else {
						$r = false;
					}
					break;
				case 'flag_on':
				case 'flag_off':
					if ( in_array( $value, self::FLAGS, true ) && ( 'breaking' !== $value || current_user_can( 'editorialos_publish_breaking' ) ) ) {
						Content::set_meta( $id, $value, 'flag_on' === $do );
						if ( 'breaking' === $value && 'flag_on' === $do ) {
							update_post_meta( $id, '_editorialos_breaking_at', time() );
						}
					} else {
						$r = false;
					}
					break;
				case 'trash':
					$r = current_user_can( 'delete_post', $id ) && wp_trash_post( $id );
					break;
			}
			( true === $r || $r instanceof \WP_Post ) ? ++$ok : ++$skipped;
		}
		Audit::log( 'articles_bulk', $do . ( $value ? ':' . $value : '' ), count( $ids ) . ' selected, ' . $ok . ' changed' );
		Admin\Admin::toast( $ok ? 'success' : 'error', sprintf( '%d stor%s updated%s.', $ok, 1 === $ok ? 'y' : 'ies', $skipped ? sprintf( ', %d skipped (not allowed or not applicable)', $skipped ) : '' ) );
		wp_safe_redirect( $back );
		exit;
	}

	/** CSV of everything matching the current filter (max 5000 rows). */
	public static function handle_export() {
		check_admin_referer( 'editorialos_articles_export' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$f          = self::filter( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- verified above
		$f['paged'] = 1;
		$q          = new \WP_Query( self::query_args( $f, 5000 ) + array( 'no_found_rows' => true ) );
		Audit::log( 'articles_export', 'csv', count( $q->posts ) . ' rows' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="articles-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out  = fopen( 'php://output', 'w' );
		$safe = static fn( $v ) => preg_match( '/^[=+\-@\t\r]/', (string) $v ) ? "'" . $v : $v;
		fputcsv( $out, array( 'id', 'title', 'type', 'workflow', 'author', 'categories', 'published', 'modified', 'url', 'views_30d', 'flags' ) );
		foreach ( $q->posts as $p ) {
			$flags = array_filter( self::FLAGS, static fn( $k ) => Content::meta( $p->ID, $k ) );
			fputcsv(
				$out,
				array(
					$p->ID,
					$safe( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ),
					$p->post_type,
					Workflow::STATES[ Workflow::state( $p ) ],
					$safe( get_the_author_meta( 'display_name', $p->post_author ) ),
					$safe( implode( '; ', wp_list_pluck( get_the_category( $p->ID ), 'name' ) ) ),
					$p->post_date,
					$p->post_modified,
					get_permalink( $p ),
					Plugin::on( 'analytics' ) ? Metrics::total( $p->ID, 30 ) : '',
					implode( ' ', $flags ),
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
