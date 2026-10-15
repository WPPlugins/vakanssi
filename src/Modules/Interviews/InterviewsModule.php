<?php
/**
 * Interviews module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Interviews;

use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;
use Vakanssi\Rest\Routes\InterviewsController;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recruiter-driven interview scheduling: create a fixed-time interview, email a
 * calendar (.ics) invite, cancel, and reschedule.
 *
 * `boot()` always runs when it is switched on. It attaches to the pipeline
 * drawer purely through public hooks (the drawer-payload filter and the JS
 * drawer slot). The `interviews` table and the `SCHEDULE_INTERVIEW` capability
 * are part of the core schema and roles.
 */
final class InterviewsModule extends AbstractModule {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'interviews';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Interviews', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'Schedule interviews and send calendar invites from the candidate drawer.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array( 'pipeline' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		// REST routes (registered when the REST server boots).
		add_action(
			'vakanssi/rest/register_routes',
			static function ( $server, $c ) {
				( new InterviewsController( $c ) )->register();
			},
			10,
			2
		);

		// Inject this application's interviews into the candidate-drawer payload so
		// the panel renders on open without a second request.
		add_filter(
			'vakanssi/rest/application_payload',
			static function ( $payload, $application_id ) {
				if ( current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
					$payload['interviews'] = ( new InterviewService() )->build_payload( (int) $application_id );
				}
				return $payload;
			},
			10,
			2
		);

		// The drawer panel island (enqueued only on the pipeline screen).
		add_action( 'admin_enqueue_scripts', array( new InterviewAssets(), 'enqueue' ) );

		// Interview defaults settings screen.
		( new InterviewSettingsPage() )->register();
	}
}
