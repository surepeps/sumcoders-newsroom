<?php
/**
 * E-paper archive (/epaper/): edition covers, newest first, with a month jump.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

use EditorialOS\Newsroom\Hubs;

$editorialos_months = Hubs::months();
$editorialos_month  = (string) get_query_var( 'ep_month' );

get_header();
?>
<header class="fn-archive-head">
	<div class="fn-wrap">
		<p class="fn-kicker"><?php esc_html_e( 'Print edition', 'sumcoders-newsroom' ); ?></p>
		<h1 class="fn-archive-head__title"><?php esc_html_e( 'E-paper', 'sumcoders-newsroom' ); ?></h1>
		<div class="fn-archive-head__desc"><p><?php esc_html_e( 'Every page of the printed paper, as it appeared on the day.', 'sumcoders-newsroom' ); ?></p></div>
		<?php if ( count( $editorialos_months ) > 1 ) : ?>
			<form class="fn-ep-jump" method="get" action="<?php echo esc_url( get_post_type_archive_link( Hubs::CPT ) ); ?>">
				<label for="fn-ep-month"><?php esc_html_e( 'Jump to', 'sumcoders-newsroom' ); ?></label>
				<select id="fn-ep-month" name="ep_month" onchange="this.form.submit()">
					<option value=""><?php esc_html_e( 'Latest editions', 'sumcoders-newsroom' ); ?></option>
					<?php foreach ( $editorialos_months as $editorialos_k => $editorialos_label ) : ?>
						<option value="<?php echo esc_attr( $editorialos_k ); ?>" <?php selected( $editorialos_month, $editorialos_k ); ?>><?php echo esc_html( $editorialos_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<noscript><button class="fn-btn"><?php esc_html_e( 'Go', 'sumcoders-newsroom' ); ?></button></noscript>
			</form>
		<?php endif; ?>
	</div>
</header>

<div class="fn-wrap fn-section">
	<?php if ( have_posts() ) : ?>
		<ul class="fn-ep-grid">
			<?php
			while ( have_posts() ) :
				the_post();
				$editorialos_date = (string) get_post_meta( get_the_ID(), '_editorialos_ep_date', true );
				?>
				<li class="fn-ep-card">
					<a href="<?php the_permalink(); ?>">
						<span class="fn-ep-card__cover">
							<?php
							if ( has_post_thumbnail() ) {
								the_post_thumbnail( 'medium_large', array( 'loading' => 'lazy', 'alt' => '' ) );
							} else {
								echo '<span class="fn-ep-card__blank" aria-hidden="true">PDF</span>';
							}
							?>
							<?php if ( Hubs::is_premium( get_the_ID() ) ) : ?>
								<span class="fn-badge fn-ep-card__lock"><?php esc_html_e( 'Subscribers', 'sumcoders-newsroom' ); ?></span>
							<?php endif; ?>
						</span>
						<span class="fn-ep-card__date"><?php echo esc_html( $editorialos_date ? wp_date( 'D j M Y', strtotime( $editorialos_date . ' 12:00' ) ) : get_the_title() ); ?></span>
					</a>
				</li>
			<?php endwhile; ?>
		</ul>
		<?php
		if ( function_exists( 'editorialos_pagination' ) ) {
			editorialos_pagination();
		} else {
			the_posts_pagination();
		}
		?>
	<?php else : ?>
		<div class="fn-empty-state"><h2><?php esc_html_e( 'No editions here yet', 'sumcoders-newsroom' ); ?></h2></div>
	<?php endif; ?>
</div>
<?php
get_footer();
