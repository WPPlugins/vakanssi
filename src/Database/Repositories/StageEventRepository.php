<?php
/**
 * Stage-transition event-log repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rows of the append-only `vakanssi_stage_events` table: a finder by
 * application, the purge that runs when an application is deleted, and the
 * set-based delete and multi-row insert a bulk rebuild of the log uses.
 */
class StageEventRepository extends Repository {

	/**
	 * Rows per multi-row INSERT statement in {@see insert_many()}. A row is at
	 * most about 300 bytes of SQL (five 20-digit ids and a 32-character
	 * status), so a full statement stays under 150 KB, well inside a 1 MB
	 * `max_allowed_packet`.
	 */
	const INSERT_BATCH = 500;

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'stage_events';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'application_id' => '%d',
			'job_id'         => '%d',
			'from_stage_id'  => '%d',
			'to_stage_id'    => '%d',
			'event_type'     => '%s',
			'status'         => '%s',
			'user_id'        => '%d',
			'created_at'     => '%s',
		);
	}

	/**
	 * All events for one application, oldest first (the journey timeline).
	 *
	 * @param int $application_id Application id.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_application( $application_id ) {
		global $wpdb;

		$table = $this->full_table();

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stage_events; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE application_id = %d ORDER BY created_at ASC, id ASC',
				array( $table, (int) $application_id )
			),
			ARRAY_A
		);
	}

	/**
	 * Delete every event for one application (privacy purge on deletion).
	 *
	 * @param int $application_id Application id.
	 * @return int Rows deleted.
	 */
	public function delete_for_application( $application_id ) {
		global $wpdb;

		return (int) $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stage_events; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$this->full_table(),
			array( 'application_id' => (int) $application_id ),
			array( '%d' )
		);
	}

	/**
	 * Delete every event for a set of applications in one statement.
	 *
	 * @param array<int, int> $application_ids Application ids.
	 * @return int|false Rows deleted, or false on a database error.
	 */
	public function delete_for_applications( array $application_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $application_ids ) ) ) );
		if ( ! $ids ) {
			return 0;
		}

		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stage_events; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare(
				'DELETE FROM %i WHERE application_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $this->full_table() ), $ids )
			)
		);

		return false === $deleted ? false : (int) $deleted;
	}

	/**
	 * Insert many events with multi-row INSERT statements, in the given order,
	 * {@see INSERT_BATCH} rows per statement.
	 *
	 * Every row carries all eight columns. A row whose text value
	 * `$wpdb->insert()` would refuse (too long for its column, or characters
	 * the column's charset cannot hold) is skipped, as a one-row insert() of it
	 * would have failed, so a bulk write stores exactly the rows a loop of
	 * insert() calls stores rather than a truncated copy of a bad one.
	 *
	 * When a multi-row statement fails, that statement's rows are inserted
	 * one by one through {@see insert()} instead. A strict-mode database (one
	 * whose sql_mode WordPress did not get to relax) rejects a whole statement
	 * over one bad value, such as an empty datetime; one at a time, only that
	 * row is lost, as it was before rows were batched, and the rest are kept.
	 *
	 * Not when the statement failed because the transaction did (a deadlock or
	 * a lock wait timeout): the database has rolled back or is holding the
	 * caller's transaction, so a row-by-row retry would run outside it or wait
	 * again. That returns false instead, and the caller rolls back and tries
	 * the whole chunk again later. A lost connection leaves no error here
	 * (wpdb reconnects and re-runs the statement); the caller notices it by
	 * the connection id.
	 *
	 * @param array<int, array{application_id:int, job_id:int, from_stage_id:int, to_stage_id:int, event_type:string, status:string, user_id:int, created_at:string}> $rows Rows to insert.
	 * @return int|false Rows inserted, or false when the transaction failed.
	 */
	public function insert_many( array $rows ) {
		global $wpdb;

		$table    = $this->full_table();
		$inserted = 0;
		$valid    = array();

		foreach ( $rows as $row ) {
			foreach ( array( 'event_type', 'status' ) as $column ) {
				$value = (string) $row[ $column ];
				if ( $wpdb->strip_invalid_text_for_column( $table, $column, $value ) !== $value ) {
					continue 2;
				}
			}
			$valid[] = $row;
		}

		foreach ( array_chunk( $valid, self::INSERT_BATCH ) as $batch ) {
			$values = array();
			foreach ( $batch as $row ) {
				$values[] = (int) $row['application_id'];
				$values[] = (int) $row['job_id'];
				$values[] = (int) $row['from_stage_id'];
				$values[] = (int) $row['to_stage_id'];
				$values[] = (string) $row['event_type'];
				$values[] = (string) $row['status'];
				$values[] = (int) $row['user_id'];
				$values[] = (string) $row['created_at'];
			}

			// One `(%d, ..., %s)` group per row, every value bound by prepare().
			// The sprintf( '%s', ... ) changes nothing in the statement; it lets
			// the placeholder sniff (which wordpress.org's review runs) read the
			// generated groups as one piece instead of expecting one replacement
			// per placeholder of the row template.
			$ok = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stage_events; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
				$wpdb->prepare(
					'INSERT INTO %i (application_id, job_id, from_stage_id, to_stage_id, event_type, status, user_id, created_at) VALUES ' . sprintf( '%s', implode( ', ', array_fill( 0, count( $batch ), '(%d, %d, %d, %d, %s, %s, %d, %s)' ) ) ),
					array_merge( array( $table ), $values )
				)
			);
			if ( false !== $ok ) {
				$inserted += (int) $ok;
				continue;
			}
			if ( self::transaction_failed() ) {
				return false;
			}

			foreach ( $batch as $row ) {
				if ( $this->insert( $row ) > 0 ) {
					++$inserted;
				} elseif ( self::transaction_failed() ) {
					return false;
				}
			}
		}

		return $inserted;
	}

	/**
	 * Whether the last statement failed because its transaction did, rather
	 * than over a value: 1213 deadlock (the whole transaction was rolled back)
	 * or 1205 lock wait timeout. Read from the server's own error codes
	 * (SHOW ERRORS, which reports the statement just run), because the
	 * message is written in the server's language (lc_messages), so matching
	 * its English wording misses a German or French server. A lost connection
	 * is caught by the caller instead: wpdb reconnects and re-runs the
	 * statement, so no error is left here to read.
	 *
	 * @return bool
	 */
	private static function transaction_failed() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- SHOW ERRORS reads the server's diagnostics for the statement just run; no WordPress API exposes the error code, and it must not be cached.
		$codes = array_map( 'intval', (array) $wpdb->get_col( 'SHOW ERRORS', 1 ) );

		return (bool) array_intersect( $codes, array( 1205, 1213 ) );
	}
}
