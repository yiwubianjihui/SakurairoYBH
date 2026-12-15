<?php
/**
 * The template for displaying all single posts.
 *
 * @link https://developer.wordpress.org/themes/basics/template-hierarchy/#single-post
 *
 * @package Sakurairo
 */

get_header(); ?>
	<div id="primary" class="content-area">
		<main id="main" class="site-main ybh-reader" role="main">
		<?php if ( have_posts() ) : while ( have_posts() ) : the_post(); ?>
			<div class="fx-reading" data-ybh-reading hidden>
				<span class="fx-reading-time" data-reading-time="<?php echo esc_attr(ybh_t('约 %d 分钟阅读')); ?>"></span>
				<button class="btn fx-reading-size" type="button" aria-pressed="false"><?php ybh_e('大字阅读'); ?></button>
			</div>
			<?php get_template_part( 'tpl/content', 'single' ); ?>
			<?php get_template_part('layouts/sidebox'); ?>
			<?php get_template_part('layouts/post', 'nextprev'); ?>
		<?php endwhile; endif; ?>
		</main><!-- #main -->
	</div><!-- #primary -->
<?php
get_footer();
?>
