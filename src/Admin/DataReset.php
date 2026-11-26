<?php
/**
 * Applicant-data reset service.
 *
 * @package Vakanssi\Admin
 */

namespace Vakanssi\Admin;

use Vakanssi\Database\Migrator;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Database\Schema;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wipes all applicant/candidate data (custom tables + CV files) WITHOUT
 * uninstalling: job posts and options are left untouched, and default
 * pipeline stages are re-seeded so the board keeps working.
 *
 * Rows are removed with `DELETE FROM` rather than `TRUNCATE TABLE`: TRUNCATE
 * implicitly commits the current transaction, which breaks the integration
 * test harness's rollback-based isolation (each test runs inside a wrapping
 * transaction) and is generally unsafe to run inside one on any host.
 *
 * The whole delete sequence runs inside one {@see Transaction} (all-or-nothing
 * on a transactional engine such as InnoDB; a safe no-op sequence of
 * individually-committed statements on a non-transactional one) so that a PHP
 * timeout or a DB error partway through never leaves a silent partial wipe.
 * As defense in depth for a non-transactional engine, tables are still
 * deleted CHILD-FIRST ({@see DELETE_ORDER}) — a mid-loop failure then leaves
 * parents without their children (a recoverable, inert state) rather than
 * applications/notes/emails/files pointing at an already-wiped candidate.
 */
final class DataReset {

	/**
	 * Option key holding the durable record of the last reset.
	 */
	const OPTION_LAST = 'vakanssi_last_data_reset';

	/**
	 * Table deletion order: every child table (one holding a `*_id` reference
	 * into another Vakanssi table) before the table it references, so a
	 * partial failure on a non-transactional engine never leaves an orphaned
	 * child row pointing at an already-deleted parent. `application_meta`,
	 * `evaluations`, `notes`, `emails`, `files`, `interviews`, and
	 * `stage_events` all reference `applications`; `candidate_tags` and
	 * `applications` both reference `candidates`. `activity`,
	 * `webhook_deliveries`, `presence`, and `stages` hold no such reference,
	 * so their position is unconstrained.
	 *
	 * Must contain exactly the set of {@see Schema::known_table_names()}: every
	 * table any build has ever shipped, the same list in every
	 * build. A new table added to the schema without a matching entry here
	 * would be silently skipped; guarded by {@see reset()} and covered by
	 * DataResetTest::test_delete_order_covers_every_table(). Entries whose
	 * table does not exist on this site (the extra tables on a site that never had them)
	 * are skipped by reset().
	 *
	 * @var string[]
	 */
	const DELETE_ORDER = array(
		'application_meta',
		'evaluations',
		'notes',
		'emails',
		'files',
		'interviews',
		'stage_events',
		'webhook_deliveries',
		'activity',
		'presence',
		'stages',
		'candidate_tags',
		'applications',
		'candidates',
	);

	/**
	 * Wipe every custom table's rows and all CV files, then re-seed the
	 * default pipeline stages.
	 *
	 * @return array<string,int|bool|string> On success: `success` (true),
	 *                                        `storage_ok` (bool — false means
	 *                                        the DB was cleared but some CV
	 *                                        bytes survive on disk and need
	 *                                        manual removal, either because
	 *                                        some files survived the delete
	 *                                        (see `storage_remaining`) or
	 *                                        because {@see
	 *                                        ProtectedStorage::delete_storage()}'s
	 *                                        top-level safety guard aborted
	 *                                        before deleting anything at
	 *                                        all — that case also reports
	 *                                        `storage_remaining = 0`, so
	 *                                        `storage_ok` must never be
	 *                                        inferred from `storage_remaining`
	 *                                        alone),
	 *                                        `storage_remaining` (int, the
	 *                                        count of surviving files), plus
	 *                                        rows removed per logical table
	 *                                        (pre-delete counts). On failure:
	 *                                        `success` (false), `error` (the
	 *                                        last database error), and `atomic`
	 *                                        (bool — true means the wrapping
	 *                                        {@see Transaction} was genuinely
	 *                                        backed by a real `START
	 *                                        TRANSACTION`/`SAVEPOINT`, so the
	 *                                        rollback undid every delete and
	 *                                        nothing was lost; false means the
	 *                                        engine gave no real rollback, so
	 *                                        rows deleted before the failure
	 *                                        point are genuinely gone — see
	 *                                        {@see Transaction::supported()})
	 *                                        — nothing else (storage wipe,
	 *                                        stage reseed) ran either way.
	 *                                        `storage_invalid` (true) is added
	 *                                        when the reset was refused because
	 *                                        the storage location is not valid
	 *                                        ({@see ProtectedStorage::has_valid_location()}):
	 *                                        nothing was deleted.
	 */
	public function reset() {
		global $wpdb;

		// Two checks, both must hold. First, DELETE_ORDER lists exactly every
		// table the plugin has ever shipped (Schema::known_table_names(), the
		// same 14 in every build). The old check was equality with
		// Migrator::table_names(), which holds only what THIS copy creates (10
		// when it creates no extra tables), so it refused every reset on such a site.
		// Second, every table this build creates is in DELETE_ORDER:
		// known_table_names() is a hand-kept list, so a table added to the schema
		// but to neither list would otherwise pass the first check and be left
		// full.
		$order = self::DELETE_ORDER;
		sort( $order );
		$known = Schema::known_table_names();
		sort( $known );
		$created = Migrator::table_names();
		if ( $order !== $known || array() !== array_diff( $created, self::DELETE_ORDER ) ) {
			// A table was added/removed from the schema without updating
			// DELETE_ORDER — fail loudly rather than silently skip it.
			$this->log_outcome( false, 'DataReset::DELETE_ORDER is out of sync with Schema::known_table_names().' );
			return array(
				'success' => false,
				'error'   => 'DataReset::DELETE_ORDER is out of sync with Schema::known_table_names().',
			);
		}

		// Refuse while the storage location is not valid (a relative
		// VAKANSSI_STORAGE_DIR, or a base_dir filter returning one): no folder
		// is searched then, so delete_storage() removes nothing and the rows
		// would go while every CV stays on disk. Application delete, the
		// privacy eraser and retention refuse in the same state.
		if ( ! ( new ProtectedStorage() )->has_valid_location() ) {
			$this->log_outcome( false, 'the storage location for candidate files is not valid.' );
			return array(
				'success'         => false,
				'error'           => 'the storage location for candidate files is not valid.',
				'atomic'          => true,
				'storage_invalid' => true,
			);
		}

		// The stored file names, read before the wipe: a CV left in a previous
		// custom storage folder is deleted there by name, never by emptying a
		// folder another install may use (ProtectedStorage::delete_storage()).
		$known_files = ( new FileRepository() )->all_paths();

		$removed = array();
		$tx      = new Transaction( 'data_reset' );
		$ok      = true;

		foreach ( self::DELETE_ORDER as $name ) {
			// Only a table this build does NOT create may be skipped, and only
			// when it is absent (an extra table on a site that never had it). A table this
			// build creates is always deleted: if the existence check ever
			// answered wrongly (lower_case_table_names=1 with an upper-case
			// prefix, a failed SHOW TABLES) a skip would report success, keep
			// the rows and still wipe the CV files below. A missing core table
			// fails the DELETE instead, which rolls back and reports failure.
			// An extra table that exists (left by an earlier copy) is wiped: it
			// holds candidate data.
			if ( ! in_array( $name, $created, true ) && ! Schema::table_exists( $name ) ) {
				continue;
			}
			$table = vakanssi_table( $name );
			// Count first (for the summary), then delete. Table identifier
			// comes from the schema whitelist, never user input.
			$removed[ $name ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- row count of custom table vakanssi_table( $name ), from the fixed DELETE_ORDER list, for the reset summary; no WordPress API reads plugin tables, and it is counted just before its DELETE, so it is not cached.

			/**
			 * Filters the table identifier used for one table's `DELETE FROM`
			 * during a data reset. Internal/test-only: lets an integration
			 * test force a single table's delete to fail (e.g. point it at a
			 * nonexistent table) so the rollback path can be exercised
			 * against a real database error, without corrupting a real table.
			 *
			 * The returned value is bound as a database identifier via
			 * `$wpdb->prepare( ..., %i )`, not concatenated into the SQL
			 * string — so a filter that returns a genuinely nonexistent
			 * table name (as the integration tests deliberately do, to force
			 * a database error and exercise the rollback path) still fails
			 * safely at execution, and a filter that returned a hostile
			 * string could not break out of identifier position.
			 *
			 * @param string $delete_table Fully-qualified table name.
			 * @param string $name         Logical table name.
			 */
			$delete_table = (string) apply_filters( 'vakanssi/data_reset/delete_table', $table, $name );

			$suppressed = $wpdb->suppress_errors( true );
			$result     = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $delete_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- empties custom table vakanssi_table( $name ) (the test-only filter above may rename it; it is bound with %i) inside the reset transaction; no WordPress API writes plugin tables, and a write has nothing to cache.
			$wpdb->suppress_errors( $suppressed );

			if ( false === $result ) {
				$ok = false;
				break;
			}
		}

		if ( ! $ok ) {
			// Capture BEFORE rollback(): supported() is a permanent,
			// construction-time fact (see Transaction's own doc comment), but
			// reading it here — rather than assuming — is what lets this stay
			// correct if that ever changes, and makes the intent explicit.
			$atomic = $tx->supported();
			$tx->rollback();
			$error = '' !== $wpdb->last_error ? $wpdb->last_error : 'unknown database error';
			$this->log_outcome( false, $error );
			return array(
				'success' => false,
				'error'   => $error,
				'atomic'  => $atomic,
			);
		}

		$tx->commit();

		// Wipe CV files, then recreate the empty protected dir. Runs only
		// AFTER the DB delete commits: bytes cannot be rolled back, so on a
		// failed/rolled-back DB wipe they must be left in place rather than
		// risk deleting a file whose row survives.
		//
		// The DB wipe above has already committed by this point, so a
		// storage survivor is a PARTIAL success, not a rollback candidate —
		// checked below rather than discarded, so the operator is told the
		// truth instead of "All applicant data has been deleted" while CV
		// bytes remain on disk.
		$storage           = new ProtectedStorage();
		$storage_result    = $storage->delete_storage( $known_files );
		$storage_remaining = (int) $storage_result['remaining'];
		// `remaining = 0` alone is not proof of a full wipe: delete_storage()
		// also reports it — WITH `ok = false` — when its top-level safety
		// guard aborts (hostile filter / symlinked / unsafe / not-owned
		// storage dir) without deleting anything at all. Requiring `ok` too
		// tells that apart from the genuine "nothing survived" case, so a
		// guard-abort is never reported as "All applicant data has been
		// deleted" while every CV byte is still on disk.
		// A storage folder that is not there holds no CV either: the same
		// outcome Multisite::delete_site_files() already counts as clean.
		$storage_ok = 0 === $storage_remaining && ( ! empty( $storage_result['ok'] ) || ProtectedStorage::OUTCOME_ABSENT === $storage_result['reason'] );
		$storage->ensure();

		// Re-seed the default pipeline stages so the board still works.
		( new StageService() )->ensure_defaults();

		$this->log_outcome( true, $removed, $storage_remaining, (string) $storage_result['path'] );

		return array(
			'success'           => true,
			'storage_ok'        => $storage_ok,
			'storage_remaining' => $storage_remaining,
		) + $removed;
	}

	/**
	 * Record the reset attempt's outcome. A durable option (not the
	 * `activity` table, which a successful reset just emptied — see
	 * {@see DELETE_ORDER}) plus an error-log line, since no dedicated logger
	 * survives the reset it is logging.
	 *
	 * @param bool                     $success           Whether the DB-level
	 *                                                     reset completed.
	 * @param array<string,int>|string $detail            Removed-row counts on
	 *                                                     success, the database
	 *                                                     error on failure.
	 * @param int                      $storage_remaining Count of stored files
	 *                                                     that survived the
	 *                                                     on-disk wipe (0 when
	 *                                                     it fully succeeded,
	 *                                                     or storage was never
	 *                                                     used/reachable).
	 * @param string                   $storage_path      One surviving file's
	 *                                                     path, for the audit
	 *                                                     trail; `''` when
	 *                                                     none survived.
	 * @return void
	 */
	private function log_outcome( $success, $detail, $storage_remaining = 0, $storage_path = '' ) {
		update_option(
			self::OPTION_LAST,
			array(
				'time'              => gmdate( 'c' ),
				'user'              => get_current_user_id(),
				'success'           => (bool) $success,
				'storage_remaining' => (int) $storage_remaining,
			),
			false
		);

		$message = sprintf(
			'Vakanssi: data reset %s by user %d (%s)%s',
			$success ? 'succeeded' : 'FAILED',
			get_current_user_id(),
			gmdate( 'c' ),
			$success ? '' : ': ' . (string) $detail
		);

		if ( $storage_remaining > 0 ) {
			$message .= sprintf(
				'. WARNING: %d stored file(s) could not be removed from disk (e.g. %s); manual cleanup required.',
				$storage_remaining,
				$storage_path
			);
		}

		error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate audit log for a destructive, admin-only action; no dedicated logger survives the reset it is logging.
	}
}
