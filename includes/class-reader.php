<?php
/**
 * Reader tools on stories: listen (browser text-to-speech), text size, and a WhatsApp channel call-to-action.
 * Dark mode, reading progress and reading time live in the theme already.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Reader {

	public static function init() {
		add_filter( 'editorialos_settings_schema', array( __CLASS__, 'schema' ) );
		add_filter( 'editorialos_settings_tabs', static fn( $t ) => $t + array( 'reader' => 'Reader tools' ) );
		add_action( 'editorialos_article_tools', array( __CLASS__, 'tools' ), 10 );
		add_action( 'editorialos_article_after_body', array( __CLASS__, 'whatsapp' ), 30 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function schema( $s ) {
		return $s + array(
			'reader_listen'   => array( 'bool', true, 'reader', '“Listen” button: the reader’s browser reads the story aloud (no audio files or services needed)' ),
			'reader_textsize' => array( 'bool', true, 'reader', 'Text size buttons (A− / A+) on stories' ),
			'reader_wa_cta'   => array( 'bool', true, 'reader', 'Box under stories inviting readers to follow the WhatsApp channel (needs the WhatsApp channel URL under Settings › Social)' ),
			'reader_wa_text'  => array( 'text', 'Get our top stories on WhatsApp — follow our channel.', 'reader', 'WhatsApp box text' ),
		);
	}

	private static function is_story() {
		return is_singular( Content::story_types() );
	}

	public static function assets() {
		if ( ! self::is_story() ) {
			return;
		}
		wp_enqueue_style( 'editorialos-reader', EDITORIALOS_NEWSROOM_URL . 'assets/front/reader.css', array(), EDITORIALOS_NEWSROOM_VERSION );
		wp_enqueue_script( 'editorialos-reader', EDITORIALOS_NEWSROOM_URL . 'assets/front/reader.js', array(), EDITORIALOS_NEWSROOM_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
		wp_localize_script(
			'editorialos-reader',
			'EditorialOSReader',
			array(
				'lang' => str_replace( '_', '-', get_locale() ),
				'i18n' => array(
					'listen' => __( 'Listen', 'sumcoders-newsroom' ),
					'pause'  => __( 'Pause', 'sumcoders-newsroom' ),
					'resume' => __( 'Resume', 'sumcoders-newsroom' ),
					'stop'   => __( 'Stop', 'sumcoders-newsroom' ),
					'speed'  => __( 'Reading speed', 'sumcoders-newsroom' ),
				),
			)
		);
	}

	public static function tools( $id ) {
		if ( ! in_array( get_post_type( $id ), Content::story_types(), true ) ) {
			return;
		}
		$listen = Settings::get( 'reader_listen', true );
		$size   = Settings::get( 'reader_textsize', true );
		if ( ! $listen && ! $size ) {
			return;
		}
		echo '<div class="fn-reader" data-fn-reader>';
		if ( $listen ) {
			echo '<div class="fn-reader-listen" data-fn-listen hidden>';
			echo '<button type="button" class="fn-reader-btn" data-fn-listen-play aria-pressed="false"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 5 6 9H2v6h4l5 4V5z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14"/></svg><span data-fn-listen-label>' . esc_html__( 'Listen', 'sumcoders-newsroom' ) . '</span></button>';
			echo '<button type="button" class="fn-reader-btn" data-fn-listen-stop hidden><span>' . esc_html__( 'Stop', 'sumcoders-newsroom' ) . '</span></button>';
			echo '<label class="fn-reader-speed"><span class="screen-reader-text">' . esc_html__( 'Reading speed', 'sumcoders-newsroom' ) . '</span><select data-fn-listen-rate>';
			foreach ( array( '0.75', '1', '1.25', '1.5' ) as $r ) {
				printf( '<option value="%1$s"%2$s>%1$s×</option>', esc_attr( $r ), '1' === $r ? ' selected' : '' );
			}
			echo '</select></label></div>';
		}
		if ( $size ) {
			echo '<div class="fn-reader-size" role="group" aria-label="' . esc_attr__( 'Text size', 'sumcoders-newsroom' ) . '">';
			echo '<button type="button" class="fn-reader-btn" data-fn-size="-1" title="' . esc_attr__( 'Smaller text', 'sumcoders-newsroom' ) . '"><span aria-hidden="true">A−</span><span class="screen-reader-text">' . esc_html__( 'Smaller text', 'sumcoders-newsroom' ) . '</span></button>';
			echo '<button type="button" class="fn-reader-btn" data-fn-size="1" title="' . esc_attr__( 'Larger text', 'sumcoders-newsroom' ) . '"><span aria-hidden="true">A+</span><span class="screen-reader-text">' . esc_html__( 'Larger text', 'sumcoders-newsroom' ) . '</span></button>';
			echo '</div>';
		}
		echo '</div>';
	}

	public static function whatsapp( $id ) {
		$channel = (string) Settings::get( 'social_whatsapp', '' );
		if ( ! $channel || ! Settings::get( 'reader_wa_cta', true ) || ! in_array( get_post_type( $id ), Content::story_types(), true ) ) {
			return;
		}
		$msg   = (string) Content::meta( $id, 'social_message' );
		$text  = ( $msg ? $msg : html_entity_decode( get_the_title( $id ), ENT_QUOTES ) ) . ' ' . get_permalink( $id );
		$share = 'https://wa.me/?text=' . rawurlencode( $text );
		echo '<aside class="fn-reader-wa">';
		echo '<span class="fn-reader-wa__icon" aria-hidden="true"><svg width="28" height="28" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.8 11.9 11.9 0 0 0 4.6 4c1.7.7 2.4.8 3.2.7a2.8 2.8 0 0 0 1.8-1.3 2.3 2.3 0 0 0 .2-1.3c-.1-.1-.3-.2-.5-.3z"/></svg></span>';
		echo '<p class="fn-reader-wa__text">' . esc_html( (string) Settings::get( 'reader_wa_text', '' ) ) . '</p>';
		echo '<div class="fn-reader-wa__btns"><a class="fn-btn fn-btn--accent fn-reader-wa__follow" href="' . esc_url( $channel ) . '" target="_blank" rel="noopener">' . esc_html__( 'Follow the channel', 'sumcoders-newsroom' ) . '</a>';
		echo '<a class="fn-btn" href="' . esc_url( $share ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'Send this story on WhatsApp', 'sumcoders-newsroom' ) . '</a></div>';
		echo '</aside>';
	}
}
