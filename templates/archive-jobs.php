<?php
/**
 * Canonical careers archive template (`/jobs/`).
 *
 * Renders the branded job listing inside the active theme's header/footer. Themes
 * may override by providing their own archive-vakanssi_job.php.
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

// An Elementor Pro Theme Builder archive template with a matching condition
// owns this surface (Elementor's documented theme-location contract); the
// Vakanssi listing below is the fallback when none matches.
if ( function_exists( 'elementor_theme_do_location' ) && elementor_theme_do_location( 'archive' ) ) {
	get_footer();
	return;
}

$vakanssi_tag = \Vakanssi\Support\ThemeShell::content_tag( $vakanssi_header );
?>
<<?php echo tag_escape( $vakanssi_tag ); ?> id="vakanssi-careers" class="<?php echo esc_attr( trim( 'vakanssi-careers-archive ' . \Vakanssi\Support\ThemeShell::column_classes( 'main' ) ) ); ?>">
	<?php
	// The content box a known theme pads its page content in (Kadence's card,
	// GeneratePress's inside-article), and `entry-content`, which sets the
	// measure on Twenty Twenty and Twenty-One: the archive's heading and list
	// then start where the careers page's do. See ThemeShell::COLUMN_CLASSES.
	// Only there: any other theme gets the archive's markup as before.
	$vakanssi_content = \Vakanssi\Support\ThemeShell::column_classes( 'main' ) ? trim( 'entry-content ' . \Vakanssi\Support\ThemeShell::column_classes( 'article' ) ) : '';
	if ( '' !== $vakanssi_content ) {
		printf( '<div class="%s">', esc_attr( $vakanssi_content ) );
	}
	?>
	<?php $vakanssi_title = __( 'Open positions', 'vakanssi' ); ?>
	<header class="vakanssi-careers-header">
		<h1><?php echo esc_html( \Vakanssi\Support\FilteredString::of( 'vakanssi/jobs/archive_title', apply_filters( 'vakanssi/jobs/archive_title', $vakanssi_title ), $vakanssi_title ) ); ?></h1>
	</header>
	<?php
	// archive="main" tells the shortcode to consume the already-paginated main
	// query (see CareersArchive::archive_query()) instead of building its own,
	// so /page/2/ works and the count reflects every open role. The shortcode
	// escapes its own board; this outer pass is the only escape for whatever
	// a replaced [vakanssi_jobs] shortcode or a do_shortcode_tag filter returns.
	echo wp_kses( \Vakanssi\Support\Svg::strip_unsafe_elements( do_shortcode( '[vakanssi_jobs archive="main"]' ) ), \Vakanssi\Support\Svg::board() );
	if ( '' !== $vakanssi_content ) {
		echo '</div>';
	}
	?>
</<?php echo tag_escape( $vakanssi_tag ); ?>>
<?php
get_footer();
