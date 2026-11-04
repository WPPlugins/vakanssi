<?php
/**
 * Branded single job template (the job detail page).
 *
 * Renders one job inside the active theme's header/footer, but owns the main
 * content area — a clean title + the job body (facts, apply CTA, related roles,
 * and the "back to all positions" link are appended to the content by
 * {@see \Vakanssi\Modules\Jobs\JobDetails}). Deliberately renders no sidebar,
 * comments, or post navigation, so a job never reads as a blog post.
 *
 * Selected by {@see \Vakanssi\Modules\Jobs\SingleJobTemplate} when the
 * "Page layout" setting is "Vakanssi layout" (the default). A theme may override
 * it by copying this file to `your-theme/vakanssi/single-vakanssi_job.php`
 * (or by providing a `single-vakanssi_job.php` in the theme root).
 *
 * @package Vakanssi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Prints the theme's header and hands back what it printed, so the wrapper
// below can avoid nesting a second <main> inside one the theme already opened.
// See Vakanssi\Support\ThemeShell.
$vakanssi_header = \Vakanssi\Support\ThemeShell::render_header();

// An Elementor Pro Theme Builder single template with a matching condition
// owns this surface (Elementor's documented theme-location contract); the
// Vakanssi layout below is the fallback when none matches. Mirrors the same
// handoff in archive-jobs.php -- without it, forcing this PHP template via the
// `single_template` filter starves a matching Theme Builder Single, because a
// location-aware theme (e.g. Hello Elementor) leaves template_include alone and
// waits for the template itself to call elementor_theme_do_location( 'single' ).
if ( function_exists( 'elementor_theme_do_location' ) && elementor_theme_do_location( 'single' ) ) {
	get_footer();
	return;
}

$vakanssi_tag = \Vakanssi\Support\ThemeShell::content_tag( $vakanssi_header );
?>
<<?php echo tag_escape( $vakanssi_tag ); ?> id="vakanssi-single-job" class="<?php echo esc_attr( trim( 'vakanssi-single-job ' . \Vakanssi\Support\ThemeShell::column_classes( 'main' ) ) ); ?>">
	<?php
	while ( have_posts() ) :
		the_post();
		?>
		<article <?php post_class( trim( 'vakanssi-single-job__article ' . \Vakanssi\Support\ThemeShell::column_classes( 'article' ) ) ); ?>>
			<header class="vakanssi-single-job__header entry-content">
				<?php the_title( '<h1 class="vakanssi-single-job__title">', '</h1>' ); ?>
			</header>

			<?php /* No featured image: a job posting is a document, not an article, and a decorative photo above the role pushes the details and the apply CTA below the fold for nothing. The post type no longer supports thumbnails either, so the editor does not offer the panel. See JobPostType::register(). */ ?>
			<div class="vakanssi-single-job__body entry-content">
				<?php the_content(); ?>
			</div>
		</article>
		<?php
	endwhile;
	?>
</<?php echo tag_escape( $vakanssi_tag ); ?>>
<?php
get_footer();
