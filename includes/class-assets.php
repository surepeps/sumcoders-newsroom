<?php
/**
 * Small per-screen scripts and styles, loaded through the WordPress queue.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

class Assets {

	/** Queue assets/inline/{name}.js in the footer; $data becomes window.* values set just before it. */
	public static function script( $name, array $data = array() ) {
		$handle = 'editorialos-inline-' . $name;
		wp_enqueue_script( $handle, EDITORIALOS_NEWSROOM_URL . 'assets/inline/' . $name . '.js', array(), EDITORIALOS_NEWSROOM_VERSION, true );
		foreach ( $data as $key => $value ) {
			wp_add_inline_script( $handle, 'window.' . sanitize_key( $key ) . ' = ' . wp_json_encode( $value, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
	}

	public static function style( $name ) {
		wp_enqueue_style( 'editorialos-inline-' . $name, EDITORIALOS_NEWSROOM_URL . 'assets/inline/' . $name . '.css', array(), EDITORIALOS_NEWSROOM_VERSION );
	}
}
