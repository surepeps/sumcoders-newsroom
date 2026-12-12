<?php
/**
 * /markets/: ticker, movers, group tabs with charts, currency converter, latest reports, city notices.
 * A theme can replace this file with editorialos/markets-page.php.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

use EditorialOS\Newsroom\Market;
use EditorialOS\Newsroom\Markets;

get_header();
$editorialos_data    = Market::data();
$editorialos_groups  = array();
foreach ( Market::GROUPS as $editorialos_g => $editorialos_label ) {
	if ( 'city' !== $editorialos_g && Market::items( $editorialos_g ) ) {
		$editorialos_groups[ $editorialos_g ] = $editorialos_label;
	}
}
$editorialos_city    = Market::items( 'city' );
$editorialos_reports = get_posts( array( 'post_type' => Markets::CPT, 'posts_per_page' => 6, 'no_found_rows' => true ) );
$editorialos_movers  = Markets::movers_html( 4 );
$editorialos_conv    = Markets::converter_html();
?>
<div class="fnm-page fnm" data-fnm>
	<header class="fnm-hero">
		<div class="fn-wrap">
			<p class="fnm-kicker"><?php esc_html_e( 'Markets', 'sumcoders-newsroom' ); ?></p>
			<h1 class="fnm-title"><?php esc_html_e( 'Markets today', 'sumcoders-newsroom' ); ?></h1>
			<p class="fnm-sub">
				<?php
				if ( $editorialos_data['updated'] ) {
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Updated %s', 'sumcoders-newsroom' ), wp_date( 'l j F, H:i', (int) $editorialos_data['updated'] ) ) );
				}
				?>
				<span class="fnm-live" data-fnm-live hidden><?php esc_html_e( 'Live', 'sumcoders-newsroom' ); ?></span>
			</p>
		</div>
		<?php if ( $editorialos_data['items'] ) : ?>
			<div class="fnm-ticker" aria-label="<?php esc_attr_e( 'Market ticker', 'sumcoders-newsroom' ); ?>"><div class="fnm-ticker__track">
				<?php
				foreach ( array( 1, 2 ) as $editorialos_pass ) {
					foreach ( Markets::rows() as $editorialos_r ) {
						if ( 'city' === $editorialos_r['group'] ) {
							continue;
						}
						echo '<span class="fnm-ticker__item"' . ( 2 === $editorialos_pass ? ' aria-hidden="true"' : '' ) . '><b>' . esc_html( $editorialos_r['label'] ) . '</b> ' . esc_html( $editorialos_r['value'] ) . ' ' . Markets::chg( $editorialos_r ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- chg() escapes
					}
				}
				?>
			</div></div>
		<?php endif; ?>
	</header>

	<div class="fn-wrap">
		<?php if ( ! $editorialos_data['items'] ) : ?>
			<p class="fnm-empty"><?php esc_html_e( 'Market data will appear here soon.', 'sumcoders-newsroom' ); ?></p>
		<?php else : ?>
			<div class="fnm-grid">
				<div class="fnm-main">
					<?php if ( $editorialos_movers ) : ?>
						<section class="fnm-block"><?php echo $editorialos_movers; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped ?></section>
					<?php endif; ?>
					<?php if ( $editorialos_groups ) : ?>
						<section class="fnm-block">
							<div class="fnm-tabs" role="tablist">
								<?php $editorialos_first = true; foreach ( $editorialos_groups as $editorialos_g => $editorialos_label ) : ?>
									<button type="button" role="tab" class="fnm-tab<?php echo $editorialos_first ? ' is-on' : ''; ?>" aria-selected="<?php echo $editorialos_first ? 'true' : 'false'; ?>" data-fnm-tab="<?php echo esc_attr( $editorialos_g ); ?>"><?php echo esc_html( $editorialos_label ); ?></button>
								<?php $editorialos_first = false; endforeach; ?>
							</div>
							<?php $editorialos_first = true; foreach ( $editorialos_groups as $editorialos_g => $editorialos_label ) : ?>
								<div class="fnm-panel" role="tabpanel" data-fnm-panel="<?php echo esc_attr( $editorialos_g ); ?>"<?php echo $editorialos_first ? '' : ' hidden'; ?>>
									<?php echo Markets::table_html( Markets::rows( $editorialos_g ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped ?>
								</div>
							<?php $editorialos_first = false; endforeach; ?>
							<p class="fnm-hint"><?php esc_html_e( 'Select a row to see its chart.', 'sumcoders-newsroom' ); ?></p>
						</section>
					<?php endif; ?>
				</div>
				<aside class="fnm-side">
					<?php echo $editorialos_conv; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped ?>
					<?php if ( $editorialos_city ) : ?>
						<section class="fnm-city">
							<h3 class="fnm-h3"><?php esc_html_e( 'City now', 'sumcoders-newsroom' ); ?></h3>
							<ul>
								<?php foreach ( $editorialos_city as $editorialos_i ) : ?>
									<li class="fnm--<?php echo esc_attr( $editorialos_i['dir'] ); ?>"><span><?php echo esc_html( $editorialos_i['label'] ); ?></span><strong><?php echo esc_html( $editorialos_i['value'] ); ?></strong><?php echo $editorialos_i['note'] ? '<small>' . esc_html( $editorialos_i['note'] ) . '</small>' : ''; ?></li>
								<?php endforeach; ?>
							</ul>
						</section>
					<?php endif; ?>
				</aside>
			</div>
		<?php endif; ?>

		<?php if ( $editorialos_reports ) : ?>
			<section class="fnm-block">
				<div class="fnm-head"><h2 class="fnm-h2"><?php esc_html_e( 'Market reports', 'sumcoders-newsroom' ); ?></h2><a href="<?php echo esc_url( get_post_type_archive_link( Markets::CPT ) ); ?>"><?php esc_html_e( 'All reports', 'sumcoders-newsroom' ); ?> →</a></div>
				<div class="fnm-rgrid">
					<?php
					foreach ( $editorialos_reports as $editorialos_p ) {
						echo Markets::report_card( $editorialos_p ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
					}
					?>
				</div>
			</section>
		<?php endif; ?>
		<p class="fnm-disclaimer"><?php esc_html_e( 'Figures are for information only and may be delayed. They are not investment advice.', 'sumcoders-newsroom' ); ?></p>
	</div>
</div>
<?php
get_footer();
