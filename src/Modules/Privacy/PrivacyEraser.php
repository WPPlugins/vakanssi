<?php
/**
 * WordPress personal-data eraser for candidates.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Privacy;

use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Modules\Pipeline\ApplicationService;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugs candidate data into the WordPress Tools → Erase Personal Data flow.
 *
 * A right-to-erasure request permanently deletes the candidate's applications —
 * cascading CV bytes, file rows, meta, notes, evaluations, and email logs via
 * {@see ApplicationService::delete()} — and the candidate record itself. Any
 * application that cannot be fully removed is reported as retained rather than
 * silently counted as erased. An anonymised audit entry is kept for accountability.
 */
class PrivacyEraser {

	/**
	 * Applications processed per eraser call.
	 *
	 * Each delete cascades CV bytes, file rows, meta, notes, evaluations, and
	 * email logs, so the per-call batch is kept small enough to never time out;
	 * WP core keeps calling the eraser until it reports done.
	 */
	const BATCH_SIZE = 25;

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
	}

	/**
	 * Register the eraser.
	 *
	 * @param array<string, mixed> $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public function add_eraser( $erasers ) {
		$erasers['vakanssi-candidate'] = array(
			'eraser_friendly_name' => __( 'Hiring: candidate data', 'vakanssi' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Erase a candidate's data by email, one bounded batch per call.
	 *
	 * Deleting an application removes it from the id list, so each call takes
	 * the first batch of whatever REMAINS (ordered by application id) rather
	 * than offsetting by $page — offsetting over a shrinking list would skip
	 * rows. The candidate row itself is only removed on the final page, after
	 * every application is gone.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (part of the eraser callback signature; progress is derived from the shrinking id list, see above).
	 * @return array{items_removed: int, items_retained: int, messages: array<int, string>, done: bool}
	 */
	public function erase( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $page is part of the eraser callback signature.
		global $wpdb;
		$candidates = new CandidateRepository();
		// Everyone this address is about (see find_all_for_privacy()), handled
		// one at a time: the first until it is gone, then the next.
		$matches   = $candidates->find_all_for_privacy( $email );
		$candidate = $matches ? $matches[0] : null;

		$removed  = 0;
		$retained = 0;
		$messages = array();
		$done     = true;

		if ( $candidate ) {
			// Clear the person-level enrichment (linkedin_url/country/website/
			// headline/note, stored in `candidates.meta`) up front, on every page —
			// not only on the final page that deletes the candidate row. Erasure
			// is only guaranteed to finish across repeated WP-core calls; if it is
			// interrupted after an early page, this PII-adjacent data must already
			// be gone rather than surviving on an otherwise-scrubbed candidate.
			// Idempotent, so re-running it on later pages is harmless.
			$candidates->set_meta( (int) $candidate['id'], array_fill_keys( CandidateRepository::META_KEYS, '' ) );

			// Every address this person is on file under: the current one and
			// the earlier ones (merged duplicates', or ones staff replaced), except one another candidate
			// now holds (erasable_emails()). Data held under an earlier address
			// (a stored copy of their details) is theirs too. The earlier
			// addresses stay on the row until it is deleted, so a later page,
			// or a request made with a merged duplicate's address, still finds
			// them (one staff replaced never does: REPLACED_EMAILS_KEY).
			$addresses    = $candidates->erasable_emails( $candidate );
			$tags_cleared = true;

			// The candidate's rows in plugin tables that no application
			// cascade reaches, and stored copies of their details. Idempotent,
			// so it runs on every page for the same reason as the meta clear.
			$additional_cleared = ( new AdditionalRecords() )->clear_candidate( (int) $candidate['id'], (string) $candidate['email'] ) && $tags_cleared;
			foreach ( array_diff( $addresses, array( (string) $candidate['email'] ) ) as $address ) {
				$additional_cleared = ( new AdditionalRecords() )->clear_candidate( (int) $candidate['id'], $address ) && $additional_cleared;
			}

			/**
			 * Filters how many applications the privacy eraser processes per call.
			 *
			 * @param int $batch Batch size. Default 25.
			 */
			$batch = max( 1, (int) apply_filters( 'vakanssi/privacy/eraser_batch', self::BATCH_SIZE ) );

			$lifecycle = new ApplicationService();
			$listing   = new ApplicationRepository();
			$tried     = array();

			// Each application is erased in a short transaction that locks the
			// candidate row and lists the applications under that lock, the
			// order the staff delete and the merge take: a merge cannot move
			// one onto another person between the list and the delete. The
			// last list is read after the last delete, so it is what remains.
			// The application delete's audit row and hook wait for its commit
			// (Transaction::after_commit()).
			$batch_removed = 0;
			while ( true ) {
				$tx = new Transaction( 'erase_application' );
				if ( ! $candidates->lock_existing( (int) $candidate['id'] ) ) {
					// Gone (merged or deleted meanwhile): nothing of theirs is
					// left. A failed lock read: left unknown, reported retained.
					$ids       = '' === $wpdb->last_error ? array() : null;
					$retained += null === $ids ? 1 : 0;
					$tx->rollback();
					break;
				}
				$ids  = $listing->ids_for_candidate( (int) $candidate['id'] );
				$todo = array_values( array_diff( $ids, $tried ) );
				if ( array() === $todo || count( $tried ) >= $batch ) {
					$tx->rollback();
					break;
				}
				$application_id = (int) $todo[0];
				$tried[]        = $application_id;
				$erased         = $lifecycle->delete( $application_id );
				if ( ! $erased ) {
					$tx->rollback();
				}
				if ( $erased && $tx->commit() ) {
					++$removed;
					++$batch_removed;

					// A CV whose bytes were not found in any storage folder was
					// never seen deleted: it may sit somewhere Vakanssi does not
					// look. Its record is gone with the application (erasure has
					// to finish), but it is reported as retained, never as
					// erased, with the stored file name (a random token, no
					// personal data) so the owner knows what to look for.
					foreach ( $lifecycle->unfound_files() as $file_id => $unfound ) {
						++$retained;
						$messages[] = sprintf(
							/* translators: 1: file id, 2: application id, 3: stored file name (random letters and digits). */
							esc_html__( 'CV file #%1$d of application #%2$d could not be found in any storage folder Vakanssi checks, so it could not be confirmed erased. Its record was removed. Look for a file named %3$s on the server and delete it.', 'vakanssi' ),
							(int) $file_id,
							(int) $application_id,
							esc_html( $unfound['path'] )
						);
					}
				} elseif ( $lifecycle->storage_location_blocked() ) {
					// Nothing was looked for, so nothing was dropped: the
					// application and its CV stay, and so does the candidate
					// (below), so the request can be re-run once fixed.
					++$retained;
					$messages[] = sprintf(
						/* translators: %d: application id. */
						esc_html__( 'Application #%d was kept with its CV because the storage location for candidate files is not valid, so the CV could not be erased. Fix the storage location (see Tools, Site Health), then run this request again.', 'vakanssi' ),
						(int) $application_id
					);
				} else {
					++$retained;
					$messages[] = sprintf(
						/* translators: %d: application id. */
						esc_html__( 'Application #%d could not be fully erased and was retained for manual review.', 'vakanssi' ),
						(int) $application_id
					);
				}
			}

			// Failed deletes stay in the id list and are re-attempted at the head
			// of the next batch. Only promise another page while that makes
			// progress: if this whole batch failed, stop (done) and report the
			// rows as retained instead of looping forever.
			if ( ( null === $ids || array() !== array_diff( $ids, $tried ) ) && $batch_removed > 0 ) {
				$done = false;
			} else {
				// This is as far as this run can take the candidate: either the
				// chunk covered every remaining application id, or the whole
				// batch failed and looping forever isn't acceptable. Use the list
				// read under the lock after the last delete rather than this
				// call's own counters (an earlier page could have left retained
				// rows further down it), and only remove the candidate row once
				// truly NOTHING is left. Deleting it while any application
				// survives would orphan that application from its email
				// identity, so a later privacy request could never find the
				// candidate again to retry.
				$remaining = $ids;

				$deleted = array() === $remaining && $additional_cleared ? $candidates->delete_if_no_applications( (int) $candidate['id'] ) : null;
				if ( 0 === $deleted ) {
					// The person applied again after the list above was read: the
					// row stays, and the next page erases that application first.
					$done = false;
				} elseif ( null !== $deleted ) {
					if ( false !== $deleted ) {
						++$removed;
						// Another candidate this address is about (a merged
						// duplicate's address that applied again) is next.
						if ( array() !== $candidates->find_all_for_privacy( $email ) ) {
							$done = false;
						}
					} else {
						++$retained;
					}

					$messages[] = esc_html__( 'An anonymised audit-log entry (no name, email, or CV; IP anonymised) is retained for accountability.', 'vakanssi' );
				} elseif ( array() === $remaining ) {
					// Deleting the candidate now would orphan the rows that
					// could not be removed: a re-run finds the candidate by
					// email, so the row stays until they are gone.
					++$retained;
					$messages[] = esc_html__( 'Some additional records for this candidate could not be removed, so the candidate record was kept and this request can be re-run once the cause is fixed.', 'vakanssi' );
				} elseif ( $batch_removed > 0 ) {
					$messages[] = esc_html__( 'Some application data could not be fully erased and was retained; the candidate record was kept so this request can be re-run once the cause is fixed.', 'vakanssi' );
				} else {
					$messages[] = esc_html__( 'This request could not remove any data and needs manual review before it can be completed.', 'vakanssi' );
				}
			}
		}

		// A first candidate that could not be finished ends the run, so the
		// others this address is about are still waiting: say so, or the
		// report reads as if nothing else were left.
		if ( $candidate && $done && count( $matches ) > 1 && null !== $candidates->find( (int) $candidate['id'] ) ) {
			$waiting    = count( $matches ) - 1;
			$messages[] = esc_html(
				sprintf(
					/* translators: %d: number of other candidate records. */
					_n(
						'%d more candidate record is linked to this email address and has not been erased yet. Run this request again once the problem above is fixed.',
						'%d more candidate records are linked to this email address and have not been erased yet. Run this request again once the problem above is fixed.',
						$waiting,
						'vakanssi'
					),
					$waiting
				)
			);
		}

		$summary = array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => $done,
		);

		if ( $candidate && $done ) {
			/**
			 * Fires once after a right-to-erasure request for a candidate
			 * (identified by email) completes — the final call whose result
			 * reports `done === true`, never on an intermediate batch. Not
			 * fired when the email matched no candidate (nothing to erase).
			 *
			 * @since 0.32.0
			 *
			 * @param string $email   Email address the erasure was requested for.
			 * @param array{items_removed:int, items_retained:int, messages:string[], done:bool} $summary
			 *                        Counts of items removed/retained as the eraser tracked them.
			 */
			do_action( 'vakanssi/privacy/erased', $email, $summary );
		}

		return $summary;
	}
}
