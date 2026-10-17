<?php
/**
 * Internal note repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists internal team notes (with @mentions) to the `vakanssi_notes` table.
 * Notes are staff-only and never exposed to candidates. Used by the Notes
 * module ({@see \Vakanssi\Modules\Notes\NotesService}).
 */
class NoteRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'notes';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'application_id' => '%d',
			'user_id'        => '%d',
			'body'           => '%s',
			'mentions'       => '%s',
			'created_at'     => '%s',
		);
	}

	/**
	 * Update a note's body + mentions only if the body still matches what the
	 * caller last read. The comparison happens INSIDE the UPDATE so the database
	 * arbitrates: with the same author editing in two tabs, exactly one save's
	 * precondition matches and the other gets 0 rows and can be told to re-read,
	 * instead of a read-then-write in PHP that both tabs pass before either writes.
	 *
	 * @param int    $id            Note id.
	 * @param string $body          New body.
	 * @param string $mentions      New mentions JSON.
	 * @param string $expected_body Body the caller last read.
	 * @return int Rows affected: 1 when the claim succeeded, 0 when it lost (or the
	 *             new body equals the stored body — an unchanged value affects no rows).
	 */
	public function claim_body_update( $id, $body, $mentions, $expected_body ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_notes; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET body = %s, mentions = %s WHERE id = %d AND body = %s', array( $table, (string) $body, (string) $mentions, (int) $id, (string) $expected_body ) )
		);
	}

	/**
	 * Rewrite a note's body only if neither the body nor the mention list changed
	 * since the caller read them. Both are compared as BINARY: the column
	 * collation is case- and accent-insensitive, so a plain comparison would take
	 * "ask" for "ASK" and overwrite a concurrent edit that only changed case.
	 * The mention list is not written, only checked.
	 *
	 * @param int    $id               Note id.
	 * @param string $body             New body.
	 * @param string $expected_body    Body the caller read.
	 * @param string $expected_mention Mention list (JSON) the caller read.
	 * @return int Rows affected: 1 on success, 0 when the note changed meanwhile.
	 */
	public function claim_body_rewrite( $id, $body, $expected_body, $expected_mention ) {
		global $wpdb;

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_notes; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET body = %s WHERE id = %d AND BINARY body = %s AND BINARY mentions = %s', array( $this->full_table(), (string) $body, (int) $id, (string) $expected_body, (string) $expected_mention ) )
		);
	}

	/**
	 * All notes for an application, newest first.
	 *
	 * @param int $application_id Application id.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_application( $application_id ) {
		global $wpdb;

		$table = $this->full_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_notes; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE application_id = %d ORDER BY created_at DESC, id DESC', array( $table, (int) $application_id ) ),
			ARRAY_A
		);
	}

	/**
	 * Notes for several applications at once, keyed by application id.
	 *
	 * The batched twin of {@see for_application()} — same columns, same order
	 * within each group. Applications with no notes are absent from the map.
	 *
	 * @param array<int, mixed> $application_ids Application ids.
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	public function for_applications( array $application_ids ) {
		global $wpdb;

		$ids = $this->batch_ids( $application_ids );
		if ( array() === $ids ) {
			return array();
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_notes; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE application_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY application_id ASC, created_at DESC, id DESC',
				array_merge( array( $this->full_table() ), $ids )
			),
			ARRAY_A
		);

		return $this->group_by_application( (array) $rows );
	}

	/**
	 * Delete all notes for an application (used by the erase/cascade path).
	 *
	 * @param int $application_id Application id.
	 * @return void
	 */
	public function delete_for_application( $application_id ) {
		global $wpdb;

		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_notes; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$this->full_table(),
			array( 'application_id' => (int) $application_id ),
			array( '%d' )
		);
	}
}
