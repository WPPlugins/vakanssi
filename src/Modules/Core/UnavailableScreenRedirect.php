<?php
/**
 * Land bookmarked links to a switched-off module's screen somewhere that explains itself.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Core;

use Vakanssi\Admin\Admin;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rescue links into an admin screen whose owning module is switched off.
 *
 * A module that is off registers nothing, so its `?page=` slug is simply not a
 * screen any more and WordPress answers `Sorry, you are not allowed to access
 * this page.` That message is wrong twice over: the user's permissions are
 * fine, and it names no way out. Links into those screens are also emitted from
 * places we cannot retroactively fix, most importantly recruiter notification
 * emails that are already in someone's inbox pointing at
 * `?page=vakanssi-candidates` (see {@see \Vakanssi\Modules\Email\Notifications}).
 *
 * So the rescue lives here, in the one module that can never be switched off,
 * for the same reason {@see \Vakanssi\Modules\Intake\DownloadEndpoint} boots
 * from Core: the surfaces that link to a screen belong to different modules
 * than the screen itself, so no togglable module can own the fallback.
 *
 * Hooked on `admin_page_access_denied` (fired by wp-admin/includes/menu.php
 * right before the "not allowed" `wp_die`) rather than `admin_init`, because
 * that access check runs BEFORE `admin_init` for an unregistered `?page=` slug.
 * {@see \Vakanssi\Modules\Pipeline\PipelineModule::redirect_legacy_pipeline} is
 * the same technique for a retired slug; this is its twin for a live slug whose
 * module is off.
 *
 * Deliberately narrow. It fires only when all three hold:
 *
 * 1. the slug is one this plugin owns and a togglable module registers,
 * 2. that module really is inactive (an active module reaching this hook is a
 *    genuine capability denial and must still `wp_die`), and
 * 3. the user holds a Vakanssi capability, so we are not bouncing a subscriber
 *    who was correctly refused.
 */
final class UnavailableScreenRedirect {

	/**
	 * Admin page slug => the module id that registers it.
	 *
	 * String literals rather than the `::SLUG` constants on purpose, so this
	 * map does not depend on the classes that declare them. A unit test pins
	 * each literal against its constant.
	 *
	 * `vakanssi-import` and `vakanssi-import-csv` are deliberately absent: both
	 * are already covered by {@see Admin::legacy_settings_redirect_url()}, which
	 * is registered from `Admin` and so survives any module toggle.
	 */
	const OWNED_SLUGS = array(
		'vakanssi-candidates'  => 'pipeline',
		'vakanssi-pipeline'    => 'pipeline',
	);

	/**
	 * Query arg carrying the unavailable module id to the landing screen.
	 */
	const QUERY_ARG = 'vakanssi_unavailable';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_page_access_denied', array( $this, 'maybe_redirect' ) );
	}

	/**
	 * The module id whose absence explains this request, or null.
	 *
	 * Pure and testable: pure slug mapping, no capability or module lookup.
	 *
	 * @param array<string, mixed> $get Sanitised request vars; only `page` is read.
	 * @return string|null Module id, or null when the slug is not one of ours.
	 */
	public static function owning_module( array $get ) {
		$page = isset( $get['page'] ) ? (string) $get['page'] : '';

		return isset( self::OWNED_SLUGS[ $page ] ) ? self::OWNED_SLUGS[ $page ] : null;
	}

	/**
	 * Where a rescued request lands.
	 *
	 * @param string $module Module id that is switched off.
	 * @return string Admin URL.
	 */
	public static function landing_url( $module ) {
		return add_query_arg(
			array(
				'page'          => Admin::MENU_SLUG,
				self::QUERY_ARG => sanitize_key( $module ),
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Redirect to Hiring HQ when the requested screen's module is switched off.
	 *
	 * @return void
	 */
	public function maybe_redirect() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only inspection of a bookmarked URL.
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$module = self::owning_module( array( 'page' => $page ) );
		if ( null === $module ) {
			return;
		}

		// An ACTIVE module landing here means the screen exists and the user was
		// genuinely refused. Let core say so. `vakanssi_module_active()` fails
		// open by design, which is the conservative direction here: "cannot
		// tell" leaves the existing behaviour untouched rather than hijacking a
		// real permission denial.
		if ( vakanssi_module_active( $module ) ) {
			return;
		}

		// Never bounce someone who has no business on a hiring screen anyway;
		// they would only be denied again at the destination.
		if ( ! current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
			return;
		}

		wp_safe_redirect( self::landing_url( $module ) );
		exit;
	}
}
