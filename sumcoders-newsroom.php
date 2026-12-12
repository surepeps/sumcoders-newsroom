<?php
/**
 * Plugin Name:       Sumcoders Newsroom
 * Description:       Newsroom engine for news sites: editorial workflow and roles, breaking news and live blogs, 60-second briefs, markets and reports, e-paper with e-copy generation, newsletters, analytics, ads, SEO, homepage builder and demo content. Works with any theme.
 * Version:           1.0.3
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Hassan Tijani .A. (Sumcoders)
 * Author URI:        https://sumcoders.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sumcoders-newsroom
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

define( 'EDITORIALOS_NEWSROOM_VERSION', '1.0.3' );
define( 'EDITORIALOS_NEWSROOM_DB_VERSION', 6 ); // 6: market history table
define( 'EDITORIALOS_NEWSROOM_FILE', __FILE__ );
define( 'EDITORIALOS_NEWSROOM_DIR', plugin_dir_path( __FILE__ ) );
define( 'EDITORIALOS_NEWSROOM_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( ! str_starts_with( $class, 'EditorialOS\\Newsroom\\' ) ) {
			return;
		}
		$rel  = substr( $class, strlen( 'EditorialOS\\Newsroom\\' ) );
		$part = explode( '\\', $rel );
		$name = array_pop( $part );
		$dir  = $part ? strtolower( implode( '/', $part ) ) . '/' : '';
		$file = EDITORIALOS_NEWSROOM_DIR . 'includes/' . $dir . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'EditorialOS\\Newsroom\\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'EditorialOS\\Newsroom\\Install', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'EditorialOS\\Newsroom\\Plugin', 'boot' ) );

if ( ! function_exists( 'editorialos_newsroom' ) ) {
	/**
	 * Helper for themes: is the engine loaded?
	 *
	 * Guarded because the Sumcoders Gazette theme declares a stub of the same name when the plugin is not
	 * active: activating the plugin while the theme is already active loads this file after the
	 * theme (a fatal "Cannot redeclare" without the guard). On every later request plugins load
	 * first, so this definition is the one in use.
	 */
	function editorialos_newsroom() {
		return EditorialOS\Newsroom\Plugin::instance();
	}
}
