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
 * application and the purge that runs when an application is deleted.
 */
class StageEventRepository extends Repository {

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
}
