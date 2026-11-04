<?php
/**
 * What the active classic theme's document shell can and does provide.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two questions `templates/archive-jobs.php` and `templates/single-jobs.php`
 * have to ask about the theme they are about to render inside.
 *
 * Both used to be answered locally and badly. `can_host_plugin_template()` lived
 * as a duplicated private method in {@see \Vakanssi\Modules\Jobs\CareersArchive}
 * and {@see \Vakanssi\Modules\Jobs\SingleJobTemplate}, so a fix had to be made
 * twice; the two docblocks had already drifted apart, which is how the next
 * divergence starts. `content_tag()` was not asked at all, and the templates
 * opened a `<main>` unconditionally.
 *
 * Neither question can be answered with `locate_template()`. Its last fallback
 * is `wp-includes/theme-compat/`, so it always finds a header.php and always
 * reports that the theme has one. Ask the theme's own directories, or the
 * output the theme actually produced.
 */
final class ThemeShell {

	/**
	 * Can the active classic theme host a template that calls `get_header()`
	 * and `get_footer()`?
	 *
	 * WHY THIS EXISTS
	 * ---------------
	 * Both plugin templates open with `get_header()` and close with
	 * `get_footer()`. WordPress has deprecated a theme without those files since
	 * 3.0, but it still loads substitutes from `wp-includes/theme-compat/`,
	 * which do not just supply chrome: they print the 2010 Kubrick document. The
	 * active theme's own templates never run, the site loses its real header and
	 * footer, `id="headerimg"` and "proudly powered by WordPress" appear, and
	 * with display_errors on, deprecation output lands before the doctype and
	 * the browser drops into quirks mode. HTTP 200 throughout.
	 *
	 * BOTH files, not just the header. The guard used to ask about header.php
	 * alone, and a theme with a header and no footer therefore passed it: driven
	 * on a disposable site, the job page rendered correctly right up to
	 * `</main>` and then emitted `<hr /><div id="footer" role="contentinfo">`,
	 * "proudly powered by WordPress", the Binary Bonsai credit comment, and a
	 * `</div>` matching nothing the theme had opened. Half the failure the guard
	 * was written to prevent, through the half it was not looking at.
	 *
	 * Either directory satisfies either file: a child theme legitimately ships
	 * no header.php and inherits the parent's, and declining there would strip
	 * the branded templates off a completely healthy site.
	 *
	 * Declining costs less than it looks. On the archive, `archive_query()` has
	 * already shaped the main query, so the theme's own loop shows the same open
	 * roles in the same order with working pagination; what is lost is the
	 * filter toolbar and the branded row markup. On the single, the details, the
	 * apply form and the schema all ride `the_content`, so the page keeps
	 * everything except this template's own wrapper markup. Either is a better
	 * trade than a page that has stopped looking like the site.
	 *
	 * A theme that ships its own job template is not affected: that lookup runs
	 * before this one, and a theme handing us a file has taken responsibility
	 * for its own chrome.
	 *
	 * @return bool
	 */
	public static function can_host_plugin_template() {
		return self::theme_has( 'header.php' ) && self::theme_has( 'footer.php' );
	}

	/**
	 * Print the theme's header and return what it printed.
	 *
	 * The return value is only there so {@see self::content_tag()} can be asked
	 * about the real markup instead of guessing from the theme's files: a theme
	 * may open its `<main>` inside a template part, behind a conditional, or not
	 * at all, and only the output knows which.
	 *
	 * The theme's bytes are never held back and replayed: the buffer's callback
	 * keeps a copy of each chunk and hands the chunk straight back, so PHP
	 * itself passes the theme's own output through, unchanged. A theme that
	 * flushes the buffer part-way through its header is copied whole.
	 *
	 * If the theme's header closes an output buffer it did not open (rare, but
	 * legal), the capture is abandoned rather than fought: the markup has
	 * already reached the browser, so this returns '' and the caller falls back
	 * to its default element.
	 *
	 * @return string The header markup, already printed.
	 */
	public static function render_header() {
		$level  = ob_get_level();
		$header = '';

		ob_start(
			static function ( $chunk ) use ( &$header ) {
				$header .= $chunk;
				return $chunk;
			}
		);
		get_header();

		if ( ob_get_level() <= $level ) {
			// The theme closed our buffer; the header is already out.
			return '';
		}

		ob_end_flush();

		return $header;
	}

	/**
	 * The element the plugin's templates should wrap their content in.
	 *
	 * WHY THIS EXISTS
	 * ---------------
	 * Both templates opened a `<main>` unconditionally, immediately after
	 * `get_header()`. Plenty of classic themes open their own `<main>` in
	 * header.php and close it in footer.php: Twenty Twenty-One, bundled with
	 * WordPress and the default theme for three releases, is one. On those
	 * themes the plugin nested a second `<main>` inside the first, which is
	 * invalid HTML and gives a screen-reader user two "main" landmarks to choose
	 * between on a page that has one. Confirmed on Twenty Twenty-One and on this
	 * repo's own demo theme, on the archive and the job page alike.
	 *
	 * Always emitting a `div` instead would be simpler and worse: on the many
	 * classic themes that open their `<main>` in the TEMPLATE we are replacing,
	 * ours is the only main landmark on the page, and dropping it would remove
	 * one from more sites than the nesting affects.
	 *
	 * So the header's own output decides, which is exact where a scan of
	 * header.php would only be a guess. With no captured header (see
	 * {@see self::render_header()}) the answer is `main`, matching what the
	 * templates did before and what the block-theme half still emits.
	 *
	 * @param string $header Markup the theme's header printed.
	 * @return string `main` or `div`.
	 */
	public static function content_tag( $header ) {
		$header = (string) $header;

		if ( '' !== $header && preg_match( '/<main[\s>]/i', $header ) ) {
			return 'div';
		}

		return 'main';
	}

	/**
	 * Known classic themes and the classes that let each size the plugin
	 * template's column the way it sizes its own page column.
	 *
	 * The careers list sits in the theme's page column, at its content start
	 * edge; the job page and the archive are this plugin's templates, printed
	 * between the theme's header and footer, and outside that column unless
	 * the header opened it. With nothing to go on they used to centre their
	 * own 1000px box, so the job title started 90px right of the list on Neve
	 * and Hello, 165px on Blocksy. Each theme below sizes its page column
	 * through a class (or has opened it in its header already, or lays its
	 * posts out through `entry-content`, which the template prints), so the
	 * template borrows that class and drops its own box; the reading measure
	 * still caps the title and the body on the column's start edge.
	 *
	 * `main` goes on the template's main element, `article` on the job's
	 * article and the archive's content box: Kadence and GeneratePress pad a
	 * page's content inside an article card, and their single posts get the
	 * same card. `vakanssi-theme-prose` marks the two themes whose
	 * `.entry-content > *` rule sets the measure (580px / 610px, centred), as
	 * it does for the careers list on their pages. Keyed by the parent theme,
	 * so a child theme inherits it. Any other theme keeps the plugin's own
	 * centred column. Measured at 1440 and 375px on each (review-front139 r3).
	 *
	 * A theme's own layout for a post type still applies: Astra boxes single
	 * posts (and the job page) in a padded card it does not put on pages, so
	 * there the job title sits 40px in from the careers list, as a post's
	 * does.
	 */
	const COLUMN_CLASSES = array(
		'twentytwenty'    => array(
			'main'    => 'vakanssi-theme-prose',
			'article' => '',
		),
		'twentytwentyone' => array(
			'main'    => 'vakanssi-theme-prose',
			'article' => '',
		),
		'astra'           => array(
			'main'    => '',
			'article' => '',
		),
		'generatepress'   => array(
			'main'    => '',
			'article' => 'inside-article',
		),
		'neve'            => array(
			'main'    => 'container',
			'article' => '',
		),
		'oceanwp'         => array(
			'main'    => 'container',
			'article' => '',
		),
		'hello-elementor' => array(
			'main'    => 'site-main',
			'article' => '',
		),
		'blocksy'         => array(
			'main'    => 'ct-container',
			'article' => '',
		),
		'kadence'         => array(
			'main'    => 'site-container',
			'article' => 'entry content-bg single-entry entry-content-wrap',
		),
	);

	/**
	 * Classes for the template's main element or the job's article on the
	 * active classic theme ({@see self::COLUMN_CLASSES}).
	 *
	 * On a theme in the list the main element also carries
	 * `vakanssi-theme-column`, which tells careers.css to leave its size to
	 * the theme.
	 *
	 * @param string $part `main` or `article`.
	 * @return string Space-separated classes, '' when there are none.
	 */
	public static function column_classes( $part ) {
		$theme = (string) get_template();
		if ( ! isset( self::COLUMN_CLASSES[ $theme ][ $part ] ) ) {
			return '';
		}
		$classes = self::COLUMN_CLASSES[ $theme ][ $part ];

		return trim( 'main' === $part ? 'vakanssi-theme-column ' . $classes : $classes );
	}

	/**
	 * Does the active theme, or its parent, ship this template file?
	 *
	 * Deliberately NOT `locate_template()`: see the class note.
	 *
	 * @param string $file File name, e.g. `header.php`.
	 * @return bool
	 */
	private static function theme_has( $file ) {
		foreach ( array( get_stylesheet_directory(), get_template_directory() ) as $dir ) {
			if ( '' !== (string) $dir && file_exists( $dir . '/' . $file ) ) {
				return true;
			}
		}

		return false;
	}
}
