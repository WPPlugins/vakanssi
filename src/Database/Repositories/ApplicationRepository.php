<?php
/**
 * Application repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Support\Transaction;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists applications to the high-volume `vakanssi_applications` table.
 */
class ApplicationRepository extends Repository {

	/**
	 * Return value of a guarded insert whose STATEMENT failed, as distinct
	 * from one whose guard legitimately matched an existing row (`0`).
	 *
	 * The distinction is load-bearing. `$wpdb->query()` reports a rolled-back
	 * InnoDB deadlock and "0 rows affected" identically, and the two need
	 * opposite responses: a matched guard is idempotent success (find the
	 * winner and adopt it), while a deadlock means NOTHING was written by
	 * anyone and the caller must retry or lose the record. Conflating them
	 * silently discarded real applications — see
	 * {@see \Vakanssi\Modules\Intake\CaptureService::capture()}.
	 */
	const WRITE_FAILED = -1;

	/**
	 * The columns {@see insert_if_no_active_application_for_job_candidate()}
	 * writes besides the timestamps: exactly what
	 * {@see \Vakanssi\Modules\Intake\CaptureService::capture()} passes.
	 */
	const INTAKE_INSERT_COLUMNS = array( 'job_id', 'job_title', 'candidate_id', 'stage_id', 'status', 'source', 'payload', 'consent_given', 'consent_basis', 'consent_at', 'retention_until' );

	/**
	 * {@inheritDoc}
	 *
	 * A write of `stage_id` or `status` also raises `stage_version` by one, in
	 * the same transaction (the other writers of those columns here,
	 * move_stage(), claim_status() and update_status_for_stage(), do it in the
	 * same statement). The board
	 * orders stage changes by that counter, so it must move on every such
	 * write and never go down; it is not in formats(), so no caller can set it.
	 *
	 * @param int                  $id   Primary key.
	 * @param array<string, mixed> $data Column => value pairs.
	 * @return int|false
	 */
	public function update( $id, array $data ) {
		if ( ! array_key_exists( 'stage_id', $data ) && ! array_key_exists( 'status', $data ) ) {
			return parent::update( $id, $data );
		}

		global $wpdb;

		// Both statements in one transaction, so no other reader sees the new
		// stage with the old version (InnoDB keeps the first UPDATE invisible
		// to them, and the row locked, until the commit).
		$tx     = new Transaction( 'application_stage_write' );
		$result = parent::update( $id, $data );
		if ( false !== $result ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
				$wpdb->prepare( 'UPDATE %i SET stage_version = stage_version + 1 WHERE id = %d', array( $this->full_table(), (int) $id ) )
			);
		}
		$tx->commit();

		return $result;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'applications';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'job_id'          => '%d',
			'job_title'       => '%s',
			'candidate_id'    => '%d',
			'stage_id'        => '%d',
			'status'          => '%s',
			'source'          => '%s',
			'rating'          => '%d',
			'assigned_to'     => '%d',
			'payload'         => '%s',
			'consent_given'   => '%d',
			'consent_basis'   => '%s',
			'consent_at'      => '%s',
			'retention_until' => '%s',
			'anonymized_at'   => '%s',
			'created_at'      => '%s',
			'updated_at'      => '%s',
		);
	}

	/**
	 * Count applications for a job.
	 *
	 * The one caller is a staff-facing display: the Applications column on the
	 * Jobs list screen, which prints this number and links it to the inbox
	 * filtered by the same job, so the two must count the same rows.
	 *
	 * @param int $job_id Job id.
	 * @return int
	 */
	public function count_for_job( $job_id ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i a WHERE a.job_id = %d', $table, (int) $job_id )
		);
	}

	/**
	 * How many applications currently sit in a given stage (delete guard).
	 *
	 * @param int $stage_id Stage id.
	 * @return int
	 */
	public function count_for_stage( $stage_id ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE stage_id = %d', array( $table, (int) $stage_id ) )
		);
	}

	/**
	 * How many applications sit in each stage, in one query.
	 *
	 * Deliberately UNSCOPED, unlike {@see \Vakanssi\Modules\Pipeline\PipelineStats::stage_distribution()}
	 * which applies the authorization scope because it reports a recruiter's own
	 * workload. This count answers a structural question instead: would deleting
	 * this stage orphan somebody. It has to agree with the guard it mirrors in
	 * {@see \Vakanssi\Modules\Pipeline\StageService::save_stages()}, which is
	 * unscoped, or the stage editor would show a scoped HR user "0" for a stage
	 * the save then refuses to delete.
	 *
	 * @return array<int, int> Stage id => count. Stages holding nothing are absent.
	 */
	public function counts_by_stage() {
		global $wpdb;

		$table = $this->full_table();

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT stage_id, COUNT(*) AS c FROM %i GROUP BY stage_id', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['stage_id'] ] = (int) $row['c'];
		}

		return $counts;
	}

	/**
	 * Re-derive the status of the applications sitting in a stage whose type
	 * just changed.
	 *
	 * Conditional on the OLD status rather than blanket, because `status` has a
	 * second producer: {@see \Vakanssi\Modules\Pipeline\ApplicationService::set_status()}
	 * writes `withdrawn`, which an admin retyping a stage must not undo (the
	 * same rule the board's move path follows, see WithdrawnStageMoveTest). Only
	 * rows still carrying what the stage used to mean move; a withdrawal, or any
	 * status that had already diverged, is left exactly as it is.
	 *
	 * @param int    $stage_id    Stage whose type changed.
	 * @param string $from_status Status derived from the old type.
	 * @param string $to_status   Status derived from the new type.
	 * @return int Rows updated.
	 */
	public function update_status_for_stage( $stage_id, $from_status, $to_status ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET status = %s, stage_version = stage_version + 1, updated_at = %s WHERE stage_id = %d AND status = %s', array( $table, (string) $to_status, current_time( 'mysql', true ), (int) $stage_id, (string) $from_status ) )
		);
	}

	/**
	 * All application ids for a candidate (for export/erasure).
	 *
	 * @param int $candidate_id Candidate id.
	 * @return int[]
	 */
	public function ids_for_candidate( $candidate_id ) {
		global $wpdb;

		$table = $this->full_table();

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT id FROM %i WHERE candidate_id = %d ORDER BY id ASC', array( $table, (int) $candidate_id ) )
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Full application rows for a candidate.
	 *
	 * @param int $candidate_id Candidate id.
	 * @param int $limit        Optional. Maximum rows (0 = all).
	 * @param int $offset       Optional. Rows to skip. Ignored without a limit.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_candidate( $candidate_id, $limit = 0, $offset = 0 ) {
		global $wpdb;

		$table = $this->full_table();

		// Optional window for callers that must stay bounded per request (the
		// GDPR exporter pages through a candidate's applications). Ordering is
		// by primary key, so paging can neither skip nor repeat a row.
		if ( $limit > 0 ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					'SELECT * FROM %i WHERE candidate_id = %d ORDER BY id ASC LIMIT %d OFFSET %d',
					array( $table, (int) $candidate_id, (int) $limit, max( 0, (int) $offset ) )
				),
				ARRAY_A
			);

			return $rows;
		}

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE candidate_id = %d ORDER BY id ASC', array( $table, (int) $candidate_id ) ),
			ARRAY_A
		);
	}

	/**
	 * The most recent applications whatever their status, with candidate name,
	 * for the dashboard's "latest applications" activity feed.
	 *
	 * Every status, not only `active`: an application that has since been
	 * hired, rejected or withdrawn still arrived, and a feed that dropped it
	 * said "No applications yet." beside a Pipeline card counting the hire.
	 * `status` comes back so the feed can say what became of it.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array{id:int, candidate_name:string, job_id:int, job_title:string, status:string, created_at:string}>
	 */
	public function recent( $limit = 6 ) {
		return array_map(
			static function ( $row ) {
				$name = trim( ( isset( $row['first_name'] ) ? $row['first_name'] : '' ) . ' ' . ( isset( $row['last_name'] ) ? $row['last_name'] : '' ) );

				return array(
					'id'             => (int) $row['id'],
					'candidate_name' => $name,
					'job_id'         => (int) $row['job_id'],
					'job_title'      => (string) $row['job_title'],
					'status'         => (string) $row['status'],
					'created_at'     => (string) $row['created_at'],
				);
			},
			$this->recent_rows( $limit )
		);
	}

	/**
	 * The rows behind {@see recent()}.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function recent_rows( $limit ) {
		global $wpdb;

		$apps       = $this->full_table();
		$candidates = vakanssi_table( 'candidates' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT a.id, a.job_id, a.job_title, a.status, a.created_at, c.first_name, c.last_name FROM %i a LEFT JOIN %i c ON c.id = a.candidate_id ORDER BY a.created_at DESC, a.id DESC LIMIT %d',
				$apps,
				$candidates,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Whether a candidate already has an ACTIVE application for a job
	 * (duplicate-submission guard for the public apply form and the shared
	 * admin "manually add application" screen — both funnel through {@see
	 * \Vakanssi\Modules\Intake\CaptureService::capture()}).
	 *
	 * This filters to `status = 'active'`: a candidate whose earlier
	 * application already reached a terminal status
	 * — the real status set is `active`, `rejected`, `withdrawn`, or `hired`;
	 * `anonymized` is NOT a status value — is free to submit a fresh one.
	 *
	 * `AND anonymized_at IS NULL` additionally excludes a row that {@see
	 * \Vakanssi\Modules\Privacy\RetentionService::purge()} has scrubbed IN
	 * PLACE: retention nulls the payload and stamps `anonymized_at` but
	 * deliberately leaves `status` untouched (see that method's docblock), so
	 * an anonymized application can still read `status = 'active'` while
	 * holding no live data. Without this guard a re-applying candidate would
	 * be silently collapsed onto that empty husk — their fresh CV discarded
	 * as a false "orphan" and the husk's id returned as if it were their real
	 * application. `RetentionService::purge()`'s own "live application"
	 * definition (`anonymized_at IS NULL AND (...)`) is the same predicate
	 * mirrored here.
	 *
	 * @param int  $job_id       Job id.
	 * @param int  $candidate_id Candidate id.
	 * @param bool $for_update   Take a row lock (`SELECT ... FOR UPDATE`)
	 *                           instead of a plain snapshot read. Used only by
	 *                           {@see \Vakanssi\Modules\Intake\CaptureService::capture()}'s
	 *                           lost-guarded-insert retry, which re-reads this
	 *                           inside CaptureService's still-open transaction
	 *                           — under MySQL's default REPEATABLE READ
	 *                           isolation a plain SELECT there would keep
	 *                           reusing the consistent-read snapshot pinned at
	 *                           that transaction's FIRST read (taken before a
	 *                           concurrent winner's row existed) and could
	 *                           never see it. Mirrors {@see
	 *                           CandidateRepository::find_by_identity()}'s
	 *                           identical `$for_update` seam and rationale.
	 *                           Every other caller keeps the default (cheap,
	 *                           non-locking) read.
	 * @return int|null Existing active application id, or null.
	 */
	public function find_active_for_job_candidate( $job_id, $candidate_id, $for_update = false ) {
		global $wpdb;

		$table = $this->full_table();

		if ( $for_update ) {
			$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT id FROM %i WHERE job_id = %d AND candidate_id = %d AND status = 'active' AND anonymized_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE",
					array( $table, (int) $job_id, (int) $candidate_id )
				)
			);
		} else {
			$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT id FROM %i WHERE job_id = %d AND candidate_id = %d AND status = 'active' AND anonymized_at IS NULL ORDER BY id DESC LIMIT 1",
					array( $table, (int) $job_id, (int) $candidate_id )
				)
			);
		}

		return $id ? (int) $id : null;
	}

	/**
	 * Atomically insert a new ACTIVE application row for a (job_id,
	 * candidate_id) pair UNLESS one already exists that is both active AND
	 * not anonymized in place — the same "live application" predicate as
	 * {@see find_active_for_job_candidate()} (see that method's docblock for
	 * why `anonymized_at IS NULL` matters).
	 *
	 * Used ONLY by {@see \Vakanssi\Modules\Intake\CaptureService::capture()}'s
	 * duplicate-active-application guard. This closes the double-click race
	 * that a plain "SELECT check, then unconditional INSERT" leaves open:
	 * under REPEATABLE READ two concurrent capture() calls for the same
	 * (job, candidate) could otherwise both pass a prior SELECT-only check
	 * and both insert an active application. Here the NOT EXISTS check and
	 * the write are one statement — `INSERT ... SELECT ... FROM DUAL WHERE NOT
	 * EXISTS (...)` — so nothing can land between "check" and "write". There is,
	 * and must never be, a table-wide UNIQUE key on (job_id, candidate_id): a
	 * candidate legitimately re-applying later has to create a second row.
	 *
	 * Under this project's default REPEATABLE READ isolation, the NOT EXISTS
	 * subquery takes locking reads over the (job_id, candidate_id) rows it
	 * scans, so a second concurrent call for the same pair blocks until the
	 * first commits and then correctly sees that row and inserts nothing. (A
	 * host forced to READ COMMITTED would not get that locking-read guarantee;
	 * not this project's configuration.)
	 *
	 * This method does NOT collapse a failed statement
	 * into `0`: it returns {@see WRITE_FAILED}. Its concurrent callers are
	 * different candidates applying to the same job, so a deadlock loser has
	 * no winner to adopt — treating that as "someone else has it" silently
	 * threw the application away.
	 *
	 * The statement names its columns: exactly the ones capture() passes (see
	 * {@see INTAKE_INSERT_COLUMNS}), plus the stamped timestamps. Any other
	 * column set is refused as a failed write, see {@see guarded_values()}.
	 *
	 * @param array<string, mixed> $data Column => value pairs: {@see INTAKE_INSERT_COLUMNS}.
	 * @return int New application id; 0 when a live (active, not anonymized) row for this (job_id, candidate_id) pair already exists; {@see WRITE_FAILED} when the statement itself failed.
	 */
	public function insert_if_no_active_application_for_job_candidate( array $data ) {
		global $wpdb;

		$job_id       = isset( $data['job_id'] ) ? (int) $data['job_id'] : 0;
		$candidate_id = isset( $data['candidate_id'] ) ? (int) $data['candidate_id'] : 0;

		if ( $job_id <= 0 || $candidate_id <= 0 ) {
			return 0;
		}

		$row = $this->guarded_values( __METHOD__, $data, self::INTAKE_INSERT_COLUMNS );
		if ( null === $row ) {
			return self::WRITE_FAILED;
		}

		$table = $this->full_table();

		// `consent_at` is null for an applicant who gave no consent, and
		// prepare() binds PHP null to %s as the empty string, which MySQL
		// stores as a zero date under wpdb's SQL mode. That is what this path
		// has always written (ApplicationGuardedInsertValuesTest pins it).
		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare(
				"INSERT INTO %i ( job_id, job_title, candidate_id, stage_id, status, source, payload, consent_given, consent_basis, consent_at, retention_until, created_at, updated_at )
				SELECT %d, %s, %d, %d, %s, %s, %s, %d, %s, %s, %s, %s, %s FROM DUAL
				WHERE NOT EXISTS ( SELECT 1 FROM %i WHERE job_id = %d AND candidate_id = %d AND status = 'active' AND anonymized_at IS NULL )",
				array(
					$table,
					$row['job_id'],
					$row['job_title'],
					$row['candidate_id'],
					$row['stage_id'],
					$row['status'],
					$row['source'],
					$row['payload'],
					$row['consent_given'],
					$row['consent_basis'],
					$row['consent_at'],
					$row['retention_until'],
					$row['created_at'],
					$row['updated_at'],
					$table,
					$job_id,
					$candidate_id,
				)
			)
		);

		// `false` is a STATEMENT failure, overwhelmingly an InnoDB deadlock
		// (this shape is prone to one: the NOT EXISTS subquery takes a shared
		// next-key lock on the gap it scans, then the insert needs an
		// exclusive insert-intention lock on that same gap, so N concurrent
		// writers deadlock even when their rows do not collide). `0` means the
		// guard matched. They are reported as different values because the
		// caller must respond to them differently; see WRITE_FAILED.
		if ( false === $affected ) {
			return self::WRITE_FAILED;
		}

		return $affected ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * The values one guarded insert writes, or null when `$data` does not
	 * carry exactly the columns its statement names.
	 *
	 * Both guarded inserts above are `INSERT ... SELECT ... FROM DUAL WHERE NOT
	 * EXISTS (...)`, so the existence check and the write are one atomic
	 * statement. Under this project's default REPEATABLE READ isolation the
	 * NOT EXISTS subquery takes locking reads over the rows it scans, so a
	 * second concurrent call matching the same predicate blocks until the
	 * first commits and then sees that row and inserts nothing.
	 *
	 * Each statement is written out with its caller's columns (it used to be
	 * assembled from whatever keys arrived), so this is where a caller and its
	 * statement are held to the same column set: the timestamps are stamped,
	 * keys the table does not have are dropped as before, and anything else
	 * that differs (a column the statement would silently not write, or one it
	 * would write as an empty value) is refused with a `_doing_it_wrong()`
	 * notice rather than stored differently from what was asked.
	 *
	 * @param string               $method  Calling method, for the notice.
	 * @param array<string, mixed> $data    Column => value pairs from the caller.
	 * @param array<int, string>   $columns The caller's columns, without the timestamps.
	 * @return array<string, mixed>|null Column => value, timestamps included.
	 */
	private function guarded_values( $method, array $data, array $columns ) {
		list( $data ) = $this->filter_writable( $this->stamp_timestamps( $data, true ) );

		$expected = array_merge( $columns, array( 'created_at', 'updated_at' ) );
		$given    = array_keys( $data );
		sort( $expected );
		sort( $given );

		if ( $expected !== $given ) {
			_doing_it_wrong(
				esc_html( $method ),
				esc_html( sprintf( 'This guarded insert writes exactly these columns: %1$s. It was given: %2$s.', implode( ', ', $expected ), implode( ', ', $given ) ) ),
				'0.37.11'
			);
			return null;
		}

		return $data;
	}

	/**
	 * Atomically move an application to a new pipeline stage.
	 *
	 * The stage/status transition is a single conditional UPDATE that only
	 * matches while the row is still at the caller's expected origin stage (a
	 * compare-and-swap), so two requests racing to move the same application
	 * (the board-drag race) cannot both silently apply. Returns the number of rows actually
	 * changed: `1` for the request that performed the move, `0` for one that
	 * lost the race (the row was no longer at `$expected_from_stage_id` by
	 * the time this UPDATE ran). {@see
	 * \Vakanssi\Modules\Pipeline\PipelineService::move()} is the only caller
	 * and owns the retry/conflict policy built on top of this primitive.
	 *
	 * The predicate covers BOTH columns this statement writes. Stage alone is not
	 * enough: `move()` derives the destination status from the `status` it read
	 * (a withdrawn candidate keeps `withdrawn` when dragged to an open stage), so
	 * a predicate on stage only still matched after a concurrent
	 * `ApplicationService::set_status()` had committed a withdrawal, and the move
	 * wrote the status it had derived from its own stale read — silently
	 * reverting the candidate to `active` and letting stage entry email someone
	 * who had withdrawn. Comparing both columns turns that into a lost CAS, which
	 * `move()`'s retry loop re-reads and re-derives from.
	 *
	 * @param int    $id                     Application id.
	 * @param int    $to_stage_id            Destination stage id.
	 * @param string $status                 Derived application status for the destination stage.
	 * @param int    $expected_from_stage_id Origin stage id the row must currently be in.
	 * @param string $expected_status        Status the row must currently have — the one
	 *                                       `$status` was derived from.
	 * @return int Rows affected (1 = moved, 0 = lost the race).
	 */
	public function move_stage( $id, $to_stage_id, $status, $expected_from_stage_id, $expected_status ) {
		global $wpdb;

		$table = $this->full_table();

		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET stage_id = %d, status = %s, stage_version = stage_version + 1, updated_at = %s WHERE id = %d AND stage_id = %d AND status = %s', array( $table, (int) $to_stage_id, (string) $status, current_time( 'mysql', true ), (int) $id, (int) $expected_from_stage_id, (string) $expected_status ) )
		);

		return (int) $affected;
	}

	/**
	 * Read an application row while holding an exclusive lock on it.
	 *
	 * The seam that lets an application row act as the mutex its child tables
	 * have no foreign key to provide. A writer that takes this lock inside a
	 * transaction before writing a child row (a note, an evaluation) cannot be
	 * interleaved with {@see \Vakanssi\Modules\Pipeline\ApplicationService::delete()},
	 * which takes the same lock before cascading: either the child write
	 * commits first and the cascade sweeps it, or the delete commits first and
	 * the writer's re-read finds nothing and refuses. Without it, a note posted
	 * while an admin deleted the application survived as orphaned candidate
	 * PII that no erasure path can reach.
	 *
	 * Same `$for_update` idiom as {@see find_active_for_job_candidate()} and
	 * {@see \Vakanssi\Database\Repositories\CandidateRepository::find_by_identity()}.
	 *
	 * @param int $id Application id.
	 * @return array<string, mixed>|null
	 */
	public function find_for_update( $id ) {
		global $wpdb;

		$table = $this->full_table();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this locking read (FOR UPDATE) is not cached because a cached row would bypass the lock.
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', array( $table, (int) $id ) ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * {@see find_for_update()}, but only for an application that still holds
	 * live personal data — i.e. one the retention purge has not anonymised.
	 *
	 * The seam a writer of candidate PII (a note, an evaluation) should use.
	 * Taking the lock alone is not enough against the purge: unlike a delete,
	 * anonymisation LEAVES the row in place, so a writer that blocked on the
	 * purge's claim and resumed afterwards still found an application to attach
	 * to, and wrote fresh personal data onto a record already stamped
	 * `anonymized_at`. An anonymised application is a husk kept for pipeline
	 * counts; nothing new about the person belongs on it.
	 *
	 * @param int $id Application id.
	 * @return array<string, mixed>|null
	 */
	public function find_live_for_update( $id ) {
		global $wpdb;

		$table = $this->full_table();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this locking read (FOR UPDATE) is not cached because a cached row would bypass the lock.
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND anonymized_at IS NULL FOR UPDATE', array( $table, (int) $id ) ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * The one path for writing what a candidate sent onto an application that
	 * already exists (a resend's details note, a re-applied CV, screening
	 * answers): runs the writes in a transaction holding the live row, the
	 * lock delete, erasure and the retention purge take before they clear it.
	 * If one of them committed first, the row is gone or anonymised and
	 * nothing runs. CandidateDataWritersLockedParticipantsTest lists the callers.
	 *
	 * @param string   $name  Transaction label.
	 * @param int      $id    Application id.
	 * @param callable $write Does the writes; returns false to undo them.
	 * @return bool Whether the writes were kept.
	 */
	public function write_while_live( $name, $id, callable $write ) {
		$tx = new Transaction( $name );
		if ( ! $this->find_live_for_update( (int) $id ) || ! $write() ) {
			$tx->rollback();
			return false;
		}

		return $tx->commit();
	}

	/**
	 * Set the status only while the row still carries the stage AND status the
	 * caller derived its new value from.
	 *
	 * The mirror image of {@see move_stage()}, and for the same reason. That
	 * method's predicate already covers both columns because
	 * {@see \Vakanssi\Modules\Pipeline\ApplicationService::set_status()}
	 * exists; this is the other half, which did not. `reopen` DERIVES its
	 * status from the stage it read, so an unconditional write applied a
	 * status computed from a stage the row had already left — leaving a
	 * candidate sitting in Hired or Rejected while every status-driven surface
	 * still called them `active`.
	 *
	 * @param int    $id              Row id.
	 * @param string $status          New status.
	 * @param int    $expected_stage  Stage id the row must currently be in — the one $status was derived from.
	 * @param string $expected_status Status the row must currently carry.
	 * @return int Rows affected (1 = claimed, 0 = lost the race).
	 */
	public function claim_status( $id, $status, $expected_stage, $expected_status ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET status = %s, stage_version = stage_version + 1, updated_at = %s WHERE id = %d AND stage_id = %d AND status = %s', array( $table, (string) $status, current_time( 'mysql', true ), (int) $id, (int) $expected_stage, (string) $expected_status ) )
		);
	}

	/**
	 * Atomically claim the next details-edit version.
	 *
	 * The whole point is that the comparison happens INSIDE the write. The
	 * previous details precondition did `SELECT` -> compare in PHP -> write, so
	 * two callers both passed the check before either wrote and one edit was
	 * silently lost. A conditional UPDATE makes the database arbitrate: exactly
	 * one caller matches, the other gets 0 rows and can be told to re-read.
	 *
	 * A monotonic counter rather than a timestamp because `updated_at` is a
	 * DATETIME with one-second resolution — two edits in the same second produced
	 * an identical token, so even a correct conditional UPDATE still matched for
	 * the loser. A counter cannot collide regardless of clock resolution.
	 *
	 * @param int $id       Row id.
	 * @param int $expected Version the caller last read.
	 * @return int Rows affected: 1 when the claim succeeded, 0 when it lost.
	 */
	public function claim_details_version( $id, $expected ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET details_version = details_version + 1 WHERE id = %d AND details_version = %d', array( $table, (int) $id, (int) $expected ) )
		);
	}

	/**
	 * Set the rating only if it still holds the value the caller last read.
	 *
	 * The rating is a single shared field, not a per-reviewer one, so two people
	 * scoring the same candidate both wrote and the second silently won. As with
	 * the details version, the comparison happens inside the UPDATE so the
	 * database arbitrates rather than a read-then-write in PHP.
	 *
	 * No version counter here: the rating IS its own precondition (a 0–4 value),
	 * and re-setting the same score is a legitimate no-op rather than a conflict.
	 *
	 * Stamps `updated_at` like every other write here: the live-update feed
	 * finds changed rows by it, so a claim that left it alone never reached a
	 * teammate's open board. With it in the SET a matched row
	 * always reports 1 affected, even if the rating were unchanged, so callers
	 * must not use this for a same-value write: ApplicationService::set_rating()
	 * answers that case before it gets here.
	 *
	 * @param int $id       Row id.
	 * @param int $rating   New rating.
	 * @param int $expected Rating the caller last read.
	 * @return int Rows affected: 1 when the claim succeeded, 0 when it lost.
	 */
	public function claim_rating( $id, $rating, $expected ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET rating = %d, updated_at = %s WHERE id = %d AND rating = %d', array( $table, (int) $rating, current_time( 'mysql', true ), (int) $id, (int) $expected ) )
		);
	}

	/**
	 * Bump the details version of every application of one candidate, and
	 * touch their change time. A candidate merge calls this for the loser's
	 * applications before pointing them at the survivor: their name and email
	 * then come from a candidate whose own counter may be lower, and the board
	 * orders those fields by the pair (ApplicationShape `details_key`), which
	 * must never go down.
	 *
	 * @param int $candidate_id Candidate whose applications changed.
	 * @return void
	 */
	public function bump_details_version_for_candidate( $candidate_id ) {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET details_version = details_version + 1, updated_at = %s WHERE candidate_id = %d', array( $this->full_table(), current_time( 'mysql', true ), (int) $candidate_id ) )
		);
	}

	/**
	 * Bump the details-edit version unconditionally.
	 *
	 * For callers that did not opt into the precondition (legacy
	 * last-write-wins): they still have to advance the token, or a reader who
	 * DID opt in would keep a token that looks current after someone else's
	 * un-preconditioned edit.
	 *
	 * @param int $id Row id.
	 * @return void
	 */
	public function bump_details_version( $id ) {
		global $wpdb;

		$table = $this->full_table();

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET details_version = details_version + 1 WHERE id = %d', array( $table, (int) $id ) )
		);
	}
}
