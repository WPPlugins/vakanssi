<?php
/**
 * Activation handler.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

use Vakanssi\Database\Migrator;
use Vakanssi\Modules\Jobs\PermalinkBase;
use Vakanssi\Security\Capabilities;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Security\Roles;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs once on plugin activation.
 *
 * Creates the custom tables, installs roles/capabilities, provisions the
 * protected file directory, and records install metadata. Every step is
 * idempotent so re-activation is safe. Collaborators are constructed directly
 * (not via the container) because activation runs in a minimal bootstrap context.
 */
final class Activator {

	/**
	 * Perform activation: provision this site, then do the activation-moment
	 * bookkeeping that only makes sense when a person clicked Activate.
	 *
	 * @return void
	 */
	public function activate() {
		$this->provision();

		// 6. Trigger the first-run setup wizard on the next admin page load, unless
		// setup was already completed on a prior install. The transient stores the
		// activating user's id (and is short-lived) so only that admin is
		// redirected — never a colleague who loads wp-admin within the window.
		// WP-CLI activations have no user (id 0) and set nothing.
		if ( ! vakanssi_option( 'onboarded' ) && get_current_user_id() > 0 ) {
			set_transient( 'vakanssi_activation_redirect', get_current_user_id(), MINUTE_IN_SECONDS );
		}

		/**
		 * Fires at the end of activation, after schema/roles/storage are ready.
		 */
		do_action( 'vakanssi/activated' );
	}

	/**
	 * Everything a site needs in place before it can be used, split out of
	 * activate() so a site activation never ran for can get it too.
	 *
	 * Activation fires once, for the site the plugin was activated on
	 * (`register_activation_hook`). Network-activate it and every other site of the network
	 * never runs activate() at all; nor does a site created afterwards. Those
	 * sites were provisioned lazily by Plugin::maybe_upgrade(), which covered
	 * the schema and the roles and stopped there.
	 *
	 * Storage is the part that mattered. ensure() is what writes the .htaccess
	 * and index.php guards into the CV directory, and on such a site nothing
	 * called it until the first candidate uploaded a CV, so the guards arrived
	 * after the first file they were meant to protect. On a subdirectory network
	 * that directory is inside the docroot, the exposure v0.33.32 taught the
	 * plugin to detect, and detection is no use on a site where it never ran.
	 *
	 * Every step is idempotent, which is what makes it safe to run from the lazy
	 * path on every request: the expensive ones (schema, roles) already
	 * short-circuit when current, and no step makes an HTTP request.
	 *
	 * The wizard redirect deliberately stays in activate(): it belongs to the
	 * moment a person clicked Activate, and firing it from a front-end request on
	 * a subsite would redirect whoever happened to load a page next.
	 *
	 * @return void
	 */
	public function provision() {
		// 1. Create/upgrade the schema.
		( new Migrator() )->migrate( true );

		// 2. Install roles + capabilities and grant administrators the full set.
		$roles = new Roles( new Capabilities() );
		$roles->install();
		vakanssi_update_option( 'roles_version', $roles->revision() );

		// 3. Provision protected storage with host-agnostic guards. No HTTP
		// check here: it is a loopback request, and activation makes none. It
		// has never run, so the first ensure() of a request allowed to make it
		// (a plugin screen or Site Health for a settings manager, cron, WP-CLI)
		// runs it, and the storage warning follows on the plugin's screens.
		( new ProtectedStorage() )->ensure_guards();

		// 3b. Seed the default pipeline stages.
		( new \Vakanssi\Modules\Pipeline\StageService() )->ensure_defaults();

		// 3c. Schedule the daily data-retention purge.
		\Vakanssi\Modules\Privacy\PrivacyModule::ensure_scheduled();

		// 3d. On first install, avoid a rewrite collision: if something else
		// (another jobs plugin, a page) already claims the default /jobs/ base,
		// every Vakanssi job permalink would 404. Other active plugins have
		// registered their post types by the time activation runs, so pick the
		// first free base now and tell the admin once. Never overrides a choice
		// the user has already made (the settings key exists after any save).
		$settings = (array) get_option( 'vakanssi_settings', array() );
		if ( ! array_key_exists( 'permalink_base', $settings ) && array() !== PermalinkBase::conflicts( PermalinkBase::DEFAULT_BASE ) ) {
			$base                       = PermalinkBase::first_free();
			$settings['permalink_base'] = $base;
			update_option( 'vakanssi_settings', $settings );
			\Vakanssi\Modules\Jobs\PermalinkConflicts::remember_autoselected( $base, PermalinkBase::DEFAULT_BASE, WEEK_IN_SECONDS );
		}

		// 4. Record install metadata. First, while "no install record yet"
		// still means a fresh install: whether the Getting-started storage
		// step may hold this site's checklist open (never exempt when fresh).
		\Vakanssi\Admin\Admin::decide_storage_step_exemption( false === vakanssi_option( 'installed_at' ) );
		if ( false === vakanssi_option( 'installed_at' ) ) {
			vakanssi_update_option( 'installed_at', current_time( 'mysql', true ) );
		}
		vakanssi_update_option( 'version', VAKANSSI_VERSION );
		// Recorded with the version, as Plugin::maybe_upgrade() does, so the
		// request after activation does not mistake a fresh install for a
		// same-version swap and re-run the upgrade path.
		vakanssi_update_option( 'upgraded_tables', \Vakanssi\Database\Migrator::table_set_signature(), true );

		// 5. Flag a rewrite-rule flush; performed on the next `init` once the job
		// post type and taxonomies have registered (their permalinks need them).
		vakanssi_update_option( 'flush_rewrites', '1' );
	}
}
