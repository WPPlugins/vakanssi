<?php
/**
 * Base REST controller.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Rest;

use Vakanssi\Core\Container;
use Vakanssi\Database\Repositories\ActivityRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;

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
	 * `$actions` narrows the attribution to the writes that can cause this
	 * conflict, so `changed_by` names who made THAT change: a move conflict
	 * names who last moved the application, not whoever rated it afterwards.
	 * `$extra_sources` adds other places the same change is logged (see
	 * {@see candidate_details_sources()}).
	 *
	 * A service can put a `self_message` key in the error's data: when the
	 * attributed person is the user making this request (from another tab,
	 * window, device or API client), that message replaces the "someone
	 * else" one. A `named_message` key (a `%s` format) does the same when
	 * the attributed person is someone else: it names them in place of
	 * "someone else". Both keys are
	 * removed either way, so the response keeps its documented shape.
	 *
	 * @param \WP_Error                                                       $error         The conflict error to enrich (mutated in place).
	 * @param mixed                                                           $current       Fresh entity payload, or null if unavailable.
	 * @param string                                                          $entity_type   Activity-log entity type to attribute from. Default `application`.
	 * @param int                                                             $entity_id     Activity-log entity id to attribute from.
	 * @param string[]                                                        $actions       Activity actions that count (empty = any action).
	 * @param array<int, array{type: string, ids: int[], actions?: string[]}> $extra_sources Further sources, see ActivityRepository::latest_for_sources().
	 * @return \WP_Error The same $error instance, enriched.
	 */
	protected function conflict_response( \WP_Error $error, $current, $entity_type = 'application', $entity_id = 0, array $actions = array(), array $extra_sources = array() ) {
		$changed_by = null;
		$changed_at = '';

		$sources  = array_merge(
			array(
				array(
					'type'    => (string) $entity_type,
					'ids'     => array( (int) $entity_id ),
					'actions' => $actions,
				),
			),
			$extra_sources
		);
		$activity = ( new ActivityRepository() )->latest_for_sources( $sources );
		if ( $activity && ! $this->may_see_activity( $activity ) ) {
			$activity = null;
		}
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

		$code = $error->get_error_code();
		$data = $error->get_error_data( $code );
		$data = is_array( $data ) ? $data : array();

		$self_message  = isset( $data['self_message'] ) && is_string( $data['self_message'] ) ? $data['self_message'] : '';
		$named_message = isset( $data['named_message'] ) && is_string( $data['named_message'] ) ? $data['named_message'] : '';
		unset( $data['self_message'], $data['named_message'] );
		$by_self = $changed_by && get_current_user_id() > 0 && get_current_user_id() === (int) $changed_by['id'];

		// Replace the code's data rather than add_data() on top of it: when a
		// code already has data, core keeps the old copy in additional_data,
		// and the REST response then carried an extra
		// "additional_data":[{"status":409}] key whenever the service had
		// set a status on its conflict error (rating, interviews) and not
		// when it had not (move). remove() drops the old data and any
		// additional_data for the code. Every code is taken out and put back
		// in its original order, the conflict first, because add() appends:
		// re-adding only the conflict code would make any other code on the
		// error the primary one.
		if ( $by_self && '' !== $self_message ) {
			$messages = array( $self_message );
		} elseif ( $changed_by && ! $by_self && '' !== $named_message && '' !== (string) $changed_by['name'] ) {
			$messages = array( sprintf( $named_message, $changed_by['name'] ) );
		} else {
			$messages = $error->get_error_messages( $code );
		}
		$others = array();
		foreach ( $error->get_error_codes() as $other ) {
			if ( $other !== $code ) {
				$others[] = array( $other, $error->get_error_messages( $other ), $error->get_all_error_data( $other ) );
			}
		}
		foreach ( $error->get_error_codes() as $existing ) {
			$error->remove( $existing );
		}
		foreach ( $messages as $message ) {
			$error->add( $code, $message );
		}

		$error->add_data(
			array_merge(
				$data,
				array(
					'status'     => 409,
					'current'    => $current,
					'changed_by' => $changed_by,
					'changed_at' => $changed_at,
				)
			),
			$code
		);

		foreach ( $others as $other ) {
			foreach ( $other[1] as $message ) {
				$error->add( $other[0], $message );
			}
			foreach ( $other[2] as $other_data ) {
				$error->add_data( $other_data, $other[0] );
			}
		}

		return $error;
	}

	/**
	 * Whether a conflict may name the author of an audit row: only when the
	 * requester may see that row where it is normally shown. Otherwise the
	 * conflict is unattributed, because naming an older visible row instead
	 * would blame the wrong person.
	 *
	 * - The requester's own row: always (naming you to yourself discloses
	 *   nothing, and it is what says "You already changed...").
	 * - An application row: when they may view that application (the
	 *   drawer's own gate, `view_applications`).
	 * - A candidate row: when they may view that candidate's profile, whose
	 *   timeline is where these rows are shown; never where no such profile
	 *   exists.
	 * - Any other row (a note, an interview) belongs to the application the
	 *   conflicting route already let them act on.
	 *
	 * @param array<string, mixed> $activity Activity row.
	 * @return bool
	 */
	private function may_see_activity( array $activity ) {
		$user_id = get_current_user_id();
		if ( $user_id > 0 && (int) $activity['user_id'] === $user_id ) {
			return true;
		}

		$type = (string) $activity['entity_type'];
		$id   = (int) $activity['entity_id'];
		if ( 'application' === $type ) {
			return (bool) $this->service( 'authz' )->can( $user_id, 'view_applications', $id );
		}
		if ( 'candidate' === $type ) {
			$visible = false;

			return $visible;
		}

		return true;
	}

	/**
	 * Where a change to a candidate's contact details is logged, for
	 * {@see conflict_response()}. The details precondition covers the
	 * candidate record, which an Edit details save on ANY of the candidate's
	 * applications, a candidate profile save and a merge all change, and each
	 * logs it in a different place. A row names its author only when the
	 * requester may see it where it is normally shown (see may_see_activity()).
	 *
	 * @param int $candidate_id Candidate id.
	 * @return array<int, array{type: string, ids: int[], actions: string[]}>
	 */
	protected function candidate_details_sources( $candidate_id ) {
		$candidate_id = (int) $candidate_id;
		if ( $candidate_id <= 0 ) {
			return array();
		}

		return array(
			array(
				'type'    => 'application',
				'ids'     => ( new ApplicationRepository() )->ids_for_candidate( $candidate_id ),
				'actions' => array( 'details_updated' ),
			),
			array(
				'type'    => 'candidate',
				'ids'     => array( $candidate_id ),
				'actions' => array( 'profile_updated', 'candidate_merged' ),
			),
		);
	}
}
