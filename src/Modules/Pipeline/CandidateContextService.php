<?php
/**
 * Candidate cross-application context service.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Security\AuthorizationPolicy;
use Vakanssi\Support\JobTitle;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Assembles the "Candidate history" bridge shown in the pipeline card + drawer:
 * a person's OTHER applications (across every job), resolved to display shape and
 * scoped to what the viewer is allowed to see.
 *
 * It reads only the `candidates`/`applications` tables, so a recruiter can see
 * that the person in front of them is a known applicant with history.
 * The pure counting/flagging lives in {@see CandidateContext}; this class owns
 * the DB read, authorization scoping, and stage-name resolution.
 */
final class CandidateContextService {

	/**
	 * Upper bound on related applications returned (a spammy re-applicant should
	 * not bloat the drawer payload).
	 */
	const MAX_RELATED = 25;

	/**
	 * Application repository.
	 *
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * Stage service (for resolving stage names per job).
	 *
	 * @var StageService
	 */
	private $stages;

	/**
	 * Authorization policy (object-level scoping).
	 *
	 * @var AuthorizationPolicy
	 */
	private $authz;

	/**
	 * Constructor.
	 *
	 * @param ApplicationRepository|null $applications Application repository.
	 * @param StageService|null          $stages       Stage service.
	 * @param AuthorizationPolicy|null   $authz        Authorization policy.
	 */
	public function __construct( ?ApplicationRepository $applications = null, ?StageService $stages = null, ?AuthorizationPolicy $authz = null ) {
		$this->applications = $applications ? $applications : new ApplicationRepository();
		$this->stages       = $stages ? $stages : new StageService();
		$this->authz        = $authz ? $authz : new AuthorizationPolicy();
	}

	/**
	 * The candidate's other applications relative to the one being viewed.
	 *
	 * @param int $application_id The application currently open (excluded).
	 * @param int $candidate_id   The candidate (person) id.
	 * @param int $current_job_id The job the open application targets.
	 * @return array{related: array<int, array<string, mixed>>, summary: array{count: int, active_count: int, has_reapplied: bool}}
	 */
	public function for_application( $application_id, $candidate_id, $current_job_id ) {
		$application_id = (int) $application_id;
		$candidate_id   = (int) $candidate_id;
		$current_job_id = (int) $current_job_id;

		$empty = array(
			'related' => array(),
			'summary' => array(
				'count'         => 0,
				'total'         => 0,
				'jobs_count'    => 0,
				'active_count'  => 0,
				'has_reapplied' => false,
				'first_applied' => '',
			),
		);

		if ( $candidate_id <= 0 ) {
			return $this->filter( $empty, $application_id, $candidate_id );
		}

		$rows    = $this->scope( $this->applications->for_candidate( $candidate_id ) );
		$context = CandidateContext::summarize( $rows, $application_id, $current_job_id );

		$related = array();
		foreach ( $context['related'] as $app ) {
			$related[] = $this->shape( $app );
		}

		// The repository returns rows id-ascending; show the most recent first,
		// then bound the list so the payload stays small.
		$related = array_slice( array_reverse( $related ), 0, self::MAX_RELATED );

		$result = array(
			'related' => $related,
			'summary' => $context['summary'],
		);

		return $this->filter( $result, $application_id, $candidate_id );
	}

	/**
	 * Drop applications the current user is not allowed to view.
	 *
	 * Capability-only by default; a `vakanssi/authz/can` listener (assignment
	 * scoping, say) narrows this to the applications the viewer may see.
	 *
	 * @param array<int, array<string, mixed>> $rows Application rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function scope( array $rows ) {
		if ( empty( $rows ) ) {
			return $rows;
		}

		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = (int) $row['id'];
		}

		$allowed = $this->authz->filter_allowed( null, 'view_applications', $ids );
		if ( count( $allowed ) === count( $ids ) ) {
			return $rows;
		}

		$allowed = array_flip( array_map( 'intval', $allowed ) );

		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $allowed ) {
					return isset( $allowed[ (int) $row['id'] ] );
				}
			)
		);
	}

	/**
	 * Normalise one application row into the drawer's related-history shape.
	 *
	 * @param array<string, mixed> $app Application row.
	 * @return array<string, mixed>
	 */
	private function shape( array $app ) {
		$job_id   = isset( $app['job_id'] ) ? (int) $app['job_id'] : 0;
		$stage_id = isset( $app['stage_id'] ) ? (int) $app['stage_id'] : 0;

		$stage_map = $this->stages->map_for_job( $job_id );
		$stage     = isset( $stage_map[ $stage_id ] ) ? $stage_map[ $stage_id ] : null;

		$title = isset( $app['job_title'] ) ? (string) $app['job_title'] : '';
		if ( '' === $title && $job_id > 0 ) {
			$title = JobTitle::current( $job_id );
		}

		return array(
			'id'         => isset( $app['id'] ) ? (int) $app['id'] : 0,
			'job_id'     => $job_id,
			// get_the_title() text, rendered as text by the drawer: decoded once.
			'job_title'  => PlainText::from_html( $title ),
			'stage_name' => $stage ? (string) $stage['name'] : '',
			'status'     => isset( $app['status'] ) ? (string) $app['status'] : 'active',
			'created_at' => isset( $app['created_at'] ) ? (string) $app['created_at'] : '',
		);
	}

	/**
	 * Apply the extension filter to the assembled context.
	 *
	 * @param array<string, mixed> $result         The context result.
	 * @param int                  $application_id The application being viewed.
	 * @param int                  $candidate_id   The candidate id.
	 * @return array<string, mixed>
	 */
	private function filter( array $result, $application_id, $candidate_id ) {
		/**
		 * Filter the candidate cross-application context (the drawer's
		 * "Candidate history"). Modules use this to enrich the person view (add
		 * interviews, say) without this service depending on them.
		 *
		 * @param array{related: array, summary: array} $result         The assembled context.
		 * @param int                                    $application_id The application being viewed.
		 * @param int                                    $candidate_id   The candidate (person) id.
		 */
		return (array) apply_filters( 'vakanssi/pipeline/candidate_context', $result, (int) $application_id, (int) $candidate_id );
	}
}
