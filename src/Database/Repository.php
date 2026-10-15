<?php
/**
 * Abstract custom-table repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base class for repositories backed by a custom table.
 *
 * Centralises safe CRUD against `$wpdb`. `$wpdb->insert/update/delete` prepare
 * their values internally; any hand-written SQL in subclasses must use
 * `$wpdb->prepare()` with `%s/%d/%i` and whitelist any identifiers.
 */
abstract class Repository {

	/**
	 * Logical table name (without prefix), e.g. `applications`.
	 *
	 * @return string
	 */
	abstract protected function table();

	/**
	 * printf-style format specifiers for this table's writable columns.
	 *
	 * Keyed by column name, each value is `%s`, `%d`, or `%f`. Used to make
	 * `$wpdb` writes type-safe. Columns omitted here are not writable.
	 *
	 * @return array<string, string>
	 */
	abstract protected function formats();

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public function full_table() {
		return vakanssi_table( $this->table() );
	}

	/**
	 * Insert a row, returning the new id (or 0 on failure).
	 *
	 * Unknown columns are dropped; `created_at`/`updated_at` are stamped when the
	 * column exists and the caller did not supply them.
	 *
	 * @param array<string, mixed> $data Column => value pairs.
	 * @return int
	 */
	public function insert( array $data ) {
		global $wpdb;

		$data                   = $this->stamp_timestamps( $data, true );
		list( $data, $formats ) = $this->filter_writable( $data );

		if ( empty( $data ) ) {
			return 0;
		}

		$ok = $wpdb->insert( $this->full_table(), $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the calling repository's custom table (full_table()); no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update a row by id. Returns the number of affected rows (or false on error).
	 *
	 * @param int                  $id   Primary key.
	 * @param array<string, mixed> $data Column => value pairs.
	 * @return int|false
	 */
	public function update( $id, array $data ) {
		global $wpdb;

		$data                   = $this->stamp_timestamps( $data, false );
		list( $data, $formats ) = $this->filter_writable( $data );

		if ( empty( $data ) ) {
			return 0;
		}

		return $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the calling repository's custom table (full_table()); no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$this->full_table(),
			$data,
			array( 'id' => (int) $id ),
			$formats,
			array( '%d' )
		);
	}

	/**
	 * Fetch a single row by id as an associative array, or null.
	 *
	 * @param int $id Primary key.
	 * @return array<string, mixed>|null
	 */
	public function find( $id ) {
		global $wpdb;

		$table = $this->full_table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the calling repository's custom table (full_table()); no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', array( $table, (int) $id ) ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Parent ids for a batched `for_applications()`-style read: integers,
	 * zero dropped, de-duplicated, re-indexed.
	 *
	 * The batched readers run one `application_id IN (...)` query instead of
	 * one query per parent. Each one writes its statement out in full, with
	 * the SAME `ORDER BY` as its single-parent reader after a leading
	 * `application_id ASC`, so a batched read and N single reads return
	 * identical rows in identical order once {@see group_by_application()}
	 * splits them.
	 *
	 * @param array<int, mixed> $ids Parent ids as given.
	 * @return array<int, int>
	 */
	protected function batch_ids( array $ids ) {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Split a batched read into application id => rows, keeping each group's
	 * order. A parent with no rows is ABSENT from the result rather than
	 * present with an empty array, so "has none" stays distinguishable from
	 * "was not asked for"; callers coalesce.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows ordered by application_id first.
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	protected function group_by_application( array $rows ) {
		$grouped = array();
		foreach ( $rows as $row ) {
			$grouped[ (int) $row['application_id'] ][] = $row;
		}

		return $grouped;
	}

	/**
	 * Delete a row by id. Returns rows affected (or false on error).
	 *
	 * @param int $id Primary key.
	 * @return int|false
	 */
	public function delete( $id ) {
		global $wpdb;

		return $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the calling repository's custom table (full_table()); no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$this->full_table(),
			array( 'id' => (int) $id ),
			array( '%d' )
		);
	}

	/**
	 * Total row count.
	 *
	 * @return int
	 */
	public function count() {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the calling repository's custom table (full_table()); no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
	}

	/**
	 * Keep only columns declared in {@see formats()} and return their formats.
	 *
	 * @param array<string, mixed> $data Raw input.
	 * @return array{0: array<string, mixed>, 1: string[]}
	 */
	protected function filter_writable( array $data ) {
		$formats  = $this->formats();
		$filtered = array();
		$specs    = array();

		foreach ( $data as $column => $value ) {
			if ( isset( $formats[ $column ] ) ) {
				$filtered[ $column ] = $value;
				$specs[]             = $formats[ $column ];
			}
		}

		return array( $filtered, $specs );
	}

	/**
	 * Stamp created_at/updated_at (GMT) when those columns are writable.
	 *
	 * @param array<string, mixed> $data     Input data.
	 * @param bool                 $is_insert Whether this is an insert.
	 * @return array<string, mixed>
	 */
	protected function stamp_timestamps( array $data, $is_insert ) {
		$formats = $this->formats();
		$now     = current_time( 'mysql', true );

		if ( $is_insert && isset( $formats['created_at'] ) && ! isset( $data['created_at'] ) ) {
			$data['created_at'] = $now;
		}
		if ( isset( $formats['updated_at'] ) && ! isset( $data['updated_at'] ) ) {
			$data['updated_at'] = $now;
		}

		return $data;
	}
}
