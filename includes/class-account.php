<?php
/**
 * Reader account page ([editorialos_account]): premium status, newsletter preferences and sign-in.
 * Newsletter subscribers without an account manage their lists through a private link
 * (?editorialos_prefs=TOKEN) sent in every confirmation email.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Account {

	public static function init() {
		add_shortcode( 'editorialos_account', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_post_editorialos_prefs', array( __CLASS__, 'handle_prefs' ) );
		add_action( 'admin_post_nopriv_editorialos_prefs', array( __CLASS__, 'handle_prefs' ) );
		add_action( 'admin_post_editorialos_account_create', array( __CLASS__, 'handle_create' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'page_state' ), 10, 2 );
	}

	public static function url( array $args = array() ) {
		$id = (int) Settings::get( 'account_page', 0 );
		return $id && 'publish' === get_post_status( $id ) ? add_query_arg( $args, get_permalink( $id ) ) : '';
	}

	public static function page_state( $states, $post ) {
		if ( (int) Settings::get( 'account_page', 0 ) === $post->ID ) {
			$states['editorialos_account'] = 'Reader account page';
		}
		return $states;
	}

	/** Subscriber row for the token in the URL, or for the logged-in reader's email. */
	private static function subscriber( $token = '' ) {
		global $wpdb;
		$t = Install::table( 'subs' );
		if ( $token ) {
			$token = preg_replace( '/[^A-Za-z0-9]/', '', $token );
			return strlen( $token ) >= 20 ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE token = %s", $token ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL
		}
		if ( is_user_logged_in() ) {
			return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE email = %s", strtolower( wp_get_current_user()->user_email ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return null;
	}

	public static function shortcode() {
		$token = isset( $_GET['editorialos_prefs'] ) ? sanitize_text_field( wp_unslash( $_GET['editorialos_prefs'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- the token is the authorisation
		$done  = isset( $_GET['editorialos_saved'] ) ? sanitize_key( wp_unslash( $_GET['editorialos_saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$sub   = self::subscriber( $token );
		ob_start();
		echo '<div class="fn-account">';
		if ( $done ) {
			echo '<p class="fn-account__note" role="status">' . esc_html( 'out' === $done ? __( 'You are unsubscribed from every list.', 'sumcoders-newsroom' ) : __( 'Your preferences are saved.', 'sumcoders-newsroom' ) ) . '</p>';
		}
		if ( is_user_logged_in() ) {
			$u     = wp_get_current_user();
			$until = (int) get_user_meta( $u->ID, '_editorialos_premium_until', true );
			echo '<section class="fn-account__box"><h2>' . esc_html__( 'Your account', 'sumcoders-newsroom' ) . '</h2><p><strong>' . esc_html( $u->display_name ) . '</strong><br>' . esc_html( $u->user_email ) . '</p>';
			if ( Plugin::on( 'paywall' ) ) {
				if ( user_can( $u, 'edit_posts' ) ) {
					echo '<p>' . esc_html__( 'Newsroom staff can read every premium story.', 'sumcoders-newsroom' ) . '</p>';
				} elseif ( $until > time() ) {
					/* translators: %s: date */
					echo '<p class="fn-account__ok">' . esc_html( sprintf( __( 'Premium access until %s.', 'sumcoders-newsroom' ), wp_date( 'j F Y', $until ) ) ) . '</p>';
				} else {
					echo '<p>' . esc_html( $until ? __( 'Your premium access has ended.', 'sumcoders-newsroom' ) : __( 'You do not have premium access.', 'sumcoders-newsroom' ) ) . ' <a class="fn-btn fn-btn--accent" href="' . esc_url( Paywall::subscribe_url() ) . '">' . esc_html__( 'Subscribe', 'sumcoders-newsroom' ) . '</a></p>';
				}
			}
			$links = array();
			if ( function_exists( 'wc_get_page_permalink' ) && wc_get_page_id( 'myaccount' ) > 0 ) {
				$links[] = '<a href="' . esc_url( wc_get_page_permalink( 'myaccount' ) ) . '">' . esc_html__( 'Orders & billing', 'sumcoders-newsroom' ) . '</a>';
			}
			$links[] = '<a href="' . esc_url( get_edit_profile_url( $u->ID ) ) . '">' . esc_html__( 'Change password', 'sumcoders-newsroom' ) . '</a>';
			$links[] = '<a href="' . esc_url( wp_logout_url( self::url() ? self::url() : home_url( '/' ) ) ) . '">' . esc_html__( 'Log out', 'sumcoders-newsroom' ) . '</a>';
			echo '<p class="fn-account__links">' . implode( ' · ', $links ) . '</p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
		}
		if ( Plugin::on( 'newsletter' ) && ( $sub || is_user_logged_in() ) ) {
			self::prefs_form( $sub, $token );
		}
		if ( ! is_user_logged_in() ) {
			if ( $token && ! $sub ) {
				echo '<p class="fn-account__note">' . esc_html__( 'This preferences link is no longer valid.', 'sumcoders-newsroom' ) . '</p>';
			}
			echo '<section class="fn-account__box"><h2>' . esc_html__( 'Sign in', 'sumcoders-newsroom' ) . '</h2>';
			wp_login_form( array( 'redirect' => self::url() ? self::url() : home_url( '/' ) ) );
			echo '<p><a href="' . esc_url( wp_lostpassword_url( self::url() ) ) . '">' . esc_html__( 'Forgotten your password?', 'sumcoders-newsroom' ) . '</a></p></section>';
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	private static function prefs_form( $sub, $token ) {
		$lists = Settings::lists();
		$mine  = $sub && 'subscribed' === $sub->status ? array_filter( explode( ',', $sub->lists ) ) : array();
		echo '<section class="fn-account__box"><h2>' . esc_html__( 'Newsletters', 'sumcoders-newsroom' ) . '</h2>';
		if ( $sub && 'pending' === $sub->status ) {
			echo '<p>' . esc_html__( 'Your subscription is waiting for confirmation — check your inbox for our email.', 'sumcoders-newsroom' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="editorialos_prefs"><input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
		wp_nonce_field( 'editorialos_prefs', 'editorialos_prefs_nonce' );
		echo '<p>' . esc_html( sprintf( /* translators: %s: email */ __( 'Emails go to %s.', 'sumcoders-newsroom' ), $sub ? $sub->email : wp_get_current_user()->user_email ) ) . '</p><fieldset class="fn-account__lists"><legend class="screen-reader-text">' . esc_html__( 'Lists', 'sumcoders-newsroom' ) . '</legend>';
		foreach ( $lists as $k => $name ) {
			printf( '<label><input type="checkbox" name="lists[]" value="%s" %s> %s</label>', esc_attr( $k ), checked( in_array( $k, $mine, true ), true, false ), esc_html( $name ) );
		}
		echo '</fieldset><p><button class="fn-btn fn-btn--accent" name="do" value="save">' . esc_html__( 'Save preferences', 'sumcoders-newsroom' ) . '</button>';
		if ( $mine ) {
			echo ' <button class="fn-btn fn-btn--ghost" name="do" value="out">' . esc_html__( 'Unsubscribe from everything', 'sumcoders-newsroom' ) . '</button>';
		}
		echo '</p></form></section>';
	}

	public static function handle_prefs() {
		global $wpdb;
		if ( ! isset( $_POST['editorialos_prefs_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['editorialos_prefs_nonce'] ) ), 'editorialos_prefs' ) ) {
			wp_die( esc_html__( 'This form has expired. Please reload the page and try again.', 'sumcoders-newsroom' ), 403 );
		}
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$sub   = self::subscriber( $token );
		$back  = self::url( $token ? array( 'editorialos_prefs' => $token ) : array() );
		$back  = $back ? $back : home_url( '/' );
		$t     = Install::table( 'subs' );
		$lists = isset( $_POST['lists'] ) ? array_values( array_intersect( array_map( 'sanitize_key', (array) wp_unslash( $_POST['lists'] ) ), array_keys( Settings::lists() ) ) ) : array();
		$out   = ( isset( $_POST['do'] ) && 'out' === $_POST['do'] ) || ! $lists;
		if ( ! $sub && ! is_user_logged_in() ) {
			wp_safe_redirect( $back );
			exit;
		}
		if ( ! $sub ) {
			if ( $out ) {
				wp_safe_redirect( add_query_arg( 'editorialos_saved', 'out', $back ) );
				exit;
			}
			// A logged-in reader with a verified account email: subscribe directly (the account confirms the address).
			$u = wp_get_current_user();
			$wpdb->insert( $t, array( 'email' => strtolower( $u->user_email ), 'name' => mb_substr( $u->display_name, 0, 120 ), 'status' => 'subscribed', 'lists' => implode( ',', $lists ), 'source' => 'account', 'token' => wp_generate_password( 40, false ), 'created_at' => current_time( 'mysql', true ), 'confirmed_at' => current_time( 'mysql', true ) ) );
			do_action( 'editorialos_subscriber_changed', (int) $wpdb->insert_id );
		} else {
			$data = $out ? array( 'status' => 'unsubscribed' ) : array( 'lists' => implode( ',', $lists ), 'status' => 'pending' === $sub->status ? 'pending' : 'subscribed' );
			$wpdb->update( $t, $data, array( 'id' => $sub->id ) );
			do_action( 'editorialos_subscriber_changed', (int) $sub->id );
		}
		wp_safe_redirect( add_query_arg( 'editorialos_saved', $out ? 'out' : 'ok', $back ) );
		exit;
	}

	public static function handle_create() {
		check_admin_referer( 'editorialos_account_create' );
		if ( ! current_user_can( 'editorialos_manage' ) || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$id = (int) Settings::get( 'account_page', 0 );
		if ( ! $id || ! get_post( $id ) ) {
			$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'My account', 'post_name' => 'account', 'post_content' => '<!-- wp:shortcode -->[editorialos_account]<!-- /wp:shortcode -->' ) );
			if ( ! is_wp_error( $id ) ) {
				Settings::update( array( 'account_page' => $id ) );
				Audit::log( 'account_page_created', 'page ' . $id );
			}
		}
		Admin\Admin::toast( is_wp_error( $id ) ? 'error' : 'success', is_wp_error( $id ) ? $id->get_error_message() : 'The reader account page is ready.' );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-integrations' ) );
		exit;
	}
}
