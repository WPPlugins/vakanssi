<?php
/**
 * Land hiring-only staff in the hiring workspace, not the WordPress dashboard.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vakanssi's roles (Recruiter, Hiring Manager, HR) already see almost nothing of
 * WordPress: they hold only `read` plus hiring capabilities, so no Posts, Media,
 * Appearance, Plugins, or Settings menus appear. The two bits of stock WordPress
 * that still greet them are the generic Dashboard they land on at login (with its
 * Quick Draft and WordPress news widgets) and, in theory, the welcome panel.
 *
 * This makes the first impression match the product: a hiring-only user is sent
 * straight to Hiring HQ on login, and if they do open the Dashboard the generic
 * core widgets are quieted. It is deliberately soft, not a lockdown: Profile is
 * left alone (they need it to set a password), wp-admin is not blocked, and the
 * admin bar is untouched.
 *
 * "Hiring-only" means they can reach Hiring HQ but are not also a content editor
 * or administrator, so a user who happens to hold a Vakanssi role ON TOP of an
 * editing role is never pulled away from their real work. Both the classification
 * and the destination are filterable so a site owner can opt a user out.
 */
final class HiringWorkspace {

	/**
	 * Core dashboard widgets quieted for hiring-only users. Third-party widgets
	 * are left in place — only WordPress's own generic panels are removed.
	 */
	const CORE_WIDGETS = array(
		'dashboard_right_now',
		'dashboard_activity',
		'dashboard_quick_press',
		'dashboard_primary',
		'dashboard_secondary',
		'dashboard_site_health',
		'network_dashboard_right_now',
		'dashboard_php_nag',
	);

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'login_redirect', array( $this, 'redirect_login' ), 10, 3 );
		add_action( 'wp_dashboard_setup', array( $this, 'quiet_dashboard' ), 99 );
	}

	/**
	 * Send a hiring-only user to Hiring HQ instead of the WordPress dashboard,
	 * but only when they did not ask for a specific destination themselves.
	 *
	 * @param string             $redirect_to           Where login is about to send them.
	 * @param string             $requested_redirect_to The `redirect_to` from the login form.
	 * @param \WP_User|\WP_Error $user                The authenticated user (or an error).
	 * @return string
	 */
	public function redirect_login( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! ( $user instanceof \WP_User ) ) {
			return $redirect_to;
		}
		if ( ! $this->is_pure_hiring_user( $user ) ) {
			return $redirect_to;
		}

		// Respect a deep link the user (or a plugin) explicitly requested; only
		// override the plain "go to wp-admin" default landing.
		$requested = (string) $requested_redirect_to;
		$defaults  = array( '', admin_url(), admin_url( 'index.php' ), untrailingslashit( admin_url() ) );
		if ( ! in_array( $requested, $defaults, true ) ) {
			return $redirect_to;
		}

		$url = admin_url( 'admin.php?page=' . Admin::MENU_SLUG );

		/**
		 * Filter where a hiring-only user lands after login.
		 *
		 * @param string $url     The Hiring HQ URL.
		 * @param int    $user_id The user id.
		 */
		return (string) apply_filters( 'vakanssi/admin/workspace_url', $url, $user->ID );
	}

	/**
	 * Remove the generic core dashboard widgets (and the welcome panel) for a
	 * hiring-only user, so a Dashboard they open by hand is clean rather than full
	 * of blog-authoring panels.
	 *
	 * @return void
	 */
	public function quiet_dashboard() {
		$user = wp_get_current_user();
		if ( ! $this->is_pure_hiring_user( $user ) ) {
			return;
		}

		/**
		 * Filter whether the core dashboard widgets are quieted for this user.
		 *
		 * @param bool $quiet   Whether to remove the core widgets.
		 * @param int  $user_id The user id.
		 */
		if ( ! apply_filters( 'vakanssi/admin/quiet_dashboard', true, $user->ID ) ) {
			return;
		}

		foreach ( self::CORE_WIDGETS as $widget ) {
			foreach ( array( 'normal', 'side', 'column3', 'column4', 'advanced' ) as $context ) {
				remove_meta_box( $widget, 'dashboard', $context );
			}
		}

		remove_action( 'welcome_panel', 'wp_welcome_panel' );
	}

	/**
	 * Whether a user can reach Hiring HQ but is not also a content editor or an
	 * administrator. Filterable so a site owner can opt a specific user out.
	 *
	 * @param \WP_User|int $user User or id.
	 * @return bool
	 */
	public function is_pure_hiring_user( $user ) {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user || 0 === (int) $user->ID ) {
			return false;
		}

		$can_hire        = user_can( $user, Capabilities::VIEW_APPLICATIONS );
		$also_edits_site = user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_options' );
		$pure            = $can_hire && ! $also_edits_site;

		/**
		 * Filter whether a user is treated as hiring-only (soft-landed in Hiring HQ
		 * with a quieted dashboard).
		 *
		 * @param bool $pure    Whether the user is hiring-only.
		 * @param int  $user_id The user id.
		 */
		return (bool) apply_filters( 'vakanssi/admin/pure_hiring_user', $pure, (int) $user->ID );
	}
}
