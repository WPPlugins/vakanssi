<?php
/**
 * Import orchestration.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

use Vakanssi\Modules\Import\Sources\SourceInterface;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs a competitor import in resumable, idempotent batches.
 *
 * Each {@see run_batch()} call processes up to one batch of source rows —
 * jobs first, then applications — and persists a cursor-based state option
 * (`vakanssi_import_state_{source_key}`), so the admin UI can drive the whole
 * import through repeated small requests that never time out.
 *
 * Idempotency:
 *  - every imported job carries `_vakanssi_import_source` postmeta with the
 *    reference `{source_key}:{source_id}`; a source job whose reference
 *    already exists is skipped;
 *  - imported applications are recorded in SHARDED option maps
 *    `vakanssi_import_map_{source_key}_{shard}` (source application id →
 *    application id, sharded by source-id range — {@see MAP_SHARD_SIZE} ids
 *    per shard), since application rows live in a custom table without
 *    free-form meta suited to this lookup. Sharding bounds each option row
 *    and means a batch only reads/rewrites the buckets it touches, instead
 *    of re-serializing one unbounded map every batch. The map is
 *    deliberately NOT stored per-application (e.g. application_meta rows):
 *    those cascade-delete with the application, and map entries must
 *    survive as TOMBSTONES — a GDPR-erased application must stay "already
 *    imported" on a re-run, never be resurrected from the still-present
 *    source data. Unlike jobs, this is the ONLY dedupe signal applications
 *    have, so {@see run_applications_batch()} persists the touched shards,
 *    and checks the persists actually succeeded, inside the same database
 *    transaction as the batch's application/candidate writes: a shard that
 *    fails to save rolls the whole batch back and reports the failure via a
 *    `WP_Error`, rather than leaving rows the map doesn't know about —
 *    which a retry would otherwise import again. A pre-sharding
 *    `vakanssi_import_map_{source_key}` option is split into shards (and
 *    removed) on the next run — see {@see backfill_legacy_map()}.
 *
 * Re-running a finished import rescans the source: previously imported rows
 * are skipped (each reporting "already imported") and zero new rows are
 * created, while rows added to the source since the last run are picked up.
 * Source data is never modified or deleted.
 */
class ImportRunner {

	/**
	 * Postmeta key on imported jobs holding `{source_key}:{source_id}`.
	 */
	const SOURCE_META = '_vakanssi_import_source';

	/**
	 * Default batch size.
	 */
	const BATCH_SIZE = 25;

	/**
	 * Source ids per application-map shard. 1000 keeps a full shard around a
	 * few KB serialized (two ints per entry) — small enough that rewriting a
	 * touched shard per batch is cheap, large enough that a typical batch
	 * touches one or two shards.
	 */
	const MAP_SHARD_SIZE = 1000;

	/**
	 * The (unprefixed) option name of the application-map shard a source
	 * application id lives in: `import_map_{source_key}_{shard}`, sharded by
	 * source-id range.
	 *
	 * @param string $source_key Source key.
	 * @param int    $source_id  Source application post id.
	 * @return string
	 */
	public static function map_shard_option( $source_key, $source_id ) {
		return 'import_map_' . (string) $source_key . '_' . (string) intdiv( max( 0, (int) $source_id ), self::MAP_SHARD_SIZE );
	}

	/**
	 * Run the next batch of an import.
	 *
	 * @param string $source_key Source key (e.g. `wpjo`).
	 * @param int    $batch_size Maximum source rows to process this call.
	 * @return array<string, mixed>|\WP_Error Progress summary, or an error for
	 *                                        an unknown source, a concurrent
	 *                                        batch already holding the lock,
	 *                                        or a failed map save (batch
	 *                                        rolled back, safe to retry).
	 *                                        Summary keys: `source`, `phase`,
	 *                                        `jobs_done`, `jobs_total`,
	 *                                        `apps_done`, `apps_total`,
	 *                                        `jobs_imported`, `apps_imported`,
	 *                                        `finished`, `log`.
	 */
	public function run_batch( $source_key, $batch_size = self::BATCH_SIZE ) {
		$source = SourceRegistry::get( $source_key );
		if ( null === $source ) {
			return new \WP_Error( 'vakanssi_import_unknown_source', __( 'Unknown import source.', 'vakanssi' ) );
		}

		// Batches can arrive from two auto-continue loops at once (the Import
		// screen and the wizard's step 4 in another tab). State is a plain
		// read-modify-write of options, so a second concurrent batch would
		// import the same source rows twice. add_option() is an INSERT — an
		// atomic acquire; stale locks from crashed requests expire.
		if ( ! $this->acquire_lock( $source->key() ) ) {
			return new \WP_Error( 'vakanssi_import_locked', __( 'Another import batch is already running; it continues where this one would have started.', 'vakanssi' ) );
		}

		try {
			return $this->run_batch_locked( $source, max( 1, (int) $batch_size ) );
		} finally {
			delete_option( 'vakanssi_import_lock_' . $source->key() );
		}
	}

	/**
	 * Acquire the per-source batch lock.
	 *
	 * @param string $source_key Source key.
	 * @return bool
	 */
	private function acquire_lock( $source_key ) {
		$name = 'vakanssi_import_lock_' . $source_key;
		$held = (int) get_option( $name, 0 );

		if ( $held > 0 && time() - $held < 5 * MINUTE_IN_SECONDS ) {
			return false;
		}
		if ( $held > 0 ) {
			// Stale lock from a crashed request: take it over.
			return update_option( $name, time(), false );
		}

		return add_option( $name, time(), '', false );
	}

	/**
	 * The lock-held body of {@see run_batch()}.
	 *
	 * @param Sources\SourceInterface $source     Import source.
	 * @param int                     $batch_size Maximum source rows this call.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function run_batch_locked( Sources\SourceInterface $source, $batch_size ) {
		$log   = new ImportLog( $source->key() );
		$state = $this->state( $source->key() );

		// One-time (idempotent) upgrade: split a pre-sharding whole-map option
		// into the sharded maps before any lookups this batch. Under the
		// per-source lock, so it cannot race a concurrent batch.
		$this->backfill_legacy_map( $source->key() );

		if ( array() === $state ) {
			$state = $this->fresh_state( $source );
			$log->add(
				sprintf(
					/* translators: 1: jobs count, 2: applications count. */
					__( 'Import started: found %1$d jobs and %2$d applications.', 'vakanssi' ),
					(int) $state['jobs_total'],
					(int) $state['apps_total']
				)
			);
		} elseif ( 'done' === $state['phase'] ) {
			$state = $this->fresh_state( $source );
			$log->add( __( 'Re-checking the source; previously imported items are skipped.', 'vakanssi' ) );
		}

		$remaining = $batch_size;

		if ( 'jobs' === $state['phase'] ) {
			$remaining = $this->run_jobs_batch( $source, $state, $remaining, $log );
		}

		if ( 'applications' === $state['phase'] && $remaining > 0 ) {
			if ( ! $this->run_applications_batch( $source, $state, $remaining, $log ) ) {
				// The map couldn't be persisted: run_applications_batch()
				// already rolled its DB writes back and reverted $state to
				// exactly where this call started, so saving it now persists
				// only whatever the (unaffected) jobs phase legitimately did
				// earlier in this same call — a retry reprocesses the failed
				// application batch from scratch rather than skip or
				// duplicate it.
				//
				// This early return is BEFORE the jobs_skipped/apps_skipped
				// fold-in below, so any `vakanssi/import/row` vetoes
				// recorded THIS call are dropped from $state, not
				// persisted. For the applications phase this is harmless:
				// the rollback above reverted $state to exactly where this
				// call started, so a retry reprocesses the same source rows
				// and re-runs the filter, re-tallying those vetoes correctly
				// next time.
				//
				// It is NOT harmless for the jobs phase when that phase ran
				// and finished earlier in THIS SAME call: unlike applications,
				// job writes are not transactional (each row is imported
				// immediately, deduped via a durable postmeta reference, not
				// the applications phase's rollback-on-failure map — see
				// run_applications_batch()'s docblock), so
				// jobs_cursor/jobs_done/jobs_imported/phase are saved here
				// exactly as this call already advanced them, past every
				// source job row including any this call vetoed. A retry
				// resumes in the 'applications' phase and never revisits those
				// job rows, so `vakanssi/import/row` never fires on them
				// again — this call's jobs_skipped count is dropped for good
				// here, not merely deferred to the next run.
				$this->save_state( $source->key(), $state );
				$log->flush();

				return new \WP_Error(
					'vakanssi_import_map_save_failed',
					__( "This batch's progress could not be saved, so nothing from it was imported. Please try again.", 'vakanssi' )
				);
			}
		}

		// Captured BEFORE finished_at is stamped, so it is true on (and only on)
		// the one call whose summary reports the run as newly complete — the
		// signal `vakanssi/import/completed` fires on below.
		$just_finished = ( 'done' === $state['phase'] && 0 === (int) $state['finished_at'] );

		if ( $just_finished ) {
			$state['finished_at'] = time();
			$log->add(
				sprintf(
					/* translators: 1: imported jobs count, 2: imported applications count. */
					__( 'Import finished: %1$d jobs and %2$d applications imported. Source data was not modified.', 'vakanssi' ),
					(int) $state['jobs_imported'],
					(int) $state['apps_imported']
				)
			);
		}

		// Rows a `vakanssi/import/row` callback vetoed this call, folded into the
		// run's running tally (persisted like every other counter in $state).
		$state['jobs_skipped'] = (int) ( $state['jobs_skipped'] ?? 0 ) + $log->skipped( 'jobs' );
		$state['apps_skipped'] = (int) ( $state['apps_skipped'] ?? 0 ) + $log->skipped( 'applications' );

		$this->save_state( $source->key(), $state );
		$log->flush();

		// Imported jobs change what the careers page renders; the wizard's
		// verification result (OnboardingWizard::VERIFY_TRANSIENT) caches it.
		delete_transient( 'vakanssi_careers_verify' );

		$summary = array(
			'source'        => $source->key(),
			'phase'         => (string) $state['phase'],
			'jobs_done'     => (int) $state['jobs_done'],
			'jobs_total'    => (int) $state['jobs_total'],
			'apps_done'     => (int) $state['apps_done'],
			'apps_total'    => (int) $state['apps_total'],
			'jobs_imported' => (int) $state['jobs_imported'],
			'apps_imported' => (int) $state['apps_imported'],
			'jobs_skipped'  => (int) $state['jobs_skipped'],
			'apps_skipped'  => (int) $state['apps_skipped'],
			'finished'      => 'done' === $state['phase'],
			'log'           => $log->added(),
		);

		if ( $just_finished ) {
			/**
			 * Fires once after a competitor import run finishes (the source's
			 * jobs AND applications phases both reached the end of the source
			 * data) — not on every batch call, only the one whose summary first
			 * reports `finished === true`.
			 *
			 * @since 0.32.0
			 *
			 * @param string               $source_key Import source key (e.g. `wpjo`).
			 * @param array<string, mixed> $summary    The runner's result/counts
			 *                             structure — the same shape {@see run_batch()} returns.
			 */
			do_action( 'vakanssi/import/completed', $source->key(), $summary );
		}

		return $summary;
	}

	/**
	 * The persisted import state for a source (empty array when never run).
	 *
	 * Keys: `phase` (jobs|applications|done), `jobs_cursor`, `apps_cursor`,
	 * `jobs_done`, `apps_done`, `jobs_imported`, `apps_imported`,
	 * `jobs_skipped`, `apps_skipped` (rows a `vakanssi/import/row` callback
	 * vetoed — absent on state persisted before 0.31.0, read as 0),
	 * `jobs_total`, `apps_total`, `started_at`, `finished_at`.
	 *
	 * @param string $source_key Source key.
	 * @return array<string, mixed>
	 */
	public function state( $source_key ) {
		$state = vakanssi_option( 'import_state_' . (string) $source_key, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * The source-application-id → application-id map for a source — the
	 * MERGED view across every shard, plus any not-yet-backfilled legacy
	 * single option. Read-only convenience (tests, diagnostics); the batch
	 * path reads/writes individual shards directly.
	 *
	 * @param string $source_key Source key.
	 * @return array<int, int>
	 */
	public function map( $source_key ) {
		global $wpdb;

		$legacy = vakanssi_option( 'import_map_' . (string) $source_key, array() );
		$map    = is_array( $legacy ) ? $legacy : array();

		$like  = $wpdb->esc_like( 'vakanssi_import_map_' . (string) $source_key . '_' ) . '%';
		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- shard discovery by option-name prefix; bounded by shard count.
			$wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', array( $wpdb->options, $like ) )
		);
		foreach ( (array) $names as $name ) {
			$shard = get_option( (string) $name, array() );
			if ( is_array( $shard ) ) {
				// A shard entry wins over a stale legacy one for the same id.
				$map = $shard + $map;
			}
		}

		return $map;
	}

	/**
	 * Split a pre-sharding `vakanssi_import_map_{source_key}` option into the
	 * sharded maps and remove it. Runs under the per-source batch lock, once:
	 * after a successful split the legacy option is gone and this is a no-op.
	 * Idempotent — a partial failure leaves the legacy option in place (an
	 * entry present in both a shard and the legacy map is harmless, the shard
	 * wins) and the next run retries. Existing shard entries are never
	 * overwritten by legacy ones.
	 *
	 * @param string $source_key Source key.
	 * @return void
	 */
	private function backfill_legacy_map( $source_key ) {
		$legacy = vakanssi_option( 'import_map_' . (string) $source_key, null );
		if ( null === $legacy ) {
			return;
		}
		if ( ! is_array( $legacy ) || array() === $legacy ) {
			// An empty (or corrupt) legacy option carries nothing to split —
			// remove the cruft row rather than leave it behind forever.
			delete_option( 'vakanssi_import_map_' . (string) $source_key );
			return;
		}

		$shards = array();
		foreach ( $legacy as $source_id => $application_id ) {
			$shards[ self::map_shard_option( $source_key, (int) $source_id ) ][ (int) $source_id ] = (int) $application_id;
		}

		$ok = true;
		foreach ( $shards as $option => $entries ) {
			$existing = vakanssi_option( $option, array() );
			$existing = is_array( $existing ) ? $existing : array();
			$merged   = $existing + $entries;
			if ( $merged !== $existing && ! vakanssi_update_option( $option, $merged ) ) {
				$ok = false;
			}
		}

		if ( $ok ) {
			delete_option( 'vakanssi_import_map_' . (string) $source_key );
		}
	}

	/**
	 * Load (once) the map shard a source application id lives in, into the
	 * per-batch shard cache, returning its unprefixed option name.
	 *
	 * @param array<string, array<int, int>> $shards     Per-batch shard cache (by reference).
	 * @param string                         $source_key Source key.
	 * @param int                            $source_id  Source application id.
	 * @return string Unprefixed shard option name.
	 */
	private function load_map_shard( array &$shards, $source_key, $source_id ) {
		$option = self::map_shard_option( $source_key, (int) $source_id );
		if ( ! array_key_exists( $option, $shards ) ) {
			$stored            = vakanssi_option( $option, array() );
			$shards[ $option ] = is_array( $stored ) ? $stored : array();
		}

		return $option;
	}

	/**
	 * Process up to `$remaining` source jobs; flips the phase to
	 * `applications` when the source runs out of job rows.
	 *
	 * @param SourceInterface      $source    Import source.
	 * @param array<string, mixed> $state     Import state (by reference).
	 * @param int                  $remaining Batch budget.
	 * @param ImportLog            $log       Import log.
	 * @return int Remaining batch budget.
	 */
	private function run_jobs_batch( SourceInterface $source, array &$state, $remaining, ImportLog $log ) {
		$ids = SourceRegistry::post_ids_after( $source->jobs_post_type(), (int) $state['jobs_cursor'], $remaining );

		foreach ( $ids as $source_id ) {
			$state['jobs_cursor'] = (int) $source_id;
			++$state['jobs_done'];

			$existing = $this->find_imported_job( $source->key(), (int) $source_id );
			if ( $existing > 0 ) {
				$log->add(
					sprintf(
						/* translators: 1: source job id, 2: existing Vakanssi job id. */
						__( 'Job %1$d already imported as %2$d; skipped.', 'vakanssi' ),
						(int) $source_id,
						$existing
					)
				);
				continue;
			}

			$post = get_post( (int) $source_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			$new_id = (int) $source->import_job( $post, $log );
			if ( $new_id > 0 ) {
				update_post_meta( $new_id, self::SOURCE_META, $this->reference( $source->key(), (int) $source_id ) );
				++$state['jobs_imported'];
				$log->add(
					sprintf(
						/* translators: 1: source job id, 2: new Vakanssi job id. */
						__( 'Job %1$d → %2$d.', 'vakanssi' ),
						(int) $source_id,
						$new_id
					)
				);
			}
		}

		if ( count( $ids ) < $remaining ) {
			$state['phase'] = 'applications';
		}

		return $remaining - count( $ids );
	}

	/**
	 * Process up to `$remaining` source applications; flips the phase to
	 * `done` when the source runs out of application rows.
	 *
	 * Applications dedupe ONLY through the persisted source-id map (unlike
	 * jobs, which carry a durable postmeta reference — see the class
	 * docblock), so this whole batch's application/candidate writes AND the
	 * map save run inside one {@see Transaction}: if the map fails to
	 * persist, the transaction is rolled back (undoing any application/
	 * candidate rows this batch created) and `$state` is reset to exactly
	 * where this call started, so the caller can safely leave it unsaved and
	 * a retry reprocesses — rather than skips or duplicates — these source
	 * rows. (A CV file physically copied into protected storage during a
	 * rolled-back import is not itself undone — see `import_application()` —
	 * so a failure here can leave an orphaned file; accepted as a rare,
	 * low-severity trade-off against the far worse duplicate-application
	 * outcome this closes. Sharding the map per-application, like jobs'
	 * postmeta, would remove the trade-off entirely and is noted as a
	 * follow-up, not required here.)
	 *
	 * @param SourceInterface      $source    Import source.
	 * @param array<string, mixed> $state     Import state (by reference).
	 * @param int                  $remaining Batch budget.
	 * @param ImportLog            $log       Import log.
	 * @return bool True on success (state advanced). False when the map
	 *              could not be persisted — the batch was rolled back and
	 *              `$state` was left untouched.
	 */
	private function run_applications_batch( SourceInterface $source, array &$state, $remaining, ImportLog $log ) {
		$ids    = SourceRegistry::post_ids_after( $source->applications_post_type(), (int) $state['apps_cursor'], $remaining );
		$shards = array();
		$dirty  = array();

		$cursor_before   = (int) $state['apps_cursor'];
		$done_before     = (int) $state['apps_done'];
		$imported_before = (int) $state['apps_imported'];

		$tx = new Transaction( 'import_apps_batch' );

		foreach ( $ids as $source_id ) {
			$state['apps_cursor'] = (int) $source_id;
			++$state['apps_done'];

			$shard = $this->load_map_shard( $shards, $source->key(), (int) $source_id );
			if ( isset( $shards[ $shard ][ (int) $source_id ] ) ) {
				$log->add(
					sprintf(
						/* translators: 1: source application id, 2: existing application id. */
						__( 'Application %1$d already imported as %2$d; skipped.', 'vakanssi' ),
						(int) $source_id,
						(int) $shards[ $shard ][ (int) $source_id ]
					)
				);
				continue;
			}

			$post = get_post( (int) $source_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			// post_parent is the common job link; sources whose applicants
			// link via meta instead (e.g. Simple Job Board variants) expose
			// resolve_job_link() to recover the source job id.
			$source_job_id = (int) $post->post_parent;
			if ( $source_job_id <= 0 && method_exists( $source, 'resolve_job_link' ) ) {
				$meta          = array_map(
					static function ( $values ) {
						return is_array( $values ) ? reset( $values ) : $values;
					},
					(array) get_post_meta( $post->ID )
				);
				$source_job_id = (int) $source::resolve_job_link( $post->post_parent, $meta );
			}

			$target_job_id = $source_job_id > 0 ? $this->find_imported_job( $source->key(), $source_job_id ) : 0;
			if ( $target_job_id <= 0 ) {
				$log->add(
					sprintf(
						/* translators: %d: source application id. */
						__( 'Skipped application %d: its job was not imported.', 'vakanssi' ),
						(int) $source_id
					)
				);
				continue;
			}

			$application_id = (int) $source->import_application( $post, $target_job_id, $log );
			if ( $application_id > 0 ) {
				$shards[ $shard ][ (int) $source_id ] = $application_id;
				$dirty[ $shard ]                      = true;
				++$state['apps_imported'];
				$log->add(
					sprintf(
						/* translators: 1: source application id, 2: new application id. */
						__( 'Application %1$d → %2$d.', 'vakanssi' ),
						(int) $source_id,
						$application_id
					)
				);
			}
		}

		if ( array() !== $dirty ) {
			// Only dirty shards are written, and a dirty shard by definition
			// gained at least one new entry — so update_option()'s "value
			// unchanged" no-op false (which a batch of all-skipped rows used
			// to trigger against the whole-map option) cannot occur here: a
			// false return from a dirty-shard write is a genuine failure.
			$persisted = true;
			foreach ( array_keys( $dirty ) as $option ) {
				if ( ! vakanssi_update_option( $option, $shards[ $option ] ) ) {
					$persisted = false;
				}
			}

			/**
			 * Filters whether the batch's source-id → application-id map
			 * shards were persisted. Internal/test-only seam: lets an
			 * integration test force a false to exercise the rollback path
			 * deterministically.
			 *
			 * @param bool   $persisted  Whether every touched shard reported success.
			 * @param string $source_key Import source key.
			 */
			$persisted = (bool) apply_filters( 'vakanssi/import/map_persisted', $persisted, $source->key() );
		} else {
			$persisted = true;
		}

		if ( ! $persisted ) {
			$tx->rollback();
			// A ROLLBACK undoes the SQL rows, but if a shard write above
			// genuinely succeeded at the database level (e.g. this branch was
			// only reached because the test seam overrode a real success to
			// false, or one shard failed after another was written),
			// WordPress's own options cache was already updated by that call
			// -- a raw SQL rollback has no way to know about it. Evict every
			// touched shard so the next read sees the reverted rows, not
			// stale cached values.
			foreach ( array_keys( $dirty ) as $option ) {
				wp_cache_delete( 'vakanssi_' . $option, 'options' );
			}
			// Leave the cursor/counters exactly where this call started so a
			// retry reprocesses -- not skips -- these source rows.
			$state['apps_cursor']   = $cursor_before;
			$state['apps_done']     = $done_before;
			$state['apps_imported'] = $imported_before;
			$log->add( __( 'This batch could not save its progress (the application map failed to persist); it was rolled back and will be retried.', 'vakanssi' ) );
			return false;
		}

		$tx->commit();

		if ( count( $ids ) < $remaining ) {
			$state['phase'] = 'done';
		}

		return true;
	}

	/**
	 * Find the Vakanssi job already imported for a source job id.
	 *
	 * @param string $source_key Source key.
	 * @param int    $source_id  Source job id.
	 * @return int Vakanssi job id, or 0 when not imported.
	 */
	private function find_imported_job( $source_key, $source_id ) {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- exact-match lookup on a hidden bookkeeping key; bounded to one row.
		$query = new \WP_Query(
			array(
				'post_type'              => JobPostType::POST_TYPE,
				// Every registered status, EXPLICITLY including trash:
				// 'any' excludes it, and a trashed imported job must still
				// count as imported or a re-run would duplicate it while its
				// applications stay attached to the trashed copy.
				'post_status'            => array_keys( get_post_stati() ),
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				// Deterministic tie-break: if a reference were ever duplicated
				// (a job cloned with its meta), always resolve to the oldest
				// match so a candidate's applications don't attach to whichever
				// row the DB happens to return first.
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array(
					array(
						'key'   => self::SOURCE_META,
						'value' => $this->reference( $source_key, $source_id ),
					),
				),
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query

		return $query->posts ? (int) $query->posts[0] : 0;
	}

	/**
	 * The stored import reference for a source row: `{source_key}:{source_id}`.
	 *
	 * @param string $source_key Source key.
	 * @param int    $source_id  Source post id.
	 * @return string
	 */
	private function reference( $source_key, $source_id ) {
		return (string) $source_key . ':' . (int) $source_id;
	}

	/**
	 * A fresh state for (re)starting an import, with live source totals.
	 *
	 * @param SourceInterface $source Import source.
	 * @return array<string, mixed>
	 */
	private function fresh_state( SourceInterface $source ) {
		return array(
			'phase'         => 'jobs',
			'jobs_cursor'   => 0,
			'apps_cursor'   => 0,
			'jobs_done'     => 0,
			'apps_done'     => 0,
			'jobs_imported' => 0,
			'apps_imported' => 0,
			'jobs_skipped'  => 0,
			'apps_skipped'  => 0,
			'jobs_total'    => SourceRegistry::count_posts_of_type( $source->jobs_post_type() ),
			'apps_total'    => SourceRegistry::count_posts_of_type( $source->applications_post_type() ),
			'started_at'    => time(),
			'finished_at'   => 0,
		);
	}

	/**
	 * Persist the import state for a source.
	 *
	 * @param string               $source_key Source key.
	 * @param array<string, mixed> $state      Import state.
	 * @return void
	 */
	private function save_state( $source_key, array $state ) {
		vakanssi_update_option( 'import_state_' . (string) $source_key, $state );
	}
}
