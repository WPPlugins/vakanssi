<?php
/**
 * Base REST controller.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Rest;

use Vakanssi\Core\Container;
use Vakanssi\Database\Repositories\ActivityRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base class for the plugin's REST controllers.
 *
 * Provides the shared namespace and reusable permission callbacks so every route
 * is capability-checked. Subclasses implement {@see register()} to declare routes
 * via `register_rest_route()`.
 */
abstract class AbstractController {

	/**
	 * REST namespace for all plugin routes.
	 */
	const NAMESPACE = 'vakanssi/v1';

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	protected $container;

	/**
	 * Constructor.
	 *
	 * @param Container $container Service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Register this controller's routes. Called on `rest_api_init`.
	 *
	 * @return void
	 */
	abstract public function register();

	/**
	 * Build a permission callback that requires a capability.
	 *
	 * @param string $capability Capability the user must have.
	 * @return callable
	 */
	protected function require_cap( $capability ) {
		return static function () use ( $capability ) {
			if ( current_user_can( $capability ) ) {
				return true;
			}

			return new \WP_Error(
				'vakanssi_forbidden',
				__( 'You do not have permission to perform this action.', 'vakanssi' ),
				array( 'status' => rest_authorization_required_code() )
			);
		};
	}

	/**
	 * Build a permission callback that checks an action against the request's
	 * object id — capability AND object-level authorization via the
	 * {@see \Vakanssi\Security\AuthorizationPolicy} (and its `vakanssi/authz/can`
	 * filter), so a route honours per-object rules
	 * rather than a blanket capability. Reads the `id` route param.
	 *
	 * @param string $action Authorization action (e.g. `view_applications`).
	 * @return callable
	 */
	protected function require_object_cap( $action ) {
		$authz = $this->service( 'authz' );

		return static function ( \WP_REST_Request $request ) use ( $authz, $action ) {
			$id = absint( $request['id'] );
			if ( $authz->can( get_current_user_id(), $action, $id ) ) {
				return true;
			}

			return new \WP_Error(
				'vakanssi_forbidden',
				__( 'You do not have permission to perform this action.', 'vakanssi' ),
				array( 'status' => rest_authorization_required_code() )
			);
		};
	}

	/**
	 * Resolve a service from the container.
	 *
	 * @param string $id Service id.
	 * @return mixed
	 */
	protected function service( $id ) {
		return $this->container->get( $id );
	}

	/**
	 * Enrich a WP_Error into the shared 409 (edit-conflict) response shape.
	 *
	 * This is the frozen contract every optimistic-concurrency conflict
	 * response uses, so the frontend can parse it identically regardless of
	 * which endpoint produced it: `status` (forced to `409`), `current` (a
	 * fresh entity payload — the same shape a GET of the entity returns, or
	 * `null` if the caller couldn't assemble one), and best-effort
	 * `changed_by`/`changed_at` attribution resolved from the newest
	 * `activity` (audit-log) row logged for the entity. Data the caller
	 * already set on `$error` is preserved; these four keys are merged on top
	 * (and win on key collision, since the 409 contract is authoritative).
	 *
	 * @param \WP_Error $error       The conflict error to enrich (mutated in place).
	 * @param mixed     $current     Fresh entity payload, or null if unavailable.
	 * @param string    $entity_type Activity-log entity type to attribute from. Default `application`.
	 * @param int       $entity_id   Activity-log entity id to attribute from.
	 * @return \WP_Error The same $error instance, enriched.
	 */
	protected function conflict_response( \WP_Error $error, $current, $entity_type = 'application', $entity_id = 0 ) {
		$changed_by = null;
		$changed_at = '';

		$activity = ( new ActivityRepository() )->latest_for_entity( $entity_type, (int) $entity_id );
		if ( $activity ) {
			$changed_at = (string) $activity['created_at'];

			$user = get_userdata( (int) $activity['user_id'] );
			if ( $user ) {
				$changed_by = array(
					'id'   => (int) $activity['user_id'],
					'name' => $user->display_name,
				);
			}
		}

		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array();

		$error->add_data(
			array_merge(
				$data,
				array(
					'status'     => 409,
					'current'    => $current,
					'changed_by' => $changed_by,
					'changed_at' => $changed_at,
				)
			)
		);

		return $error;
	}
}
