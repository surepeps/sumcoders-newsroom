<?php
/**
 * One 60-second brief. A theme can replace this file with editorialos/brief-single.php.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

use EditorialOS\Newsroom\Briefs;

get_header();
while ( have_posts() ) :
	the_post();
	$editorialos_c    = Briefs::card( get_post() );
	$editorialos_prev = get_adjacent_post( false, '', true );
	$editorialos_next = get_adjacent_post( false, '', false );
	$editorialos_more = array_slice( wp_list_filter( get_posts( array( 'post_type' => Briefs::CPT, 'posts_per_page' => 7, 'no_found_rows' => true ) ), array( 'ID' => get_the_ID() ), 'NOT' ), 0, 6 );
	?>
	<div class="fnb-page fnb-single">
		<div class="fn-wrap fnb-single__grid fnb" data-fnb>
			<article class="fnb-single__main" data-fnb-id="<?php the_ID(); ?>">
				<p class="fnb-hero__kicker"><a href="<?php echo esc_url( get_post_type_archive_link( Briefs::CPT ) ); ?>"><?php esc_html_e( '60-second brief', 'sumcoders-newsroom' ); ?></a><?php echo $editorialos_c['cat'] ? ' · ' . esc_html( $editorialos_c['cat'] ) : ''; ?></p>
				<h1 class="fnb-single__title"><?php the_title(); ?></h1>
				<p class="fnb-single__meta">
					<time datetime="<?php echo esc_attr( get_the_date( 'c' ) ); ?>"><?php echo esc_html( get_the_date( 'j F Y, H:i' ) ); ?></time>
					<?php echo $editorialos_c['dateline'] ? ' · ' . esc_html( $editorialos_c['dateline'] ) : ''; ?>
					<?php /* translators: %d: seconds */ echo ' · ' . esc_html( sprintf( __( '%d-second read', 'sumcoders-newsroom' ), $editorialos_c['secs'] ) ); ?>
				</p>
				<?php if ( has_post_thumbnail() ) : ?>
					<figure class="fnb-single__img"><?php the_post_thumbnail( 'large' ); ?></figure>
				<?php endif; ?>
				<?php if ( $editorialos_c['parts'] ) : ?>
					<dl class="fnb-parts fnb-parts--big">
						<?php foreach ( $editorialos_c['parts'] as $editorialos_p ) : ?>
							<div><dt><?php echo esc_html( $editorialos_p[0] ); ?></dt><dd><?php echo esc_html( $editorialos_p[1] ); ?></dd></div>
						<?php endforeach; ?>
					</dl>
				<?php endif; ?>
				<?php if ( '' !== trim( (string) get_the_content() ) ) : ?>
					<div class="fnb-single__content entry-content"><?php the_content(); ?></div>
				<?php endif; ?>
				<div class="fnb-card__tools fnb-single__tools">
					<button type="button" class="fnb-btn" data-fnb-listen><?php esc_html_e( 'Listen', 'sumcoders-newsroom' ); ?></button>
					<button type="button" class="fnb-btn" data-fnb-share data-url="<?php the_permalink(); ?>" data-title="<?php echo esc_attr( $editorialos_c['title'] ); ?>"><?php esc_html_e( 'Share', 'sumcoders-newsroom' ); ?></button>
					<?php if ( $editorialos_c['story'] ) : ?>
						<a class="fnb-btn fnb-btn--accent" href="<?php echo esc_url( $editorialos_c['story']['url'] ); ?>"><?php esc_html_e( 'Read the full story', 'sumcoders-newsroom' ); ?> →</a>
					<?php endif; ?>
				</div>
				<nav class="fnb-single__nav" aria-label="<?php esc_attr_e( 'More briefs', 'sumcoders-newsroom' ); ?>">
					<?php if ( $editorialos_next ) : ?>
						<a href="<?php echo esc_url( get_permalink( $editorialos_next ) ); ?>"><small><?php esc_html_e( 'Newer', 'sumcoders-newsroom' ); ?></small><?php echo esc_html( get_the_title( $editorialos_next ) ); ?></a>
					<?php endif; ?>
					<?php if ( $editorialos_prev ) : ?>
						<a href="<?php echo esc_url( get_permalink( $editorialos_prev ) ); ?>"><small><?php esc_html_e( 'Older', 'sumcoders-newsroom' ); ?></small><?php echo esc_html( get_the_title( $editorialos_prev ) ); ?></a>
					<?php endif; ?>
				</nav>
				</article>
			<?php if ( $editorialos_more ) : ?>
				<aside class="fnb-single__side">
					<h2 class="fnb-day__title"><?php esc_html_e( 'More briefs', 'sumcoders-newsroom' ); ?></h2>
					<div class="fnb-list">
						<?php
						foreach ( $editorialos_more as $editorialos_m ) {
							echo Briefs::render_card( Briefs::card( $editorialos_m ), true ); // phpcs:ignore WordPress.Security.EscapeOutput
						}
						?>
					</div>
					<a class="fnb-btn" href="<?php echo esc_url( get_post_type_archive_link( Briefs::CPT ) ); ?>"><?php esc_html_e( 'All briefs', 'sumcoders-newsroom' ); ?></a>
				</aside>
			<?php endif; ?>
			<?php echo Briefs::json( array_merge( array( $editorialos_c ), array_map( array( Briefs::class, 'card' ), $editorialos_more ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- JSON with HEX_TAG ?>
		</div>
	</div>
	<?php
endwhile;
get_footer();
