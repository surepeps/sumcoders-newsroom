<?php
/**
 * Premium stories: a monthly free-read meter, then a paywall. Access comes from the user's
 * _editorialos_premium_until timestamp, which WooCommerce orders extend when the product has
 * "Sumcoders Newsroom access days" set (Product data › General). Without WooCommerce, admins grant access
 * on the user's profile.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Paywall {

	const COOKIE = 'editorialos_reads';

	/** @var bool|null decided once per request */
	private static $locked = null;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'meter' ) );
		add_filter( 'the_content', array( __CLASS__, 'gate' ), 50 );
		add_filter( 'the_content_feed', array( __CLASS__, 'feed_gate' ), 50 );
		add_action( 'rest_api_init', array( __CLASS__, 'rest_filters' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'profile_save' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'wc_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'wc_field_save' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'wc_grant' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'wc_grant' ) );
	}

	public static function has_access( $user_id = 0 ) {
		$user_id = $user_id ? $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		if ( user_can( $user_id, 'edit_posts' ) ) {
			return true;
		}
		return (int) get_user_meta( $user_id, '_editorialos_premium_until', true ) > time();
	}

	private static function sign( $data ) {
		return substr( hash_hmac( 'sha256', $data, wp_salt( 'auth' ) ), 0, 16 );
	}

	/** @return int[] premium posts read this month */
	public static function reads() {
		$raw = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		$bits = explode( '|', $raw );
		if ( 3 !== count( $bits ) || gmdate( 'Ym' ) !== $bits[0] || ! hash_equals( self::sign( $bits[0] . '|' . $bits[1] ), $bits[2] ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'intval', explode( '.', $bits[1] ) ) ) );
	}

	/** Decide before output so the meter cookie can be set. */
	public static function meter() {
		if ( ! is_singular( Content::story_types() ) ) {
			return;
		}
		$id = get_queried_object_id();
		if ( ! Content::meta( $id, 'premium' ) || self::has_access() ) {
			self::$locked = false;
			return;
		}
		$reads = self::reads();
		$free  = (int) Settings::get( 'free_reads', 5 );
		if ( in_array( $id, $reads, true ) ) {
			self::$locked = false;
			return;
		}
		if ( count( $reads ) < $free ) {
			$reads[] = $id;
			$list    = implode( '.', array_slice( $reads, -50 ) );
			$month   = gmdate( 'Ym' );
			setcookie( self::COOKIE, $month . '|' . $list . '|' . self::sign( $month . '|' . $list ), array( 'expires' => time() + 32 * DAY_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
			self::$locked = false;
			return;
		}
		self::$locked = true;
		nocache_headers();
	}

	/** Free reads left this month for the theme's meter notice (null when not metered). */
	public static function left() {
		if ( ! is_singular() || ! Content::meta( get_queried_object_id(), 'premium' ) || self::has_access() ) {
			return null;
		}
		return max( 0, (int) Settings::get( 'free_reads', 5 ) - count( self::reads() ) - ( self::$locked ? 0 : 1 ) );
	}

	public static function locked() {
		return (bool) self::$locked;
	}

	public static function subscribe_url() {
		$url = (string) Settings::get( 'paywall_url', '' );
		if ( $url ) {
			return $url;
		}
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			return wc_get_page_permalink( 'shop' );
		}
		$page = get_page_by_path( 'subscribe' );
		return $page ? get_permalink( $page ) : wp_login_url( get_permalink() );
	}

	public static function gate( $content ) {
		if ( ! self::$locked || ! in_the_loop() || ! is_main_query() || get_the_ID() !== get_queried_object_id() ) {
			return $content;
		}
		$parts   = explode( '</p>', $content );
		$teaser  = implode( '</p>', array_slice( $parts, 0, 3 ) ) . '</p>';
		$login   = is_user_logged_in() ? '' : sprintf( ' <a href="%s">%s</a>', esc_url( wp_login_url( get_permalink() ) ), esc_html__( 'Already a subscriber? Sign in', 'sumcoders-newsroom' ) );
		$box     = '<div class="fn-paywall" role="region" aria-label="' . esc_attr__( 'Subscription required', 'sumcoders-newsroom' ) . '">'
			. '<h2 class="fn-paywall__title">' . esc_html( Settings::get( 'paywall_heading' ) ) . '</h2>'
			. '<p>' . esc_html( Settings::get( 'paywall_text' ) ) . '</p>'
			. '<p><a class="fn-btn fn-btn--accent" href="' . esc_url( self::subscribe_url() ) . '">' . esc_html__( 'Subscribe', 'sumcoders-newsroom' ) . '</a>' . $login . '</p></div>';
		return '<div class="fn-premium-teaser">' . wp_kses_post( $teaser ) . '</div>' . $box;
	}

	/** The first paragraphs of a premium story, for places without the meter (feeds, REST). */
	private static function teaser( $content ) {
		$parts = explode( '</p>', (string) $content );
		return wp_kses_post( implode( '</p>', array_slice( $parts, 0, 3 ) ) . '</p>' );
	}

	/** Feeds: premium stories show the teaser only (feeds are public and cached). */
	public static function feed_gate( $content ) {
		$id = get_the_ID();
		return $id && Content::meta( $id, 'premium' ) ? self::teaser( $content ) : $content;
	}

	public static function rest_filters() {
		foreach ( Content::story_types() as $type ) {
			add_filter( 'rest_prepare_' . $type, array( __CLASS__, 'rest_gate' ), 50, 2 );
		}
	}

	/** Core REST (/wp/v2/posts): premium text only for readers with access. */
	public static function rest_gate( $response, $post ) {
		if ( ! $response instanceof \WP_REST_Response || ! Content::meta( $post->ID, 'premium' ) || self::has_access() ) {
			return $response;
		}
		$data = $response->get_data();
		if ( isset( $data['content']['rendered'] ) ) {
			$data['content']['rendered']  = self::teaser( $data['content']['rendered'] );
			$data['content']['protected'] = true;
			unset( $data['content']['raw'] );
			$response->set_data( $data );
		}
		return $response;
	}

	public static function profile( $user ) {
		if ( ! current_user_can( 'edit_users' ) ) {
			return;
		}
		$until = (int) get_user_meta( $user->ID, '_editorialos_premium_until', true );
		wp_nonce_field( 'editorialos_premium_' . $user->ID, 'editorialos_premium_nonce' );
		?>
		<h2>Sumcoders Newsroom premium access</h2>
		<table class="form-table"><tr><th><label for="editorialos_premium_until">Access until</label></th><td>
			<input type="date" id="editorialos_premium_until" name="editorialos_premium_until" value="<?php echo esc_attr( $until ? gmdate( 'Y-m-d', $until ) : '' ); ?>">
			<p class="description"><?php echo $until > time() ? 'Active.' : 'No active access.'; ?> Leave blank to remove access.</p>
		</td></tr></table>
		<?php
	}

	public static function profile_save( $user_id ) {
		if ( ! current_user_can( 'edit_users' ) || ! isset( $_POST['editorialos_premium_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['editorialos_premium_nonce'] ) ), 'editorialos_premium_' . $user_id ) ) {
			return;
		}
		$d = isset( $_POST['editorialos_premium_until'] ) ? sanitize_text_field( wp_unslash( $_POST['editorialos_premium_until'] ) ) : '';
		if ( $d && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) {
			update_user_meta( $user_id, '_editorialos_premium_until', strtotime( $d . ' 23:59:59 UTC' ) );
		} else {
			delete_user_meta( $user_id, '_editorialos_premium_until' );
		}
	}

	public static function wc_field() {
		if ( function_exists( 'woocommerce_wp_text_input' ) ) {
			woocommerce_wp_text_input( array( 'id' => '_editorialos_access_days', 'label' => 'Sumcoders Newsroom access days', 'description' => 'Buying this product gives the customer premium access for this many days (blank: none).', 'desc_tip' => true, 'type' => 'number', 'custom_attributes' => array( 'min' => 0, 'step' => 1 ) ) );
		}
	}

	public static function wc_field_save( $product_id ) {
		// WooCommerce has verified its own nonce before this action runs.
		$days = isset( $_POST['_editorialos_access_days'] ) ? absint( $_POST['_editorialos_access_days'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $days ) {
			update_post_meta( $product_id, '_editorialos_access_days', $days );
		} else {
			delete_post_meta( $product_id, '_editorialos_access_days' );
		}
	}

	public static function wc_grant( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_user_id() || $order->get_meta( '_editorialos_access_granted' ) ) {
			return;
		}
		$days = 0;
		foreach ( $order->get_items() as $item ) {
			$days += (int) get_post_meta( $item->get_product_id(), '_editorialos_access_days', true ) * max( 1, (int) $item->get_quantity() );
		}
		if ( ! $days ) {
			return;
		}
		$uid   = $order->get_user_id();
		$from  = max( time(), (int) get_user_meta( $uid, '_editorialos_premium_until', true ) );
		update_user_meta( $uid, '_editorialos_premium_until', $from + $days * DAY_IN_SECONDS );
		$order->update_meta_data( '_editorialos_access_granted', $days );
		$order->add_order_note( sprintf( 'Sumcoders Newsroom premium access extended by %d days.', $days ) );
		$order->save();
	}
}
