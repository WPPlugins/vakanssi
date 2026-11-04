<?php
/**
 * Single job page rendering (the branded detail page).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\ThemeShell;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders a single job through Vakanssi's own branded template by default, so
 * job pages look right on any theme with no developer work — instead of falling
 * through to the theme's generic `single.php` (the "job page looks like a blog
 * post, with a sidebar and related posts" problem).
 *
 * The Hiring → Settings → Jobs & Careers → Job page → Page layout setting toggles this off
 * (`single_template = 'theme'`), handing the single back to the theme or a page
 * builder (Elementor Pro, Divi, Oxygen, block themes). In either mode a CLASSIC
 * theme may override the layout by shipping its own `single-vakanssi_job.php`
 * (theme root, or in a `vakanssi/` subfolder); a BLOCK theme overrides through
 * `templates/single-vakanssi_job.html` instead, which core resolves ahead of
 * this plugin's registered template. The plugin template path itself is
 * filterable via `vakanssi/jobs/single_template`.
 *
 * Even in the default `vakanssi` mode the branded template hands off to a
 * matching Elementor Pro Theme Builder *Single* — `templates/single-jobs.php`
 * calls `elementor_theme_do_location( 'single' )` before its own markup, the
 * same location contract `archive-jobs.php` honours for the archive — so an
 * Elementor Pro user no longer has to switch the layout to "My theme's
 * template" for a Theme Builder Single condition to take effect.
 *
 * Mirrors {@see CareersArchive}, which does the same for the `/jobs/` archive.
 */
class SingleJobTemplate {

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'single_template', array( $this, 'single_template' ), 20 );
		add_action( 'init', array( $this, 'register_block_template' ) );
	}

	/**
	 * Editable Site Editor template for a single job (WP >= 6.7 block themes),
	 * registered only when the owner left the layout on its default
	 * ('vakanssi'); if they chose "My theme's template" the theme's own single
	 * resolution must win instead. Job details + apply form arrive through the
	 * `the_content` filter inside the post-content block -- same mechanism as
	 * classic themes.
	 *
	 * @return void
	 */
	public function register_block_template() {
		if ( ! function_exists( 'register_block_template' ) || ! wp_is_block_theme() ) {
			return;
		}
		if ( 'vakanssi' !== vakanssi_setting( 'single_template', 'vakanssi' ) ) {
			return;
		}

		$template_name = 'vakanssi//single-' . JobPostType::POST_TYPE;
		if ( \WP_Block_Templates_Registry::get_instance()->is_registered( $template_name ) ) {
			return;
		}

		register_block_template(
			$template_name,
			array(
				'title'       => __( 'Single job', 'vakanssi' ),
				'description' => __( 'A clean job page: title, description, details and application form. No sidebar or comments.', 'vakanssi' ),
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
	 * The vakanssi-* classes mirror templates/single-jobs.php so a site's Custom
	 * CSS matches under both theme kinds; see the longer note in
	 * CareersArchive::block_template_content(). post-title and post-content are
	 * dynamic blocks that run className through get_block_wrapper_attributes(),
	 * so the class needs stating only once, in the attribute JSON; core/group is
	 * static, so its class has to appear in the serialized HTML as well.
	 *
	 * `__article` and `__header` are groups rather than the classic
	 * `post_class()` article and its `<header>`. The earlier reading was that a
	 * static group cannot reproduce post_class()'s dynamic tokens (post-123,
	 * type-vakanssi_job, has-post-thumbnail) and that a bare class would
	 * therefore be false parity. That trade is the wrong way round: the
	 * customer-facing contract that broke is the bare `.vakanssi-single-job__header`
	 * hook, and emitting nothing loses it outright, while emitting it recovers
	 * every rule that does not also depend on a post_class() token. The
	 * has-post-thumbnail half of that argument is moot anyway: jobs do not
	 * support thumbnails (JobPostType::register()), so it never prints on either
	 * leg. What genuinely stays classic-only is the rest of post_class(), the
	 * per-post and per-term tokens; that residue is recorded in
	 * docs/developer/hooks-and-shortcodes.md.
	 *
	 * Neither wrapper takes a `layout`, so both stay flow. The `main` group is
	 * constrained already, and a nested constrained group would apply the
	 * theme's content width and root padding a second time.
	 *
	 * The `main` group takes the top margin of the theme's own page template
	 * and the title prints with the theme's page-title attributes
	 * ({@see BlockThemePage}), so a job's title sits where a page's title
	 * does. Its column is the careers page's (careers.css, the block-theme
	 * column rule), so on a block theme a job page is as wide as the careers page.
	 *
	 * @return string Serialized block markup.
	 */
	public function block_template_content() {
		return '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
			. BlockThemePage::main_open( 'vakanssi-single-job', 'vakanssi-single-job' )
			// No wp:post-featured-image: see the note in
			// templates/single-jobs.php. Both templates have to agree,
			// or the job page looks different depending on theme kind,
			// which is the whole class of bug #258 was about.
			. '<!-- wp:group {"tagName":"article","className":"vakanssi-single-job__article"} -->'
			. '<article class="wp-block-group vakanssi-single-job__article">'
			. '<!-- wp:group {"tagName":"header","className":"vakanssi-single-job__header"} -->'
			. '<header class="wp-block-group vakanssi-single-job__header">'
			. BlockThemePage::post_title(
				array(
					'level'     => 1,
					'className' => 'vakanssi-single-job__title',
				)
			)
			. '</header><!-- /wp:group -->'
			. '<!-- wp:post-content {"className":"vakanssi-single-job__body"} /-->'
			. '</article><!-- /wp:group -->'
			. '</main><!-- /wp:group -->'
			. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';
	}

	/**
	 * Swap in the plugin's branded single-job template, subject to the layout
	 * setting and theme overrides.
	 *
	 * @param string $template Resolved single template path.
	 * @return string
	 */
	public function single_template( $template ) {
		if ( ! is_singular( JobPostType::POST_TYPE ) ) {
			return $template;
		}

		// Block themes resolve block templates (theme-provided, user-edited, or
		// the one this plugin registers below); forcing a classic PHP template
		// here would knock out the whole Site Editor shell and drop WordPress
		// into its legacy theme-compat header/footer.
		//
		// A block theme overrides through templates/single-vakanssi_job.html,
		// not through the PHP files below: those are the CLASSIC contract, and
		// a PHP file dropped into a block theme is ignored here.
		if ( wp_is_block_theme() ) {
			return $template;
		}

		// A theme that ships its own job template has said what it wants, in
		// both modes. Core already resolves single-vakanssi_job.php from the
		// theme root on its own; the vakanssi/ subfolder is ours to look for,
		// and it is documented as an equal alternative to the root.
		//
		// This runs BEFORE the layout setting on purpose. Behind it, "my
		// theme's template" honoured a theme-root override (core found it) and
		// silently ignored the subfolder one (nobody looked), so the same file
		// under the two documented names behaved differently under the same
		// setting. Both are the theme's template; the setting is about whether
		// the PLUGIN'S layout applies, and there is none to apply here.
		$theme = locate_template(
			array(
				'single-' . JobPostType::POST_TYPE . '.php',
				'vakanssi/single-' . JobPostType::POST_TYPE . '.php',
			)
		);
		if ( $theme ) {
			return $theme;
		}

		// Owner chose their theme's own single template (or a page builder).
		if ( 'theme' === vakanssi_setting( 'single_template', 'vakanssi' ) ) {
			return $template;
		}

		// The plugin templates call get_header() and get_footer(); a theme that
		// cannot supply both would be handed WordPress's legacy theme-compat
		// document instead of its own. See ThemeShell::can_host_plugin_template().
		if ( ! ThemeShell::can_host_plugin_template() ) {
			return $template;
		}

		$plugin_template = VAKANSSI_PLUGIN_DIR . 'templates/single-jobs.php';

		/**
		 * Filter the single-job template path.
		 *
		 * @param string $plugin_template Default plugin template.
		 */
		$plugin_template = apply_filters( 'vakanssi/jobs/single_template', $plugin_template );

		return is_readable( $plugin_template ) ? $plugin_template : $template;
	}
}
