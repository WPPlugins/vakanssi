<?php
/**
 * Plugin orchestrator / service locator.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Core\Modules\ModuleRegistry;
use Vakanssi\Database\Migrator;
use Vakanssi\Rest\Server as RestServer;
use Vakanssi\Security\AuthorizationPolicy;
use Vakanssi\Security\Capabilities;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Security\Roles;
use Vakanssi\Admin\Admin;
use Vakanssi\Admin\OnboardingWizard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots the plugin: builds the container, registers core services, runs upgrade
 * sync, and loads active modules.
 *
 * This is the single composition root. Feature code resolves collaborators from
 * the container rather than instantiating them directly, which keeps boundaries
 * clean and the system testable.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Whether boot() has already run (guards against double-boot).
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Private constructor — use {@see Plugin::instance()}.
	 */
	private function __construct() {
		$this->container = new Container();
	}

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Access the service container.
	 *
	 * @return Container
	 */
	public function container() {
		return $this->container;
	}

	/**
	 * Convenience accessor: resolve a service from the container.
	 *
	 * @param string $id Service identifier.
	 * @return mixed
	 */
	public function get( $id ) {
		return $this->container->get( $id );
	}

	/**
	 * Boot the plugin. Idempotent.
	 *
	 * @return void
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Before any string of ours is translated: a community translation
		// whose placeholders do not fit must not crash a screen.
		\Vakanssi\Support\TranslationGuard::register();

		$this->register_services();

		// Keep schema/roles in sync after a plugin file update (no reactivation
		// needed). Also on `init` (not just `admin_init`): front-end submissions,
		// REST requests, and cron all run before an admin necessarily loads
		// wp-admin, and would otherwise execute new code against the old schema
		// until someone does. The check itself is version-guarded and cheap
		// (a handful of option reads) when already current, so this adds
		// negligible cost per request.
		add_action( 'admin_init', array( $this, 'maybe_upgrade' ) );
		add_action( 'init', array( $this, 'maybe_upgrade' ) );

		// Translations load just-in-time on first use, from WP_LANG_DIR (a
		// wordpress.org pack) and from any folder registered for the domain.
		// WordPress registers a plugin's Domain Path by itself only from 6.8.

		// REST routes register on the dedicated hook.
		add_action( 'rest_api_init', array( $this->get( 'rest' ), 'register_routes' ) );

		// Multisite: make a site deletion also remove that site's Vakanssi tables
		// and CVs. WordPress only drops the tables it created, so without this a
		// deleted site's candidate PII survives in the database indefinitely.
		// No-ops on single-site installs.
		( new Multisite() )->register();

		// Brand design tokens — registered (never enqueued) on admin and
		// front-end so any surface can depend on the `vakanssi-tokens` handle.
		( new DesignTokens() )->register();

		// Discover and boot the active modules.
		$this->get( 'modules' )->load();

		// Menu-count cache invalidation must run on every request type (admin,
		// REST, front-end, cron) since the mutations that invalidate it — a new
		// application, a pipeline stage move — most commonly arrive via the REST
		// API (board drag), where is_admin() is false. See Admin::register_cache_invalidation().
		$this->get( 'admin' )->register_cache_invalidation();

		// The ATS candidate import keeps uploads in protected storage: their
		// daily clean-up and the personal-data eraser that finds them run on
		// every request, whether or not the Import module that wrote them
		// still runs.
		\Vakanssi\Modules\Import\Ats\AtsStore::register_upkeep();

		// Stage-event log maintenance runs on every request type.
		( new \Vakanssi\Modules\Pipeline\StageEventLogger() )->register();

		// The setup wizard's cached "does the home page link the careers
		// page?" result goes stale when menus, navigation or pages change, and
		// those are saved over REST and the Customizer too.
		\Vakanssi\Admin\CareersPageReach::register_invalidation();

		// A storage check an older version recorded may describe a different
		// folder or rules; check again on the next owner, cron or CLI request.
		add_action( 'vakanssi/upgraded', array( new ProtectedStorage(), 'forget_verification' ) );

		// Whether the Getting-started storage step may hold this site's
		// checklist open is decided once, here or at install, never while a
		// screen renders.
		add_action( 'vakanssi/upgraded', array( \Vakanssi\Admin\Admin::class, 'decide_storage_step_exemption_on_upgrade' ) );

		// Admin shell only in wp-admin.
		if ( is_admin() ) {
			$this->get( 'admin' )->register();
			( new OnboardingWizard() )->register();
			( new \Vakanssi\Admin\SampleContent() )->register();
			( new \Vakanssi\Admin\SiteHealth() )->register();
			( new \Vakanssi\Admin\DeletedSites() )->register();
		}

		/**
		 * Fires once the plugin has finished booting.
		 *
		 * Every active module has already booted by now, so this is too late
		 * to register a module: one added here reads as active but its boot()
		 * never runs. Register modules on `vakanssi/modules/register`, which
		 * fires inside the module load above; use this hook for services and
		 * for hooking into the running site.
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'vakanssi/booted', $this );
	}

	/**
	 * Register the core services into the container.
	 *
	 * Everything is a lazily-resolved singleton so nothing is constructed until
	 * first use, keeping the boot path cheap.
	 *
	 * @return void
	 */
	private function register_services() {
		$c = $this->container;

		$c->instance( 'plugin', $this );

		$c->singleton(
			'capabilities',
			static function () {
				return new Capabilities();
			}
		);

		$c->singleton(
			'roles',
			static function ( Container $c ) {
				return new Roles( $c->get( 'capabilities' ) );
			}
		);

		$c->singleton(
			'authz',
			static function () {
				return new AuthorizationPolicy();
			}
		);

		$c->singleton(
			'migrator',
			static function () {
				return new Migrator();
			}
		);

		$c->singleton(
			'storage',
			static function () {
				return new ProtectedStorage();
			}
		);

		$c->singleton(
			'audit',
			static function () {
				return new AuditLogger();
			}
		);

		$c->singleton(
			'modules',
			static function ( Container $c ) {
				return new ModuleRegistry( $c );
			}
		);

		$c->singleton(
			'rest',
			static function ( Container $c ) {
				return new RestServer( $c );
			}
		);

		$c->singleton(
			'admin',
			static function ( Container $c ) {
				return new Admin( $c );
			}
		);

		$c->singleton(
			'settings_tabs',
			static function ( Container $c ) {
				return new \Vakanssi\Admin\SettingsRegistry( $c );
			}
		);
	}

	/**
	 * Keep schema, roles, and version metadata in sync after a file update.
	 *
	 * Each concern is gated on its OWN revision, not the plugin version, so a
	 * stale or partially-applied state self-heals even when the plugin version
	 * happens to match:
	 *   - the migrator self-guards on the schema revision (cheap when current);
	 *   - roles re-install only when the role revision changes;
	 *   - the plugin-version bookkeeping/hook fire only on a version change.
	 *
	 * Every revision marker here is written AFTER the work it gates, never
	 * before: a marker persisted up front turns any fatal or timeout in the
	 * work that follows into a permanently skipped upgrade step.
	 *
	 * Runs on both `init` and `admin_init` so front-end, REST, and cron requests
	 * self-heal a stale schema/version without needing an admin to load
	 * wp-admin first (activation still covers a fresh install).
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		// A site activation never ran for provisions itself here, once.
		//
		// register_activation_hook() fires for ONE site: the one the plugin was
		// activated on. Network-activate it and no other site of the network ever
		// runs Activator::activate(); nor does a site created afterwards. Those
		// sites used to get only the two steps below, which left the CV storage
		// guards unwritten until the first candidate uploaded a file — so the
		// .htaccess arrived after the thing it protects, and on a subdirectory
		// network that directory is inside the docroot.
		//
		// `installed_at` is the marker because Activator sets it and nothing else
		// does, so its absence means activation never ran here. Guarding on it
		// keeps this to one pass per site: provision() is idempotent, but it is
		// not free, and this runs on every init.
		if ( false === vakanssi_option( 'installed_at' ) ) {
			( new Activator() )->provision();
			return;
		}

		// Schema: always invoke; Migrator::migrate() returns early when current.
		// Its return value says whether the schema is genuinely at the current
		// revision, which the upgrade hook below depends on.
		$migrated = $this->get( 'migrator' )->migrate();

		// Roles/capabilities: re-sync only when the role revision changed.
		$roles         = $this->get( 'roles' );
		$role_revision = $roles->revision();
		if ( vakanssi_option( 'roles_version' ) !== $role_revision ) {
			$roles->install();
			vakanssi_update_option( 'roles_version', $role_revision );
		}

		// Version bookkeeping + upgrade hook, only on an actual version change —
		// and only once the schema those upgrade callbacks read and write is
		// actually in place. An incomplete migration leaves the version alone so
		// the next request retries both halves together.
		// A same-version swap to a copy of the plugin that creates a different
		// set of tables (and so ships different modules) needs this path as much
		// as a version change does: a module's front-end route is only in the
		// stored rewrite rules after a flush. `upgraded_tables` is recorded with
		// the version, at the end, so an interrupted pass retries here too.
		$tables = Migrator::table_set_signature();
		if ( $migrated && ( vakanssi_option( 'version' ) !== VAKANSSI_VERSION || vakanssi_option( 'upgraded_tables' ) !== $tables ) ) {
			/**
			 * Fires while an in-place version upgrade is applied: after the
			 * schema migration completed, before the new version is recorded.
			 * Also fires when the plugin's files were replaced at the same
			 * version by a copy that creates a different set of tables.
			 *
			 * Listeners must be idempotent. The version is recorded only once
			 * every listener has returned, so an upgrade interrupted by a fatal
			 * or a timeout re-fires this hook on the next request rather than
			 * losing the repairs behind the failure.
			 *
			 * @param string $version The version upgraded to.
			 */
			do_action( 'vakanssi/upgraded', VAKANSSI_VERSION );

			// A new version may register rewrite rules (a module's own front-end
			// route) that a plain plugin update would not flush. Flag a one-shot
			// flush so JobsModule::maybe_flush_rewrites rebuilds them on this init.
			vakanssi_update_option( 'flush_rewrites', '1' );

			// Recorded LAST, deliberately — the same order Migrator::migrate()
			// and the roles_version block above use. Several callbacks hang off
			// the hook, some of them long-running; writing the version first
			// meant a fatal or a max_execution_time anywhere in that chain left
			// the version already bumped, so this `if` never matched again and
			// every one-shot repair (and the rewrite flush) was skipped
			// permanently. Writing it last makes an interrupted upgrade retry on
			// the next request instead. Re-firing is cheap: each callback is
			// idempotent, and a heavy one carries its own completion flag (see
			// LegacyCleanup::purge_orphan_rows_once()).
			vakanssi_update_option( 'upgraded_tables', $tables, true );
			vakanssi_update_option( 'version', VAKANSSI_VERSION );
		}
	}
}
