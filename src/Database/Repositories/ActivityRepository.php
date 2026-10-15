<?php
/**
 * Activity / audit-log repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists rows to the `vakanssi_activity` (audit log) table.
 */
class ActivityRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'activity';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'entity_type' => '%s',
			'entity_id'   => '%d',
			'user_id'     => '%d',
			'action'      => '%s',
			'changes'     => '%s',
			'ip_address'  => '%s',
			'created_at'  => '%s',
		);
	}

	/**
	 * Fetch the most recent activity rows for one entity (newest first).
	 *
	 * @param string $entity_type Entity type, e.g. `application`.
	 * @param int    $entity_id   Entity id.
	 * @param int    $limit       Maximum rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_entity( $entity_type, $entity_id, $limit = 50 ) {
		global $wpdb;

		$table = $this->full_table();

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_activity; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE entity_type = %s AND entity_id = %d ORDER BY id DESC LIMIT %d',
				array( $table, $entity_type, (int) $entity_id, (int) $limit )
			),
			ARRAY_A
		);
	}

	/**
	 * Fetch the single most recent activity row for one entity, or null.
	 *
	 * Best-effort "who/when last touched this" lookup (e.g. the REST 409
	 * edit-conflict response's `changed_by`/`changed_at` attribution) — a
	 * narrower, single-row sibling of {@see for_entity()}.
	 *
	 * @param string $entity_type Entity type, e.g. `application`.
	 * @param int    $entity_id   Entity id.
	 * @return array<string, mixed>|null
	 */
	public function latest_for_entity( $entity_type, $entity_id ) {
		global $wpdb;

		$table = $this->full_table();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_activity; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE entity_type = %s AND entity_id = %d ORDER BY id DESC LIMIT 1',
				array( $table, $entity_type, (int) $entity_id )
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}
}
