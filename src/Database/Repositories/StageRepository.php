<?php
/**
 * Pipeline stage repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists configurable pipeline stages. A stage with `job_id = 0` belongs to the
 * global default template; job-specific pipelines (future) use the job's id.
 */
class StageRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'stages';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'job_id'     => '%d',
			'name'       => '%s',
			'slug'       => '%s',
			'position'   => '%d',
			'type'       => '%s',
			'color'      => '%s',
			'created_at' => '%s',
		);
	}

	/**
	 * Every stored stage, across the template and all job pipelines.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all() {
		global $wpdb;

		$table = $this->full_table();

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stages; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY job_id ASC, position ASC, id ASC', $table ),
			ARRAY_A
		);
	}

	/**
	 * Stages for a job (or template), ordered by position.
	 *
	 * @param int $job_id Job id (0 = template).
	 * @return array<int, array<string, mixed>>
	 */
	public function for_job( $job_id ) {
		global $wpdb;

		$table = $this->full_table();

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stages; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d ORDER BY position ASC, id ASC', array( $table, (int) $job_id ) ),
			ARRAY_A
		);
	}

	/**
	 * Stages for several jobs at once, grouped by job id.
	 *
	 * The batched twin of {@see for_job()} — same columns, same
	 * `position ASC, id ASC` order within each group — so a caller can swap one
	 * for the other without the rows changing. A job id with no stages of its
	 * own is simply absent from the returned map (it is NOT given an empty
	 * array), which keeps "has its own pipeline" distinguishable from "was not
	 * asked for".
	 *
	 * @param array<int, mixed> $job_ids Job ids (0 = template).
	 * @return array<int, array<int, array<string, mixed>>> job id => stage rows.
	 */
	public function for_jobs( array $job_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_map( 'intval', $job_ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$table = $this->full_table();

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stages; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE job_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY job_id ASC, position ASC, id ASC', array_merge( array( $table ), $ids ) ),
			ARRAY_A
		);

		$grouped = array();
		foreach ( $rows as $row ) {
			$grouped[ (int) $row['job_id'] ][] = $row;
		}

		return $grouped;
	}

	/**
	 * Resolve several stages by id in one query, keyed by id.
	 *
	 * The batched twin of {@see \Vakanssi\Database\Repository::find()}. Ids with
	 * no row are simply absent from the result.
	 *
	 * @param array<int, mixed> $ids Stage ids.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_many( array $ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$table = $this->full_table();

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stages; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids ) ),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}

		return $out;
	}

	/**
	 * Count stages for a job (or template).
	 *
	 * @param int $job_id Job id.
	 * @return int
	 */
	public function count_for_job( $job_id ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_stages; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE job_id = %d', array( $table, (int) $job_id ) )
		);
	}
}
