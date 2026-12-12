<?php
/**
 * "Today in 60 seconds": briefs grouped by day, category filters, swipe mode and listen-to-all.
 * A theme can replace this file with editorialos/briefs-archive.php.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

use EditorialOS\Newsroom\Briefs;

get_header();
$editorialos_cards = array();
while ( have_posts() ) {
	the_post();
	$editorialos_cards[] = Briefs::card( get_post() );
}
$editorialos_today = array_values( array_filter( $editorialos_cards, static fn( $editorialos_c ) => wp_date( 'Y-m-d', (int) $editorialos_c['time'] ) === wp_date( 'Y-m-d' ) ) );
$editorialos_cats  = array();
foreach ( $editorialos_cards as $editorialos_c ) {
	if ( $editorialos_c['cat_slug'] ) {
		$editorialos_cats[ $editorialos_c['cat_slug'] ] = $editorialos_c['cat'];
	}
}
$editorialos_mins = max( 1, (int) ceil( array_sum( array_map( static fn( $editorialos_c ) => $editorialos_c['secs'], $editorialos_today ? $editorialos_today : array_slice( $editorialos_cards, 0, 8 ) ) ) / 60 ) );
?>
<div class="fnb-page">
	<header class="fnb-hero">
		<div class="fn-wrap">
			<p class="fnb-hero__kicker"><?php esc_html_e( '60-second briefs', 'sumcoders-newsroom' ); ?></p>
			<h1 class="fnb-hero__title"><?php echo $editorialos_today ? esc_html__( 'Today in 60 seconds', 'sumcoders-newsroom' ) : esc_html__( 'The latest in 60 seconds', 'sumcoders-newsroom' ); ?></h1>
			<p class="fnb-hero__sub">
				<?php
				echo esc_html( wp_date( 'l, j F Y' ) ) . ' · ';
				/* translators: 1: number of briefs, 2: minutes */
				echo esc_html( sprintf( _n( '%1$d brief, catch up in %2$d min', '%1$d briefs, catch up in %2$d min', $editorialos_today ? count( $editorialos_today ) : min( 8, count( $editorialos_cards ) ), 'sumcoders-newsroom' ), $editorialos_today ? count( $editorialos_today ) : min( 8, count( $editorialos_cards ) ), $editorialos_mins ) );
				?>
				<span class="fnb-hero__new" data-fnb-newcount hidden></span>
			</p>
			<?php if ( $editorialos_cards ) : ?>
				<div class="fnb-bar">
					<button type="button" class="fnb-btn fnb-btn--accent" data-fnb-swipe><?php esc_html_e( 'Swipe through', 'sumcoders-newsroom' ); ?></button>
					<button type="button" class="fnb-btn" data-fnb-playall><?php esc_html_e( 'Listen to all', 'sumcoders-newsroom' ); ?></button>
				</div>
			<?php endif; ?>
		</div>
	</header>
	<div class="fn-wrap fnb" data-fnb>
		<?php if ( ! $editorialos_cards ) : ?>
			<p class="fnb-empty"><?php esc_html_e( 'No briefs yet. Check back soon.', 'sumcoders-newsroom' ); ?></p>
		<?php else : ?>
			<?php if ( count( $editorialos_cats ) > 1 ) : ?>
				<div class="fnb-filters" role="group" aria-label="<?php esc_attr_e( 'Filter by section', 'sumcoders-newsroom' ); ?>">
					<button type="button" class="fnb-chip is-on" data-fnb-filter=""><?php esc_html_e( 'All', 'sumcoders-newsroom' ); ?></button>
					<?php foreach ( $editorialos_cats as $editorialos_slug => $editorialos_name ) : ?>
						<button type="button" class="fnb-chip" data-fnb-filter="<?php echo esc_attr( $editorialos_slug ); ?>"><?php echo esc_html( $editorialos_name ); ?></button>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
			<div class="fnb-list fnb--timeline">
				<?php
				$editorialos_day = '';
				foreach ( $editorialos_cards as $editorialos_c ) {
					$editorialos_d = wp_date( 'Y-m-d', (int) $editorialos_c['time'] );
					if ( $editorialos_d !== $editorialos_day ) {
						if ( '' !== $editorialos_day ) {
							echo '</section>';
						}
						$editorialos_day = $editorialos_d;
						echo '<section class="fnb-day"><h2 class="fnb-day__title">' . esc_html( Briefs::day_label( (int) $editorialos_c['time'] ) ) . '</h2>';
					}
					echo Briefs::render_card( $editorialos_c ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in render_card
				}
				echo '</section>';
				?>
			</div>
			<?php echo Briefs::json( $editorialos_cards ); // phpcs:ignore WordPress.Security.EscapeOutput -- JSON with HEX_TAG ?>
			<nav class="fnb-pager">
				<?php
				echo wp_kses_post( (string) get_previous_posts_link( __( '← Newer briefs', 'sumcoders-newsroom' ) ) );
				echo wp_kses_post( (string) get_next_posts_link( __( 'Older briefs →', 'sumcoders-newsroom' ) ) );
				?>
			</nav>
		<?php endif; ?>
	</div>
</div>
<?php
get_footer();
