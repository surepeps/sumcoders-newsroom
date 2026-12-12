<?php
/**
 * Social auto-posting through webhooks. When a story is published for the first time, Sumcoders Newsroom sends
 * a JSON description of it to each webhook (Zapier, Make, IFTTT, Buffer, n8n…), which post it to the
 * newsroom's social accounts. Each request is signed with HMAC-SHA256 when a secret is set.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Social {

	const LOG = 'editorialos_social_log';

	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_publish' ), 20, 3 );
		add_action( 'editorialos_social_send', array( __CLASS__, 'send' ), 10, 2 );
		add_action( 'admin_post_editorialos_social_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_editorialos_social_resend', array( __CLASS__, 'handle_resend' ) );
	}

	public static function hooks() {
		$out = array();
		foreach ( preg_split( '/\R/', (string) Settings::get( 'social_hooks', '' ) ) as $line ) {
			$u = esc_url_raw( trim( $line ), array( 'https', 'http' ) );
			if ( $u && wp_http_validate_url( $u ) ) {
				$out[] = $u;
			}
		}
		return array_slice( array_unique( $out ), 0, 5 );
	}

	public static function on_publish( $new, $old, $post ) {
		if ( 'publish' !== $new || 'publish' === $old || ! Settings::get( 'social_auto', false ) || ! self::hooks() ) {
			return;
		}
		if ( ! in_array( $post->post_type, (array) Settings::get( 'social_types', array( 'post' ) ), true ) || Content::meta( $post->ID, 'social_skip' ) || get_post_meta( $post->ID, '_editorialos_social_sent', true ) ) {
			return;
		}
		if ( Demo::$importing || get_post_meta( $post->ID, '_editorialos_demo', true ) || ( Demo::state() && self::is_demo( $post->ID ) ) ) {
			return; // never announce demo content
		}
		update_post_meta( $post->ID, '_editorialos_social_sent', time() );
		wp_schedule_single_event( time() + 30, 'editorialos_social_send', array( (int) $post->ID, 'published' ) );
	}

	private static function is_demo( $post_id ) {
		global $wpdb;
		$t = Install::table( 'demo' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $t WHERE object_type = 'post' AND object_id = %d LIMIT 1", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function payload( $post, $event = 'published' ) {
		$post  = get_post( $post );
		$img   = (int) Content::meta( $post->ID, 'social_image' );
		$img   = $img ? $img : (int) get_post_thumbnail_id( $post );
		$title = Content::meta( $post->ID, 'social_title' ) ? Content::meta( $post->ID, 'social_title' ) : html_entity_decode( get_the_title( $post ), ENT_QUOTES );
		$msg   = Content::meta( $post->ID, 'social_message' );
		$url   = get_permalink( $post );
		return array(
			'event'      => $event,
			'site'       => Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' ),
			'id'         => $post->ID,
			'type'       => $post->post_type,
			'title'      => $title,
			'message'    => $msg ? $msg : $title,
			'text'       => ( $msg ? $msg : $title ) . ' ' . $url,
			'url'        => $url,
			'excerpt'    => wp_strip_all_tags( get_the_excerpt( $post ) ),
			'image'      => $img ? (string) wp_get_attachment_image_url( $img, 'large' ) : '',
			'categories' => wp_list_pluck( get_the_category( $post->ID ), 'name' ),
			'tags'       => wp_list_pluck( (array) get_the_tags( $post->ID ), 'name' ),
			'author'     => get_the_author_meta( 'display_name', $post->post_author ),
			'breaking'   => (bool) Content::meta( $post->ID, 'breaking' ),
			'published'  => get_post_time( 'c', true, $post ),
		);
	}

	/** Post the payload to every webhook. @return array [ok count, errors[]] */
	public static function deliver( array $payload ) {
		$body   = wp_json_encode( $payload );
		$secret = (string) Settings::get( 'social_secret', '' );
		$ok     = 0;
		$errors = array();
		foreach ( self::hooks() as $url ) {
			$headers = array( 'Content-Type' => 'application/json', 'User-Agent' => 'SumcodersNewsroom/' . EDITORIALOS_NEWSROOM_VERSION, 'X-EditorialOS-Event' => $payload['event'] );
			if ( $secret ) {
				$headers['X-EditorialOS-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
			}
			$r    = wp_safe_remote_post( $url, array( 'timeout' => 10, 'headers' => $headers, 'body' => $body ) );
			$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
			if ( $code >= 200 && $code < 300 ) {
				++$ok;
			} else {
				$errors[] = wp_parse_url( $url, PHP_URL_HOST ) . ': ' . ( is_wp_error( $r ) ? $r->get_error_message() : 'HTTP ' . $code );
			}
		}
		return array( $ok, $errors );
	}

	public static function send( $post_id, $event = 'published' ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		list( $ok, $errors ) = self::deliver( self::payload( $post, $event ) );
		self::log( ! $errors, get_the_title( $post ) . ' → ' . $ok . ' webhook(s) ok' . ( $errors ? '; failed: ' . implode( '; ', $errors ) : '' ) );
		Workflow::log( $post_id, $errors ? 'social_failed' : 'social_sent', $errors ? implode( '; ', $errors ) : $ok . ' webhook(s)' );
		if ( $errors ) {
			Notify::send( array( (int) $post->post_author ), 'social_failed', 'Social posting failed for: ' . get_the_title( $post ), (string) get_edit_post_link( $post_id, 'raw' ), $post_id );
		}
	}

	private static function log( $ok, $msg ) {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, array( 't' => time(), 'ok' => (bool) $ok, 'm' => mb_substr( wp_strip_all_tags( $msg ), 0, 300 ) ) );
		update_option( self::LOG, array_slice( $log, 0, 30 ), false );
	}

	public static function recent_log() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	public static function handle_test() {
		check_admin_referer( 'editorialos_social_test' );
		if ( ! current_user_can( 'editorialos_manage' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		if ( ! self::hooks() ) {
			Admin\Admin::toast( 'error', 'Add at least one webhook URL first.' );
		} else {
			$latest  = get_posts( array( 'post_type' => 'post', 'posts_per_page' => 1, 'no_found_rows' => true ) );
			$payload = $latest ? self::payload( $latest[0], 'test' ) : array( 'event' => 'test', 'site' => get_bloginfo( 'name' ), 'title' => 'Sumcoders Newsroom test', 'message' => 'Sumcoders Newsroom test', 'text' => 'Sumcoders Newsroom test ' . home_url( '/' ), 'url' => home_url( '/' ) );
			list( $ok, $errors ) = self::deliver( $payload );
			self::log( ! $errors, 'Test → ' . $ok . ' ok' . ( $errors ? '; failed: ' . implode( '; ', $errors ) : '' ) );
			Admin\Admin::toast( $errors ? 'error' : 'success', $errors ? 'Some webhooks failed: ' . implode( '; ', $errors ) : sprintf( 'Test sent to %d webhook(s). The event is “test”, so your automation can ignore it.', $ok ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-integrations' ) );
		exit;
	}

	/** Send a published story again (from the story's row in All Articles or the integrations log). */
	public static function handle_resend() {
		$id = isset( $_REQUEST['post'] ) ? absint( $_REQUEST['post'] ) : 0;
		check_admin_referer( 'editorialos_social_resend_' . $id );
		if ( ! current_user_can( 'editorialos_manage' ) && ! current_user_can( 'editorialos_publish_breaking' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		if ( 'publish' === get_post_status( $id ) && self::hooks() ) {
			self::send( $id, 'republished' );
			Admin\Admin::toast( 'success', 'Sent to the social webhooks again.' );
		} else {
			Admin\Admin::toast( 'error', 'Only published stories can be sent, and a webhook must be set up.' );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=editorialos-articles' ) );
		exit;
	}
}
