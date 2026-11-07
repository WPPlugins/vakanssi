<?php
/**
 * Core module (always on).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Core;

use Vakanssi\Admin\HiringWorkspace;
use Vakanssi\Admin\SharedAdminAssets;
use Vakanssi\Admin\ReviewPrompt;
use Vakanssi\Admin\StoredSettingNotices;
use Vakanssi\Core\Container;
use Vakanssi\Core\LegacyCleanup;
use Vakanssi\Core\Modules\AbstractModule;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Modules\Intake\DownloadEndpoint;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The always-on foundation module.
 *
 * Core is non-togglable; it is the anchor every feature module (Jobs,
 * Intake, …) declares as a dependency. It boots the pieces that must run
 * whichever modules are on: one-time upgrade repairs, the shared admin script
 * seam, the hiring workspace landing, the CV download endpoint and the
 * redirect for a switched-off module's screen.
 */
final class CoreModule extends AbstractModule {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'core';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Core', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'Foundation services: data layer, REST API, roles. Always active.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_togglable() {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		// One-time upgrade repairs: retired cron hook names (across the plugin's
		// wpats -> hirepress -> vakanssi rename history) and orphan
		// application_meta/emails rows left by application-delete paths older
		// than the current full cascade. See LegacyCleanup's own doc comment.
		$legacy_cleanup = new LegacyCleanup( $container->get( 'audit' ) );
		add_action( 'vakanssi/upgraded', array( $legacy_cleanup, 'clear_legacy_cron' ) );
		add_action( 'vakanssi/upgraded', array( $legacy_cleanup, 'purge_orphan_rows_once' ) );

		// The shared vakanssi.api / vakanssi.ui seam every conflict-safe island
		// depends on (register-only; see SharedAdminAssets's own doc comment).
		( new SharedAdminAssets() )->register();

		// Warn admins when a stored setting is not in effect on this site
		// (an anti-spam provider it cannot run, a visibility setting nothing
		// enforces), so the site's real behaviour is never silent.
		( new StoredSettingNotices() )->register();

		// Ask a settings manager for a wordpress.org review once the plugin has
		// done real work here; Vakanssi screens only, and every choice sticks.
		( new ReviewPrompt() )->register();

		// Land hiring-only staff (a Vakanssi role and nothing more) in Hiring HQ
		// at login and quiet the generic WordPress dashboard for them, so the
		// first thing a recruiter sees is the hiring workspace, not blog widgets.
		// Registered here (not gated to admin) because login_redirect fires on
		// wp-login.php; the callbacks self-gate on the hiring-only check.
		( new HiringWorkspace() )->register();

		// The authenticated CV download endpoint. Its class lives under
		// Modules\Intake (intake is what puts the files there) but it boots
		// here, from the one module that can never be switched off, because
		// every surface that LINKS to it belongs to a different module:
		// Applications (CandidatesListTable) and the applications REST route.
		// While it booted from
		// IntakeModule, turning intake off left all of those links pointing at
		// an admin-post action with no listener: a blank 200, no error, with
		// the CVs still on disk. Reading a stored file is not intake.
		( new DownloadEndpoint(
			new FileRepository(),
			new ProtectedStorage(),
			$container->get( 'authz' ),
			$container->get( 'audit' )
		) )->register();

		// Same reasoning one step further out: a switched-off module's SCREEN
		// stops being a screen, so every bookmark and every already-delivered
		// notification email pointing at it gets "you are not allowed to access
		// this page" — wrong about the cause and silent about the way out.
		// Boots from Core because the links live in other modules than the
		// screens do; see the class doc comment.
		( new UnavailableScreenRedirect() )->register();

		/**
		 * Fires when the core module boots. Extensions can safely assume the
		 * container and core services are available at this point.
		 *
		 * @param Container $container Service container.
		 */
		do_action( 'vakanssi/core/booted', $container );
	}
}
