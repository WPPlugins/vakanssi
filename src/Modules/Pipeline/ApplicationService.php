<?php
/**
 * Application lifecycle service.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Database\Schema;
use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Modules\Privacy\PersonalDataCategories;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns destructive application lifecycle operations.
 *
 * {@see delete()} deletes the stored CV bytes FIRST, strictly before any DB row
 * is touched (filesystem deletes are not transactional; mirrors {@see
 * \Vakanssi\Modules\Privacy\RetentionService::purge()} — see its docblock).
 * Once the bytes are handled it cascades inside a transaction: it removes the
 * file rows, the custom-field meta, and every other application-linked table
 * that can hold personal data (notes, evaluations, email logs, interviews),
 * then the application record itself — so GDPR erasure leaves nothing
 * orphaned. The audit trail (the `activity` table) is intentionally retained
 * for accountability; it stores entity ids and an anonymised IP, not
 * candidate PII.
 */
class ApplicationService {

	/**
	 * @var ApplicationRepository
	 */
	private $applications;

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
	 * @var StageService|null
	 */
	private $stage_service = null;

	/**
	 * Files the last {@see delete()} call could not find anywhere: file id =>
	 * the {@see ProtectedStorage::delete_stored_status()} outcome (`missing` or
	 * `unresolvable`) and the stored file name. Read through
	 * {@see unfound_files()}.
	 *
	 * @var array<int, array{status: string, path: string}>
	 */
	private $unfound = array();

	/**
	 * Whether the last {@see delete()} call was refused because the storage
	 * location is not valid. Read through {@see storage_location_blocked()}.
	 *
	 * @var bool
	 */
	private $storage_blocked = false;

	/**
	 * Whether the last {@see delete()} call was refused because a stored file
	 * could not be removed (or probed as not removable). Any other refusal (a
	 * lock wait that timed out, a failed query) leaves it false, so a caller
	 * blames file permissions only when files were the cause.
	 *
	 * @var bool
	 */
	private $file_blocked = false;

	/**
	 * Constructor.
	 *
	 * @param ApplicationRepository|null     $applications Application repo.
	 * @param FileRepository|null            $files        File repo.
	 * @param ApplicationMetaRepository|null $meta         Meta repo.
	 * @param ProtectedStorage|null          $storage      Storage.
	 * @param AuditLogger|null               $audit        Audit logger.
	 */
	public function __construct(
		?ApplicationRepository $applications = null,
		?FileRepository $files = null,
		?ApplicationMetaRepository $meta = null,
		?ProtectedStorage $storage = null,
		?AuditLogger $audit = null
	) {
		$this->applications = $applications ? $applications : new ApplicationRepository();
		$this->files        = $files ? $files : new FileRepository();
		$this->meta         = $meta ? $meta : new ApplicationMetaRepository();
		$this->storage      = $storage ? $storage : new ProtectedStorage();
		$this->audit        = $audit ? $audit : new AuditLogger();
	}

	/**
	 * Permanently delete an application and everything attached to it.
	 *
	 * Physical CV bytes are deleted strictly BEFORE any DB row is touched —
	 * filesystem deletes are not transactional, so committing rows first (the
	 * previous shape) meant a byte-delete failure still reported the erasure
	 * as successful, with the surviving bytes' location recorded nowhere once
	 * the DB pointer was gone: an unfindable survivor. Attempting the byte
	 * delete first lets a genuine failure ABORT with every row still intact,
	 * so a retry (this method called again, or the eraser's own retry loop)
	 * can succeed once the underlying problem is fixed.
	 *
	 * When there is more than one file, a PRE-FLIGHT pass probes every file's
	 * {@see ProtectedStorage::deletability_status()} first, without deleting
	 * anything. Without this, a permissions failure on file N would only be
	 * discovered after files 1..N-1 were already unlinked: every row would
	 * still survive (so the caller believes nothing happened) while an
	 * earlier file's bytes were irreversibly gone — a silent partial loss.
	 * While the storage location is not valid
	 * ({@see ProtectedStorage::has_valid_location()}) no folder is searched,
	 * so every file probes `undeletable` and the delete is refused the same
	 * way, logged `file_delete_failed` with the reason, and
	 * {@see storage_location_blocked()} says so. Dropping the rows then would
	 * lose the only record of a CV that may sit in a reachable folder.
	 * Only once every file passes the probe does the real delete loop below
	 * run, so the common failure case (a locked storage dir) is properly
	 * all-or-nothing. A genuine race — the probe passes but unlink() still
	 * fails moments later — is handled by the existing safety net below.
	 *
	 * Each file's {@see ProtectedStorage::delete_stored_status()} outcome is
	 * then handled differently. Storage looks in the current folder and in
	 * the previous ones (the default `uploads/vakanssi` and the custom folder
	 * used before the current one) and deletes every copy it finds:
	 *  - `deleted`: bytes confirmed gone — proceed.
	 *  - `missing`: no folder held the file; the current one exists. It may have
	 *    been deleted already or moved somewhere storage does not know, so it
	 *    is NOT proof of erasure: the row cascade proceeds (erasure must be
	 *    able to finish), audit-logged `file_delete_missing` with the path and
	 *    the current storage root, and listed in {@see unfound_files()} so the
	 *    eraser reports the CV as retained.
	 *  - `unresolvable`: not found, and the current folder does not exist
	 *    (e.g. `VAKANSSI_STORAGE_DIR` changed) or the storage location is not
	 *    valid. Same handling, logged `file_delete_unresolvable`.
	 *  - `failed`: the file exists and unlink was attempted but the bytes
	 *    survive (e.g. a permissions error) — ABORT. Nothing is deleted, and
	 *    the failure is audit-logged `file_delete_failed` with the path.
	 *
	 * A late failure further down the row cascade (meta, linked tables, the
	 * application row itself) still rolls the whole transaction back — the
	 * bytes are, by that point, already handled, so a rolled-back row can
	 * point at already-gone bytes until it is retried (the same accepted
	 * trade {@see \Vakanssi\Modules\Privacy\RetentionService::purge()} makes;
	 * delete_stored_status() is idempotent, so retrying reports `missing`
	 * rather than erroring; that retry is logged `file_delete_missing` and the
	 * eraser reports the CV as retained, because "not found" is never taken
	 * as proof of erasure).
	 *
	 * @param int $application_id Application id.
	 * @return bool
	 */
	public function delete( $application_id ) {
		global $wpdb;

		$this->unfound         = array();
		$this->storage_blocked = false;
		$this->file_blocked    = false;

		$application_id = (int) $application_id;
		$application    = $this->applications->find( $application_id );
		if ( ! $application ) {
			return false;
		}

		$tx = new \Vakanssi\Support\Transaction( 'app_delete' );

		/*
		 * Claim the row before reading or touching anything it owns. Two
		 * purposes, both established by live two-user races:
		 *
		 *  1. Two admins deleting the same application both passed the find()
		 *     above before either committed, so both cascaded, both answered
		 *     `200 deleted:true`, and the audit trail recorded the deletion
		 *     TWICE, by two different people, with `vakanssi/application/deleted`
		 *     (menu counts, stage-event purge, job reaper) firing twice for one
		 *     deletion. Whoever takes this lock owns the deletion; the loser
		 *     re-reads nothing and reports it did not delete.
		 *  2. It is the mutex a child writer takes (see
		 *     ApplicationRepository::find_for_update()), so a note, evaluation
		 *     or file cannot be inserted in the middle of the cascade and
		 *     survive it as unreachable PII. The file list is read after the
		 *     claim for the same reason: read before it, a CV attached in
		 *     between was missing from the list and outlived the delete.
		 */
		if ( ! $this->applications->find_for_update( $application_id ) ) {
			$tx->rollback();
			return false;
		}

		$files = $this->files->for_application_locked( $application_id );
		if ( false === $files ) {
			$tx->rollback();
			return false;
		}

		// Pre-flight: probe EVERY file's deletability WITHOUT deleting any
		// bytes yet. Without this, a permissions problem on file N would only
		// surface after files 1..N-1 were already unlinked — the DB rows would
		// all survive (so the caller believes nothing happened) while an
		// earlier file's bytes were irreversibly gone. Probing everything
		// first makes the common failure (a locked storage dir) properly
		// all-or-nothing: either every file is attempted, or none is.
		foreach ( $files as $file ) {
			if ( 'undeletable' === $this->storage->deletability_status( (string) $file['path'] ) ) {
				$this->file_blocked = true;

				$context = array(
					'application_id' => $application_id,
					'path'           => (string) $file['path'],
				);
				if ( ! $this->storage->has_valid_location() ) {
					$this->storage_blocked = true;
					$context['reason']     = 'storage_location_invalid';
				}
				$tx->rollback();
				$this->audit->log( 'file', (int) $file['id'], 'file_delete_failed', $context );
				return false;
			}
		}

		foreach ( $files as $file ) {
			$status = $this->storage->delete_stored_status( (string) $file['path'] );

			if ( 'failed' === $status ) {
				$this->file_blocked = true;
				$tx->rollback();
				$this->audit->log(
					'file',
					(int) $file['id'],
					'file_delete_failed',
					array(
						'application_id' => $application_id,
						'path'           => (string) $file['path'],
					)
				);
				return false;
			}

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
				$this->unfound[ (int) $file['id'] ] = array(
					'status' => $status,
					'path'   => basename( (string) $file['path'] ),
				);
			}
		}

		// The bytes are already handled; now delete the file ROWS. On rollback
		// below nothing physical is re-touched — the rows simply come back
		// (see the method docblock for the already-gone-bytes trade this implies).
		$ok = true;
		foreach ( $files as $file ) {
			if ( false === $this->files->delete( (int) $file['id'] ) ) {
				$ok = false;
			}
		}

		// Remove custom-field meta. The result IS checked, like every other step:
		// application_meta holds custom answers and cover-letter free text, so
		// a silently-discarded failure here committed the transaction with that
		// PII orphaned while GDPR erasure reported success.
		if ( false === $this->meta->delete_for( $application_id ) ) {
			$ok = false;
		}

		// Cascade every other application-linked table that can hold personal data
		// so erasure orphans nothing. The list is the shared declaration in
		// PersonalDataCategories, which the retention purge reads too — a table
		// added there is erased and anonymised at once,
		// instead of drifting between hand-maintained copies. Each delete is
		// value-prepared by $wpdb->delete.
		foreach ( PersonalDataCategories::application_tables() as $logical ) {
			// Some application child tables (e.g. `evaluations`) are extra tables that
			// not every copy of the plugin creates; skip any table
			// that is not physically present so an ordinary delete (and GDPR
			// erasure) never fails on a missing table. A site that once had them
			// still has them and still cascades.
			if ( ! Schema::table_exists( $logical ) ) {
				continue;
			}
			$result = $wpdb->delete( vakanssi_table( $logical ), array( 'application_id' => $application_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- deletes this application's rows from each custom table in PersonalDataCategories::application_tables(); no WordPress API writes plugin tables, and a write has nothing to cache.
			if ( false === $result ) {
				$ok = false;
			}
		}

		// Remove the application row itself.
		if ( false === $this->applications->delete( $application_id ) ) {
			$ok = false;
		}

		// Second sweep, AFTER the parent row is gone. The cascade above walks
		// the child tables one at a time, so a concurrent writer could land a
		// row in a table the sweep had already passed — measured live: a note
		// posted while an admin deleted the application survived in 15 of 15
		// runs. Re-running the cascade once the parent no longer exists closes
		// that window: any writer still in flight either took the row lock
		// claimed above (and so cannot be mid-write here) or has already
		// written, in which case this pass removes it. Cheap — the tables are
		// indexed on application_id and are empty by now in the ordinary case.
		foreach ( PersonalDataCategories::application_tables() as $logical ) {
			// Some application child tables (e.g. `evaluations`) are extra tables that
			// not every copy of the plugin creates; skip any table
			// that is not physically present so an ordinary delete (and GDPR
			// erasure) never fails on a missing table. A site that once had them
			// still has them and still cascades.
			if ( ! Schema::table_exists( $logical ) ) {
				continue;
			}
			$result = $wpdb->delete( vakanssi_table( $logical ), array( 'application_id' => $application_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- second sweep of the same custom tables after the parent row is gone (see the comment above); no WordPress API writes plugin tables, and a write has nothing to cache.
			if ( false === $result ) {
				$ok = false;
			}
		}
		if ( false === $this->meta->delete_for( $application_id ) ) {
			$ok = false;
		}

		if ( ! $ok ) {
			// Roll the rows back — the bytes were already handled above (see the
			// method docblock: a rolled-back row can briefly point at already-gone
			// bytes, resolved by the row cascade simply being retried).
			$tx->rollback();
			return false;
		}

		$tx->commit();

		// After the OUTERMOST commit: run inside a candidate delete or an
		// erasure, a listener that throws (or reads the row back) must not see
		// work that can still roll back after the CV bytes are gone. On its
		// own, this runs at once, as before.
		$audit = $this->audit;
		\Vakanssi\Support\Transaction::after_commit(
			static function () use ( $audit, $application_id, $application ) {
				$audit->log( 'application', (int) $application_id, 'application_deleted', array( 'job_id' => (int) $application['job_id'] ) );

				/**
				 * Fires after an application is permanently deleted.
				 *
				 * @param int                  $application_id Application id.
				 * @param array<string, mixed> $application    The deleted row.
				 */
				do_action( 'vakanssi/application/deleted', (int) $application_id, $application );
			}
		);

		return true;
	}

	/**
	 * The CV files the last {@see delete()} call could not find in any storage
	 * folder: file id => the outcome (`missing` or `unresolvable`) and the
	 * stored file name (a random token, no personal data). Their rows were
	 * removed with the application, but their bytes were never seen deleted,
	 * so a caller reporting an erasure must not count them as erased.
	 *
	 * @return array<int, array{status: string, path: string}>
	 */
	public function unfound_files() {
		return $this->unfound;
	}

	/**
	 * Whether the last {@see delete()} call was refused because the storage
	 * location is not valid ({@see ProtectedStorage::has_valid_location()}),
	 * so a caller can tell the site owner what to fix before retrying.
	 *
	 * @return bool
	 */
	public function storage_location_blocked() {
		return $this->storage_blocked;
	}

	/**
	 * Whether the last {@see delete()} call was refused because a stored file
	 * could not be removed, as opposed to a lock wait or a database error.
	 *
	 * @return bool
	 */
	public function file_removal_blocked() {
		return $this->file_blocked;
	}

	/**
	 * Set an application's reviewer rating (0–4). 0 clears it.
	 *
	 * The rating column has always been shown (drawer, board card), sorted, and
	 * exported to CSV, but had no writer — this is that writer.
	 *
	 * @param int $application_id Application id.
	 * @param int $rating         Desired rating; clamped to 0–4.
	 * @return int|\WP_Error The stored rating, or an error.
	 */
	public function set_rating( $application_id, $rating, $expected_rating = null ) {
		$application_id = (int) $application_id;
		$application    = $this->applications->find( $application_id );
		if ( ! $application ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$rating = max( 0, min( 4, (int) $rating ) );

		// Optimistic-concurrency precondition. Absent means legacy
		// last-write-wins, so existing callers are unaffected.
		if ( null !== $expected_rating ) {
			// The stored value the caller read, not clamped to the scale: a
			// row stored outside it (a direct database edit or third-party
			// code) is claimed by what it holds, or no precondition could ever match
			// it and every save would be a conflict. The column's own range
			// (tinyint unsigned) is the only bound.
			$expected = max( 0, min( 255, (int) $expected_rating ) );

			$conflict = new \WP_Error(
				'vakanssi_conflict',
				__( 'Someone else rated this application. It is shown with the current rating.', 'vakanssi' ),
				array(
					'status'        => 409,
					// Used when the newer rating is this same user's, from
					// another tab, window or device (AbstractController::conflict_response()).
					'self_message'  => __( 'You already rated this application somewhere else (another tab, window or device). It is shown with the current rating.', 'vakanssi' ),
					// Used when the newer rating is a teammate's the requester
					// may see (AbstractController::conflict_response()).
					/* translators: %s: name of the teammate who rated the application. */
					'named_message' => __( '%s rated this application. It is shown with the current rating.', 'vakanssi' ),
				)
			);

			// Re-setting the identical score is a no-op, not a conflict — and it
			// has to be handled here because MySQL reports 0 affected rows when
			// the new value equals the old, which is indistinguishable from a
			// lost claim. Only while the row still holds that score, though:
			// a stale expected value that happens to equal the new one used to
			// answer 200 although the live rating was something else.
			if ( $rating === $expected ) {
				return (int) $application['rating'] === $expected ? $rating : $conflict;
			}

			if ( 1 !== $this->applications->claim_rating( $application_id, $rating, $expected ) ) {
				return $conflict;
			}

			$this->audit->log( 'application', $application_id, 'rating_set', array( 'rating' => $rating ) );

			/**
			 * This action is documented in {@see ApplicationDetailsService::update()}.
			 * $changed is the field-name list `array( 'rating' )`, not a name => value map.
			 *
			 * @since 0.32.0
			 */
			do_action( 'vakanssi/application/updated', $application_id, array( 'rating' ) );

			return $rating;
		}

		if ( false === $this->applications->update( $application_id, array( 'rating' => $rating ) ) ) {
			return new \WP_Error( 'vakanssi_update_failed', __( 'Could not save the rating.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		$this->audit->log( 'application', $application_id, 'rating_set', array( 'rating' => $rating ) );

		/**
		 * This action is documented in {@see ApplicationDetailsService::update()}.
		 * $changed is the field-name list `array( 'rating' )`, not a name => value map.
		 *
		 * @since 0.32.0
		 */
		do_action( 'vakanssi/application/updated', $application_id, array( 'rating' ) );

		return $rating;
	}

	/**
	 * Withdraw an application or reopen a withdrawn one.
	 *
	 * "withdrawn" is a manual status (the candidate declined / dropped out),
	 * distinct from a stage-driven rejection — the drawer already had a label
	 * for it but nothing set it. Reopening re-derives the status from the
	 * application's current stage, so it lands back in a coherent state.
	 *
	 * Concurrency-safe, the same way {@see \Vakanssi\Modules\Pipeline\PipelineService::move()}
	 * is: the write is a conditional UPDATE keyed on the row still being in the
	 * stage AND status this attempt read it in ({@see
	 * \Vakanssi\Database\Repositories\ApplicationRepository::claim_status()}),
	 * because `reopen` DERIVES its value from that stage. Writing it
	 * unconditionally let a reopen that raced a stage move apply a status
	 * computed from a stage the row had already left — a candidate sitting in
	 * Rejected while the list, the funnel and the CSV export all still called
	 * them `active`. Losing the claim re-reads and re-derives (so a reopen that
	 * lost to a move to Hired correctly reports `hired`), and only an exhausted
	 * retry loop is reported as a conflict.
	 *
	 * @param int    $application_id Application id.
	 * @param string $action         'withdraw' or 'reopen'.
	 * @return string|\WP_Error The new status, or an error.
	 */
	public function set_status( $application_id, $action ) {
		$application_id = (int) $application_id;

		if ( 'withdraw' !== $action && 'reopen' !== $action ) {
			return new \WP_Error( 'vakanssi_bad_action', __( 'Unknown status action.', 'vakanssi' ), array( 'status' => 400 ) );
		}

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$application = $this->applications->find( $application_id );
			if ( ! $application ) {
				return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
			}

			$from_stage  = (int) $application['stage_id'];
			$from_status = (string) $application['status'];

			if ( 'withdraw' === $action ) {
				$status = 'withdrawn';
			} else {
				// Derived fresh from the stage THIS attempt read, never hoisted
				// out of the loop — that hoisting is precisely what made
				// PipelineService::move()'s retry unsound once before.
				$stage  = $this->stages()->find( $from_stage );
				$status = $this->stages()->status_for_type( $stage ? (string) $stage['type'] : 'open' );
			}

			// Already there. Handled before the claim because MySQL reports 0
			// affected rows when the new value equals the old, which is
			// indistinguishable from a lost claim (the same disambiguation
			// set_rating() makes).
			if ( $status === $from_status ) {
				return $status;
			}

			if ( 1 === $this->applications->claim_status( $application_id, $status, $from_stage, $from_status ) ) {
				$this->audit->log( 'application', $application_id, 'status_set', array( 'status' => $status ) );

				// 'withdraw'/'reopen' set the STATUS column directly — this is
				// not a stage move (no vakanssi/application/stage_changed
				// fires for it), so it is exactly the "field edit" this
				// action documents.
				/**
				 * This action is documented in {@see ApplicationDetailsService::update()}.
				 * $changed is the field-name list `array( 'status' )`, not a name => value map.
				 *
				 * @since 0.32.0
				 */
				do_action( 'vakanssi/application/updated', $application_id, array( 'status' ) );

				return $status;
			}
		}

		return new \WP_Error(
			'vakanssi_conflict',
			__( 'Someone else changed this application while you were working on it. It is shown in its current state.', 'vakanssi' ),
			array(
				'status'       => 409,
				'self_message' => __( 'You already changed this application somewhere else (another tab, window or device). It is shown in its current state.', 'vakanssi' ),
			)
		);
	}

	/**
	 * Lazily-built stage service (used by set_status; not a constructor dep so
	 * existing callers/tests are unaffected).
	 *
	 * @return StageService
	 */
	private function stages() {
		if ( ! $this->stage_service ) {
			$this->stage_service = new StageService();
		}
		return $this->stage_service;
	}

	/**
	 * Attach a file (CV / document) to an existing application from the backend.
	 *
	 * Runs the uploaded file through the SAME storage validation the front-end
	 * apply form uses ({@see ProtectedStorage::store_upload()}: is_uploaded_file,
	 * size cap, extension allowlist, magic-byte content check, random filename
	 * in protected storage, 0600). The stored row is bound to the application AND
	 * its candidate, so the download endpoint, GDPR export/erase, and retention
	 * purge — all keyed on `application_id` — pick it up with no extra wiring.
	 *
	 * @param int                  $application_id Target application.
	 * @param array<string, mixed> $file           A single `$_FILES` entry.
	 * @return int|\WP_Error New file id, or an error (unknown application / invalid file).
	 */
	public function attach_file( $application_id, array $file ) {
		$application_id = (int) $application_id;
		$application    = $this->applications->find( $application_id );
		if ( ! $application ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$stored = $this->storage->store_upload( $file );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		// The application may have been deleted or anonymised while the upload
		// was stored. Insert only while holding the live row, the lock delete()
		// and the retention purge take before they clear it, so a file is never
		// added to an application they already cleared.
		$tx = new \Vakanssi\Support\Transaction( 'attach_file' );
		if ( ! $this->applications->find_live_for_update( $application_id ) ) {
			$tx->rollback();
			$this->storage->delete_stored( $stored['path'] );
			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$file_id = $this->files->insert(
			array(
				'application_id' => $application_id,
				'candidate_id'   => (int) $application['candidate_id'],
				'path'           => $stored['path'],
				'filename'       => $stored['filename'],
				'mime'           => $stored['mime'],
				'size'           => $stored['size'],
				'hash'           => $stored['hash'],
			)
		);

		if ( ! $file_id ) {
			$tx->rollback();
		}
		if ( ! $file_id || ! $tx->commit() ) {
			// The DB write failed after the bytes landed — delete them so nothing
			// is orphaned, mirroring the intake capture's rollback discipline.
			$this->storage->delete_stored( $stored['path'] );
			return new \WP_Error( 'vakanssi_file', __( 'The file could not be attached. Please try again.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		$this->audit->log( 'file', (int) $file_id, 'cv_uploaded', array( 'application_id' => $application_id ) );

		// The row was committed while the live application was locked, so it
		// is safe to fire now.
		/**
		 * This action is documented in {@see \Vakanssi\Modules\Intake\CaptureService::fire_cv_stored()}.
		 *
		 * @since 0.32.0
		 */
		do_action(
			'vakanssi/cv/stored',
			(string) $stored['path'],
			$application_id,
			array(
				'filename' => (string) $stored['filename'],
				'mime'     => (string) $stored['mime'],
				'size'     => (int) $stored['size'],
			)
		);

		return (int) $file_id;
	}

	/**
	 * Remove a file from an application (deletes the stored bytes, then the row).
	 *
	 * The file MUST belong to the given application: the id pair is verified so a
	 * user authorised on application A cannot delete application B's file by id
	 * (IDOR guard). The bytes are dropped first; the row is only removed once the
	 * bytes are confirmed gone, so a failed physical delete never orphans them.
	 *
	 * @param int $application_id Application the file must belong to.
	 * @param int $file_id        File to remove.
	 * @return true|\WP_Error
	 */
	public function remove_file( $application_id, $file_id ) {
		$application_id = (int) $application_id;
		$file_id        = (int) $file_id;

		$row = $this->files->find( $file_id );
		if ( ! $row || (int) $row['application_id'] !== $application_id ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'File not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		// Fail closed while the storage location is not valid, as delete()
		// does: no folder is searched then, so dropping the row would lose the
		// only record of a CV that may sit in a reachable folder.
		if ( ! $this->storage->has_valid_location() ) {
			$this->audit->log(
				'file',
				$file_id,
				'file_delete_failed',
				array(
					'application_id' => $application_id,
					'path'           => (string) $row['path'],
					'reason'         => 'storage_location_invalid',
				)
			);
			return new \WP_Error( 'vakanssi_storage', __( 'The file could not be removed because the storage location for candidate files is not valid. Fix it (see Tools, Site Health), then try again.', 'vakanssi' ), array( 'status' => 409 ) );
		}

		$status = $this->storage->delete_stored_status( (string) $row['path'] );
		if ( 'failed' === $status ) {
			$this->audit->log( 'file', $file_id, 'file_delete_failed', array( 'application_id' => $application_id ) );
			return new \WP_Error( 'vakanssi_file', __( 'The file could not be removed. Please try again.', 'vakanssi' ), array( 'status' => 500 ) );
		}
		// Not found is not proof of erasure: record what the row named before
		// it goes, the same rows delete() writes.
		if ( 'missing' === $status || 'unresolvable' === $status ) {
			$this->audit->log(
				'file',
				$file_id,
				'unresolvable' === $status ? 'file_delete_unresolvable' : 'file_delete_missing',
				array(
					'application_id' => $application_id,
					'path'           => (string) $row['path'],
					'storage_root'   => $this->storage->base_dir(),
				)
			);
		}

		$this->files->delete( $file_id );
		$this->audit->log( 'file', $file_id, 'cv_deleted', array( 'application_id' => $application_id ) );

		return true;
	}
}
