<?php
/**
 * Pipeline move service.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Database\Repositories\ApplicationRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves applications between pipeline stages.
 *
 * A move updates the stage AND re-derives the application's coarse `status` from
 * the destination stage type, writes an audit entry, and fires an extension hook.
 * The two never drift because status is always computed here.
 */
class PipelineService {

	/**
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * @var StageService
	 */
	private $stages;

	/**
	 * @var AuditLogger
	 */
	private $audit;

	/**
	 * Constructor.
	 *
	 * @param ApplicationRepository|null $applications Application repo.
	 * @param StageService|null          $stages       Stage service.
	 * @param AuditLogger|null           $audit        Audit logger.
	 */
	public function __construct( ?ApplicationRepository $applications = null, ?StageService $stages = null, ?AuditLogger $audit = null ) {
		$this->applications = $applications ? $applications : new ApplicationRepository();
		$this->stages       = $stages ? $stages : new StageService();
		$this->audit        = $audit ? $audit : new AuditLogger();
	}

	/**
	 * Assign the entry stage to a freshly-captured application (stage_id still 0).
	 *
	 * @param int $application_id Application id.
	 * @param int $job_id         Job id.
	 * @return void
	 */
	public function assign_initial( $application_id, $job_id ) {
		$application = $this->applications->find( $application_id );
		if ( ! $application || (int) $application['stage_id'] > 0 ) {
			return;
		}

		$stage_id = $this->stages->first_stage_id( $job_id );
		if ( $stage_id > 0 ) {
			$this->applications->update( (int) $application_id, array( 'stage_id' => $stage_id ) );
		}
	}

	/**
	 * Move an application to a stage.
	 *
	 * Concurrency-safe: the actual stage/status write is a conditional UPDATE
	 * ({@see ApplicationRepository::move_stage()}) keyed on the row still
	 * being at the stage this request last saw it in, so two requests racing
	 * to move the same application (the board-drag race) cannot both
	 * silently apply — only one writes, and only that one fires the audit
	 * row and the `vakanssi/application/stage_changed` hook (email and the
	 * admin menu-count cache, among others, listen there). A caller that already knows which stage it expects the
	 * application to be in can pass `$expected_from_stage_id`; a mismatch
	 * against the LIVE row is reported as a `vakanssi_conflict` (409) before
	 * anything is written. Omitting it keeps the legacy last-write-wins
	 * behaviour for callers that don't track a precondition (e.g. the
	 * classic admin bulk-move action) — the compare-and-swap loop still runs
	 * underneath so side effects fire exactly once, with the accurate origin
	 * stage, for whichever request actually changes the row.
	 *
	 * Moving to the stage the application is already in — with the status a
	 * move there would derive already matching — is a no-op: it returns true
	 * without writing anything or firing anything, so re-dropping a card on
	 * its own column (or a client retrying a request that already landed)
	 * never double-logs or double-emails.
	 *
	 * The destination must be a stage of the pipeline the application's job
	 * uses ({@see StageService::for_job()}); any other stage is refused with
	 * `vakanssi_stage_not_in_pipeline` before anything is written, unless it is
	 * the stage the application sits in when the write is attempted. A stale
	 * `$expected_from_stage_id` is reported as the conflict first. The origin
	 * is not checked, so an application left in a stage its job no longer uses
	 * can still be moved into the job's current pipeline.
	 *
	 * @param int      $application_id         Application id.
	 * @param int      $stage_id               Destination stage id.
	 * @param int|null $expected_from_stage_id Optional precondition: the stage id the
	 *                                         caller last saw this application in. Absent
	 *                                         (null, the default) means no precondition.
	 * @return true|\WP_Error
	 */
	public function move( $application_id, $stage_id, $expected_from_stage_id = null ) {
		$application_id         = (int) $application_id;
		$stage_id               = (int) $stage_id;
		$expected_from_stage_id = null !== $expected_from_stage_id ? (int) $expected_from_stage_id : null;

		$application = $this->applications->find( $application_id );
		if ( ! $application ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ) );
		}

		$stage = $this->stages->find( $stage_id );
		if ( ! $stage ) {
			return new \WP_Error( 'vakanssi_bad_stage', __( 'Unknown pipeline stage.', 'vakanssi' ) );
		}

		// Only a stage of the pipeline this application's job uses: the same
		// list the board draws its columns from (GET /stages?job=), i.e. the
		// job's own stages, else the shared template. Checking only that the
		// stage exists let any job's stage id through, and the application then
		// sat in a column no board for its job shows. Checked inside the loop,
		// against the row each attempt reads.
		$pipeline = $this->stages->map_for_job( (int) $application['job_id'] );

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			// Derived fresh on every attempt, from the row this attempt actually
			// read. Hoisting this out of the loop is what made the retry unsound:
			// a second attempt would re-apply a status derived from the FIRST
			// read, so a withdrawal that landed in between was overwritten rather
			// than respected.
			$from        = (int) $application['stage_id'];
			$from_status = (string) $application['status'];
			$status      = $this->stages->status_for_type( $stage['type'] );

			// A withdrawal is the candidate's decision, and an open stage is only
			// pipeline POSITION — so moving the card must not quietly overturn it.
			// Without this, dragging a withdrawn candidate reset them to `active`
			// with no prompt, and stage entry then emailed them. Reactivating stays
			// the job of the explicit `reopen` action.
			//
			// Won/lost are deliberately exempt: those stages are an OUTCOME, not a
			// position, so dragging someone to Hired is an unambiguous statement
			// that they came back.
			if ( 'withdrawn' === $from_status && StageService::TYPE_OPEN === (string) $stage['type'] ) {
				$status = 'withdrawn';
			}

			// A caller with an explicit precondition asked to move FROM a specific
			// stage. On the first pass this rejects a stale client; on a retry the
			// row has demonstrably moved under us, so report the conflict rather
			// than silently applying against a stage the caller never agreed to.
			if ( null !== $expected_from_stage_id && $expected_from_stage_id !== $from ) {
				return $this->conflict_error();
			}

			// The stage this attempt read the application in is exempt, so a card
			// re-dropped on its own (retired) column is not refused for that
			// reason. Checked per attempt: exempting it from the first read let a
			// retry write the retired stage after a concurrent move took the
			// application out of it. After the precondition, so a stale client
			// still gets the conflict and the live row.
			if ( $from !== $stage_id && ! isset( $pipeline[ $stage_id ] ) ) {
				return new \WP_Error( 'vakanssi_stage_not_in_pipeline', __( 'That stage is not in this job\'s pipeline.', 'vakanssi' ), array( 'status' => 400 ) );
			}

			// Already in the desired end state — either because the caller
			// re-dropped a card on its own column, or because another request
			// performed this exact move while we were racing it. Returning true
			// without writing is what stops a retry from double-logging and
			// double-emailing one real change.
			if ( $from === $stage_id && $from_status === $status ) {
				return true;
			}

			$affected = $this->applications->move_stage( $application_id, $stage_id, $status, $from, $from_status );

			if ( $affected > 0 ) {
				$this->audit->log(
					'application',
					$application_id,
					'stage_changed',
					array(
						'from'   => $from,
						'to'     => $stage_id,
						'status' => $status,
					)
				);

				/**
				 * Fires after an application moves stage.
				 *
				 * @param int    $application_id Application id.
				 * @param int    $stage_id       Destination stage id.
				 * @param int    $from           Previous stage id.
				 * @param string $status         Derived application status.
				 */
				do_action( 'vakanssi/application/stage_changed', $application_id, $stage_id, $from, $status );

				return true;
			}

			// Lost the race: another request changed the row's stage or status
			// between our read and our write. Re-read the live state; the top of
			// the next iteration re-derives the destination status from it and
			// re-applies the precondition and no-op checks against it.
			$application = $this->applications->find( $application_id );
			if ( ! $application ) {
				return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ) );
			}
		}

		return $this->conflict_error();
	}

	/**
	 * The shared conflict error a stale precondition or an exhausted
	 * compare-and-swap retry loop returns.
	 *
	 * @return \WP_Error
	 */
	private function conflict_error() {
		return new \WP_Error(
			'vakanssi_conflict',
			__( 'Someone else moved this application. It is shown in its current stage.', 'vakanssi' )
		);
	}
}
