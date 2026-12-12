<?php
/**
 * /corrections/ — every correction and update, newest first. Uses the active theme's header and footer.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

$editorialos_page   = max( 1, (int) get_query_var( 'paged' ) );
$editorialos_policy = (string) \EditorialOS\Newsroom\Settings::get( 'corrections_policy', '' );
$editorialos_email  = sanitize_email( (string) \EditorialOS\Newsroom\Settings::get( 'corrections_email', '' ) );

get_header();
?>
<header class="fn-archive-head">
	<div class="fn-wrap">
		<p class="fn-kicker"><?php esc_html_e( 'Standards', 'sumcoders-newsroom' ); ?></p>
		<h1 class="fn-archive-head__title"><?php esc_html_e( 'Corrections', 'sumcoders-newsroom' ); ?></h1>
		<?php if ( $editorialos_policy ) : ?>
			<div class="fn-archive-head__desc"><p><?php echo esc_html( $editorialos_policy ); ?></p></div>
		<?php endif; ?>
		<?php if ( $editorialos_email ) : ?>
			<p class="fn-trust-log__report">
				<?php
				/* translators: %s: email link */
				printf( esc_html__( 'Spotted an error? Tell us at %s.', 'sumcoders-newsroom' ), '<a href="mailto:' . esc_attr( antispambot( $editorialos_email ) ) . '">' . esc_html( antispambot( $editorialos_email ) ) . '</a>' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped parts
				?>
			</p>
		<?php endif; ?>
	</div>
</header>
<div class="fn-wrap fn-wrap--article fn-section">
	<?php echo \EditorialOS\Newsroom\Trust::list_html( 20, $editorialos_page ); // phpcs:ignore WordPress.Security.EscapeOutput -- built with esc_* in Trust::list_html ?>
</div>
<?php
get_footer();
