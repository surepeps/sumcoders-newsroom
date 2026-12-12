<?php
/**
 * One e-paper edition: the PDF in the browser's own viewer, with a download link.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

use EditorialOS\Newsroom\Hubs;

get_header();
while ( have_posts() ) :
	the_post();
	$editorialos_id   = get_the_ID();
	$editorialos_date = (string) get_post_meta( $editorialos_id, '_editorialos_ep_date', true );
	$editorialos_ok   = Hubs::can_read( $editorialos_id );
	$editorialos_file = Hubs::file_path( $editorialos_id );
	$editorialos_prev = get_adjacent_post( false, '', true );
	$editorialos_next = get_adjacent_post( false, '', false );
	?>
	<article class="fn-wrap fn-section fn-ep">
		<header class="fn-ep__head">
			<p class="fn-kicker"><a href="<?php echo esc_url( get_post_type_archive_link( Hubs::CPT ) ); ?>"><?php esc_html_e( 'E-paper', 'sumcoders-newsroom' ); ?></a></p>
			<h1 class="fn-article__title"><?php the_title(); ?></h1>
			<?php if ( $editorialos_date ) : ?>
				<p class="fn-muted"><time datetime="<?php echo esc_attr( $editorialos_date ); ?>"><?php echo esc_html( wp_date( 'l j F Y', strtotime( $editorialos_date . ' 12:00' ) ) ); ?></time></p>
			<?php endif; ?>
		</header>
		<?php if ( ! $editorialos_file ) : ?>
			<p class="fn-empty-state"><?php esc_html_e( 'This edition’s file is not available.', 'sumcoders-newsroom' ); ?></p>
		<?php elseif ( ! $editorialos_ok ) : ?>
			<div class="fn-ep__gate">
				<?php
				if ( has_post_thumbnail() ) {
					the_post_thumbnail( 'medium_large', array( 'class' => 'fn-ep__gate-cover', 'alt' => '' ) );
				}
				?>
				<div>
					<h2><?php esc_html_e( 'This edition is for subscribers', 'sumcoders-newsroom' ); ?></h2>
					<p><?php esc_html_e( 'Subscribe to read every page of the paper, or sign in if you already have a subscription.', 'sumcoders-newsroom' ); ?></p>
					<p><a class="fn-btn fn-btn--accent" href="<?php echo esc_url( Hubs::subscribe_url() ); ?>"><?php esc_html_e( 'Subscribe', 'sumcoders-newsroom' ); ?></a>
					<?php if ( ! is_user_logged_in() ) : ?>
						<a class="fn-btn" href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>"><?php esc_html_e( 'Sign in', 'sumcoders-newsroom' ); ?></a>
					<?php endif; ?></p>
				</div>
			</div>
		<?php else : ?>
			<p class="fn-ep__tools">
				<a class="fn-btn" href="<?php echo esc_url( Hubs::file_url( $editorialos_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open full screen', 'sumcoders-newsroom' ); ?></a>
				<a class="fn-btn" href="<?php echo esc_url( Hubs::file_url( $editorialos_id, true ) ); ?>"><?php esc_html_e( 'Download PDF', 'sumcoders-newsroom' ); ?></a>
			</p>
			<object class="fn-ep__viewer" data="<?php echo esc_url( Hubs::file_url( $editorialos_id ) ); ?>#view=FitH" type="application/pdf" aria-label="<?php echo esc_attr( get_the_title() ); ?>">
				<p><?php esc_html_e( 'Your browser cannot show the PDF here.', 'sumcoders-newsroom' ); ?> <a href="<?php echo esc_url( Hubs::file_url( $editorialos_id, true ) ); ?>"><?php esc_html_e( 'Download it instead.', 'sumcoders-newsroom' ); ?></a></p>
			</object>
		<?php endif; ?>
		<nav class="fn-ep__nav" aria-label="<?php esc_attr_e( 'Other editions', 'sumcoders-newsroom' ); ?>">
			<?php if ( $editorialos_prev ) : ?>
				<a href="<?php echo esc_url( get_permalink( $editorialos_prev ) ); ?>">← <?php echo esc_html( get_the_title( $editorialos_prev ) ); ?></a>
			<?php endif; ?>
			<?php if ( $editorialos_next ) : ?>
				<a href="<?php echo esc_url( get_permalink( $editorialos_next ) ); ?>"><?php echo esc_html( get_the_title( $editorialos_next ) ); ?> →</a>
			<?php endif; ?>
		</nav>
	</article>
	<?php
endwhile;
get_footer();
