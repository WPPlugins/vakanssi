<?php
/**
 * Whether visitors can reach the careers page from the site's home page.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers one question for the setup wizard's Finish screen: does the site's
 * home page link to the careers page, and if not, what is the one thing that
 * fixes it.
 *
 * The wizard created the careers page but never linked it anywhere, so on a
 * classic theme such as Twenty Twenty-One the page existed with nothing on the
 * site pointing at it, while the receipt said "Verified".
 *
 * The answer is MEASURED, not predicted. Predicting it from theme internals
 * (menu locations, Navigation blocks, Page List, synced patterns, a theme's
 * own page-list fallback, a page builder's header) was wrong in six ways in
 * review, each one the Finish screen saying something untrue. So
 * {@see self::measure()} loads the rendered home page the way a visitor gets
 * it (the same loopback the careers-page check uses) and looks for any link
 * that resolves to the page: header, footer or body, absolute or relative,
 * http or https, with or without www, pretty or `?page_id=N`.
 *
 * Like the careers-page check, the loopback runs only from the wizard's final
 * POST, the Finish screen's nonce-checked check link, and the "Add to menu"
 * POST; a plain GET of the Finish screen only reads the stored result.
 *
 * A measured result is stored with the time it was measured, which the
 * Finish screen shows, and is cleared by the saves listed in
 * {@see self::register_invalidation()}. Some changes are not on that list (a
 * page builder header saved as a post type of its own, a page template set
 * by writing its post meta directly, a post type changed with
 * set_post_type(), an edited theme file, a plugin or theme update); the
 * result then stays, with its time, until "Check again". It
 * used to expire after a minute, so the Finish screen then said the home page
 * had never been checked (1.3.5 QA: "Visitors can reach it", ten minutes
 * later "We haven't checked").
 *
 * Theme internals are still read for one decision only: which classic menu
 * the "Add to menu" button may append to ({@see self::header_menu()}), and
 * only once the home page has been measured as not linking the page.
 */
final class CareersPageReach {

	/**
	 * No published page to check.
	 */
	const NO_PAGE = 'no_page';

	/**
	 * The home page links to the page (or is the page).
	 */
	const LINKED = 'linked';

	/**
	 * The home page loaded and links to the page nowhere.
	 */
	const UNLINKED = 'unlinked';

	/**
	 * Nothing measured for this page yet, or the result was cleared by one of
	 * the saves {@see self::register_invalidation()} lists.
	 */
	const UNCHECKED = 'unchecked';

	/**
	 * The loopback failed: NOT proof that the page is unlinked.
	 */
	const UNREACHABLE = 'unreachable';

	/**
	 * Stored measurement. No expiry: kept until {@see self::forget()} deletes
	 * it (also called through {@see self::forget_both()}).
	 */
	const TRANSIENT = 'vakanssi_careers_reach';

	/**
	 * Options whose save can change both stored checks: what the home page
	 * and the posts page are (a careers page made the posts page lists posts
	 * instead of jobs), and the addresses links point to.
	 */
	const BOTH_OPTIONS = array(
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'permalink_structure',
		'home',
	);

	/**
	 * Post types whose published posts can change both what the careers page
	 * renders and what the home page links to: pages (the careers page
	 * itself, a parent a page list nests it under), synced patterns,
	 * templates, template parts and navigation menus.
	 */
	const RENDER_AND_LINK_TYPES = array( 'page', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' );

	/**
	 * Post types whose published posts can change only what the home page
	 * links to: posts (a latest-posts home page, or a Latest Posts block,
	 * lists them) and classic menu items.
	 */
	const LINK_TYPES = array( 'post', 'nav_menu_item' );

	/**
	 * Seconds a stored measurement is reused by {@see self::measure()} without
	 * $force. An older one is still shown, with its time, but measured again
	 * by the paths that measure.
	 */
	const FRESH_FOR = MINUTE_IN_SECONDS;

	/**
	 * Theme locations that hold a site's main (header) menu, in the order
	 * they are preferred. Read in the theme sources: Twenty Twenty-One
	 * registers `primary` (header) and `footer`; Hello Elementor `menu-1`
	 * (Header) and `menu-2` (Footer). The rest are common names used by other
	 * themes and starter themes (Unverified against a specific theme). A
	 * location not on this list (social, footer, mobile, ...) is never
	 * offered: a careers link there would be wrong or invisible.
	 */
	const HEADER_LOCATIONS = array(
		'primary',
		'main',
		'header',
		'menu-1',
		'top',
		'main-menu',
		'primary-menu',
		'main_menu',
		'primary_menu',
		'header-menu',
		'header_menu',
		'primary_navigation',
	);

	/**
	 * The cached reachability of a page, without loading anything.
	 *
	 * For UNLINKED on a classic theme, also names the menu the "Add to menu"
	 * button would append to (`menu_id`, `menu_name`), or, when that menu
	 * already holds the page, says so (`in_menu`). `checked` is when a stored
	 * result was measured (a Unix time), 0 when nothing was measured.
	 *
	 * @param int $page_id Careers page id.
	 * @return array{state: string, via: string, menu_id: int, menu_name: string, in_menu: bool, checked: int}
	 */
	public static function check( $page_id ) {
		$page_id = (int) $page_id;
		if ( ! self::is_published_page( $page_id ) ) {
			return self::result( self::NO_PAGE );
		}
		if ( self::is_front_page( $page_id ) ) {
			return self::result( self::LINKED, 'front' );
		}

		$cached = get_transient( self::TRANSIENT );
		if ( ! is_array( $cached ) || ! isset( $cached['page'], $cached['state'] ) || $page_id !== (int) $cached['page'] ) {
			return self::result( self::UNCHECKED );
		}

		$checked = isset( $cached['checked'] ) ? (int) $cached['checked'] : 0;
		if ( self::UNLINKED !== $cached['state'] ) {
			return self::result( (string) $cached['state'], isset( $cached['via'] ) ? (string) $cached['via'] : '', $checked );
		}

		$result = self::result( self::UNLINKED, '', $checked );
		$menu   = self::header_menu();
		if ( null !== $menu ) {
			$result['menu_id']   = (int) $menu->term_id;
			$result['menu_name'] = (string) $menu->name;
			$result['in_menu']   = array() !== self::menu_items_linking( (int) $menu->term_id, $page_id );
		}

		return $result;
	}

	/**
	 * Load the home page and record whether it links to the page.
	 *
	 * When the caller's own loopback to this site just failed at transport
	 * level (a timeout, a refused or unresolvable connection), a second one to
	 * the home page would only fail the same way after another 8 seconds, so
	 * `$loopback_failed` records "couldn't load" without fetching.
	 *
	 * @param int  $page_id         Careers page id.
	 * @param bool $force           Measure even when the stored result is
	 *                              under {@see self::FRESH_FOR} seconds old.
	 * @param bool $loopback_failed A loopback to this site just failed at transport level.
	 * @return array{state: string, via: string, menu_id: int, menu_name: string, in_menu: bool, checked: int}
	 */
	public static function measure( $page_id, $force = false, $loopback_failed = false ) {
		$page_id = (int) $page_id;
		$current = self::check( $page_id );
		if ( in_array( $current['state'], array( self::NO_PAGE ), true ) || 'front' === $current['via'] ) {
			return $current;
		}
		if ( ! $force && self::UNCHECKED !== $current['state'] && $current['checked'] > time() - self::FRESH_FOR ) {
			return $current;
		}

		$response = $loopback_failed ? new \WP_Error( 'vakanssi_loopback_failed', 'The site did not answer its own request.' ) : OnboardingWizard::loopback_get( home_url( '/' ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$state = self::UNREACHABLE;
		} else {
			$state = self::html_links_to( (string) wp_remote_retrieve_body( $response ), $page_id ) ? self::LINKED : self::UNLINKED;
		}

		// Deleted first: set_transient() with no expiry keeps an existing
		// timeout row (a result stored by 1.3.5 or earlier expired after a
		// minute), and the new result would then expire with it.
		delete_transient( self::TRANSIENT );
		set_transient(
			self::TRANSIENT,
			array(
				'page'    => $page_id,
				'state'   => $state,
				'via'     => self::LINKED === $state ? 'home' : '',
				'checked' => time(),
			)
		);

		return self::check( $page_id );
	}

	/**
	 * Forget the cached measurement: something that changes what the home
	 * page links to was saved.
	 *
	 * A single transient delete. With nothing cached that is still one
	 * options query, and the Menus screen fires the item hook once per item
	 * (measured: a 30-item menu save went from 210 to 241 queries).
	 *
	 * @return void
	 */
	public static function forget() {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Forget the stored careers-page render check
	 * ({@see OnboardingWizard::verify_careers_page()}): something that can
	 * change what the careers page renders was saved.
	 *
	 * @return void
	 */
	public static function forget_render() {
		delete_transient( OnboardingWizard::VERIFY_TRANSIENT );
	}

	/**
	 * Forget both stored checks: the home-page link check and the
	 * careers-page render check.
	 *
	 * @return void
	 */
	public static function forget_both() {
		self::forget();
		self::forget_render();
	}

	/**
	 * Clear the stored checks whenever what they measured may have changed,
	 * so the Finish screen rarely describes a site that has moved on (a menu
	 * edited in another tab, the careers page's content replaced). One list
	 * for both checks: a save that can change both clears both, a save that
	 * can change one clears that one. A change not listed here leaves the
	 * result as it was, shown with the time it was measured; "Check again"
	 * measures it again. Imports clear the render check themselves
	 * (ImportRunner, after every batch). A careers page that is no longer
	 * published, or a different page set as the careers page, needs no hook:
	 * both stored results name their page and are read only while it is the
	 * published careers page.
	 *
	 * Posts follow one rule ({@see self::forget_for_post()}): a change clears
	 * the checks when it can change what a visitor sees, that is when the
	 * post as it was before the change was published with a type in
	 * {@see self::RENDER_AND_LINK_TYPES} or {@see self::LINK_TYPES}, or the
	 * post as it is after the change is (a published post deleted outright
	 * included). Each side is judged by its own type, so a published page
	 * moved to another post type clears both checks. Drafts, auto-drafts
	 * (Add New), autosaves (revisions) and Save draft never clear them.
	 *
	 * Known limits: activating a plugin network-wide clears only the site
	 * the request runs on; plugin and theme updates, edited theme files, a
	 * page template written straight to post meta, a post type changed
	 * with set_post_type() (a direct database write), and a published post
	 * turned into an attachment through wp_update_post() (core fires the
	 * attachment hooks then, not `transition_post_status` or
	 * `post_updated`) fire none of these hooks. The Finish screen shows when each result was
	 * measured, so a result left standing reads as what it is.
	 *
	 * Runs on every request type: menus and navigation are also saved over
	 * REST and from the Customizer. Only callbacks are registered here; each
	 * one is one or two transient deletes when its hook fires.
	 *
	 * @return void
	 */
	public static function register_invalidation() {
		// Hook names are literals so the inventory tests can read them.
		$forget = array( __CLASS__, 'forget' );
		$both   = array( __CLASS__, 'forget_both' );

		// Both checks. Theme and Customizer: the templates both pages render with.
		add_action( 'switch_theme', $both, 10, 0 );
		add_action( 'customize_save_after', $both, 10, 0 );
		// What the home page and the posts page are, and the addresses links
		// point to: {@see self::BOTH_OPTIONS}, on add as well as update.
		add_action( 'added_option', array( __CLASS__, 'forget_on_site_options' ), 10, 1 );
		add_action( 'updated_option', array( __CLASS__, 'forget_on_site_options' ), 10, 1 );
		// Posts of the two type sets, by the one rule: a status change, an
		// edit (the post as it was and as it is), a deletion (the post as it
		// was before it went).
		add_action( 'transition_post_status', array( __CLASS__, 'forget_on_post_status' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'forget_on_post_updated' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'forget_on_deleted_post' ), 10, 2 );
		// A plugin switched on or off can change any page's output.
		add_action( 'activated_plugin', $both, 10, 0 );
		add_action( 'deactivated_plugin', $both, 10, 0 );

		// The home-page link check only. Classic menus: menu saves, item
		// saves, deletions.
		add_action( 'wp_update_nav_menu', $forget, 10, 0 );
		add_action( 'wp_update_nav_menu_item', $forget, 10, 0 );
		add_action( 'wp_add_nav_menu_item', $forget, 10, 0 );
		add_action( 'wp_delete_nav_menu', $forget, 10, 0 );

		// Menu location assignments live in `theme_mods_{stylesheet}`. Matched
		// by prefix, not by the stylesheet read at boot (a theme switch, or
		// a pinned option, changes it), and on add as well as update: the
		// first save of the mods adds the option.
		add_action( 'added_option', array( __CLASS__, 'forget_on_theme_mods' ), 10, 1 );
		add_action( 'updated_option', array( __CLASS__, 'forget_on_theme_mods' ), 10, 1 );
		// Widgets, classic and block alike, live in `sidebars_widgets` and one
		// `widget_{id_base}` option per widget type (`widget_block` for blocks).
		add_action( 'added_option', array( __CLASS__, 'forget_on_widgets' ), 10, 1 );
		add_action( 'updated_option', array( __CLASS__, 'forget_on_widgets' ), 10, 1 );
	}

	/**
	 * Forget both stored checks when one of {@see self::BOTH_OPTIONS} was
	 * added or saved. A string comparison for every other option.
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public static function forget_on_site_options( $option ) {
		if ( in_array( (string) $option, self::BOTH_OPTIONS, true ) ) {
			self::forget_both();
		}
	}

	/**
	 * Forget the cached measurement when widgets were saved. A string
	 * comparison for every other option.
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public static function forget_on_widgets( $option ) {
		$option = (string) $option;
		// A regex, not strpos( $option, 'widget_' ): NamedLockScopeTest reads a
		// string literal ending in "get_" as half of a GET_LOCK statement.
		if ( 'sidebars_widgets' === $option || 1 === preg_match( '/^widget_/', $option ) ) {
			self::forget();
		}
	}

	/**
	 * The one rule for posts: for the post as it was before the change and
	 * as it is after it, each judged by its own type, forget both checks for
	 * a published post of {@see self::RENDER_AND_LINK_TYPES}, the link check
	 * for a published post of {@see self::LINK_TYPES}, and nothing for a side
	 * that is not published.
	 *
	 * @param string $type_before   Post type before the change.
	 * @param bool   $was_published Published before the change.
	 * @param string $type_after    Post type after the change.
	 * @param bool   $is_published  Published after the change.
	 * @return void
	 */
	public static function forget_for_post( $type_before, $was_published, $type_after, $is_published ) {
		$types = array();
		if ( $was_published ) {
			$types[] = (string) $type_before;
		}
		if ( $is_published ) {
			$types[] = (string) $type_after;
		}
		foreach ( array_unique( $types ) as $type ) {
			if ( in_array( $type, self::RENDER_AND_LINK_TYPES, true ) ) {
				self::forget_both();
			} elseif ( in_array( $type, self::LINK_TYPES, true ) ) {
				self::forget();
			}
		}
	}

	/**
	 * A status change (publish, unpublish, trash, a scheduled post going
	 * live). A first save as an auto-draft or a draft publishes nothing. This
	 * hook knows the post's type after the change only; a type change made
	 * through wp_update_post() also fires `post_updated`, which knows both
	 * (except a change to an attachment: see the known limits in
	 * {@see self::register_invalidation()}).
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public static function forget_on_post_status( $new_status, $old_status, $post ) {
		if ( $new_status !== $old_status && $post instanceof \WP_Post ) {
			self::forget_for_post( $post->post_type, 'publish' === $old_status, $post->post_type, 'publish' === $new_status );
		}
	}

	/**
	 * An edit through wp_update_post() (the editor, Quick Edit, a revision
	 * restore, a plugin that switches a post's type), with the post as it was
	 * and as it is, type included. An autosave of a published post is a
	 * revision, a type on neither list; an autosave of a draft stays a draft,
	 * so it clears nothing either.
	 *
	 * @param int      $post_id     Post id.
	 * @param \WP_Post $post_after  The post after the edit.
	 * @param \WP_Post $post_before The post before the edit.
	 * @return void
	 */
	public static function forget_on_post_updated( $post_id, $post_after, $post_before ) {
		if ( $post_after instanceof \WP_Post && $post_before instanceof \WP_Post ) {
			self::forget_for_post( $post_before->post_type, 'publish' === $post_before->post_status, $post_after->post_type, 'publish' === $post_after->post_status );
		}
	}

	/**
	 * A deletion. wp_delete_post() hands `deleted_post` the post as it was
	 * read before it was deleted, so its status is the one it had: a
	 * published post deleted outright (a forced delete skips the trash), a
	 * template or template part reset, a synced pattern or navigation menu
	 * deleted.
	 *
	 * @param int      $post_id Deleted post id.
	 * @param \WP_Post $post    The post as it was.
	 * @return void
	 */
	public static function forget_on_deleted_post( $post_id, $post ) {
		if ( $post instanceof \WP_Post ) {
			self::forget_for_post( $post->post_type, 'publish' === $post->post_status, $post->post_type, false );
		}
	}

	/**
	 * Forget the cached measurement when a theme's mods (which hold its menu
	 * locations) were saved. A string comparison for every other option.
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public static function forget_on_theme_mods( $option ) {
		if ( 0 === strpos( (string) $option, 'theme_mods_' ) ) {
			self::forget();
		}
	}

	/**
	 * Seconds a submit waits for another one to finish adding the page.
	 */
	const MENU_LOCK_WAIT = 5;

	/**
	 * Append the page to the header menu, unless that menu already links it.
	 *
	 * Idempotent: the page as an item, or a custom link that resolves to it
	 * (relative, other scheme, www), counts as already there.
	 *
	 * Concurrent submits on one site run the check, the insert and the
	 * clean-up one at a time: each takes a MySQL named lock (scoped to this
	 * site's database and table prefix) and waits up to
	 * {@see self::MENU_LOCK_WAIT} seconds for it. A submit that waited then
	 * finds the item the previous one added and adds nothing. A submit that
	 * never gets the lock inserts nothing: it returns true when the menu
	 * already links the page, otherwise a `vakanssi_menu_busy` error (the
	 * Finish screen then says it could not add the page). The lock is
	 * released before this returns, so before the handler redirects and
	 * exits.
	 *
	 * Second line, for an insert made without this lock (the Menus screen,
	 * another plugin):
	 * after inserting, the menu is re-read, the oldest item linking the page
	 * is kept and every newer careers-page item is deleted, not only this
	 * one. Each menu item's cached post meta is dropped before every read,
	 * because a request that read another request's item before core wrote
	 * its meta keeps that empty copy in its own cache and would not see the
	 * item link the page (1.2.2 release QA: 1 duplicate in about 10 bursts
	 * of 6 to 8 submits, before the lock).
	 *
	 * Fires core's `wp_update_nav_menu` once after an insert, as the Menus
	 * screen does (wp-admin/includes/nav-menu.php), so page caches that purge
	 * on a menu save see this one too.
	 *
	 * @param int $page_id Careers page id.
	 * @return true|\WP_Error True when the menu now holds the page.
	 */
	public static function add_to_menu( $page_id ) {
		global $wpdb;

		$page_id = (int) $page_id;
		$menu    = self::header_menu();
		if ( ! self::is_published_page( $page_id ) || null === $menu ) {
			return new \WP_Error( 'vakanssi_no_header_menu', 'No header menu to add the careers page to.' );
		}
		$menu_id = (int) $menu->term_id;

		$lock = vakanssi_lock_name( 'careers_menu' );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::MENU_LOCK_WAIT ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- MySQL named lock (GET_LOCK) so two requests cannot add the careers page to the menu at once; no WordPress API takes a named lock, and a lock result is never cached.
			self::forget_item_meta( $menu_id );
			return array() !== self::menu_items_linking( $menu_id, $page_id )
				? true
				: new \WP_Error( 'vakanssi_menu_busy', 'Another request is adding the careers page to the menu.' );
		}

		try {
			$added = self::insert_once( $menu_id, $page_id );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the MySQL named lock taken above with GET_LOCK; no WordPress API releases a named lock.
		}

		if ( is_wp_error( $added ) ) {
			return $added;
		}
		if ( $added ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own menu-saved action, fired with the arguments wp-admin/includes/nav-menu.php uses.
			do_action( 'wp_update_nav_menu', $menu_id, array() );
		}

		return true;
	}

	/**
	 * The check, the insert and the keep-oldest clean-up, run under the lock.
	 *
	 * @param int $menu_id Menu term id.
	 * @param int $page_id Careers page id.
	 * @return bool|\WP_Error True when this call inserted an item, false when
	 *                        the menu already linked the page.
	 */
	private static function insert_once( $menu_id, $page_id ) {
		self::forget_item_meta( $menu_id );
		if ( array() !== self::menu_items_linking( $menu_id, $page_id ) ) {
			return false;
		}

		$item = wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-object-id' => $page_id,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);

		if ( is_wp_error( $item ) ) {
			return $item;
		}

		self::forget_item_meta( $menu_id );
		$linking = self::menu_items_linking( $menu_id, $page_id );
		if ( array() !== $linking ) {
			$keep = min( $linking );
			foreach ( self::menu_items_linking( $menu_id, $page_id, true ) as $duplicate ) {
				if ( $duplicate > $keep ) {
					wp_delete_post( $duplicate, true ); // Another insert got there first.
				}
			}
		}

		return true;
	}

	/**
	 * Drop this request's cached post meta of every item in the menu, so the
	 * next read loads it from the database. Another request may have written
	 * an item's meta after this one cached it as empty.
	 *
	 * @param int $menu_id Menu term id.
	 * @return void
	 */
	private static function forget_item_meta( $menu_id ) {
		$ids = get_objects_in_term( (int) $menu_id, 'nav_menu' );
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			wp_cache_delete( (int) $id, 'post_meta' );
		}
	}

	/**
	 * The classic menu assigned to the theme's header location, or null.
	 *
	 * Only locations on {@see self::HEADER_LOCATIONS}, in that order, and only
	 * a menu that still exists. Never on a block theme.
	 *
	 * @return \WP_Term|null
	 */
	public static function header_menu() {
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			return null;
		}
		$registered = get_registered_nav_menus();
		$assigned   = get_nav_menu_locations();
		foreach ( self::HEADER_LOCATIONS as $location ) {
			if ( ! isset( $registered[ $location ] ) || empty( $assigned[ $location ] ) ) {
				continue;
			}
			$menu = wp_get_nav_menu_object( (int) $assigned[ $location ] );
			if ( $menu instanceof \WP_Term ) {
				return $menu;
			}
		}

		return null;
	}

	/**
	 * Whether a page's HTML links to the careers page anywhere.
	 *
	 * Reads the `href` of real `<a>` tags with core's HTML Tag Processor
	 * (WordPress 6.2+; the plugin requires 6.6), so comments, `<script>`,
	 * `<style>`, `<textarea>` and `<title>` text (one token each, measured on
	 * 7.1.3), other attributes (`data-href`, `xlink:href`), and a `>` inside
	 * an earlier attribute's value are handled the way a browser handles them.
	 *
	 * The processor does walk into `<template>` and `<noscript>`, so anchors
	 * there are skipped here: template content is inert until a script
	 * clones it, and noscript content is hidden from every visitor with
	 * JavaScript on.
	 *
	 * @param string $html    Rendered page.
	 * @param int    $page_id Careers page id.
	 * @return bool
	 */
	public static function html_links_to( $html, $page_id ) {
		$processor = new \WP_HTML_Tag_Processor( (string) $html );
		$template  = 0; // Depth inside <template> / <noscript>.
		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $processor->get_tag();
			if ( 'TEMPLATE' === $tag || 'NOSCRIPT' === $tag ) {
				$template = max( 0, $template + ( $processor->is_tag_closer() ? -1 : 1 ) );
				continue;
			}
			if ( 'A' !== $tag || $processor->is_tag_closer() || $template > 0 ) {
				continue;
			}
			$href = $processor->get_attribute( 'href' );
			if ( is_string( $href ) && self::href_targets_page( $href, $page_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one link resolves to the page.
	 *
	 * Relative links resolve against the home page. Scheme, a leading `www.`,
	 * default ports, a trailing slash, the fragment and unrelated query
	 * arguments are ignored; `?page_id=N` and `?p=N` match by id.
	 *
	 * @param string $href    The link's URL, already decoded from HTML.
	 * @param int    $page_id Page id.
	 * @return bool
	 */
	public static function href_targets_page( $href, $page_id ) {
		$href = trim( (string) $href );
		if ( '' === $href || '#' === $href[0] ) {
			return false;
		}
		// Any other scheme (mail, phone, script links) never opens the page.
		if ( preg_match( '#^([a-z][a-z0-9+.-]*):#i', $href, $scheme ) && ! in_array( strtolower( $scheme[1] ), array( 'http', 'https' ), true ) ) {
			return false;
		}

		$home = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $home ) || empty( $home['host'] ) ) {
			return false;
		}
		$origin = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );

		if ( 0 === strpos( $href, '//' ) ) {
			$href = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . ':' . $href;
		} elseif ( ! preg_match( '#^https?://#i', $href ) ) {
			if ( '/' === $href[0] ) {
				$href = $origin . $href;
			} else {
				$base = isset( $home['path'] ) ? $home['path'] : '/';
				$href = $origin . trailingslashit( $base ) . preg_replace( '#^(\./)+#', '', $href );
			}
		}

		$link = wp_parse_url( $href );
		if ( ! is_array( $link ) || empty( $link['host'] ) || self::authority( $link ) !== self::authority( $home ) ) {
			return false;
		}

		$link_path = self::path( isset( $link['path'] ) ? $link['path'] : '' );
		$home_path = self::path( isset( $home['path'] ) ? $home['path'] : '' );

		// `?page_id=N` / `?p=N` name the page when sent to this site's front
		// controller (its home address, or index.php there).
		$query = array();
		if ( isset( $link['query'] ) ) {
			wp_parse_str( $link['query'], $query );
		}
		if ( in_array( $link_path, array( $home_path, $home_path . '/index.php' ), true ) ) {
			foreach ( array( 'page_id', 'p' ) as $key ) {
				if ( isset( $query[ $key ] ) && is_string( $query[ $key ] ) && ctype_digit( $query[ $key ] ) && (int) $query[ $key ] === (int) $page_id ) {
					return true;
				}
			}
		}

		$target = wp_parse_url( (string) get_permalink( $page_id ) );
		if ( ! is_array( $target ) || isset( $target['query'] ) ) {
			return false; // Plain permalinks: only the id forms above name the page.
		}
		$target_path = self::path( isset( $target['path'] ) ? $target['path'] : '' );
		if ( $target_path === $home_path ) {
			return false; // The page is the home page; is_front_page() answers that.
		}

		return $link_path === $target_path;
	}

	/**
	 * Ids of the items in a classic menu that link the page: the page as an
	 * item, or a custom link that resolves to it.
	 *
	 * @param int  $menu_id         Menu term id.
	 * @param int  $page_id         Page id.
	 * @param bool $page_items_only Only the page as an item (what
	 *                              {@see add_to_menu()} inserts), never a
	 *                              custom link the owner typed.
	 * @return int[]
	 */
	private static function menu_items_linking( $menu_id, $page_id, $page_items_only = false ) {
		$items = wp_get_nav_menu_items( $menu_id );
		$ids   = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( ( 'post_type' === $item->type && 'page' === $item->object && (int) $page_id === (int) $item->object_id )
				|| ( ! $page_items_only && 'custom' === $item->type && self::href_targets_page( (string) $item->url, $page_id ) ) ) {
				$ids[] = (int) $item->ID;
			}
		}

		return $ids;
	}

	/**
	 * Host (lowercase, without a leading `www.`) plus any non-default port.
	 *
	 * @param array<string, mixed> $parts wp_parse_url() result.
	 * @return string
	 */
	private static function authority( array $parts ) {
		$host = strtolower( (string) $parts['host'] );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;

		return $host . ( in_array( $port, array( 0, 80, 443 ), true ) ? '' : ':' . $port );
	}

	/**
	 * A URL path for comparison: decoded, lowercase ASCII, `.` and `..`
	 * segments resolved as a browser does, no trailing slash.
	 *
	 * @param string $path Raw path.
	 * @return string
	 */
	private static function path( $path ) {
		$segments = array();
		foreach ( explode( '/', strtolower( rawurldecode( (string) $path ) ) ) as $segment ) {
			if ( '..' === $segment ) {
				if ( count( $segments ) > 1 ) {
					array_pop( $segments );
				}
			} elseif ( '.' !== $segment ) {
				$segments[] = $segment;
			}
		}

		return untrailingslashit( implode( '/', $segments ) );
	}

	/**
	 * Whether the id is a published page.
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	private static function is_published_page( $page_id ) {
		return $page_id > 0 && 'page' === get_post_type( $page_id ) && 'publish' === get_post_status( $page_id );
	}

	/**
	 * Whether the page is the site's static front page.
	 *
	 * Asked through core's own answer: get_page_link() returns home_url( '/' )
	 * for the page set as the static front page (wp-includes/link-template.php).
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	private static function is_front_page( $page_id ) {
		return untrailingslashit( (string) get_page_link( (int) $page_id ) ) === untrailingslashit( home_url( '/' ) );
	}

	/**
	 * Build a result array.
	 *
	 * @param string $state   State constant.
	 * @param string $via     For LINKED: 'home' or 'front'.
	 * @param int    $checked When the stored result was measured, or 0.
	 * @return array{state: string, via: string, menu_id: int, menu_name: string, in_menu: bool, checked: int}
	 */
	private static function result( $state, $via = '', $checked = 0 ) {
		return array(
			'state'     => $state,
			'via'       => $via,
			'menu_id'   => 0,
			'menu_name' => '',
			'in_menu'   => false,
			'checked'   => (int) $checked,
		);
	}
}
