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
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\InterviewRepository;
use Vakanssi\Database\Repositories\NoteRepository;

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
	 * Top-level keys a reduced write answer keeps from the full one, when
	 * their value is a scalar: what the panel that made the write reads to
	 * report its outcome. Nothing in them names a person or holds text.
	 */
	const REDUCED_KEYS = array( 'deleted', 'id', 'assigned_to', 'invites_sent', 'invites_failed', 'booking_link_sent' );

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

		// Hooked once, by whichever controller is built first, so every
		// route any controller registers goes through the rule.
		if ( false === has_filter( 'rest_request_after_callbacks', array( __CLASS__, 'write_answer_rule' ) ) ) {
			add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'write_answer_rule' ), 10, 3 );
		}
	}

	/**
	 * The write-answer rule: a write answers in full only a requester who may
	 * view the object it writes to (object_of(): an application, anything that
	 * belongs to one, or a candidate), by that object's own GET gate. Anyone
	 * else gets reduced_answer() plus REDUCED_KEYS, and a 409's `current`
	 * becomes reduced_answer() too. It runs at the REST boundary for every
	 * route an AbstractController registers, so a new route cannot leave it
	 * out; WriteAnswerNonViewer1313Test enumerates the routes.
	 *
	 * @param mixed            $response Handler result.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function write_answer_rule( $response, $handler, $request ) {
		$controller = isset( $handler['callback'] ) && is_array( $handler['callback'] ) ? $handler['callback'][0] : null;
		if ( ! $controller instanceof self || ! $request instanceof \WP_REST_Request || in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}
		list( $type, $id ) = $controller->object_of( $request );
		if ( $id <= 0 || $controller->may_view_object( $type, $id ) ) {
			return $response;
		}

		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			if ( ! is_array( $data ) || ! array_key_exists( 'current', $data ) ) {
				return $response;
			}
			// Converted here because WP_Error::add_data() keeps the old copy
			// in additional_data, which the response would print.
			$response = rest_convert_error_to_response( $response );
			$body     = $response->get_data();
			unset( $body['additional_data'], $body['additional_errors'] );
			$body['data']['current'] = $controller->reduced_answer( $type, $id );
			$response->set_data( $body );

			return $response;
		}

		$response = rest_ensure_response( $response );
		$full     = $response->get_data();
		$reduced  = $controller->reduced_answer( $type, $id );
		foreach ( self::REDUCED_KEYS as $key ) {
			if ( is_array( $full ) && isset( $full[ $key ] ) && is_scalar( $full[ $key ] ) ) {
				$reduced[ $key ] = $full[ $key ];
			}
		}
		$response->set_data( $reduced );

		return $response;
	}

	/**
	 * The application a request writes to, for write_answer_rule(): the `id`
	 * of a route under /applications/{id}, else 0. A controller whose routes
	 * address something that belongs to an application resolves it here.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return int
	 */
	protected function application_of( \WP_REST_Request $request ) {
		return 0 === strpos( (string) $request->get_route(), '/' . self::NAMESPACE . '/applications/' ) ? absint( $request['id'] ) : 0;
	}

	/**
	 * The object a write acts on, for write_answer_rule(): a type and an id
	 * (0 for none). By default the application of application_of(); a
	 * controller whose routes write to another object declares it here.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{0: string, 1: int}
	 */
	protected function object_of( \WP_REST_Request $request ) {
		return array( 'application', $this->application_of( $request ) );
	}

	/**
	 * Whether the requester may view an object, by the gate of its GET: the
	 * drawer's for an application, the profile's for a candidate.
	 *
	 * @param string $type Object type from object_of().
	 * @param int    $id   Object id.
	 * @return bool
	 */
	protected function may_view_object( $type, $id ) {
		if ( 'application' === $type ) {
			return $this->may_view_application( $id );
		}
		$visible = false;

		return $visible;
	}

	/**
	 * What a write answers a requester who may not view its object: for an
	 * application settle_answer(), for a candidate its id and details
	 * version (the edit token), nothing that names or describes the person.
	 *
	 * @param string $type Object type from object_of().
	 * @param int    $id   Object id.
	 * @return array<string, mixed>
	 */
	protected function reduced_answer( $type, $id ) {
		if ( 'application' === $type ) {
			return $this->settle_answer( $id );
		}
		$row     = 'candidate' === $type ? ( new CandidateRepository() )->find( (int) $id ) : null;
		$reduced = array( 'id' => (int) $id );
		if ( $row ) {
			$reduced['details_version'] = (string) (int) $row['details_version'];
		}

		return $reduced;
	}

	/**
	 * Whether the requester may view an application (the drawer's gate).
	 *
	 * @param int $application_id Application id.
	 * @return bool
	 */
	protected function may_view_application( $application_id ) {
		return (bool) $this->service( 'authz' )->can( get_current_user_id(), 'view_applications', (int) $application_id );
	}

	/**
	 * What the board and the List need to settle an application after a
	 * write, and nothing more: its stage, status, rating and row versions,
	 * under `application` and repeated at the top level where the rating and
	 * status answers keep them. No name, email, phone, files or history.
	 *
	 * @param int $id Application id.
	 * @return array<string, mixed>
	 */
	protected function settle_answer( $id ) {
		$row = ( new ApplicationRepository() )->find( (int) $id );
		if ( ! $row ) {
			return array();
		}
		$application = array(
			'id'            => (int) $row['id'],
			'stage_id'      => (int) $row['stage_id'],
			'status'        => (string) $row['status'],
			'rating'        => (int) $row['rating'],
			'stage_version' => isset( $row['stage_version'] ) ? (int) $row['stage_version'] : 0,
			'updated_at'    => isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null,
		);
		$token       = ( new \Vakanssi\Modules\Pipeline\ApplicationDetailsService() )->details_version( (int) $id );
		if ( preg_match( '/^(\d+)\.(\d+)$/', (string) $token, $parts ) ) {
			$application['details_key'] = array( (int) $parts[1], (int) $parts[2] );
		}

		return array(
			'application'   => $application,
			'rating'        => $application['rating'],
			'status'        => $application['status'],
			'stage_version' => $application['stage_version'],
			'updated_at'    => $application['updated_at'],
		);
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
	 * When the change was the candidate's own reapplication and the requester
	 * may see it, the data also carries `cause` `reapplied`, so a client can
	 * say so in its own words; it is set nowhere else.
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

		$sources = array_merge(
			array(
				array(
					'type'    => (string) $entity_type,
					'ids'     => array( (int) $entity_id ),
					'actions' => $actions,
				),
			),
			$extra_sources
		);

		$activity  = ( new ActivityRepository() )->latest_for_sources( $sources );
		$reapplied = false;
		foreach ( $sources as $source ) {
			if ( ! empty( $source['details_of'] ) ) {
				list( $activity, $reapplied ) = $this->details_cause( $activity, (int) $source['details_of'] );
			}
		}
		if ( $activity && ! $this->may_see_activity( $activity ) ) {
			$activity = null;
		}
		// Who changed a candidate, or that they applied again, is told only
		// to a requester who may view that candidate (write_answer_rule()).
		if ( 'candidate' === $entity_type && ! $this->may_view_object( 'candidate', (int) $entity_id ) ) {
			list( $activity, $reapplied ) = array( null, false );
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
		unset( $data['self_message'], $data['named_message'], $data['cause'] );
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
		if ( $reapplied ) {
			$messages = array( __( 'The candidate changed these details when they applied again. Review the current values and try again.', 'vakanssi' ) );
		} elseif ( $by_self && '' !== $self_message ) {
			$messages = array( $self_message );
		} elseif ( $changed_by && ! $by_self && '' !== $named_message && '' !== (string) $changed_by['name'] ) {
			// The name is isolated (FSI ... PDI, as a <bdi> would): a name in
			// the other script, or one ending in punctuation, otherwise reorders
			// the words and full stops around it.
			$messages = array( sprintf( $named_message, "\u{2068}" . $changed_by['name'] . "\u{2069}" ) );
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
				),
				$reapplied ? array( 'cause' => 'reapplied' ) : array()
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
	 * - A note or interview row: when they may view the application it
	 *   belongs to (both are shown only in that application's drawer).
	 * - Any other row: never.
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
		if ( 'note' === $type || 'interview' === $type ) {
			$row = 'note' === $type ? ( new NoteRepository() )->find( $id ) : ( new InterviewRepository() )->find( $id );
			$id  = $row ? (int) $row['application_id'] : 0;

			return $id > 0 && $this->may_view_application( $id );
		}
		if ( 'application' === $type ) {
			return $this->may_view_application( $id );
		}
		if ( 'candidate' === $type ) {
			return $this->may_view_object( 'candidate', $id );
		}

		return false;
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
				'type'       => 'candidate',
				'ids'        => array( $candidate_id ),
				'actions'    => array( 'profile_updated', 'candidate_merged' ),
				// Read by conflict_response(): see details_cause().
				'details_of' => $candidate_id,
			),
		);
	}

	/**
	 * Who made the newest change to a candidate's details, for a details
	 * clash. Every contact writer raises the candidate's details version,
	 * but only staff edits log a row a conflict can name, and each records
	 * the version it left (ActivityRepository::insert()). So the newest such
	 * row is named only while its version is still the candidate's: a later
	 * reapplication, import, re-add of a known person without an application,
	 * or retention purge is no one's edit. An application that changed the
	 * details records the version too: the candidate's own reapplication is
	 * reported as that, never as a person, to a requester who may view that
	 * application (otherwise nobody is named); one added by staff is
	 * attributed to them.
	 *
	 * @param array<string, mixed>|null $activity     Newest staff row found, or null.
	 * @param int                       $candidate_id Candidate id.
	 * @return array{0: array<string, mixed>|null, 1: bool} The row to attribute, and whether the candidate's reapplication was the change.
	 */
	private function details_cause( $activity, $candidate_id ) {
		$candidate = ( new CandidateRepository() )->find( $candidate_id );
		$current   = $candidate ? (int) $candidate['details_version'] : null;
		$applied   = ( new ActivityRepository() )->latest_for_sources(
			array(
				array(
					'type'    => 'application',
					'ids'     => ( new ApplicationRepository() )->ids_for_candidate( $candidate_id ),
					'actions' => array( 'application_created' ),
				),
			)
		);
		foreach ( array( $activity, $applied ) as $row ) {
			$changes = $row ? json_decode( (string) $row['changes'], true ) : null;
			if ( null !== $current && isset( $changes['candidate_version'] ) && (int) $changes['candidate_version'] === $current ) {
				if ( empty( $changes['reapplied'] ) ) {
					return array( $row, false );
				}

				// Said only to someone who may view that application: the
				// wording discloses that it exists.
				return array( null, $this->may_see_activity( $row ) );
			}
		}

		return array( null, false );
	}
}
