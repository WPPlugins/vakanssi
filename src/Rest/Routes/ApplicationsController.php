<?php
/**
 * Applications REST controller (inbox + pipeline + drawer).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Rest\Routes;

use Vakanssi\Database\Repositories\ActivityRepository;
use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\EmailRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Database\Repositories\StageRepository;
use Vakanssi\Modules\Email\Notifications;
use Vakanssi\Modules\Intake\DownloadEndpoint;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Pipeline\ApplicationDetailsService;
use Vakanssi\Modules\Pipeline\ApplicationsQuery;
use Vakanssi\Modules\Pipeline\ApplicationService;
use Vakanssi\Modules\Pipeline\ApplicationShape;
use Vakanssi\Modules\Pipeline\CandidateContextService;
use Vakanssi\Modules\Pipeline\PersonEnrichment;
use Vakanssi\Modules\Pipeline\PipelineService;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Modules\Pipeline\ViewTracker;
use Vakanssi\Rest\AbstractController;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\Iso;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Powers the candidate inbox and (forthcoming) React Kanban: list/filter
 * applications, read one for the profile drawer, move between stages, and read a
 * job's stages. Every route is capability- and (for writes) object-checked via
 * the {@see \Vakanssi\Security\AuthorizationPolicy}.
 */
final class ApplicationsController extends AbstractController {

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		register_rest_route(
			self::NAMESPACE,
			'/applications',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $this->require_cap( Capabilities::VIEW_APPLICATIONS ),
					'args'                => array(
						'job'      => array( 'sanitize_callback' => 'absint' ),
						'stage'    => array( 'sanitize_callback' => 'absint' ),
						'search'   => array( 'sanitize_callback' => 'sanitize_text_field' ),
						'page'     => array(
							'sanitize_callback' => 'absint',
							'default'           => 1,
						),
						'per_page' => array(
							'sanitize_callback' => 'absint',
							'default'           => 25,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => $this->require_object_cap( 'view_applications' ),
					'args'                => array(
						// false for a background read (the board checking one
						// card's rating): it must not count as opening the
						// drawer, so it neither marks the application viewed
						// nor fires `vakanssi/application/viewed`.
						'track_view' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
				),
				// Permanently delete the application and its full cascade (CV bytes,
				// notes, interviews, emails, meta, stage history) with a
				// final audit row — the ratified behaviour for applications (jobs get
				// soft-archive; applications do not). Reuses the single hard-delete
				// service that GDPR erasure also routes through. Gated on the strict
				// `delete_application` object capability (only Admin + HR/Compliance),
				// mirroring the admin list's "Delete permanently" bulk action.
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => $this->require_object_cap( 'delete_application' ),
					'args'                => array(
						'id' => array( 'sanitize_callback' => 'absint' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/move',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'move' ),
					'permission_callback' => $this->require_object_cap( 'move_application' ),
					'args'                => array(
						'stage_id'               => array(
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						// No default on purpose: absent = automatic (template flag
						// decides), explicit false = suppress, explicit true = force.
						'notify'                 => array(
							'type' => 'boolean',
						),
						// No default on purpose: absent = no precondition (legacy
						// last-write-wins). A caller that tracks the stage it last
						// rendered passes the stage id it expects the application
						// to still be in; a live mismatch comes back as a 409
						// instead of silently overwriting a teammate's concurrent
						// move.
						'expected_from_stage_id' => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/details',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'details' ),
					'permission_callback' => $this->require_object_cap( 'edit_application' ),
					'args'                => array(
						'first_name'               => array( 'sanitize_callback' => 'sanitize_text_field' ),
						'last_name'                => array( 'sanitize_callback' => 'sanitize_text_field' ),
						// Not sanitize_email(): it strips invalid bytes BEFORE validation,
						// so a mangled unicode address (e.g. 'daña@example.com') would
						// silently mutate and then pass is_email(). Pass the raw string
						// through and let ApplicationDetailsService validate + reject it.
						'email'                    => array( 'sanitize_callback' => 'sanitize_text_field' ),
						'phone'                    => array( 'sanitize_callback' => 'sanitize_text_field' ),
						'source'                   => array( 'sanitize_callback' => 'sanitize_text_field' ),
						// Raw string reaches the service, which validates the URL scheme /
						// country code and writes it to application_meta.
						'linkedin_url'             => array( 'sanitize_callback' => 'sanitize_text_field' ),
						'country'                  => array( 'sanitize_callback' => 'sanitize_text_field' ),
						// No default on purpose: absent = no precondition (legacy
						// last-write-wins), mirroring /move's expected_from_stage_id.
						// The caller echoes back the drawer payload's
						// details_version it last read; a losing compare-and-swap
						// comes back as a 409 instead of silently reverting a
						// teammate's concurrent edit. Opaque to the client — it
						// is echoed back untouched.
						'expected_details_version' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// Send an ad-hoc message to the candidate. Object-scoped edit cap.
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/emails',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_email' ),
					'permission_callback' => $this->require_object_cap( 'edit_application' ),
					'args'                => array(
						'subject' => array(
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'body'    => array(
							'required'          => true,
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		// Resend a previously-logged email (failed/lost). Object-scoped edit cap.
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/emails/(?P<email_id>\d+)/resend',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resend_email' ),
					'permission_callback' => $this->require_object_cap( 'edit_application' ),
				),
			)
		);

		// Set the reviewer rating (0–4). Object-scoped EVALUATE cap: rating a
		// candidate is an evaluation, not an edit of the record's details. The
		// Hiring Manager role holds EVALUATE_APPLICATION but not
		// EDIT_APPLICATION, so gating this on `edit_application` refused it
		// the stars beside them. `PipelinePage` localises the matching
		// `canRate` flag the drawer uses to decide whether the stars are
		// interactive; keep the two in step.
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/rating',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'set_rating' ),
					'permission_callback' => $this->require_object_cap( 'evaluate_application' ),
					'args'                => array(
						// Typed with bounds and no sanitize_callback, so core
						// validates them (rest_parse_request_arg): out of range
						// or not an integer is a 400 rest_invalid_param. absint
						// used to turn -2 into 2 and "abc" into 0 (a cleared
						// rating), and the service clamped 7 to 4.
						'rating'          => array(
							'required' => true,
							'type'     => 'integer',
							'minimum'  => 0,
							'maximum'  => 4,
						),
						// Optimistic-concurrency precondition: the rating the
						// client last read (0 is meaningful — "still unrated" —
						// so absent, not zero, means "no precondition"). Bounded
						// by what the column can hold (tinyint unsigned), not by
						// the 0-4 scale: a row stored at 5 (a direct database edit
						// or third-party code) is read as 5, and a cap at 4 left
						// no precondition that matched it.
						'expected_rating' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 255,
						),
					),
				),
			)
		);

		// Withdraw / reopen an application (manual status overlay).
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/status',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'set_status' ),
					'permission_callback' => $this->require_object_cap( 'edit_application' ),
					'args'                => array(
						'action' => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array( 'withdraw', 'reopen' ),
						),
					),
				),
			)
		);

		// Attach a CV/document to an application from the backend (multipart
		// upload). Same object-scoped edit cap as /details; the file itself is
		// validated by ProtectedStorage inside the service.
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/files',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_file' ),
					'permission_callback' => $this->require_object_cap( 'edit_application' ),
				),
			)
		);

		// Remove one attached file. The file id is in the path; the handler
		// verifies it belongs to {id} (IDOR guard) before deleting.
		//
		// Gated on `edit_application`, not `delete_application`, on purpose:
		// managing the attachments on an application is an edit operation (the
		// same right that lets you fix a name or upload the CV), not the
		// wholesale record-erasure that `delete_application` governs. So a
		// Recruiter — who can edit but not delete applications — can also add and
		// remove their attachments. The removal is irreversible and audit-logged
		// (`cv_deleted`); if the stricter reading is ever wanted, move this to
		// `delete_application` and gate the drawer's Remove button on it too.
		register_rest_route(
			self::NAMESPACE,
			'/applications/(?P<id>\d+)/files/(?P<file_id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_file' ),
					'permission_callback' => $this->require_object_cap( 'edit_application' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/stages',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'stages' ),
					'permission_callback' => $this->require_cap( Capabilities::VIEW_APPLICATIONS ),
					'args'                => array(
						'job' => array( 'sanitize_callback' => 'absint' ),
					),
				),
			)
		);
	}

	/**
	 * GET /applications — filtered, paginated list.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function index( \WP_REST_Request $request ) {
		$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
		$page     = max( 1, (int) $request['page'] );
		$offset   = ( $page - 1 ) * $per_page;

		list( $total, $rows ) = $this->index_page( $request, $per_page, $offset );

		$items = array_map( array( $this, 'shape_row' ), (array) $rows );

		/**
		 * Filter the application COLLECTION payload — one page of pipeline board
		 * cards, already shaped.
		 *
		 * The plural twin of `vakanssi/rest/application_payload`, which shapes a
		 * single application for the drawer. Extension modules use this to put a
		 * field on every card (a flag a recruiter should see while scanning the
		 * board, for example) without this route depending on them.
		 *
		 * The whole page arrives at once, deliberately: a callback that needs a
		 * lookup per application can batch it into one query instead of running
		 * one per card. Rows are keyed as `shape_row()` left them, and a callback
		 * must return the same list with the same ids, in the same order.
		 *
		 * @since 0.33.43
		 *
		 * @param array<int, array<string, mixed>> $items   Shaped application rows for this page.
		 * @param \WP_REST_Request                 $request The request.
		 */
		$items = (array) apply_filters( 'vakanssi/rest/applications_payload', $items, $request );

		$response = new \WP_REST_Response( $items, 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) ( $per_page ? (int) ceil( $total / $per_page ) : 0 ) );

		return $response;
	}

	/**
	 * One page of the board's applications under the request's job, stage and
	 * search, and how many match in all.
	 *
	 * Same search semantics as the list and export (full name in either order
	 * included), so the board and the List view never disagree about what a
	 * search finds: the filter predicates are the ones {@see ApplicationsQuery}
	 * documents, each always present and switched off by its own value. The
	 * board has no person filter, so `candidate` is always 0.
	 *
	 * @param \WP_REST_Request $request  Request.
	 * @param int              $per_page Rows per page.
	 * @param int              $offset   Rows to skip.
	 * @return array{0: int, 1: array<int, array<string, mixed>>}
	 */
	private function index_page( \WP_REST_Request $request, $per_page, $offset ) {
		global $wpdb;

		$apps       = vakanssi_table( 'applications' );
		$candidates = vakanssi_table( 'candidates' );
		$files      = vakanssi_table( 'files' );
		$meta       = vakanssi_table( 'application_meta' );
		$key        = ViewTracker::META_KEY;

		$f = ApplicationsQuery::filters(
			array(
				'job'    => (int) $request['job'],
				'stage'  => (int) $request['stage'],
				'search' => empty( $request['search'] ) ? '' : (string) $request['search'],
			)
		);

		// Three shapes, so each keeps the plan its clause-by-clause statement
		// had. A statement that names a.job_id or a.stage_id cannot count off
		// the candidate_id index even when those predicates fold away, and
		// with no application filter that index scan is the cheapest count
		// (EXPLAIN on a 30,000-application site: index scan before, table scan
		// with the full predicate set).
		if ( ! $f['job'] && ! $f['stage'] && '' === $f['search'] ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id', $apps, $candidates ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
		} elseif ( ! $f['job'] && ! $f['stage'] ) {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
					WHERE ( %s = '' OR c.email LIKE %s
						OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
						OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )",
					array( $apps, $candidates, $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'] )
				)
			);
		} else {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
					WHERE ( %d = 0 OR a.job_id = %d )
						AND ( %d = 0 OR a.candidate_id = %d )
						AND ( %d = 0 OR a.stage_id = %d )
						AND ( %s = '' OR c.email LIKE %s
							OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
							OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )",
					array( $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'] )
				)
			);
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_files, vakanssi_application_meta, vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT a.id, a.job_id, a.job_title, a.candidate_id, a.stage_id, a.status, a.rating, a.source, a.created_at, a.updated_at, a.stage_version, a.details_version, c.details_version AS candidate_details_version, c.first_name, c.last_name, c.email, EXISTS(SELECT 1 FROM %i f WHERE f.application_id = a.id) AS has_cv, (a.status = 'active' AND NOT EXISTS(SELECT 1 FROM %i m WHERE m.application_id = a.id AND m.meta_key = %s)) AS is_new, (SELECT COUNT(*) FROM %i a2 WHERE a2.candidate_id = a.candidate_id AND a.candidate_id > 0 AND a2.id <> a.id) AS related_count FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
				WHERE ( %d = 0 OR a.job_id = %d )
					AND ( %d = 0 OR a.candidate_id = %d )
					AND ( %d = 0 OR a.stage_id = %d )
					AND ( %s = '' OR c.email LIKE %s
						OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
						OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )
				ORDER BY a.created_at DESC, a.id DESC LIMIT %d OFFSET %d",
				array( $files, $meta, $key, $apps, $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'], $per_page, $offset )
			),
			ARRAY_A
		);

		return array( $total, (array) $rows );
	}

	/**
	 * GET /applications/{id} — single application for the profile drawer.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ) {
		$id          = absint( $request['id'] );
		$repo        = new ApplicationRepository();
		$application = $repo->find( $id );
		if ( ! $application ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		// Opening the drawer IS the product definition of "viewing" — record
		// the team-wide first view. Deliberate GET side-effect: this runs only
		// after the permission callback authorized this user for this object.
		// `track_view` false (a background read) skips it; the conflict paths
		// that call show() with their own request never set it.
		if ( false !== $request->get_param( 'track_view' ) ) {
			( new ViewTracker() )->mark_viewed( $id );
		}

		$candidate = null;
		if ( $application['candidate_id'] ) {
			global $wpdb;
			$ctable    = vakanssi_table( 'candidates' );
			$candidate = $wpdb->get_row( $wpdb->prepare( 'SELECT id, first_name, last_name, email, phone, location, updated_at FROM %i WHERE id = %d', $ctable, (int) $application['candidate_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates, bound via %i; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
		}

		$files = $this->shape_files( $id );

		// The repository row (no JOIN) doesn't carry the candidate's name/email;
		// merge them in from the candidate lookup above so the drawer's
		// `application.candidate_name`/`email` match the list view's shape.
		if ( $candidate ) {
			$application = array_merge(
				$application,
				array(
					'first_name' => $candidate['first_name'],
					'last_name'  => $candidate['last_name'],
					'email'      => $candidate['email'],
				)
			);
		}

		$payload = array(
			'application' => $this->shape_row( $application ),
			'candidate'   => $candidate,
			'files'       => $files,
			'meta'        => ( new ApplicationMetaRepository() )->all_for( $id ),
		);

		// Canonical store for LinkedIn/Country is now candidates.meta; overlay the
		// resolver's value onto these two keys only (cover_letter and the rest of
		// application_meta pass through untouched). PersonEnrichment falls back to
		// this same newest-application application_meta value when candidate meta
		// is unset, so pre-migration data is unaffected. `all_for()` never carries
		// an empty-string row (a blank value deletes the row), so mirror that:
		// only set the key when resolved, unset it when the resolver found nothing.
		if ( $application['candidate_id'] ) {
			$resolved = ( new PersonEnrichment() )->resolve( (int) $application['candidate_id'] );
			foreach ( array( 'linkedin_url', 'country' ) as $person_key ) {
				if ( '' !== $resolved[ $person_key ] ) {
					$payload['meta'][ $person_key ] = $resolved[ $person_key ];
				} else {
					unset( $payload['meta'][ $person_key ] );
				}
			}
		}

			// Cross-link the drawer's job title to the role: the edit screen for
			// users who can edit jobs, otherwise the public posting — so a recruiter
			// can jump from an application to the job. esc_url_raw: JS href in JSON.
			$job_id = (int) $application['job_id'];
		if ( $job_id ) {
			$job_url = get_edit_post_link( $job_id, 'raw' );
			if ( ! $job_url ) {
				$job_url = get_permalink( $job_id );
			}
			if ( $job_url ) {
				$payload['application']['job_url'] = esc_url_raw( $job_url );
			}
		}

		// Remote-role location check: does the applicant's self-declared country
		// fall within the job's eligible-country list? Drives the drawer badge.
		$payload['location_eligibility'] = $this->country_eligibility(
			(int) $application['job_id'],
			isset( $payload['meta']['country'] ) ? (string) $payload['meta']['country'] : ''
		);

		$payload['timeline'] = $this->build_timeline( $id );

		// The candidate's OTHER applications (the "Candidate history" bridge):
		// surfaced inline so a recruiter sees a known applicant's cross-job history
		// at the decision moment. Built here, not through the payload filter
		// below. Object-scoped inside the service.
		if ( ! empty( $application['candidate_id'] ) ) {
			// The context has been through the public candidate_context
			// filter, so a callback may have dropped or replaced any key: read
			// each one guarded, and keep both halves arrays.
			$context = ( new CandidateContextService() )->for_application( $id, (int) $application['candidate_id'], (int) $application['job_id'] );
			$summary = isset( $context['summary'] ) && is_array( $context['summary'] ) ? $context['summary'] : array();

			$payload['related']         = isset( $context['related'] ) && is_array( $context['related'] ) ? $context['related'] : array();
			$payload['related_summary'] = $summary;

			// "first applied Oct 2026" in the drawer: month and year in the
			// site's time zone, not the browser's.
			$first_applied = isset( $summary['first_applied'] ) && is_scalar( $summary['first_applied'] ) ? (string) $summary['first_applied'] : '';

			$payload['related_summary']['first_applied_display'] = vakanssi_site_date( $first_applied, 'M Y' );
		}

		// Print / save-as-PDF sheet for this application. A JSON value used as a
		// JS href, so it needs plain `&` separators (url_raw), not url()'s `&amp;`.
		$payload['print_url'] = \Vakanssi\Modules\Pipeline\ApplicationSheet::url_raw( $id, true );

		// A single comparable "has anything about this application or its
		// candidate changed" value for later optimistic-concurrency
		// preconditions. Plain max() does a lexicographic string compare,
		// which is safe here: both are zero-padded 'Y-m-d H:i:s' values, so
		// string order and chronological order agree.
		// The optimistic-concurrency token. `details_updated_at` below stays for
		// display/attribution, but is NOT the precondition: a DATETIME cannot
		// tell two edits in the same second apart.
		$payload['details_version'] = ( new \Vakanssi\Modules\Pipeline\ApplicationDetailsService() )->details_version( (int) $payload['application']['id'] );
		// The same two counters as the board's `details_key` (ApplicationShape).
		if ( preg_match( '/^(\d+)\.(\d+)$/', (string) $payload['details_version'], $parts ) ) {
			$payload['application']['details_key'] = array( (int) $parts[1], (int) $parts[2] );
		}

		$payload['details_updated_at'] = max(
			(string) $payload['application']['updated_at'],
			$candidate && isset( $candidate['updated_at'] ) ? (string) $candidate['updated_at'] : ''
		);

		/**
		 * Filter the single-application drawer payload.
		 *
		 * Extension modules use this to add their own data to the candidate
		 * drawer without this route depending on them.
		 *
		 * @param array<string, mixed> $payload The response payload.
		 * @param int                  $id      The application id.
		 * @param \WP_REST_Request     $request The REST request.
		 */
		$payload = (array) apply_filters( 'vakanssi/rest/application_payload', $payload, $id, $request );

		return new \WP_REST_Response( $payload, 200 );
	}

	/**
	 * POST /applications/{id}/move — change pipeline stage.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function move( \WP_REST_Request $request ) {
		$id = absint( $request['id'] );

		$notify   = $request->get_param( 'notify' );
		$suppress = null !== $notify && false === rest_sanitize_boolean( $notify );
		$force    = null !== $notify && true === rest_sanitize_boolean( $notify );

		// No default on the route arg: absent means no precondition (legacy
		// last-write-wins), so this stays null rather than coercing to 0.
		$expected_from_stage_id = $request->get_param( 'expected_from_stage_id' );
		$expected_from_stage_id = null !== $expected_from_stage_id ? (int) $expected_from_stage_id : null;

		if ( $suppress ) {
			add_filter( 'vakanssi/email/stage_notification', '__return_false', 100 );
		}
		if ( $force ) {
			// "Send email & move": the user chose to email, so the template's
			// automatic-send flag is bypassed for this one transition.
			add_filter( 'vakanssi/email/force_stage_notification', '__return_true', 100 );
		}
		try {
			$result = ( new PipelineService() )->move( $id, absint( $request['stage_id'] ), $expected_from_stage_id );
		} finally {
			if ( $suppress ) {
				remove_filter( 'vakanssi/email/stage_notification', '__return_false', 100 );
			}
			if ( $force ) {
				remove_filter( 'vakanssi/email/force_stage_notification', '__return_true', 100 );
			}
		}

		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				// The application still exists (a conflict is only ever
				// returned for a row that was found), so show() should
				// succeed — but guard it anyway rather than let a second
				// failure mask the conflict this request is trying to report.
				$current = $this->conflict_current( $request );

				// Name who moved it last, not whoever acted on it since. The
				// service returns a bare conflict (the REST layer owns the
				// envelope), so the own-tab wording is added here.
				$result->add_data( array( 'self_message' => __( 'You already moved this application somewhere else (another tab, window or device). It is shown in its current stage.', 'vakanssi' ) ) );

				return $this->conflict_response( $result, $current, 'application', $id, array( 'stage_changed' ) );
			}

			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}

		return $this->write_answer( $request, array( $this, 'show' ) );
	}

	/**
	 * POST /applications/{id}/details — edit contact details + source.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function details( \WP_REST_Request $request ) {
		$id = absint( $request['id'] );

		$fields = array();
		foreach ( array( 'first_name', 'last_name', 'email', 'phone', 'source', 'linkedin_url', 'country' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$fields[ $key ] = $value;
			}
		}

		// No default on the route arg: absent means no precondition (legacy
		// last-write-wins), so this stays null rather than coercing to ''.
		$expected_version = $request->get_param( 'expected_details_version' );

		$result = ( new ApplicationDetailsService() )->update( $id, $fields, $expected_version );
		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				// The application still exists (a conflict is only ever
				// returned for a row that was found), so show() should
				// succeed — but guard it anyway rather than let a second
				// failure mask the conflict this request is trying to report.
				$current = $this->conflict_current( $request );

				// The precondition covers the candidate record too, which
				// edits elsewhere change; name whoever changed the details.
				$row = ( new ApplicationRepository() )->find( $id );

				return $this->conflict_response( $result, $current, 'application', $id, array( 'details_updated' ), $this->candidate_details_sources( $row ? (int) $row['candidate_id'] : 0 ) );
			}

			return $result;
		}

		return $this->write_answer( $request, array( $this, 'show' ) );
	}

	/**
	 * POST /applications/{id}/emails — send an ad-hoc message to the candidate.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_email( \WP_REST_Request $request ) {
		$id     = absint( $request['id'] );
		$result = ( new Notifications() )->send_custom(
			$id,
			(string) $request->get_param( 'subject' ),
			(string) $request->get_param( 'body' )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->write_answer( $request, array( $this, 'timeline_answer' ) );
	}

	/**
	 * POST /applications/{id}/emails/{email_id}/resend — resend a logged email.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function resend_email( \WP_REST_Request $request ) {
		$result = ( new Notifications() )->resend( absint( $request['id'] ), absint( $request['email_id'] ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->write_answer( $request, array( $this, 'timeline_answer' ) );
	}

	/**
	 * POST /applications/{id}/rating — set the reviewer rating (0–4).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_rating( \WP_REST_Request $request ) {
		$application_id = absint( $request['id'] );

		// Absent (not zero) means "no precondition": 0 is a real rating value.
		$expected = $request->get_param( 'expected_rating' );
		$expected = null === $expected ? null : (int) $expected;

		$result = ( new ApplicationService() )->set_rating( $application_id, (int) $request['rating'], $expected );
		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				// Same guard as the move/details conflict paths: the row exists
				// (a conflict is only returned for a found row), but don't let a
				// second failure mask the conflict being reported.
				$current = $this->conflict_current( $request );

				return $this->conflict_response( $result, $current, 'application', $application_id, array( 'rating_set' ) );
			}

			return $result;
		}

		// `updated_at` is the row's change time after this write (unchanged by a
		// same-value no-op). The board compares the live-update feed's rows
		// against it, so a row read before this write cannot put the old
		// rating back on the card.
		$row = ( new ApplicationRepository() )->find( $application_id );

		return $this->write_answer(
			$request,
			array(
				'rating'     => (int) $result,
				'updated_at' => ( $row && isset( $row['updated_at'] ) ) ? (string) $row['updated_at'] : null,
			)
		);
	}

	/**
	 * POST /applications/{id}/status — withdraw or reopen an application.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_status( \WP_REST_Request $request ) {
		$id     = absint( $request['id'] );
		$result = ( new ApplicationService() )->set_status( $id, (string) $request['action'] );
		if ( is_wp_error( $result ) ) {
			if ( 'vakanssi_conflict' === $result->get_error_code() ) {
				// Same shape as the move/details/rating conflict paths, so the
				// drawer parses one 409 contract regardless of which write lost.
				// A move to a won or lost stage changes the status as well.
				$current = $this->conflict_current( $request );

				return $this->conflict_response( $result, $current, 'application', $id, array( 'status_set', 'stage_changed' ) );
			}

			return $result;
		}

		// The row's stage version after this write, so the board records it
		// (live updates order stage and status changes by it).
		$row = ( new ApplicationRepository() )->find( $id );

		return $this->write_answer(
			$request,
			array(
				'status'        => (string) $result,
				'stage_version' => ( $row && isset( $row['stage_version'] ) ) ? (int) $row['stage_version'] : null,
			)
		);
	}

	/**
	 * POST /applications/{id}/files — attach a CV/document (multipart upload).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload_file( \WP_REST_Request $request ) {
		$id     = absint( $request['id'] );
		$params = $request->get_file_params();
		$file   = isset( $params['file'] ) ? $params['file'] : null;

		if ( ! is_array( $file ) ) {
			return new \WP_Error( 'vakanssi_no_file', __( 'No file was uploaded.', 'vakanssi' ), array( 'status' => 400 ) );
		}

		$result = ( new ApplicationService() )->attach_file( $id, $file );
		if ( is_wp_error( $result ) ) {
			if ( ! $result->get_error_data() ) {
				$result->add_data( array( 'status' => 400 ) );
			}
			return $result;
		}

		return $this->write_answer( $request, array( $this, 'files_answer' ), 201 );
	}

	/**
	 * DELETE /applications/{id}/files/{file_id} — remove one attached file.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_file( \WP_REST_Request $request ) {
		$id      = absint( $request['id'] );
		$file_id = absint( $request['file_id'] );

		$result = ( new ApplicationService() )->remove_file( $id, $file_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->write_answer( $request, array( $this, 'files_answer' ) );
	}

	/**
	 * DELETE /applications/{id} — permanently delete the application and its full
	 * cascade. Delegates to the single hard-delete service (transactional; removes
	 * CV bytes BEFORE the DB rows; writes an audit row; fires `vakanssi/application/deleted`).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function destroy( \WP_REST_Request $request ) {
		$id = absint( $request['id'] );

		$service = new ApplicationService();
		if ( ! $service->delete( $id ) ) {
			// `false` no longer means only "already gone": the byte-first delete
			// order (see ApplicationService::delete()) can now ABORT with every
			// row fully intact when a stored file's bytes could not be removed —
			// re-check which actually happened so an application that is still
			// there is never reported as a 404 "may have already been removed".
			if ( ( new ApplicationRepository() )->find( $id ) ) {
				if ( $service->storage_location_blocked() ) {
					return new \WP_Error(
						'vakanssi_delete_incomplete',
						__( 'The application was kept because the storage location for candidate files is not valid, so its CV could not be deleted. Fix it (see Tools, Site Health), then try again.', 'vakanssi' ),
						array( 'status' => 409 )
					);
				}

				return new \WP_Error(
					'vakanssi_delete_incomplete',
					__( 'The application could not be fully deleted (a stored file could not be removed) and was kept so you can retry after checking file permissions.', 'vakanssi' ),
					array( 'status' => 409 )
				);
			}

			return new \WP_Error(
				'vakanssi_delete_failed',
				__( 'The application could not be deleted; it may have already been removed.', 'vakanssi' ),
				array( 'status' => 404 )
			);
		}

		return new \WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			),
			200
		);
	}

	/**
	 * Shape an application's file rows for the drawer payload (id, filename,
	 * mime, and the authenticated download URL). Shared by show/upload/delete so
	 * the three responses stay identical.
	 *
	 * @param int $application_id Application id.
	 * @return array<int, array<string, mixed>>
	 */
	private function shape_files( $application_id ) {
		$rows = (array) ( new FileRepository() )->for_application( (int) $application_id );

		// NEWEST FIRST. An application can now hold more than one CV: a
		// candidate who re-applies to correct a wrong attachment gets the new
		// file added rather than discarded. The repository orders oldest-first
		// (other callers depend on that — the list table's "the" CV is the
		// lowest id), so the reversal is a presentation choice made here. If
		// the recruiter opened the stale one by default, this feature would
		// just relocate the problem it set out to fix.
		$rows = array_reverse( $rows );

		$files = array();
		foreach ( $rows as $index => $file ) {
			$files[] = array(
				'id'           => (int) $file['id'],
				'filename'     => $file['filename'],
				'mime'         => $file['mime'],
				'download_url' => DownloadEndpoint::url_raw( (int) $file['id'] ),
				// Only meaningful once there is more than one, but always sent
				// so the client never has to guess. Empty rather than
				// format_utc('') — that would parse to `false` and render as
				// TODAY, dating an old file to now.
				'uploaded_at'  => '' !== (string) ( $file['created_at'] ?? '' ) ? $this->format_utc( $file['created_at'] ) : '',
				'is_latest'    => 0 === $index,
			);
		}

		return $files;
	}

	/**
	 * GET /stages — the stages a job uses.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function stages( \WP_REST_Request $request ) {
		$service = new StageService();
		$job     = (int) $request['job'];
		$stages  = $service->for_job( $job );

		// Resolve the Interview stage server-side and flag it, so JS consumers
		// (assets/js/interviews.js) never hard-code a slug string. A slug is a
		// user-editable, locale-dependent value; `is_interview` is the contract.
		$interview    = $service->interview_stage( $job );
		$interview_id = $interview ? (int) $interview['id'] : 0;

		$items = array_map(
			static function ( $stage ) use ( $interview_id ) {
				$open = StageService::TYPE_OPEN === $stage['type'];

				return array(
					'id'              => (int) $stage['id'],
					'name'            => $stage['name'],
					'slug'            => $stage['slug'],
					'type'            => $stage['type'],
					'color'           => $stage['color'],
					'position'        => (int) $stage['position'],
					'is_interview'    => ( $interview_id > 0 && (int) $stage['id'] === $interview_id ),
					// Whether entering this open stage emails the candidate by
					// itself (a module that emails on entry). The board and the drawer
					// ask "Email the candidate?" from this, as they do for
					// won/lost moves; without it the email went out with no
					// choice offered. Won/lost stages have their own prompt, so
					// this stays false for them. The filter is documented in
					// InboxPage::enqueue(), whose bulk-move confirm asks it too.
					'emails_on_entry' => $open && (bool) apply_filters( 'vakanssi/pipeline/stage_emails_on_entry', false, (int) $stage['id'] ),
				);
			},
			$stages
		);

		return new \WP_REST_Response( $items, 200 );
	}

	/**
	 * Whether the applicant's self-declared country sits inside a remote job's
	 * eligible-country list. `na` for non-remote jobs (no such list), `unknown`
	 * when the applicant did not declare one.
	 *
	 * @param int    $job_id  Job id.
	 * @param string $country Declared ISO alpha-2 code, or ''.
	 * @return array{status: string, country?: string, country_name?: string}
	 */
	private function country_eligibility( $job_id, $country ) {
		$job = ( new JobFields() )->get( $job_id );
		if ( 'remote' !== $job['workplace'] ) {
			return array( 'status' => 'na' );
		}

		$country = strtoupper( trim( (string) $country ) );
		if ( '' === $country ) {
			return array( 'status' => 'unknown' );
		}

		$eligible  = array_map( 'strtoupper', array_map( 'strval', (array) $job['remote_countries'] ) );
		$countries = Iso::countries();

		return array(
			'status'       => in_array( $country, $eligible, true ) ? 'eligible' : 'ineligible',
			'country'      => $country,
			'country_name' => isset( $countries[ $country ] ) ? $countries[ $country ] : $country,
		);
	}

	/**
	 * Build the drawer's server-rendered timeline: audit-log entries merged with
	 * the email log, newest first, capped so the drawer stays fast.
	 *
	 * @param int $id Application id.
	 * @return array<int, array{label: string, actor: string, date: string, ts: int}>
	 */
	private function build_timeline( $id ) {
		$timeline = array();

		foreach ( ( new ActivityRepository() )->for_entity( 'application', $id, 40 ) as $row ) {
			$timeline[] = array(
				'label' => $this->activity_label( $row ),
				'actor' => $this->actor_name( (int) $row['user_id'] ),
				'date'  => $this->format_utc( $row['created_at'] ),
				'ts'    => strtotime( $row['created_at'] . ' UTC' ),
			);
		}

		$emails = ( new EmailRepository() )->for_application( $id );

		// Resolved at most once per drawer open, and only when a row will
		// actually offer a Resend: `resend_to` needs the candidate's CURRENT
		// address, which is a different question from the address on the row.
		$notifications = new Notifications();
		$candidate     = null;
		$resolved      = false;

		foreach ( $emails as $row ) {
			// is_resendable() is given the logged SUBJECT as well: it is what tells
			// one label-only row of this application from another (the log records
			// no stage), so a claimant can answer for THIS row, not for the label.
			$template   = isset( $row['template'] ) ? (string) $row['template'] : '';
			$subject    = isset( $row['subject'] ) ? (string) $row['subject'] : '';
			$resendable = Notifications::is_resendable( $template, $id, $subject );
			$resend_to  = '';

			if ( $resendable ) {
				if ( ! $resolved ) {
					$application = ( new ApplicationRepository() )->find( $id );
					$candidate   = $application && ! empty( $application['candidate_id'] )
						? ( new CandidateRepository() )->find( (int) $application['candidate_id'] )
						: null;
					$resolved    = true;
				}

				// A row that cannot resolve a recipient keeps an empty
				// `resend_to`; the client then falls back to a generic
				// confirmation rather than naming an address that is not where
				// the message would go.
				$target    = $notifications->resend_recipient( $template, $row, $candidate );
				$resend_to = is_wp_error( $target ) ? '' : (string) $target;
			}

			$timeline[] = array(
				'label'      => $this->email_label( $row ),
				'actor'      => '',
				'date'       => $this->format_utc( $row['created_at'] ),
				'ts'         => strtotime( $row['created_at'] . ' UTC' ),
				// Email-specific fields: subject preview + a resend affordance.
				// `resendable` gates that affordance: only a row whose logged
				// `template` can actually be re-rendered gets the button. The
				// column carries bare labels too (`custom`, `interview_invite`,
				// ...) and only a subject is stored, so those
				// rows have no body to rebuild — offering Resend there just
				// produced a 409.
				//
				// `resend_to` is where a resend would ACTUALLY go, which for a
				// candidate-facing row is their address as it stands today, not
				// the one on the row. The two differ in exactly the case the
				// affordance exists for (a mistyped address, since corrected),
				// so the client has to be told rather than left to assume.
				'kind'       => 'email',
				'id'         => (int) $row['id'],
				'subject'    => $subject,
				'status'     => isset( $row['status'] ) ? (string) $row['status'] : '',
				'resendable' => $resendable,
				'resend_to'  => $resend_to,
			);
		}

		usort(
			$timeline,
			static function ( $a, $b ) {
				return $b['ts'] <=> $a['ts'];
			}
		);

		return array_slice( $timeline, 0, 30 );
	}

	/**
	 * Human-readable label for an activity (audit-log) row.
	 *
	 * @param array<string, mixed> $row Activity row.
	 * @return string
	 */
	private function activity_label( array $row ) {
		$action = isset( $row['action'] ) ? (string) $row['action'] : '';

		switch ( $action ) {
			case 'application_created':
				return __( 'Application received', 'vakanssi' );

			case 'stage_changed':
				$changes = json_decode( (string) $row['changes'], true );
				$to      = isset( $changes['to'] ) ? (int) $changes['to'] : 0;
				$stage   = ( new StageRepository() )->find( $to );
				$name    = $stage ? $stage['name'] : ( '#' . $to );

				/* translators: %s: destination pipeline stage name. */
				return sprintf( __( 'Moved to %s', 'vakanssi' ), $name );

			case 'details_updated':
				return __( 'Details updated', 'vakanssi' );

			case 'email_not_sent_time':
				// A message that was queued and then never attempted, because the
				// shutdown flush ran out of its time budget. It leaves no email-log
				// row (nothing was composed), so without this it would be invisible.
				return __( 'An email was not sent: the site ran out of time delivering a batch', 'vakanssi' );

			default:
				return ucfirst( str_replace( '_', ' ', $action ) );
		}
	}

	/**
	 * Human-readable label for a logged email row.
	 *
	 * @param array<string, mixed> $row Email row.
	 * @return string
	 */
	private function email_label( array $row ) {
		$nouns = array(
			'custom'                      => __( 'Message', 'vakanssi' ),
			'confirmation'                => __( 'Confirmation email', 'vakanssi' ),
			'reject'                      => __( 'Rejection email', 'vakanssi' ),
			'offer'                       => __( 'Offer email', 'vakanssi' ),
			'recruiter_notification'      => __( 'Team notification', 'vakanssi' ),
			'interview_invite'            => __( 'Interview invite', 'vakanssi' ),
			'interview_cancel'            => __( 'Interview cancellation', 'vakanssi' ),
		);

		$template = isset( $row['template'] ) ? (string) $row['template'] : '';
		// Every value a producer writes to this column must have a noun here;
		// tests/Integration/EmailTemplateVocabularyTest.php enforces it. The
		// fallback is for rows written by a version this code has not met.
		$noun   = isset( $nouns[ $template ] ) ? $nouns[ $template ] : ucfirst( str_replace( '_', ' ', $template ) );
		$status = isset( $row['status'] ) ? (string) $row['status'] : '';

		// One whole sentence per status rather than a sent-sentence with
		// " (failed)" glued on. The old form could not be reordered by a
		// translator, and it read every non-`sent` status as a failure: a claim
		// row is `sending` for the length of the wp_mail() call and for up to
		// five minutes after a request dies, so the drawer told recruiters that
		// an email currently going out had failed.
		if ( 'sending' === $status ) {
			/* translators: 1: email type (e.g. "Rejection email"), 2: recipient email address. */
			return sprintf( __( '%1$s to %2$s is being sent', 'vakanssi' ), $noun, $row['recipient'] );
		}

		if ( 'sent' !== $status ) {
			/* translators: 1: email type (e.g. "Rejection email"), 2: recipient email address. */
			return sprintf( __( '%1$s to %2$s could not be sent', 'vakanssi' ), $noun, $row['recipient'] );
		}

		/* translators: 1: email type (e.g. "Rejection email"), 2: recipient email address. */
		return sprintf( __( '%1$s sent to %2$s', 'vakanssi' ), $noun, $row['recipient'] );
	}

	/**
	 * Resolve a user id to a display name for the timeline.
	 *
	 * @param int $user_id User id (0 = system/unauthenticated).
	 * @return string
	 */
	private function actor_name( $user_id ) {
		if ( $user_id <= 0 ) {
			return '';
		}

		$user = get_userdata( $user_id );

		return $user ? $user->display_name : '';
	}

	/**
	 * Format a MySQL UTC datetime for display, honouring the site's date format
	 * and timezone.
	 *
	 * @param string $mysql_utc MySQL datetime string (UTC).
	 * @return string
	 */
	private function format_utc( $mysql_utc ) {
		return wp_date( vakanssi_datetime_format(), strtotime( $mysql_utc . ' UTC' ) );
	}

	/**
	 * The fresh application a 409 carries as `current`: the full drawer
	 * payload for a requester who may view that application, otherwise only
	 * what the board needs to settle (settle_answer()).
	 *
	 * @param \WP_REST_Request $request Request (its `id` is the application).
	 * @return array<string, mixed>|null
	 */
	private function conflict_current( \WP_REST_Request $request ) {
		if ( ! $this->may_view( $request ) ) {
			return $this->settle_answer( absint( $request['id'] ) );
		}
		$fresh = $this->show( $request );

		return is_wp_error( $fresh ) ? null : $fresh->get_data();
	}

	/**
	 * The one answer every application write route gives: `$full()` (the
	 * full drawer payload, a timeline, the file list) only to a requester who
	 * may view that application, the drawer GET's own gate. A role that may
	 * rate, move or edit an application but not view it gets settle_answer(),
	 * never contact details, files or history a GET of the same application
	 * refuses it. StageVersion1312Test enumerates the routes.
	 *
	 * @param \WP_REST_Request $request Request (its `id` is the application).
	 * @param callable|array   $full    The full answer, or a callable that builds it from the request.
	 * @param int              $status  HTTP status for an array answer.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function write_answer( \WP_REST_Request $request, $full, $status = 200 ) {
		if ( ! $this->may_view( $request ) ) {
			return new \WP_REST_Response( $this->settle_answer( absint( $request['id'] ) ), $status );
		}
		$data = is_callable( $full ) ? call_user_func( $full, $request ) : $full;
		if ( $data instanceof \WP_REST_Response || is_wp_error( $data ) ) {
			return $data;
		}

		return new \WP_REST_Response( $data, $status );
	}

	/**
	 * The application's timeline, as the email routes answer it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function timeline_answer( \WP_REST_Request $request ) {
		return array( 'timeline' => $this->build_timeline( absint( $request['id'] ) ) );
	}

	/**
	 * The application's file list, as the file routes answer it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function files_answer( \WP_REST_Request $request ) {
		return array( 'files' => $this->shape_files( absint( $request['id'] ) ) );
	}

	/**
	 * Whether the requester may view the application the request names.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private function may_view( \WP_REST_Request $request ) {
		return (bool) $this->service( 'authz' )->can( get_current_user_id(), 'view_applications', absint( $request['id'] ) );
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
	private function settle_answer( $id ) {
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
	 * Normalise a DB row for the API.
	 *
	 * Delegates to {@see ApplicationShape}, kept as a thin wrapper (rather than inlining the call at
	 * both `array_map` and `show()` call sites) so this class's public shape
	 * stays exactly as it was pre-extraction.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private function shape_row( array $row ) {
		return ApplicationShape::shape( $row );
	}
}
