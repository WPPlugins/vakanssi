<?php
/**
 * Data-retention purge service.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Privacy;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Database\Schema;
use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enforces data retention by anonymising applications whose retention deadline
 * has passed.
 *
 * Per the ratified policy, expiry ANONYMISES rather than hard-deletes: the CV
 * bytes, file rows, and custom-field meta are removed and the candidate's PII is
 * scrubbed (once they have no remaining live applications), but the application
 * row — stage, dates, job — is kept so pipeline counts stay accurate. Runs daily
 * via cron, in bounded batches.
 *
 * Per application, the row cascade (file rows, meta, linked PII tables, the
 * scrub UPDATE) runs inside a {@see Transaction} — mirroring {@see
 * \Vakanssi\Modules\Pipeline\ApplicationService::delete()} — so a mid-cascade
 * failure can never leave a row half-purged (e.g. notes gone but
 * `anonymized_at` unset). The transaction first claims the application row, then
 * reads its files; CV bytes are deleted before any row is touched, and a byte
 * delete cannot be rolled back (filesystem deletes are not transactional); a
 * failed byte delete still keeps its file row and defers the deadline exactly
 * as before.
 */
class RetentionService {

	/**
	 * @var FileRepository
	 */
	private $files;

	/**
	 * @var ApplicationMetaRepository
	 */
	private $meta;

	/**
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * @var AuditLogger
	 */
	private $audit;

	/**
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * Constructor.
	 *
	 * @param FileRepository|null            $files        File repo.
	 * @param ApplicationMetaRepository|null $meta         Meta repo.
	 * @param ProtectedStorage|null          $storage      Storage.
	 * @param AuditLogger|null               $audit        Audit logger.
	 * @param ApplicationRepository|null     $applications Application repo. Appended last
	 *                                                      (not reordered) so existing
	 *                                                      positional constructor calls
	 *                                                      stay valid.
	 */
	public function __construct( ?FileRepository $files = null, ?ApplicationMetaRepository $meta = null, ?ProtectedStorage $storage = null, ?AuditLogger $audit = null, ?ApplicationRepository $applications = null ) {
		$this->files        = $files ? $files : new FileRepository();
		$this->meta         = $meta ? $meta : new ApplicationMetaRepository();
		$this->storage      = $storage ? $storage : new ProtectedStorage();
		$this->audit        = $audit ? $audit : new AuditLogger();
		$this->applications = $applications ? $applications : new ApplicationRepository();
	}

	/**
	 * Anonymise expired applications. Returns the number processed.
	 *
	 * While the storage location is not valid
	 * ({@see ProtectedStorage::has_valid_location()}) no folder can be
	 * searched, so an application that still has CV rows is held: nothing of
	 * it is touched, `retention_until` stays and `anonymized_at` stays empty,
	 * so it is picked up again once the owner fixes the location. One
	 * `retention_held_storage_invalid` system audit row per run gives the
	 * count. Held applications are not counted as processed, so a batch made
	 * only of them does not chain another run that would select them again.
	 *
	 * @param int $limit Maximum applications to process in this run.
	 * @return int
	 */
	public function purge( $limit = 200 ) {
		global $wpdb;

		$apps       = vakanssi_table( 'applications' );
		$candidates = vakanssi_table( 'candidates' );
		$now        = current_time( 'mysql', true );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT id, candidate_id, job_id, created_at FROM %i WHERE retention_until IS NOT NULL AND retention_until < %s ORDER BY id ASC LIMIT %d',
				array( $apps, $now, (int) $limit )
			),
			ARRAY_A
		);

		$candidate_ids        = array();
		$failed_candidate_ids = array();
		$held_candidate_ids   = array();
		$held_for_storage     = 0;
		$storage_valid        = array() === (array) $rows || $this->storage->has_valid_location();

		foreach ( (array) $rows as $row ) {
			$application_id = (int) $row['id'];
			$candidate_id   = (int) $row['candidate_id'];

			// Captured from the SELECT above, BEFORE any write — the context a
			// veto callback (and the `purged` action below) sees is always the
			// pre-purge state, never a post-purge re-read.
			$context = array(
				'job_id'     => (int) $row['job_id'],
				'applied_at' => (string) $row['created_at'],
			);

			/**
			 * Filters whether an expired application is purged (anonymised) this
			 * run. VETO-ONLY: applied only after the built-in due-date check
			 * already selected this row as due, so a callback can hold a row back
			 * (e.g. an active legal hold) but can never make a not-yet-due
			 * application purge early. Returning false counts this application as
			 * PROCESSED for this run's batch/chain progression ({@see
			 * \Vakanssi\Modules\Privacy\PrivacyModule::run_purge()} decides
			 * whether to chain another batch from `purge()`'s returned count,
			 * which already includes vetoed rows) — a vetoed row is simply left
			 * untouched (its `retention_until` deadline is NOT cleared, so it is
			 * reconsidered on the next run) rather than retried in a loop here.
			 *
			 * @since 0.32.0
			 *
			 * @param bool                 $should_delete Whether to purge this application. Default true.
			 * @param int                  $application_id Application id.
			 * @param array{job_id:int, applied_at:string} $context Application context,
			 *                             captured before any purge write.
			 */
			if ( ! apply_filters( 'vakanssi/retention/should_delete', true, $application_id, $context ) ) {
				// Also remember the CANDIDATE, mirroring the rolled-back-application
				// exclusion below: a sibling application may purge cleanly in this
				// same batch and add the shared candidate_id to the sweep, but this
				// vetoed row is untouched (anonymized_at stays NULL) and would keep
				// counting as "not live" under the old predicate — this excludes the
				// candidate from the sweep outright as defense in depth, on top of
				// the live-predicate fix below (which alone already refuses to sweep
				// while ANY of the candidate's applications still has anonymized_at
				// NULL, vetoed or not).
				if ( $candidate_id ) {
					$held_candidate_ids[ $candidate_id ] = true;
				}
				continue;
			}

			$tx = new Transaction( 'retention' );

			/*
			 * Claim the application row before reading or scrubbing anything it
			 * owns, the same way ApplicationService::delete() does, and for the
			 * same reason, which erasure taught us and anonymisation had not
			 * learned. The file list is read after the claim too: read before
			 * it, a re-applied CV attached in between was missing from the list
			 * and survived on the anonymised row.
			 *
			 * purge_linked() walks the child tables one at a time. A note
			 * written by a recruiter while that walk is in progress
			 * landed in a table the sweep had already passed and survived it,
			 * sitting next to a row that now reports `anonymized_at` set: a
			 * compliance record saying "this application holds no live personal
			 * data" beside free text naming the candidate. Worse than the
			 * erasure case, because the purge also clears `retention_until`, so
			 * the row is never re-selected and the leak is permanent (measured:
			 * 24 of 24 collisions).
			 *
			 * The lock is the same one NotesService::post_note() takes, so the
			 * two serialise instead of interleaving.
			 * A row that vanished under us is skipped rather than scrubbed.
			 */
			if ( ! $this->applications->find_for_update( $application_id ) ) {
				$tx->rollback();
				continue;
			}

			// Remove CV bytes before any row is touched. Filesystem deletes
			// are not transactional, so a byte delete that already succeeded can
			// never be undone by a later rollback. Only COLLECT the file id once its
			// bytes are confirmed gone; on a failed physical delete keep the row (so
			// the bytes are not orphaned) and log it, and leave the retention
			// deadline in place so the next purge run retries, rather than marking a
			// still-PII-bearing row done. delete_stored_status() is idempotent (an
			// already-gone path reports `missing`), so if a collected row below
			// survives a rollback because a LATER step failed, retrying it next run
			// finds nothing and drops the row again, with an audit row, the same
			// as any other retried row.
			$files = $this->files->for_application_locked( $application_id );
			if ( false === $files ) {
				// The file list could not be read: retry next run, like any rolled-back row.
				$tx->rollback();
				if ( $candidate_id ) {
					$failed_candidate_ids[ $candidate_id ] = true;
				}
				continue;
			}

			// Fail closed while the storage location is not valid: a CV in a
			// reachable folder cannot be looked for, so dropping its row and
			// stamping the application anonymised would leave it on disk with
			// no record of where it is, never to be selected again. Hold the
			// whole application, and its candidate, untouched.
			if ( ! $storage_valid && array() !== $files ) {
				$tx->rollback();
				++$held_for_storage;
				if ( $candidate_id ) {
					$held_candidate_ids[ $candidate_id ] = true;
				}
				continue;
			}

			$files_pending      = 0;
			$file_ids_to_delete = array();
			foreach ( $files as $file ) {
				$status = $this->storage->delete_stored_status( (string) $file['path'] );
				if ( 'failed' !== $status ) {
					// Bytes that were not found in any storage folder (`missing`)
					// or could not even be looked for (`unresolvable`: the storage
					// folder is gone or the location is invalid) are not proof of
					// erasure. They are recorded before the pointer goes, as
					// ApplicationService::delete() does, so an operator can find
					// a survivor.
					if ( 'missing' === $status || 'unresolvable' === $status ) {
						$this->audit->log(
							'file',
							(int) $file['id'],
							'unresolvable' === $status ? 'file_delete_unresolvable' : 'file_delete_missing',
							array(
								'application_id' => $application_id,
								'path'           => (string) $file['path'],
								'storage_root'   => $this->storage->base_dir(),
							)
						);
					}
					$file_ids_to_delete[] = (int) $file['id'];
				} else {
					++$files_pending;
					$this->audit->log( 'file', (int) $file['id'], 'file_delete_failed', array( 'application_id' => $application_id ) );
				}
			}

			// The rest of the cascade — the collected file ROWS, the custom-field
			// meta, every other linked PII table, and the scrub UPDATE itself — runs
			// inside one transaction, so a mid-cascade failure can never leave the
			// row half-purged (e.g. notes gone but the sent-email log intact, or
			// meta gone but `anonymized_at` unset). Every step is attempted — this
			// mirrors ApplicationService::delete()'s cascade — and `$ok` is decided
			// once at the end, so one failure never masks what the other steps did.
			$ok = true;

			foreach ( $file_ids_to_delete as $file_id ) {
				if ( false === $this->files->delete( $file_id ) ) {
					$ok = false;
				}
			}

			if ( false === $this->meta->delete_for( $application_id ) ) {
				$ok = false;
			}

			// Purge the linked PII-bearing records (recruiter notes, sent-email log,
			// interviews with candidate contact details, and whatever else
			// PersonalDataCategories lists for an application). These hold
			// personal data with no value for pipeline counts, so anonymisation
			// must remove them too — mirroring the full-erasure cascade.
			if ( ! $this->purge_linked( $application_id ) ) {
				$ok = false;
			}

			// Scrub the payload; only clear the deadline once every file is gone, so a
			// failed physical delete is retried on the next run instead of being
			// silently abandoned with the bytes still on disk. `anonymized_at` is
			// stamped unconditionally — it marks that THIS application no longer
			// references live PII, independent of whether the deadline itself could
			// be cleared yet. If files are still pending, the row is re-selected and
			// re-scrubbed next run; re-stamping anonymized_at then is harmless.
			$scrub = array(
				'payload'       => null,
				'anonymized_at' => $now,
				'updated_at'    => $now,
			);
			if ( 0 === $files_pending ) {
				$scrub['retention_until'] = null;
			}

			if ( false === $this->applications->update( $application_id, $scrub ) ) {
				$ok = false;
			}

			// Second sweep, AFTER the row is stamped anonymised — the mirror of
			// ApplicationService::delete()'s. The claim above stops a child
			// write from starting mid-cascade, and this catches anything that
			// had already started, so `anonymized_at` never gets set over
			// surviving personal data.
			if ( ! $this->purge_linked( $application_id ) ) {
				$ok = false;
			}
			if ( false === $this->meta->delete_for( $application_id ) ) {
				$ok = false;
			}

			if ( ! $ok ) {
				// Roll this application's whole cascade back and move on to the next
				// row — the deadline is untouched (still in the past), so the row is
				// simply re-selected and retried on the next run, the same retry
				// contract the byte-deletion path above already relies on. A failure
				// here must never abort the batch: the other rows in $rows are
				// unrelated and still get processed.
				//
				// Also remember the CANDIDATE, mirroring the should_delete veto
				// exclusion above: a sibling application of theirs may purge
				// cleanly in this same batch and add the shared candidate_id to
				// the sweep below, but the rollback undoes the anonymized_at
				// stamp along with everything else, so this row's anonymized_at
				// is back to NULL and it already reads as LIVE to the live-check
				// query under the current predicate (anonymized_at IS NULL — see
				// below) — so this exclusion is defense in depth, on top of the
				// live-predicate check below (which alone already refuses to
				// sweep while ANY of the candidate's applications still has
				// anonymized_at NULL, rolled back or not). Defer the whole
				// candidate to the next run instead — the same "defer, don't
				// decide early" contract as files_pending.
				$tx->rollback();
				if ( $candidate_id ) {
					$failed_candidate_ids[ $candidate_id ] = true;
				}
				continue;
			}

			$tx->commit();

			// Audited only AFTER the commit: an audit row for an anonymisation that
			// got rolled back would be a false compliance record.
			$this->audit->log( 'application', $application_id, 'application_anonymized', array() );

			/**
			 * Fires after an expired application's retention purge (anonymisation)
			 * completes.
			 *
			 * @since 0.32.0
			 *
			 * @param int                                    $application_id Application id.
			 * @param array{job_id:int, applied_at:string}    $context        Application
			 *                             context, captured BEFORE the purge (the row's
			 *                             PII fields are already scrubbed by the time
			 *                             this fires — do not re-read the row for them).
			 */
			do_action( 'vakanssi/retention/purged', $application_id, $context );

			if ( $candidate_id ) {
				$candidate_ids[ $candidate_id ] = true;
			}
		}

		// A candidate with ANY rolled-back OR vetoed application this run is
		// excluded from the sweep, even when a sibling application of theirs
		// purged cleanly — see the rollback branch and the should_delete veto
		// above. They are reconsidered next run, once the failing/held
		// application's own cascade has completed (or the veto lifts).
		$candidate_ids = array_diff_key( $candidate_ids, $failed_candidate_ids, $held_candidate_ids );

		// Anonymise candidates with no remaining live applications.
		//
		// An application is "live" whenever it has NOT been anonymized —
		// anonymized_at IS NULL — full stop, regardless of whether its deadline
		// has technically passed. This deliberately does NOT re-derive "due" from
		// retention_until: a due-but-not-yet-scrubbed application (one this batch
		// hasn't reached yet, or one a `vakanssi/retention/should_delete` veto is
		// holding back — e.g. a legal hold) must count as live exactly like a
		// not-yet-due one, or the candidate's identity (name/email/phone) gets
		// wiped out from under a still-live application that hasn't actually been
		// through the scrub. A successfully-scrubbed application always has
		// anonymized_at set (stamped unconditionally, even when file deletion is
		// still pending — see the scrub above), so it always drops out of this
		// count once processed; nothing here depends on retention_until at all.
		foreach ( array_keys( $candidate_ids ) as $candidate_id ) {
			// Captured BEFORE the blanking UPDATE below, so it can still be used
			// afterwards to clear stored copies of the same address, mirroring
			// what the manual erasure path (PrivacyEraser) does. Read with a raw
			// SELECT (only the one column needed) rather than
			// CandidateRepository::find()'s `SELECT *`.
			$email = (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare( 'SELECT email FROM %i WHERE id = %d', array( $candidates, $candidate_id ) )
			);
			// This person's earlier addresses (merged duplicates', or ones staff replaced), read before
			// the meta clear below removes them; their stored copies are cleared
			// alongside the current address's, except an address another
			// candidate now holds (see CandidateRepository::erasable_emails()).
			$repository = new CandidateRepository();
			$row        = $repository->find( $candidate_id );
			$earlier    = $row ? array_values( array_diff( $repository->erasable_emails( $row ), array( $email ) ) ) : array();

			// "Has no live application" is the PRECONDITION of the blanking, so
			// it is bound inside the write rather than read first and acted on
			// after. This half of purge() runs outside any transaction — the
			// per-application loop above closed its own at the previous commit —
			// so a separate SELECT COUNT(*) took no lock and left a real gap: an
			// application arriving between the count and the UPDATE landed live
			// on a candidate whose name, email and phone were about to be blanked
			// and whose email_normalized was about to be NULLed.
			//
			// Same shape as EmailRepository::insert_if_application_exists() and
			// CandidateRepository::claim_details_version(): the comparison
			// happens in the statement that depends on it. Read-then-act is not
			// a check.
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_candidates and vakanssi_applications (candidates written, applications checked in the same statement); no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
				$wpdb->prepare(
					"UPDATE %i SET first_name = '', last_name = '', email = '', email_normalized = NULL, phone = '', location = '', details_version = details_version + 1, updated_at = %s WHERE id = %d AND ( first_name <> '' OR last_name <> '' OR email <> '' OR email_normalized IS NOT NULL OR phone <> '' OR location <> '' ) AND NOT EXISTS ( SELECT 1 FROM %i WHERE candidate_id = %d AND anonymized_at IS NULL )",
					array( $candidates, $now, $candidate_id, $apps, $candidate_id )
				)
			);

			// Whether the follow-on scrubs should run is asked as a question
			// about the resulting STATE, not about the UPDATE's affected-row
			// count. MySQL reports rows *changed*, so a candidate already
			// blanked by an earlier run that died before finishing its scrubs
			// would report 0 and never get them — the row would sit blank with
			// its enrichment intact forever.
			//
			// A racer landing a new application after the UPDATE committed does
			// not make this wrong: the candidate is blank either way at that
			// point, which is the pre-existing condition half A's row claim
			// exists to resolve on the next run.
			$scrubbed = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_candidates and vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE id = %d AND email = '' AND email_normalized IS NULL AND NOT EXISTS ( SELECT 1 FROM %i WHERE candidate_id = %d AND anonymized_at IS NULL )",
					array( $candidates, $candidate_id, $apps, $candidate_id )
				)
			);

			if ( $scrubbed > 0 ) {
				$tags_cleared = true;

				// The candidate row itself is scrubbed above, but the person-level
				// enrichment (linkedin_url/country/website/headline/note) lives
				// separately in the `meta` JSON blob (see CandidateRepository) and is
				// PII-adjacent, so it must be cleared too.
				// clear_meta() empties the whole blob, earlier addresses included:
				// the anonymised row stays, so nothing personal may stay on it.
				( new CandidateRepository() )->clear_meta( $candidate_id );

				// The candidate's rows in plugin tables no application cascade
				// reaches, and stored copies of their details. See
				// AdditionalRecords.
				// A failure is not retried here (the candidate is already
				// blanked), so it is recorded: ids only, no personal data.
				$leftovers_cleared = ( new AdditionalRecords() )->clear_candidate( $candidate_id, $email ) && $tags_cleared;
				foreach ( $earlier as $address ) {
					$leftovers_cleared = ( new AdditionalRecords() )->clear_candidate( $candidate_id, $address ) && $leftovers_cleared;
				}
				if ( ! $leftovers_cleared ) {
					$this->audit->log( 'candidate', $candidate_id, 'candidate_leftovers_retained', array() );
				}

				$this->audit->log( 'candidate', $candidate_id, 'candidate_anonymized', array() );
			}
		}

		// Once per run: clear stored copies of applicant details past their
		// hold. See AdditionalRecords::clear_old_copies().
		( new AdditionalRecords() )->clear_old_copies();

		if ( $held_for_storage > 0 ) {
			$this->audit->log( 'system', 0, 'retention_held_storage_invalid', array( 'count' => $held_for_storage ) );
		}

		return count( (array) $rows ) - $held_for_storage;
	}

	/**
	 * One-time upgrade repair: applications created before every creation path
	 * assigned a retention deadline (e.g. sourced applications that predate the
	 * fix to that path) can sit with `retention_until IS NULL` and no
	 * `anonymized_at`. Per purge()'s live-application accounting that combination
	 * correctly means "still live" — no policy assigned yet — so the purge never
	 * reaches these rows on its own; they need a deadline assigned once.
	 *
	 * The deadline is deliberately counted from NOW, not from the application's
	 * `created_at`. These are pre-existing, already-active applications an admin
	 * may have been working for months; backdating the window from creation could
	 * land the computed deadline in the past for an old row, which would
	 * immediately expire (and anonymise) a batch of existing, still-relevant
	 * candidates the moment this upgrade runs — exactly the harm this fix exists
	 * to prevent, just triggered by the repair itself instead of the original
	 * bug. Counting from now puts a repaired row on the same clock a freshly
	 * created application gets today.
	 *
	 * Idempotent: the WHERE clause only matches rows still missing a deadline, so
	 * a second run updates nothing. Hooked on `vakanssi/upgraded` — see
	 * {@see \Vakanssi\Modules\Privacy\PrivacyModule::boot()}.
	 *
	 * Repairs each consent state onto ITS OWN window: a legacy row that
	 * actually recorded consent (`consent_given = 1`) must land on the longer
	 * consent window, exactly like a freshly captured consented application
	 * does via {@see \Vakanssi\Modules\Intake\CaptureService::retention_deadline()}
	 * — repairing every null-deadline row onto the shorter no-consent window
	 * regardless of its actual consent would schedule a consented candidate's
	 * data for deletion far earlier than the policy they agreed to promises.
	 *
	 * @return int Number of applications repaired.
	 */
	public function repair_missing_deadlines() {
		global $wpdb;

		$apps = vakanssi_table( 'applications' );
		$now  = current_time( 'mysql', true );

		$updated = 0;
		foreach ( array( true, false ) as $consent ) {
			$deadline = $this->consent_aware_deadline( $consent );

			$updated += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
				$wpdb->prepare(
					'UPDATE %i SET retention_until = %s, updated_at = %s WHERE retention_until IS NULL AND anonymized_at IS NULL AND consent_given = %d',
					array( $apps, $deadline, $now, $consent ? 1 : 0 )
				)
			);
		}

		if ( $updated > 0 ) {
			$this->audit->log( 'system', 0, 'retention_deadlines_repaired', array( 'count' => $updated ) );
		}

		return $updated;
	}

	/**
	 * Compute a retention deadline (GMT mysql datetime, counted from now) for
	 * the given consent state, using the same admin-configured windows and
	 * filter arguments as every other creation path (see
	 * {@see \Vakanssi\Modules\Intake\CaptureService::retention_deadline()},
	 * {@see \Vakanssi\Modules\Import\Sources\AbstractSource::import_retention_until()}).
	 * This is {@see repair_missing_deadlines()}'s own local copy of that
	 * formula — one copy per class is this codebase's established pattern —
	 * kept as a single parameterised
	 * method here rather than inlined twice so the two consent branches in
	 * repair_missing_deadlines() can't drift from each other.
	 *
	 * @param bool $consent Whether the row's `consent_given` flag is set.
	 * @return string
	 */
	private function consent_aware_deadline( $consent ) {
		$default = $consent
			? (int) vakanssi_setting( 'retention_months_consent', 24 )
			: (int) vakanssi_setting( 'retention_months_no_consent', 6 );

		$months = (int) apply_filters( 'vakanssi/retention/months', $default, $consent );
		$months = max( 1, $months );

		return gmdate( 'Y-m-d H:i:s', strtotime( "+{$months} months" ) );
	}

	/**
	 * Delete the PII-bearing records linked to an application: notes, sent-email
	 * log rows, interviews, and any other application table in the shared
	 * {@see PersonalDataCategories} declaration. The full-erasure cascade reads
	 * the same list, so anonymisation can never fall behind what erasure removes.
	 *
	 * Called only from {@see purge()}, inside its per-application transaction —
	 * a false return rolls that whole cascade back rather than leaving some of
	 * these tables purged and others untouched.
	 *
	 * @param int $application_id Application id.
	 * @return bool True when every linked table's delete succeeded.
	 */
	private function purge_linked( $application_id ) {
		global $wpdb;

		$ok = true;

		foreach ( PersonalDataCategories::application_tables() as $table ) {
			// Skip any table not physically present so anonymisation never fails
			// on a missing one; every table that exists is purged.
			if ( ! Schema::table_exists( $table ) ) {
				continue;
			}
			$result = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- deletes the application's rows from each custom table in PersonalDataCategories::application_tables(); no WordPress API writes plugin tables, and a write has nothing to cache.
				vakanssi_table( $table ),
				array( 'application_id' => (int) $application_id ),
				array( '%d' )
			);

			if ( false === $result ) {
				$ok = false;
			}
		}

		return $ok;
	}
}
