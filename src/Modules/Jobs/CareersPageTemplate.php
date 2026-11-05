<?php
/**
 * The "Careers" page template for block themes.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A page template, offered in the editor's Template picker on block themes,
 * where the page title and the job listing share one column: the theme's wide
 * size, held to 60rem (960px at the default text size).
 *
 * Without it a careers page on a block theme takes the theme's prose column
 * for everything (645px on Twenty Twenty-Five), so the board was a narrow
 * strip under a wide header, and a job page and the careers page could not be
 * made the same width. The column itself is careers.css's job (the rule for
 * `.vakanssi-careers-page`); this class supplies the template and makes it the
 * configured careers page's template while that page names none of its own.
 *
 * Nothing is written to the page. The template joins the page's template
 * hierarchy just above the theme's generic page template
 * ({@see prefer_for_careers_page()}), only for the page set as the careers
 * page and only while it has no stored template at all. So a template the
 * owner picks in the editor, and a `page-{slug}` or `page-{id}` template from
 * the theme or the Site Editor, still win; deactivating the plugin removes
 * the filter, and the page shows the theme's page template again.
 *
 * Block templates registered by a plugin need WordPress 6.7
 * (register_block_template()). On 6.6 nothing registers and the hierarchy is
 * left alone: the page keeps the theme's own page template, as before. A
 * classic theme has no block templates, so nothing happens there either.
 */
class CareersPageTemplate {

	/**
	 * The template's slug: what the editor's Template picker stores when an
	 * owner picks it, and what joins the careers page's hierarchy. Namespaced
	 * so it never takes the name of a theme's `page-careers` (the template
	 * core picks for a page with the slug "careers").
	 */
	const SLUG = 'vakanssi-careers';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_block_template' ) );
		// Also read by the Site Editor and the page's Template panel: core
		// runs the same filter when it looks up the template for
		// `page-{slug}` or `page-{id}` (get_template_hierarchy()), so they
		// show what the visitor gets.
		add_filter( 'page_template_hierarchy', array( $this, 'prefer_for_careers_page' ) );
	}

	/**
	 * Whether this site can use the template: a block theme on a WordPress
	 * that lets plugins register block templates.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'register_block_template' ) && function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}

	/**
	 * Register the template for pages.
	 *
	 * @return void
	 */
	public function register_block_template() {
		if ( ! self::available() ) {
			return;
		}

		$template_name = 'vakanssi//' . self::SLUG;
		if ( \WP_Block_Templates_Registry::get_instance()->is_registered( $template_name ) ) {
			return;
		}

		register_block_template(
			$template_name,
			array(
				'title'       => __( 'Careers', 'vakanssi' ),
				'description' => __( 'For your careers page: the page title and your open positions share one wide column.', 'vakanssi' ),
				'post_types'  => array( 'page' ),
				'content'     => $this->block_template_content(),
			)
		);
	}

	/**
	 * The template markup: the theme's header and footer parts, its page top
	 * margin and title style ({@see BlockThemePage}), the page title and the
	 * page content in one constrained column.
	 *
	 * The post-content block keeps a constrained layout without a size of its
	 * own, so its children take the column careers.css sets on the main group,
	 * as the title does.
	 *
	 * @return string Serialized block markup.
	 */
	public function block_template_content() {
		return '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
			. BlockThemePage::main_open( 'vakanssi-careers-page', 'vakanssi-careers-page' )
			. BlockThemePage::post_title(
				array(
					'level'     => 1,
					'className' => 'vakanssi-careers-page__title',
				)
			)
			. '<!-- wp:post-content {"className":"vakanssi-careers-page__content","layout":{"type":"constrained"}} /-->'
			. '</main><!-- /wp:group -->'
			. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';
	}

	/**
	 * Offer the Careers template to the configured careers page, just above
	 * the theme's generic page template.
	 *
	 * The template goes immediately before `page`, so everything more specific
	 * still wins: a template the owner stored on the page (any value,
	 * "default" included), a `page-{slug}` or `page-{id}` template the theme
	 * ships or the owner made in the Site Editor. It only replaces the generic
	 * page template, which is what the careers page had before.
	 *
	 * On the front end the page being rendered is the queried object, and it
	 * has to BE the careers page: another page that shares its slug (a child
	 * page of the same name) is left alone. The editor's template lookup
	 * (`page-{slug}` for the page editor's Template panel, `page-{id}` in the
	 * Site Editor) has no queried object, so there the careers page is
	 * recognised by name, and only while no other page carries that name; if
	 * one does, the lookup gets the theme's answer. Both are judged only from
	 * pages the user may read, so a contributor cannot probe by slug for a
	 * private page or someone else's draft.
	 *
	 * @param string[] $templates Template candidates, most specific first.
	 * @return string[]
	 */
	public function prefer_for_careers_page( $templates ) {
		if ( ! is_array( $templates ) || ! self::available() ) {
			return $templates;
		}

		$page_id = (int) vakanssi_option( 'careers_page_id', 0 );
		if ( $page_id <= 0 || 'page' !== get_post_type( $page_id ) ) {
			return $templates;
		}

		$queried = (int) get_queried_object_id();
		if ( $queried > 0 ) {
			if ( $queried !== $page_id ) {
				return $templates;
			}
		} elseif ( ! current_user_can( 'read_post', $page_id ) || ! $this->names_only_the_careers_page( $templates, $page_id ) ) {
			// Core opens this lookup to anyone with edit_posts, so the
			// name-based answer is built only from pages this user may read:
			// the careers page itself, and the namesakes another_page_is_named()
			// counts. It then tells nobody about a page they cannot open.
			return $templates;
		}

		if ( metadata_exists( 'post', $page_id, '_wp_page_template' ) ) {
			return $templates;
		}

		// Just above the generic page template (`page.php` in the front-end
		// hierarchy, `page` in the editor's lookup); without one there is
		// nothing this template stands in for.
		foreach ( array( 'page.php', 'page' ) as $generic ) {
			$at = array_search( $generic, $templates, true );
			if ( false !== $at ) {
				array_splice( $templates, (int) $at, 0, array( self::SLUG ) );
				return $templates;
			}
		}

		return $templates;
	}

	/**
	 * For a hierarchy with no queried object (the editor's template lookup):
	 * whether it names the careers page, by `page-{id}` or `page-{slug}`, and
	 * that name belongs to no other page.
	 *
	 * @param string[] $templates Template candidates.
	 * @param int      $page_id   The configured careers page.
	 * @return bool
	 */
	private function names_only_the_careers_page( array $templates, $page_id ) {
		$names = array();
		foreach ( $templates as $template ) {
			if ( is_string( $template ) && 0 === strpos( $template, 'page-' ) ) {
				$names[] = substr( preg_replace( '/\.php$/', '', $template ), 5 );
			}
		}
		if ( array() === $names ) {
			return false;
		}

		$slug = (string) get_post_field( 'post_name', $page_id );
		foreach ( array_unique( $names ) as $name ) {
			$by_id   = (string) $page_id === $name;
			$by_slug = '' !== $slug && ( $slug === $name || urldecode( $slug ) === $name );
			if ( ( $by_id || $by_slug ) && ! $this->another_page_is_named( $name, $page_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a page other than the careers page, one the current user may
	 * read, has this slug, in any state an editor can open.
	 *
	 * Readable as core decides it for each page (`read_post`): a private page
	 * needs read_private_pages unless it is the user's own, and a draft,
	 * pending or scheduled page needs the right to edit it. WP_Query's
	 * `'perm' => 'readable'` would only hide private pages, not other
	 * people's drafts. A namesake the user cannot read is not counted, so
	 * the answer never depends on one.
	 *
	 * @param string $name    A page slug (or an id, read as a slug).
	 * @param int    $page_id The careers page.
	 * @return bool
	 */
	private function another_page_is_named( $name, $page_id ) {
		// Every namesake, with no window: a page's slug is unique under one
		// parent, so there are few, and the answer then never depends on
		// how many unreadable ones come first. A `name` query is singular,
		// so WP_Query applies no LIMIT to it anyway; nopaging says so.
		$query = new \WP_Query(
			array(
				'post_type'              => 'page',
				'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'name'                   => sanitize_title_for_query( $name ),
				'nopaging'               => true,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'ignore_sticky_posts'    => true,
			)
		);

		foreach ( $query->posts as $id ) {
			// The careers page itself is skipped here.
			if ( (int) $id !== (int) $page_id && current_user_can( 'read_post', (int) $id ) ) {
				return true;
			}
		}

		return false;
	}
}
