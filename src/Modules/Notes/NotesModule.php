<?php
/**
 * Notes module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Notes;

use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;
use Vakanssi\Rest\Routes\NotesController;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Private internal notes on a candidate: adds and lists notes in the candidate
 * drawer.
 */
final class NotesModule extends AbstractModule {

	/** {@inheritDoc} */
	public function id() {
		return 'notes';
	}

	/** {@inheritDoc} */
	public function label() {
		return __( 'Notes', 'vakanssi' );
	}

	/** {@inheritDoc} */
	public function description() {
		return __( 'Leave private notes on a candidate from the pipeline drawer.', 'vakanssi' );
	}

	/** {@inheritDoc} */
	public function dependencies() {
		return array( 'pipeline' );
	}

	/** {@inheritDoc} */
	public function boot( Container $container ) {
		// REST routes (registered when the REST server boots).
		add_action(
			'vakanssi/rest/register_routes',
			static function ( $server, $c ) {
				( new NotesController( $c ) )->register();
			},
			10,
			2
		);

		// Inject the note thread into the candidate-drawer payload so the panel
		// renders on open without a second request.
		add_filter(
			'vakanssi/rest/application_payload',
			static function ( $payload, $application_id ) use ( $container ) {
				if ( current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
					$payload['collaboration'] = ( new NotesService( null, $container->get( 'audit' ) ) )->build_payload( (int) $application_id );
				}
				return $payload;
			},
			10,
			2
		);

		// The drawer panel island (enqueued only on the pipeline screen).
		add_action( 'admin_enqueue_scripts', array( new NotesAssets(), 'enqueue' ) );
	}
}
