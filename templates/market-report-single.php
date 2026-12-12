<?php
/**
 * One market report: outlook, key takeaways, key figures of its day, the report, live board.
 * A theme can replace this file with editorialos/market-report-single.php.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

use EditorialOS\Newsroom\Content;
use EditorialOS\Newsroom\Market;
use EditorialOS\Newsroom\Markets;

get_header();
while ( have_posts() ) :
	the_post();
	$editorialos_r    = Markets::report( get_the_ID() );
	$editorialos_sub  = Content::meta( get_the_ID(), 'subtitle' );
	$editorialos_sub  = $editorialos_sub ? $editorialos_sub : ( has_excerpt() ? get_the_excerpt() : '' );
	$editorialos_more = array_slice( wp_list_filter( get_posts( array( 'post_type' => Markets::CPT, 'posts_per_page' => 5, 'no_found_rows' => true ) ), array( 'ID' => get_the_ID() ), 'NOT' ), 0, 4 );
	?>
	<div class="fnm-page fnm fnm-report" data-fnm>
		<header class="fnm-hero fnm-hero--report">
			<div class="fn-wrap">
				<p class="fnm-kicker"><a href="<?php echo esc_url( get_post_type_archive_link( Markets::CPT ) ); ?>"><?php esc_html_e( 'Market report', 'sumcoders-newsroom' ); ?></a>
					<?php if ( $editorialos_r['outlook'] ) : ?>
						<span class="fnm-badge fnm-badge--<?php echo esc_attr( $editorialos_r['outlook'] ); ?>"><?php echo esc_html( Markets::outlook_label( $editorialos_r['outlook'] ) ); ?></span>
					<?php endif; ?>
				</p>
				<h1 class="fnm-title fnm-title--report"><?php the_title(); ?></h1>
				<?php if ( $editorialos_sub ) : ?>
					<p class="fnm-dek"><?php echo esc_html( $editorialos_sub ); ?></p>
				<?php endif; ?>
				<p class="fnm-sub"><?php echo esc_html( get_the_author() ); ?> · <time datetime="<?php echo esc_attr( get_the_date( 'c' ) ); ?>"><?php echo esc_html( get_the_date( 'l j F Y, H:i' ) ); ?></time></p>
			</div>
		</header>
		<div class="fn-wrap fnm-grid">
			<article class="fnm-main">
				<?php if ( $editorialos_r['takeaways'] ) : ?>
					<section class="fnm-take">
						<h2 class="fnm-h3"><?php esc_html_e( 'Key takeaways', 'sumcoders-newsroom' ); ?></h2>
						<ul><?php foreach ( $editorialos_r['takeaways'] as $editorialos_t ) : ?><li><?php echo esc_html( $editorialos_t ); ?></li><?php endforeach; ?></ul>
					</section>
				<?php endif; ?>
				<?php echo Markets::figures_html( get_the_ID() ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped ?>
				<?php if ( has_post_thumbnail() ) : ?>
					<figure class="fnm-report__img"><?php the_post_thumbnail( 'large' ); ?><?php echo get_the_post_thumbnail_caption() ? '<figcaption>' . esc_html( get_the_post_thumbnail_caption() ) . '</figcaption>' : ''; ?></figure>
				<?php endif; ?>
				<div class="entry-content fnm-report__body"><?php the_content(); ?></div>
				<p class="fnm-disclaimer"><?php esc_html_e( 'This report is for information only and is not investment advice.', 'sumcoders-newsroom' ); ?></p>
			</article>
			<aside class="fnm-side">
				<?php if ( Market::items() ) : ?>
					<section class="fnm-block fnm-live-board">
						<div class="fnm-head"><h3 class="fnm-h3"><?php esc_html_e( 'Markets now', 'sumcoders-newsroom' ); ?></h3><a href="<?php echo esc_url( Markets::url() ); ?>"><?php esc_html_e( 'All markets', 'sumcoders-newsroom' ); ?> →</a></div>
						<?php echo Markets::table_html( array_slice( array_values( array_filter( Markets::rows(), static fn( $r ) => 'city' !== $r['group'] ) ), 0, 8 ), false ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					</section>
				<?php endif; ?>
				<?php if ( $editorialos_more ) : ?>
					<section class="fnm-block">
						<h3 class="fnm-h3"><?php esc_html_e( 'More reports', 'sumcoders-newsroom' ); ?></h3>
						<div class="fnm-rlist">
							<?php
							foreach ( $editorialos_more as $editorialos_p ) {
								echo Markets::report_card( $editorialos_p ); // phpcs:ignore WordPress.Security.EscapeOutput
							}
							?>
						</div>
					</section>
				<?php endif; ?>
			</aside>
		</div>
	</div>
	<?php
endwhile;
get_footer();
