<?php
/**
 * Application meta repository (queryable custom fields).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores per-application custom-field values in `vakanssi_application_meta`.
 */
class ApplicationMetaRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'application_meta';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		// phpcs:disable WordPress.DB.SlowDBQuery -- meta_key/meta_value are real columns of this custom table, not a postmeta query.
		return array(
			'application_id' => '%d',
			'meta_key'       => '%s',
			'meta_value'     => '%s',
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
	}

	/**
	 * Insert a meta value for an application.
	 *
	 * @param int    $application_id Application id.
	 * @param string $key            Meta key.
	 * @param string $value          Meta value.
	 * @return int Inserted row id.
	 */
	public function add( $application_id, $key, $value ) {
		// phpcs:disable WordPress.DB.SlowDBQuery -- meta_key/meta_value are real columns of this custom table.
		return $this->insert(
			array(
				'application_id' => (int) $application_id,
				'meta_key'       => (string) $key,
				'meta_value'     => (string) $value,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
	}

	/**
	 * Give several applications the same meta value in one INSERT. An
	 * application that already has the key keeps its value.
	 *
	 * @param int[]  $application_ids Application ids.
	 * @param string $key             Meta key.
	 * @param string $value           Value.
	 * @return bool False when the statement failed; true otherwise (also for no ids).
	 */
	public function add_many( array $application_ids, $key, $value ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $application_ids ) ) ) );
		if ( array() === $ids ) {
			return true;
		}

		// One statement for all: each existing application gets the row.
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_application_meta and vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare(
				'INSERT INTO %i (application_id, meta_key, meta_value) SELECT id, %s, %s FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ON DUPLICATE KEY UPDATE meta_value = meta_value',
				array_merge( array( $this->full_table(), (string) $key, (string) $value, vakanssi_table( 'applications' ) ), $ids )
			)
		);

		return false !== $result;
	}

	/**
	 * A single (application_id, meta_key) row, or null. Used by {@see set()}
	 * as an index-independent existence check.
	 *
	 * @param int    $application_id Application id.
	 * @param string $key            Meta key.
	 * @return array<string, mixed>|null
	 */
	public function find_for( $application_id, $key ) {
		global $wpdb;

		$table = $this->full_table();

		// phpcs:disable WordPress.DB.SlowDBQuery -- meta_key is a real column of this custom table.
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE application_id = %d AND meta_key = %s LIMIT 1', array( $table, (int) $application_id, (string) $key ) ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.SlowDBQuery

		return $row ? $row : null;
	}

	/**
	 * Set a single meta value: upsert the row for (application_id, meta_key), or
	 * remove the key entirely when the value is blank.
	 *
	 * The non-blank path is two layers, together strictly safer than either
	 * alone:
	 *
	 * 1. A find_for() fast-path: when a row for this (application_id,
	 *    meta_key) already exists (the ordinary edit-and-resave flow), it is
	 *    UPDATEd in place by id. A plain SELECT needs no index to be correct,
	 *    so this layer works on any schema shape.
	 * 2. Otherwise a single atomic `INSERT ... ON DUPLICATE KEY UPDATE`
	 *    against the `application_meta` UNIQUE key (schema v11). Two
	 *    concurrent set() calls for the same key can BOTH run the SELECT
	 *    above before either write lands and both reach this branch; the
	 *    unique key then resolves that collision inside one statement,
	 *    instead of the second INSERT colliding with the first (duplicate-
	 *    entry log noise, and the losing write silently dropped instead of
	 *    applied).
	 *
	 * Degradation when the UNIQUE key is missing (a partially-migrated
	 * install — Migrator only logs when an index add fails and keeps the
	 * site running, so that state can persist): sequential set() calls
	 * still dedup via the find_for() fast-path in layer 1, and only a true
	 * concurrent race can slip a duplicate row past that SELECT, because
	 * layer 2's ON DUPLICATE KEY clause then has no key to conflict on.
	 * That is exactly the pre-v11 status quo — degraded, but never worse
	 * than it.
	 *
	 * Still not a substitute for a transaction when a caller makes several
	 * related writes that must succeed or fail together (as
	 * ApplicationDetailsService does) — it only makes this one write atomic.
	 *
	 * @param int    $application_id Application id.
	 * @param string $key            Meta key.
	 * @param string $value          New value; '' removes the key.
	 * @return void
	 */
	public function set( $application_id, $key, $value ) {
		global $wpdb;

		$application_id = (int) $application_id;
		$key            = (string) $key;
		$value          = (string) $value;

		if ( '' === $value ) {
			// phpcs:disable WordPress.DB.SlowDBQuery -- meta_key is a real column of this custom table.
			$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
				$this->full_table(),
				array(
					'application_id' => $application_id,
					'meta_key'       => $key,
				),
				array( '%d', '%s' )
			);
			// phpcs:enable WordPress.DB.SlowDBQuery

			return;
		}

		$existing = $this->find_for( $application_id, $key );
		if ( $existing ) {
			// phpcs:disable WordPress.DB.SlowDBQuery -- meta_value is a real column of this custom table.
			$this->update( (int) $existing['id'], array( 'meta_value' => $value ) );
			// phpcs:enable WordPress.DB.SlowDBQuery

			return;
		}

		$table = $this->full_table();

		// `VALUES(col)` in an ON DUPLICATE KEY UPDATE clause has been deprecated
		// since MySQL 8.0.20 in favour of aliasing the new row (`AS new ...
		// UPDATE meta_value = new.meta_value`), but that alias syntax is a
		// newer addition unsupported by older MySQL and unsupported by MariaDB
		// entirely. WP core's own upsert helpers (e.g. update_option() in
		// wp-includes/option.php) still use `VALUES()` for exactly that reason,
		// so we accept the same deprecation warning here in exchange for
		// working across every MySQL/MariaDB version this plugin otherwise
		// supports.
		// phpcs:disable WordPress.DB.SlowDBQuery -- meta_key/meta_value are real columns of this custom table.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare(
				'INSERT INTO %i (application_id, meta_key, meta_value) VALUES (%d, %s, %s) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)',
				array( $table, $application_id, $key, $value )
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
	}

	/**
	 * Delete all meta rows for an application.
	 *
	 * @param int $application_id Application id.
	 * @return int|false Rows deleted, or false on error.
	 */
	public function delete_for( $application_id ) {
		global $wpdb;

		return $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$this->full_table(),
			array( 'application_id' => (int) $application_id ),
			array( '%d' )
		);
	}

	/**
	 * Ids of every application that has a given meta key.
	 *
	 * @param string $key Meta key.
	 * @return int[]
	 */
	public function application_ids_with( $key ) {
		global $wpdb;

		$table = $this->full_table();

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT DISTINCT application_id FROM %i WHERE meta_key = %s', array( $table, (string) $key ) )
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Every stored value of one key, as application id => value. One query
	 * for a whole export, where reading each row's meta cost one query per
	 * row. A flat map, and the query's own copy of the rows is freed, so a
	 * large site holds one string per application rather than a row array.
	 *
	 * @param string $key Meta key.
	 * @return array<int, string>
	 */
	public function values_for_key( $key ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_application_meta; no WordPress API reads plugin tables, and the export reads it once per run, so there is nothing to cache.
			$wpdb->prepare( 'SELECT application_id, meta_value FROM %i WHERE meta_key = %s', array( $this->full_table(), (string) $key ) ),
			ARRAY_N
		);
		$wpdb->flush();

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row[0] ] = (string) $row[1];
		}

		return $out;
	}

	/**
	 * Newest non-empty value of each given meta key across a candidate's
	 * applications, as key => value.
	 *
	 * Replaces the "loop the candidate's applications and call all_for() on each"
	 * pattern, which cost one query per application (a candidate with 200
	 * applications made opening their drawer a 300+ query request). "Newest"
	 * means the highest application id, matching the previous newest-first scan.
	 * Keys with no non-empty value anywhere are simply absent from the result.
	 *
	 * @param int           $candidate_id Candidate id.
	 * @param array<string> $keys         Meta keys to resolve.
	 * @return array<string, string>
	 */
	public function newest_values_for_candidate( $candidate_id, array $keys ) {
		global $wpdb;

		$candidate_id = (int) $candidate_id;
		$keys         = array_values( array_unique( array_filter( array_map( 'strval', $keys ), 'strlen' ) ) );

		if ( $candidate_id <= 0 || array() === $keys ) {
			return array();
		}

		$table        = $this->full_table();
		$applications = vakanssi_table( 'applications' );

		// Ordered oldest-first so the newest row overwrites earlier ones below;
		// that keeps "newest wins" without a per-key subquery.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_application_meta and vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT m.meta_key, m.meta_value
				FROM %i m
				INNER JOIN %i a ON a.id = m.application_id
				WHERE a.candidate_id = %d
					AND m.meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ")
					AND m.meta_value IS NOT NULL
					AND m.meta_value <> ''
				ORDER BY a.id ASC",
				array_merge( array( $table, $applications, $candidate_id ), $keys )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['meta_key'] ] = (string) $row['meta_value'];
		}

		return $out;
	}

	/**
	 * Fetch all meta for an application as key => value.
	 *
	 * @param int $application_id Application id.
	 * @return array<string, string>
	 */
	public function all_for( $application_id ) {
		global $wpdb;

		$table = $this->full_table();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE application_id = %d', array( $table, (int) $application_id ) ),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['meta_key'] ] = $row['meta_value'];
		}

		return $out;
	}

	/**
	 * Fetch all meta for several applications at once, as
	 * `application id => ( key => value )`.
	 *
	 * The batched twin of {@see all_for()}. An application with no meta is
	 * absent from the outer map, so callers coalesce to an empty array exactly
	 * as they would for a single application with no rows.
	 *
	 * @param array<int, mixed> $application_ids Application ids.
	 * @return array<int, array<string, string>>
	 */
	public function all_for_applications( array $application_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $application_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$table = $this->full_table();

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT application_id, meta_key, meta_value FROM %i WHERE application_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids ) ),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['application_id'] ][ $row['meta_key'] ] = $row['meta_value'];
		}

		return $out;
	}
}
