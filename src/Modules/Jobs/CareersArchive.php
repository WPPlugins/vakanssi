<?php
/**
 * Canonical careers archive (the `/jobs/` listing).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\FilteredString;
use Vakanssi\Support\ThemeShell;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Makes `/jobs/` the single canonical careers index by rendering the plugin's
 * branded listing (the same `[vakanssi_jobs]` output, which already excludes expired
 * jobs) instead of the theme's generic archive layout.
 *
 * Themes can still override by providing their own `archive-vakanssi_job.php`
 * (theme root, or in a `vakanssi/` subfolder), and the template path is
 * filterable.
 */
class CareersArchive {

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'template_include', array( $this, 'archive_template' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
		add_action( 'pre_get_posts', array( $this, 'archive_query' ) );
		add_action( 'init', array( $this, 'register_block_template' ) );
	}

	/**
	 * Editable Site Editor template for the jobs archive (WP >= 6.7 block
	 * themes). Uses the theme's own header/footer parts; the vakanssi/jobs
	 * block consumes the paginated archive main query (see JobsBlock::render).
	 * Theme-provided archive-vakanssi_job.html and user edits both win over
	 * this registration, which is exactly the precedence we want.
	 *
	 * @return void
	 */
	public function register_block_template() {
		if ( ! function_exists( 'register_block_template' ) || ! wp_is_block_theme() ) {
			return;
		}
		if ( vakanssi_setting( 'disable_archive', false ) ) {
			return;
		}

		$template_name = 'vakanssi//archive-' . JobPostType::POST_TYPE;
		if ( \WP_Block_Templates_Registry::get_instance()->is_registered( $template_name ) ) {
			return;
		}

		register_block_template(
			$template_name,
			array(
				'title'       => __( 'Jobs archive', 'vakanssi' ),
				'description' => __( 'The open-positions listing Vakanssi renders at your job URL base.', 'vakanssi' ),
				'post_types'  => array( JobPostType::POST_TYPE ),
				'content'     => $this->block_template_content(),
			)
		);
	}

	/**
	 * The block-template payload, as its own function so it can be compared
	 * with the classic template without a block theme being active.
	 *
	 * `register_block_template()` refuses to run on a classic theme, so the only
	 * way to diff the two halves of the fork in one process is to ask for the
	 * markup directly. tests/ThemeParity/TemplateWrapperParityTest.php does
	 * exactly that, on both legs.
	 *
	 * The vakanssi-* classes below are the whole point of this markup beyond
	 * layout: sites style the careers page through Settings, Custom CSS, and
	 * those selectors have to match under BOTH theme kinds. They were missing
	 * here from v0.27.0 until this was fixed, so every block theme site silently
	 * lost that styling.
	 *
	 * core/group is a STATIC block, so the class has to appear in both the
	 * attribute JSON and the serialized HTML. Class ORDER does not matter:
	 * core's block validator compares the class attribute as an unordered set.
	 * tests/ThemeParity/RenderedClassParityTest.php renders this for real and
	 * fails if any of them stops appearing.
	 *
	 * The header group deliberately omits `layout` so it stays flow: the shipped
	 * stylesheet has a `.vakanssi-careers-header h1` descendant rule, so the
	 * wrapper is part of the contract, but a second constrained group would add
	 * another max-width and the theme's root padding a second time.
	 *
	 * @return string Serialized block markup.
	 */
	public function block_template_content() {
		/**
		 * Same public filter the classic template applies to its own heading
		 * (templates/archive-jobs.php). Without this the title is hardcoded
		 * here and the documented filter silently does nothing on block
		 * themes, which is its own small version of the parity bug above.
		 *
		 * Timing: registration runs on `init` at priority 10, so a filter added
		 * at file scope, on `plugins_loaded`, or in a theme's functions.php is
		 * in time. One added later (on `wp`, say) is not. `init` is where
		 * register_block_template() belongs, so that trade is deliberate.
		 *
		 * @param string $title Default heading.
		 */
		$title = __( 'Open positions', 'vakanssi' );
		$title = FilteredString::of( 'vakanssi/jobs/archive_title', apply_filters( 'vakanssi/jobs/archive_title', $title ), $title );

		// The main group takes the top margin of the theme's own page
		// template (BlockThemePage), so the heading sits where a page's does.
		return '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
			. BlockThemePage::main_open( 'vakanssi-careers-archive', 'vakanssi-careers' )
			. '<!-- wp:group {"tagName":"header","className":"vakanssi-careers-header"} -->'
			. '<header class="wp-block-group vakanssi-careers-header">'
			. '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . esc_html( $title ) . '</h1><!-- /wp:heading -->'
			. '</header><!-- /wp:group -->'
			. '<!-- wp:vakanssi/jobs /-->'
			. '</main><!-- /wp:group -->'
			. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';
	}

	/**
	 * Shape the ARCHIVE main query so core pagination math matches what the
	 * listing renders: cap the page size, exclude expired jobs, and exclude
	 * password-protected ones. Without this, WordPress paginates over jobs the
	 * listing refuses to show.
	 *
	 * The password clause has to live HERE and not only in
	 * {@see Shortcodes::query_jobs()}, because in archive mode the listing
	 * consumes this query rather than building its own (`archive="main"`): a
	 * fix applied only to the shortcode would have left every archive-mode site
	 * listing and counting protected roles exactly as before.
	 *
	 * @param \WP_Query $query Query being parsed.
	 * @return void
	 */
	public function archive_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_post_type_archive( JobPostType::POST_TYPE ) ) {
			return;
		}

		/**
		 * Filter how many jobs render per page on the built-in archive.
		 *
		 * @param int $per_page Jobs per archive page.
		 */
		$per_page = (int) apply_filters( 'vakanssi/jobs/archive_per_page', 20 );

		$query->set( 'posts_per_page', max( 1, min( 100, $per_page ) ) );
		$query->set( 'has_password', false );

		// Staff also see the setup wizard's sample jobs here, the same
		// preview the [vakanssi_jobs] listing gives them, labelled as such.
		// 'private' keeps what core already lists for these users (they hold
		// the job type's read_private_posts); spelling the statuses out
		// replaces core's default rather than adding to it. Visitors keep
		// core's default, which never includes the sample status. Not on the
		// archive's feed: a feed is for readers elsewhere, never a preview.
		if ( SampleJobs::viewer_is_staff() && ! $query->is_feed() ) {
			$query->set( 'post_status', array( 'publish', 'private', SampleJobs::STATUS ) );
		}
		$query->set( 'meta_query', JobFields::open_jobs_meta_query() );
		$query->set(
			'orderby',
			array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			)
		);
	}

	/**
	 * Enqueue the careers stylesheet in the head on every surface that will
	 * render a Vakanssi listing.
	 *
	 * The shortcode and the block both enqueue while they render, and rendering
	 * happens inside `the_content`, long after `</head>` has been printed. The
	 * stylesheet then lands in the footer and the listing arrives unstyled
	 * first: a real flash, and a layout shift once the rules land.
	 *
	 * The archive, the single job and the CONFIGURED careers page were already
	 * covered, because each is known to carry a listing before the query even
	 * runs. That left every other page holding `[vakanssi_jobs]` or the Job
	 * Listings block flashing, which is an ordinary thing to build: a second
	 * "Open roles" page, a listing inside an About page, a teaser on the front
	 * page. Elementor happened to be fine, but only by accident of when it
	 * renders its widgets.
	 *
	 * So look at what the page actually contains. `has_shortcode()` and
	 * `has_block()` read the stored content, which is where the classic editor,
	 * the block editor and Divi all keep it. A builder that stores its layout
	 * in post meta instead (Elementor) is not covered here and does not need to
	 * be: it renders early enough to enqueue in time.
	 *
	 * NOT A GAP: a Job Listings block in a site-editor TEMPLATE or template part
	 * is not inspected here, and does not need to be. `wp-includes/template-
	 * canvas.php` renders the whole block template into a variable BEFORE it
	 * prints `<head>`, in its own words "so that blocks can add scripts and
	 * styles in wp_head()". So on a block theme the block's own render-time
	 * enqueue already lands in the head, wherever in the template it sits, and
	 * scanning `$_wp_current_template_content` here would buy nothing while
	 * costing a `parse_blocks()` plus a template-part lookup on every front-end
	 * request. Verified against WP 7.0 on a real site: with this guard returning
	 * false, careers.css was still in the `<head>`. This whole method is
	 * therefore a CLASSIC-theme guard.
	 *
	 * @return void
	 */
	public function enqueue_styles() {
		if ( $this->page_carries_listing() ) {
			wp_enqueue_style( 'vakanssi-careers' );
		}
	}

	/**
	 * Whether this request is certain to print Vakanssi careers markup.
	 *
	 * @return bool
	 */
	private function page_carries_listing() {
		$careers_page = (int) vakanssi_option( 'careers_page_id', 0 );

		if (
			is_post_type_archive( JobPostType::POST_TYPE )
			|| is_singular( JobPostType::POST_TYPE )
			|| ( $careers_page > 0 && is_page( $careers_page ) )
		) {
			return true;
		}

		if ( ! is_singular() ) {
			return false;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		// Every shortcode and block that enqueues `vakanssi-careers` while it
		// renders. Miss one here and that surface keeps the flash.
		foreach ( array( 'vakanssi_jobs', 'vakanssi_divi_jobs', 'vakanssi_job_apply', 'vakanssi_job_details' ) as $tag ) {
			if ( has_shortcode( $post->post_content, $tag ) ) {
				return true;
			}
		}

		return has_block( 'vakanssi/jobs', $post );
	}

	/**
	 * Swap in the plugin archive template for the job archive.
	 *
	 * @param string $template Resolved template path.
	 * @return string
	 */
	public function archive_template( $template ) {
		if ( ! is_post_type_archive( JobPostType::POST_TYPE ) ) {
			return $template;
		}

		// Block themes resolve block templates (theme-provided, user-edited, or
		// the ones this plugin registers below); forcing a classic PHP template
		// here would knock out the whole Site Editor shell and drop WordPress
		// into its legacy theme-compat header/footer.
		//
		// A block theme overrides through templates/archive-vakanssi_job.html,
		// not through the PHP files below: those are the CLASSIC contract, and
		// a PHP file dropped into a block theme is ignored here (core would
		// prefer the registered block template anyway). Said out loud because
		// the two override routes are easy to mix up.
		if ( wp_is_block_theme() ) {
			return $template;
		}

		// Respect a theme-provided template if one exists: the theme's own
		// archive-vakanssi_job.php (theme root), or one in a vakanssi/
		// subfolder (which core does not look for on its own).
		$theme = locate_template(
			array(
				'archive-' . JobPostType::POST_TYPE . '.php',
				'vakanssi/archive-' . JobPostType::POST_TYPE . '.php',
			)
		);
		if ( $theme ) {
			return $theme;
		}

		// The plugin templates call get_header() and get_footer(); a theme that
		// cannot supply both would be handed WordPress's legacy theme-compat
		// document instead of its own. See ThemeShell::can_host_plugin_template().
		if ( ! ThemeShell::can_host_plugin_template() ) {
			return $template;
		}

		$plugin_template = VAKANSSI_PLUGIN_DIR . 'templates/archive-jobs.php';

		/**
		 * Filter the careers archive template path.
		 *
		 * @param string $plugin_template Default plugin template.
		 */
		$plugin_template = apply_filters( 'vakanssi/jobs/archive_template', $plugin_template );

		return is_readable( $plugin_template ) ? $plugin_template : $template;
	}
}
