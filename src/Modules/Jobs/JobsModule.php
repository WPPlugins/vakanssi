<?php
/**
 * Jobs & Careers module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Abilities\AbilitiesBootstrap;
use Vakanssi\Abilities\JobAbilities;
use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Jobs & Careers feature: job post type, taxonomies, structured fields,
 * Google-for-Jobs schema, and the front-end careers shortcodes.
 *
 * Depends on Core. Booting registers each sub-component's hooks and handles the
 * one-shot rewrite-rule flush requested at activation (the CPT's permalinks are
 * only known once it has registered on `init`).
 */
final class JobsModule extends AbstractModule {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'jobs';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Jobs & Careers', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'Job listings, departments, a branded careers page, and Google-for-Jobs structured data.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array( 'core' );
	}

	/**
	 * Jobs is the content foundation — the CPT, taxonomies, careers page, and
	 * structured data that Intake, Applications, and every other module build on
	 * (they declare `jobs` as a dependency). There is no meaningful use of the
	 * plugin without it, so it is pinned on like Core rather than being a footgun
	 * that silently cascades the whole product off.
	 *
	 * @return bool
	 */
	public function is_togglable() {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		$fields      = new JobFields();
		$eligibility = new JobEligibility( $fields );

		( new JobPostType() )->register();
		// Sample jobs from the setup wizard: a non-public status, so no
		// visitor, crawler or apply POST reaches them; staff can preview.
		( new SampleJobs() )->register();
		( new JobTaxonomies() )->register();
		$fields->register();
		( new LocationTermSync() )->register();
		( new JobPostingSchema( $fields, $eligibility ) )->register();
		( new SearchVisibility( $fields ) )->register();
		( new JobDetails( $fields ) )->register();
		$shortcodes = new Shortcodes( $fields );
		$shortcodes->register();
		( new JobsBlock( $shortcodes ) )->register();
		( new Builders\BuilderIntegrations() )->register();
		( new CareersArchive() )->register();

		// A job that closes because its date passed edits no post, so nothing a
		// page cache listens to fires and the stale page keeps being served.
		( new ExpiryPurge() )->register();

		// Page 2 of a careers page used to canonicalise back to page 1, so the
		// roles only listed there dropped out of search.
		( new CareersPageCanonical() )->register();

		// Two narrow fixes for sites running Polylang. Not multilingual support:
		// a translated job used to inherit no fields at all, so it never expired.
		( new PolylangJobFields() )->register();
		( new SingleJobTemplate() )->register();
		// Block themes: a "Careers" page template where the title and the
		// listing share one column; the wizard's careers page gets it.
		( new CareersPageTemplate() )->register();
		( new SeoCoexistence() )->register();
		// Title, description and image when a job link is shared.
		( new SocialPreview() )->register();
		( new JobsAdminColumns() )->register();
		( new JobDuplicator() )->register();
		( new JobDataReaper() )->register();
		( new PermalinkConflicts() )->register();
		( new LegacyBlockThemeArchive() )->register();

		// AI assistants (WordPress 6.9+ Abilities API): list, read and draft
		// jobs, with the same permissions as the REST API for jobs. On an
		// older WordPress this hooks nothing.
		( new AbilitiesBootstrap() )->add( array( new JobAbilities(), 'register' ) );

		// Flush rewrite rules once, after the CPT/taxonomies have registered.
		add_action( 'init', array( $this, 'maybe_flush_rewrites' ), 99 );
	}

	/**
	 * Flush rewrite rules when something flagged it, or when the set of active
	 * modules changed since the last flush, then record both.
	 *
	 * Modules register front-end routes of their own, and WordPress only serves
	 * a route that is in the stored rules. The flag covers the changes that
	 * set it (activation, an upgrade, a module toggle, a permalink-base edit);
	 * the module set covers the ones that do not pass through any of those,
	 * such as a module becoming available or unavailable without an admin
	 * action, which otherwise left its route answering 404 until someone
	 * re-saved the permalinks.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrites() {
		$modules = self::active_module_signature();

		if ( vakanssi_option( 'flush_rewrites' ) || vakanssi_option( 'rewrite_modules' ) !== $modules ) {
			flush_rewrite_rules( false );
			vakanssi_update_option( 'flush_rewrites', '' );
			// Autoloaded: this comparison runs on every request.
			vakanssi_update_option( 'rewrite_modules', $modules, true );
		}
	}

	/**
	 * The ids of the modules active on this request, sorted and comma-joined.
	 *
	 * @return string Empty when the registry cannot be reached.
	 */
	private static function active_module_signature() {
		$container = \Vakanssi\Core\Plugin::instance()->container();
		if ( ! $container instanceof \Vakanssi\Core\Container || ! $container->has( 'modules' ) ) {
			return '';
		}

		$registry = $container->get( 'modules' );
		$active   = array();
		foreach ( array_keys( (array) $registry->all() ) as $id ) {
			if ( $registry->is_active( $id ) ) {
				$active[] = (string) $id;
			}
		}
		sort( $active );

		return implode( ',', $active );
	}
}
