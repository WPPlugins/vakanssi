<?php
/**
 * Notes REST controller: list + add private candidate notes.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Rest\Routes;

use Vakanssi\Modules\Notes\NotesService;
use Vakanssi\Rest\AbstractController;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `vakanssi/v1` routes for private candidate notes:
 *   GET  /applications/{id}/notes — the note thread (object-authz).
 *   POST /applications/{id}/notes — add an internal note (object-authz).
 *
 * Registered by the Notes module. Raw mention ids the client sends go through
 * the service's `vakanssi/notes/resolve_mentions` filter, which returns an empty
 * list unless an add-on resolves them.
 *
 * The read is object-authorized through the {@see \Vakanssi\Security\AuthorizationPolicy}
 * and its `vakanssi/authz/can` filter — not capability-only — so per-application
 * scoping (a site's own `vakanssi/authz/can` hook) is honoured and one team
 * cannot read another's notes.
 */
final class NotesController extends AbstractController {

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/notes',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $this->require_object_cap( 'view_applications' ),
					'args'                => array(
						'id' => array( 'sanitize_callback' => 'absint' ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $this->can_post_note(),
					'args'                => array(
						'id'       => array( 'sanitize_callback' => 'absint' ),
						'body'     => array(
							'required'          => true,
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'mentions' => array(
							'default' => array(),
						),
					),
				),
			)
		);

		// Edit / delete a single note. Ownership (author-only edit; author-or-
		// moderator delete) is enforced in the service; the collaborate cap gates
		// the route.
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/notes/(?P<note_id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => $this->can_post_note(),
					'args'                => array(
						'body'          => array(
							'required'          => true,
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						// Absent = keep stored mentions; present (even []) = replace.
						'mentions'      => array(),
						// Optional optimistic-concurrency precondition: the body the
						// editor loaded. Absent = legacy last-write-wins.
						'expected_body' => array( 'sanitize_callback' => 'sanitize_textarea_field' ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => $this->can_post_note(),
				),
			)
		);
	}

	/**
	 * Permission callback: COLLABORATE capability + object-level authorization.
	 *
	 * @return callable
	 */
	private function can_post_note() {
		$authz = $this->service( 'authz' );

		return static function ( \WP_REST_Request $request ) use ( $authz ) {
			if ( ! current_user_can( Capabilities::COLLABORATE ) ) {
				return new \WP_Error( 'vakanssi_forbidden', __( 'You do not have permission to collaborate on candidates.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
			}
			if ( ! $authz->can( get_current_user_id(), 'collaborate', absint( $request['id'] ) ) ) {
				return new \WP_Error( 'vakanssi_forbidden', __( 'You do not have permission to collaborate on this candidate.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
			}

			return true;
		};
	}

	/**
	 * GET — the note thread for an application.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function index( \WP_REST_Request $request ) {
		$id = absint( $request['id'] );

		return rest_ensure_response( ( new NotesService( null, $this->service( 'audit' ) ) )->build_payload( $id ) );
	}

	/**
	 * POST — add a private note.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$id      = absint( $request['id'] );
		$service = new NotesService( null, $this->service( 'audit' ) );

		$result = $service->post_note(
			$id,
			get_current_user_id(),
			(string) $request->get_param( 'body' ),
			(array) $request->get_param( 'mentions' )
		);

		if ( is_wp_error( $result ) ) {
			// Keep a status the service already chose (a missing application is
			// a 404, not a malformed request); 400 stays the default for the
			// validation errors that carry none.
			$data = $result->get_error_data();
			if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
				$result->add_data( array( 'status' => 400 ) );
			}

			return $result;
		}

		return rest_ensure_response( $service->build_payload( $id ) );
	}

	/**
	 * PATCH — edit a note's body (author only).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		$application_id = absint( $request['id'] );

		// Absent (not empty) means "no precondition": the client that opted in
		// echoes back the body it loaded; a client that did not omits the param.
		$expected = $request->get_param( 'expected_body' );
		$expected = null === $expected ? null : (string) $expected;

		// Absent (null) means "the client did not send a mention list at all" —
		// keep the stored mentions unchanged rather than resolving [] and
		// wiping them; present (even []) replaces them.
		$mentions = $request->get_param( 'mentions' );
		$mentions = null === $mentions ? null : (array) $mentions;

		$service = new NotesService( null, $this->service( 'audit' ) );
		$result  = $service->update_note(
			$application_id,
			absint( $request['note_id'] ),
			get_current_user_id(),
			(string) $request->get_param( 'body' ),
			$mentions,
			$expected
		);

		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				// Hand back the fresh thread so the client can re-render with the
				// winning text, matching the uniform 409 conflict contract.
				return $this->conflict_response( $result, $service->build_payload( $application_id ), 'note', absint( $request['note_id'] ) );
			}

			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * DELETE — remove a note (author, or a moderator holding delete rights).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		$result = ( new NotesService( null, $this->service( 'audit' ) ) )->delete_note(
			absint( $request['id'] ),
			absint( $request['note_id'] ),
			get_current_user_id(),
			current_user_can( Capabilities::DELETE_APPLICATION )
		);

		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}
}
