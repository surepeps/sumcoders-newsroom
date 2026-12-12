<?php
/**
 * Video and podcast hubs (/video/, /podcasts/), rendered inside the active theme's header and footer.
 *
 * @package EditorialOS\Newsroom
 */

defined( 'ABSPATH' ) || exit;

use EditorialOS\Newsroom\Hubs;
use EditorialOS\Newsroom\Settings;

$editorialos_hub   = (string) get_query_var( 'editorialos_hub' );
$editorialos_pod   = 'podcasts' === $editorialos_hub;
$editorialos_paged = max( 1, (int) get_query_var( 'paged' ) );
$editorialos_card  = function_exists( 'editorialos_card' );

get_header();
?>
<header class="fn-archive-head fn-hub-head fn-hub-head--<?php echo esc_attr( $editorialos_hub ); ?>">
	<div class="fn-wrap">
		<p class="fn-kicker"><?php echo esc_html( $editorialos_pod ? __( 'Listen', 'sumcoders-newsroom' ) : __( 'Watch', 'sumcoders-newsroom' ) ); ?></p>
		<h1 class="fn-archive-head__title"><?php echo esc_html( (string) Settings::get( $editorialos_pod ? 'hub_podcast_title' : 'hub_video_title', '' ) ); ?></h1>
		<?php
		$editorialos_intro = (string) Settings::get( $editorialos_pod ? 'hub_podcast_intro' : 'hub_video_intro', '' );
		if ( $editorialos_intro ) {
			echo '<div class="fn-archive-head__desc"><p>' . esc_html( $editorialos_intro ) . '</p></div>';
		}
		if ( $editorialos_pod ) {
			echo '<p class="fn-hub-subscribe"><a class="fn-btn" href="' . esc_url( Hubs::feed_url() ) . '">' . esc_html__( 'Podcast RSS feed', 'sumcoders-newsroom' ) . '</a> <button type="button" class="fn-btn" data-copy="' . esc_attr( Hubs::feed_url() ) . '">' . esc_html__( 'Copy feed link for your app', 'sumcoders-newsroom' ) . '</button></p>';
		}
		?>
	</div>
</header>

<div class="fn-wrap fn-section fn-hub">
	<?php if ( have_posts() ) : ?>
		<?php if ( $editorialos_pod ) : ?>
			<ol class="fn-hub-pods">
				<?php
				while ( have_posts() ) :
					the_post();
					$editorialos_audio = Hubs::audio( get_the_ID() );
					$editorialos_len   = (string) \EditorialOS\Newsroom\Content::meta( get_the_ID(), 'audio_length' );
					?>
					<li class="fn-hub-pod">
						<?php if ( has_post_thumbnail() ) : ?>
							<a class="fn-hub-pod__img" href="<?php the_permalink(); ?>" tabindex="-1" aria-hidden="true"><?php the_post_thumbnail( 'fn-square', array( 'loading' => 'lazy', 'alt' => '' ) ); ?></a>
						<?php endif; ?>
						<div class="fn-hub-pod__body">
							<h2 class="fn-hub-pod__title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
							<p class="fn-hub-pod__meta"><time datetime="<?php echo esc_attr( get_post_time( 'c', true ) ); ?>"><?php echo esc_html( get_the_date() ); ?></time><?php echo $editorialos_len ? ' · ' . esc_html( $editorialos_len ) : ''; ?></p>
							<?php if ( $editorialos_audio ) : ?>
								<audio controls preload="none" src="<?php echo esc_url( $editorialos_audio ); ?>"></audio>
							<?php endif; ?>
						</div>
					</li>
				<?php endwhile; ?>
			</ol>
		<?php else : ?>
			<?php
			if ( 1 === $editorialos_paged ) {
				the_post();
				echo '<div class="fn-hub-lead">';
				if ( $editorialos_card ) {
					editorialos_card( get_post(), array( 'variant' => 'lead', 'level' => 'h2', 'excerpt' => true, 'size' => 'fn-wide', 'byline' => true ) );
				} else {
					echo '<h2><a href="' . esc_url( get_permalink() ) . '">' . esc_html( get_the_title() ) . '</a></h2>';
				}
				echo '</div>';
			}
			?>
			<div class="fn-grid fn-grid--3 fn-hub-grid">
				<?php
				while ( have_posts() ) :
					the_post();
					if ( $editorialos_card ) {
						editorialos_card( get_post(), array( 'variant' => 'card', 'level' => 'h2', 'byline' => false ) );
					} else {
						echo '<h2><a href="' . esc_url( get_permalink() ) . '">' . esc_html( get_the_title() ) . '</a></h2>';
					}
				endwhile;
				?>
			</div>
		<?php endif; ?>
		<?php
		if ( function_exists( 'editorialos_pagination' ) ) {
			editorialos_pagination();
		} else {
			the_posts_pagination();
		}
		?>
	<?php else : ?>
		<div class="fn-empty-state">
			<h2><?php echo esc_html( $editorialos_pod ? __( 'No audio yet', 'sumcoders-newsroom' ) : __( 'No videos yet', 'sumcoders-newsroom' ) ); ?></h2>
			<p><?php esc_html_e( 'Check back soon.', 'sumcoders-newsroom' ); ?></p>
		</div>
	<?php endif; ?>
</div>
<?php
get_footer();
