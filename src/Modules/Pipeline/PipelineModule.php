<?php
/**
 * Candidate Inbox & Pipeline module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;
use Vakanssi\Rest\Routes\ApplicationsController;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Candidate Inbox & Pipeline feature: configurable stages, the candidate
 * inbox (admin list table), the applications REST API, and the move/lifecycle
 * services. Depends on Core and Jobs.
 *
 * Stays decoupled from Intake: it assigns the entry stage to new applications by
 * listening for `vakanssi/application/created`, rather than reaching into capture.
 */
final class PipelineModule extends AbstractModule {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'pipeline';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Applications', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'An applications inbox with configurable hiring stages, bulk actions, and a REST API.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array( 'core', 'jobs' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		$stages    = new StageService();
		$pipeline  = new PipelineService( null, $stages, $container->get( 'audit' ) );
		$lifecycle = new ApplicationService();

		// Make sure the default pipeline exists (self-heals if missing).
		add_action( 'admin_init', array( $stages, 'ensure_defaults' ) );

		// One-time brand alignment: stages still wearing the retired default
		// colors follow the rebrand on upgrade (exact color matches only, so
		// user-chosen colors are never touched).
		add_action( 'vakanssi/upgraded', array( $stages, 'migrate_legacy_colors' ) );

		// Redirect the retired Pipeline URL to the merged Candidates board. Hooked on
		// admin_page_access_denied (fired by wp-admin/includes/menu.php right before
		// the "not allowed" wp_die) rather than admin_init, because that access check
		// runs BEFORE admin_init for an unregistered ?page= slug.
		add_action( 'admin_page_access_denied', array( __CLASS__, 'redirect_legacy_pipeline' ) );

		// Assign the entry stage to freshly-captured applications.
		add_action(
			'vakanssi/application/created',
			static function ( $application_id, $candidate_id, $data ) use ( $pipeline ) {
				$job_id = isset( $data['job_id'] ) ? (int) $data['job_id'] : 0;
				$pipeline->assign_initial( (int) $application_id, $job_id );
			},
			10,
			3
		);

		// Candidate inbox admin screen + the Kanban board.
		( new InboxPage( $stages, $pipeline, $lifecycle, $container->get( 'authz' ) ) )->register();
		( new PipelinePage() )->register();

		// Pipeline stage editor (Settings → Pipeline).
		( new StagesSettingsPage() )->register();

		// Manual "Add application" screen (Hiring → Add Application).
		( new AddApplicationPage() )->register();

		// Applications CSV export (List view button → admin-post stream).
		( new ApplicationsExport() )->register();

		// Printable application sheet (drawer + row action → print / save as PDF).
		( new ApplicationSheet() )->register();

		// REST API (registered when the REST server boots).
		add_action(
			'vakanssi/rest/register_routes',
			static function ( $server, $c ) {
				( new ApplicationsController( $c ) )->register();
			},
			10,
			2
		);
	}

	/**
	 * Compute the merged-screen URL for a request to the retired Pipeline page.
	 *
	 * Pure and testable: returns null when the request is not for the old slug.
	 *
	 * @param array<string, mixed> $get Sanitised request vars: `page`, `job`, `stage`, `s`, `open`.
	 * @return string|null Redirect URL, or null when no redirect applies.
	 */
	public static function legacy_redirect_url( array $get ) {
		if ( ! isset( $get['page'] ) || PipelinePage::SLUG !== $get['page'] ) {
			return null;
		}
		$args = array(
			'page' => InboxPage::SLUG,
			'view' => 'board',
		);
		foreach ( array( 'job', 'stage', 's', 'open' ) as $key ) {
			if ( isset( $get[ $key ] ) && '' !== $get[ $key ] ) {
				$args[ $key ] = sanitize_text_field( (string) $get[ $key ] );
			}
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Redirect the retired `vakanssi-pipeline` URL to the merged Candidates board.
	 *
	 * @return void
	 */
	public static function redirect_legacy_pipeline() {
		$get = array();
		foreach ( array( 'page', 'job', 'stage', 's', 'open' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect of a bookmarked URL.
			if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
				$get[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		$url = self::legacy_redirect_url( $get );
		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}
}
