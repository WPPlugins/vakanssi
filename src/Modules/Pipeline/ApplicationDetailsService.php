<?php
/**
 * Application details editing.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Edits a submitted application's contact details + source (spec-locked scope:
 * the cover letter is candidate testimony and stays read-only).
 *
 * Contact fields (name/email/phone) and person-level enrichment (LinkedIn URL,
 * declared country) all live on the shared candidates row/meta — an edit fixes
 * the person everywhere — so this delegates to {@see CandidateContactService},
 * the one shared write path (collision guard, validation, candidate meta).
 * `source` is the APPLICATION's own field (not the candidate's) and is handled
 * here directly. The audit row records changed field KEYS only — never values
 * — to preserve the GDPR eraser's PII-free-audit guarantee.
 *
 * An optimistic-concurrency precondition (`$expected_version`) is applied as a
 * compare-and-swap INSIDE the write, so a stale drawer read can never silently
 * overwrite an edit someone else made in the meantime. It used to be a SELECT
 * compared in PHP against `max(updated_at)` — which both let two writers pass
 * before either wrote, and could not tell two edits in the same second apart,
 * since DATETIME has one-second resolution. See claim_details_version().
 */
final class ApplicationDetailsService {

	/**
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * @var CandidateRepository
	 */
	private $candidates;

	/**
	 * Constructor.
	 *
	 * @param ApplicationRepository|null $applications Application repo.
	 * @param CandidateRepository|null   $candidates   Candidate repo.
	 */
	public function __construct( ?ApplicationRepository $applications = null, ?CandidateRepository $candidates = null ) {
		$this->applications = $applications ? $applications : new ApplicationRepository();
		$this->candidates   = $candidates ? $candidates : new CandidateRepository();
	}

	/**
	 * Apply edits to an application.
	 *
	 * @param int                  $application_id       Application id.
	 * @param array<string, mixed> $fields               Any of: first_name, last_name, email, phone,
	 *                                                    linkedin_url, country, source.
	 * @param string|null          $expected_version     Optimistic-concurrency precondition: the
	 *                                                    drawer payload's `details_version`, an
	 *                                                    opaque "<app>.<candidate>" pair of
	 *                                                    monotonic counters the caller last read.
	 *                                                    A losing compare-and-swap is reported as a
	 *                                                    `vakanssi_conflict` (409) and nothing is
	 *                                                    written. Absent or an empty string means
	 *                                                    no precondition (legacy last-write-wins).
	 * @return true|\WP_Error True on success (including a no-op), WP_Error otherwise.
	 */
	public function update( $application_id, array $fields, $expected_version = null ) {
		$apps        = $this->applications;
		$candidates  = $this->candidates;
		$application = $apps->find( (int) $application_id );

		if ( ! $application || ! $application['candidate_id'] ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$candidate = $candidates->find( (int) $application['candidate_id'] );
		if ( ! $candidate ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Candidate not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		// The candidate's phone and the application's source are both
		// varchar(64). Refused here, before the edit is claimed, with a message
		// naming the field; the source write below used to fail as "Could not
		// save the changes." instead.
		$too_long = CandidateRepository::too_long( $fields );
		if ( $too_long ) {
			return $too_long;
		}

		// The precondition is NOT checked here. It used to be: SELECT the live
		// timestamps, compare in PHP, then write — which meant two callers both
		// passed before either wrote, and one edit was silently lost with a 200.
		// The comparison now happens inside a conditional UPDATE below, once the
		// transaction is open, so the database arbitrates. An empty string is
		// still treated the same as absent, not as a token that cannot match, so
		// a caller echoing back '' does not accidentally opt in.
		$has_precondition = null !== $expected_version && '' !== $expected_version;

		// Contact + enrichment fields all live on the person — delegate to the one
		// shared write path (collision guard, validation, candidate meta). 'source'
		// here means the APPLICATION's source, not the candidate's, so it is handled
		// separately below and NOT passed through. The email-collision 409 (both the
		// pre-check and the duplicate-key write race) comes back from that service.
		$contact_fields = array_intersect_key(
			$fields,
			array_flip( array( 'first_name', 'last_name', 'email', 'phone', 'linkedin_url', 'country' ) )
		);

		// Every refusal of the person fields comes before the claim, as in the
		// candidate profile: CandidateContactService::refusal() runs the checks
		// update() runs. The transaction below also rolls a claim back, but only
		// where the tables support transactions; refusing first does not depend
		// on that.
		$planned = array();
		if ( $contact_fields ) {
			$planned = ( new CandidateContactService() )->changes( (int) $application['candidate_id'], $contact_fields );
			if ( is_wp_error( $planned ) ) {
				return $planned;
			}
		}
		// A save that changes nothing claims nothing (see the candidate
		// profile's update): a claim is never given back, and where the
		// rollback undoes nothing (MyISAM) one taken for nothing stays spent.
		$source_changes = array_key_exists( 'source', $fields )
			&& ApplicationShape::source_from_input( sanitize_text_field( (string) $fields['source'] ), (string) $application['source'] ) !== (string) $application['source'];
		if ( array() === $planned && ! $source_changes ) {
			return true; // No-op.
		}

		// Outer transaction owns the final commit/rollback for this whole edit.
		// CandidateContactService opens its OWN Transaction internally; this outer
		// transaction's real START TRANSACTION incremented Transaction's
		// process-static depth counter, so the inner transaction sees nesting
		// (depth > 0) and downgrades to a nested SAVEPOINT (release-on-commit)
		// instead of an independent COMMIT — so a later failure (e.g. the source
		// write) can still roll back the candidate/meta change it already made.
		// This holds in production too, where a plugin-opened START TRANSACTION
		// doesn't change @@autocommit — see Transaction's docblock.
		$tx = new Transaction( 'details' );

		// Claim the edit. Both rows are claimed because the drawer edits both
		// (contact fields on the candidate, source on the application) and the
		// token covers both, so a concurrent edit to either must invalidate this
		// one. Inside the transaction, so a lost claim rolls back cleanly and the
		// winning claim holds its row lock for the rest of the write. The
		// candidate row first, then the application: the order every candidate
		// delete, erasure and merge takes. Application first deadlocked with a
		// staff delete of the same person (review r1 of PR #543).
		if ( $has_precondition ) {
			list( $expected_app, $expected_candidate ) = self::split_version( (string) $expected_version );

			$claimed = 1 === $this->candidates->claim_details_version( (int) $application['candidate_id'], $expected_candidate )
				&& 1 === $this->applications->claim_details_version( (int) $application_id, $expected_app );

			if ( ! $claimed ) {
				$tx->rollback();

				return new \WP_Error(
					'vakanssi_conflict',
					__( 'These details were changed by someone else while you were editing. Review the current values and try again.', 'vakanssi' ),
					array(
						'status'       => 409,
						// Used when the newer edit is this same user's, from
						// another tab, window or device (AbstractController::conflict_response()).
						'self_message' => __( 'You already changed these details somewhere else (another tab, window or device). Review the current values and try again.', 'vakanssi' ),
					)
				);
			}
		} elseif ( ! $this->candidates->lock_existing( (int) $application['candidate_id'] ) ) {
			global $wpdb;
			$failed = '' !== $wpdb->last_error;
			$tx->rollback();
			return $failed ? new \WP_Error( 'vakanssi_update_failed', __( 'Could not save the changes.', 'vakanssi' ), array( 'status' => 500 ) ) : new \WP_Error( 'vakanssi_not_found', __( 'Candidate not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$changed         = array();
		$contact_changed = array();
		if ( $contact_fields ) {
			// Announced after this transaction commits, below.
			$result = ( new CandidateContactService() )->update( (int) $application['candidate_id'], $contact_fields, false );
			if ( is_wp_error( $result ) ) {
				$tx->rollback();
				return $result;
			}
			$changed         = $result;
			$contact_changed = $result;
		}

		if ( array_key_exists( 'source', $fields ) ) {
			// The drawer shows the source by name, so the name of the stored
			// value comes back as "no change" (ApplicationShape::source_from_input()).
			$source = ApplicationShape::source_from_input( sanitize_text_field( (string) $fields['source'] ), (string) $application['source'] );
			if ( $source !== (string) $application['source'] ) {
				if ( false === $apps->update( (int) $application_id, array( 'source' => $source ) ) ) {
					$tx->rollback();
					return new \WP_Error( 'vakanssi_update_failed', __( 'Could not save the changes.', 'vakanssi' ), array( 'status' => 500 ) );
				}
				$changed[] = 'source';
			}
		}

		if ( empty( $changed ) ) {
			// Roll back rather than commit: the claim above already incremented the
			// version, and a save that changed nothing must not invalidate everyone
			// else's token. Nothing else was written, so there is nothing to lose.
			$tx->rollback();

			return true; // No-op.
		}

		// A caller that did not opt into the precondition still has to advance the
		// token, or someone who DID opt in would keep a token that still looks
		// current after this edit landed.
		if ( ! $has_precondition ) {
			$this->candidates->bump_details_version( (int) $application['candidate_id'] );
			$this->applications->bump_details_version( (int) $application_id );
		}

		if ( ! $tx->commit() ) {
			return new \WP_Error( 'vakanssi_update_failed', __( 'Could not save the changes.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		// After the commit, so listeners see the saved data and hold no lock.
		CandidateContactService::announce( (int) $application['candidate_id'], $contact_changed );

		// Field KEYS only — audit rows stay PII-free (eraser guarantee). Logged
		// AFTER commit so a rollback never leaves a spurious audit row behind.
		vakanssi()->get( 'audit' )->log( 'application', (int) $application_id, 'details_updated', array( 'fields' => $changed ) );

		/**
		 * Fires after an application record is updated (rating, status, or
		 * field edits) — but never for a stage change, which fires
		 * {@see 'vakanssi/application/stage_changed'} instead, nor for
		 * creation or deletion.
		 *
		 * @since 0.32.0
		 *
		 * @param int                $application_id Application id.
		 * @param array<int, string> $changed        Changed field names (no old/new
		 *                                            values — see {@see CandidateContactService::update()}).
		 */
		do_action( 'vakanssi/application/updated', (int) $application_id, $changed );

		return true;
	}

	/**
	 * The current details-edit token for an application: the application's and
	 * its candidate's version counters, as one opaque string.
	 *
	 * Opaque on purpose — callers echo it back untouched. Both halves are needed
	 * because the drawer edits both rows, so an edit to either must invalidate a
	 * token minted before it.
	 *
	 * @param int $application_id Application id.
	 * @return string Token, or '' when the application or candidate is gone.
	 */
	public function details_version( $application_id ) {
		$application = $this->applications->find( (int) $application_id );
		if ( ! $application || ! $application['candidate_id'] ) {
			return '';
		}

		$candidate = $this->candidates->find( (int) $application['candidate_id'] );
		if ( ! $candidate ) {
			return '';
		}

		return (int) ( $application['details_version'] ?? 0 ) . '.' . (int) ( $candidate['details_version'] ?? 0 );
	}

	/**
	 * Split a token back into its two counters.
	 *
	 * A malformed token yields (-1, -1), which can never match a real row, so a
	 * caller sending junk gets a clean 409 rather than an accidental write.
	 *
	 * @param string $token Token from details_version().
	 * @return array{0:int,1:int}
	 */
	private static function split_version( $token ) {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! ctype_digit( $parts[1] ) ) {
			return array( -1, -1 );
		}

		return array( (int) $parts[0], (int) $parts[1] );
	}
}
