<?php
/**
 * Market reports archive: outlook filters and report cards. Theme override: editorialos/market-reports-archive.php.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

use EditorialOS\Newsroom\Market;
use EditorialOS\Newsroom\Markets;

get_header();
?>
<div class="fnm-page fnm" data-fnm>
	<header class="fnm-hero">
		<div class="fn-wrap">
			<p class="fnm-kicker"><a href="<?php echo esc_url( Markets::url() ); ?>"><?php esc_html_e( 'Markets', 'sumcoders-newsroom' ); ?></a></p>
			<h1 class="fnm-title"><?php esc_html_e( 'Market reports', 'sumcoders-newsroom' ); ?></h1>
			<p class="fnm-sub"><?php esc_html_e( 'Daily analysis of currencies, stocks, commodities and rates.', 'sumcoders-newsroom' ); ?></p>
		</div>
		<?php if ( Market::items() ) : ?>
			<div class="fn-wrap"><?php echo Markets::movers_html( 3 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
		<?php endif; ?>
	</header>
	<div class="fn-wrap">
		<?php if ( have_posts() ) : ?>
			<div class="fnm-filters" role="group" aria-label="<?php esc_attr_e( 'Filter by outlook', 'sumcoders-newsroom' ); ?>">
				<button type="button" class="fnm-chip is-on" data-fnm-filter=""><?php esc_html_e( 'All', 'sumcoders-newsroom' ); ?></button>
				<?php foreach ( array_keys( Markets::OUTLOOKS ) as $editorialos_o ) : ?>
					<button type="button" class="fnm-chip" data-fnm-filter="<?php echo esc_attr( $editorialos_o ); ?>"><?php echo esc_html( Markets::outlook_label( $editorialos_o ) ); ?></button>
				<?php endforeach; ?>
			</div>
			<div class="fnm-rgrid">
				<?php
				while ( have_posts() ) {
					the_post();
					echo Markets::report_card( get_post() ); // phpcs:ignore WordPress.Security.EscapeOutput
				}
				?>
			</div>
			<nav class="fnm-pager"><?php echo wp_kses_post( (string) get_previous_posts_link( __( '← Newer reports', 'sumcoders-newsroom' ) ) ) . wp_kses_post( (string) get_next_posts_link( __( 'Older reports →', 'sumcoders-newsroom' ) ) ); ?></nav>
		<?php else : ?>
			<p class="fnm-empty"><?php esc_html_e( 'No market reports yet.', 'sumcoders-newsroom' ); ?></p>
		<?php endif; ?>
	</div>
</div>
<?php
get_footer();
